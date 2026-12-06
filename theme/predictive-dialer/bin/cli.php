<?php
declare(strict_types=1);

/**
 * Predictive Dialer DEV CLI
 * Usage: php cli.php <command> [args...]
 */

$base = dirname(__DIR__);
require_once $base . '/src/AmiClient.php';
require_once $base . '/src/CampaignDb.php';
require_once $base . '/src/OutboundRoute.php';
require_once $base . '/src/AmdDialplan.php';
require_once $base . '/src/Dialer.php';
require_once $base . '/src/LabHarness.php';

use PredictiveDialerDev\AmiClient;
use PredictiveDialerDev\CampaignDb;
use PredictiveDialerDev\AmdDialplan;
use PredictiveDialerDev\Dialer;
use PredictiveDialerDev\LabHarness;

$confPath = $base . '/conf.json';
$dataDir = $base . '/data';
$dbPath = $dataDir . '/campaign.db';
$pidFile = $dataDir . '/worker.pid';

if (!is_file($confPath)) {
    fwrite(STDERR, "Missing conf.json\n");
    exit(1);
}
$cfg = json_decode((string)file_get_contents($confPath), true, 512, JSON_THROW_ON_ERROR);

$cmd = $argv[1] ?? 'help';

// Claim the worker lock before CampaignDb/schema so the admin UI can see the pid quickly.
// flock() is atomic, unlike the previous check-then-write pid file (TOCTOU: two parallel
// starts could both pass the check). The lock is held until this process exits.
$workerLock = null;
if ($cmd === 'run') {
    if (!is_dir($dataDir)) {
        mkdir($dataDir, 0775, true);
    }
    $lockPath = $dataDir . '/worker.lock';
    $workerLock = @fopen($lockPath, 'c');
    if ($workerLock === false) {
        fwrite(STDERR, "Cannot open worker lock: $lockPath\n");
        exit(1);
    }
    if (!flock($workerLock, LOCK_EX | LOCK_NB)) {
        $old = is_file($pidFile) ? trim((string)file_get_contents($pidFile)) : '?';
        fwrite(STDERR, "Already running pid=$old (lock is held)\n");
        exit(1);
    }
    file_put_contents($pidFile, (string)getmypid());
}

$db = new CampaignDb($dbPath);

