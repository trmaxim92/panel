<?php
declare(strict_types=1);

namespace PredictiveDialerDev;

/**
 * Campaign caller ID picks the Plusofon trunk.
 * The shared "outgoing" context always tries the Support trunk first.
 */
final class OutboundRoute
{
    /** @var array<string,string> DID => trunk endpoint */
    private const CID_TRUNK = [
        '79016206510' => 'SIP-TRUNK-AFDF3333',
        '79016201419' => 'SIP-TRUNK-15CF334C',
    ];

    /** @var array<string,string> trunk => gosub context for 7XXXXXXXXXX */
    private const TRUNK_GOSUB = [
        'SIP-TRUNK-AFDF3333' => 'SIP-TRUNK-AFDF3333-23-outgoing',
        'SIP-TRUNK-15CF334C' => 'SIP-TRUNK-15CF334C-26-outgoing',
    ];

    /** @param array<string,string> $override */
    public static function trunkForCid(string $cid, array $override = []): string
    {
        $cid = preg_replace('/\D+/', '', $cid) ?? '';
        $map = $override + self::CID_TRUNK;
        $trunk = (string)($map[$cid] ?? '');
        return preg_match('/^SIP-TRUNK-[A-Za-z0-9]+$/', $trunk) ? $trunk : '';
    }

    /** How many customers to dial for this many idle operators. */
    public static function predictiveSlots(int $free, float $ratio, int $maxConcurrent, int $inFlight): int
    {
        if ($free <= 0 || $maxConcurrent <= 0) {
            return 0;
        }
        if ($ratio < 1.0) {
            $ratio = 1.0;
        }
        if ($ratio > 5.0) {
            $ratio = 5.0;
        }
        $target = min($maxConcurrent, (int)ceil($free * $ratio));
        return max(0, $target - max(0, $inFlight));
    }

    public static function contextName(string $trunk): string
    {
        return 'pred-' . $trunk;
    }

    /**
     * Trunk => gosub context. Lines in extensions.conf override the built-in names.
     * @return array<string,string>
     */
    public static function gosubContexts(?string $extensionsConf = null): array
    {
        $map = self::TRUNK_GOSUB;
        $text = $extensionsConf;
        if ($text === null) {
            $text = is_file('/etc/asterisk/extensions.conf')
                ? (string)file_get_contents('/etc/asterisk/extensions.conf')
                : '';
        }
        foreach (preg_split("/\r\n|\n/", $text) ?: [] as $line) {
            if (!str_contains($line, '^7[0-9]{10}$')) {
                continue;
            }
            if (!preg_match('/Gosub\((SIP-TRUNK-[A-Za-z0-9]+)-(\d+)-outgoing/', $line, $m)) {
                continue;
            }
            $map[$m[1]] = $m[1] . '-' . $m[2] . '-outgoing';
        }
        return $map;
    }

    /** @param list<mixed> $members */
    public static function dialString(array $members): string
    {
        $parts = [];
        foreach ($members as $member) {
            $ext = preg_replace('/\D+/', '', (string)$member) ?? '';
            if ($ext === '' || strlen($ext) > 6) {
                continue;
            }
            $parts[$ext] = 'Local/' . $ext . '@internal/n';
        }
        return implode('&', array_values($parts));
    }

    /**
     * Operators whose phone is idle and who are not paused in the queue.
     * @param list<string> $wanted
     * @param array<string,bool> $idle
     * @param array<string,bool> $paused
     * @return list<string>
     */
    public static function selectDialable(array $wanted, array $idle, array $paused): array
    {
        $out = [];
        foreach ($wanted as $ext) {
            $ext = preg_replace('/\D+/', '', (string)$ext) ?? '';
            if ($ext === '' || empty($idle[$ext]) || !empty($paused[$ext])) {
                continue;
            }
            $out[] = $ext;
        }
        return $out;
    }

    /** @param list<mixed> $members @return list<string> */
    public static function extensions(array $members): array
    {
        $out = [];
        foreach ($members as $member) {
            $ext = preg_replace('/\D+/', '', (string)$member) ?? '';
            if ($ext !== '' && strlen($ext) <= 6) {
                $out[$ext] = $ext;
            }
        }
        return array_values($out);
    }
}
