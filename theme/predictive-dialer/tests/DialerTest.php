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
            'agent_statuses' => [],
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
        $this->testCustomerLegHangupDoesNotFinishBeforeAmd();
        $this->testQueueAbandonRetries();
        $this->testPausedCampaignDoesNotDialLegacy();
        $this->testSharedQueueDoesNotOverdial();
        $this->testLongRingIsNotResetEarly();
        $this->testQueueStatusKeepsCallEvents();
        $this->testCidSelectsTrunkAndMembers();
        $this->testDialEndSetsAgent();
        $this->testPausedOperatorIsNotDialable();
        $this->testSoftphoneStatusFiltersOperators();
        $this->testCampaignAttemptLimitOnFailure();
        $this->testRatioWaitsForOperator();
        $this->testMachineOverridesMissedOperator();
        $this->testWrapSurvives();
        $this->testOperatorLegHangupDoesNotCloseLead();
        $this->testActiveCallDoesNotFreezeOperatorSlot();
        $this->testSharedQueueWithMembersDoesNotOverdial();
        $this->testFreeMembersUseHintsNotQueueStatus();
        $this->testStatusSnapshot();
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
        $this->db->setAgent($id, '204');

        $note2 = $d->handleAmiMessage([
            'Event' => 'Hangup',
            'Uniqueid' => "uid-$id",
            'Channel' => 'PJSIP/204-00000010',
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
        Assert::same('amd', $this->db->getLead($id3)['status'] ?? null, 'amd is final');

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
        Assert::same('amd', $this->db->getLead($id)['status'] ?? null, 'amd is final');
        $d->handleAmiMessage([
            'Event' => 'OriginateResponse',
            'ActionID' => "pred-$id-late",
            'Response' => 'Success',
            'Reason' => '4',
            'Channel' => 'Local/late',
            'Uniqueid' => "uid-late-$id",
        ]);
        Assert::same('amd', $this->db->getLead($id)['status'] ?? null, 'late Success must not reopen');
    }

    private function testHangupByChannelFallback(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79004440032');
        $this->db->claimById($id);
        $this->db->mark($id, 'connected', null, 'Local/79004440032@outgoing-xxxx;2');
        $d = $this->dialer();
        $ignored = $d->handleAmiMessage([
            'Event' => 'Hangup',
            'Uniqueid' => 'other-leg-uid',
            'Channel' => 'Local/79004440032@outgoing-xxxx;1',
        ]);
        Assert::same(null, $ignored, 'customer leg hangup is ignored');
        Assert::same('connected', $this->db->getLead($id)['status'] ?? null, 'still connected after ;1');
        $note = $d->handleAmiMessage([
            'Event' => 'Hangup',
            'Uniqueid' => 'dialplan-leg',
            'Channel' => 'Local/79004440032@outgoing-xxxx;2',
        ]);
        Assert::true(str_contains((string)$note, 'без оператора'), 'no agent is not a finished talk');
        Assert::same('retry', $this->db->getLead($id)['status'] ?? null, 'missed operator retries');
        $this->db->setAgent($id, '204');
        $this->db->mark($id, 'connected', null, 'Local/79004440032@outgoing-xxxx;2');
        $done = $d->handleAmiMessage([
            'Event' => 'Hangup',
            'Uniqueid' => 'dialplan-leg-2',
            'Channel' => 'Local/79004440032@outgoing-xxxx;2',
        ]);
        Assert::true(str_contains((string)$done, 'завершён'), 'hangup after agent closes the lead');
        Assert::same('completed', $this->db->getLead($id)['status'] ?? null, 'completed after agent');
    }

    private function testParseFreeAgentsPjsip(): void
    {
        // freeAgents() shells out to asterisk — unit-test the regex path via reflection-free
        // behavioral check: force_free_agents still works; real parse covered when AMI present.
        $d = $this->dialer(['force_free_agents' => 3]);
        Assert::same(3, $d->freeAgents(), 'force_free_agents respected');
    }

    private function testCustomerLegHangupDoesNotFinishBeforeAmd(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79004440040');
        $this->db->claimById($id);
        $this->db->setUniqueId($id, "uid-$id", 'Local/79004440040@outgoing-0001;1');
        $this->db->mark($id, 'connected', 'reason=4', 'Local/79004440040@outgoing-0001;1');
        $d = $this->dialer();
        $note = $d->handleAmiMessage([
            'Event' => 'Hangup',
            'Uniqueid' => "uid-$id",
            'Channel' => 'Local/79004440040@outgoing-0001;1',
        ]);
        Assert::same(null, $note, ';1 hangup during AMD is ignored');
        Assert::same('connected', $this->db->getLead($id)['status'] ?? null, 'lead stays open for AMD');
        $amd = $d->handleAmiMessage([
            'Event' => 'UserEvent',
            'UserEvent' => 'PredictiveAmd',
            'LeadID' => (string)$id,
            'Status' => 'MACHINE',
            'Cause' => 'LONGGREETING-2500-2500',
        ]);
        Assert::true(str_contains((string)$amd, 'автоответчик'), 'AMD still applied');
        Assert::same('amd', $this->db->getLead($id)['status'] ?? null, 'machine is final');
    }

    private function testQueueAbandonRetries(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79004440041');
        $this->db->claimById($id);
        $this->db->setUniqueId($id, "uid-ab-$id");
        $this->db->mark($id, 'connected', null, 'Local/x;2');
        $d = $this->dialer();
        $note = $d->handleAmiMessage([
            'Event' => 'QueueCallerAbandon',
            'Uniqueid' => "uid-ab-$id",
        ]);
        Assert::true(str_contains((string)$note, 'покинул очередь'), 'abandon noted');
        Assert::same('retry', $this->db->getLead($id)['status'] ?? null, 'abandon retries');
    }

    private function testPausedCampaignDoesNotDialLegacy(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_pause_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $db->createCampaign([
            'name' => 'Paused',
            'queue' => 'QUEUE-TEST',
            'status' => 'paused',
            'schedule' => ['days' => [1, 2, 3, 4, 5, 6, 7], 'start' => '00:00', 'end' => '23:59', 'timezone' => 'Europe/Moscow'],
        ]);
        $id = (int)$db->addPhoneReturnId('79004440042');
        $d = new Dialer([
            'queue' => 'QUEUE-TEST',
            'force_free_agents' => 2,
            'max_concurrent' => 2,
            'dial_ratio' => 1.0,
            'skip_dialplan_install' => true,
            'campaign_paused' => false,
            'stuck_seconds' => 90,
            'max_attempts' => 3,
            'retry_delay_minutes' => 30,
            'ring_timeout_ms' => 35000,
        ], $db, new FakeAmiClient());
        $r = $d->tick();
        Assert::same(0, (int)($r['started'] ?? 0), 'paused campaign starts nothing');
        Assert::same('нет запущенных кампаний', $r['msg'] ?? '', 'no legacy fallback');
        Assert::same('new', $db->getLead($id)['status'] ?? null, 'legacy lead stays new');
        @unlink($dbPath);
    }

    private function testSharedQueueDoesNotOverdial(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_share_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $schedule = ['days' => [1, 2, 3, 4, 5, 6, 7], 'start' => '00:00', 'end' => '23:59', 'timezone' => 'Europe/Moscow'];
        $a = $db->createCampaign([
            'name' => 'A', 'queue' => 'QUEUE-SHARED', 'status' => 'running', 'schedule' => $schedule,
            'dial_ratio' => 1, 'max_concurrent' => 5,
        ]);
        $b = $db->createCampaign([
            'name' => 'B', 'queue' => 'QUEUE-SHARED', 'status' => 'running', 'schedule' => $schedule,
            'dial_ratio' => 1, 'max_concurrent' => 5,
        ]);
        $db->addPhone('79004440043', null, $a);
        $db->addPhone('79004440044', null, $b);
        $ami = new FakeAmiClient();
        $d = new Dialer([
            'queue' => 'QUEUE-SHARED',
            'force_free_agents' => 1,
            'max_concurrent' => 5,
            'dial_ratio' => 1.0,
            'skip_dialplan_install' => true,
            'stuck_seconds' => 90,
            'max_attempts' => 3,
            'retry_delay_minutes' => 30,
            'ring_timeout_ms' => 35000,
            'caller_id' => '79016206510',
            'caller_name' => 'Test',
            'outgoing_context' => 'outgoing',
            'agent_statuses' => [],
        ], $db, $ami);
        $r = $d->tick();
        Assert::same(1, (int)($r['started'] ?? 0), 'one free agent, one call');
        Assert::same(1, count($ami->sent), 'one Originate');
        @unlink($dbPath);
    }

    private function testLongRingIsNotResetEarly(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_ring_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $young = (int)$db->addPhoneReturnId('79004440045');
        $db->claimById($young);
        $old = (int)$db->addPhoneReturnId('79004440046');
        $db->claimById($old);
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->exec("UPDATE leads SET updated_at=datetime('now','-100 seconds') WHERE id=$young");
        $pdo->exec("UPDATE leads SET updated_at=datetime('now','-200 seconds') WHERE id=$old");
        $d = new Dialer([
            'queue' => 'Q',
            'force_free_agents' => 0,
            'ring_timeout_ms' => 120000,
            'stuck_seconds' => 90,
            'max_attempts' => 3,
            'retry_delay_minutes' => 30,
            'skip_dialplan_install' => true,
        ], $db, new FakeAmiClient());
        $d->tick();
        Assert::same('dialing', $db->getLead($young)['status'] ?? null, '100s into a 120s ring stays dialing');
        Assert::same('retry', $db->getLead($old)['status'] ?? null, '200s past the ring window is reset');
        @unlink($dbPath);
    }

    private function testQueueStatusKeepsCallEvents(): void
    {
        $ami = new class extends \PredictiveDialerDev\AmiClient {
            public function __construct()
            {
                parent::__construct(['host' => '127.0.0.1', 'port' => 1, 'user' => 't', 'secret' => 't']);
            }

            public function send(array $fields, float $waitSeconds = 8.0): array
            {
                if (($fields['Action'] ?? '') === 'ExtensionState') {
                    return ['Response' => 'Success', 'Status' => '0'];
                }
                return ['Response' => 'Success'];
            }
        };
        $ami->bufferEvents([
            ['Event' => 'Hangup', 'Uniqueid' => 'u1', 'Channel' => 'Local/x;2'],
            [
                'Event' => 'QueueMember',
                'Queue' => 'Q',
                'Location' => 'Local/204@internal/n',
                'StateInterface' => '204@internal-hints',
                'Status' => '1',
                'Paused' => '0',
            ],
            ['Event' => 'UserEvent', 'UserEvent' => 'PredictiveAmd', 'LeadID' => '5', 'Status' => 'MACHINE'],
            ['Event' => 'QueueStatusComplete'],
        ]);
        Assert::same(1, $ami->countFreeQueueMembers('Q'), 'one free member');
        $left = array_map(static fn(array $e): string => (string)($e['Event'] ?? ''), $ami->bufferedEvents());
        Assert::same(['Hangup', 'UserEvent'], $left, 'call events survive QueueStatus');
    }

    private function testCidSelectsTrunkAndMembers(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79004440060');
        $lead = $this->db->claimById($id);
        $d = $this->dialer([
            'caller_id' => '79016201419',
            'pred_members' => ['201', '202'],
            'amd_enabled' => false,
        ]);
        $res = $d->originateLeadAsync($lead);
        Assert::true(!empty($res['ok']), 'sales originate ok');
        $last = $this->ami->sent[array_key_last($this->ami->sent)];
        Assert::true(
            str_contains((string)($last['Channel'] ?? ''), '@pred-SIP-TRUNK-15CF334C/n'),
            'sales DID uses the sales trunk context'
        );
        Assert::true(
            str_contains((string)($last['Variable'] ?? ''), 'PRED_DIAL=Local/201@internal/n&Local/202@internal/n'),
            'only selected operators are dialed'
        );
        $sample = 'ExecIf($["${REGEX("^7[0-9]{10}$" ${EXTEN})}" == "1"]?Gosub(SIP-TRUNK-ABCDEF12-99-outgoing,${EXTEN},1))';
        $map = \PredictiveDialerDev\OutboundRoute::gosubContexts($sample);
        Assert::same('SIP-TRUNK-ABCDEF12-99-outgoing', $map['SIP-TRUNK-ABCDEF12'] ?? null, '7-pattern gosub discovered');
    }

    private function testDialEndSetsAgent(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79004440061');
        $this->db->claimById($id);
        $this->db->setUniqueId($id, "uid-agent-$id", 'Local/x;2');
        $d = $this->dialer();
        $note = $d->handleAmiMessage([
            'Event' => 'DialEnd',
            'DialStatus' => 'ANSWER',
            'Uniqueid' => "uid-agent-$id",
            'DestChannel' => 'Local/201@internal-0000000a;1',
            'Channel' => 'Local/x;2',
        ]);
        Assert::true(str_contains((string)$note, 'оператор 201'), 'agent noted');
        Assert::same('201', $this->db->getLead($id)['agent_ext'] ?? null, 'agent ext stored');
        $ignored = $d->handleAmiMessage([
            'Event' => 'DialEnd',
            'DialStatus' => 'ANSWER',
            'Uniqueid' => "uid-agent-$id",
            'DestChannel' => 'PJSIP/79004440061@SIP-TRUNK-15CF334C-00000001',
        ]);
        Assert::same(null, $ignored, 'trunk answer is not an operator');
        Assert::same('201', $this->db->getLead($id)['agent_ext'] ?? null, 'operator unchanged');
    }

    private function testPausedOperatorIsNotDialable(): void
    {
        $picked = \PredictiveDialerDev\OutboundRoute::selectDialable(
            ['204', '201'],
            ['204' => true, '201' => true],
            ['201' => true]
        );
        Assert::same(['204'], $picked, 'paused extension is skipped');
        $none = \PredictiveDialerDev\OutboundRoute::selectDialable(
            ['204'],
            ['204' => false],
            []
        );
        Assert::same([], $none, 'busy extension is skipped');
    }

    private function testSoftphoneStatusFiltersOperators(): void
    {
        Assert::same('online', \PredictiveDialerDev\AgentStatus::normalize('На линии'), 'online alias');
        Assert::same('dial', \PredictiveDialerDev\AgentStatus::normalize('Обзвон'), 'dial alias');
        Assert::same('busy', \PredictiveDialerDev\AgentStatus::normalize('Занят'), 'busy alias');
        Assert::same(null, \PredictiveDialerDev\AgentStatus::normalize('unknown'), 'unknown status');

        $id = (int)$this->db->addPhoneReturnId('79004440090');
        $lead = $this->db->claimById($id);
        $this->ami->idleExtensions = ['201' => true, '202' => true, '203' => true];
        $d = $this->dialer([
            'pred_members' => ['201', '202', '203'],
            'agent_statuses' => ['201' => 'dial', '202' => 'busy', '203' => 'online'],
            'force_free_agents' => 1,
            'amd_enabled' => false,
        ]);
        $res = $d->originateLeadAsync($lead);
        Assert::true(!empty($res['ok']), 'originate with status filter');
        $last = $this->ami->sent[array_key_last($this->ami->sent)];
        Assert::true(
            str_contains((string)($last['Variable'] ?? ''), 'PRED_DIAL=Local/201@internal/n'),
            'only «Обзвон» operator is dialed'
        );
    }

    private function testCampaignAttemptLimitOnFailure(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_max_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $camp = $db->createCampaign([
            'name' => 'Once',
            'queue' => 'Q',
            'status' => 'ready',
            'max_attempts' => 1,
            'retry_delay_minutes' => 10,
            'schedule' => ['days' => [1, 2, 3, 4, 5, 6, 7], 'start' => '00:00', 'end' => '23:59', 'timezone' => 'Europe/Moscow'],
        ]);
        $id = (int)$db->addPhoneReturnId('79004440070', null, $camp);
        $db->claimById($id);
        $ami = new FakeAmiClient();
        $d = new Dialer([
            'queue' => 'Q',
            'force_free_agents' => 1,
            'max_attempts' => 5,
            'retry_delay_minutes' => 1,
            'skip_dialplan_install' => true,
            'max_concurrent' => 1,
            'dial_ratio' => 1,
        ], $db, $ami);
        $d->handleAmiMessage([
            'Event' => 'OriginateResponse',
            'ActionID' => "pred-$id-x",
            'Response' => 'Failure',
            'Reason' => '3',
        ]);
        Assert::same('noanswer', $db->getLead($id)['status'] ?? null, 'campaign max attempts is final');
        @unlink($dbPath);
    }

    private function testRatioWaitsForOperator(): void
    {
        Assert::same(2, \PredictiveDialerDev\OutboundRoute::predictiveSlots(1, 2.0, 3, 0), 'one operator, ratio 2');
        Assert::same(0, \PredictiveDialerDev\OutboundRoute::predictiveSlots(1, 2.0, 3, 2), 'in-flight fills the ratio');
        $id = (int)$this->db->addPhoneReturnId('79004440080');
        $lead = $this->db->claimById($id);
        $d = $this->dialer([
            'force_free_agents' => 0,
            'pred_members' => ['204'],
            'dial_ratio' => 2,
            'amd_enabled' => true,
        ]);
        $res = $d->originateLeadAsync($lead);
        Assert::true(!empty($res['ok']), 'ratio originate ok');
        $last = $this->ami->sent[array_key_last($this->ami->sent)];
        $var = (string)($last['Variable'] ?? '');
        Assert::true(str_contains($var, 'PRED_WAIT=1'), 'operator is chosen after answer');
        Assert::true(!str_contains($var, 'PRED_DIAL='), 'operators are not rung at originate');
        Assert::same(null, $this->db->getLead($id)['reserved_ext'] ?? null, 'operator stays free until a human answers');
    }

    private function testMachineOverridesMissedOperator(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79004440081');
        $this->db->claimById($id);
        $this->db->setUniqueId($id, "uid-miss-$id", 'Local/x;2');
        $d = $this->dialer();
        $d->handleAmiMessage([
            'Event' => 'Hangup',
            'Uniqueid' => "uid-miss-$id",
            'Channel' => 'Local/x;2',
        ]);
        Assert::same('retry', $this->db->getLead($id)['status'] ?? null, 'missed operator waits for retry');
        $d->handleAmiMessage([
            'Event' => 'UserEvent',
            'UserEvent' => 'PredictiveAmd',
            'LeadID' => (string)$id,
            'Status' => 'MACHINE',
            'Cause' => 'LONGGREETING-2500-2500',
        ]);
        Assert::same('amd', $this->db->getLead($id)['status'] ?? null, 'mailbox is not dialed again');
    }

    private function testWrapSurvives(): void
    {
        $this->db->setWrap('204', 30);
        Assert::same(['204'], $this->db->wrappedExtensions(), 'wrap is stored');
    }

    private function testOperatorLegHangupDoesNotCloseLead(): void
    {
        $id = (int)$this->db->addPhoneReturnId('79004440082');
        $this->db->claimById($id);
        $this->db->setUniqueId($id, "uid-op-$id", 'Local/79004440082@pred-SIP-TRUNK-AFDF3333-0001;1');
        $this->db->setReserved($id, '204');
        $d = $this->dialer();
        $ignored = $d->handleAmiMessage([
            'Event' => 'Hangup',
            'Uniqueid' => 'other',
            'Linkedid' => "uid-op-$id",
            'Channel' => 'Local/204@internal-0000000b;2',
        ]);
        Assert::same(null, $ignored, 'operator leg is ignored');
        Assert::same('dialing', $this->db->getLead($id)['status'] ?? null, 'lead stays in the call');
        Assert::same('204', $this->db->getLead($id)['reserved_ext'] ?? null, 'reservation holds during the call');
        $d->handleAmiMessage([
            'Event' => 'Hangup',
            'Uniqueid' => "uid-op-$id",
            'Channel' => 'Local/79004440082@pred-SIP-TRUNK-AFDF3333-0001;2',
        ]);
        $lead = $this->db->getLead($id);
        Assert::same('retry', $lead['status'] ?? null, 'customer leg ends the attempt');
        Assert::same(null, $lead['reserved_ext'] ?? null, 'reservation cleared for the retry');
        $again = $d->handleAmiMessage([
            'Event' => 'Hangup',
            'Uniqueid' => "uid-op-$id",
            'Channel' => 'Local/79004440082@pred-SIP-TRUNK-AFDF3333-0001;2',
        ]);
        Assert::same(null, $again, 'second hangup does not move the retry');
        Assert::same('оператор не ответил', $this->db->getLead($id)['last_error'] ?? null, 'retry reason stays');
    }

    /**
     * An ongoing conversation already removes its operator from the free list;
     * subtracting the same lead again as "in flight" must not freeze a free slot.
     */
    private function testActiveCallDoesNotFreezeOperatorSlot(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_pace_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $camp = $db->createCampaign([
            'name' => 'Pace',
            'queue' => 'QUEUE-PACE',
            'status' => 'running',
            'members' => ['201', '202', '203'],
            'dial_ratio' => 1,
            'max_concurrent' => 5,
            'schedule' => ['days' => [1, 2, 3, 4, 5, 6, 7], 'start' => '00:00', 'end' => '23:59', 'timezone' => 'Europe/Moscow'],
        ]);
        $id = (int)$db->addPhoneReturnId('79008880001', null, $camp);
        $db->claimById($id);
        $db->mark($id, 'connected', null, 'Local/x;2');
        $db->setReserved($id, '201');

        $ami = new FakeAmiClient();
        $ami->idleExtensions = ['201' => true, '202' => true, '203' => true];
        $d = new Dialer([
            'queue' => 'QUEUE-PACE',
            'pred_members' => ['201', '202', '203'],
            'dial_ratio' => 1.0,
            'max_concurrent' => 5,
            'skip_dialplan_install' => true,
            'stuck_seconds' => 90,
            'max_attempts' => 3,
            'retry_delay_minutes' => 30,
            'ring_timeout_ms' => 35000,
            'force_free_agents' => 0,
            'agent_statuses' => [],
        ], $db, $ami);
        Assert::same(2, $d->availableSlots($camp), 'two idle operators, one talking → two slots');
        @unlink($dbPath);
    }

    /** Two campaigns on one queue must not dial twice for the same idle operator. */
    private function testSharedQueueWithMembersDoesNotOverdial(): void
    {
        $dbPath = sys_get_temp_dir() . '/pd_share_m_' . bin2hex(random_bytes(3)) . '.db';
        $db = new CampaignDb($dbPath);
        $schedule = ['days' => [1, 2, 3, 4, 5, 6, 7], 'start' => '00:00', 'end' => '23:59', 'timezone' => 'Europe/Moscow'];
        $a = $db->createCampaign([
            'name' => 'A', 'queue' => 'QUEUE-SHARED', 'status' => 'running', 'schedule' => $schedule,
            'members' => ['201'], 'dial_ratio' => 1, 'max_concurrent' => 2,
        ]);
        $b = $db->createCampaign([
            'name' => 'B', 'queue' => 'QUEUE-SHARED', 'status' => 'running', 'schedule' => $schedule,
            'members' => ['201'], 'dial_ratio' => 1, 'max_concurrent' => 2,
        ]);
        $db->addPhone('79008880010', null, $a);
        $db->addPhone('79008880011', null, $b);

        $ami = new FakeAmiClient();
        $ami->idleExtensions = ['201' => true];
        $d = new Dialer([
            'queue' => 'QUEUE-SHARED',
            'pred_members' => ['201'],
            'dial_ratio' => 1.0,
            'max_concurrent' => 2,
            'skip_dialplan_install' => true,
            'stuck_seconds' => 90,
            'max_attempts' => 3,
            'retry_delay_minutes' => 30,
            'ring_timeout_ms' => 35000,
            'force_free_agents' => 0,
            'caller_id' => '79016206510',
            'caller_name' => 'Test',
            'outgoing_context' => 'outgoing',
            'agent_statuses' => [],
        ], $db, $ami);
        $r = $d->tick();
        Assert::same(1, (int)($r['started'] ?? 0), 'one idle operator → one call for the whole queue');
        @unlink($dbPath);
    }

    /**
     * QueueMember.Status reports Local/<ext> members as free while they are on a call,
     * so the member state must come from the hint.
     */
    private function testFreeMembersUseHintsNotQueueStatus(): void
    {
        $ami = new FakeAmiClient();
        $ami->queueMembers = ['204' => '1', '205' => '1'];
        $ami->idleExtensions = ['205' => true];
        Assert::same(1, $ami->countFreeQueueMembers('QUEUE-X'), 'busy Local member is not counted free');

        $ami2 = new FakeAmiClient();
        $ami2->queueMembers = ['204' => '1'];
        $ami2->idleExtensions = ['204' => true];
        $ami2->pausedExtensions = ['204' => true];
        Assert::same(0, $ami2->countFreeQueueMembers('QUEUE-X'), 'paused member is not counted free');
    }

    private function testStatusSnapshot(): void
    {
        $d = $this->dialer(['force_free_agents' => 2]);
        $snap = $d->statusSnapshot();
        Assert::same(2, $snap['free_agents'] ?? null, 'snapshot carries free agents');
        Assert::true((int)($snap['ts'] ?? 0) > 0, 'snapshot timestamp is set');
        Assert::same('QUEUE-TEST', $snap['queue'] ?? null, 'snapshot queue');
    }
}
