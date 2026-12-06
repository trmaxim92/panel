<?php
/*
 * SkyScale — pair AMI CoreShowChannels events into agent/client calls.
 */

namespace MikoPBX\AdminCabinet\Library;

final class ActiveCallPairer
{
    /** Applications that mean the channel is doing a real call attempt. */
    private const CALL_APPS = ['Dial', 'AppDial', 'Queue', 'Bridge', 'ConfBridge'];

    /**
     * @param array<int, array<string, string>> $events   CoreShowChannel events
     * @param array<string, string>             $internal extension number => display name
     * @return array<int, array<string, mixed>>
     */
    public static function pair(array $events, array $internal): array
    {
        $byChannel = [];
        foreach ($events as $event) {
            $channel = (string)($event['Channel'] ?? '');
            if ($channel !== '') {
                $byChannel[$channel] = $event;
            }
        }

        $calls = [];
        $seenPairs = [];
        $usedChannels = [];

        foreach ($events as $event) {
            $channel = (string)($event['Channel'] ?? '');
            $bridged = (string)($event['BridgedChannel'] ?? '');
            if ($channel === '' || $bridged === '') {
                continue;
            }

            $leftExt = self::extensionFromChannel($channel);
            $rightExt = self::extensionFromChannel($bridged);
            $leftInternal = $leftExt !== '' && isset($internal[$leftExt]);
            $rightInternal = $rightExt !== '' && isset($internal[$rightExt]);

            // Skip calls where neither leg is an internal extension.
            if (!$leftInternal && !$rightInternal) {
                continue;
            }
            // Local/207 <-> PJSIP/207 is the same phone, not an internal call.
            if ($leftInternal && $rightInternal && $leftExt === $rightExt) {
                continue;
            }

            $pairKey = strcmp($channel, $bridged) < 0
                ? $channel . '|' . $bridged
                : $bridged . '|' . $channel;
            if (isset($seenPairs[$pairKey])) {
                continue;
            }
            $seenPairs[$pairKey] = true;

            if ($leftInternal && $rightInternal) {
                // Internal call: spy on the callee leg, peer is the caller.
                $leftEvent = $byChannel[$channel] ?? $event;
                $leftIsCaller = trim((string)($leftEvent['CallerIDNum'] ?? '')) === $leftExt;
                $agentChannel = $leftIsCaller ? $bridged : $channel;
                $agentExt = $leftIsCaller ? $rightExt : $leftExt;
            } elseif ($leftInternal) {
                $agentChannel = $channel;
                $agentExt = $leftExt;
            } else {
                $agentChannel = $bridged;
                $agentExt = $rightExt;
            }

            $peerChannel = $agentChannel === $channel ? $bridged : $channel;
            $agentEvent = $byChannel[$agentChannel] ?? $event;
            $peerEvent = $byChannel[$peerChannel] ?? [];
            $peerCallerId = trim((string)($peerEvent['CallerIDNum'] ?? ''));
            $peer = $peerCallerId !== ''
                ? $peerCallerId
                : trim((string)($agentEvent['ConnectedLineNum'] ?? ''));
            $caller = trim((string)($agentEvent['CallerIDNum'] ?? ''));
            $callee = trim((string)($agentEvent['ConnectedLineNum'] ?? ''));

            $calls[] = [
                'channel'    => $agentChannel,
                'agentExt'   => $agentExt,
                'agentName'  => $internal[$agentExt] ?? '',
                'peer'       => $peer,
                'caller'     => $caller,
                'callerName' => $internal[$caller] ?? '',
                'callee'     => $callee,
                'calleeName' => $internal[$callee] ?? '',
                'direction'  => self::direction($agentEvent, $agentExt, $peerCallerId),
                'duration'   => (int)($agentEvent['Duration'] ?? 0),
                'state'      => 'talking',
            ];
            $usedChannels[$channel] = true;
            $usedChannels[$bridged] = true;
        }

        // Not bridged yet: agent is dialing / the phone is ringing.
        $talkingAgents = [];
        foreach ($calls as $call) {
            $talkingAgents[(string)$call['agentExt']] = true;
        }

        $dialing = [];
        foreach ($events as $event) {
            $channel = (string)($event['Channel'] ?? '');
            if ($channel === '' || isset($usedChannels[$channel])) {
                continue;
            }
            $ext = self::extensionFromChannel($channel);
            if ($ext === '' || !isset($internal[$ext]) || isset($talkingAgents[$ext])) {
                continue;
            }
            $application = trim((string)($event['Application'] ?? ''));
            if (!in_array($application, self::CALL_APPS, true)) {
                continue;
            }

            $caller = trim((string)($event['CallerIDNum'] ?? ''));
            $callee = trim((string)($event['ConnectedLineNum'] ?? ''));
            if ($callee === '') {
                $callee = trim((string)($event['Exten'] ?? ''));
            }
            // A Local leg pointing to the agent's own phone is not a call.
            if ($callee === $ext || self::extensionFromChannel($callee) === $ext) {
                continue;
            }

            // Prefer the real phone channel and a numeric peer when both a
            // Local and a PJSIP leg describe the same dialing attempt.
            $score = (ctype_digit($callee) ? 2 : 0)
                + (preg_match('~^(?:PJSIP|SIP)/~', $channel) ? 1 : 0);
            if (isset($dialing[$ext]) && $dialing[$ext]['score'] >= $score) {
                continue;
            }

            $dialing[$ext] = [
                'score' => $score,
                'call'  => [
                    'channel'    => $channel,
                    'agentExt'   => $ext,
                    'agentName'  => $internal[$ext],
                    'peer'       => $callee,
                    'caller'     => $caller,
                    'callerName' => $internal[$caller] ?? '',
                    'callee'     => $callee,
                    'calleeName' => $internal[$callee] ?? '',
                    'direction'  => $caller === $ext ? 'out' : 'in',
                    'duration'   => (int)($event['Duration'] ?? 0),
                    'state'      => 'dialing',
                ],
            ];
        }
        foreach ($dialing as $entry) {
            $calls[] = $entry['call'];
        }

        usort($calls, static fn (array $a, array $b): int => $b['duration'] <=> $a['duration']);

        return $calls;
    }

    /**
     * @param array<string, string> $event
     */
    private static function direction(array $event, string $agentExt, string $peerCallerId): string
    {
        $caller = trim((string)($event['CallerIDNum'] ?? ''));
        $connected = trim((string)($event['ConnectedLineNum'] ?? ''));

        if ($caller === $agentExt) {
            return 'out';
        }
        if ($connected === $agentExt) {
            return 'in';
        }
        if ($peerCallerId !== '' && $caller === $peerCallerId) {
            return 'in';
        }
        if ($peerCallerId !== '' && $connected === $peerCallerId) {
            return 'out';
        }

        return '';
    }

    public static function extensionFromChannel(string $channel): string
    {
        if (preg_match('~^(?:PJSIP|SIP|IAX2?)/(\d{2,7})-~', $channel, $m)) {
            return $m[1];
        }
        if (preg_match('~^Local/(\d{2,7})@~', $channel, $m)) {
            return $m[1];
        }

        return '';
    }
}
