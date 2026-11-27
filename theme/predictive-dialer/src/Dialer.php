<?php
declare(strict_types=1);

namespace PredictiveDialerDev;

final class Dialer
{
    private array $cfg;
    private CampaignDb $db;
    private AmiClient $ami;

    public function __construct(array $cfg, CampaignDb $db, AmiClient $ami)
    {
        $this->cfg = $cfg;
        $this->db = $db;
        $this->ami = $ami;
    }

    public function freeAgents(): int
    {
        if (!empty($this->cfg['force_free_agents'])) {
            return max(1, (int)$this->cfg['force_free_agents']);
        }
        $queue = $this->cfg['queue'];
        $out = [];
        exec('asterisk -rx ' . escapeshellarg("queue show $queue") . ' 2>/dev/null', $out);
        $text = implode("\n", $out);
        $text = preg_replace('/\x1B\[[0-9;]*[a-zA-Z]/', '', $text) ?? $text;
        $free = 0;
        foreach (preg_split("/\r\n|\n|\r/", $text) as $line) {
            if (stripos($line, '(Local/') === false && stripos($line, 'Local/s@pred-lab-agent') === false) {
                continue;
            }
            if (stripos($line, 'paused') !== false) {
                continue;
            }
            if (preg_match('/\(Unavailable\)|\(In use\)|\(Busy\)|\(Ringing\)/i', $line)) {
                continue;
            }
            if (preg_match('/\(Not in use\)|\(Waiting\)/i', $line)) {
                $free++;
            }
        }
        return $free;
    }

    /** How many new originates we may start this tick. */
    public function availableSlots(): int
    {
        $dialing = $this->db->countDialing();
        $maxAbs = max(1, (int)($this->cfg['max_concurrent'] ?? 1));
        $free = $this->freeAgents();
        if ($free <= 0) {
            return 0;
        }
        $ratio = (float)($this->cfg['dial_ratio'] ?? 1.0);
        if ($ratio < 1.0) {
            $ratio = 1.0;
        }
        // predictive: ceil(free * ratio), progressive when ratio=1
        $target = (int)ceil($free * $ratio);
        $target = min($target, $maxAbs);
        return max(0, $target - $dialing);
    }

    public function tick(): array
    {
        if (!empty($this->cfg['campaign_paused'])) {
            return ['ok' => true, 'msg' => 'кампания на паузе'];
        }
        $this->db->resetStuckDialing((int)($this->cfg['stuck_seconds'] ?? 90));

        $slots = $this->availableSlots();
        if ($slots <= 0) {
            $free = $this->freeAgents();
            if ($free <= 0) {
                return ['ok' => true, 'msg' => 'нет свободных агентов'];
            }
            return ['ok' => true, 'msg' => 'слоты заняты (набор / лимит)'];
        }

        $started = 0;
        $msgs = [];
        $channelOverride = !empty($this->cfg['lab_mode']) ? LabHarness::customerChannel() : null;
        for ($i = 0; $i < $slots; $i++) {
            $lead = $this->db->nextDialable();
            if (!$lead) {
                if ($started === 0) {
                    return ['ok' => true, 'msg' => 'очередь номеров пуста'];
                }
                break;
            }
            $res = $this->originateLeadAsync($lead, $channelOverride);
            $started++;
            $msgs[] = $res['msg'] ?? '';
            if (empty($res['ok'])) {
                break;
            }
        }
        return [
            'ok' => true,
            'msg' => $started ? ("запущено $started: " . implode('; ', $msgs)) : 'нет работы',
            'started' => $started,
        ];
    }

    /** @param array{id:int|string,phone:string,attempts?:int} $lead */
    public function originateLeadAsync(array $lead, ?string $channelOverride = null): array
    {
        $id = (int)$lead['id'];
        $phone = $lead['phone'];
        $ctx = $this->cfg['outgoing_context'] ?? 'outgoing';
        $channel = $channelOverride ?: ('Local/' . $phone . '@' . $ctx . '/n');
        $cidNum = $this->cfg['caller_id'] ?? $phone;
        $cidName = $this->cfg['caller_name'] ?? 'Продажи';
        $queue = $this->cfg['queue'];
        $timeout = (int)($this->cfg['ring_timeout_ms'] ?? 35000);
        $actionId = 'pred-' . $id . '-' . bin2hex(random_bytes(3));
        $useAmd = !empty($this->cfg['amd_enabled']);
        $bridgeCtx = $useAmd ? 'pred-bridge' : 'pred-bridge-direct';

        // Ensure bridge dialplan exists (skip in unit tests)
        static $dialplanReady = false;
        if (!$dialplanReady && empty($this->cfg['skip_dialplan_install'])) {
            AmdDialplan::install();
            $dialplanReady = true;
        }

        $resp = $this->ami->send([
            'Action' => 'Originate',
            'ActionID' => $actionId,
            'Channel' => $channel,
            'CallerID' => sprintf('"%s" <%s>', $cidName, $cidNum),
            'Timeout' => $timeout,
            'Context' => $bridgeCtx,
            'Exten' => 's',
            'Priority' => 1,
            'Async' => 'true',
            'Variable' => 'PREDICTIVE_LEAD_ID=' . $id . ',PRED_QUEUE=' . $queue,
            'Account' => 'predictive',
        ], 8.0);

        if (($resp['Response'] ?? '') !== 'Success') {
            $err = $resp['Message'] ?? json_encode($resp);
            $final = $this->db->finishDialAttempt(
                $id,
                'failed',
                $err,
                $channel,
                (int)($this->cfg['max_attempts'] ?? 3),
                (int)($this->cfg['retry_delay_minutes'] ?? 30)
            );
            return ['ok' => false, 'msg' => "ошибка originate → $final: $err", 'lead' => $lead];
        }

        $this->db->mark($id, 'dialing', null, $channel);
        $this->db->setMeta($id, $actionId);
        $mode = $useAmd ? 'AMD' : 'direct';
        return [
            'ok' => true,
            'msg' => "набор $phone → $bridgeCtx ($mode) → $queue",
            'lead' => $lead,
            'action_id' => $actionId,
        ];
    }

