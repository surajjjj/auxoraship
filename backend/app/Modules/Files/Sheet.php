<?php

namespace App\Modules\Files;

use App\Support\Problem;

/** Reads the first sheet of a CSV or XLSX file as rows of text. Formulas are not run and big files are refused. */
final class Sheet
{
    public const MAX_ROWS = 50000;

    /** @return list<list<string>> */
    public static function rows(string $path): array
    {
        $head = (string) file_get_contents($path, false, null, 0, 4);

        return str_starts_with($head, "PK\x03\x04") ? self::xlsx($path) : self::csv($path);
    }

    private static function csv(string $path): array
    {
        $text = (string) file_get_contents($path);
        if (str_starts_with($text, "\xFF\xFE") || str_starts_with($text, "\xFE\xFF")) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-16');
        }
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        if (str_contains($text, "\0")) {
            throw Problem::invalid('file', 'This is not a CSV or Excel (.xlsx) file.');
        }
        $first = strtok($text, "\n") ?: '';
        $sep = collect([',', ';', "\t"])->sortByDesc(fn ($c) => substr_count($first, $c))->first();
        $h = fopen('php://temp', 'r+');
        fwrite($h, $text);
        rewind($h);
        $out = [];
        while (($r = fgetcsv($h, null, $sep, '"', '')) !== false) {
            if ($r === [null] || implode('', $r) === '') {
                continue;
            }
            $out[] = array_map(fn ($v) => trim((string) $v), $r);
            if (count($out) > self::MAX_ROWS) {
                throw Problem::invalid('file', 'The file has more than '.self::MAX_ROWS.' rows. Split it.');
            }
        }

        return $out;
    }

    private static function xlsx(string $path): array
    {
        $z = new \ZipArchive;
        if ($z->open($path) !== true) {
            throw Problem::invalid('file', 'The Excel file could not be opened.');
        }
        $read = function (string $name) use ($z): ?string {
            $s = $z->statName($name);
            if (! $s) {
                return null;
            }
            if ($s['size'] > 150_000_000) {
                throw Problem::invalid('file', 'The Excel file is too large.');
            }

            return $z->getFromName($name) ?: null;
        };
        $strings = [];
        if ($xml = $read('xl/sharedStrings.xml')) {
            foreach (self::xml($xml)->si as $si) {
                $t = (string) $si->t;
                foreach ($si->r as $r) {
                    $t .= (string) $r->t;
                }
                $strings[] = $t;
            }
        }
        $sheet = 'xl/worksheets/sheet1.xml';
        if (($wb = $read('xl/workbook.xml')) && ($rels = $read('xl/_rels/workbook.xml.rels'))) {
            $id = (string) (self::xml($wb)->sheets->sheet[0]?->attributes('r', true)['id'] ?? '');
            foreach (self::xml($rels)->Relationship as $r) {
                if ((string) $r['Id'] === $id) {
                    $sheet = str_starts_with((string) $r['Target'], '/') ? ltrim((string) $r['Target'], '/') : 'xl/'.$r['Target'];
                }
            }
        }
        $dates = [];
        if ($st = $read('xl/styles.xml')) {
            $x = self::xml($st);
            $custom = [];
            foreach ($x->numFmts->numFmt ?? [] as $f) {
                $custom[(int) $f['numFmtId']] = (bool) preg_match('/[ymdh]/i', preg_replace('/"[^"]*"|\[[^\]]*\]/', '', (string) $f['formatCode']));
            }
            $n = 0;
            foreach ($x->cellXfs->xf ?? [] as $f) {
                $i = (int) $f['numFmtId'];
                $dates[$n++] = ($i >= 14 && $i <= 22) || ($custom[$i] ?? false);
            }
        }
        $xml = $read($sheet) ?? throw Problem::invalid('file', 'The Excel file has no sheet.');
        $z->close();
        $out = [];
        foreach (self::xml($xml)->sheetData->row as $row) {
            $line = [];
            foreach ($row->c as $c) {
                $col = 0;
                foreach (str_split(preg_replace('/\d/', '', (string) $c['r'])) as $ch) {
                    $col = $col * 26 + ord($ch) - 64;
                }
                if ($col < 1 || $col > 500) {
                    continue;
                }
                $v = (string) $c->v;
                $v = match ((string) $c['t']) {
                    's' => $strings[(int) $v] ?? '', 'inlineStr' => (string) $c->is->t, default => $v
                };
                if ((string) $c['t'] === '' && is_numeric($v)) {
                    if ($dates[(int) $c['s']] ?? false) {
                        $v = gmdate('Y-m-d H:i:s', (int) round(((float) $v - 25569) * 86400));
                    } elseif (preg_match('/E/i', $v)) {
                        $v = rtrim(rtrim(sprintf('%.6F', (float) $v), '0'), '.'); // Long numbers such as AWBs.
                    }
                }
                $line[$col - 1] = trim($v);
            }
            if (implode('', $line) === '') {
                continue;
            }
            $full = array_fill(0, max(array_keys($line)) + 1, '');
            $out[] = array_replace($full, $line);
            if (count($out) > self::MAX_ROWS) {
                throw Problem::invalid('file', 'The file has more than '.self::MAX_ROWS.' rows. Split it.');
            }
        }

        return $out;
    }

    private static function xml(string $s): \SimpleXMLElement
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $s)) {
            throw Problem::invalid('file', 'The Excel file holds content that is not allowed.');
        }
        $s = preg_replace('/(<\/?)[a-z]+:(?=(sst|si|t|r|worksheet|sheetData|row|c|v|is|workbook|sheets|sheet|styleSheet|numFmts|numFmt|cellXfs|xf)\b)/', '$1', $s);

        return simplexml_load_string($s, \SimpleXMLElement::class, LIBXML_NONET) ?: throw Problem::invalid('file', 'The Excel file is damaged.');
    }

    /** Text that starts like a formula gets a quote in front, so a spreadsheet does not run it. */
    public static function csvLine(array $row): string
    {
        return implode(',', array_map(function ($v) {
            $v = is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v;
            if ($v !== '' && ! is_numeric($v) && preg_match('/^[=+\-@\t\r]/', $v) && ! preg_match('/^\+\d+$/', $v)) {
                $v = "'".$v;
            }

            return preg_match('/[",\n\r]/', $v) ? '"'.str_replace('"', '""', $v).'"' : $v;
        }, $row))."\r\n";
    }
}
