<?php
declare(strict_types=1);

namespace PredictiveDialerDev;

/**
 * Minimal first-sheet XLSX reader (no composer). Returns CSV-like text lines.
 */
final class SimpleXlsx
{
    public static function toCsvText(string $path): string
    {
        if (!is_file($path) || !class_exists(\ZipArchive::class)) {
            return '';
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return '';
        }
        $shared = [];
        $ss = $zip->getFromName('xl/sharedStrings.xml');
        if (is_string($ss) && $ss !== '') {
            if (preg_match_all('/<si\b[^>]*>(.*?)<\/si>/s', $ss, $sis)) {
                foreach ($sis[1] as $si) {
                    if (preg_match_all('/<t[^>]*>(.*?)<\/t>/s', $si, $ts)) {
                        $shared[] = html_entity_decode(implode('', $ts[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
                    } else {
                        $shared[] = '';
                    }
                }
            }
        }
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        if (!is_string($sheet) || $sheet === '') {
            // fallback first worksheet path
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (is_string($name) && preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name)) {
                    $sheet = (string)$zip->getFromIndex($i);
                    break;
                }
            }
        }
        $zip->close();
        if (!is_string($sheet) || $sheet === '') {
            return '';
        }

        $rows = [];
        if (!preg_match_all('/<row\b[^>]*>(.*?)<\/row>/s', $sheet, $rowMatches)) {
            return '';
        }
        foreach ($rowMatches[1] as $rowXml) {
            $cells = [];
            if (preg_match_all('/<c\b([^>]*)>(.*?)<\/c>|<c\b([^>]*)\/>/s', $rowXml, $cellMatches, PREG_SET_ORDER)) {
                foreach ($cellMatches as $cm) {
                    $attrs = $cm[1] !== '' ? $cm[1] : ($cm[3] ?? '');
                    $inner = $cm[2] ?? '';
                    $ref = '';
                    if (preg_match('/\br="([A-Z]+)\d+"/i', $attrs, $rm)) {
                        $ref = strtoupper($rm[1]);
                    }
                    $col = self::colIndex($ref);
                    $type = '';
                    if (preg_match('/\bt="([^"]+)"/', $attrs, $tm)) {
                        $type = $tm[1];
                    }
                    $val = '';
                    if (preg_match('/<v[^>]*>(.*?)<\/v>/s', $inner, $vm)) {
                        $val = html_entity_decode($vm[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                    } elseif (preg_match('/<t[^>]*>(.*?)<\/t>/s', $inner, $tm2)) {
                        $val = html_entity_decode($tm2[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                    }
                    if ($type === 's' && $val !== '' && isset($shared[(int)$val])) {
                        $val = $shared[(int)$val];
                    }
                    if ($col >= 0) {
                        $cells[$col] = $val;
                    }
                }
            }
            if ($cells === []) {
                continue;
            }
            ksort($cells);
            $max = max(array_keys($cells));
            $line = [];
            for ($i = 0; $i <= $max; $i++) {
                $line[] = $cells[$i] ?? '';
            }
            // skip fully empty
            if (implode('', $line) === '') {
                continue;
            }
            $rows[] = self::csvLine($line);
        }
        return implode("\n", $rows);
    }

    private static function colIndex(string $letters): int
    {
        if ($letters === '') {
            return -1;
        }
        $n = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $n = $n * 26 + (ord($letters[$i]) - 64);
        }
        return $n - 1;
    }

    /** @param list<string> $fields */
    private static function csvLine(array $fields): string
    {
        $out = [];
        foreach ($fields as $f) {
            $f = str_replace('"', '""', (string)$f);
            if (preg_match('/[",\n\r]/', $f)) {
                $out[] = '"' . $f . '"';
            } else {
                $out[] = $f;
            }
        }
        return implode(',', $out);
    }
}
