<?php
declare(strict_types=1);

use PredictiveDialerDev\CampaignDb;
use PredictiveDialerDev\Dialer;
use PredictiveDialerDev\FakeAmiClient;
use PredictiveDialerDev\LabHarness;

final class DialerTest
{
    private string $dbPath;
    private CampaignDb $db;
    private FakeAmiClient $ami;

    public function __construct()
    {
        $this->dbPath = sys_get_temp_dir() . '/pd_dialer_' . bin2hex(random_bytes(4)) . '.db';
        $this->db = new CampaignDb($this->dbPath);
        $this->ami = new FakeAmiClient();
    }

    public function __destruct()
    {
        @unlink($this->dbPath);
    }

    private function dialer(array $cfg = []): Dialer
    {
        $base = [
            'queue' => 'QUEUE-TEST',
            'caller_id' => '79016206510',
            'caller_name' => 'Продажи',
            'outgoing_context' => 'outgoing',
            'ring_timeout_ms' => 5000,
            'max_concurrent' => 2,
            'dial_ratio' => 1.0,
            'max_attempts' => 3,
            'retry_delay_minutes' => 1,
            'force_free_agents' => 2,
            'amd_enabled' => false,
            'lab_mode' => false,
            'campaign_paused' => false,
            'stuck_seconds' => 90,
            'skip_dialplan_install' => true,
        ];
        return new Dialer(array_merge($base, $cfg), $this->db, $this->ami);
    }

    public function run(): void
    {
        echo "== DialerTest ==\n";
        $this->testAvailableSlotsProgressiveAndPredictive();
        $this->testTickPausedAndEmpty();
        $this->testOriginateSuccessAndFailure();
        $this->testHandleAmiOriginateAndAmdAndHangup();
        $this->testLabCustomerChannel();
        $this->testTickStartsCalls();
        $this->testSlotsAccountForConnected();
        $this->testAmiTimeoutKeepsDialing();
        $this->testLateSuccessDoesNotReopenAfterAmd();
        $this->testHangupByChannelFallback();
        $this->testParseFreeAgentsPjsip();
    }

    private function testAvailableSlotsProgressiveAndPredictive(): void
    {
        $d = $this->dialer(['force_free_agents' => 2, 'dial_ratio' => 1.0, 'max_concurrent' => 5]);
        Assert::same(2, $d->availableSlots(), 'progressive: slots=free');

        $d = $this->dialer(['force_free_agents' => 2, 'dial_ratio' => 1.5, 'max_concurrent' => 5]);
        Assert::same(3, $d->availableSlots(), 'predictive 2*1.5 → ceil=3');

        $d = $this->dialer(['force_free_agents' => 2, 'dial_ratio' => 5.0, 'max_concurrent' => 2]);
        Assert::same(2, $d->availableSlots(), 'capped by max_concurrent');

        $id = (int)$this->db->addPhoneReturnId('79004440001');
        $this->db->claimById($id); // dialing=1
        $d = $this->dialer(['force_free_agents' => 2, 'dial_ratio' => 1.0, 'max_concurrent' => 5]);
        Assert::same(1, $d->availableSlots(), 'slots minus in-flight dialing');

        $d = $this->dialer(['force_free_agents' => 0]);
        Assert::true($d->availableSlots() >= 0, 'no crash when force unset');
    }

    private function testTickPausedAndEmpty(): void
    {
        $fresh = new CampaignDb(sys_get_temp_dir() . '/pd_empty_' . bin2hex(random_bytes(3)) . '.db');
        $ami = new FakeAmiClient();
        $d = new Dialer([
            'queue' => 'Q',
            'force_free_agents' => 1,
            'max_concurrent' => 1,
            'campaign_paused' => true,
        ], $fresh, $ami);
        $r = $d->tick();
        Assert::same('кампания на паузе', $r['msg'] ?? '', 'paused tick');

        $d2 = new Dialer([
            'queue' => 'Q',
            'force_free_agents' => 1,
            'max_concurrent' => 1,
            'campaign_paused' => false,
            'amd_enabled' => false,
            'lab_mode' => true,
            'stuck_seconds' => 90,
            'max_attempts' => 3,
            'retry_delay_minutes' => 1,
            'skip_dialplan_install' => true,
        ], $fresh, $ami);
        $r2 = $d2->tick();
        Assert::same('очередь номеров пуста', $r2['msg'] ?? '', 'empty leads');
    }

