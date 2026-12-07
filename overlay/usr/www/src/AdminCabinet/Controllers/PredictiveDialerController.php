<?php
/*
 * SkyScale — Predictive Dialer (progressive) admin page
 */

namespace MikoPBX\AdminCabinet\Controllers;

class PredictiveDialerController extends BaseController
{
    private const MODULE_DIR = '/storage/usbdisk1/mikopbx/custom_modules/PredictiveDialerDev';

    public function initialize(): void
    {
        parent::initialize();
        $this->view->submitMode = null;
    }

    public function indexAction(): void
    {
        $this->ensureModuleFiles();
        $cfg = $this->loadConfig();
        try {
            $status = $this->buildStatus($cfg);
            $campaigns = $this->safeCampaigns();
        } catch (\Throwable $e) {
            $status = [
                'leads' => [],
                'recent' => [],
                'free_agents' => null,
                'ami_error' => 'DB: ' . $e->getMessage(),
                'queue' => $cfg['queue'] ?? '',
                'lab_mode' => !empty($cfg['lab_mode']),
                'worker_pid' => $this->workerPid(self::MODULE_DIR . '/data/worker.pid'),
                'max_concurrent' => $cfg['max_concurrent'] ?? 1,
                'caller_id' => $cfg['caller_id'] ?? '',
                'caller_name' => $cfg['caller_name'] ?? '',
                'ring_timeout_ms' => $cfg['ring_timeout_ms'] ?? 35000,
                'max_attempts' => $cfg['max_attempts'] ?? 3,
                'retry_delay_minutes' => $cfg['retry_delay_minutes'] ?? 30,
                'dial_ratio' => $cfg['dial_ratio'] ?? 1.0,
                'amd_enabled' => !empty($cfg['amd_enabled']),
                'campaign_paused' => !empty($cfg['campaign_paused']),
                'dnc_count' => 0,
                'dnc' => [],
                'worker_log' => '',
                'campaigns' => [],
            ];
            $campaigns = [];
        }
        $this->view->cfg = $cfg;
        $this->view->status = $status;
        $this->view->queues = $this->loadQueues();
        $this->view->campaigns = $campaigns;
        $this->view->moduleReady = is_file(self::MODULE_DIR . '/bin/cli.php');
    }

    public function statusAction(): void
    {
        $this->ensureModuleFiles();
        $cfg = $this->loadConfig();
        $this->view->success = true;
        try {
            $data = $this->buildStatus($cfg);
            $data['campaigns'] = $this->safeCampaigns();
        } catch (\Throwable $e) {
            $data = [
                'leads' => [],
                'recent' => [],
                'free_agents' => null,
                'ami_error' => 'DB: ' . $e->getMessage(),
                'queue' => $cfg['queue'] ?? '',
                'worker_pid' => $this->workerPid(self::MODULE_DIR . '/data/worker.pid'),
                'dnc_count' => 0,
                'dnc' => [],
                'campaigns' => [],
            ];
        }
        $this->view->data = $data;
        $this->view->message = '';
    }

    public function queueMembersAction(): void
    {
        $this->view->success = true;
        $queue = trim((string)$this->request->get('queue'));
        $this->view->data = ['members' => $this->loadQueueMembers($queue)];
        $this->view->message = '';
    }

    public function campaignStatsAction(): void
    {
        $this->view->success = false;
        $this->ensureModuleFiles();
        $id = (int)$this->request->getPost('id');
        if ($id <= 0) {
            $this->view->message = 'Кампания не найдена';
            return;
        }
        $db = $this->db();
        $campaign = $db->getCampaign($id);
        if (!$campaign) {
            $this->view->message = 'Кампания не найдена';
            return;
        }
        $from = $this->statDate('date_from');
        $to = $this->statDate('date_to');
        $q = trim((string)$this->request->getPost('q'));
        $groups = json_decode((string)$this->request->getPost('statuses'), true);
        $statuses = $this->statStatuses(is_array($groups) ? $groups : []);
        $limitRaw = $this->request->getPost('limit');
        $limit = $limitRaw === null ? 200 : (int)$limitRaw;
        if ($limit < 0) {
            $limit = 200;
        }
        // The UI sends 0 for "all rows"; cap it so a huge export cannot exhaust memory.
        if ($limit === 0 || $limit > 50000) {
            $limit = 50000;
        }
        $this->view->success = true;
        $this->view->message = '';
        $this->view->data = [
            'campaign' => ['id' => $id, 'name' => (string)$campaign['name']],
            'summary' => $db->campaignLeadSummary($id, $from, $to, $q),
            'rows' => $db->listCampaignLeads($id, $statuses, $from, $to, $q, $limit),
            'matched' => $db->countCampaignLeads($id, $statuses, $from, $to, $q),
        ];
    }

