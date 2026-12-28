<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The positions of a supplier's draft as the file his shop takes for its cart (BOM upload, quick order), built from the
 * firm's own template — a head line and a line pattern with placeholders — so a new supplier needs data, not code.
 * Without a pattern the lines read «Art.-Nr. Menge» as before. A position without article number goes into no line.
 *
 * Stefan 07.12. «lass es uns doch gleich beheben»: a position without the supplier's number falls back on the maker's number
 * («Teilenummer») — into its own column where the pattern has `{hnr}` (Mouser: «Manufacturer Part Number»), else in place
 * of `{nr}`, since the shops' BOM tools find a part by it as well. Only a position with neither number is left out.
 *
 * ```mermaid
 * flowchart LR
 *   F["Firma: Kopfzeile + Zeilenmuster"] --> D["Datei / Text"]
 *   P["Positionen: Art.-Nr., Menge, Bezeichnung"] --> D
 *   P -->|"ohne Art.-Nr."| M["Hinweis, nicht in der Datei"]
 * ```
 */
final class CartFile
{
    public const NUMBER   = '{nr}';
    /**
     * Live 28.12. (TME Quick Buy reads only TME symbols): `{nr!}` in place of `{nr}` takes the supplier's own number alone — a
     * position without one goes into no line but into `foreign`, never with the maker's or another shop's number.
     */
    public const OWN      = '{nr!}';
    public const QUANTITY = '{menge}';
    public const LABEL    = '{bezeichnung}';
    public const MAKER    = '{hnr}';
    /** Stefan 10.12. «zurück laden … Daten in die Materialien schreiben»: the material's object number (D-1703), so the shop's file finds it again. */
    public const REF      = '{ref}';
    /** The shop's unit price, read back only (the shop fills it in); an upload file leaves it empty. */
    public const PRICE    = '{preis}';
    /** The shop's stock, read back only. */
    public const STOCK    = '{lager}';

    private const DEFAULT_LINE = self::NUMBER . ' ' . self::QUANTITY;
    private const SEPARATORS   = [',', ';', "\t", '|'];

    /**
     * @param list<string> $lines   the head (if any) and one line per position with an article number
     * @param list<string> $missing the labels of the positions left out for want of an article number
     * @param list<string> $byMaker E46: the labels of the positions that stand with the maker's number in place of the shop's
     * @param list<string> $foreign the labels of the positions left out for want of the supplier's own number ({@see self::OWN})
     */
    private function __construct(public readonly array $lines, public readonly array $missing, public readonly array $byMaker = [], public readonly array $foreign = [])
    {
    }

    /**
     * Stefan 09.12. «vielleicht möchte ich ja auch günstigere Teile auswählen»: where the pattern has a column `{bezeichnung}`,
     * the shop's BOM tool matches by description too — a position without any number still goes in by its label, and with
     * `$describe` every position goes in by its label alone (numbers left empty), so he picks the part in the shop.
     *
     * @param list<array{number: string, quantity: float, label: string, maker?: string, ref?: string, own?: bool}> $rows the positions; `maker` the maker's number, `ref` the material's mark, `own` whether `number` is a source of this supplier
     */
    public static function build(string $head, string $pattern, array $rows, bool $describe = false): self
    {
        // A tab cannot be typed into a text field: «\t» stands for it.
        $pattern   = str_replace('\\t', "\t", self::trimmed($pattern));
        $strict    = str_contains($pattern, self::OWN);
        $pattern   = str_replace(self::OWN, self::NUMBER, $pattern);
        $foreign   = [];
        $pattern   = $pattern === '' ? self::DEFAULT_LINE : $pattern;
        $separator = self::separator($pattern);
        $head      = str_replace('\\t', "\t", self::trimmed($head));
        $lines     = $head === '' ? [] : [$head];
        $missing   = [];
        $byMaker   = [];
        $ownColumn = str_contains($pattern, self::MAKER);
        $described = str_contains($pattern, self::LABEL);

        foreach ($rows as $row) {
            $number = $describe ? '' : self::trimmed($row['number']);
            $maker  = $describe ? '' : self::trimmed((string) ($row['maker'] ?? ''));

            if ($strict && ! $describe && ($number === '' || ($row['own'] ?? true) === false)) {
                $foreign[] = self::trimmed($row['label']);
                continue;
            }

            if ($number === '' && $maker === '' && ! ($described && self::trimmed($row['label']) !== '')) {
                $missing[] = self::trimmed($row['label']);
                continue;
            }

            if ($number === '' && ! $ownColumn) {
                $number    = $maker;
                $byMaker[] = self::trimmed($row['label']);
            }

            $label   = self::trimmed($row['label']);
            $ref     = self::trimmed((string) ($row['ref'] ?? ''));
            // A placeholder the pattern already quotes («"{nr}"», as Reichelt gives it) only doubles inner quotes.
            $quoted  = static fn (string $value): string => str_replace('"', '""', str_replace(["\r", "\n"], ' ', $value));
            $lines[] = strtr($pattern, [
                '"' . self::NUMBER . '"'   => '"' . $quoted($number) . '"',
                '"' . self::QUANTITY . '"' => '"' . (string) (int) ceil(max(1.0, $row['quantity']) - 1e-9) . '"',
                '"' . self::LABEL . '"'    => '"' . $quoted($label) . '"',
                '"' . self::MAKER . '"'    => '"' . $quoted($maker) . '"',
                '"' . self::REF . '"'      => '"' . $quoted($ref) . '"',
                '"' . self::PRICE . '"'    => '""',
                self::PRICE    => '',
                '"' . self::STOCK . '"'    => '""',
                self::STOCK    => '',
                self::NUMBER   => self::cell($number, $separator),
                self::REF      => self::cell($ref, $separator),
                self::MAKER    => self::cell($maker, $separator),
                // Shops sell whole units; a fraction asks for the next whole one.
                self::QUANTITY => (string) (int) ceil(max(1.0, $row['quantity']) - 1e-9),
                self::LABEL    => self::cell($label, $separator),
            ]);
        }

        return new self($lines, $missing, $byMaker, $foreign);
    }