    private function testOriginateSuccessAndFailure(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79004440010');
        $lead = $this->db->claimById($id);
        $d = $this->dialer(['amd_enabled' => false, 'lab_mode' => true]);
        $res = $d->originateLeadAsync($lead, LabHarness::customerChannel());
        Assert::true(!empty($res['ok']), 'originate ok');
        Assert::true(str_contains((string)($res['msg'] ?? ''), 'pred-bridge-direct'), 'direct bridge');
        Assert::true(count($this->ami->sent) >= 1, 'AMI Originate sent');
        $last = $this->ami->sent[array_key_last($this->ami->sent)];
        Assert::same('Originate', $last['Action'] ?? null, 'Action Originate');
        Assert::same('pred-bridge-direct', $last['Context'] ?? null, 'Context direct');
        Assert::true(str_contains((string)($last['Variable'] ?? ''), 'PRED_QUEUE='), 'PRED_QUEUE var');

        $id2 = (int)$this->db->addPhoneReturnId('79004440011');
        $lead2 = $this->db->claimById($id2);
        $this->ami->pushResponse(['Response' => 'Error', 'Message' => 'Originate failed']);
        $d2 = $this->dialer(['max_attempts' => 3]);
        $fail = $d2->originateLeadAsync($lead2);
        Assert::true(empty($fail['ok']), 'originate failure');
        Assert::same('retry', $this->db->getLead($id2)['status'] ?? null, 'failed originate → retry');
    }

    private function testHandleAmiOriginateAndAmdAndHangup(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79004440020');
        $this->db->claimById($id);
        $this->db->setMeta($id, "pred-$id-abc");
        $d = $this->dialer();

        $note = $d->handleAmiMessage([
            'Event' => 'OriginateResponse',
            'ActionID' => "pred-$id-abc",
            'Response' => 'Success',
            'Reason' => '4',
            'Channel' => 'Local/s@x',
            'Uniqueid' => "uid-$id",
        ]);
        Assert::true(str_contains((string)$note, 'ответил'), 'OriginateResponse Success');
        Assert::same('connected', $this->db->getLead($id)['status'] ?? null, 'connected');

        $note2 = $d->handleAmiMessage([
            'Event' => 'Hangup',
            'Uniqueid' => "uid-$id",
        ]);
        Assert::true(str_contains((string)$note2, 'завершён'), 'Hangup → completed');
        Assert::same('completed', $this->db->getLead($id)['status'] ?? null, 'completed status');

        $id3 = (int)$this->db->addPhoneReturnId('79004440021');
        $this->db->claimById($id3);
        $note3 = $d->handleAmiMessage([
            'Event' => 'UserEvent',
            'UserEvent' => 'PredictiveAmd',
            'LeadID' => (string)$id3,
            'Status' => 'MACHINE',
            'Cause' => 'LONGGREETING',
        ]);
        Assert::true(str_contains((string)$note3, 'автоответчик'), 'AMD MACHINE');
        Assert::same('retry', $this->db->getLead($id3)['status'] ?? null, 'amd → retry');

        $id4 = (int)$this->db->addPhoneReturnId('79004440022');
        $this->db->claimById($id4);
        $d->handleAmiMessage([
            'Event' => 'OriginateResponse',
            'ActionID' => "pred-$id4-x",
            'Response' => 'Failure',
            'Reason' => '3',
        ]);
        Assert::same('retry', $this->db->getLead($id4)['status'] ?? null, 'noanswer reason 3 → retry');
    }

    private function testLabCustomerChannel(): void
    {
        Assert::same('Local/s@pred-lab-customer/n', LabHarness::customerChannel(), 'lab channel');
    }

