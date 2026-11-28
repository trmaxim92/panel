<?php
declare(strict_types=1);

namespace PredictiveDialerDev;

/**
 * Install runtime dialplan for predictive bridge (+ optional AMD).
 */
final class AmdDialplan
{
    public static function install(): array
    {
        $logs = [];

        // Ensure amd.conf exists (module won't load without it on this image)
        $amdConf = '/etc/asterisk/amd.conf';
        if (!is_file($amdConf)) {
            $src = dirname(__DIR__) . '/asterisk/amd.conf';
            if (is_file($src)) {
                @copy($src, $amdConf);
            } else {
                @file_put_contents($amdConf, "[general]\ninitial_silence=2500\ngreeting=1500\nafter_greeting_silence=800\ntotal_analysis_time=5000\nmin_word_length=100\nbetween_words_silence=50\nmaximum_number_of_words=3\nsilence_threshold=256\n");
            }
            $logs[] = ['cmd' => 'write amd.conf', 'code' => 0, 'out' => 'created'];
        }

        $out = [];
        exec('asterisk -rx ' . escapeshellarg('module load app_amd.so') . ' 2>&1', $out, $code);
        $logs[] = ['cmd' => 'module load app_amd.so', 'code' => $code, 'out' => implode(' | ', $out)];

        $cmds = [
            // Direct: Answer → Queue (no AMD). Priorities must start at 1.
            'dialplan remove context pred-bridge-direct',
            'dialplan add extension s,1,NoOp(pred-bridge-direct) into pred-bridge-direct',
            'dialplan add extension s,2,Answer() into pred-bridge-direct',
            'dialplan add extension s,3,Queue(${PRED_QUEUE},tT) into pred-bridge-direct',
            'dialplan add extension s,4,Hangup() into pred-bridge-direct',

            // AMD path: Answer → AMD → human→Queue / machine→UserEvent+Hangup
            // GotoIf jumps to priority 6 (human) or 8 (machine)
            'dialplan remove context pred-bridge',
            'dialplan add extension s,1,NoOp(pred-bridge-amd) into pred-bridge',
            'dialplan add extension s,2,Answer() into pred-bridge',
            'dialplan add extension s,3,AMD() into pred-bridge',
            'dialplan add extension s,4,GotoIf($[${AMDSTATUS}=HUMAN]?6:8) into pred-bridge',
            'dialplan add extension s,5,NoOp(fallthrough) into pred-bridge',
            'dialplan add extension s,6,UserEvent(PredictiveAmd,LeadID:${PREDICTIVE_LEAD_ID},Status:HUMAN) into pred-bridge',
            'dialplan add extension s,7,Queue(${PRED_QUEUE},tT) into pred-bridge',
            'dialplan add extension s,8,UserEvent(PredictiveAmd,LeadID:${PREDICTIVE_LEAD_ID},Status:${AMDSTATUS},Cause:${AMDCAUSE}) into pred-bridge',
            'dialplan add extension s,9,Hangup() into pred-bridge',
            // after Queue hangup
            'dialplan add extension s,10,Hangup() into pred-bridge',
        ];
        // Fix: human path must Hangup after Queue — insert Hangup at 8 and shift machine?
        // Better structure without fallthrough:
        // 6 UserEvent HUMAN, 7 Queue, 8 Hangup, 9 UserEvent MACHINE, 10 Hangup
        // And GotoIf ?6:9

        $cmds = [
            'dialplan remove context pred-bridge-direct',
            'dialplan add extension s,1,NoOp(pred-bridge-direct) into pred-bridge-direct',
            'dialplan add extension s,2,Answer() into pred-bridge-direct',
            'dialplan add extension s,3,Queue(${PRED_QUEUE},tT) into pred-bridge-direct',
            'dialplan add extension s,4,Hangup() into pred-bridge-direct',

            // GotoIf must quote AMDSTATUS — unquoted HUMAN is not a string compare.
            'dialplan remove context pred-bridge',
            'dialplan add extension s,1,NoOp(pred-bridge-amd) into pred-bridge',
            'dialplan add extension s,2,Answer() into pred-bridge',
            'dialplan add extension s,3,AMD() into pred-bridge',
            'dialplan add extension s,4,GotoIf($["${AMDSTATUS}"="HUMAN"]?6:9) into pred-bridge',
            'dialplan add extension s,5,NoOp() into pred-bridge',
            'dialplan add extension s,6,UserEvent(PredictiveAmd,LeadID:${PREDICTIVE_LEAD_ID},Status:HUMAN) into pred-bridge',
            'dialplan add extension s,7,Queue(${PRED_QUEUE},tT) into pred-bridge',
            'dialplan add extension s,8,Hangup() into pred-bridge',
            'dialplan add extension s,9,UserEvent(PredictiveAmd,LeadID:${PREDICTIVE_LEAD_ID},Status:${AMDSTATUS},Cause:${AMDCAUSE}) into pred-bridge',
            'dialplan add extension s,10,Hangup() into pred-bridge',

            // Auto-informant: Answer → play greeting → hangup (no queue)
            'dialplan remove context pred-informant',
            'dialplan add extension s,1,NoOp(pred-informant) into pred-informant',
            'dialplan add extension s,2,Answer() into pred-informant',
            'dialplan add extension s,3,Playback(hello-world) into pred-informant',
            'dialplan add extension s,4,Hangup() into pred-informant',
        ];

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

        // Persist snapshot for reinstall after Asterisk reload
        $snap = dirname(__DIR__) . '/asterisk/pred-bridge.conf';
        $body = "; Predictive dialer bridge contexts (reapplied by AmdDialplan::install)\n"
            . "; Generated " . date('c') . "\n\n"
            . "[pred-bridge-direct]\n"
            . "exten => s,1,NoOp(pred-bridge-direct)\n"
            . " same => n,Answer()\n"
            . " same => n,Queue(\${PRED_QUEUE},tT)\n"
            . " same => n,Hangup()\n\n"
            . "[pred-bridge]\n"
            . "exten => s,1,NoOp(pred-bridge-amd)\n"
            . " same => n,Answer()\n"
            . " same => n,AMD()\n"
            . " same => n,GotoIf(\$[\"\${AMDSTATUS}\"=\"HUMAN\"]?human:machine)\n"
            . " same => n(human),UserEvent(PredictiveAmd,LeadID:\${PREDICTIVE_LEAD_ID},Status:HUMAN)\n"
            . " same => n,Queue(\${PRED_QUEUE},tT)\n"
            . " same => n,Hangup()\n"
            . " same => n(machine),UserEvent(PredictiveAmd,LeadID:\${PREDICTIVE_LEAD_ID},Status:\${AMDSTATUS},Cause:\${AMDCAUSE})\n"
            . " same => n,Hangup()\n\n"
            . "[pred-informant]\n"
            . "exten => s,1,NoOp(pred-informant)\n"
            . " same => n,Answer()\n"
            . " same => n,Playback(hello-world)\n"
            . " same => n,Hangup()\n";
        @file_put_contents($snap, $body);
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