    private function statDate(string $key): ?string
    {
        $value = trim((string)$this->request->getPost($key));
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    /** @param array<int|string,mixed> $groups @return list<string> */
    private function statStatuses(array $groups): array
    {
        $map = [
            'amd' => ['amd'],
            'ndz' => ['noanswer', 'failed', 'retry'],
            'talk' => ['connected', 'completed'],
        ];
        $out = [];
        foreach ($groups as $group) {
            $key = (string)$group;
            if (isset($map[$key])) {
                $out = array_merge($out, $map[$key]);
            }
        }
        return array_values(array_unique($out));
    }

    public function campaignInfoAction(): void
    {
        $this->view->success = false;
        $this->ensureModuleFiles();
        $id = (int)$this->request->get('id');
        $camp = $id > 0 ? $this->db()->getCampaign($id) : null;
        if (!$camp) {
            $this->view->message = 'Кампания не найдена';
            return;
        }
        $camp['members'] = json_decode((string)($camp['members_json'] ?? ''), true) ?: [];
        $camp['schedule'] = json_decode((string)($camp['schedule_json'] ?? ''), true)
            ?: \PredictiveDialerDev\CampaignDb::defaultSchedule();
        $camp['leads'] = $this->db()->countByStatusForCampaign($id);
        $camp['leads_total'] = array_sum($camp['leads']);
        $this->view->success = true;
        $this->view->message = '';
        $this->view->data = ['campaign' => $camp];
    }

    public function updateCampaignAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $id = (int)$this->request->getPost('id');
        $db = $this->db();
        $cur = $id > 0 ? $db->getCampaign($id) : null;
        if (!$cur) {
            $this->view->message = 'Кампания не найдена';
            return;
        }
        $name = trim((string)$this->request->getPost('name'));
        if ($name === '') {
            $this->view->message = 'Укажите название кампании';
            return;
        }
        $mode = (string)$this->request->getPost('mode');
        $queue = trim((string)$this->request->getPost('queue'));
        if ($queue === '' || !in_array($queue, array_column($this->loadQueues(), 'uniqid'), true)) {
            $this->view->message = 'Выберите существующую очередь';
            return;
        }

        $payload = ['name' => $name, 'mode' => $mode, 'queue' => $queue];

        if ($this->request->getPost('members') !== null) {
            $membersRaw = (string)$this->request->getPost('members');
            $members = json_decode($membersRaw, true);
            if (!is_array($members)) {
                $members = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $membersRaw) ?: [])));
            }
            $payload['members'] = $members;
        }
        if ($this->request->getPost('schedule') !== null) {
            $schedule = json_decode((string)$this->request->getPost('schedule'), true);
            if (!is_array($schedule)) {
                $schedule = json_decode((string)($cur['schedule_json'] ?? ''), true)
                    ?: \PredictiveDialerDev\CampaignDb::defaultSchedule();
            }
            $days = $this->request->getPost('days');
            if (is_array($days)) {
                $schedule['days'] = array_values(array_map('intval', $days));
            }
            $start = trim((string)$this->request->getPost('schedule_start'));
            $end = trim((string)$this->request->getPost('schedule_end'));
            if ($start !== '') {
                $schedule['start'] = $start;
            }
            if ($end !== '') {
                $schedule['end'] = $end;
            }
            $payload['schedule'] = $schedule;
        }

        $ratio = $this->request->getPost('dial_ratio');
        if ($ratio !== null) {
            $payload['dial_ratio'] = (float)str_replace(',', '.', (string)$ratio);
        }
        $maxc = $this->request->getPost('max_concurrent');
        if ($maxc !== null) {
            $payload['max_concurrent'] = (int)$maxc;
        }
        $maxa = $this->request->getPost('max_attempts');
        if ($maxa !== null) {
            $payload['max_attempts'] = (int)$maxa;
        }
        $retry = $this->request->getPost('retry_delay_minutes');
        if ($retry !== null) {
            $payload['retry_delay_minutes'] = (int)$retry;
        }
        $wrapup = $this->request->getPost('wrapup_seconds');
        if ($wrapup !== null) {
            $payload['wrapup_seconds'] = max(0, min(600, (int)$wrapup));
        }
        $cid = $this->request->getPost('caller_id');
        if ($cid !== null) {
            $payload['caller_id'] = preg_replace('/\D+/', '', (string)$cid) ?? '';
        }
        $cname = $this->request->getPost('caller_name');
        if ($cname !== null) {
            $payload['caller_name'] = trim((string)$cname);
        }
        $amd = $this->request->getPost('amd_enabled');
        if ($amd !== null) {
            $payload['amd_enabled'] = (string)$amd === '1' || $mode === 'robot';
        } elseif ($mode === 'robot') {
            $payload['amd_enabled'] = true;
        }

        try {
            if (!$db->updateCampaign($id, $payload)) {
                $this->view->message = 'Кампания не найдена';
                return;
            }
            // Keep the worker's base config in sync when a running campaign is edited.
            $updated = $db->getCampaign($id);
            if ($updated && (string)$updated['status'] === 'running') {
                $cfg = $this->loadConfig();
                if (!empty($updated['queue'])) {
                    $cfg['queue'] = (string)$updated['queue'];
                }
                $cfg['amd_enabled'] = !empty($updated['amd_enabled']) || $mode === 'robot';
                if (!empty($updated['caller_id'])) {
                    $cfg['caller_id'] = (string)$updated['caller_id'];
                }
                if (!empty($updated['caller_name'])) {
                    $cfg['caller_name'] = (string)$updated['caller_name'];
                }
                try {
                    $this->saveConfig($cfg);
                } catch (\Throwable $e) {
                    // Read-only conf.json must not break saving campaign settings.
                }
            }
            $raw = $this->readCampaignContacts();
            $import = ['added' => 0, 'skipped' => 0, 'invalid' => 0];
            if ($raw !== '') {
                $import = $db->importText($raw, $id, false);
            }
            if (!empty($payload['amd_enabled']) || $mode === 'robot' || $mode === 'informant') {
                $this->requireDialer();
                \PredictiveDialerDev\AmdDialplan::ensure();
            }
            $this->view->success = true;
            $msg = "Кампания «{$name}» обновлена";
            if ($import['added'] > 0) {
                $msg .= ", контактов добавлено: {$import['added']}";
            }
            if ($import['skipped'] > 0) {
                $msg .= ", пропущено: {$import['skipped']}";
            }
            if ($import['invalid'] > 0) {
                $msg .= ", неверных: {$import['invalid']}";
            }
            $this->view->message = $msg;
            $this->view->data = [
                'id' => $id,
                'import' => $import,
                'campaigns' => $this->safeCampaigns(),
                'status' => $this->buildStatus($this->loadConfig()),
            ];
        } catch (\Throwable $e) {
            $this->view->message = 'Ошибка сохранения: ' . $e->getMessage();
        }
    }

    /** Contacts pasted into the textarea plus an optional CSV/XLSX upload. */
    private function readCampaignContacts(): string
    {
        $phones = trim((string)$this->request->getPost('phones'));
        if ($phones !== '') {
            $phones = preg_replace('/[\s,;]+/', "\n", $phones) ?? '';
        }
        return trim($phones . "\n" . $this->readUploadedLeadsText());
    }

    public function previewImportAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $raw = $this->readUploadedLeadsText();
        if (trim($raw) === '') {
            $this->view->message = 'Пустой файл (CSV/XLSX)';
            return;
        }
        $res = $this->db()->importText($raw, null, true);
        $this->view->success = true;
        $this->view->message = "Найдено номеров: {$res['added']}, неверных: {$res['invalid']}, пропущено: {$res['skipped']} (стоп-лист или уже был разговор)";
        $this->view->data = $res;
    }

    public function createCampaignAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $name = trim((string)$this->request->getPost('name'));
        if ($name === '') {
            $this->view->message = 'Укажите название кампании';
            return;
        }
        $mode = (string)$this->request->getPost('mode');
        $queue = trim((string)$this->request->getPost('queue'));
        // A campaign without a real queue dials into Queue('') — the client hears silence.
        if ($queue === '' || !in_array($queue, array_column($this->loadQueues(), 'uniqid'), true)) {
            $this->view->message = 'Выберите существующую очередь — без неё кампания не сможет звонить';
            return;
        }
        $membersRaw = (string)$this->request->getPost('members');
        $members = json_decode($membersRaw, true);
        if (!is_array($members)) {
            $members = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $membersRaw) ?: [])));
        }
        $scheduleRaw = (string)$this->request->getPost('schedule');
        $schedule = json_decode($scheduleRaw, true);
        if (!is_array($schedule)) {
            $schedule = \PredictiveDialerDev\CampaignDb::defaultSchedule();
        }
        $days = $this->request->getPost('days');
        if (is_array($days)) {
            $schedule['days'] = array_values(array_map('intval', $days));
        }
        $start = trim((string)$this->request->getPost('schedule_start'));
        $end = trim((string)$this->request->getPost('schedule_end'));
        if ($start !== '') {
            $schedule['start'] = $start;
        }
        if ($end !== '') {
            $schedule['end'] = $end;
        }

        $wrapupRaw = $this->request->getPost('wrapup_seconds');
        $wrapup = ($wrapupRaw === null || $wrapupRaw === '') ? 3 : max(0, min(600, (int)$wrapupRaw));

        $payload = [
            'name' => $name,
            'mode' => $mode,
            'queue' => $queue,
            'members' => $members,
            'schedule' => $schedule,
            'dial_ratio' => (float)str_replace(',', '.', (string)$this->request->getPost('dial_ratio')),
            'max_concurrent' => (int)$this->request->getPost('max_concurrent'),
            'max_attempts' => (int)$this->request->getPost('max_attempts'),
            'retry_delay_minutes' => (int)$this->request->getPost('retry_delay_minutes'),
            'ring_timeout_ms' => max(20000, min(120000, (int)$this->request->getPost('ring_timeout_ms') ?: 35000)),
            'wrapup_seconds' => $wrapup,
            'caller_id' => preg_replace('/\D+/', '', (string)$this->request->getPost('caller_id')) ?? '',
            'caller_name' => trim((string)$this->request->getPost('caller_name')),
            'amd_enabled' => (string)$this->request->getPost('amd_enabled') === '1' || $mode === 'robot',
            'status' => 'ready',
        ];
        try {
            $id = $this->db()->createCampaign($payload);
            $raw = $this->readUploadedLeadsText();
            $import = ['added' => 0, 'skipped' => 0, 'invalid' => 0];
            if (trim($raw) !== '') {
                $import = $this->db()->importText($raw, $id, false);
            }
            if ($payload['amd_enabled'] || $mode === 'robot' || $mode === 'informant') {
                $this->requireDialer();
                \PredictiveDialerDev\AmdDialplan::ensure();
            }
            // Sync global queue default to this campaign for worker AMI checks
            $cfg = $this->loadConfig();
            if ($queue !== '') {
                $cfg['queue'] = $queue;
                $this->saveConfig($cfg);
            }
            $this->view->success = true;
            $this->view->message = "Кампания «{$name}» создана, номеров: {$import['added']}";
            $this->view->data = [
                'id' => $id,
                'import' => $import,
                'campaigns' => $this->safeCampaigns(),
                'status' => $this->buildStatus($this->loadConfig()),
            ];
        } catch (\Throwable $e) {
            $this->view->message = 'Ошибка создания: ' . $e->getMessage();
        }
    }

    public function setCampaignStatusAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $id = (int)$this->request->getPost('id');
        $status = trim((string)$this->request->getPost('status'));
        $ok = $this->db()->setCampaignStatus($id, $status);
        if ($ok && $status === 'running') {
            $camp = $this->db()->getCampaign($id);
            if ($camp) {
                $cfg = $this->loadConfig();
                if (!empty($camp['queue'])) {
                    $cfg['queue'] = (string)$camp['queue'];
                }
                $mode = \PredictiveDialerDev\CampaignDb::normalizeMode((string)($camp['mode'] ?? 'manager'));
                $cfg['amd_enabled'] = !empty($camp['amd_enabled']) || $mode === 'robot';
                $cfg['campaign_paused'] = false;
                if (!empty($camp['caller_id'])) {
                    $cfg['caller_id'] = (string)$camp['caller_id'];
                }
                if (!empty($camp['caller_name'])) {
                    $cfg['caller_name'] = (string)$camp['caller_name'];
                }
                $this->saveConfig($cfg);
                if ($cfg['amd_enabled']) {
                    $this->requireDialer();
                    \PredictiveDialerDev\AmdDialplan::ensure();
                }
            }
            // auto-start worker if not running
            if (!$this->workerPid(self::MODULE_DIR . '/data/worker.pid')) {
                $this->spawnWorker(false);
            }
        }
        $this->view->success = $ok;
        $this->view->message = $ok ? 'Статус обновлён' : 'Кампания не найдена';
        $this->view->data = [
            'campaigns' => $this->safeCampaigns(),
            'status' => $this->buildStatus($this->loadConfig()),
        ];
    }

    public function deleteCampaignAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $id = (int)$this->request->getPost('id');
        $inflight = $this->db()->countInFlight($id);
        if ($inflight > 0) {
            $this->view->message = "Нельзя удалить: {$inflight} активных звонков. Дождитесь завершения.";
            return;
        }
        $ok = $this->db()->deleteCampaign($id);
        $this->view->success = $ok;
        $this->view->message = $ok ? 'Кампания удалена' : 'Не найдена';
        $this->view->data = ['campaigns' => $this->safeCampaigns()];
    }

    public function addAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $db = $this->db();
        $raw = trim((string)$this->request->getPost('phones'));
        $added = 0;
        $skipped = 0;
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $p) {
            $p = trim((string)$p);
            if ($p === '') {
                continue;
            }
            if ($db->addPhone($p)) {
                $added++;
            } else {
                $skipped++;
            }
        }
        $this->view->success = true;
        $this->view->message = "Добавлено: {$added}" . ($skipped ? ", пропущено: {$skipped}" : '')
            . ($db->hasCampaigns() ? '. Общий пул не прозванивается при наличии кампаний — загружайте базу в кампанию' : '');
        $this->view->data = ['added' => $added, 'skipped' => $skipped, 'leads' => $db->countByStatus()];
    }

    public function importCsvAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $raw = '';
        if ($this->request->hasFiles()) {
            foreach ($this->request->getUploadedFiles() as $file) {
                if ($file->getError() === UPLOAD_ERR_OK) {
                    $raw .= (string)file_get_contents($file->getTempName()) . "\n";
                }
            }
        }
        if ($raw === '') {
            $raw = (string)$this->request->getPost('csv');
        }
        if (trim($raw) === '') {
            $this->view->message = 'Пустой CSV';
            return;
        }
        $res = $this->db()->importText($raw);
        $this->view->success = true;
        $this->view->message = "CSV: добавлено {$res['added']}, пропущено {$res['skipped']}, неверных {$res['invalid']}"
            . ($this->db()->hasCampaigns() ? '. Общий пул не прозванивается при наличии кампаний' : '');
        $this->view->data = $res + ['status' => $this->buildStatus($this->loadConfig())];
    }

    public function addDncAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $raw = trim((string)$this->request->getPost('phones'));
        $reason = trim((string)$this->request->getPost('reason')) ?: 'ручной стоп-лист';
        $added = 0;
        $invalid = 0;
        $hung = 0;
        $cfg = $this->loadConfig();
        $db = $this->db();
        $this->requireDialer();
        // One AMI connection for the whole batch, not one per phone.
        $ami = null;
        $dialer = null;
        try {
            $ami = new \PredictiveDialerDev\AmiClient($cfg['ami'] ?? []);
            $ami->connect();
            $dialer = new \PredictiveDialerDev\Dialer($cfg, $db, $ami);
        } catch (\Throwable $e) {
            $ami = null;
        }
        try {
            foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $p) {
                $p = trim((string)$p);
                if ($p === '') {
                    continue;
                }
                if ($dialer !== null) {
                    try {
                        $res = $dialer->enforceDnc($p, $reason);
                        if (!empty($res['ok'])) {
                            $added++;
                            $hung += count($res['hungup'] ?? []);
                        } else {
                            $invalid++;
                        }
                        continue;
                    } catch (\Throwable $e) {
                        // AMI dropped mid-batch — fall back to the database only.
                        $dialer = null;
                    }
                }
                if ($db->addDnc($p, $reason)) {
                    $added++;
                } else {
                    $invalid++;
                }
            }
        } finally {
            if ($ami !== null) {
                $ami->disconnect();
            }
        }
        $this->view->success = true;
        $msg = "В стоп-лист: {$added}";
        if ($hung > 0) {
            $msg .= ", снято звонков: {$hung}";
        }
        if ($invalid) {
            $msg .= ", ошибок: {$invalid}";
        }
        $this->view->message = $msg;
        $this->view->data = ['status' => $this->buildStatus($cfg)];
    }

    public function importDncAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $raw = '';
        if ($this->request->hasFiles()) {
            foreach ($this->request->getUploadedFiles() as $file) {
                if ($file->getError() === UPLOAD_ERR_OK) {
                    $raw .= (string)file_get_contents($file->getTempName()) . "\n";
                }
            }
        }
        if ($raw === '') {
            $raw = (string)$this->request->getPost('csv');
        }
        if (trim($raw) === '') {
            $this->view->message = 'Пустой файл стоп-листа';
            return;
        }
        $res = $this->db()->importDncText($raw, 'импорт CSV');
        $this->view->success = true;
        $this->view->message = "Стоп-лист: добавлено {$res['added']}, уже были {$res['skipped']}, неверных {$res['invalid']}";
        $this->view->data = $res + ['status' => $this->buildStatus($this->loadConfig())];
    }

    public function removeDncAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $phone = trim((string)$this->request->getPost('phone'));
        $ok = $this->db()->removeDnc($phone);
        $this->view->success = $ok;
        $this->view->message = $ok ? 'Удалено из стоп-листа' : 'Номер не найден в стоп-листе';
        $this->view->data = ['status' => $this->buildStatus($this->loadConfig())];
    }

    public function saveConfigAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $cfg = $this->loadConfig();
        $queue = trim((string)$this->request->getPost('queue'));
        if ($queue !== '') {
            $cfg['queue'] = $queue;
        }
        $cid = preg_replace('/\D+/', '', (string)$this->request->getPost('caller_id')) ?? '';
        if ($cid !== '') {
            $cfg['caller_id'] = $cid;
        }
        $cname = trim((string)$this->request->getPost('caller_name'));
        if ($cname !== '') {
            $cfg['caller_name'] = $cname;
        }
        $max = (int)$this->request->getPost('max_concurrent');
        if ($max > 0) {
            $cfg['max_concurrent'] = max(1, min(10, $max));
        }
        $ring = (int)$this->request->getPost('ring_timeout_ms');
        if ($ring > 0) {
            $cfg['ring_timeout_ms'] = max(5000, min(120000, $ring));
        }
        $cfg['lab_mode'] = (string)$this->request->getPost('lab_mode') === '1';
        $cfg['force_free_agents'] = $cfg['lab_mode'] ? 1 : 0;
        $maxAtt = (int)$this->request->getPost('max_attempts');
        if ($maxAtt > 0) {
            $cfg['max_attempts'] = max(1, min(10, $maxAtt));
        }
        $retryMin = (int)$this->request->getPost('retry_delay_minutes');
        if ($retryMin > 0) {
            $cfg['retry_delay_minutes'] = max(1, min(1440, $retryMin));
        }
        $cfg['campaign_paused'] = (string)$this->request->getPost('campaign_paused') === '1';
        $cfg['amd_enabled'] = (string)$this->request->getPost('amd_enabled') === '1';
        $ratio = (float)str_replace(',', '.', (string)$this->request->getPost('dial_ratio'));
        if ($ratio >= 1.0) {
            $cfg['dial_ratio'] = min(5.0, round($ratio, 2));
        }
        try {
            $this->saveConfig($cfg);
            if ($cfg['amd_enabled']) {
                $this->requireDialer();
                \PredictiveDialerDev\AmdDialplan::ensure();
            }
        } catch (\Throwable $e) {
            $this->view->message = 'Не удалось сохранить: ' . $e->getMessage();
            return;
        }
        $this->view->success = true;
        $this->view->message = 'Настройки сохранены';
        $this->view->data = ['cfg' => $cfg];
    }

    public function labSetupAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $this->requireDialer();
        $cfg = $this->loadConfig();
        $logs = \PredictiveDialerDev\LabHarness::setup($cfg['queue']);
        $this->view->success = true;
        $this->view->message = 'Лабораторный режим подготовлен (фейковый клиент + LabBot в очереди)';
        $this->view->data = ['logs' => $logs, 'status' => $this->buildStatus($cfg)];
    }

    public function labDemoAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $this->requireDialer();
        $cfg = $this->loadConfig();
        \PredictiveDialerDev\LabHarness::setup($cfg['queue']);
        try {
            $ami = new \PredictiveDialerDev\AmiClient($cfg['ami'], true);
            $ami->connect();
            $dialer = new \PredictiveDialerDev\Dialer(
                array_merge($cfg, ['lab_mode' => true, 'force_free_agents' => 1]),
                $this->db(),
                $ami
            );
            $res = $dialer->labDemo();
            $notes = [];
            $deadline = microtime(true) + 25;
            while (microtime(true) < $deadline) {
                $msg = $ami->poll(0.5);
                if (!$msg) {
                    continue;
                }
                $note = $dialer->handleAmiMessage($msg);
                if ($note) {
                    $notes[] = $note;
                    if (preg_match('/connected|noanswer|failed|completed/', $note)) {
                        break;
                    }
                }
            }
            $ami->disconnect();
        } catch (\Throwable $e) {
            $this->view->message = 'Ошибка демо: ' . $e->getMessage();
            return;
        }
        $this->view->success = true;
        $this->view->message = $notes ? implode('; ', $notes) : 'Демо-звонок запущен';
        $this->view->data = [
            'originate' => $res,
            'events' => $notes,
            'status' => $this->buildStatus($cfg),
        ];
    }

    public function workerStartAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $pidFile = self::MODULE_DIR . '/data/worker.pid';
        $logFile = self::MODULE_DIR . '/data/worker.log';
        // Explicit Start re-enables the cron keepalive after a Stop.
        $this->setWorkerAutostart(true);
        if ($this->workerPid($pidFile)) {
            $this->view->message = 'Воркер уже запущен';
            return;
        }
        $lab = (string)$this->request->getPost('lab') === '1';
        $pid = $this->spawnWorker($lab);
        if (!$pid) {
            $tail = $this->tailLog($logFile, 12);
            $this->view->message = 'Не удалось запустить воркер'
                . ($tail !== '' ? (': ' . preg_replace('/\s+/', ' ', $tail)) : ' (проверьте data/worker.log)');
            return;
        }
        $this->view->success = true;
        $this->view->message = $lab ? "Воркер (лаборатория) запущен, PID {$pid}" : "Воркер запущен, PID {$pid}";
        $this->view->data = ['worker_pid' => $pid, 'lab' => $lab];
    }

    public function workerStopAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $pidFile = self::MODULE_DIR . '/data/worker.pid';
        $pid = $this->workerPid($pidFile);
        // Stop is a deliberate intent: cron must not bring the worker back.
        $this->setWorkerAutostart(false);
        @unlink($pidFile);
        if ($pid && function_exists('posix_kill')) {
            @posix_kill($pid, 15);
        }
        $this->view->success = true;
        $this->view->message = $pid ? "Воркер остановлен (PID {$pid})" : 'Воркер не был запущен';
        $this->view->data = ['stopped' => $pid];
    }

    public function resetStuckAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $cfg = $this->loadConfig();
        $n = $this->db()->resetStuckDialing(
            30,
            (int)($cfg['max_attempts'] ?? 3),
            (int)($cfg['retry_delay_minutes'] ?? 30)
        );
        $this->view->success = true;
        $this->view->message = "Сброшено зависших: {$n}";
        $this->view->data = ['reset' => $n, 'status' => $this->buildStatus($cfg)];
    }

    public function requeueAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $cfg = $this->loadConfig();
        $n = $this->db()->requeueRetryable(
            (int)($cfg['max_attempts'] ?? 3),
            (int)($cfg['retry_delay_minutes'] ?? 30)
        );
        $this->view->success = true;
        $this->view->message = "В очередь повтора: {$n}";
        $this->view->data = ['requeued' => $n, 'status' => $this->buildStatus($cfg)];
    }

    public function clearCompletedAction(): void
    {
        $this->view->success = false;
        if (!$this->request->isPost()) {
            $this->view->message = 'Метод не поддерживается';
            return;
        }
        $this->ensureModuleFiles();
        $n = $this->db()->clearCompleted();
        $this->view->success = true;
        $this->view->message = "Удалено из базы: {$n}";
        $this->view->data = ['deleted' => $n, 'status' => $this->buildStatus($this->loadConfig())];
    }

    /** @return array<string,mixed> */
    private function buildStatus(array $cfg): array
    {
        $db = $this->db();
        foreach ($db->listRunnableCampaigns() as $camp) {
            if (!empty($camp['queue'])) {
                $cfg['queue'] = (string)$camp['queue'];
            }
        }
        $pid = $this->workerPid(self::MODULE_DIR . '/data/worker.pid');
        // The worker counts free agents (queue members + hints) and publishes a
        // snapshot. When the worker is stopped there is no snapshot — ask AMI
        // directly so the panel still shows how many operators are free.
        $snap = $this->workerStatus();
        $free = $snap['free_agents'] ?? null;
        $amiErr = null;
        if ($free === null) {
            [$free, $amiErr] = $this->freeAgentsNow($cfg);
        }
        return [
            'leads' => $db->countByStatus(),
            'recent' => $db->recent(40),
            'free_agents' => $free,
            'ami_error' => $amiErr,
            'queue' => $cfg['queue'] ?? '',
            'lab_mode' => !empty($cfg['lab_mode']),
            'worker_pid' => $pid,
            'max_concurrent' => $cfg['max_concurrent'] ?? 1,
            'caller_id' => $cfg['caller_id'] ?? '',
            'caller_name' => $cfg['caller_name'] ?? '',
            'ring_timeout_ms' => $cfg['ring_timeout_ms'] ?? 35000,
            'max_attempts' => $cfg['max_attempts'] ?? 3,
            'retry_delay_minutes' => $cfg['retry_delay_minutes'] ?? 30,
            'dial_ratio' => $cfg['dial_ratio'] ?? 1.0,
            'amd_enabled' => !empty($cfg['amd_enabled']),
            'campaign_paused' => !empty($cfg['campaign_paused']),
            'dnc_count' => $db->countDnc(),
            'dnc' => $db->listDnc(30),
            'worker_log' => $this->tailLog(self::MODULE_DIR . '/data/worker.log', 40),
            'campaigns' => $this->safeCampaigns(),
        ];
    }

    /** @return array{0:?int,1:?string} Free operator count and AMI error, if any. */
    private function freeAgentsNow(array $cfg): array
    {
        $ami = null;
        try {
            $this->requireDialer();
            $ami = new \PredictiveDialerDev\AmiClient($cfg['ami'] ?? []);
            $ami->connect();
            $dialer = new \PredictiveDialerDev\Dialer($cfg, $this->db(), $ami);
            return [$dialer->freeAgents(), null];
        } catch (\Throwable $e) {
            return [null, $e->getMessage()];
        } finally {
            if ($ami !== null) {
                $ami->disconnect();
            }
        }
    }

    /** @return array<string,mixed>|null Fresh status snapshot published by the worker. */
    private function workerStatus(): ?array
    {
        $path = self::MODULE_DIR . '/data/status.json';
        if (!is_file($path)) {
            return null;
        }
        try {
            $snap = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            return null;
        }
        // A long ring (up to 120 s) delays the worker loop, so allow a wide window.
        if (!is_array($snap) || (int)($snap['ts'] ?? 0) < time() - 45) {
            return null;
        }
        return $snap;
    }

    /** @return list<array<string,mixed>> */
    private function safeCampaigns(): array
    {
        try {
            return $this->db()->listCampaigns();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @return list<array{extension:string,name:string}> */
    private function loadQueueMembers(string $queueUniqid): array
    {
        $out = [];
        if ($queueUniqid === '') {
            return $out;
        }
        try {
            $pdo = new \PDO('sqlite:/cf/conf/mikopbx.db');
            $st = $pdo->prepare(
                "SELECT m.extension,
                        COALESCE(e.callerid, m.extension) AS name
                 FROM m_CallQueueMembers m
                 LEFT JOIN m_Extensions e ON e.number = m.extension
                 WHERE m.queue = :q
                 ORDER BY m.priority, m.extension"
            );
            $st->execute([':q' => $queueUniqid]);
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $out[] = [
                    'extension' => (string)$r['extension'],
                    'name' => (string)($r['name'] ?: $r['extension']),
                ];
            }
        } catch (\Throwable $e) {
        }
        return $out;
    }

    private function readUploadedLeadsText(): string
    {
        $raw = '';
        if ($this->request->hasFiles()) {
            foreach ($this->request->getUploadedFiles() as $file) {
                if ($file->getError() !== UPLOAD_ERR_OK) {
                    continue;
                }
                $tmp = $file->getTempName();
                $name = strtolower((string)$file->getName());
                if (str_ends_with($name, '.xlsx') || str_ends_with($name, '.xls')) {
                    $this->requireDialer();
                    $raw .= \PredictiveDialerDev\SimpleXlsx::toCsvText($tmp) . "\n";
                } else {
                    $raw .= (string)file_get_contents($tmp) . "\n";
                }
            }
        }
        if ($raw === '') {
            $raw = (string)$this->request->getPost('csv');
        }
        // Strip UTF-8 BOM
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        return $raw;
    }

    private function spawnWorker(bool $lab): ?int
    {
        $pidFile = self::MODULE_DIR . '/data/worker.pid';
        $logFile = self::MODULE_DIR . '/data/worker.log';
        $pid = $this->workerPid($pidFile);
        if ($pid !== null) {
            return $pid;
        }
        $cli = escapeshellarg(self::MODULE_DIR . '/bin/cli.php');
        $args = 'run' . ($lab ? ' --lab' : '');
        $cmd = sprintf('nohup php %s %s >> %s 2>&1 &', $cli, $args, escapeshellarg($logFile));
        // The single-instance guard lives in cli.php (atomic flock). A parallel start
        // exits by itself, so here we only wait for the worker to publish its pid.
        shell_exec($cmd);
        $deadline = microtime(true) + 5.0;
        do {
            $pid = $this->workerPid($pidFile);
            if ($pid !== null) {
                return $pid;
            }
            usleep(150000);
        } while (microtime(true) < $deadline);
        return null;
    }

    private function tailLog(string $path, int $lines): string
    {
        $fp = @fopen($path, 'rb');
        if (!$fp) {
            return '';
        }
        $size = (int)filesize($path);
        $read = min($size, 65536);
        if ($read <= 0) {
            fclose($fp);
            return '';
        }
        fseek($fp, -$read, SEEK_END);
        $chunk = (string)fread($fp, $read);
        fclose($fp);
        $rows = preg_split("/\r\n|\n|\r/", rtrim($chunk, "\r\n")) ?: [];
        return implode("\n", array_slice($rows, -$lines));
    }

    /** @return list<array{uniqid:string,name:string,extension:string}> */
    private function loadQueues(): array
    {
        $out = [];
        try {
            $db = $this->di->get('db');
            $rows = $db->fetchAll("SELECT uniqid, name, extension FROM m_CallQueues ORDER BY name");
            foreach ($rows ?: [] as $r) {
                $out[] = [
                    'uniqid' => (string)$r['uniqid'],
                    'name' => (string)$r['name'],
                    'extension' => (string)$r['extension'],
                ];
            }
        } catch (\Throwable $e) {
            // fallback sqlite
            try {
                $pdo = new \PDO('sqlite:/cf/conf/mikopbx.db');
                foreach ($pdo->query('SELECT uniqid, name, extension FROM m_CallQueues ORDER BY name') as $r) {
                    $out[] = [
                        'uniqid' => (string)$r['uniqid'],
                        'name' => (string)$r['name'],
                        'extension' => (string)$r['extension'],
                    ];
                }
            } catch (\Throwable $e2) {
            }
        }
        return $out;
    }

    private function workerPid(string $pidFile): ?int
    {
        if (!is_file($pidFile)) {
            return null;
        }
        $pid = (int)trim((string)file_get_contents($pidFile));
        if ($pid <= 0) {
            return null;
        }
        if (function_exists('posix_kill') && !@posix_kill($pid, 0)) {
            @unlink($pidFile);
            return null;
        }
        return $pid;
    }

    /** Persist the "start automatically" intent used by bin/ensure-worker.sh. */
    private function setWorkerAutostart(bool $on): void
    {
        $cfg = $this->loadConfig();
        if (($cfg['worker_autostart'] ?? true) === $on) {
            return;
        }
        $cfg['worker_autostart'] = $on;
        try {
            $this->saveConfig($cfg);
        } catch (\Throwable $e) {
            // Read-only conf.json must not break Start/Stop.
        }
    }

    private function db(): \PredictiveDialerDev\CampaignDb
    {
        $this->requireDialer();
        return new \PredictiveDialerDev\CampaignDb(self::MODULE_DIR . '/data/campaign.db');
    }

    private function requireDialer(): void
    {
        require_once self::MODULE_DIR . '/src/AmiClient.php';
        require_once self::MODULE_DIR . '/src/AgentStatus.php';
        require_once self::MODULE_DIR . '/src/CampaignDb.php';
        require_once self::MODULE_DIR . '/src/SimpleXlsx.php';
        require_once self::MODULE_DIR . '/src/OutboundRoute.php';
        require_once self::MODULE_DIR . '/src/AmdDialplan.php';
        require_once self::MODULE_DIR . '/src/Dialer.php';
        require_once self::MODULE_DIR . '/src/LabHarness.php';
    }

    /** @return array<string,mixed> */
    private function loadConfig(): array
    {
        $path = self::MODULE_DIR . '/conf.json';
        $defaults = [
            'ami' => ['host' => '127.0.0.1', 'port' => 5038, 'user' => 'phpagi', 'secret' => 'phpagi'],
            'queue' => 'QUEUE-F383',
            'caller_id' => '79016206510',
            'caller_name' => 'Продажи',
            'outgoing_context' => 'outgoing',
            'ring_timeout_ms' => 35000,
            'poll_seconds' => 2,
            'max_concurrent' => 1,
            'wrapup_seconds' => 3,
            'stuck_seconds' => 90,
            'max_attempts' => 3,
            'retry_delay_minutes' => 30,
            'dial_ratio' => 1.0,
            'amd_enabled' => false,
            'campaign_paused' => false,
            'lab_mode' => false,
            'force_free_agents' => 0,
            // Shared key for the softphone presence API (/ss-status.php).
            'agent_status_key' => '',
            // cron keepalive (bin/ensure-worker.sh) restores the worker after a restart
            'worker_autostart' => true,
        ];
        if (!is_file($path)) {
            return $defaults;
        }
        try {
            $cfg = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            return array_replace_recursive($defaults, is_array($cfg) ? $cfg : []);
        } catch (\Throwable $e) {
            return $defaults;
        }
    }

    /** @param array<string,mixed> $cfg */
    private function saveConfig(array $cfg): void
    {
        $dir = self::MODULE_DIR;
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir . '/conf.json';
        $json = json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($json === false || file_put_contents($path, $json . "\n") === false) {
            throw new \RuntimeException('write failed');
        }
    }

    /** Ensure dialer module tree exists (dev install may have been skipped). */
    private function ensureModuleFiles(): void
    {
        $dir = self::MODULE_DIR;
        if (!is_dir($dir . '/data')) {
            @mkdir($dir . '/bin', 0775, true);
            @mkdir($dir . '/src', 0775, true);
            @mkdir($dir . '/sql', 0775, true);
            @mkdir($dir . '/data', 0775, true);
        }
        // php-fpm (www) must own data/ — root CLI deploys leave campaign.db readonly for the UI.
        @chmod($dir . '/data', 0775);
        foreach (glob($dir . '/data/*') ?: [] as $f) {
            @chmod($f, 0664);
        }
        if (function_exists('posix_getpwnam')) {
            $www = @posix_getpwnam('www');
            if (is_array($www) && isset($www['uid'], $www['gid'])) {
                @chown($dir . '/data', (int)$www['uid']);
                @chgrp($dir . '/data', (int)$www['gid']);
                foreach (glob($dir . '/data/*') ?: [] as $f) {
                    @chown($f, (int)$www['uid']);
                    @chgrp($f, (int)$www['gid']);
                }
            }
        }
        if (!is_file($dir . '/conf.json')) {
            $this->saveConfig($this->loadConfig());
        }
    }
}