function out($x): void
{
    if (is_array($x)) {
        echo json_encode($x, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    } else {
        echo $x . "\n";
    }
}

switch ($cmd) {
    case 'help':
        out(<<<TXT
Commands:
  status | list
  add <phone> [phone...]
  import              (STDIN)
  lab-setup           install fake customer/agent dialplan + LabBot in queue
  lab-demo            one lab call (no PSTN, no softphone)
  amd-setup           install AMD / bridge dialplan
  import              (STDIN CSV: phone or phone,name)
  run [--lab]         progressive/predictive worker (AMI events)
  stop
  tick
  test-internal <ext>
  reset-stuck
TXT);
        break;

    case 'status':
        $ami = new AmiClient($cfg['ami']);
        $free = null;
        $amiErr = null;
        try {
            $ami->connect();
            $dialer = new Dialer($cfg, $db, $ami);
            $free = $dialer->freeAgents();
            $ami->disconnect();
        } catch (Throwable $e) {
            $amiErr = $e->getMessage();
        }
        out([
            'leads' => $db->countByStatus(),
            'free_agents' => $free,
            'ami_error' => $amiErr,
            'queue' => $cfg['queue'],
            'lab_mode' => !empty($cfg['lab_mode']),
            'worker_pid' => is_file($pidFile) ? trim((string)file_get_contents($pidFile)) : null,
            'max_concurrent' => $cfg['max_concurrent'] ?? 1,
        ]);
        break;

    case 'list':
        out($db->recent(40));
        break;

    case 'add':
        $n = 0;
        foreach (array_slice($argv, 2) as $p) {
            if ($db->addPhone($p)) {
                $n++;
                echo "added $p\n";
            } else {
                echo "skip $p\n";
            }
        }
        out("total added: $n");
        break;

    case 'import':
        $raw = stream_get_contents(STDIN) ?: '';
        out($db->importText($raw));
        break;

    case 'amd-setup':
        out(AmdDialplan::install());
        break;

    case 'lab-setup':
        out(LabHarness::setup($cfg['queue']));
        $ami = new AmiClient($cfg['ami']);
        $ami->connect();
        $d = new Dialer($cfg, $db, $ami);
        out(['free_agents_after' => $d->freeAgents()]);
        $ami->disconnect();
        // show queue
        $q = [];
        exec('asterisk -rx ' . escapeshellarg('queue show ' . $cfg['queue']) . ' 2>&1', $q);
        out(['queue' => $q]);
        break;

    case 'lab-demo':
        // ensure lab harness
        LabHarness::setup($cfg['queue']);
        $ami = new AmiClient($cfg['ami'], true);
        $ami->connect();
        $dialer = new Dialer(array_merge($cfg, ['lab_mode' => true, 'force_free_agents' => 1]), $db, $ami);
        $res = $dialer->labDemo();
        out($res);
        // wait for OriginateResponse up to 40s
        $deadline = microtime(true) + 40;
        while (microtime(true) < $deadline) {
            $msg = $ami->poll(1.0);
            if (!$msg) {
                continue;
            }
            $note = $dialer->handleAmiMessage($msg);
            if ($note) {
                echo date('H:i:s') . " $note\n";
                if (strpos($note, 'connected') !== false || strpos($note, 'noanswer') !== false || strpos($note, 'failed') !== false) {
                    break;
                }
            }
        }
        out(['leads' => $db->countByStatus(), 'recent' => $db->recent(5)]);
        $ami->disconnect();
        break;

    case 'tick':
        $ami = new AmiClient($cfg['ami'], true);
        $ami->connect();
        $dialer = new Dialer($cfg, $db, $ami);
        out($dialer->tick());
        $ami->disconnect();
        break;

    case 'test-internal':
        $ext = $argv[2] ?? '';
        $ami = new AmiClient($cfg['ami']);
        $ami->connect();
        $dialer = new Dialer($cfg, $db, $ami);
        out($dialer->testInternal($ext));
        $ami->disconnect();
        break;

    case 'reset-stuck':
        out(['reset' => $db->resetStuckDialing(30)]);
        break;

    case 'run':
        $lab = in_array('--lab', $argv, true);
        if ($lab) {
            LabHarness::setup($cfg['queue']);
            $cfg['lab_mode'] = true;
            if (empty($cfg['force_free_agents'])) {
                $cfg['force_free_agents'] = 1;
            }
            echo "LAB MODE on (fake customer + force_free)\n";
        }
        echo "worker start pid=" . getmypid() . " queue={$cfg['queue']}\n";
        $ami = new AmiClient($cfg['ami'], true);
        $ami->connect();
        $dialer = new Dialer($cfg, $db, $ami);
        $poll = (int)($cfg['poll_seconds'] ?? 2);
        $wrap = (int)($cfg['wrapup_seconds'] ?? 3);
        $lastTick = 0.0;
        $lastMsg = '';
        $lastDialplan = 0.0;
        AmdDialplan::ensure();
        while (true) {
            if (!is_file($pidFile)) {
                echo "pid file removed, stop\n";
                break;
            }
            try {
                // reload config (panel saves while worker runs)
                if (is_file($confPath)) {
                    $cfg = json_decode((string)file_get_contents($confPath), true) ?: $cfg;
                    if ($lab) {
                        $cfg['lab_mode'] = true;
                        $cfg['force_free_agents'] = max(1, (int)($cfg['force_free_agents'] ?? 1));
                    }
                    $dialer = new Dialer($cfg, $db, $ami);
                }
                // drain AMI events
                for ($i = 0; $i < 20; $i++) {
                    $msg = $ami->poll(0.05);
                    if (!$msg) {
                        break;
                    }
                    $note = $dialer->handleAmiMessage($msg);
                    if ($note) {
                        echo date('H:i:s') . " event: $note\n";
                    }
                }
                if (microtime(true) - $lastDialplan >= 60) {
                    AmdDialplan::refreshDialplan();
                    $lastDialplan = microtime(true);
                }
                if (microtime(true) - $lastTick >= $poll) {
                    $res = $dialer->tick();
                    $msg = (string)($res['msg'] ?? '');
                    if ((int)($res['started'] ?? 0) > 0 || $msg !== $lastMsg) {
                        echo date('H:i:s') . ' ' . $msg . "\n";
                        $lastMsg = $msg;
                    }
                    $lastTick = microtime(true);
                    // Publish the status the panel shows — the UI must not query AMI itself.
                    $snapFile = $dataDir . '/status.json';
                    $snapTmp = $snapFile . '.tmp';
                    $snapJson = json_encode($dialer->statusSnapshot(), JSON_UNESCAPED_UNICODE);
                    if ($snapJson !== false && file_put_contents($snapTmp, $snapJson) !== false) {
                        @rename($snapTmp, $snapFile);
                    }
                    if ((int)($res['started'] ?? 0) > 0 && $wrap > 0) {
                        usleep($wrap * 200000);
                    }
                } else {
                    usleep(100000);
                }
            } catch (Throwable $e) {
                echo date('H:i:s') . ' ERR ' . $e->getMessage() . "\n";
                sleep(3);
                try {
                    $ami->disconnect();
                } catch (Throwable $e2) {
                }
                AmdDialplan::invalidate();
                $ami = new AmiClient($cfg['ami'], true);
                $ami->connect();
                $dialer = new Dialer($cfg, $db, $ami);
                AmdDialplan::ensure();
            }
        }
        $ami->disconnect();
        @unlink($pidFile);
        break;

    case 'stop':
        if (!is_file($pidFile)) {
            out('not running');
            break;
        }
        $pid = (int)trim((string)file_get_contents($pidFile));
        @unlink($pidFile);
        if ($pid > 0 && function_exists('posix_kill')) {
            @posix_kill($pid, defined('SIGTERM') ? SIGTERM : 15);
            out("sent SIGTERM to $pid");
        } else {
            out('pid file cleared (worker stops on next loop)');
        }
        break;

    default:
        fwrite(STDERR, "Unknown command: $cmd\n");
        exit(1);
}