    public function handleAmiMessage(array $msg): ?string
    {
        $event = $msg['Event'] ?? '';
        if ($event === 'UserEvent' && ($msg['UserEvent'] ?? '') === 'PredictiveAmd') {
            $leadId = (int)($msg['LeadID'] ?? 0);
            $status = strtoupper((string)($msg['Status'] ?? ''));
            if ($leadId <= 0) {
                return null;
            }
            if ($status === 'HUMAN') {
                $this->db->mark($leadId, 'connected', 'AMD=HUMAN', null);
                return "лид $leadId человек (AMD)";
            }
            // MACHINE / NOTSURE / etc → treat as amd, schedule retry
            $final = $this->db->finishDialAttempt(
                $leadId,
                'amd',
                'AMD=' . $status . ' ' . ($msg['Cause'] ?? ''),
                null,
                (int)($this->cfg['max_attempts'] ?? 3),
                (int)($this->cfg['retry_delay_minutes'] ?? 30)
            );
            return "лид $leadId автоответчик → $final";
        }
        if ($event === 'OriginateResponse') {
            $aid = (string)($msg['ActionID'] ?? '');
            $leadId = 0;
            if (preg_match('/^pred-(\d+)-/', $aid, $m)) {
                $leadId = (int)$m[1];
            }
            if ($leadId <= 0) {
                $leadId = $this->db->findIdByActionId($aid) ?? 0;
            }
            if ($leadId <= 0) {
                return null;
            }
            $resp = $msg['Response'] ?? '';
            $reason = $msg['Reason'] ?? '';
            if (strcasecmp($resp, 'Success') === 0) {
                // answered — AMD/Queue path continues; mark connected unless already amd/completed
                $this->db->mark($leadId, 'connected', "reason=$reason", $msg['Channel'] ?? null);
                if (!empty($msg['Uniqueid'])) {
                    $this->db->setUniqueId($leadId, (string)$msg['Uniqueid'], $msg['Channel'] ?? null);
                }
                return "лид $leadId ответил";
            }
            $err = "OriginateResponse $resp reason=$reason";
            $status = in_array($reason, ['3', '5', '8'], true) ? 'noanswer' : 'failed';
            $final = $this->db->finishDialAttempt(
                $leadId,
                $status,
                $err,
                $msg['Channel'] ?? null,
                (int)($this->cfg['max_attempts'] ?? 3),
                (int)($this->cfg['retry_delay_minutes'] ?? 30)
            );
            return "лид $leadId → $final";
        }
        if ($event === 'Hangup') {
            $uid = $msg['Uniqueid'] ?? '';
            if ($uid === '') {
                return null;
            }
            $id = $this->db->markCompletedByUniqueId($uid);
            return $id ? "лид $id завершён" : null;
        }
        if ($event === 'AgentConnect' || $event === 'QueueMemberConnected') {
            $uid = $msg['Uniqueid'] ?? '';
            $member = $msg['MemberName'] ?? $msg['Interface'] ?? '';
            if ($uid !== '') {
                $id = $this->db->findIdByUniqueId($uid);
                if ($id && preg_match('/(\d{3,4})/', (string)$member, $m)) {
                    $this->db->setAgent($id, $m[1]);
                }
            }
        }
        return null;
    }

    public function testInternal(string $ext): array
    {
        $ext = preg_replace('/\D+/', '', $ext) ?? '';
        if ($ext === '') {
            return ['ok' => false, 'msg' => 'bad extension'];
        }
        AmdDialplan::install();
        $channel = 'Local/' . $ext . '@internal/n';
        $queue = $this->cfg['queue'];
        $resp = $this->ami->send([
            'Action' => 'Originate',
            'Channel' => $channel,
            'CallerID' => '"PredictiveTest" <2001>',
            'Timeout' => 30000,
            'Context' => 'pred-bridge-direct',
            'Exten' => 's',
            'Priority' => 1,
            'Async' => 'true',
            'Variable' => 'PRED_QUEUE=' . $queue,
            'Account' => 'predictive-test',
        ]);
        $ok = ($resp['Response'] ?? '') === 'Success';
        return [
            'ok' => $ok,
            'msg' => $ok ? "тест: звонок на $ext → Queue($queue)" : ('failed: ' . ($resp['Message'] ?? 'unknown')),
            'ami' => $resp,
        ];
    }

    public function labDemo(): array
    {
        AmdDialplan::install();
        LabHarness::setup($this->cfg['queue']);
        $phone = '7999000' . str_pad((string)random_int(1000, 9999), 4, '0', STR_PAD_LEFT);
        $id = $this->db->addPhoneReturnId($phone);
        if ($id === null) {
            return ['ok' => false, 'msg' => 'could not create lead'];
        }
        $lead = $this->db->claimById($id);
        if (!$lead) {
            return ['ok' => false, 'msg' => 'could not claim lead'];
        }
        // Lab: skip AMD (fake answer is silence-ish), go direct to queue
        $prev = $this->cfg['amd_enabled'] ?? false;
        $this->cfg['amd_enabled'] = false;
        $res = $this->originateLeadAsync($lead, LabHarness::customerChannel());
        $this->cfg['amd_enabled'] = $prev;
        return $res;
    }
}
