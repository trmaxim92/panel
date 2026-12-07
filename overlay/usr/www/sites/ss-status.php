<?php
declare(strict_types=1);

/**
 * Softphone (Эфир) presence API.
 *
 * POST/GET: ext=<extension> status=online|dial|busy key=<agent_status_key>
 * JSON body is accepted too: {"ext":"207","status":"dial","key":"..."}
 *
 * The status is stored on the PBX (module data/agent_status.json) and applied to
 * queue membership: "dial" and "busy" pause the agent in every queue so incoming
 * calls are not delivered; "online" unpauses. The predictive dialer only calls
 * operators with status "dial".
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function ss_out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$moduleDir = '';
$moduleCfg = [];
foreach (glob('/storage/usbdisk1/mikopbx/custom_modules/*/conf.json') ?: [] as $file) {
    $cfg = json_decode((string)@file_get_contents($file), true);
    if (is_array($cfg) && isset($cfg['ami'], $cfg['queue'])) {
        $moduleDir = dirname($file);
        $moduleCfg = $cfg;
        break;
    }
}
if ($moduleDir === '') {
    ss_out(['ok' => false, 'error' => 'predictive dialer module not found'], 503);
}

require_once $moduleDir . '/src/AgentStatus.php';
require_once $moduleDir . '/src/AmiClient.php';

use PredictiveDialerDev\AgentStatus;
use PredictiveDialerDev\AmiClient;

$apiKey = (string)($moduleCfg['agent_status_key'] ?? '');
$given = (string)($_SERVER['HTTP_X_API_KEY'] ?? '');
$body = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $decoded = json_decode((string)file_get_contents('php://input'), true);
    if (is_array($decoded)) {
        $body = $decoded;
    }
}
if ($given === '') {
    $given = (string)($body['key'] ?? $_POST['key'] ?? $_GET['key'] ?? '');
}
if ($apiKey === '' || !hash_equals($apiKey, $given)) {
    ss_out(['ok' => false, 'error' => 'invalid api key'], 403);
}

$ext = preg_replace('/\D+/', '', (string)($body['ext'] ?? $_POST['ext'] ?? $_GET['ext'] ?? '')) ?? '';
$rawStatus = (string)($body['status'] ?? $_POST['status'] ?? $_GET['status'] ?? '');
$status = AgentStatus::normalize($rawStatus);
if ($ext === '' || strlen($ext) > 6) {
    ss_out(['ok' => false, 'error' => 'ext is required'], 400);
}
if ($status === null) {
    ss_out([
        'ok' => false,
        'error' => 'unknown status',
        'allowed' => [AgentStatus::ONLINE, AgentStatus::DIAL, AgentStatus::BUSY],
    ], 400);
}

if (!AgentStatus::set($ext, $status)) {
    ss_out(['ok' => false, 'error' => 'cannot save status'], 500);
}

/** @return list<string> queue uniqids the extension is a member of */
function ss_queues_for_ext(string $ext): array
{
    try {
        $pdo = new PDO('sqlite:/cf/conf/mikopbx.db', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $st = $pdo->prepare('SELECT DISTINCT queue FROM m_CallQueueMembers WHERE extension = :ext');
        $st->execute([':ext' => $ext]);
        return array_values(array_filter(array_map(
            static fn(array $r): string => (string)($r['queue'] ?? ''),
            $st->fetchAll()
        )));
    } catch (\Throwable $e) {
        return [];
    }
}

$queues = ss_queues_for_ext($ext);
$pause = in_array($status, [AgentStatus::DIAL, AgentStatus::BUSY], true);
$amiError = null;
if ($queues !== []) {
    try {
        $ami = new AmiClient(is_array($moduleCfg['ami'] ?? null) ? $moduleCfg['ami'] : []);
        $ami->connect();
        foreach ($queues as $queue) {
            $ami->send([
                'Action' => 'QueuePause',
                'Queue' => $queue,
                'Interface' => 'Local/' . $ext . '@internal/n',
                'Paused' => $pause ? '1' : '0',
                'Reason' => AgentStatus::PAUSE_PREFIX . $status,
            ], 3.0);
        }
        $ami->disconnect();
    } catch (\Throwable $e) {
        $amiError = $e->getMessage();
    }
}

ss_out([
    'ok' => true,
    'ext' => $ext,
    'status' => $status,
    'paused' => $pause,
    'queues' => $queues,
    'ami_error' => $amiError,
]);
