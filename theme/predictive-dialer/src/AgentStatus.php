<?php
declare(strict_types=1);

namespace PredictiveDialerDev;

/**
 * Softphone presence statuses (Эфир): online = inbound/outbound, dial = predictive
 * campaign, busy = no calls at all. Stored as a small JSON map ext => status.
 */
final class AgentStatus
{
    public const ONLINE = 'online';
    public const DIAL = 'dial';
    public const BUSY = 'busy';

    /** QueuePause reason prefix — lets the dialer tell our pauses from manual ones. */
    public const PAUSE_PREFIX = 'SS:';

    public static function path(): string
    {
        return dirname(__DIR__) . '/data/agent_status.json';
    }

    public static function normalize(string $status): ?string
    {
        $s = mb_strtolower(trim($status));
        return match ($s) {
            'online', 'line', 'on-line', 'available', 'ready', 'на линии' => self::ONLINE,
            'dial', 'dialing', 'campaign', 'predictive', 'обзвон' => self::DIAL,
            'busy', 'dnd', 'offline', 'занят' => self::BUSY,
            default => null,
        };
    }

    /** @return array<string,string> extension => status */
    public static function all(?string $path = null): array
    {
        $path = $path ?? self::path();
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $ext => $status) {
            $ext = preg_replace('/\D+/', '', (string)$ext) ?? '';
            $st = is_array($status) ? (string)($status['status'] ?? '') : (string)$status;
            if ($ext === '' || $st === '') {
                continue;
            }
            $out[$ext] = $st;
        }
        return $out;
    }

    public static function get(string $ext, ?string $path = null): string
    {
        $ext = preg_replace('/\D+/', '', $ext) ?? '';
        return self::all($path)[$ext] ?? '';
    }

    public static function set(string $ext, string $status, ?string $path = null): bool
    {
        $ext = preg_replace('/\D+/', '', $ext) ?? '';
        if ($ext === '') {
            return false;
        }
        $path = $path ?? self::path();
        $all = self::all($path);
        if ($status === '') {
            unset($all[$ext]);
        } else {
            $all[$ext] = $status;
        }
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $tmp = $path . '.tmp';
        $ok = @file_put_contents(
            $tmp,
            json_encode($all, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
        );
        if ($ok === false) {
            return false;
        }
        @chmod($tmp, 0664);
        return @rename($tmp, $path);
    }
}