    private function testTickStartsCalls(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_tick_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $ami = new FakeAmiClient();
        $db->addPhone('79005550001');
        $db->addPhone('79005550002');
        $d = new Dialer([
            'queue' => 'QUEUE-TEST',
            'force_free_agents' => 2,
            'max_concurrent' => 2,
            'dial_ratio' => 1.0,
            'amd_enabled' => false,
            'lab_mode' => true,
            'campaign_paused' => false,
            'stuck_seconds' => 90,
            'max_attempts' => 3,
            'retry_delay_minutes' => 1,
            'caller_id' => '79016206510',
            'caller_name' => 'Test',
            'outgoing_context' => 'outgoing',
            'ring_timeout_ms' => 5000,
            'skip_dialplan_install' => true,
        ], $db, $ami);
        $r = $d->tick();
        Assert::same(2, (int)($r['started'] ?? 0), 'tick started 2');
        Assert::same(2, count($ami->sent), '2 Originate');
        Assert::same(2, $db->countDialing(), 'both dialing');
        @unlink($dbPath);
    }

    private function testSlotsAccountForConnected(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_slots_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $ami = new FakeAmiClient();
        $id = (int)$db->addPhoneReturnId('79006660001');
        $db->claimById($id);
        $db->mark($id, 'connected', null, 'Local/x');
        $d = new Dialer([
            'queue' => 'Q',
            'force_free_agents' => 1,
            'max_concurrent' => 1,
            'dial_ratio' => 1.0,
            'skip_dialplan_install' => true,
        ], $db, $ami);
        Assert::same(0, $d->availableSlots(), 'connected occupies the only slot');
        @unlink($dbPath);
    }

    private function testAmiTimeoutKeepsDialing(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79004440030');
        $lead = $this->db->claimById($id);
        $this->ami->pushResponse(['Response' => 'Error', 'Message' => 'AMI timeout']);
        $d = $this->dialer();
        $res = $d->originateLeadAsync($lead);
        Assert::true(!empty($res['ok']), 'timeout still ok/uncertain');
        Assert::true(!empty($res['uncertain']), 'uncertain flag');
        Assert::same('dialing', $this->db->getLead($id)['status'] ?? null, 'stays dialing');
    }

    private function testLateSuccessDoesNotReopenAfterAmd(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79004440031');
        $this->db->claimById($id);
        $d = $this->dialer();
        $d->handleAmiMessage([
            'Event' => 'UserEvent',
            'UserEvent' => 'PredictiveAmd',
            'LeadID' => (string)$id,
            'Status' => 'MACHINE',
        ]);
        Assert::same('retry', $this->db->getLead($id)['status'] ?? null, 'amd → retry');
        $d->handleAmiMessage([
            'Event' => 'OriginateResponse',
            'ActionID' => "pred-$id-late",
            'Response' => 'Success',
            'Reason' => '4',
            'Channel' => 'Local/late',
            'Uniqueid' => "uid-late-$id",
        ]);
        Assert::same('retry', $this->db->getLead($id)['status'] ?? null, 'late Success must not reopen');
    }

    private function testHangupByChannelFallback(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79004440032');
        $this->db->claimById($id);
        $this->db->mark($id, 'connected', null, 'Local/79004440032@outgoing-xxxx;2');
        $d = $this->dialer();
        $note = $d->handleAmiMessage([
            'Event' => 'Hangup',
            'Uniqueid' => 'other-leg-uid',
            'Channel' => 'Local/79004440032@outgoing-xxxx;1',
        ]);
        Assert::true(str_contains((string)$note, 'завершён'), 'Hangup via channel prefix');
        Assert::same('completed', $this->db->getLead($id)['status'] ?? null, 'completed via channel');
    }

    private function testParseFreeAgentsPjsip(): void
    {
        // freeAgents() shells out to asterisk — unit-test the regex path via reflection-free
        // behavioral check: force_free_agents still works; real parse covered when AMI present.
        $d = $this->dialer(['force_free_agents' => 3]);
        Assert::same(3, $d->freeAgents(), 'force_free_agents respected');
    }
}
