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
        $status = $this->buildStatus($cfg);
        $this->view->cfg = $cfg;
        $this->view->status = $status;
        $this->view->queues = $this->loadQueues();
        $this->view->moduleReady = is_file(self::MODULE_DIR . '/bin/cli.php');
    }

    public function statusAction(): void
    {
        $this->ensureModuleFiles();
        $cfg = $this->loadConfig();
        $this->view->success = true;
        $this->view->data = $this->buildStatus($cfg);
        $this->view->message = '';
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
        $this->view->message = "Добавлено: {$added}" . ($skipped ? ", пропущено: {$skipped}" : '');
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
        $this->view->message = "CSV: добавлено {$res['added']}, пропущено {$res['skipped']}, неверных {$res['invalid']}";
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
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $p) {
            $p = trim((string)$p);
            if ($p === '') {
                continue;
            }
            if ($this->db()->addDnc($p, $reason)) {
                $added++;
            } else {
                $invalid++;
            }
        }
        $this->view->success = true;
        $this->view->message = "В стоп-лист: {$added}" . ($invalid ? ", ошибок: {$invalid}" : '');
        $this->view->data = ['status' => $this->buildStatus($this->loadConfig())];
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
                \PredictiveDialerDev\AmdDialplan::install();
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
        if ($this->workerPid($pidFile)) {
            $this->view->message = 'Воркер уже запущен';
            return;
        }
        $lab = (string)$this->request->getPost('lab') === '1';
        $cli = escapeshellarg(self::MODULE_DIR . '/bin/cli.php');
        $args = 'run' . ($lab ? ' --lab' : '');
        $cmd = sprintf(
            'nohup php %s %s >> %s 2>&1 & echo $!',
            $cli,
            $args,
            escapeshellarg($logFile)
        );
        shell_exec($cmd);
        usleep(400000);
        $pid = $this->workerPid($pidFile);
        if (!$pid) {
            $this->view->message = 'Не удалось запустить воркер (проверьте data/worker.log)';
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
        $n = $this->db()->resetStuckDialing(30);
        $this->view->success = true;
        $this->view->message = "Сброшено зависших: {$n}";
        $this->view->data = ['reset' => $n, 'status' => $this->buildStatus($this->loadConfig())];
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
        $free = null;
        $amiErr = null;
        try {
            $this->requireDialer();
            $ami = new \PredictiveDialerDev\AmiClient($cfg['ami'] ?? []);
            $ami->connect();
            $free = (new \PredictiveDialerDev\Dialer($cfg, $db, $ami))->freeAgents();
            $ami->disconnect();
        } catch (\Throwable $e) {
            $amiErr = $e->getMessage();
        }
        return [
            'leads' => $db->countByStatus(),
            'recent' => $db->recent(40),
            'free_agents' => $free,
            'ami_error' => $amiErr,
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
            'dnc_count' => $db->countDnc(),
            'dnc' => $db->listDnc(30),
            'worker_log' => $this->tailLog(self::MODULE_DIR . '/data/worker.log', 40),
        ];
    }

    private function tailLog(string $path, int $lines): string
    {
        if (!is_file($path)) {
            return '';
        }
        $content = @file($path, FILE_IGNORE_NEW_LINES);
        if (!$content) {
            return '';
        }
        return implode("\n", array_slice($content, -$lines));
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

    private function db(): \PredictiveDialerDev\CampaignDb
    {
        $this->requireDialer();
        return new \PredictiveDialerDev\CampaignDb(self::MODULE_DIR . '/data/campaign.db');
    }

    private function requireDialer(): void
    {
        require_once self::MODULE_DIR . '/src/AmiClient.php';
        require_once self::MODULE_DIR . '/src/CampaignDb.php';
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
        if (!is_file($dir . '/conf.json')) {
            $this->saveConfig($this->loadConfig());
        }
    }
}
