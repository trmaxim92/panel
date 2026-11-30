<?php
declare(strict_types=1);

namespace PredictiveDialerDev;

require_once __DIR__ . '/OutboundRoute.php';

/**
 * Install runtime dialplan for predictive bridge (+ optional AMD).
 */
final class AmdDialplan
{
    private static bool $ready = false;

    /** Drop the in-process flag so the next call reinstalls after Asterisk restarts. */
    public static function invalidate(): void
    {
        self::$ready = false;
    }

    /** Re-add runtime contexts after a dialplan reload, without touching AMD. */
    public static function refreshDialplan(): bool
    {
        $logs = self::install(true);
        foreach ($logs as $row) {
            $cmd = (string)($row['cmd'] ?? '');
            if (!str_starts_with($cmd, 'dialplan ')) {
                continue;
            }
            if ((int)($row['code'] ?? 0) !== 0) {
                return false;
            }
        }
        return true;
    }

    public static function ensure(): bool
    {
        if (self::$ready) {
            return true;
        }
        $logs = self::install();
        foreach ($logs as $row) {
            $cmd = (string)($row['cmd'] ?? '');
            if (!str_starts_with($cmd, 'dialplan ')) {
                continue;
            }
            if ((int)($row['code'] ?? 0) !== 0) {
                return false;
            }
        }
        self::$ready = true;
        return true;
    }

