<?php
declare(strict_types=1);

namespace PredictiveDialerDev;

/**
 * Tiny JSON API + HTML dashboard for DEV only.
 */
$base = dirname(__DIR__);
require_once $base . '/src/AmiClient.php';
require_once $base . '/src/CampaignDb.php';
require_once $base . '/src/Dialer.php';
require_once $base . '/src/LabHarness.php';

use PredictiveDialerDev\AmiClient;
use PredictiveDialerDev\CampaignDb;
use PredictiveDialerDev\Dialer;
use PredictiveDialerDev\LabHarness;

$confPath = $base . '/conf.json';
$dataDir = $base . '/data';
$dbPath = $dataDir . '/campaign.db';
$pidFile = $dataDir . '/worker.pid';
$logFile = $dataDir . '/worker.log';

try {
    $cfg = json_decode((string)file_get_contents($confPath), true, 512, JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Invalid or missing conf.json: ' . $e->getMessage();
    exit(1);
}
$db = new CampaignDb($dbPath);

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$isApi = (strpos($uri, '/api') === 0) || isset($_GET['api']);

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function worker_running(string $pidFile): ?int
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

function free_agents(array $cfg, CampaignDb $db): array
{
    $amiErr = null;
    $free = null;
    $ami = null;
    try {
        $ami = new AmiClient($cfg['ami'] ?? []);
        $ami->connect();
        $free = (new Dialer($cfg, $db, $ami))->freeAgents();
    } catch (\Throwable $e) {
        $amiErr = $e->getMessage();
    } finally {
        if ($ami !== null) {
            $ami->disconnect();
        }
    }
    return [$free, $amiErr];
}

if ($isApi) {
    $action = $_GET['action'] ?? $_POST['action'] ?? 'status';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = json_decode((string)file_get_contents('php://input'), true);
        if (is_array($body)) {
            $action = $body['action'] ?? $action;
            $_POST = array_merge($_POST, $body);
        }
    }

    switch ($action) {
        case 'status':
            [$free, $amiErr] = free_agents($cfg, $db);
            json_out([
                'leads' => $db->countByStatus(),
                'recent' => $db->recent(40),
                'free_agents' => $free,
                'ami_error' => $amiErr,
                'queue' => $cfg['queue'],
                'lab_mode' => !empty($cfg['lab_mode']),
                'worker_pid' => worker_running($pidFile),
                'max_concurrent' => $cfg['max_concurrent'] ?? 1,
            ]);
            break;

        case 'add':
            $raw = (string)($_POST['phones'] ?? '');
            $n = 0;
            $skip = 0;
            foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $p) {
                $p = trim($p);
                if ($p === '') {
                    continue;
                }
                if ($db->addPhone($p)) {
                    $n++;
                } else {
                    $skip++;
                }
            }
            json_out(['added' => $n, 'skipped' => $skip, 'leads' => $db->countByStatus()]);
            break;

        case 'lab-setup':
            json_out(['ok' => true, 'logs' => LabHarness::setup($cfg['queue'])]);
            break;

        case 'lab-demo':
            LabHarness::setup($cfg['queue']);
            $ami = new AmiClient($cfg['ami'], true);
            $ami->connect();
            $dialer = new Dialer(array_merge($cfg, ['lab_mode' => true, 'force_free_agents' => 1]), $db, $ami);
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
            json_out(['originate' => $res, 'events' => $notes, 'leads' => $db->countByStatus(), 'recent' => $db->recent(5)]);
            break;

        case 'worker-start':
            if (worker_running($pidFile)) {
                json_out(['ok' => false, 'error' => 'already running', 'pid' => worker_running($pidFile)], 409);
            }
            $lab = !empty($_POST['lab']);
            $cli = escapeshellarg($base . '/bin/cli.php');
            $args = 'run' . ($lab ? ' --lab' : '');
            $cmd = sprintf(
                'nohup php %s %s >> %s 2>&1 & echo $!',
                $cli,
                $args,
                escapeshellarg($logFile)
            );
            $pid = trim((string)shell_exec($cmd));
            // cli.php also writes pid file; give it a moment
            usleep(300000);
            json_out([
                'ok' => true,
                'shell_pid' => $pid,
                'worker_pid' => worker_running($pidFile),
                'lab' => $lab,
            ]);
            break;

        case 'worker-stop':
            $pid = worker_running($pidFile);
            @unlink($pidFile);
            if ($pid && function_exists('posix_kill')) {
                @posix_kill($pid, 15);
            }
            json_out(['ok' => true, 'stopped' => $pid]);
            break;

        case 'reset-stuck':
            json_out(['reset' => $db->resetStuckDialing(30)]);
            break;

        default:
            json_out(['error' => 'unknown action'], 400);
    }
}

