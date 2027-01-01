<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stefan 01.01.2027 («die Daten … wie beim Kondensator … Toleranzen, Volt»): the values a shop's text names, read by the unit
 * catalogue's own symbols — «Capacitor: ceramic; MLCC; 47nF; 50V; X7R; ±10%; 1206» gives 47 n F, 50 V and 10 %. Only what
 * stands with a known unit symbol counts; nothing is guessed from bare numbers.
 */
final class TextValues
{
    /**
     * @param array<string, int> $units     unit symbol → unit node
     * @param array<string, int> $prefixes  prefix symbol → prefix node
     * @param list<string>       $prefixable the unit symbols that take a prefix
     * @return list<array{amount: string, prefix: int, unit: int, text: string}>
     */
    public static function of(string $text, array $units, array $prefixes, array $prefixable): array
    {
        if ($units === []) {
            return [];
        }

        // Longest symbols first, so «mA» is not read as «m» + «A» where «mA» is no unit but «A» is — and «Hz» before «H».
        $unitSymbols   = array_keys($units);
        $prefixSymbols = array_keys($prefixes);
        usort($unitSymbols, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        usort($prefixSymbols, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $quote   = static fn (array $list): string => implode('|', array_map(static fn (string $x): string => preg_quote($x, '/'), $list));
        $pattern = '/(?<![\p{L}\p{N}.,])[±]?\s*(\d+(?:[.,]\d+)?)\s*(' . ($prefixSymbols === [] ? '(?!)' : $quote($prefixSymbols)) . ')?(' . $quote($unitSymbols) . ')(?![\p{L}\p{N}])/u';
        $out     = [];
        $seen    = [];

        preg_match_all($pattern, $text, $found, PREG_SET_ORDER);

        foreach ($found as $m) {
            $prefix = (string) ($m[2] ?? '');
            $unit   = (string) $m[3];

            // A prefix only before a unit that takes one; «m» before «%» is no milli.
            if ($prefix !== '' && ! in_array($unit, $prefixable, true)) {
                continue;
            }

            $key = $m[1] . '|' . $prefix . '|' . $unit;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $out[]      = ['amount' => str_replace('.', ',', $m[1]), 'prefix' => $prefix === '' ? 0 : (int) $prefixes[$prefix], 'unit' => (int) $units[$unit], 'text' => trim($m[0])];
        }

        return $out;
    }

    /**
     * Prüftor r124 («Typ aus der Herstellernummer»): whether a name part of this name takes a shop's maker number — a part named
     * type or part number, also behind a word of its own («__pa Typ»).
     */
    public static function takesMakerNumber(string $name): bool
    {
        return preg_match('/(^|[\s_])(typ|type|teilenummer|herstellernummer|herstellerteilenummer|part number|maker number)$/iu', trim($name)) === 1;
    }
}
