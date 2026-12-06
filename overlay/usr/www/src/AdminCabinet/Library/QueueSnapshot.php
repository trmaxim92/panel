<?php
/*
 * SkyScale — parse AMI QueueStatus events into agents and waiting callers.
 */

namespace MikoPBX\AdminCabinet\Library;

final class QueueSnapshot
{
    /**
     * @param array<string, mixed> $data AMI QueueStatus "data" section
     * @return array{members: array<int, array<string, string>>, entries: array<int, array<string, string>>}
     */
    public static function parse(array $data): array
    {
        return [
            'members' => self::events($data, 'QueueMember'),
            'entries' => self::events($data, 'QueueEntry'),
        ];
    }

    /**
     * Extension number of a queue member (Name or Location).
     *
     * @param array<string, string> $member
     */
    public static function memberExtension(array $member): string
    {
        $ext = trim((string)($member['Name'] ?? ''));
        if ($ext !== '' && ctype_digit($ext)) {
            return $ext;
        }

        return ActiveCallPairer::extensionFromChannel((string)($member['Location'] ?? ''));
    }

    /**
     * Human status of one queue member.
     *
     * @param array<string, string> $member
     * @param array<string, mixed>|null $call active call of this agent, if any
     * @param string|null $hintStatus AMI ExtensionState Status (hint device state)
     */
    public static function agentStatus(
        array $member,
        ?array $call,
        bool $listening,
        ?string $hintStatus = null
    ): string {
        if ($listening) {
            return 'listening';
        }
        if ($call !== null) {
            return ($call['state'] ?? 'talking') === 'dialing' ? 'ringing' : 'in_call';
        }
        if ((int)($member['InCall'] ?? 0) === 1) {
            return 'in_call';
        }
        if ((int)($member['Paused'] ?? 0) === 1) {
            return 'offline';
        }
        if ($hintStatus !== null && $hintStatus !== '') {
            return match ((int)$hintStatus) {
                0 => 'available',
                8 => 'ringing',
                1, 2, 16, 32 => 'in_call',
                default => 'offline',
            };
        }

        return match ((int)($member['Status'] ?? 0)) {
            1 => 'available',
            6 => 'ringing',
            2, 3, 8 => 'in_call',
            default => 'offline',
        };
    }

    /**
     * @param array<string, mixed> $data
     * @return array<int, array<string, string>>
     */
    private static function events(array $data, string $key): array
    {
        $value = $data[$key] ?? [];
        if (!is_array($value)) {
            return [];
        }
        // A single event comes as an associative array, several as a list.
        if (isset($value['Event'])) {
            return [$value];
        }

        return $value;
    }
}
