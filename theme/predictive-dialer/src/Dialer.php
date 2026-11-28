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
        $queue = preg_replace('/[^\w\-]/', '', (string)$this->cfg['queue']) ?? '';
        if ($queue === '') {
            return 0;
        }
        // Prefer AMI: php-fpm (www) cannot use asterisk.ctl / `asterisk -rx`.
        try {
            return $this->ami->countFreeQueueMembers($queue);
        } catch (\Throwable $e) {
            // fall through to CLI parse
        }
        $out = [];
        exec('asterisk -rx ' . escapeshellarg("queue show $queue") . ' 2>/dev/null', $out);
        $text = implode("\n", $out);
        $text = preg_replace('/\x1B\[[0-9;]*[a-zA-Z]/', '', $text) ?? $text;
        $free = 0;
        $inMembers = false;
        foreach (preg_split("/\r\n|\n|\r/", $text) as $line) {
            if (stripos($line, 'Members:') !== false) {
                $inMembers = true;
                continue;
            }
            if ($inMembers && (stripos($line, 'Callers:') !== false || stripos($line, 'No Callers') !== false)) {
                break;
            }
            if (!$inMembers) {
                // Fallback: still count free members if "Members:" header missing
                if (!preg_match('/\((Not in use|Waiting)\)/i', $line)) {
                    continue;
                }
            } elseif (!preg_match('/\((Not in use|Waiting)\)/i', $line)) {
                continue;
            }
            if (stripos($line, 'paused') !== false) {
                continue;
            }
            if (preg_match('/\(Unavailable\)|\(In use\)|\(Busy\)|\(Ringing\)|\(Invalid\)/i', $line)) {
                continue;
            }
            // Skip numbered caller rows like "1. SIP/..."
            if (preg_match('/^\s*\d+\.\s+/', $line)) {
                continue;
            }
            $free++;
        }
        return $free;
    }

    /** How many new originates we may start this tick. */
    public function availableSlots(?int $campaignId = null): int
    {
        $inFlight = $this->db->countInFlight($campaignId);
        $maxAbs = max(1, (int)($this->cfg['max_concurrent'] ?? 1));
        $free = $this->freeAgents();
        if ($free <= 0) {
            return 0;
        }
        $ratio = (float)($this->cfg['dial_ratio'] ?? 1.0);
        if ($ratio < 1.0) {
            $ratio = 1.0;
        }
        if ($ratio > 5.0) {
            $ratio = 5.0;
        }
        $target = (int)ceil($free * $ratio);
        $target = min($target, $maxAbs);
        return max(0, $target - $inFlight);
    }

    public function tick(): array
    {
        if (!empty($this->cfg['campaign_paused'])) {
            return ['ok' => true, 'msg' => 'кампания на паузе', 'started' => 0];
        }
        $this->db->resetStuckDialing(
            (int)($this->cfg['stuck_seconds'] ?? 90),
            (int)($this->cfg['max_attempts'] ?? 3),
            (int)($this->cfg['retry_delay_minutes'] ?? 30)
        );

        $campaigns = $this->db->listRunnableCampaigns();
        if ($campaigns !== []) {
            $started = 0;
            $msgs = [];
            $baseCfg = $this->cfg;
            foreach ($campaigns as $camp) {
                $this->cfg = $this->cfgFromCampaign($baseCfg, $camp);
                $part = $this->tickOneCampaign((int)$camp['id']);
                $started += (int)($part['started'] ?? 0);
                if (!empty($part['msg']) && (int)($part['started'] ?? 0) > 0) {
                    $msgs[] = '#' . $camp['id'] . ' ' . $part['msg'];
                }
            }
            $this->cfg = $baseCfg;
            if ($started === 0) {
                return ['ok' => true, 'msg' => 'нет работы по активным кампаниям', 'started' => 0];
            }
            return [
                'ok' => true,
                'msg' => "запущено $started: " . implode('; ', $msgs),
                'started' => $started,
            ];
        }

        // Running campaigns exist but all outside schedule — do NOT fall back to legacy
        // (legacy uses conf.json without campaign AMD/robot settings).
        if ($this->db->hasRunningCampaigns()) {
            return ['ok' => true, 'msg' => 'кампании вне окна расписания', 'started' => 0];
        }

        // Legacy single-pool (no campaign rows in running state)
        return $this->tickOneCampaign(null);
    }

    /** @param array<string,mixed> $base @param array<string,mixed> $camp */
    private function cfgFromCampaign(array $base, array $camp): array
    {
        $cfg = $base;
        $cfg['queue'] = (string)($camp['queue'] ?: ($base['queue'] ?? ''));
        $cfg['dial_ratio'] = (float)($camp['dial_ratio'] ?? 1.0);
        $cfg['max_concurrent'] = (int)($camp['max_concurrent'] ?? 3);
        $cfg['max_attempts'] = (int)($camp['max_attempts'] ?? 3);
        $cfg['retry_delay_minutes'] = (int)($camp['retry_delay_minutes'] ?? 30);
        $cfg['ring_timeout_ms'] = (int)($camp['ring_timeout_ms'] ?? 35000);
        if (!empty($camp['caller_id'])) {
            $cfg['caller_id'] = (string)$camp['caller_id'];
        }
        if (!empty($camp['caller_name'])) {
            $cfg['caller_name'] = (string)$camp['caller_name'];
        }
        $mode = CampaignDb::normalizeMode((string)($camp['mode'] ?? 'manager'));
        $cfg['campaign_mode'] = $mode;
        $cfg['amd_enabled'] = !empty($camp['amd_enabled']) || $mode === 'robot';
        return $cfg;
    }

    private function tickOneCampaign(?int $campaignId): array
    {
        $slots = $this->availableSlots($campaignId);
        if ($slots <= 0) {
            $free = $this->freeAgents();
            if ($free <= 0) {
                return ['ok' => true, 'msg' => 'нет свободных агентов', 'started' => 0];
            }
            return ['ok' => true, 'msg' => 'слоты заняты (набор / лимит)', 'started' => 0];
        }

        $started = 0;
        $msgs = [];
        $channelOverride = !empty($this->cfg['lab_mode']) ? LabHarness::customerChannel() : null;
        for ($i = 0; $i < $slots; $i++) {
            $lead = $this->db->nextDialable($campaignId);
            if (!$lead) {
                if ($started === 0) {
                    return ['ok' => true, 'msg' => 'очередь номеров пуста', 'started' => 0];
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
        $cidNum = preg_replace('/\D+/', '', (string)($this->cfg['caller_id'] ?? $phone)) ?: $phone;
        $cidName = preg_replace('/[\r\n"]+/', '', (string)($this->cfg['caller_name'] ?? 'Продажи')) ?: 'Predictive';
        $queue = preg_replace('/[^\w\-]/', '', (string)$this->cfg['queue']) ?? '';
        // Plusofon PSTN needs real ring time; wizard/UI sometimes saved 5000 and cancelled early (AMI reason=3).
        $timeout = (int)($this->cfg['ring_timeout_ms'] ?? 35000);
        $timeout = max(20000, min(120000, $timeout));
        $actionId = 'pred-' . $id . '-' . bin2hex(random_bytes(3));
        $mode = CampaignDb::normalizeMode((string)($this->cfg['campaign_mode'] ?? 'manager'));
        $useAmd = !empty($this->cfg['amd_enabled']) || $mode === 'robot';
        if ($mode === 'informant') {
            $bridgeCtx = 'pred-informant';
            $useAmd = false;
        } else {
            $bridgeCtx = $useAmd ? 'pred-bridge' : 'pred-bridge-direct';
        }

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

        $err = (string)($resp['Message'] ?? '');
        if (($resp['Response'] ?? '') !== 'Success') {
            // Transport timeout: Asterisk may still have queued the call — keep dialing.
            if (stripos($err, 'AMI timeout') !== false) {
                $this->db->mark($id, 'dialing', 'AMI timeout — ждём события', $channel);
                $this->db->setMeta($id, $actionId);
                return [
                    'ok' => true,
                    'msg' => "набор $phone (AMI timeout, ждём события)",
                    'lead' => $lead,
                    'action_id' => $actionId,
                    'uncertain' => true,
                ];
            }
            $final = $this->db->finishDialAttempt(
                $id,
                'failed',
                $err !== '' ? $err : json_encode($resp),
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
            $cause = (string)($msg['Cause'] ?? '');
            // Silent pickup is often classified MACHINE/INITIALSILENCE — treat as human.
            $silentHuman = $status === 'NOTSURE'
                || ($status === 'MACHINE' && str_starts_with($cause, 'INITIALSILENCE'));
            if ($status === 'HUMAN' || $silentHuman) {
                $this->db->mark($leadId, 'connected', 'AMD=' . $status . ' ' . $cause, null);
                return "лид $leadId человек (AMD {$status}" . ($cause !== '' ? "/{$cause}" : '') . ')';
            }
            $cur = $this->db->getLead($leadId);
            if ($cur && !in_array($cur['status'], ['dialing', 'connected'], true)) {
                return null;
            }
            $final = $this->db->finishDialAttempt(
                $leadId,
                'amd',
                'AMD=' . $status . ' ' . $cause,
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
                $cur = $this->db->getLead($leadId);
                if (!$cur || !in_array($cur['status'], ['dialing', 'connected'], true)) {
                    // Late Success after AMD/terminal — only refresh ids, do not reopen.
                    if (!empty($msg['Uniqueid'])) {
                        $this->db->setUniqueId(
                            $leadId,
                            (string)$msg['Uniqueid'],
                            $msg['Channel'] ?? null,
                            $msg['Linkedid'] ?? null
                        );
                    }
                    return null;
                }
                $this->db->mark($leadId, 'connected', "reason=$reason", $msg['Channel'] ?? null);
                if (!empty($msg['Uniqueid'])) {
                    $this->db->setUniqueId(
                        $leadId,
                        (string)$msg['Uniqueid'],
                        $msg['Channel'] ?? null,
                        $msg['Linkedid'] ?? null
                    );
                }
                return "лид $leadId ответил";
            }
            $cur = $this->db->getLead($leadId);
            if ($cur && !in_array($cur['status'], ['dialing', 'connected'], true)) {
                return null;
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
            $uid = (string)($msg['Uniqueid'] ?? '');
            $linked = (string)($msg['Linkedid'] ?? '');
            $channel = (string)($msg['Channel'] ?? '');
            $id = null;
            if ($uid !== '') {
                $id = $this->db->markCompletedByUniqueId($uid);
            }
            if ($id === null && $linked !== '' && $linked !== $uid) {
                $id = $this->db->markCompletedByUniqueId($linked);
            }
            if ($id === null && $channel !== '') {
                $id = $this->db->markCompletedByChannel($channel);
            }
            return $id ? "лид $id завершён" : null;
        }
        if ($event === 'QueueCallerAbandon') {
            $uid = (string)($msg['Uniqueid'] ?? '');
            $linked = (string)($msg['Linkedid'] ?? '');
            $id = null;
            if ($uid !== '') {
                $id = $this->db->markCompletedByUniqueId($uid);
            }
            if ($id === null && $linked !== '') {
                $id = $this->db->markCompletedByUniqueId($linked);
            }
            return $id ? "лид $id покинул очередь" : null;
        }
        if ($event === 'AgentConnect' || $event === 'QueueMemberConnected') {
            $uid = $msg['Uniqueid'] ?? '';
            $linked = $msg['Linkedid'] ?? '';
            $member = $msg['MemberName'] ?? $msg['Interface'] ?? '';
            $id = null;
            if ($uid !== '') {
                $id = $this->db->findIdByUniqueId((string)$uid);
            }
            if ($id === null && $linked !== '') {
                $id = $this->db->findIdByUniqueId((string)$linked);
            }
            if ($id && preg_match('/(\d{2,6})/', (string)$member, $m)) {
                $this->db->setAgent($id, $m[1]);
            }
        }
        return null;
    }

    /** Hang up in-flight channels for a phone after DNC. */
    public function enforceDnc(string $phone, ?string $reason = null): array
    {
        $inflight = $this->db->listInflightByPhone($phone);
        $ok = $this->db->addDnc($phone, $reason);
        $hung = [];
        foreach ($inflight as $row) {
            $ch = (string)($row['channel'] ?? '');
            if ($ch === '') {
                continue;
            }
            if ($this->hangupChannel($ch)) {
                $hung[] = $ch;
            }
        }
        return ['ok' => $ok, 'hungup' => $hung, 'inflight' => count($inflight)];
    }

    public function hangupChannel(string $channel): bool
    {
        $channel = trim($channel);
        if ($channel === '') {
            return false;
        }
        try {
            $resp = $this->ami->send([
                'Action' => 'Hangup',
                'Channel' => $channel,
            ], 3.0);
            return ($resp['Response'] ?? '') === 'Success';
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function testInternal(string $ext): array
    {
        $ext = preg_replace('/\D+/', '', $ext) ?? '';
        if ($ext === '') {
            return ['ok' => false, 'msg' => 'bad extension'];
        }
        AmdDialplan::install();
        $channel = 'Local/' . $ext . '@internal/n';
        $queue = preg_replace('/[^\w\-]/', '', (string)$this->cfg['queue']) ?? '';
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
        $prev = $this->cfg['amd_enabled'] ?? false;
        $this->cfg['amd_enabled'] = false;
        $res = $this->originateLeadAsync($lead, LabHarness::customerChannel());
        $this->cfg['amd_enabled'] = $prev;
        return $res;
    }
}