    /**
     * The way back: a cart file the shop gave out, read with the same pattern — the columns of `{nr}` and `{menge}`, the
     * pattern's separator, quotes as CSV has them, a byte order mark and a head line left out. The same number twice adds up.
     * Where the pattern has `{ref}` (also inside a note, «{ref} {bezeichnung}») the material's mark «M-123» is read from that
     * column, and `{hnr}` the maker's number, so a cart filled in the shop finds its materials again (Stefan 10.12.).
     *
     * `{preis}` the shop's unit price, `{lager}` its stock (null where the file has none).
     *
     * @return array{rows: list<array{number: string, quantity: string, ref: ?int, maker: string, price: ?float, stock: ?int}>, unread: list<string>} unread: lines without number or quantity
     */
    public static function parse(string $head, string $pattern, string $text): array
    {
        $pattern   = str_replace(["\\t", self::OWN], ["\t", self::NUMBER], self::trimmed($pattern));
        $pattern   = $pattern === '' ? self::DEFAULT_LINE : $pattern;
        $separator = self::separator($pattern);
        $columns   = self::split($pattern, $separator);
        $at        = static fn (string $placeholder): ?int => array_key_first(array_filter($columns, static fn (string $cell): bool => str_contains($cell, $placeholder)));
        $number    = $at(self::NUMBER);
        $quantity  = $at(self::QUANTITY);
        $refAt     = $at(self::REF);
        $makerAt   = $at(self::MAKER);
        $priceAt   = $at(self::PRICE);
        $stockAt   = $at(self::STOCK);
        $head      = str_replace('\\t', "\t", self::trimmed($head));
        $text      = (string) preg_replace('/^\x{FEFF}/u', '', $text);
        $sums      = [];
        $unread    = [];

        if ($number === null || $quantity === null) {
            return ['rows' => [], 'unread' => []];
        }

        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $i => $line) {
            if (trim($line) === '' || ($i === 0 && $head !== '' && self::trimmed($line) === $head)) {
                continue;
            }

            $cells = self::split($line, $separator);
            $nr    = self::trimmed((string) ($cells[$number] ?? ''));
            // D-1501: the one reader of typed numbers (comma or point, protected spaces).
            $count = \Taxmod\Core\Renderer\DecimalText::typed((string) ($cells[$quantity] ?? ''));

            if ($nr === '' || $count === null || (float) $count <= 0) {
                // A head line the firm did not name: the first line whose quantity is no number.
                if ($i !== 0 || $nr === '') {
                    $unread[] = self::trimmed($line);
                }

                continue;
            }

            $key        = SourcePack::key($nr);
            $ref        = $refAt === null ? null : self::ref((string) ($cells[$refAt] ?? ''));
            $maker      = $makerAt === null ? '' : self::trimmed((string) ($cells[$makerAt] ?? ''));
            $stock      = $stockAt === null ? '' : (string) preg_replace('/[^0-9]/', '', (string) ($cells[$stockAt] ?? ''));
            $price      = $priceAt === null ? null : \Taxmod\Core\Renderer\DecimalText::typed((string) preg_replace('/[^0-9,.\-]/', '', (string) ($cells[$priceAt] ?? '')));
            $sums[$key] = [
                'number'   => $sums[$key]['number'] ?? $nr,
                'quantity' => (float) ($sums[$key]['quantity'] ?? 0) + (float) $count,
                'ref'      => $sums[$key]['ref'] ?? $ref,
                'maker'    => ($sums[$key]['maker'] ?? '') !== '' ? $sums[$key]['maker'] : $maker,
                'price'    => $sums[$key]['price'] ?? ($price === null ? null : (float) $price),
                'stock'    => $sums[$key]['stock'] ?? ($stock === '' ? null : (int) $stock),
            ];
        }

