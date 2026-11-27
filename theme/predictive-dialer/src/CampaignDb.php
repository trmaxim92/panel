<?php
declare(strict_types=1);

namespace PredictiveDialerDev;

final class CampaignDb
{
    private \PDO $pdo;

    public function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $this->pdo = new \PDO('sqlite:' . $dbPath, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        $schema = file_get_contents(dirname(__DIR__) . '/sql/schema.sql');
        $this->pdo->exec($schema ?: '');
        $cols = $this->pdo->query('PRAGMA table_info(leads)')->fetchAll();
        $names = array_column($cols, 'name');
        foreach ([
            'action_id' => 'TEXT',
            'uniqueid' => 'TEXT',
            'completed_at' => 'TEXT',
            'retry_after' => 'TEXT',
            'name' => 'TEXT',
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
    }

    public function setMeta(int $id, string $actionId): void
    {
        $st = $this->pdo->prepare(
            "UPDATE leads SET action_id=:a, updated_at=datetime('now') WHERE id=:id"
        );
        $st->execute([':a' => $actionId, ':id' => $id]);
    }

    public function setUniqueId(int $id, string $uniqueid, ?string $channel = null): void
    {
        $st = $this->pdo->prepare(
            "UPDATE leads SET uniqueid=:u, channel=COALESCE(:c, channel), updated_at=datetime('now') WHERE id=:id"
        );
        $st->execute([':u' => $uniqueid, ':c' => $channel, ':id' => $id]);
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
        $st = $this->pdo->prepare("SELECT id FROM leads WHERE uniqueid=:u ORDER BY id DESC LIMIT 1");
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

    public function markCompletedByUniqueId(string $uniqueid): ?int
    {
        $id = $this->findIdByUniqueId($uniqueid);
        if ($id === null) {
            return null;
        }
        $st = $this->pdo->prepare(
            "UPDATE leads SET status='completed', completed_at=datetime('now'), updated_at=datetime('now')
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
        $attempts = (int)$row['attempts'];
        $finalStatuses = ['noanswer', 'failed', 'amd'];
        if (in_array($resultStatus, $finalStatuses, true) && $attempts < $maxAttempts) {
            $st = $this->pdo->prepare(
                "UPDATE leads SET status='retry', last_error=:e, channel=:c,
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
    public function nextDialable(): ?array
    {
        $this->pdo->beginTransaction();
        // scrub any new/retry that landed on DNC
        $this->pdo->exec(
            "UPDATE leads SET status='dnc', last_error='стоп-лист', updated_at=datetime('now')
             WHERE status IN ('new','retry') AND phone IN (SELECT phone FROM dnc)"
        );
        $row = $this->pdo->query(
            "SELECT * FROM leads WHERE status='new'
             AND phone NOT IN (SELECT phone FROM dnc)
             ORDER BY id ASC LIMIT 1"
        )->fetch();
        if (!$row) {
            $row = $this->pdo->query(
                "SELECT * FROM leads WHERE status='retry' AND retry_after <= datetime('now')
                 AND phone NOT IN (SELECT phone FROM dnc)
                 ORDER BY retry_after ASC, id ASC LIMIT 1"
            )->fetch();
        }
        if (!$row) {
            $this->pdo->commit();
            return null;
        }
        $st = $this->pdo->prepare(
            "UPDATE leads SET status='dialing', attempts=attempts+1, updated_at=datetime('now'),
             retry_after=NULL WHERE id=:id AND status IN ('new','retry')"
        );
        $st->execute([':id' => $row['id']]);
        if ($st->rowCount() === 0) {
            $this->pdo->commit();
            return null;
        }
        $this->pdo->commit();
        $row['status'] = 'dialing';
        $row['attempts'] = (int)$row['attempts'] + 1;
        return $row;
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

    public function addPhone(string $phone, ?string $name = null): bool
    {
        return $this->addPhoneReturnId($phone, $name) !== null;
    }

    public function addPhoneReturnId(string $phone, ?string $name = null): ?int
    {
        $phone = self::normalizePhone($phone);
        if ($phone === null) {
            return null;
        }
        if ($this->isDnc($phone)) {
            return null;
        }
        $name = $name !== null ? trim($name) : null;
        if ($name === '') {
            $name = null;
        }
        $st = $this->pdo->prepare("INSERT INTO leads(phone, name, status) VALUES(:p, :n, 'new')");
        try {
            $st->execute([':p' => $phone, ':n' => $name]);
            return (int)$this->pdo->lastInsertId();
        } catch (\PDOException $e) {
            return null;
        }
    }

    public function isDnc(string $phone): bool
    {
        $phone = self::normalizePhone($phone) ?? $phone;
        $st = $this->pdo->prepare('SELECT 1 FROM dnc WHERE phone=:p LIMIT 1');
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
                 WHERE phone=:p AND status IN ('new','retry','dialing')"
            )->execute([':p' => $phone, ':e' => 'стоп-лист' . ($reason ? ": $reason" : '')]);
            return true;
        } catch (\PDOException $e) {
            return false;
        }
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
        $this->pdo->beginTransaction();
        $st = $this->pdo->prepare("SELECT * FROM leads WHERE id=:id AND status IN ('new','retry')");
        $st->execute([':id' => $id]);
        $row = $st->fetch();
        if (!$row) {
            $this->pdo->commit();
            return null;
        }
        if ($row['status'] === 'retry' && !empty($row['retry_after']) && $row['retry_after'] > date('Y-m-d H:i:s')) {
            $this->pdo->commit();
            return null;
        }
        $up = $this->pdo->prepare(
            "UPDATE leads SET status='dialing', attempts=attempts+1, updated_at=datetime('now'), retry_after=NULL
             WHERE id=:id AND status IN ('new','retry')"
        );
        $up->execute([':id' => $id]);
        if ($up->rowCount() === 0) {
            $this->pdo->commit();
            return null;
        }
        $this->pdo->commit();
        $row['status'] = 'dialing';
        $row['attempts'] = (int)$row['attempts'] + 1;
        return $row;
    }

    public function mark(int $id, string $status, ?string $error = null, ?string $channel = null, ?string $agent = null): void
    {
        $sql = "UPDATE leads SET status=:s, last_error=:e, channel=:c, agent_ext=:a, updated_at=datetime('now')";
        if ($status === 'connected') {
            $sql .= ", connected_at=datetime('now')";
        }
        if ($status === 'completed') {
            $sql .= ", completed_at=datetime('now')";
        }
        $sql .= " WHERE id=:id";
        $st = $this->pdo->prepare($sql);
        $st->execute([
            ':s' => $status,
            ':e' => $error,
            ':c' => $channel,
            ':a' => $agent,
            ':id' => $id,
        ]);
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

    public function countDialing(): int
    {
        return (int)$this->pdo->query("SELECT COUNT(*) FROM leads WHERE status='dialing'")->fetchColumn();
    }

    public function resetStuckDialing(int $olderSeconds = 120): int
    {
        $st = $this->pdo->prepare(
            "UPDATE leads SET status='noanswer', last_error='завис в наборе', updated_at=datetime('now')
             WHERE status='dialing' AND updated_at < datetime('now', :mod)"
        );
        $st->execute([':mod' => sprintf('-%d seconds', $olderSeconds)]);
        return $st->rowCount();
    }

    /** Force retry queue for failed/noanswer (if attempts remain). */
    public function requeueRetryable(int $maxAttempts, int $retryDelayMinutes): int
    {
        $st = $this->pdo->prepare(
            "UPDATE leads SET status='retry',
             retry_after=datetime('now', :delay), updated_at=datetime('now')
             WHERE status IN ('noanswer','failed','amd') AND attempts < :max"
        );
        $st->execute([
            ':delay' => sprintf('+%d minutes', max(1, $retryDelayMinutes)),
            ':max' => $maxAttempts,
        ]);
        return $st->rowCount();
    }

    /**
     * Import phones from CSV/text. Supports: phone OR phone,name (comma/semicolon).
     * @return array{added:int,skipped:int,invalid:int}
     */
    public function importText(string $raw): array
    {
        $added = 0;
        $skipped = 0;
        $invalid = 0;
        $lines = preg_split("/\r\n|\n|\r/", $raw) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            // skip header
            if (preg_match('/^(phone|номер|tel)/iu', $line)) {
                continue;
            }
            $parts = preg_split('/[,;\t]/', $line) ?: [$line];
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
            if ($this->isDnc($norm)) {
                $skipped++;
                continue;
            }
            if ($this->addPhone($norm, $name)) {
                $added++;
            } else {
                $skipped++;
            }
        }
        return ['added' => $added, 'skipped' => $skipped, 'invalid' => $invalid];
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
