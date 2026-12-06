<?php
declare(strict_types=1);

use PredictiveDialerDev\CampaignDb;

final class CampaignDbTest
{
    private string $dbPath;
    private CampaignDb $db;

    public function __construct()
    {
        $this->dbPath = sys_get_temp_dir() . '/pd_test_' . bin2hex(random_bytes(4)) . '.db';
        $this->db = new CampaignDb($this->dbPath);
    }

    public function __destruct()
    {
        @unlink($this->dbPath);
    }

    public function run(): void
    {
        echo "== CampaignDbTest ==\n";
        $this->testNormalizePhone();
        $this->testAddAndClaim();
        $this->testFinishDialAttemptRetryThenFinal();
        $this->testImportText();
        $this->testMarkCompletedByUniqueId();
        $this->testRequeueAndClear();
        $this->testNextDialablePrefersNewThenRetry();
        $this->testResetStuckDialing();
        $this->testMarkPreservesChannel();
        $this->testDuplicateBlockedWhileRetryOrConnected();
        $this->testCountInFlight();
        $this->testSecondFinishDoesNotResetRetry();
        $this->testSchemaVersionStamped();
        $this->testTransactionRollsBackOnFailure();
        $this->testListCampaignsAggregatesLeads();
        $this->testResetStuckHonoursCampaignLimits();
        $this->testCountUnassignedInFlight();
        $this->testDeleteCampaignRefusedWhileInFlight();
        $this->testContactedPhoneIsNotDialedAgain();
        $this->testUpdateCampaignParameters();
    }

    private function testNormalizePhone(): void
    {
        Assert::same('79001234567', CampaignDb::normalizePhone('8 (900) 123-45-67'), '8→7 normalize');
        Assert::same('79001234567', CampaignDb::normalizePhone('9001234567'), '10 digits → 7');
        Assert::same('79001234567', CampaignDb::normalizePhone('+7 900 123 45 67'), '+7 normalize');
        Assert::same(null, CampaignDb::normalizePhone('12345'), 'too short → null');
        Assert::same(null, CampaignDb::normalizePhone('abc'), 'letters → null');
    }

    private function testAddAndClaim(): void
    {
        $id = $this->db->addPhoneReturnId('79001110001');
        Assert::notNull($id, 'addPhoneReturnId');
        Assert::true($this->db->addPhone('79001110001') === false, 'duplicate new phone skipped');
        $lead = $this->db->claimById((int)$id);
        Assert::notNull($lead, 'claimById');
        Assert::same('dialing', $lead['status'] ?? null, 'claimed → dialing');
        Assert::same(1, (int)($lead['attempts'] ?? 0), 'attempts=1 after claim');
        Assert::same(null, $this->db->claimById((int)$id), 'cannot reclaim dialing lead');
    }

    private function testFinishDialAttemptRetryThenFinal(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79001110002');
        $this->db->claimById($id); // attempts=1
        $r = $this->db->finishDialAttempt($id, 'noanswer', 'timeout', null, 3, 1);
        Assert::same('retry', $r, 'first noanswer → retry');
        $lead = $this->db->getLead($id);
        Assert::same('retry', $lead['status'] ?? null, 'status retry');
        Assert::notNull($lead['retry_after'] ?? null, 'retry_after set');

        // force retry ready
        $pdo = new PDO('sqlite:' . $this->dbPath);
        $pdo->exec("UPDATE leads SET retry_after=datetime('now', '-1 minute') WHERE id=$id");
        $again = $this->db->claimById($id);
        Assert::notNull($again, 'claim retry-ready');
        Assert::same(2, (int)($again['attempts'] ?? 0), 'attempts=2');

        $this->db->finishDialAttempt($id, 'failed', 'err', null, 2, 1);
        $lead = $this->db->getLead($id);
        Assert::same('failed', $lead['status'] ?? null, 'at max attempts → failed (not retry)');
    }

    private function testImportText(): void
    {
        $db = new CampaignDb(sys_get_temp_dir() . '/pd_imp_' . bin2hex(random_bytes(3)) . '.db');
        $res = $db->importText("phone,name\n79002220001,Ivan\n89002220002\nbad\n#comment\n79002220001\n");
        Assert::same(2, $res['added'], 'import added 2');
        Assert::same(1, $res['skipped'], 'duplicate skipped');
        Assert::same(1, $res['invalid'], 'invalid counted');
        @unlink(sys_get_temp_dir() . '/pd_imp_*.db');
    }

