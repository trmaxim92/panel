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
    /** null = app_amd state was not verified in this process yet. */
    private static ?bool $amdLoaded = null;

    /** Drop the in-process flag so the next call reinstalls after Asterisk restarts. */
    public static function invalidate(): void
    {
        self::$ready = false;
        self::$amdLoaded = null;
    }

    /**
     * Is app_amd loaded? Without it the bridge classifies every call as MACHINE,
     * so callers must refuse to dial instead of burning the whole lead pool.
     */
    public static function amdAvailable(): bool
    {
        return self::$amdLoaded ?? true;
    }

    private static function checkAmdLoaded(): bool
    {
        return str_contains(self::cliText('module show like app_amd'), 'app_amd.so');
    }

    /**
     * Rebuild runtime contexts only when they are missing.
     * Removing pred-bridge while a call is inside it drops the rest of that call.
     */
    public static function refreshDialplan(): bool
    {
        if (self::dialplanCurrent()) {
            return true;
        }
        self::$ready = false;
        return self::ensure();
    }

    public static function dialplanCurrent(): bool
    {
        $text = self::cliText('dialplan show pred-bridge');
        return str_contains($text, 'pred-bridge-amd')
            && str_contains($text, 'PRED_PICK')
            && str_contains($text, 'CUT(AMDCAUSE')
            && str_contains($text, 'StartMusicOnHold');
    }

    private static function cliText(string $command): string
    {
        $out = [];
        exec('asterisk -rx ' . escapeshellarg($command) . ' 2>&1', $out, $code);
        $text = implode("\n", $out);
        if ($text !== '' && !str_contains($text, 'Unable to connect') && $code === 0) {
            return $text;
        }
        $ami = self::amiFromConf();
        if ($ami === null) {
            return $text;
        }
        try {
            $resp = $ami->send(['Action' => 'Command', 'Command' => $command], 4.0);
            return (string)($resp['Output'] ?? $text);
        } catch (\Throwable $e) {
            return $text;
        } finally {
            try {
                $ami->disconnect();
            } catch (\Throwable $e) {
            }
        }
    }

    public static function ensure(): bool
    {
        if (self::$ready) {
            return true;
        }
        // Fast path: the runtime contexts are already installed (survives php-fpm
        // request boundaries). A full install() runs ~60 asterisk commands.
        if (self::dialplanCurrent()) {
            if (self::$amdLoaded === null) {
                self::$amdLoaded = self::checkAmdLoaded();
            }
            self::$ready = true;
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

        self::$amdLoaded = self::checkAmdLoaded();
        $logs[] = [
            'cmd' => 'check app_amd',
            'code' => self::$amdLoaded ? 0 : 1,
            'out' => self::$amdLoaded ? 'loaded' : 'app_amd.so is not loaded',
        ];
        }

        // Priorities (avoid nested quotes — asterisk -rx strips them):
        // 1 NoOp, 2 Answer, 3 hold music on, 4 AMD
        // 5 HUMAN → 20; short word (<1500ms) → second AMD, otherwise → 11
        // 6 NOTSURE → 11; 7 INITIALSILENCE* → 11 (silent human, no second pass)
        // 8–9 real MACHINE hangup; 11–12 publish HUMAN; 13–17 queue
        // Hold music runs through AMD and the wait for an operator so the
        // customer does not hear 6–10 seconds of silence and hang up.
        $cmds = [
            'dialplan remove context pred-bridge-direct',
            'dialplan add extension s,1,NoOp(pred-bridge-direct) into pred-bridge-direct',
            'dialplan add extension s,2,Answer() into pred-bridge-direct',
            'dialplan add extension s,3,StartMusicOnHold(default) into pred-bridge-direct',
            'dialplan add extension s,4,UserEvent(PredictiveReady,LeadID:${PREDICTIVE_LEAD_ID}) into pred-bridge-direct',
            'dialplan add extension s,5,GotoIf($[${LEN(${PRED_DIAL})}>0]?30:6) into pred-bridge-direct',
            'dialplan add extension s,6,GotoIf($[${PRED_WAIT}=1]?20:7) into pred-bridge-direct',
            'dialplan add extension s,7,StopMusicOnHold() into pred-bridge-direct',
            'dialplan add extension s,8,Queue(${PRED_QUEUE},tT) into pred-bridge-direct',
            'dialplan add extension s,9,Hangup() into pred-bridge-direct',
            'dialplan add extension s,20,Set(TRY=0) into pred-bridge-direct',
            'dialplan add extension s,21,GotoIf($[${LEN(${PRED_PICK})}>0]?24:22) into pred-bridge-direct',
            'dialplan add extension s,22,Set(TRY=$[${TRY}+1]) into pred-bridge-direct',
            'dialplan add extension s,23,GotoIf($[${TRY}>25]?9:27) into pred-bridge-direct',
            'dialplan add extension s,24,StopMusicOnHold() into pred-bridge-direct',
            'dialplan add extension s,25,Dial(${PRED_PICK},30,tTm) into pred-bridge-direct',
            'dialplan add extension s,26,Hangup() into pred-bridge-direct',
            'dialplan add extension s,27,Wait(0.4) into pred-bridge-direct',
            'dialplan add extension s,28,Goto(21) into pred-bridge-direct',
            'dialplan add extension s,30,StopMusicOnHold() into pred-bridge-direct',
            'dialplan add extension s,31,Dial(${PRED_DIAL},30,tTm) into pred-bridge-direct',
            'dialplan add extension s,32,Hangup() into pred-bridge-direct',

            'dialplan remove context pred-bridge',
            'dialplan add extension s,1,NoOp(pred-bridge-amd) into pred-bridge',
            'dialplan add extension s,2,Answer() into pred-bridge',
            'dialplan add extension s,3,StartMusicOnHold(default) into pred-bridge',
            'dialplan add extension s,4,AMD() into pred-bridge',
            // HUMAN / NOTSURE / silent pickup may go to the queue.
            // LONGGREETING is the anti-robot / voicemail speech — hang up.
            // Local/../n keeps this leg alive after the customer rejects, so do not
            // Queue unless the outbound leg (;1) still exists.
            'dialplan add extension s,5,GotoIf($[${AMDSTATUS}=HUMAN]?20:6) into pred-bridge',
            'dialplan add extension s,6,GotoIf($[${AMDSTATUS}=NOTSURE]?11:7) into pred-bridge',
            'dialplan add extension s,7,GotoIf($[${AMDCAUSE:0:14}=INITIALSILENCE]?11:8) into pred-bridge',
            'dialplan add extension s,8,UserEvent(PredictiveAmd,LeadID:${PREDICTIVE_LEAD_ID},Status:MACHINE,Cause:${AMDCAUSE}) into pred-bridge',
            'dialplan add extension s,9,Hangup() into pred-bridge',
            'dialplan add extension s,10,NoOp(amd-pad) into pred-bridge',
            'dialplan add extension s,11,GotoIf($[${CHANNEL_EXISTS(${CUT(CHANNEL(name),\\;,1)};1)}!=1]?8:12) into pred-bridge',
            'dialplan add extension s,12,UserEvent(PredictiveAmd,LeadID:${PREDICTIVE_LEAD_ID},Status:HUMAN,Cause:${AMDCAUSE}) into pred-bridge',
            'dialplan add extension s,13,GotoIf($[${LEN(${PRED_DIAL})}>0]?40:14) into pred-bridge',
            'dialplan add extension s,14,GotoIf($[${PRED_WAIT}=1]?30:15) into pred-bridge',
            'dialplan add extension s,15,StopMusicOnHold() into pred-bridge',
            'dialplan add extension s,16,Queue(${PRED_QUEUE},tT) into pred-bridge',
            'dialplan add extension s,17,Hangup() into pred-bridge',
            'dialplan add extension s,20,GotoIf($[${CUT(AMDCAUSE,-,2)}<1500]?22:11) into pred-bridge',
            'dialplan add extension s,22,Wait(1) into pred-bridge',
            'dialplan add extension s,23,AMD() into pred-bridge',
            'dialplan add extension s,24,GotoIf($[${AMDSTATUS}=MACHINE]?25:11) into pred-bridge',
            'dialplan add extension s,25,GotoIf($[${AMDCAUSE:0:14}=INITIALSILENCE]?11:8) into pred-bridge',
            'dialplan add extension s,30,Set(TRY=0) into pred-bridge',
            'dialplan add extension s,31,GotoIf($[${LEN(${PRED_PICK})}>0]?34:32) into pred-bridge',
            'dialplan add extension s,32,Set(TRY=$[${TRY}+1]) into pred-bridge',
            'dialplan add extension s,33,GotoIf($[${TRY}>25]?9:37) into pred-bridge',
            'dialplan add extension s,34,StopMusicOnHold() into pred-bridge',
            'dialplan add extension s,35,Dial(${PRED_PICK},30,tTm) into pred-bridge',
            'dialplan add extension s,36,Hangup() into pred-bridge',
            'dialplan add extension s,37,Wait(0.4) into pred-bridge',
            'dialplan add extension s,38,Goto(31) into pred-bridge',
            'dialplan add extension s,40,StopMusicOnHold() into pred-bridge',
            'dialplan add extension s,41,Dial(${PRED_DIAL},30,tTm) into pred-bridge',
            'dialplan add extension s,42,Hangup() into pred-bridge',

            'dialplan remove context pred-informant',
            'dialplan add extension s,1,NoOp(pred-informant) into pred-informant',
            'dialplan add extension s,2,Answer() into pred-informant',
            'dialplan add extension s,3,GotoIf($[${LEN(${PRED_PLAY})}>0]?4:6) into pred-informant',
            'dialplan add extension s,4,Playback(${PRED_PLAY}) into pred-informant',
            'dialplan add extension s,5,Hangup() into pred-informant',
            'dialplan add extension s,6,NoOp(informant-no-file) into pred-informant',
            'dialplan add extension s,7,Hangup() into pred-informant',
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

        // Readable snapshot for reference. Built from the very commands above so it
        // can never drift from what is actually installed.
        $snap = dirname(__DIR__) . '/asterisk/pred-bridge.conf';
        $snapBody = "; Predictive dialer bridge contexts (installed via AMI by AmdDialplan::install)\n"
            . "; Generated " . date('c') . "\n";
        $currentCtx = '';
        foreach ($cmds as $c) {
            // Exten/priority cannot contain commas; the application part can.
            if (!preg_match('/^dialplan add extension ([^\s,]+),(\d+),(.*) into (\S+)$/', $c, $m)) {
                continue;
            }
            if ($m[4] !== $currentCtx) {
                $snapBody .= "\n[" . $m[4] . "]\n";
                $currentCtx = $m[4];
            }
            $snapBody .= $m[2] === '1'
                ? 'exten => ' . $m[1] . ',1,' . $m[3] . "\n"
                : ' same => n,' . $m[3] . "\n";
        }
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
