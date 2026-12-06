<?php
declare(strict_types=1);

namespace PredictiveDialerDev;

final class CampaignDb
{
    /** Bump when sql/schema.sql or inline migrations change. */
    private const SCHEMA_VERSION = 20261207;

    private \PDO $pdo;
    private bool $inTx = false;

    public function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        @chmod($dir, 0775);
        $created = !is_file($dbPath);
        $this->pdo = new \PDO('sqlite:' . $dbPath, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        if ($created) {
            @chmod($dbPath, 0664);
        }
        // Schema/PRAGMA need write; php-fpm runs as www — tolerate readonly for page loads.
        try {
            $this->pdo->exec('PRAGMA journal_mode=WAL');
            $this->pdo->exec('PRAGMA busy_timeout=5000');
            $this->migrateSchemaIfNeeded();
        } catch (\PDOException $e) {
            if (!$this->isReadonlyError($e)) {
                throw $e;
            }
            // Read-only open is enough for status/list if tables already exist.
            try {
                $this->pdo->query('SELECT 1 FROM leads LIMIT 1');
            } catch (\Throwable $inner) {
                throw $e;
            }
        }
    }

    private function isReadonlyError(\PDOException $e): bool
    {
        $msg = $e->getMessage();
        return str_contains($msg, 'readonly')
            || str_contains($msg, 'read-only')
            || str_contains($msg, 'attempt to write');
    }

    /**
     * Apply schema migrations only once per database, tracked in PRAGMA user_version.
     * migrateSchema() used to run on every CampaignDb instantiation (several full
     * schema scans per page request).
     */
    private function migrateSchemaIfNeeded(): void
    {
        $version = (int)$this->pdo->query('PRAGMA user_version')->fetchColumn();
        if ($version >= self::SCHEMA_VERSION) {
            return;
        }
        $this->migrateSchema();
        $this->pdo->exec('PRAGMA user_version=' . self::SCHEMA_VERSION);
    }