// HTML dashboard
[$free, $amiErr] = free_agents($cfg, $db);
$counts = $db->countByStatus();
$recent = $db->recent(25);
$wp = worker_running($pidFile);
?><!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Predictive Dialer DEV</title>
<style>
  :root { --bg:#0f1419; --card:#1a2332; --text:#e7ecf3; --muted:#8b9bb4; --acc:#3d9cf0; --ok:#3ecf8e; --bad:#f07178; }
  * { box-sizing: border-box; }
  body { margin:0; font:15px/1.45 "Segoe UI", system-ui, sans-serif; background:var(--bg); color:var(--text); }
  main { max-width:960px; margin:0 auto; padding:28px 18px 60px; }
  h1 { font-size:1.4rem; font-weight:650; margin:0 0 6px; }
  .sub { color:var(--muted); margin-bottom:22px; }
  .row { display:flex; flex-wrap:wrap; gap:12px; margin-bottom:16px; }
  .card { background:var(--card); border-radius:12px; padding:14px 16px; flex:1 1 140px; }
  .card b { display:block; font-size:1.5rem; margin-top:4px; }
  .muted { color:var(--muted); font-size:.85rem; }
  textarea, input, button, select { font:inherit; }
  textarea { width:100%; min-height:88px; background:#0c1118; color:var(--text); border:1px solid #2a3548; border-radius:10px; padding:10px 12px; }
  button { background:var(--acc); color:#041018; border:0; border-radius:10px; padding:10px 14px; font-weight:600; cursor:pointer; }
  button.secondary { background:#2a3548; color:var(--text); }
  button.danger { background:var(--bad); color:#1a0508; }
  button:disabled { opacity:.5; cursor:default; }
  .actions { display:flex; flex-wrap:wrap; gap:8px; margin:12px 0 20px; }
  table { width:100%; border-collapse:collapse; font-size:.9rem; }
  th, td { text-align:left; padding:8px 6px; border-bottom:1px solid #243044; }
  th { color:var(--muted); font-weight:560; }
  .ok { color:var(--ok); } .bad { color:var(--bad); }
  #toast { min-height:1.2em; color:var(--muted); margin:8px 0 0; }
</style>
</head>
<body>
<main>
  <h1>Predictive Dialer <span class="muted">DEV</span></h1>
  <p class="sub">Очередь <?= htmlspecialchars((string)$cfg['queue']) ?> · агентов свободно: <strong id="free"><?= $free === null ? '—' : (int)$free ?></strong>
    <?php if ($amiErr): ?> · <span class="bad"><?= htmlspecialchars($amiErr) ?></span><?php endif; ?>
    · worker: <strong id="wp"><?= $wp ? (int)$wp : 'off' ?></strong>
  </p>

  <div class="row" id="counts">
    <?php foreach (['new','dialing','connected','completed','noanswer','failed'] as $k): ?>
      <div class="card"><span class="muted"><?= $k ?></span><b data-k="<?= $k ?>"><?= (int)($counts[$k] ?? 0) ?></b></div>
    <?php endforeach; ?>
  </div>

  <label class="muted">Номера (по одному или через пробел/запятую)</label>
  <textarea id="phones" placeholder="79001234567&#10;79007654321"></textarea>
  <div class="actions">
    <button type="button" id="btnAdd">Добавить</button>
    <button type="button" class="secondary" id="btnLabSetup">Lab setup</button>
    <button type="button" class="secondary" id="btnLabDemo">Lab demo</button>
    <button type="button" id="btnStartLab">Start worker (lab)</button>
    <button type="button" class="secondary" id="btnStart">Start worker</button>
    <button type="button" class="danger" id="btnStop">Stop</button>
    <button type="button" class="secondary" id="btnRefresh">Refresh</button>
  </div>
  <p id="toast"></p>

  <table>
    <thead><tr><th>ID</th><th>Phone</th><th>Status</th><th>Updated</th><th>Error</th></tr></thead>
    <tbody id="tbody">
      <?php foreach ($recent as $r): ?>
        <tr>
          <td><?= (int)$r['id'] ?></td>
          <td><?= htmlspecialchars((string)$r['phone']) ?></td>
          <td><?= htmlspecialchars((string)$r['status']) ?></td>
          <td><?= htmlspecialchars((string)$r['updated_at']) ?></td>
          <td class="muted"><?= htmlspecialchars((string)($r['last_error'] ?? '')) ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</main>
<script>
const toast = (m) => { document.getElementById('toast').textContent = m || ''; };
async function api(action, body) {
  const opts = body ? { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({action, ...body}) }
                    : { method:'GET' };
  const url = body ? '/api' : '/api?action=' + encodeURIComponent(action);
  const r = await fetch(url, opts);
  return r.json();
}
function esc(v) {
  return String(v == null ? '' : v)
    .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
function paint(s) {
  document.getElementById('free').textContent = s.free_agents == null ? '—' : s.free_agents;
  document.getElementById('wp').textContent = s.worker_pid || 'off';
  for (const el of document.querySelectorAll('#counts b[data-k]')) {
    el.textContent = (s.leads && s.leads[el.dataset.k]) ? s.leads[el.dataset.k] : 0;
  }
  const tb = document.getElementById('tbody');
  tb.innerHTML = (s.recent || []).map(r => `<tr>
    <td>${esc(r.id)}</td><td>${esc(r.phone)}</td><td>${esc(r.status)}</td>
    <td>${esc(r.updated_at)}</td><td class="muted">${esc(r.last_error)}</td></tr>`).join('');
}
document.getElementById('btnRefresh').onclick = async () => { paint(await api('status')); };
document.getElementById('btnAdd').onclick = async () => {
  const phones = document.getElementById('phones').value;
  const r = await api('add', {phones});
  toast(`added ${r.added}, skipped ${r.skipped}`);
  paint(await api('status'));
};
document.getElementById('btnLabSetup').onclick = async () => { toast('lab-setup…'); await api('lab-setup',{}); toast('lab-setup ok'); paint(await api('status')); };
document.getElementById('btnLabDemo').onclick = async () => { toast('lab-demo…'); const r = await api('lab-demo',{}); toast((r.events||[]).join('; ') || 'done'); paint(await api('status')); };
document.getElementById('btnStartLab').onclick = async () => { const r = await api('worker-start',{lab:true}); toast(r.ok ? 'worker lab pid '+r.worker_pid : (r.error||'fail')); paint(await api('status')); };
document.getElementById('btnStart').onclick = async () => { const r = await api('worker-start',{lab:false}); toast(r.ok ? 'worker pid '+r.worker_pid : (r.error||'fail')); paint(await api('status')); };
document.getElementById('btnStop').onclick = async () => { await api('worker-stop',{}); toast('stopped'); paint(await api('status')); };
setInterval(async () => { try { paint(await api('status')); } catch(e){} }, 4000);
</script>
</body>
</html>
