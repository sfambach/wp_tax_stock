<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * A key value as a list shows it («100 nF», «4,7 µF», «THT»), split into number and unit and ordered by size: 1 Ω before
 * 1 kΩ, 100 nF before 4,7 µF (plan 2.0, B13). The prefix of the unit scales the number; what has no leading number is text.
 *
 * @see /mnt/project-files/plan-2.0/abhakliste-2.0.md B13
 */
final class KeyValue
{
    private const PREFIXES = ['p' => 1e-12, 'n' => 1e-9, 'µ' => 1e-6, 'μ' => 1e-6, 'u' => 1e-6, 'm' => 1e-3, 'k' => 1e3, 'K' => 1e3, 'M' => 1e6, 'G' => 1e9, 'T' => 1e12];

    /**
     * The prefixes a reader sees, largest first: a list of pairs, not an array keyed by the factor — PHP turns a float key
     * into an int, so 1e-3 … 1e-12 would all fall on key 0 and every small value would read «p» («100 pF» for 100 nF).
     */
    private const SHOWN = [[1e9, 'G'], [1e6, 'M'], [1e3, 'k'], [1.0, ''], [1e-3, 'm'], [1e-6, 'µ'], [1e-9, 'n'], [1e-12, 'p']];

    /**
     * A size in its base unit with the prefix that reads best: 1.0E-7 → [100.0, 'n'], 4700.0 → [4.7, 'k']; below the smallest
     * prefix it stays at «p», zero stays without one.
     *
     * @return array{0: float, 1: string} the number to show and its prefix
     */
    public static function prefixed(float $base): array
    {
        if ($base === 0.0) {
            return [0.0, ''];
        }

        foreach (self::SHOWN as [$factor, $prefix]) {
            if (abs($base) >= $factor * 0.9995) {
                return [$base / $factor, $prefix];
            }
        }

        return [$base / 1e-12, 'p'];
    }

    /** @return array{number: string, unit: string}|null null where the text does not start with a number */
    public static function split(string $text): ?array
    {
        if (preg_match('/^\s*([+-]?\d+(?:[.,]\d+)?)\s*(.*)$/u', $text, $m) !== 1) {
            return null;
        }

        return ['number' => $m[1], 'unit' => trim($m[2])];
    }

    /** The size the value stands for, in the unit without its prefix; null for a text. */
    public static function size(string $text): ?float
    {
        $parts = self::split($text);

        if ($parts === null) {
            return null;
        }

        $number = (float) (\Taxmod\Core\Renderer\DecimalText::typed($parts['number']) ?? '0');
        $first  = mb_substr($parts['unit'], 0, 1);

        // A prefix only before a unit: «5 m» is five metres, «5 mm» five thousandths of one, «10 k» ten thousand.
        if (isset(self::PREFIXES[$first]) && (mb_strlen($parts['unit']) > 1 || in_array($first, ['k', 'K', 'M', 'G'], true))) {
            $number *= self::PREFIXES[$first];
        }

        return $number;
    }

    /**
     * B13 (2.0, other lists): a text as an order key a list compares as text — a name that starts with a value («100 nF · 0805»,
     * «4,7 µF · 1206», «1 kΩ») by the value's size first, everything else after them by its own words. The size goes in as
     * a fixed-width exponent and mantissa, so 100 nF stands before 4,7 µF and 1 Ω before 1 kΩ in a plain text comparison.
     */
    public static function orderKey(string $text): string
    {
        $size  = self::size($text);
        $words = mb_strtolower(trim($text));

        if ($size === null) {
            return '~' . $words;
        }

        if ($size <= 0.0) {
            return sprintf('%03d%012d', 0, 0) . ' ' . $words;
        }

        $exponent = (int) floor(log10($size));
        $mantissa = (int) round($size / 10 ** $exponent * 1e11);

        return sprintf('%03d%012d', max(0, min(999, $exponent + 100)), $mantissa) . ' ' . $words;
    }

    /**
     * Whether a column of these values orders by size: most of its filled values start with a number.
     *
     * @param list<string> $texts
     */
    public static function numeric(array $texts): bool
    {
        $filled = array_values(array_filter($texts, static fn (string $text): bool => trim($text) !== ''));

        if ($filled === []) {
            return false;
        }

        $numbers = count(array_filter($filled, static fn (string $text): bool => self::split($text) !== null));

        return $numbers * 2 >= count($filled);
    }
}