    /**
     * Run $fn inside an IMMEDIATE SQLite transaction.
     *
     * PDO::inTransaction() does not see transactions started with exec('BEGIN ...'),
     * so the previous code left transactions open after an exception. State is
     * tracked explicitly and the transaction is always rolled back on failure.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function transaction(callable $fn): mixed
    {
        if ($this->inTx) {
            return $fn();
        }
        $this->pdo->exec('BEGIN IMMEDIATE');
        $this->inTx = true;
        try {
            $result = $fn();
            $this->pdo->exec('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (\Throwable $ignored) {
                // SQLite may have rolled the transaction back already.
            }
            throw $e;
        } finally {
            $this->inTx = false;
        }
    }

    private function migrateSchema(): void
    {
        $schema = file_get_contents(dirname(__DIR__) . '/sql/schema.sql');
        $this->pdo->exec($schema ?: '');
        $cols = $this->pdo->query('PRAGMA table_info(leads)')->fetchAll();
        $names = array_column($cols, 'name');
        foreach ([
            'campaign_id' => 'INTEGER',
            'action_id' => 'TEXT',
            'uniqueid' => 'TEXT',
            'linkedid' => 'TEXT',
            'completed_at' => 'TEXT',
            'retry_after' => 'TEXT',
            'name' => 'TEXT',
            'reserved_ext' => 'TEXT',
        ] as $col => $type) {
            if (!in_array($col, $names, true)) {
                $this->pdo->exec("ALTER TABLE leads ADD COLUMN $col $type");
            }
        }
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS dnc (
              id INTEGER PRIMARY KEY AUTOINCREMENT,
              phone TEXT NOT NULL UNIQUE,
              reason TEXT,
              created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )"
        );
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS campaigns (
              id INTEGER PRIMARY KEY AUTOINCREMENT,
              name TEXT NOT NULL,
              mode TEXT NOT NULL DEFAULT 'manager',
              queue TEXT NOT NULL DEFAULT '',
              members_json TEXT NOT NULL DEFAULT '[]',
              dial_ratio REAL NOT NULL DEFAULT 1.0,
              max_concurrent INTEGER NOT NULL DEFAULT 3,
              max_attempts INTEGER NOT NULL DEFAULT 3,
              retry_delay_minutes INTEGER NOT NULL DEFAULT 30,
              ring_timeout_ms INTEGER NOT NULL DEFAULT 35000,
              caller_id TEXT,
              caller_name TEXT,
              amd_enabled INTEGER NOT NULL DEFAULT 0,
              schedule_json TEXT NOT NULL DEFAULT '{}',
              status TEXT NOT NULL DEFAULT 'draft',
              created_at TEXT NOT NULL DEFAULT (datetime('now')),
              updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )"
        );
        $campCols = $this->pdo->query('PRAGMA table_info(campaigns)')->fetchAll();
        $campNames = array_column($campCols, 'name');
        if (!in_array('wrapup_seconds', $campNames, true)) {
            $this->pdo->exec('ALTER TABLE campaigns ADD COLUMN wrapup_seconds INTEGER NOT NULL DEFAULT 3');
        }
        // Normalize NULL campaign_id → 0 so UNIQUE works (SQLite treats NULLs as distinct).
        $this->pdo->exec("UPDATE leads SET campaign_id=0 WHERE campaign_id IS NULL");
        $this->pdo->exec('DROP INDEX IF EXISTS idx_leads_phone_new');
        $this->pdo->exec('DROP INDEX IF EXISTS idx_leads_phone_active');
        $this->pdo->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_leads_phone_active
             ON leads(campaign_id, phone) WHERE status IN ('new','dialing','retry','connected')"
        );
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_leads_campaign ON leads(campaign_id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_leads_uniqueid ON leads(uniqueid)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_leads_linkedid ON leads(linkedid)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_leads_action_id ON leads(action_id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_leads_channel ON leads(channel)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_leads_status ON leads(status)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_leads_phone ON leads(phone)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_campaigns_status ON campaigns(status)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_dnc_phone ON dnc(phone)');
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS operator_wrap (
              ext TEXT PRIMARY KEY,
              until_ts INTEGER NOT NULL
            )"
        );
    }

    public function setMeta(int $id, string $actionId): void
    {
        $st = $this->pdo->prepare(
            "UPDATE leads SET action_id=:a, updated_at=datetime('now') WHERE id=:id"
        );
        $st->execute([':a' => $actionId, ':id' => $id]);
    }

    public function setUniqueId(int $id, string $uniqueid, ?string $channel = null, ?string $linkedid = null): void
    {
        $st = $this->pdo->prepare(
            "UPDATE leads SET uniqueid=:u,
             linkedid=COALESCE(:l, linkedid),
             channel=COALESCE(:c, channel),
             updated_at=datetime('now') WHERE id=:id"
        );
        $st->execute([
            ':u' => $uniqueid,
            ':l' => $linkedid !== null && $linkedid !== '' ? $linkedid : null,
            ':c' => $channel,
            ':id' => $id,
        ]);
    }

    public function setWrap(string $ext, int $seconds): void
    {
        $ext = preg_replace('/\D+/', '', $ext) ?? '';
        if ($ext === '' || $seconds <= 0) {
            return;
        }
        $until = time() + $seconds;
        $this->pdo->prepare(
            "INSERT INTO operator_wrap(ext, until_ts) VALUES(:e, :u)
             ON CONFLICT(ext) DO UPDATE SET until_ts = :u"
        )->execute([':e' => $ext, ':u' => $until]);
    }

    /** @return list<string> */
    public function wrappedExtensions(): array
    {
        $st = $this->pdo->prepare('SELECT ext FROM operator_wrap WHERE until_ts > :n');
        $st->execute([':n' => time()]);
        $out = [];
        foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $ext) {
            $ext = (string)$ext;
            if ($ext !== '') {
                $out[] = $ext;
            }
        }
        return $out;
    }

    public function setReserved(int $id, ?string $ext): void
    {
        $ext = $ext !== null ? (preg_replace('/\D+/', '', $ext) ?? '') : '';
        $st = $this->pdo->prepare(
            "UPDATE leads SET reserved_ext=:e, updated_at=datetime('now') WHERE id=:id"
        );
        $st->execute([':e' => $ext !== '' ? $ext : null, ':id' => $id]);
    }

    /** @return list<string> */
    public function reservedExtensions(): array
    {
        $rows = $this->pdo->query(
            "SELECT DISTINCT reserved_ext FROM leads
             WHERE status IN ('dialing','connected')
               AND reserved_ext IS NOT NULL AND reserved_ext != ''"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $out = [];
        foreach ($rows as $ext) {
            $ext = (string)$ext;
            if ($ext !== '') {
                $out[] = $ext;
            }
        }
        return $out;
    }

    public function setAgent(int $id, string $agentExt): void
    {
        $st = $this->pdo->prepare(
            "UPDATE leads SET agent_ext=:a, updated_at=datetime('now') WHERE id=:id"
        );
        $st->execute([':a' => $agentExt, ':id' => $id]);
    }

    public function findIdByUniqueId(string $uniqueid): ?int
    {
        $st = $this->pdo->prepare(
            "SELECT id FROM leads
             WHERE uniqueid=:u OR linkedid=:u
             ORDER BY id DESC LIMIT 1"
        );
        $st->execute([':u' => $uniqueid]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    public function findIdByActionId(string $actionId): ?int
    {
        $st = $this->pdo->prepare("SELECT id FROM leads WHERE action_id=:a LIMIT 1");
        $st->execute([':a' => $actionId]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    public function findIdByChannel(string $channel): ?int
    {
        $channel = trim($channel);
        if ($channel === '') {
            return null;
        }
        $base = preg_replace('/;[12]$/', '', $channel) ?? $channel;
        $st = $this->pdo->prepare(
            "SELECT id FROM leads
             WHERE status IN ('dialing','connected')
               AND channel IS NOT NULL
               AND (
                 channel = :c
                 OR channel = :base
                 OR channel LIKE :prefix
               )
             ORDER BY id DESC LIMIT 1"
        );
        $st->execute([
            ':c' => $channel,
            ':base' => $base,
            ':prefix' => $base . '%',
        ]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    public function markCompletedByUniqueId(string $uniqueid): ?int
    {
        $id = $this->findIdByUniqueId($uniqueid);
        if ($id === null) {
            return null;
        }
        return $this->completeIfActive($id);
    }

    public function markCompletedByChannel(string $channel): ?int
    {
        $id = $this->findIdByChannel($channel);
        if ($id === null) {
            return null;
        }
        return $this->completeIfActive($id);
    }

    public function completeLead(int $id): ?int
    {
        return $this->completeIfActive($id);
    }

    private function completeIfActive(int $id): ?int
    {
        $st = $this->pdo->prepare(
            "UPDATE leads SET status='completed', completed_at=datetime('now'), updated_at=datetime('now'),
             reserved_ext=NULL
             WHERE id=:id AND status IN ('connected','dialing')"
        );
        $st->execute([':id' => $id]);
        return $st->rowCount() > 0 ? $id : null;
    }

    /** @return array<string,mixed>|null */
    public function getLead(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM leads WHERE id=:id');
        $st->execute([':id' => $id]);
        $row = $st->fetch();
        return $row ?: null;
    }

    /**
     * After dial attempt ends (no answer / failure / originate error).
     */
    public function finishDialAttempt(
        int $id,
        string $resultStatus,
        ?string $error,
        ?string $channel,
        int $maxAttempts,
        int $retryDelayMinutes
    ): string {
        $row = $this->getLead($id);
        if (!$row) {
            return $resultStatus;
        }
        // A later hangup must not push retry_after out again.
        if (!in_array($row['status'], ['dialing', 'connected'], true)) {
            return (string)$row['status'];
        }
        $attempts = (int)$row['attempts'];
        // An answering machine is a final result — do not dial the mailbox again.
        if ($resultStatus === 'amd') {
            $this->mark($id, 'amd', $error, $channel);
            return 'amd';
        }
        $finalStatuses = ['noanswer', 'failed'];
        if (in_array($resultStatus, $finalStatuses, true) && $attempts < $maxAttempts) {
            $st = $this->pdo->prepare(
                "UPDATE leads SET status='retry', last_error=:e,
                 channel=COALESCE(:c, channel), reserved_ext=NULL,
                 retry_after=datetime('now', :delay), updated_at=datetime('now') WHERE id=:id"
            );
            $st->execute([
                ':e' => $error,
                ':c' => $channel,
                ':delay' => sprintf('+%d minutes', max(1, $retryDelayMinutes)),
                ':id' => $id,
            ]);
            return 'retry';
        }
        $this->mark($id, $resultStatus, $error, $channel);
        return $resultStatus;
    }

    /** Pick next new or retry-ready lead (not on DNC) and move to dialing. */
    public function nextDialable(?int $campaignId = null): ?array
    {
        return $this->transaction(function () use ($campaignId): ?array {
            $this->pdo->exec(
                "UPDATE leads SET status='dnc', last_error='стоп-лист', updated_at=datetime('now')
                 WHERE status IN ('new','retry') AND phone IN (SELECT phone FROM dnc)"
            );
            // Legacy pool is only campaign_id=0 — never steal leads from dated campaigns.
            $campSql = $campaignId === null
                ? 'campaign_id = 0'
                : 'campaign_id = ' . (int)$campaignId;
            // A phone that already had a conversation (in any campaign) is never dialed again.
            $skipContacted = "NOT EXISTS (
                SELECT 1 FROM leads l2
                WHERE l2.phone = leads.phone
                  AND (l2.status='completed' OR (l2.agent_ext IS NOT NULL AND l2.agent_ext != ''))
            )";
            $row = $this->pdo->query(
                "SELECT * FROM leads WHERE status='new' AND $campSql
                 AND phone NOT IN (SELECT phone FROM dnc)
                 AND $skipContacted
                 ORDER BY id ASC LIMIT 1"
            )->fetch();
            if (!$row) {
                $row = $this->pdo->query(
                    "SELECT * FROM leads WHERE status='retry' AND retry_after <= datetime('now')
                     AND $campSql
                     AND phone NOT IN (SELECT phone FROM dnc)
                     AND $skipContacted
                     ORDER BY retry_after ASC, id ASC LIMIT 1"
                )->fetch();
            }
            if (!$row) {
                return null;
            }
            $st = $this->pdo->prepare(
                "UPDATE leads SET status='dialing', attempts=attempts+1, updated_at=datetime('now'),
                 retry_after=NULL, reserved_ext=NULL WHERE id=:id AND status IN ('new','retry')"
            );
            $st->execute([':id' => $row['id']]);
            if ($st->rowCount() === 0) {
                return null;
            }
            $row['status'] = 'dialing';
            $row['attempts'] = (int)$row['attempts'] + 1;
            return $row;
        });
    }

    /** @deprecated use nextDialable */
    public function nextNew(): ?array
    {
        return $this->nextDialable();
    }

    /** @return list<array<string,mixed>> */
    public function recent(int $limit = 30): array
    {
        $st = $this->pdo->prepare(
            "SELECT id, phone, name, status, attempts, last_error, channel, agent_ext,
                    connected_at, completed_at, retry_after, updated_at
             FROM leads ORDER BY id DESC LIMIT :n"
        );
        $st->bindValue(':n', $limit, \PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll();
    }

    public function addPhoneReturnId(string $phone, ?string $name = null, ?int $campaignId = null): ?int
    {
        $phone = self::normalizePhone($phone);
        if ($phone === null) {
            return null;
        }
        if ($this->isDnc($phone) || $this->hasCompletedDialogue($phone)) {
            return null;
        }
        $name = $name !== null ? trim($name) : null;
        if ($name === '') {
            $name = null;
        }
        $st = $this->pdo->prepare(
            "INSERT INTO leads(campaign_id, phone, name, status) VALUES(:c, :p, :n, 'new')"
        );
        try {
            $st->execute([
                ':c' => $campaignId === null ? 0 : $campaignId,
                ':p' => $phone,
                ':n' => $name,
            ]);
            return (int)$this->pdo->lastInsertId();
        } catch (\PDOException $e) {
            return null;
        }
    }

    public function addPhone(string $phone, ?string $name = null, ?int $campaignId = null): bool
    {
        return $this->addPhoneReturnId($phone, $name, $campaignId) !== null;
    }

    public function isDnc(string $phone): bool
    {
        $phone = self::normalizePhone($phone) ?? $phone;
        $st = $this->pdo->prepare('SELECT 1 FROM dnc WHERE phone=:p LIMIT 1');
        $st->execute([':p' => $phone]);
        return (bool)$st->fetchColumn();
    }

    /**
     * Has this phone already had a real conversation in any campaign?
     * Completed leads and leads with an operator assigned are never dialed again.
     */
    public function hasCompletedDialogue(string $phone): bool
    {
        $phone = self::normalizePhone($phone) ?? $phone;
        $st = $this->pdo->prepare(
            "SELECT 1 FROM leads
             WHERE phone=:p AND (status='completed' OR (agent_ext IS NOT NULL AND agent_ext != ''))
             LIMIT 1"
        );
        $st->execute([':p' => $phone]);
        return (bool)$st->fetchColumn();
    }

    public function addDnc(string $phone, ?string $reason = null): bool
    {
        $phone = self::normalizePhone($phone);
        if ($phone === null) {
            return false;
        }
        try {
            $st = $this->pdo->prepare('INSERT OR IGNORE INTO dnc(phone, reason) VALUES(:p, :r)');
            $st->execute([':p' => $phone, ':r' => $reason]);
            $this->pdo->prepare(
                "UPDATE leads SET status='dnc', last_error=:e, updated_at=datetime('now')
                 WHERE phone=:p AND status IN ('new','retry','dialing','connected')"
            )->execute([':p' => $phone, ':e' => 'стоп-лист' . ($reason ? ": $reason" : '')]);
            return true;
        } catch (\PDOException $e) {
            return false;
        }
    }

    /**
     * In-flight leads for a phone (before/while applying DNC).
     * @return list<array{id:int|string,channel:?string,uniqueid:?string,status:string}>
     */
    public function listInflightByPhone(string $phone): array
    {
        $phone = self::normalizePhone($phone) ?? $phone;
        $st = $this->pdo->prepare(
            "SELECT id, channel, uniqueid, status FROM leads
             WHERE phone=:p AND status IN ('dialing','connected')"
        );
        $st->execute([':p' => $phone]);
        return $st->fetchAll();
    }

    public function removeDnc(string $phone): bool
    {
        $phone = self::normalizePhone($phone);
        if ($phone === null) {
            return false;
        }
        $st = $this->pdo->prepare('DELETE FROM dnc WHERE phone=:p');
        $st->execute([':p' => $phone]);
        return $st->rowCount() > 0;
    }

    /** @return list<array<string,mixed>> */
    public function listDnc(int $limit = 100): array
    {
        $st = $this->pdo->prepare('SELECT id, phone, reason, created_at FROM dnc ORDER BY id DESC LIMIT :n');
        $st->bindValue(':n', $limit, \PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll();
    }

    public function countDnc(): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM dnc')->fetchColumn();
    }

    /** @return array{added:int,skipped:int,invalid:int} */
    public function importDncText(string $raw, ?string $reason = null): array
    {
        $added = 0;
        $skipped = 0;
        $invalid = 0;
        foreach (preg_split("/\r\n|\n|\r/", $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (preg_match('/^(phone|номер|tel)/iu', $line)) {
                continue;
            }
            $parts = preg_split('/[,;\t]/', $line) ?: [$line];
            $phoneRaw = trim((string)($parts[0] ?? ''));
            $norm = self::normalizePhone($phoneRaw);
            if ($norm === null) {
                $invalid++;
                continue;
            }
            $before = $this->isDnc($norm);
            if ($this->addDnc($norm, $reason ?? (trim((string)($parts[1] ?? '')) ?: null))) {
                $added += $before ? 0 : 1;
                $skipped += $before ? 1 : 0;
            } else {
                $invalid++;
            }
        }
        return ['added' => $added, 'skipped' => $skipped, 'invalid' => $invalid];
    }

    public function claimById(int $id): ?array
    {
        return $this->transaction(function () use ($id): ?array {
            $st = $this->pdo->prepare(
                "SELECT * FROM leads WHERE id=:id AND status IN ('new','retry')
                 AND (status != 'retry' OR retry_after IS NULL OR retry_after <= datetime('now'))
                 AND NOT EXISTS (
                     SELECT 1 FROM leads l2
                     WHERE l2.phone = leads.phone
                       AND (l2.status='completed' OR (l2.agent_ext IS NOT NULL AND l2.agent_ext != ''))
                 )"
            );
            $st->execute([':id' => $id]);
            $row = $st->fetch();
            if (!$row) {
                return null;
            }
            $up = $this->pdo->prepare(
                "UPDATE leads SET status='dialing', attempts=attempts+1, updated_at=datetime('now'),
                 retry_after=NULL, reserved_ext=NULL
                 WHERE id=:id AND status IN ('new','retry')"
            );
            $up->execute([':id' => $id]);
            if ($up->rowCount() === 0) {
                return null;
            }
            $row['status'] = 'dialing';
            $row['attempts'] = (int)$row['attempts'] + 1;
            return $row;
        });
    }

    public function mark(int $id, string $status, ?string $error = null, ?string $channel = null, ?string $agent = null): void
    {
        $sql = "UPDATE leads SET status=:s, updated_at=datetime('now')";
        $params = [':s' => $status, ':id' => $id];
        if ($error !== null) {
            $sql .= ', last_error=:e';
            $params[':e'] = $error;
        }
        if ($channel !== null) {
            $sql .= ', channel=:c';
            $params[':c'] = $channel;
        }
        if ($agent !== null) {
            $sql .= ', agent_ext=:a';
            $params[':a'] = $agent;
        }
        if ($status === 'connected') {
            $sql .= ", connected_at=COALESCE(connected_at, datetime('now'))";
        }
        if ($status === 'completed') {
            $sql .= ", completed_at=datetime('now')";
        }
        if (!in_array($status, ['dialing', 'connected'], true)) {
            $sql .= ', reserved_ext=NULL';
        }
        $sql .= ' WHERE id=:id';
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
    }

    public function countByStatus(): array
    {
        $rows = $this->pdo->query(
            "SELECT status, COUNT(*) AS c FROM leads GROUP BY status ORDER BY status"
        )->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[$r['status']] = (int)$r['c'];
        }
        return $out;
    }

    public function countDialing(?int $campaignId = null): int
    {
        if ($campaignId === null) {
            return (int)$this->pdo->query("SELECT COUNT(*) FROM leads WHERE status='dialing'")->fetchColumn();
        }
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM leads WHERE status='dialing' AND campaign_id=:c");
        $st->execute([':c' => $campaignId]);
        return (int)$st->fetchColumn();
    }

    /** Leads that still occupy a pacing slot (ringing or answered / in queue). */
    public function countInFlight(?int $campaignId = null): int
    {
        if ($campaignId === null) {
            return (int)$this->pdo->query(
                "SELECT COUNT(*) FROM leads WHERE status IN ('dialing','connected')"
            )->fetchColumn();
        }
        $st = $this->pdo->prepare(
            "SELECT COUNT(*) FROM leads WHERE status IN ('dialing','connected') AND campaign_id=:c"
        );
        $st->execute([':c' => $campaignId]);
        return (int)$st->fetchColumn();
    }

    /** In-flight leads of every campaign that rings this queue. */
    public function countInFlightOnQueue(string $queue): int
    {
        $st = $this->pdo->prepare(
            "SELECT COUNT(*) FROM leads l
             INNER JOIN campaigns c ON c.id = l.campaign_id
             WHERE l.status IN ('dialing','connected') AND c.queue = :q"
        );
        $st->execute([':q' => $queue]);
        return (int)$st->fetchColumn();
    }

    /**
     * In-flight leads that still need an operator (reserved_ext is set on assignment).
     * A lead pinned to an extension already removes that operator from the free list,
     * so counting it here as well would subtract the same operator twice.
     */
    public function countUnassignedInFlight(?int $campaignId = null): int
    {
        $sql = "SELECT COUNT(*) FROM leads
                WHERE status IN ('dialing','connected')
                  AND (reserved_ext IS NULL OR reserved_ext = '')";
        if ($campaignId === null) {
            return (int)$this->pdo->query($sql)->fetchColumn();
        }
        $st = $this->pdo->prepare($sql . ' AND campaign_id=:c');
        $st->execute([':c' => $campaignId]);
        return (int)$st->fetchColumn();
    }

    /** Unassigned in-flight leads of every campaign that rings this queue. */
    public function countUnassignedInFlightOnQueue(string $queue): int
    {
        $st = $this->pdo->prepare(
            "SELECT COUNT(*) FROM leads l
             INNER JOIN campaigns c ON c.id = l.campaign_id
             WHERE l.status IN ('dialing','connected')
               AND (l.reserved_ext IS NULL OR l.reserved_ext = '')
               AND c.queue = :q"
        );
        $st->execute([':q' => $queue]);
        return (int)$st->fetchColumn();
    }

    public function countByStatusForCampaign(int $campaignId): array
    {
        $st = $this->pdo->prepare(
            "SELECT status, COUNT(*) AS c FROM leads WHERE campaign_id=:c GROUP BY status"
        );
        $st->execute([':c' => $campaignId]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[$r['status']] = (int)$r['c'];
        }
        return $out;
    }

    /**
     * Campaign totals for the statistics modal.
     * АО = amd, НДЗ = noanswer/failed/retry, разговоры = connected/completed.
     *
     * @return array{by_status: array<string,int>, total:int, amd:int, ndz:int, talk:int}
     */
    public function campaignLeadSummary(int $campaignId, ?string $from = null, ?string $to = null, string $q = ''): array
    {
        [$where, $params] = $this->leadFilterWhere($campaignId, [], $from, $to, $q);
        $st = $this->pdo->prepare("SELECT status, COUNT(*) AS c FROM leads WHERE $where GROUP BY status");
        $st->execute($params);
        $by = [];
        foreach ($st->fetchAll() as $r) {
            $by[(string)$r['status']] = (int)$r['c'];
        }
        return [
            'by_status' => $by,
            'total' => array_sum($by),
            'amd' => $by['amd'] ?? 0,
            'ndz' => ($by['noanswer'] ?? 0) + ($by['failed'] ?? 0) + ($by['retry'] ?? 0),
            'talk' => ($by['connected'] ?? 0) + ($by['completed'] ?? 0),
        ];
    }

    /** @param list<string> $statuses */
    public function countCampaignLeads(
        int $campaignId,
        array $statuses = [],
        ?string $from = null,
        ?string $to = null,
        string $q = ''
    ): int {
        [$where, $params] = $this->leadFilterWhere($campaignId, $statuses, $from, $to, $q);
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM leads WHERE $where");
        $st->execute($params);
        return (int)$st->fetchColumn();
    }

    /**
     * @param list<string> $statuses
     * @return list<array<string,mixed>>
     */
    public function listCampaignLeads(
        int $campaignId,
        array $statuses = [],
        ?string $from = null,
        ?string $to = null,
        string $q = '',
        int $limit = 200
    ): array {
        [$where, $params] = $this->leadFilterWhere($campaignId, $statuses, $from, $to, $q);
        $sql = "SELECT id, phone, name, status, attempts, last_error, agent_ext,
                       created_at, updated_at, connected_at, completed_at
                FROM leads WHERE $where
                ORDER BY updated_at DESC, id DESC";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . max(1, $limit);
        }
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    /**
     * Shared WHERE clause for campaign lead filters.
     *
     * @param list<string> $statuses
     * @return array{0:string,1:array<string,string|int>}
     */
    private function leadFilterWhere(
        int $campaignId,
        array $statuses,
        ?string $from,
        ?string $to,
        string $q
    ): array {
        $allowed = ['new', 'dialing', 'connected', 'completed', 'noanswer', 'failed', 'retry', 'amd', 'dnc'];
        $where = ['campaign_id = :cid'];
        $params = [':cid' => $campaignId];
        if ($from !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $where[] = 'date(updated_at) >= :from';
            $params[':from'] = $from;
        }
        if ($to !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $where[] = 'date(updated_at) <= :to';
            $params[':to'] = $to;
        }
        $statuses = array_values(array_intersect($statuses, $allowed));
        if ($statuses !== []) {
            $ph = [];
            foreach ($statuses as $i => $status) {
                $key = ':st' . $i;
                $ph[] = $key;
                $params[$key] = $status;
            }
            $where[] = 'status IN (' . implode(',', $ph) . ')';
        }
        if ($q !== '') {
            $where[] = '(phone LIKE :q OR name LIKE :q)';
            $params[':q'] = '%' . $q . '%';
        }
        return [implode(' AND ', $where), $params];
    }

    public function resetStuckDialing(
        int $olderSeconds = 120,
        int $maxAttempts = 3,
        int $retryDelayMinutes = 30
    ): int {
        $st = $this->pdo->prepare(
            "SELECT l.id, l.campaign_id,
                    c.max_attempts AS c_max_attempts,
                    c.retry_delay_minutes AS c_retry_delay
             FROM leads l
             LEFT JOIN campaigns c ON c.id = l.campaign_id
             WHERE l.status='dialing' AND l.updated_at < datetime('now', :mod)"
        );
        $st->execute([':mod' => sprintf('-%d seconds', $olderSeconds)]);
        $rows = $st->fetchAll();
        $n = 0;
        foreach ($rows as $row) {
            $max = $row['c_max_attempts'] !== null ? (int)$row['c_max_attempts'] : $maxAttempts;
            $delay = $row['c_retry_delay'] !== null ? (int)$row['c_retry_delay'] : $retryDelayMinutes;
            $this->finishDialAttempt(
                (int)$row['id'],
                'noanswer',
                'завис в наборе',
                null,
                $max,
                $delay
            );
            $n++;
        }
        // A live conversation has no further DB writes. Do not close it after a few minutes.
        $stuckConnected = 3600;
        $st2 = $this->pdo->prepare(
            "SELECT id FROM leads
             WHERE status='connected' AND updated_at < datetime('now', :mod)"
        );
        $st2->execute([':mod' => sprintf('-%d seconds', $stuckConnected)]);
        foreach ($st2->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $this->pdo->prepare(
                "UPDATE leads SET status='completed', last_error='нет Hangup (stuck)',
                 completed_at=datetime('now'), updated_at=datetime('now')
                 WHERE id=:id AND status='connected'"
            )->execute([':id' => (int)$id]);
            $n++;
        }
        return $n;
    }

    /** Force retry queue for failed/noanswer (if attempts remain). */
    public function requeueRetryable(int $maxAttempts, int $retryDelayMinutes): int
    {
        $st = $this->pdo->prepare(
            "UPDATE leads SET status='retry',
             retry_after=datetime('now', :delay), updated_at=datetime('now')
             WHERE status IN ('noanswer','failed') AND attempts < :max"
        );
        $st->execute([
            ':delay' => sprintf('+%d minutes', max(1, $retryDelayMinutes)),
            ':max' => $maxAttempts,
        ]);
        return $st->rowCount();
    }

    /**
     * Import phones from CSV/text. Supports: phone OR phone,name (comma/semicolon).
     * @return array{added:int,skipped:int,invalid:int,preview:list<array{phone:string,name:?string}>}
     */
    public function importText(string $raw, ?int $campaignId = null, bool $previewOnly = false): array
    {
        $added = 0;
        $skipped = 0;
        $invalid = 0;
        $preview = [];
        $lines = preg_split("/\r\n|\n|\r/", $raw) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (preg_match('/^(phone|номер|tel)/iu', $line)) {
                continue;
            }
            $parts = str_getcsv($line, ',', '"', '\\');
            if (count($parts) < 2) {
                $parts = preg_split('/[,;\t]/', $line) ?: [$line];
            }
            $phoneRaw = trim((string)($parts[0] ?? ''));
            if ($phoneRaw === '') {
                continue;
            }
            $name = isset($parts[1]) ? trim((string)$parts[1]) : null;
            $norm = self::normalizePhone($phoneRaw);
            if ($norm === null) {
                $invalid++;
                continue;
            }
            if ($this->isDnc($norm) || $this->hasCompletedDialogue($norm)) {
                $skipped++;
                continue;
            }
            if (count($preview) < 20) {
                $preview[] = ['phone' => $norm, 'name' => $name];
            }
            if ($previewOnly) {
                $added++;
                continue;
            }
            if ($this->addPhone($norm, $name, $campaignId)) {
                $added++;
            } else {
                $skipped++;
            }
        }
        return ['added' => $added, 'skipped' => $skipped, 'invalid' => $invalid, 'preview' => $preview];
    }

    // ─── Campaigns ───────────────────────────────────────────────

    /** @param array<string,mixed> $data */
    public function createCampaign(array $data): int
    {
        $st = $this->pdo->prepare(
            "INSERT INTO campaigns(
                name, mode, queue, members_json, dial_ratio, max_concurrent, max_attempts,
                retry_delay_minutes, ring_timeout_ms, wrapup_seconds, caller_id, caller_name, amd_enabled,
                schedule_json, status, updated_at
             ) VALUES (
                :name, :mode, :queue, :members, :ratio, :maxc, :maxa,
                :retry, :ring, :wrapup, :cid, :cname, :amd, :sched, :status, datetime('now')
             )"
        );
        $st->execute([
            ':name' => (string)($data['name'] ?? 'Кампания'),
            ':mode' => self::normalizeMode((string)($data['mode'] ?? 'manager')),
            ':queue' => (string)($data['queue'] ?? ''),
            ':members' => json_encode(array_values($data['members'] ?? []), JSON_UNESCAPED_UNICODE),
            ':ratio' => max(1.0, min(5.0, (float)($data['dial_ratio'] ?? 1.0))),
            ':maxc' => max(1, min(20, (int)($data['max_concurrent'] ?? 3))),
            ':maxa' => max(1, min(10, (int)($data['max_attempts'] ?? 3))),
            ':retry' => max(1, min(1440, (int)($data['retry_delay_minutes'] ?? 30))),
            ':ring' => max(5000, min(120000, (int)($data['ring_timeout_ms'] ?? 35000))),
            ':wrapup' => max(0, min(600, (int)($data['wrapup_seconds'] ?? 3))),
            ':cid' => (string)($data['caller_id'] ?? ''),
            ':cname' => (string)($data['caller_name'] ?? ''),
            ':amd' => !empty($data['amd_enabled']) ? 1 : 0,
            ':sched' => json_encode($data['schedule'] ?? self::defaultSchedule(), JSON_UNESCAPED_UNICODE),
            ':status' => (string)($data['status'] ?? 'ready'),
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public function updateCampaign(int $id, array $data): bool
    {
        $cur = $this->getCampaign($id);
        if (!$cur) {
            return false;
        }
        $members = $data['members'] ?? json_decode((string)$cur['members_json'], true);
        $schedule = $data['schedule'] ?? json_decode((string)$cur['schedule_json'], true);
        $st = $this->pdo->prepare(
            "UPDATE campaigns SET
                name=:name, mode=:mode, queue=:queue, members_json=:members,
                dial_ratio=:ratio, max_concurrent=:maxc, max_attempts=:maxa,
                retry_delay_minutes=:retry, ring_timeout_ms=:ring,
                wrapup_seconds=:wrapup,
                caller_id=:cid, caller_name=:cname, amd_enabled=:amd,
                schedule_json=:sched, status=COALESCE(:status, status),
                updated_at=datetime('now')
             WHERE id=:id"
        );
        $st->execute([
            ':id' => $id,
            ':name' => (string)($data['name'] ?? $cur['name']),
            ':mode' => self::normalizeMode((string)($data['mode'] ?? $cur['mode'])),
            ':queue' => (string)($data['queue'] ?? $cur['queue']),
            ':members' => json_encode(array_values(is_array($members) ? $members : []), JSON_UNESCAPED_UNICODE),
            ':ratio' => max(1.0, min(5.0, (float)($data['dial_ratio'] ?? $cur['dial_ratio']))),
            ':maxc' => max(1, min(20, (int)($data['max_concurrent'] ?? $cur['max_concurrent']))),
            ':maxa' => max(1, min(10, (int)($data['max_attempts'] ?? $cur['max_attempts']))),
            ':retry' => max(1, min(1440, (int)($data['retry_delay_minutes'] ?? $cur['retry_delay_minutes']))),
            ':ring' => max(5000, min(120000, (int)($data['ring_timeout_ms'] ?? $cur['ring_timeout_ms']))),
            ':wrapup' => max(0, min(600, (int)($data['wrapup_seconds'] ?? $cur['wrapup_seconds']))),
            ':cid' => (string)($data['caller_id'] ?? $cur['caller_id']),
            ':cname' => (string)($data['caller_name'] ?? $cur['caller_name']),
            ':amd' => array_key_exists('amd_enabled', $data)
                ? (!empty($data['amd_enabled']) ? 1 : 0)
                : (int)$cur['amd_enabled'],
            ':sched' => json_encode(is_array($schedule) ? $schedule : self::defaultSchedule(), JSON_UNESCAPED_UNICODE),
            ':status' => isset($data['status']) ? (string)$data['status'] : null,
        ]);
        return true;
    }

    public function setCampaignStatus(int $id, string $status): bool
    {
        $allowed = ['draft', 'ready', 'running', 'paused', 'archived'];
        if (!in_array($status, $allowed, true)) {
            return false;
        }
        $st = $this->pdo->prepare(
            "UPDATE campaigns SET status=:s, updated_at=datetime('now') WHERE id=:id"
        );
        $st->execute([':s' => $status, ':id' => $id]);
        return $st->rowCount() > 0;
    }

    /**
     * Delete a campaign with its leads. Refused while calls are still up:
     * the worker would keep dialing channels nobody tracks any more.
     */
    public function deleteCampaign(int $id): bool
    {
        return $this->transaction(function () use ($id): bool {
            if ($this->countInFlight($id) > 0) {
                return false;
            }
            $this->pdo->prepare('DELETE FROM leads WHERE campaign_id=:id')->execute([':id' => $id]);
            $st = $this->pdo->prepare('DELETE FROM campaigns WHERE id=:id');
            $st->execute([':id' => $id]);
            return $st->rowCount() > 0;
        });
    }

    /** @return array<string,mixed>|null */
    public function getCampaign(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM campaigns WHERE id=:id');
        $st->execute([':id' => $id]);
        $row = $st->fetch();
        return $row ?: null;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listCampaigns(): array
    {
        $rows = $this->pdo->query(
            "SELECT * FROM campaigns WHERE status != 'archived' ORDER BY id DESC"
        )->fetchAll();
        $statsByCampaign = $this->countByStatusGrouped();
        $out = [];
        foreach ($rows as $r) {
            $cid = (int)$r['id'];
            $stats = $statsByCampaign[$cid] ?? [];
            $r['leads_total'] = array_sum($stats);
            $r['leads'] = $stats;
            $r['members'] = json_decode((string)$r['members_json'], true) ?: [];
            $r['schedule'] = json_decode((string)$r['schedule_json'], true) ?: self::defaultSchedule();
            $r['in_schedule'] = self::isInSchedule($r['schedule']);
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Lead counts per campaign, fetched with a single query (avoids N+1 in listCampaigns).
     *
     * @return array<int, array<string, int>>
     */
    private function countByStatusGrouped(): array
    {
        $out = [];
        $rows = $this->pdo->query(
            "SELECT campaign_id, status, COUNT(*) AS c FROM leads GROUP BY campaign_id, status"
        )->fetchAll();
        foreach ($rows as $r) {
            $out[(int)$r['campaign_id']][(string)$r['status']] = (int)$r['c'];
        }
        return $out;
    }

    public function hasRunningCampaigns(): bool
    {
        return (int)$this->pdo->query(
            "SELECT COUNT(*) FROM campaigns WHERE status='running'"
        )->fetchColumn() > 0;
    }

    public function hasCampaigns(): bool
    {
        return (int)$this->pdo->query(
            "SELECT COUNT(*) FROM campaigns WHERE status != 'archived'"
        )->fetchColumn() > 0;
    }

    /** @return list<array<string,mixed>> */
    public function listRunnableCampaigns(): array
    {
        $rows = $this->pdo->query(
            "SELECT * FROM campaigns WHERE status='running' ORDER BY id ASC"
        )->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $r['members'] = json_decode((string)$r['members_json'], true) ?: [];
            $r['schedule'] = json_decode((string)$r['schedule_json'], true) ?: self::defaultSchedule();
            if (!self::isInSchedule($r['schedule'])) {
                continue;
            }
            $out[] = $r;
        }
        return $out;
    }

    /** @return array{days:list<int>,start:string,end:string,timezone:string} */
    public static function defaultSchedule(): array
    {
        return [
            'days' => [1, 2, 3, 4, 5],
            'start' => '09:00',
            'end' => '20:00',
            'timezone' => 'Europe/Moscow',
        ];
    }

    public static function normalizeMode(string $mode): string
    {
        $mode = strtolower(trim($mode));
        return in_array($mode, ['informant', 'robot', 'manager'], true) ? $mode : 'manager';
    }

    /** @param array<string,mixed> $schedule */
    public static function isInSchedule(array $schedule): bool
    {
        $tzName = (string)($schedule['timezone'] ?? 'Europe/Moscow');
        try {
            $tz = new \DateTimeZone($tzName);
        } catch (\Throwable $e) {
            $tz = new \DateTimeZone('Europe/Moscow');
        }
        $now = new \DateTimeImmutable('now', $tz);
        $isoDay = (int)$now->format('N'); // 1=Mon .. 7=Sun
        $days = $schedule['days'] ?? [1, 2, 3, 4, 5];
        if (!is_array($days) || !in_array($isoDay, array_map('intval', $days), true)) {
            return false;
        }
        $start = (string)($schedule['start'] ?? '09:00');
        $end = (string)($schedule['end'] ?? '20:00');
        if (!preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end)) {
            return true;
        }
        $cur = $now->format('H:i');
        if ($start <= $end) {
            return $cur >= $start && $cur <= $end;
        }
        // overnight window
        return $cur >= $start || $cur <= $end;
    }

    public function clearCompleted(): int
    {
        $n = (int)$this->pdo->query(
            "SELECT COUNT(*) FROM leads WHERE status IN ('completed','failed','noanswer','amd','dnc')"
        )->fetchColumn();
        $this->pdo->exec("DELETE FROM leads WHERE status IN ('completed','failed','noanswer','amd','dnc')");
        return $n;
    }

    public static function normalizePhone(string $raw): ?string
    {
        $d = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($d) === 11 && $d[0] === '8') {
            $d = '7' . substr($d, 1);
        }
        if (strlen($d) === 10) {
            $d = '7' . $d;
        }
        if (!preg_match('/^7\d{10}$/', $d)) {
            return null;
        }
        return $d;
    }
}