        return ['rows' => array_values(array_map(static fn (array $row): array => ['number' => $row['number'], 'quantity' => QuantityParts::text($row['quantity']), 'ref' => $row['ref'], 'maker' => $row['maker'], 'price' => $row['price'], 'stock' => $row['stock']], $sums)), 'unread' => $unread];
    }

    /**
     * The material a cell names by its object number (D-1703: «M-123», or the bare id where no letter is registered) — anywhere
     * in the cell, a note around it; the number itself is written by the one formatter (`ObjectNumber::text`), never here.
     */
    private static function ref(string $cell): ?int
    {
        // Review 10.12.: the mark with its letter anywhere in the cell, or a cell that is the bare id — never the first digits of
        // a description («10k 0805» is no material 10).
        return (preg_match('/(?<![A-Za-z0-9-])[A-Z]-(\d+)(?![0-9])/', $cell, $m) === 1 || preg_match('/^\s*(\d+)\s*$/', $cell, $m) === 1) && (int) $m[1] > 0 ? (int) $m[1] : null;
    }

    /** @return list<string> the cells of a line: CSV with the separator, or split at blanks where the pattern has none */
    private static function split(string $line, string $separator): array
    {
        if ($separator === '') {
            return preg_split('/\s+/u', trim($line)) ?: [];
        }

        return array_map(static fn ($cell): string => (string) $cell, str_getcsv($line, $separator, '"', ''));
    }

    /** Column names of a shop's matched sheet (LCSC BOM export), compared without case, blanks and dots. */
    private const SHEET_NUMBER   = ['lcsc#', 'lcscpartnumber', 'lcscpart#'];
    private const SHEET_QUANTITY = ['orderqty', 'orderquantity'];
    private const SHEET_PRICE    = ['unitprice'];
    private const SHEET_MAKER    = ['mrf#', 'mfr#', 'mfrpartnumber', 'manufacturepartnumber', 'manufacturerpartnumber'];
    private const SHEET_REF      = ['customerpartnumber'];
    private const SHEET_STATUS   = ['matchedstatus'];
    private const SHEET_STOCK    = ['availability'];
    private const SHEET_LABEL    = ['description'];

    /**
     * Stefan 28.12. (card «Jetzt als Ausnahme bauen»): the sheet a shop's BOM tool gives back (LCSC «export_project_….xls») —
     * found by its head row (titles above it are skipped), its columns by name, not by the firm's pattern: the uploaded columns
     * stand left, the shop's match right with the same names, so the last of each name is read. «No Matches» rows (and rows
     * without a shop number) are unread; «Partial Matches» are read with `partial`, since LCSC often matches a THT part by an
     * SMD one of the same size. The price's currency comes from the head («Unit Price(USD)»); `asked` is the uploaded
     * description (the first «Description»), so the row says which position it answers.
     *
     * @param list<list<string>> $rows the sheet's rows ({@see Spreadsheet::rows()})
     * @return array{rows: list<array{number: string, quantity: string, ref: ?int, maker: string, price: ?float, stock: ?int, partial: bool, asked: string}>, unread: list<string>, currency: string, shop: string}|null null when no head row is found
     */
    public static function parseSheet(array $rows): ?array
    {
        $key = static fn (string $cell): string => strtolower((string) preg_replace('/[\s.]+|\(.*\)/u', '', $cell));

        foreach ($rows as $h => $head) {
            $names  = array_map($key, $head);
            $last   = static function (array $wanted) use ($names): ?int {
                $hits = array_keys(array_filter($names, static fn (string $name): bool => in_array($name, $wanted, true)));

                return $hits === [] ? null : (int) end($hits);
            };
            $number = $last(self::SHEET_NUMBER);
            $count  = $last(self::SHEET_QUANTITY);

            if ($number === null || $count === null) {
                continue;
            }

            $priceAt  = $last(self::SHEET_PRICE);
            $currency = $priceAt !== null && preg_match('/\(([A-Za-z]{3})\)/', $head[$priceAt], $m) === 1 ? strtoupper($m[1]) : '';
            $makerAt  = $last(self::SHEET_MAKER);
            $refAt    = $last(self::SHEET_REF);
            $statusAt = $last(self::SHEET_STATUS);
            $stockAt  = $last(self::SHEET_STOCK);
            $labels   = array_keys(array_filter($names, static fn (string $name): bool => in_array($name, self::SHEET_LABEL, true)));
            $labelAt  = $labels === [] ? null : (int) $labels[0];
            $shop     = trim((string) preg_replace('/\s*(#|part.*)$/i', '', $head[$number]));
            $cell     = static fn (array $row, ?int $at): string => $at === null ? '' : self::trimmed((string) ($row[$at] ?? ''));
            $dash     = static fn (string $value): string => $value === '-' ? '' : $value;
            $sums     = [];
            $unread   = [];

            foreach (array_slice($rows, $h + 1) as $row) {
                if (implode('', $row) === '') {
                    continue;
                }

                $nr     = $dash($cell($row, $number));
                $qty    = \Taxmod\Core\Renderer\DecimalText::typed($dash($cell($row, $count)));
                $status = strtolower($cell($row, $statusAt));

                if ($nr === '' || $qty === null || (float) $qty <= 0 || str_starts_with($status, 'no match')) {
                    $what     = $cell($row, $labelAt);
                    $unread[] = $what !== '' ? $what : implode(' · ', array_filter($row, static fn (string $v): bool => $v !== '' && $v !== '-'));
                    continue;
                }

                $k          = SourcePack::key($nr);
                $price      = \Taxmod\Core\Renderer\DecimalText::typed((string) preg_replace('/[^0-9,.\-]/', '', $dash($cell($row, $priceAt))));
                $stock      = (string) preg_replace('/[^0-9]/', '', $dash($cell($row, $stockAt)));
                $sums[$k]   = [
                    'number'   => $sums[$k]['number'] ?? $nr,
                    'quantity' => (float) ($sums[$k]['quantity'] ?? 0) + (float) $qty,
                    'ref'      => $sums[$k]['ref'] ?? self::ref($dash($cell($row, $refAt))),
                    'maker'    => ($sums[$k]['maker'] ?? '') !== '' ? $sums[$k]['maker'] : $dash($cell($row, $makerAt)),
                    'price'    => $sums[$k]['price'] ?? ($price === null ? null : (float) $price),
                    'stock'    => $sums[$k]['stock'] ?? ($stock === '' ? null : (int) $stock),
                    'partial'  => ($sums[$k]['partial'] ?? false) || str_starts_with($status, 'partial'),
                    'asked'    => ($sums[$k]['asked'] ?? '') !== '' ? $sums[$k]['asked'] : $cell($row, $labelAt),
                ];
            }

            return [
                'rows'     => array_values(array_map(static fn (array $row): array => ['quantity' => QuantityParts::text($row['quantity'])] + $row, $sums)),
                'unread'   => $unread,
                'currency' => $currency,
                'shop'     => $shop,
            ];
        }

        return null;
    }

    /** Whether the firm's pattern has a description column, so its shop can match a position by type and value. */
    public static function describes(string $pattern): bool
    {
        return str_contains($pattern, self::LABEL);
    }

    /** Lines of the file; CRLF as spreadsheets and shops expect it. */
    public function text(string $end = "\r\n"): string
    {
        return $this->lines === [] ? '' : implode($end, $this->lines) . $end;
    }

    /** The file name for a draft: the firm's name and the date, safe for every system. */
    public static function fileName(string $firm, string $date, string $suffix = ''): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $firm), '-');

        return ($name === '' ? 'warenkorb' : 'warenkorb-' . strtolower($name)) . ($suffix === '' ? '' : '-' . $suffix) . '-' . preg_replace('/[^0-9]/', '', $date) . '.csv';
    }

    /** The first of «, ; Tab |» the pattern uses outside its placeholders; '' when it uses none (a space then). */
    public static function separator(string $pattern): string
    {
        $rest = str_replace([self::NUMBER, self::QUANTITY, self::LABEL, self::MAKER, self::REF, self::PRICE, self::STOCK], '', $pattern);
        $best = '';
        $at   = PHP_INT_MAX;

        foreach (self::SEPARATORS as $candidate) {
            $pos = strpos($rest, $candidate);

            if ($pos !== false && $pos < $at) {
                [$best, $at] = [$candidate, $pos];
            }
        }

        return $best;
    }

    /** A value quoted CSV-style only where it holds the separator, a quote or a line break. */
    private static function cell(string $value, string $separator): string
    {
        $value = str_replace(["\r", "\n"], ' ', $value);

        if (($separator !== '' && str_contains($value, $separator)) || str_contains($value, '"')) {
            return '"' . str_replace('"', '""', $value) . '"';
        }

        return $value;
    }

    /** Trim incl. protected spaces (Stefan 02.12.). */
    private static function trimmed(string $text): string
    {
        return trim(str_replace("\u{00A0}", ' ', $text));
    }
}