    private function testMarkCompletedByUniqueId(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79001110003');
        $this->db->claimById($id);
        $this->db->mark($id, 'connected', null, 'Local/x');
        $this->db->setUniqueId($id, 'uid-10003', 'Local/x');
        $done = $this->db->markCompletedByUniqueId('uid-10003');
        Assert::same($id, $done, 'completed by uniqueid');
        Assert::same('completed', $this->db->getLead($id)['status'] ?? null, 'status completed');
        Assert::same(null, $this->db->markCompletedByUniqueId('missing'), 'unknown uniqueid');
    }

    private function testRequeueAndClear(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79001110004');
        $this->db->claimById($id);
        $this->db->mark($id, 'noanswer', 'reason=3', null);
        $pdo = new PDO('sqlite:' . $this->dbPath);
        $pdo->exec("UPDATE leads SET attempts=1 WHERE id=$id");
        $n = $this->db->requeueRetryable(3, 1);
        Assert::true($n >= 1, 'requeueRetryable >=1');
        Assert::same('retry', $this->db->getLead($id)['status'] ?? null, 'noanswer → retry');

        $idAmd = (int)$this->db->addPhoneReturnId('79001110041');
        $this->db->claimById($idAmd);
        $this->db->mark($idAmd, 'amd', 'MACHINE', null);
        $this->db->requeueRetryable(3, 1);
        Assert::same('amd', $this->db->getLead($idAmd)['status'] ?? null, 'amd is not requeued');

        $id2 = (int)$this->db->addPhoneReturnId('79001110005');
        $this->db->claimById($id2);
        $this->db->mark($id2, 'completed');
        $cleared = $this->db->clearCompleted();
        Assert::true($cleared >= 1, 'clearCompleted removed rows');
    }

    private function testNextDialablePrefersNewThenRetry(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_ord_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $a = (int)$db->addPhoneReturnId('79003330001');
        $b = (int)$db->addPhoneReturnId('79003330002');
        // make B a ready retry, A stays new — new should win first
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->exec("UPDATE leads SET status='retry', retry_after=datetime('now','-1 minute'), attempts=1 WHERE id=$b");
        $first = $db->nextDialable();
        Assert::same($a, (int)($first['id'] ?? 0), 'new before retry');
        $second = $db->nextDialable();
        Assert::same($b, (int)($second['id'] ?? 0), 'then ready retry');
        @unlink($dbPath);
    }

    private function testResetStuckDialing(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79001110006');
        $this->db->claimById($id); // attempts=1, max=3 → should retry
        $pdo = new PDO('sqlite:' . $this->dbPath);
        $pdo->exec("UPDATE leads SET updated_at=datetime('now','-10 minutes') WHERE id=$id");
        $n = $this->db->resetStuckDialing(60, 3, 1);
        Assert::true($n >= 1, 'stuck dialing reset');
        Assert::same('retry', $this->db->getLead($id)['status'] ?? null, 'stuck → retry when attempts remain');

        $id2 = (int)$this->db->addPhoneReturnId('79001110007');
        $this->db->claimById($id2);
        $pdo->exec("UPDATE leads SET attempts=3, updated_at=datetime('now','-10 minutes') WHERE id=$id2");
        $this->db->resetStuckDialing(60, 3, 1);
        Assert::same('noanswer', $this->db->getLead($id2)['status'] ?? null, 'stuck at max → noanswer');
    }

    private function testMarkPreservesChannel(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79001110008');
        $this->db->claimById($id);
        $this->db->mark($id, 'dialing', null, 'Local/79001110008@outgoing/n');
        $this->db->mark($id, 'connected', 'AMD=HUMAN', null);
        Assert::same(
            'Local/79001110008@outgoing/n',
            $this->db->getLead($id)['channel'] ?? null,
            'null channel arg must not wipe'
        );
    }

    private function testDuplicateBlockedWhileRetryOrConnected(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79001110009');
        $this->db->claimById($id);
        $this->db->finishDialAttempt($id, 'noanswer', 'x', null, 3, 1);
        Assert::same('retry', $this->db->getLead($id)['status'] ?? null, 'retry status');
        Assert::same(null, $this->db->addPhoneReturnId('79001110009'), 'no dup while retry');

        $id2 = (int)$this->db->addPhoneReturnId('79001110010');
        $this->db->claimById($id2);
        $this->db->mark($id2, 'connected', null, 'Local/x');
        Assert::same(null, $this->db->addPhoneReturnId('79001110010'), 'no dup while connected');
    }

