<?php
declare(strict_types=1);

namespace PredictiveDialerDev;

require_once __DIR__ . '/OutboundRoute.php';
require_once __DIR__ . '/AgentStatus.php';

final class Dialer
{
    private array $cfg;
    private CampaignDb $db;
    private AmiClient $ami;
    /** @var list<string>|null */
    private ?array $dialableCache = null;
    /** @var list<string> */
    private array $claimedExt = [];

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
        $members = OutboundRoute::extensions($this->cfg['pred_members'] ?? []);
        if ($members !== []) {
            try {
                return count($this->dialableOperators());
            } catch (\Throwable $e) {
                return 0;
            }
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

    /**
     * Snapshot the admin panel reads instead of querying AMI itself.
     * @return array{ts:int,pid:int,queue:string,free_agents:?int}
     */
    public function statusSnapshot(): array
    {
        try {
            $free = $this->freeAgents();
        } catch (\Throwable $e) {
            $free = null;
        }
        return [
            'ts' => time(),
            'pid' => getmypid(),
            'queue' => (string)($this->cfg['queue'] ?? ''),
            'free_agents' => $free,
        ];
    }

    /** How many new originates we may start this tick. */
    public function availableSlots(?int $campaignId = null): int
    {
        $queue = preg_replace('/[^\w\-]/', '', (string)$this->cfg['queue']) ?? '';
        $inFlight = $campaignId === null
            ? $this->db->countInFlight(0)
            : $this->db->countInFlight($campaignId);
        $maxAbs = max(1, (int)($this->cfg['max_concurrent'] ?? 1));
        $members = OutboundRoute::extensions($this->cfg['pred_members'] ?? []);
        // Operators are reserved only after a human answers, so ratio can dial extra customers.
        if ($members !== [] && empty($this->cfg['force_free_agents'])) {
            // dialableOperators() already excludes operators pinned to a live call,
            // so only leads still waiting for an operator may consume free slots.
            // Subtracting every in-flight lead here counted busy operators twice.
            return OutboundRoute::predictiveSlots(
                count($this->dialableOperators()),
                (float)($this->cfg['dial_ratio'] ?? 1.0),
                $maxAbs,
                $this->unassignedForOperator($campaignId, $queue)
            );
        }
        if ($campaignId !== null) {
            $inFlight = $this->db->countInFlightOnQueue($queue);
        }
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

    /**
     * Leads that still compete for an operator: ringing or queued, not pinned yet.
     * Counted across every campaign ringing the same queue — otherwise two campaigns
     * dial twice for the same free operator.
     */
    private function unassignedForOperator(?int $campaignId, string $queue): int
    {
        if ($queue !== '') {
            return $this->db->countUnassignedInFlightOnQueue($queue);
        }
        return $this->db->countUnassignedInFlight($campaignId === null ? 0 : $campaignId);
    }

    public function tick(): array
    {
        if (!empty($this->cfg['campaign_paused'])) {
            return ['ok' => true, 'msg' => 'кампания на паузе', 'started' => 0];
        }
        $this->db->resetStuckDialing(
            $this->stuckDialingSeconds(),
            (int)($this->cfg['max_attempts'] ?? 3),
            (int)($this->cfg['retry_delay_minutes'] ?? 30)
        );

        $this->claimedExt = [];
        $campaigns = $this->db->listRunnableCampaigns();
        if ($campaigns !== []) {
            $started = 0;
            $msgs = [];
            $baseCfg = $this->cfg;
            foreach ($campaigns as $camp) {
                $this->cfg = $this->cfgFromCampaign($baseCfg, $camp);
                $part = $this->tickOneCampaign((int)$camp['id']);
                $started += (int)($part['started'] ?? 0);
                if (!empty($part['msg'])) {
                    $msgs[] = '#' . $camp['id'] . ' ' . $part['msg'];
                }
            }
            $this->cfg = $baseCfg;
            if ($started === 0) {
                $msg = $msgs !== [] ? implode('; ', $msgs) : 'нет работы по активным кампаниям';
                return ['ok' => true, 'msg' => $msg, 'started' => 0];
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
        // Paused / ready campaigns must not wake the old number pool.
        if ($this->db->hasCampaigns()) {
            return ['ok' => true, 'msg' => 'нет запущенных кампаний', 'started' => 0];
        }

        // Legacy single-pool only when the wizard has no campaigns at all.
        return $this->tickOneCampaign(null);
    }

    /** Ring timeout can be 120s; the sweeper must wait longer than that. */
    private function stuckDialingSeconds(): int
    {
        $ringMs = (int)($this->cfg['ring_timeout_ms'] ?? 35000);
        $stuck = max(90, (int)($this->cfg['stuck_seconds'] ?? 90), (int)ceil($ringMs / 1000) + 45);
        foreach ($this->db->listRunnableCampaigns() as $camp) {
            $ring = (int)ceil(((int)($camp['ring_timeout_ms'] ?? 0)) / 1000);
            if ($ring > 0) {
                $stuck = max($stuck, $ring + 45);
            }
        }
        return $stuck;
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
        $cfg['wrapup_seconds'] = max(0, (int)($camp['wrapup_seconds'] ?? ($base['wrapup_seconds'] ?? 3)));
        if (!empty($camp['caller_id'])) {
            $cfg['caller_id'] = (string)$camp['caller_id'];
        }
        if (!empty($camp['caller_name'])) {
            $cfg['caller_name'] = (string)$camp['caller_name'];
        }
        $mode = CampaignDb::normalizeMode((string)($camp['mode'] ?? 'manager'));
        $cfg['campaign_mode'] = $mode;
        $cfg['amd_enabled'] = !empty($camp['amd_enabled']) || $mode === 'robot';
        $members = $camp['members'] ?? [];
        if (is_string($members)) {
            $decoded = json_decode($members, true);
            $members = is_array($decoded) ? $decoded : [];
        }
        $cfg['pred_members'] = is_array($members) ? $members : [];
        return $cfg;
    }

    private function tickOneCampaign(?int $campaignId): array
    {
        $this->dialableCache = null;
        // Without app_amd every call would be classified MACHINE and burned as "amd".
        $mode = (string)($this->cfg['campaign_mode'] ?? 'manager');
        if (
            $mode !== 'informant'
            && !empty($this->cfg['amd_enabled'])
            && empty($this->cfg['skip_dialplan_install'])
            && !AmdDialplan::amdAvailable()
        ) {
            return ['ok' => true, 'msg' => 'AMD недоступен: app_amd.so не загружен', 'started' => 0];
        }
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
    public function originateLeadAsync(array $lead, ?string $channelOverride = null, ?string $presetDial = null): array
    {
        $id = (int)$lead['id'];
        $phone = $lead['phone'];
        $ctx = $this->cfg['outgoing_context'] ?? 'outgoing';
        $cidNum = preg_replace('/\D+/', '', (string)($this->cfg['caller_id'] ?? $phone)) ?: $phone;
        $trunk = OutboundRoute::trunkForCid($cidNum, is_array($this->cfg['trunk_by_cid'] ?? null) ? $this->cfg['trunk_by_cid'] : []);
        if ($trunk !== '') {
            $ctx = OutboundRoute::contextName($trunk);
        }
        $channel = $channelOverride ?: ('Local/' . $phone . '@' . $ctx . '/n');
        $cidName = preg_replace('/[\r\n"]+/', '', (string)($this->cfg['caller_name'] ?? 'Продажи')) ?: 'Predictive';
        $queue = preg_replace('/[^\w\-]/', '', (string)$this->cfg['queue']) ?? '';
        // Plusofon PSTN needs real ring time; wizard/UI sometimes saved 5000 and cancelled early (AMI reason=3).
        $timeout = (int)($this->cfg['ring_timeout_ms'] ?? 35000);
        $timeout = max(20000, min(120000, $timeout));
        $members = OutboundRoute::extensions($this->cfg['pred_members'] ?? []);
        $waitPick = $members !== [] && empty($this->cfg['force_free_agents']) && $presetDial === null;
        $memberDial = $waitPick ? '' : ($presetDial !== null ? $presetDial : $this->memberDialForOriginate());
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
        if (empty($this->cfg['skip_dialplan_install'])) {
            AmdDialplan::ensure();
        }

        $play = '';
        if (($this->cfg['campaign_mode'] ?? '') === 'informant') {
            $play = preg_replace('/[^a-zA-Z0-9_\-\/]/', '', (string)($this->cfg['informant_playback'] ?? '')) ?? '';
        }
        $reserved = $this->singleExtension($memberDial);
        if ($reserved !== '' && !$waitPick) {
            $this->db->setReserved($id, $reserved);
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
            'Variable' => 'PREDICTIVE_LEAD_ID=' . $id . ',PRED_QUEUE=' . $queue
                . ($memberDial !== '' ? ',PRED_DIAL=' . $memberDial : '')
                . ($waitPick ? ',PRED_WAIT=1' : '')
                . ($play !== '' ? ',PRED_PLAY=' . $play : ''),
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
            $this->db->setReserved($id, null);
            [$maxAttempts, $retryDelay] = $this->attemptLimits($id);
            $final = $this->db->finishDialAttempt(
                $id,
                'failed',
                $err !== '' ? $err : json_encode($resp),
                $channel,
                $maxAttempts,
                $retryDelay
            );
            return ['ok' => false, 'msg' => "ошибка originate → $final: $err", 'lead' => $lead];
        }

        $this->db->mark($id, 'dialing', null, $channel);
        $this->db->setMeta($id, $actionId);
        $mode = $useAmd ? 'AMD' : 'direct';
        $via = $trunk !== '' ? $trunk : $ctx;
        $who = $memberDial !== '' ? ('операторы ' . str_replace('Local/', '', str_replace('@internal/n', '', $memberDial))) : $queue;
        return [
            'ok' => true,
            'msg' => "набор $phone → $bridgeCtx ($mode) → $who via $via",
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
            // Dialplan already decided: HUMAN event means the customer leg is still up.
            if ($status === 'HUMAN' || $status === 'NOTSURE') {
                $this->db->mark($leadId, 'connected', 'AMD=' . $status . ' ' . $cause, null);
                $picked = $this->assignOperator($leadId, (string)($msg['Channel'] ?? ''));
                $note = "лид $leadId человек (AMD {$status}" . ($cause !== '' ? "/{$cause}" : '') . ')';
                return $picked !== null ? ($note . ', ' . $picked) : $note;
            }
            $cur = $this->db->getLead($leadId);
            if (
                $cur
                && in_array((string)$cur['status'], ['retry', 'noanswer'], true)
                && str_contains((string)($cur['last_error'] ?? ''), 'оператор не ответил')
            ) {
                $this->db->mark($leadId, 'amd', 'AMD=' . $status . ' ' . $cause, null);
                $this->db->setReserved($leadId, null);
                return "лид $leadId автоответчик → amd";
            }
            if ($cur && !in_array($cur['status'], ['dialing', 'connected'], true)) {
                return null;
            }
            [$maxAttempts, $retryDelay] = $this->attemptLimits($leadId);
            $final = $this->db->finishDialAttempt(
                $leadId,
                'amd',
                'AMD=' . $status . ' ' . $cause,
                null,
                $maxAttempts,
                $retryDelay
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
            [$maxAttempts, $retryDelay] = $this->attemptLimits($leadId);
            $final = $this->db->finishDialAttempt(
                $leadId,
                $status,
                $err,
                $msg['Channel'] ?? null,
                $maxAttempts,
                $retryDelay
            );
            return "лид $leadId → $final";
        }
        if ($event === 'UserEvent' && ($msg['UserEvent'] ?? '') === 'PredictiveReady') {
            $leadId = (int)($msg['LeadID'] ?? 0);
            if ($leadId <= 0) {
                return null;
            }
            return $this->assignOperator($leadId, (string)($msg['Channel'] ?? ''));
        }
        if ($event === 'DialEnd' && strcasecmp((string)($msg['DialStatus'] ?? ''), 'ANSWER') === 0) {
            $dest = (string)($msg['DestChannel'] ?? '');
            if (!preg_match('/Local\/(\d{2,6})@internal/', $dest, $ext)) {
                return null;
            }
            $id = null;
            $uid = (string)($msg['Uniqueid'] ?? '');
            $linked = (string)($msg['Linkedid'] ?? '');
            if ($uid !== '') {
                $id = $this->db->findIdByUniqueId($uid);
            }
            if ($id === null && $linked !== '' && $linked !== $uid) {
                $id = $this->db->findIdByUniqueId($linked);
            }
            if ($id === null) {
                $id = $this->db->findIdByChannel((string)($msg['Channel'] ?? ''));
            }
            if ($id === null) {
                return null;
            }
            $this->db->setAgent($id, $ext[1]);
            return "лид $id оператор {$ext[1]}";
        }
        if ($event === 'Hangup') {
            $uid = (string)($msg['Uniqueid'] ?? '');
            $linked = (string)($msg['Linkedid'] ?? '');
            $channel = (string)($msg['Channel'] ?? '');
            // Local ;1 is the customer leg. It dies on reject while ;2 is still in AMD.
            if (preg_match('/;1$/', $channel)) {
                return null;
            }
            $id = null;
            if ($uid !== '') {
                $id = $this->db->findIdByUniqueId($uid);
            }
            if ($id === null && $linked !== '' && $linked !== $uid) {
                $id = $this->db->findIdByUniqueId($linked);
            }
            if ($id === null && $channel !== '') {
                $id = $this->db->findIdByChannel($channel);
            }
            if ($id === null) {
                return null;
            }
            $cur = $this->db->getLead($id);
            if ($cur && !in_array((string)$cur['status'], ['dialing', 'connected'], true)) {
                return null;
            }
            if ($cur && empty($cur['agent_ext'])) {
                // Operator Local/204@internal ;2 shares linkedid and must not end the attempt.
                if (!$this->isCustomerDialLeg($channel)) {
                    return null;
                }
                [$maxAttempts, $retryDelay] = $this->attemptLimits($id);
                $final = $this->db->finishDialAttempt(
                    $id,
                    'noanswer',
                    'оператор не ответил',
                    null,
                    $maxAttempts,
                    $retryDelay
                );
                return "лид $id без оператора → $final";
            }
            if ($cur && !empty($cur['agent_ext'])) {
                $this->noteWrap((string)$cur['agent_ext'], (int)$id);
            }
            $done = $this->db->completeLead($id);
            return $done ? "лид $done завершён" : null;
        }
        if ($event === 'QueueCallerAbandon') {
            $uid = (string)($msg['Uniqueid'] ?? '');
            $linked = (string)($msg['Linkedid'] ?? '');
            $id = null;
            if ($uid !== '') {
                $id = $this->db->findIdByUniqueId($uid);
            }
            if ($id === null && $linked !== '') {
                $id = $this->db->findIdByUniqueId($linked);
            }
            if ($id === null) {
                return null;
            }
            $cur = $this->db->getLead($id);
            if (!$cur || !in_array($cur['status'], ['dialing', 'connected'], true)) {
                return null;
            }
            if (!empty($cur['agent_ext'])) {
                $done = $this->db->completeLead($id);
                return $done ? "лид $done завершён" : null;
            }
            [$maxAttempts, $retryDelay] = $this->attemptLimits($id);
            $final = $this->db->finishDialAttempt(
                $id,
                'noanswer',
                'абонент покинул очередь',
                null,
                $maxAttempts,
                $retryDelay
            );
            return "лид $id покинул очередь → $final";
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
            foreach ($this->hangupTargets((string)($row['channel'] ?? '')) as $ch) {
                if ($this->hangupChannel($ch)) {
                    $hung[] = $ch;
                }
            }
        }
        return ['ok' => $ok, 'hungup' => $hung, 'inflight' => count($inflight)];
    }

    /** @return array{0:int,1:int} */
    private function attemptLimits(int $leadId): array
    {
        $max = (int)($this->cfg['max_attempts'] ?? 3);
        $delay = (int)($this->cfg['retry_delay_minutes'] ?? 30);
        $lead = $this->db->getLead($leadId);
        $campId = (int)($lead['campaign_id'] ?? 0);
        if ($campId > 0) {
            $camp = $this->db->getCampaign($campId);
            if ($camp) {
                $max = max(1, (int)$camp['max_attempts']);
                $delay = max(1, (int)$camp['retry_delay_minutes']);
            }
        }
        return [$max, $delay];
    }

    /** @return list<string> */
    private function dialableOperators(): array
    {
        if ($this->dialableCache !== null) {
            return $this->dialableCache;
        }
        $wanted = OutboundRoute::extensions($this->cfg['pred_members'] ?? []);
        if ($wanted === []) {
            $this->dialableCache = [];
            return [];
        }
        $queue = preg_replace('/[^\w\-]/', '', (string)$this->cfg['queue']) ?? '';
        try {
            $list = $this->ami->dialableExtensions($wanted, $queue);
        } catch (\Throwable $e) {
            $list = [];
        }
        $blocked = [];
        foreach ($this->db->reservedExtensions() as $ext) {
            $blocked[$ext] = true;
        }
        foreach ($this->claimedExt as $ext) {
            $blocked[$ext] = true;
        }
        foreach ($this->db->wrappedExtensions() as $ext) {
            $blocked[$ext] = true;
        }
        $out = [];
        $statuses = $this->agentStatuses();
        foreach ($list as $ext) {
            if (!empty($blocked[$ext])) {
                continue;
            }
            // Softphone status is authoritative: only operators who switched to
            // «Обзвон» take predictive calls. No statuses yet → legacy behaviour.
            if ($statuses !== [] && ($statuses[$ext] ?? '') !== AgentStatus::DIAL) {
                continue;
            }
            $out[] = $ext;
        }
        $this->dialableCache = $out;
        return $out;
    }

    /** @return array<string,string> extension => softphone status */
    private function agentStatuses(): array
    {
        if (array_key_exists('agent_statuses', $this->cfg) && is_array($this->cfg['agent_statuses'])) {
            return $this->cfg['agent_statuses'];
        }
        return AgentStatus::all();
    }

    private function claimOperatorDial(): string
    {
        $list = $this->dialableOperators();
        if ($list === []) {
            return '';
        }
        $ext = (string)array_shift($list);
        $this->dialableCache = $list;
        $this->claimedExt[] = $ext;
        return OutboundRoute::dialString([$ext]);
    }

    private function memberDialForOriginate(): string
    {
        $members = OutboundRoute::extensions($this->cfg['pred_members'] ?? []);
        if ($members === []) {
            return '';
        }
        if (!empty($this->cfg['force_free_agents'])) {
            return OutboundRoute::dialString($members);
        }
        return $this->claimOperatorDial();
    }

    private function singleExtension(string $dial): string
    {
        if ($dial === '' || str_contains($dial, '&')) {
            return '';
        }
        if (preg_match('/Local\/(\d{2,6})@internal/', $dial, $m)) {
            return $m[1];
        }
        return '';
    }

    private function noteWrap(string $ext, int $leadId = 0): void
    {
        $ext = preg_replace('/\D+/', '', $ext) ?? '';
        $sec = max(0, (int)($this->cfg['wrapup_seconds'] ?? 0));
        if ($leadId > 0) {
            // Post-call processing is a per-campaign setting; the worker's base
            // config only holds the legacy default.
            $sec = max(0, (int)($this->cfgForLead($leadId)['wrapup_seconds'] ?? $sec));
        }
        if ($ext === '' || $sec <= 0) {
            return;
        }
        $this->db->setWrap($ext, $sec);
    }

    private function cfgForLead(int $leadId): array
    {
        $lead = $this->db->getLead($leadId);
        if (!$lead) {
            return $this->cfg;
        }
        $campId = (int)($lead['campaign_id'] ?? 0);
        if ($campId <= 0) {
            return $this->cfg;
        }
        $camp = $this->db->getCampaign($campId);
        if (!$camp) {
            return $this->cfg;
        }
        $camp['members'] = json_decode((string)($camp['members_json'] ?? ''), true) ?: [];
        $camp['schedule'] = json_decode((string)($camp['schedule_json'] ?? ''), true) ?: [];
        return $this->cfgFromCampaign($this->cfg, $camp);
    }

    private function assignOperator(int $leadId, string $channel): ?string
    {
        $saved = $this->cfg;
        $this->cfg = $this->cfgForLead($leadId);
        $this->dialableCache = null;
        $members = OutboundRoute::extensions($this->cfg['pred_members'] ?? []);
        if ($members === [] || $channel === '') {
            $this->cfg = $saved;
            return null;
        }
        $dial = $this->claimOperatorDial();
        $this->cfg = $saved;
        $ext = $this->singleExtension($dial);
        if ($ext === '') {
            return null;
        }
        $this->db->setReserved($leadId, $ext);
        try {
            $resp = $this->ami->send([
                'Action' => 'Setvar',
                'Channel' => $channel,
                'Variable' => 'PRED_PICK',
                'Value' => $dial,
            ], 3.0);
        } catch (\Throwable $e) {
            $this->db->setReserved($leadId, null);
            return null;
        }
        if (($resp['Response'] ?? '') !== 'Success') {
            $this->db->setReserved($leadId, null);
            return null;
        }
        return "оператор $ext";
    }

    /** Customer ;2 only. Local/204@internal ;2 shares the linkedid and must not close the lead. */
    private function isCustomerDialLeg(string $channel): bool
    {
        if (!preg_match('/;2$/', $channel)) {
            return false;
        }
        return !preg_match('/^Local\/\d{2,6}@internal/', $channel);
    }

    /** @return list<string> */
    private function hangupTargets(string $channel): array
    {
        $channel = trim($channel);
        if ($channel === '') {
            return [];
        }
        $targets = [$channel];
        if (preg_match('/^(Local\/.+);[12]$/', $channel, $m)) {
            $targets[] = $m[1] . ';1';
            $targets[] = $m[1] . ';2';
        }
        return array_values(array_unique($targets));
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
