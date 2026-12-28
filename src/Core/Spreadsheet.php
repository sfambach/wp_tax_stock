<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stefan 28.12. (card «Jetzt als Ausnahme bauen»): the first sheet of a workbook a shop gives out — binary Excel 97–2003
 * (.xls, BIFF8 in an OLE2 compound file, as LCSC's BOM tool exports it) or Office Open XML (.xlsx) — as rows of text cells.
 * Read only, no library: the records that carry cell values (shared strings, labels, numbers, RK, formula results).
 *
 * ```mermaid
 * flowchart LR
 *   B["Bytes"] -->|"D0 CF 11 E0"| O["OLE2 → Workbook-Stream → BIFF8"]
 *   B -->|"PK"| X["ZIP → sharedStrings + sheet1.xml"]
 *   O --> R["Zeilen (Text)"]
 *   X --> R
 * ```
 */
final class Spreadsheet
{
    private const OLE  = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
    private const ZIP  = "PK\x03\x04";
    private const FREE = 0xFFFFFFFF;
    private const END  = 0xFFFFFFFE;
    /** Prüftor D-1848: no part of an .xlsx is unpacked beyond this (zip bomb). */
    private const XML_MAX = 8 * 1024 * 1024;

    /** Whether the bytes are a workbook this class reads (not whether it reads them well). */
    public static function is(string $bytes): bool
    {
        return str_starts_with($bytes, self::OLE) || str_starts_with($bytes, self::ZIP);
    }

    /**
     * @return list<list<string>>|null the first sheet's rows, each as a dense list of cells from column A; null when the bytes
     *                                 are no workbook or cannot be read
     */
    public static function rows(string $bytes): ?array
    {
        try {
            $cells = match (true) {
                str_starts_with($bytes, self::OLE) => self::biff(self::oleStream($bytes, ['Workbook', 'Book'])),
                str_starts_with($bytes, self::ZIP) => self::xlsx($bytes),
                default                            => null,
            };
        } catch (\RuntimeException) {
            return null;
        }

        if ($cells === null) {
            return null;
        }

        ksort($cells);
        $out = [];

        foreach ($cells as $row) {
            $line = [];

            for ($c = 0, $last = $row === [] ? -1 : max(array_keys($row)); $c <= $last; $c++) {
                $line[] = trim((string) ($row[$c] ?? ''));
            }

            $out[] = $line;
        }

        return $out;
    }

    /** @param list<string> $names */
    private static function oleStream(string $bytes, array $names): string
    {
        $u16 = static fn (int $at): int => self::u16($bytes, $at);
        $u32 = static fn (int $at): int => self::u32($bytes, $at);

        $sector   = 1 << $u16(0x1E);
        $mini     = 1 << $u16(0x20);
        $cutoff   = $u32(0x38);
        $at       = static fn (int $id): int => 512 + $id * $sector;
        $fatIds   = [];

        for ($i = 0; $i < 109; $i++) {
            $id = $u32(0x4C + $i * 4);

            if ($id !== self::FREE) {
                $fatIds[] = $id;
            }
        }

        // Further FAT sector ids in the DIFAT chain (big files only): 127 ids per sector, the last points on.
        for ($dif = $u32(0x44), $guard = 0; $dif !== self::END && $dif !== self::FREE && $guard < 10000; $guard++) {
            for ($i = 0; $i < $sector / 4 - 1; $i++) {
                $id = $u32($at($dif) + $i * 4);

                if ($id !== self::FREE) {
                    $fatIds[] = $id;
                }
            }

            $dif = $u32($at($dif) + $sector - 4);
        }

        // Prüftor D-1848: the FAT built in one merge, not by spreading inside the loop.
        $fat = array_merge(...array_map(static fn (int $id): array => array_values(unpack('V*', substr($bytes, $at($id), $sector)) ?: []), $fatIds ?: [0]));
        $fat = $fatIds === [] ? [] : $fat;
        $max = strlen($bytes);

        // Prüftor D-1848: a cyclic chain stops as soon as it read more than the whole file holds, or visited more sectors than exist.
        $chain = static function (int $start, array $table, \Closure $read, int $size) use ($max): string {
            $out   = '';
            $steps = count($table) + 1;

            for ($id = $start; $id >= 0 && $id !== self::END && $id !== self::FREE && strlen($out) <= $max && $steps-- > 0; $id = $table[$id] ?? self::END) {
                $out .= $read($id, $size);
            }

            return $out;
        };
        $big  = static fn (int $id, int $size): string => substr($bytes, $at($id), $size);
        $dir  = $chain($u32(0x30), $fat, $big, $sector);
        $root = null;
        $want = null;

        for ($i = 0; $i + 128 <= strlen($dir); $i += 128) {
            $entry = substr($dir, $i, 128);
            $len   = self::u16($entry, 0x40);
            $name  = $len >= 2 ? (string) iconv('UTF-16LE', 'UTF-8', substr($entry, 0, $len - 2)) : '';
            $type  = ord($entry[0x42]);
            $item  = ['start' => self::u32($entry, 0x74), 'size' => self::u32($entry, 0x78)];

            if ($type === 5) {
                $root = $item;
            } elseif ($type === 2 && $want === null && in_array($name, $names, true)) {
                $want = $item;
            }
        }

        if ($want === null) {
            throw new \RuntimeException('no workbook stream');
        }

        if ($want['size'] >= $cutoff || $root === null) {
            return substr($chain($want['start'], $fat, $big, $sector), 0, $want['size']);
        }

        // A small stream lives in the mini stream (the root entry's data), chained by the mini FAT.
        $miniFat = array_values(unpack('V*', $chain($u32(0x3C), $fat, $big, $sector)) ?: []);
        $stream  = $chain($root['start'], $fat, $big, $sector);
        $small   = static fn (int $id, int $size): string => substr($stream, $id * $mini, $size);

        return substr($chain($want['start'], $miniFat, $small, $mini), 0, $want['size']);
    }

    /** @return array<int, array<int, string>> row → column → text, of the first sheet */
    private static function biff(string $stream): array
    {
        $records = [];

        for ($at = 0, $n = strlen($stream); $at + 4 <= $n;) {
            $type      = self::u16($stream, $at);
            $len       = self::u16($stream, $at + 2);
            $records[] = [$type, substr($stream, $at + 4, $len), $at];
            $at       += 4 + $len;
        }

        $sst   = [];
        $sheet = null;

        foreach ($records as $i => [$type, $data]) {
            if ($type === 0x0085 && $sheet === null) {
                $sheet = self::u32($data, 0);
            } elseif ($type === 0x00FC) {
                $parts = [$data];

                for ($j = $i + 1; isset($records[$j]) && $records[$j][0] === 0x003C; $j++) {
                    $parts[] = $records[$j][1];
                }

                $sst = self::sst($parts);
            }
        }

        $cells = [];
        $begun = false;
        $put   = static function (int $row, int $col, string $value) use (&$cells): void {
            $cells[$row][$col] = $value;
        };
        $pendingFormula = null;

        foreach ($records as [$type, $data, $offset]) {
            if (! $begun) {
                $begun = $sheet !== null && $offset === $sheet;
                continue;
            }

            if ($type === 0x000A) {
                break;
            }

            $row = strlen($data) >= 4 ? self::u16($data, 0) : 0;
            $col = strlen($data) >= 4 ? self::u16($data, 2) : 0;

            switch ($type) {
                case 0x00FD: // LABELSST
                    $put($row, $col, $sst[self::u32($data, 6)] ?? '');
                    break;
                case 0x0204: // LABEL
                    $cursor = new BiffText([substr($data, 6)]);
                    $put($row, $col, $cursor->string(self::u16($data, 6) === 0 ? 0 : $cursor->u16()));
                    break;
                case 0x0203: // NUMBER
                    $put($row, $col, self::number(self::f64(substr($data, 6, 8))));
                    break;
                case 0x027E: // RK
                    $put($row, $col, self::number(self::rk(self::u32($data, 6))));
                    break;
                case 0x00BD: // MULRK
                    for ($k = 0, $count = intdiv(strlen($data) - 6, 6); $k < $count; $k++) {
                        $put($row, $col + $k, self::number(self::rk(self::u32($data, 4 + $k * 6 + 2))));
                    }
                    break;
                case 0x0006: // FORMULA: its cached result
                    if (substr($data, 12, 2) === "\xFF\xFF") {
                        $kind = ord($data[6]);
                        $pendingFormula = $kind === 0 ? [$row, $col] : null;
                        $put($row, $col, $kind === 1 ? (ord($data[8]) ? 'TRUE' : 'FALSE') : '');
                    } else {
                        $put($row, $col, self::number(self::f64(substr($data, 6, 8))));
                    }
                    break;
                case 0x0207: // STRING after a formula
                    if ($pendingFormula !== null) {
                        $cursor = new BiffText([$data]);
                        $put($pendingFormula[0], $pendingFormula[1], $cursor->string($cursor->u16()));
                        $pendingFormula = null;
                    }
                    break;
                case 0x0205: // BOOLERR
                    $put($row, $col, ord($data[7] ?? "\0") === 0 ? (ord($data[6] ?? "\0") ? 'TRUE' : 'FALSE') : '');
                    break;
            }
        }

        return $cells;
    }

    /**
     * @param list<string> $parts the SST record and its CONTINUE records
     * @return list<string>
     */
    private static function sst(array $parts): array
    {
        $cursor = new BiffText($parts);
        $cursor->skip(4);
        $count  = $cursor->u32();
        $out    = [];

        for ($i = 0; $i < $count && ! $cursor->done(); $i++) {
            $out[] = $cursor->string($cursor->u16());
        }

        return $out;
    }

    /** @return array<int, array<int, string>> */
    private static function xlsx(string $bytes): ?array
    {
        if (! class_exists(\ZipArchive::class)) {
            return null;
        }

        $file = tempnam(sys_get_temp_dir(), 'tmx');

        if ($file === false) {
            return null;
        }

        try {
            file_put_contents($file, $bytes);
            $zip = new \ZipArchive();

            if ($zip->open($file) !== true) {
                return null;
            }

            $strings = [];
            $shared  = $zip->getFromName('xl/sharedStrings.xml', self::XML_MAX);

            if ($shared !== false && ($xml = @simplexml_load_string($shared, \SimpleXMLElement::class, LIBXML_NONET)) !== false) {
                foreach ($xml->si as $si) {
                    $strings[] = isset($si->t) ? (string) $si->t : implode('', array_map('strval', iterator_to_array($si->xpath('.//*[local-name()="t"]') ?: [], false)));
                }
            }

            $path  = self::firstSheetPath($zip);
            $sheet = $path === null ? false : $zip->getFromName($path, self::XML_MAX);
            $zip->close();

            if ($sheet === false || ($xml = @simplexml_load_string($sheet, \SimpleXMLElement::class, LIBXML_NONET)) === false) {
                return null;
            }

            $cells = [];

            foreach ($xml->sheetData->row ?? [] as $row) {
                foreach ($row->c as $c) {
                    if (preg_match('/^([A-Z]+)(\d+)$/', (string) $c['r'], $m) !== 1) {
                        continue;
                    }

                    $col = 0;

                    foreach (str_split($m[1]) as $letter) {
                        $col = $col * 26 + ord($letter) - 64;
                    }

                    $type  = (string) $c['t'];
                    $value = match ($type) {
                        's'         => $strings[(int) $c->v] ?? '',
                        'inlineStr' => (string) ($c->is->t ?? ''),
                        default     => (string) $c->v,
                    };
                    $cells[(int) $m[2] - 1][$col - 1] = $value;
                }
            }

            return $cells;
        } finally {
            @unlink($file);
        }
    }

    private static function firstSheetPath(\ZipArchive $zip): ?string
    {
        $book = $zip->getFromName('xl/workbook.xml', self::XML_MAX);
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels', self::XML_MAX);

        if ($book !== false && $rels !== false && preg_match('/<(?:\w+:)?sheet\b[^>]*\br:id="([^"]+)"/', $book, $m) === 1
            && preg_match('/<Relationship\b[^>]*\bId="' . preg_quote($m[1], '/') . '"[^>]*\bTarget="([^"]+)"/', $rels, $t) === 1) {
            $target = ltrim($t[1], '/');

            return str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
        }

        return $zip->locateName('xl/worksheets/sheet1.xml') === false ? null : 'xl/worksheets/sheet1.xml';
    }

    private static function rk(int $rk): float
    {
        $value = ($rk & 2) !== 0
            ? (float) ($rk >> 2 | (($rk & 0x80000000) !== 0 ? ~0x3FFFFFFF : 0))
            : self::f64("\0\0\0\0" . pack('V', $rk & 0xFFFFFFFC));

        return ($rk & 1) !== 0 ? $value / 100 : $value;
    }

    private static function number(float $value): string
    {
        return floor($value) === $value && abs($value) < 1e15 ? (string) (int) $value : rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
    }

    private static function f64(string $bytes): float
    {
        return strlen($bytes) === 8 ? (float) unpack('e', $bytes)[1] : 0.0;
    }

    private static function u16(string $bytes, int $at): int
    {
        return strlen($bytes) >= $at + 2 ? (int) unpack('v', $bytes, $at)[1] : 0;
    }

    private static function u32(string $bytes, int $at): int
    {
        return strlen($bytes) >= $at + 4 ? (int) unpack('V', $bytes, $at)[1] : 0;
    }
}