    private function testCountInFlight(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_inflight_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $a = (int)$db->addPhoneReturnId('79001110011');
        $b = (int)$db->addPhoneReturnId('79001110012');
        $db->claimById($a);
        $db->claimById($b);
        $db->mark($b, 'connected', null, 'Local/b');
        Assert::same(1, $db->countDialing(), 'one dialing');
        Assert::same(2, $db->countInFlight(), 'dialing+connected');
        @unlink($dbPath);
    }

    private function testSecondFinishDoesNotResetRetry(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79001110013');
        $this->db->claimById($id);
        $this->db->setReserved($id, '204');
        $this->db->finishDialAttempt($id, 'noanswer', 'first', null, 3, 30);
        $lead = $this->db->getLead($id);
        Assert::same('retry', $lead['status'] ?? null, 'first miss waits');
        Assert::same(null, $lead['reserved_ext'] ?? null, 'reservation dropped with the attempt');
        $again = $this->db->finishDialAttempt($id, 'noanswer', 'second', null, 3, 30);
        Assert::same('retry', $again, 'already waiting');
        Assert::same('first', $this->db->getLead($id)['last_error'] ?? null, 'retry reason is not rewritten');
    }

    private function testSchemaVersionStamped(): void
    {
        $pdo = new PDO('sqlite:' . $this->dbPath);
        $version = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
        Assert::true($version > 0, 'schema version is stamped (migrations run once)');
    }

