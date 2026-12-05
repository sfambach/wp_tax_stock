<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The positions of a supplier's draft as the file his shop takes for its cart (BOM upload, quick order), built from the
 * firm's own template — a head line and a line pattern with placeholders — so a new supplier needs data, not code.
 * Without a pattern the lines read «Art.-Nr. Menge» as before. A position without article number goes into no line.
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
    public const QUANTITY = '{menge}';
    public const LABEL    = '{bezeichnung}';

    private const DEFAULT_LINE = self::NUMBER . ' ' . self::QUANTITY;
    private const SEPARATORS   = [',', ';', "\t", '|'];

    /**
     * @param list<string> $lines   the head (if any) and one line per position with an article number
     * @param list<string> $missing the labels of the positions left out for want of an article number
     */
    private function __construct(public readonly array $lines, public readonly array $missing)
    {
    }

    /**
     * @param list<array{number: string, quantity: float, label: string}> $rows the positions
     */
    public static function build(string $head, string $pattern, array $rows): self
    {
        // A tab cannot be typed into a text field: «\t» stands for it.
        $pattern   = str_replace('\\t', "\t", self::trimmed($pattern));
        $pattern   = $pattern === '' ? self::DEFAULT_LINE : $pattern;
        $separator = self::separator($pattern);
        $head      = str_replace('\\t', "\t", self::trimmed($head));
        $lines     = $head === '' ? [] : [$head];
        $missing   = [];

        foreach ($rows as $row) {
            $number = self::trimmed($row['number']);

            if ($number === '') {
                $missing[] = self::trimmed($row['label']);
                continue;
            }

            $lines[] = strtr($pattern, [
                self::NUMBER   => self::cell($number, $separator),
                // Shops sell whole units; a fraction asks for the next whole one.
                self::QUANTITY => (string) (int) ceil(max(1.0, $row['quantity']) - 1e-9),
                self::LABEL    => self::cell(self::trimmed($row['label']), $separator),
            ]);
        }

        return new self($lines, $missing);
    }

    /** Lines of the file; CRLF as spreadsheets and shops expect it. */
    public function text(string $end = "\r\n"): string
    {
        return $this->lines === [] ? '' : implode($end, $this->lines) . $end;
    }

    /** The file name for a draft: the firm's name and the date, safe for every system. */
    public static function fileName(string $firm, string $date): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $firm), '-');

        return ($name === '' ? 'warenkorb' : 'warenkorb-' . strtolower($name)) . '-' . preg_replace('/[^0-9]/', '', $date) . '.csv';
    }

    /** The first of «, ; Tab |» the pattern uses outside its placeholders; '' when it uses none (a space then). */
    public static function separator(string $pattern): string
    {
        $rest = str_replace([self::NUMBER, self::QUANTITY, self::LABEL], '', $pattern);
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
