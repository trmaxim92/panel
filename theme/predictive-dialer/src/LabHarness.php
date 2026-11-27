<?php
declare(strict_types=1);

namespace PredictiveDialerDev;

final class LabHarness
{
    public static function setup(string $queue): array
    {
        $logs = AmdDialplan::install();
        $cmds = [
            'dialplan remove context pred-lab-customer',
            'dialplan add extension s,1,NoOp(pred-lab-customer) into pred-lab-customer',
            'dialplan add extension s,2,Answer() into pred-lab-customer',
            'dialplan add extension s,3,Wait(25) into pred-lab-customer',
            'dialplan add extension s,4,Hangup() into pred-lab-customer',
            'dialplan remove context pred-lab-agent',
            'dialplan add extension s,1,NoOp(pred-lab-agent) into pred-lab-agent',
            'dialplan add extension s,2,Answer() into pred-lab-agent',
            'dialplan add extension s,3,Playback(demo-congrats) into pred-lab-agent',
            'dialplan add extension s,4,Wait(8) into pred-lab-agent',
            'dialplan add extension s,5,Hangup() into pred-lab-agent',
            "queue remove member Local/s@pred-lab-agent/n from $queue",
            "queue add member Local/s@pred-lab-agent/n to $queue",
        ];
        foreach ($cmds as $c) {
            $out = [];
            exec('asterisk -rx ' . escapeshellarg($c) . ' 2>&1', $out, $code);
            $logs[] = ['cmd' => $c, 'code' => $code, 'out' => implode(' | ', $out)];
        }
        return $logs;
    }

    public static function customerChannel(): string
    {
        return 'Local/s@pred-lab-customer/n';
    }
}