    private function testTransactionRollsBackOnFailure(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_tx_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $id = (int)$db->addPhoneReturnId('79005550001');

        $ref = new ReflectionClass(CampaignDb::class);
        $tx = $ref->getMethod('transaction');
        $tx->setAccessible(true);

        $threw = false;
        try {
            $tx->invoke($db, static function (): void {
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $e) {
            $threw = true;
        }
        Assert::true($threw, 'transaction rethrows the original exception');

        // A dangling BEGIN IMMEDIATE would lock the database for the second connection.
        $pdo2 = new PDO('sqlite:' . $dbPath);
        $pdo2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $writable = true;
        try {
            $pdo2->exec("UPDATE leads SET name='after-rollback' WHERE id=" . $id);
        } catch (Throwable $e) {
            $writable = false;
        }
        Assert::true($writable, 'no dangling transaction lock after rollback');
        Assert::same('after-rollback', $db->getLead($id)['name'] ?? null, 'row is readable after rollback');

        @unlink($dbPath);
    }

    private function testListCampaignsAggregatesLeads(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_lc_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $c1 = $db->createCampaign(['name' => 'A', 'max_attempts' => 3]);
        $c2 = $db->createCampaign(['name' => 'B']);
        $db->addPhoneReturnId('79006660001', null, $c1);
        $db->addPhoneReturnId('79006660002', null, $c1);
        $db->addPhoneReturnId('79006660003', null, $c2);

        $byId = [];
        foreach ($db->listCampaigns() as $row) {
            $byId[(int)$row['id']] = $row;
        }
        Assert::same(2, (int)($byId[$c1]['leads_total'] ?? -1), 'campaign A leads_total');
        Assert::same(1, (int)($byId[$c2]['leads_total'] ?? -1), 'campaign B leads_total');
        Assert::same(2, (int)($byId[$c1]['leads']['new'] ?? 0), 'campaign A new count');
        @unlink($dbPath);
    }

    private function testResetStuckHonoursCampaignLimits(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_stuck_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $campaign = $db->createCampaign(['name' => 'Strict', 'max_attempts' => 1]);
        $id = (int)$db->addPhoneReturnId('79007770001', null, $campaign);
        $db->claimById($id); // attempts=1

        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->exec("UPDATE leads SET updated_at=datetime('now','-10 minutes') WHERE id=" . $id);

        // Defaults (3/30) must NOT override the campaign's own max_attempts=1.
        $n = $db->resetStuckDialing(60, 3, 30);
        Assert::true($n >= 1, 'stuck lead processed');
        Assert::same(
            'noanswer',
            $db->getLead($id)['status'] ?? null,
            'campaign max_attempts=1 → terminal noanswer (not retry)'
        );
        @unlink($dbPath);
    }

    private function testCountUnassignedInFlight(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_unassigned_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $camp = $db->createCampaign(['name' => 'U', 'queue' => 'QUEUE-U']);
        $ringing = (int)$db->addPhoneReturnId('79009990001', null, $camp);
        $talking = (int)$db->addPhoneReturnId('79009990002', null, $camp);
        $db->claimById($ringing);
        $db->claimById($talking);
        $db->mark($talking, 'connected', null, 'Local/t;2');
        $db->setReserved($talking, '204');

        Assert::same(2, $db->countInFlight(), 'ringing + talking both occupy a slot');
        Assert::same(1, $db->countUnassignedInFlight(), 'only the ringing lead waits for an operator');
        Assert::same(1, $db->countUnassignedInFlight($camp), 'campaign scope');
        Assert::same(1, $db->countUnassignedInFlightOnQueue('QUEUE-U'), 'queue scope');
        Assert::same(0, $db->countUnassignedInFlightOnQueue('QUEUE-OTHER'), 'other queue is not affected');
        @unlink($dbPath);
    }

    private function testDeleteCampaignRefusedWhileInFlight(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_del_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $camp = $db->createCampaign(['name' => 'Del', 'queue' => 'QUEUE-DEL']);
        $id = (int)$db->addPhoneReturnId('79008887771', null, $camp);
        $db->claimById($id);

        Assert::same(false, $db->deleteCampaign($camp), 'campaign with a dialing lead is not deleted');
        Assert::notNull($db->getCampaign($camp), 'campaign still exists');
        Assert::notNull($db->getLead($id), 'lead survives the refused delete');

        $db->completeLead($id);
        Assert::same(true, $db->deleteCampaign($camp), 'idle campaign is deleted');
        Assert::same(null, $db->getLead($id), 'leads are removed with the campaign');
        @unlink($dbPath);
    }

    private function testContactedPhoneIsNotDialedAgain(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_contacted_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $a = $db->createCampaign(['name' => 'A']);
        $b = $db->createCampaign(['name' => 'B']);
        $phone = '79007770002';

        $id = (int)$db->addPhoneReturnId($phone, null, $a);
        $db->claimById($id);
        $db->mark($id, 'connected');
        $db->setAgent($id, '207');
        $db->completeLead($id);

        Assert::true($db->hasCompletedDialogue($phone), 'dialogue is remembered');
        Assert::same(null, $db->addPhoneReturnId($phone, null, $b), 'contacted phone is not added again');

        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->exec("INSERT INTO leads(campaign_id, phone, status) VALUES($b, '$phone', 'new')");
        Assert::same(null, $db->nextDialable($b), 'contacted phone is not dialed again');
        @unlink($dbPath);
    }

    private function testUpdateCampaignParameters(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_update_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $id = $db->createCampaign([
            'name' => 'Old',
            'queue' => 'QUEUE-OLD',
            'members' => ['204'],
            'dial_ratio' => 2.0,
            'wrapup_seconds' => 5,
        ]);

        $ok = $db->updateCampaign($id, [
            'name' => 'New',
            'mode' => 'robot',
            'queue' => 'QUEUE-NEW',
            'members' => ['207'],
            'dial_ratio' => 1.0,
            'max_concurrent' => 1,
            'max_attempts' => 2,
            'retry_delay_minutes' => 10,
            'wrapup_seconds' => 7,
            'caller_id' => '79016201419',
            'caller_name' => 'Sales',
            'amd_enabled' => true,
            'schedule' => ['days' => [1, 2], 'start' => '10:00', 'end' => '18:00', 'timezone' => 'Europe/Moscow'],
        ]);
        Assert::same(true, $ok, 'campaign update returns true');

        $camp = $db->getCampaign($id);
        Assert::same('New', $camp['name'] ?? null, 'name updated');
        Assert::same('robot', $camp['mode'] ?? null, 'mode updated');
        Assert::same('QUEUE-NEW', $camp['queue'] ?? null, 'queue updated');
        Assert::same(['207'], json_decode((string)$camp['members_json'], true), 'members updated');
        Assert::same(1.0, (float)$camp['dial_ratio'], 'ratio updated');
        Assert::same(1, (int)$camp['max_concurrent'], 'max concurrent updated');
        Assert::same(7, (int)$camp['wrapup_seconds'], 'wrapup updated');
        Assert::same(1, (int)$camp['amd_enabled'], 'amd updated');
        Assert::same([1, 2], json_decode((string)$camp['schedule_json'], true)['days'] ?? null, 'schedule updated');
        @unlink($dbPath);
    }
}