    public static function install(bool $dialplanOnly = false): array
    {
        $logs = [];
        if (!$dialplanOnly) {
        // Always refresh amd.conf (false INITIALSILENCE drops were from aggressive defaults).
        $amdConf = '/etc/asterisk/amd.conf';
        $src = dirname(__DIR__) . '/asterisk/amd.conf';
        $body = is_file($src)
            ? (string)file_get_contents($src)
            : "[general]\ninitial_silence=4000\ngreeting=2500\nafter_greeting_silence=2800\ntotal_analysis_time=8000\nmin_word_length=100\nbetween_words_silence=50\nmaximum_number_of_words=2\nsilence_threshold=256\nmaximum_word_length=5000\n";
        $written = @file_put_contents($amdConf, $body);
        $logs[] = ['cmd' => 'write amd.conf', 'code' => $written === false ? 1 : 0, 'out' => $written === false ? 'not writable' : 'updated'];

        $out = [];
        exec('asterisk -rx ' . escapeshellarg('module load app_amd.so') . ' 2>&1', $out, $code);
        $logs[] = ['cmd' => 'module load app_amd.so', 'code' => $code, 'out' => implode(' | ', $out)];
        $out = [];
        exec('asterisk -rx ' . escapeshellarg('module reload app_amd.so') . ' 2>&1', $out, $code);
        $logs[] = ['cmd' => 'module reload app_amd.so', 'code' => $code, 'out' => implode(' | ', $out)];
        }

        // Priorities (avoid nested quotes — asterisk -rx strips them):
        // 1 NoOp, 2 Answer, 3 AMD
        // 4 HUMAN → 10; 5 NOTSURE → 10; 6 INITIALSILENCE* → 10 (likely silent human)
        // 7–8 real MACHINE hangup; 10–12 queue
        $cmds = [
            'dialplan remove context pred-bridge-direct',
            'dialplan add extension s,1,NoOp(pred-bridge-direct) into pred-bridge-direct',
            'dialplan add extension s,2,Answer() into pred-bridge-direct',
            'dialplan add extension s,3,GotoIf($[${LEN(${PRED_DIAL})}>0]?6:4) into pred-bridge-direct',
            'dialplan add extension s,4,Queue(${PRED_QUEUE},tT) into pred-bridge-direct',
            'dialplan add extension s,5,Hangup() into pred-bridge-direct',
            'dialplan add extension s,6,Dial(${PRED_DIAL},30,tT) into pred-bridge-direct',
            'dialplan add extension s,7,Hangup() into pred-bridge-direct',

            'dialplan remove context pred-bridge',
            'dialplan add extension s,1,NoOp(pred-bridge-amd) into pred-bridge',
            'dialplan add extension s,2,Answer() into pred-bridge',
            'dialplan add extension s,3,AMD() into pred-bridge',
            // HUMAN / NOTSURE / silent pickup may go to the queue.
            // LONGGREETING is the anti-robot / voicemail speech — hang up.
            // Local/../n keeps this leg alive after the customer rejects, so do not
            // Queue unless the outbound leg (;1) still exists.
            'dialplan add extension s,4,GotoIf($[${AMDSTATUS}=HUMAN]?10:5) into pred-bridge',
            'dialplan add extension s,5,GotoIf($[${AMDSTATUS}=NOTSURE]?10:6) into pred-bridge',
            'dialplan add extension s,6,GotoIf($[${AMDCAUSE:0:14}=INITIALSILENCE]?10:7) into pred-bridge',
            'dialplan add extension s,7,UserEvent(PredictiveAmd,LeadID:${PREDICTIVE_LEAD_ID},Status:MACHINE,Cause:${AMDCAUSE}) into pred-bridge',
            'dialplan add extension s,8,Hangup() into pred-bridge',
            'dialplan add extension s,9,NoOp(amd-pad) into pred-bridge',
            'dialplan add extension s,10,GotoIf($[${CHANNEL_EXISTS(${CUT(CHANNEL,\\;,1)};1)}!=1]?7:11) into pred-bridge',
            'dialplan add extension s,11,UserEvent(PredictiveAmd,LeadID:${PREDICTIVE_LEAD_ID},Status:HUMAN,Cause:${AMDCAUSE}) into pred-bridge',
            'dialplan add extension s,12,GotoIf($[${LEN(${PRED_DIAL})}>0]?15:13) into pred-bridge',
            'dialplan add extension s,13,Queue(${PRED_QUEUE},tT) into pred-bridge',
            'dialplan add extension s,14,Hangup() into pred-bridge',
            'dialplan add extension s,15,Dial(${PRED_DIAL},30,tT) into pred-bridge',
            'dialplan add extension s,16,Hangup() into pred-bridge',

            'dialplan remove context pred-informant',
            'dialplan add extension s,1,NoOp(pred-informant) into pred-informant',
            'dialplan add extension s,2,Answer() into pred-informant',
            'dialplan add extension s,3,Playback(hello-world) into pred-informant',
            'dialplan add extension s,4,Hangup() into pred-informant',
        ];

        foreach (OutboundRoute::gosubContexts() as $trunk => $gosub) {
            $outCtx = OutboundRoute::contextName($trunk);
            $cmds[] = 'dialplan remove context ' . $outCtx;
            $cmds[] = 'dialplan add extension _7XXXXXXXXXX,1,NoOp(' . $trunk . ') into ' . $outCtx;
            $cmds[] = 'dialplan add extension _7XXXXXXXXXX,2,Gosub(' . $gosub . ',${EXTEN},1) into ' . $outCtx;
            $cmds[] = 'dialplan add extension _7XXXXXXXXXX,3,Hangup() into ' . $outCtx;
        }

        $ami = null;
        foreach ($cmds as $c) {
            $out = [];
            $code = 0;
            exec('asterisk -rx ' . escapeshellarg($c) . ' 2>&1', $out, $code);
            $joined = implode(' | ', $out);
            if ($code !== 0 || stripos($joined, 'Unable to connect') !== false) {
                try {
                    if ($ami === null) {
                        $ami = self::amiFromConf();
                    }
                    if ($ami !== null) {
                        $ami->send(['Action' => 'Command', 'Command' => $c], 4.0);
                        $joined = 'AMI Command OK';
                        $code = 0;
                    }
                } catch (\Throwable $e) {
                    $joined = trim($joined . ' | AMI: ' . $e->getMessage());
                }
            }
            $logs[] = ['cmd' => $c, 'code' => $code, 'out' => $joined];
        }
        if ($ami !== null) {
            try {
                $ami->disconnect();
            } catch (\Throwable $e) {
            }
        }

        $snap = dirname(__DIR__) . '/asterisk/pred-bridge.conf';
        $snapBody = "; Predictive dialer bridge contexts (reapplied by AmdDialplan::install)\n"
            . "; Generated " . date('c') . "\n\n"
            . "[pred-bridge-direct]\n"
            . "exten => s,1,NoOp(pred-bridge-direct)\n"
            . " same => n,Answer()\n"
            . " same => n,GotoIf(\$[\${LEN(\${PRED_DIAL})}>0]?6:4)\n"
            . " same => n,Queue(\${PRED_QUEUE},tT)\n"
            . " same => n,Hangup()\n"
            . " same => n,Dial(\${PRED_DIAL},30,tT)\n"
            . " same => n,Hangup()\n\n"
            . "[pred-bridge]\n"
            . "exten => s,1,NoOp(pred-bridge-amd)\n"
            . " same => n,Answer()\n"
            . " same => n,AMD()\n"
            . " same => n,GotoIf(\$[\${AMDSTATUS}=HUMAN]?10:5)\n"
            . " same => n,GotoIf(\$[\${AMDSTATUS}=NOTSURE]?10:6)\n"
            . " same => n,GotoIf(\$[\${AMDCAUSE:0:14}=INITIALSILENCE]?10:7)\n"
            . " same => n,UserEvent(PredictiveAmd,LeadID:\${PREDICTIVE_LEAD_ID},Status:MACHINE,Cause:\${AMDCAUSE})\n"
            . " same => n,Hangup()\n"
            . " same => n,NoOp(amd-pad)\n"
            . " same => n,GotoIf(\$[\${CHANNEL_EXISTS(\${CUT(CHANNEL,;,1)};1)}!=1]?7:11)\n"
            . " same => n,UserEvent(PredictiveAmd,LeadID:\${PREDICTIVE_LEAD_ID},Status:HUMAN,Cause:\${AMDCAUSE})\n"
            . " same => n,GotoIf(\$[\${LEN(\${PRED_DIAL})}>0]?15:13)\n"
            . " same => n,Queue(\${PRED_QUEUE},tT)\n"
            . " same => n,Hangup()\n"
            . " same => n,Dial(\${PRED_DIAL},30,tT)\n"
            . " same => n,Hangup()\n\n"
            . "[pred-informant]\n"
            . "exten => s,1,NoOp(pred-informant)\n"
            . " same => n,Answer()\n"
            . " same => n,Playback(hello-world)\n"
            . " same => n,Hangup()\n";
        @file_put_contents($snap, $snapBody);
        $logs[] = ['cmd' => 'snapshot', 'code' => 0, 'out' => $snap];

        return $logs;
    }

    private static function amiFromConf(): ?AmiClient
    {
        $confPath = dirname(__DIR__) . '/conf.json';
        if (!is_file($confPath)) {
            return null;
        }
        try {
            $cfg = json_decode((string)file_get_contents($confPath), true, 512, JSON_THROW_ON_ERROR);
            require_once __DIR__ . '/AmiClient.php';
            $ami = new AmiClient(is_array($cfg['ami'] ?? null) ? $cfg['ami'] : []);
            $ami->connect();
            return $ami;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
