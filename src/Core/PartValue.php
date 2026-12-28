<?php declare(strict_types=1);

namespace TaxmodStock\Core;

use Taxmod\Core\Renderer\DecimalText;

/**
 * The electrical value of a standard part (resistance, capacitance) — read from a material's name and from a shop's
 * description, so a hit of another value is told apart (Stefan 28.12.: for 2,7 Ω Mouser answered «270K OHM»).
 *
 * Only plain text is read: «2,7 Ω», «270K OHM», «4.7 kOhm», «100nF», «0.1 uF». Codes in part numbers are left alone —
 * «270K» means 2.7 Ω at UniRoyal and 270 kΩ at Yageo.
 */
final class PartValue
{
    private const PREFIX = ['p' => 1e-12, 'n' => 1e-9, 'u' => 1e-6, 'µ' => 1e-6, 'μ' => 1e-6, 'm' => 1e-3, '' => 1.0, 'k' => 1e3, 'K' => 1e3, 'M' => 1e6, 'G' => 1e9];

    /** @return ?array{unit: string, value: float} the value a material's name begins with */
    public static function ofLabel(string $label): ?array
    {
        $first = trim(explode('·', $label)[0]);

        return self::all($first)[0] ?? null;
    }

    /**
     * Every value a text names.
     *
     * @return list<array{unit: string, value: float}>
     */
    public static function all(string $text): array
    {
        $out = [];

        preg_match_all('/(?<![\w.,])(\d+(?:[.,]\d+)?)\s*([pnuµμmkKMG]?)\s*(?:Ω|Ohms?\b|OHMS?\b|ohms?\b)/u', $text, $ohm, PREG_SET_ORDER);
        foreach ($ohm as $m) {
            // «m» before Ohm is milli only in lower case; «M» is mega.
            $out[] = ['unit' => 'ohm', 'value' => self::number($m[1]) * self::PREFIX[$m[2]]];
        }

        preg_match_all('/(?<![\w.,])(\d+(?:[.,]\d+)?)\s*([pnuµμm])F\b/u', $text, $farad, PREG_SET_ORDER);
        foreach ($farad as $m) {
            $out[] = ['unit' => 'farad', 'value' => self::number($m[1]) * self::PREFIX[$m[2]]];
        }

        return $out;
    }

    /**
     * The other value a shop's text names for a material, or null when it names the material's value, none of its kind,
     * or the material has no value to compare.
     *
     * @return ?array{unit: string, value: float}
     */
    public static function other(string $label, string $text, string $number = ''): ?array
    {
        $own = self::ofLabel($label);

        if ($own === null) {
            return null;
        }

        $same = array_values(array_filter(self::all($text), static fn (array $v): bool => $v['unit'] === $own['unit']));
        // Stefan 28.12. (TME «1/4W27R» = 27 Ω for 2,7 Ω): the description counts first; without a value there the number's code.
        $same = $same === [] && $own['unit'] === 'ohm' && ($coded = self::ofCode($number)) !== null ? [$coded] : $same;

        foreach ($same as $value) {
            if (abs($value['value'] - $own['value']) <= 0.005 * $own['value']) {
                return null;
            }
        }

        return $same[0] ?? null;
    }

    /**
     * The resistance a part number ends with in the R/K/M code: «CF1/4W-2R7» 2,7 Ω, «1/4W27R» 27 Ω, «1/4W2.7R» 2,7 Ω,
     * «MFR-12FTF52-270K» 270 kΩ, «4K7» 4,7 kΩ.
     *
     * @return ?array{unit: string, value: float}
     */
    public static function ofCode(string $number): ?array
    {
        if (preg_match('/(\d+(?:\.\d+)?)([RrKkM])(\d*)$/', trim($number), $m) !== 1 || (str_contains($m[1], '.') && $m[3] !== '')) {
            return null;
        }

        $value = DecimalText::typed($m[1] . ($m[3] === '' ? '' : '.' . $m[3]));

        return $value === null ? null : ['unit' => 'ohm', 'value' => (float) $value * ['r' => 1.0, 'k' => 1e3, 'm' => 1e6][strtolower($m[2])]];
    }

    /** A value as people write it: «270 kΩ», «2,7 Ω», «100 nF». */
    public static function format(array $value): string
    {
        [$number, $prefix] = self::parts($value);

        return str_replace('.', ',', $number) . ' ' . $prefix . ($value['unit'] === 'ohm' ? 'Ω' : 'F');
    }

    /**
     * @param array{unit: string, value: float} $value
     * @return array{0: string, 1: string} the number with a point and its prefix: 270000 Ω → ['270', 'k']
     */
    private static function parts(array $value): array
    {
        $steps = $value['unit'] === 'ohm' ? ['G' => 1e9, 'M' => 1e6, 'k' => 1e3, '' => 1.0, 'm' => 1e-3] : ['m' => 1e-3, 'µ' => 1e-6, 'n' => 1e-9, 'p' => 1e-12];

        foreach ($steps as $prefix => $factor) {
            if (abs($value['value']) >= $factor * 0.999) {
                return [(string) round($value['value'] / $factor, 3), (string) $prefix];
            }
        }

        return [(string) round($value['value'] / 1e-12, 3), 'p'];
    }

    /**
     * What shops are asked for a standard part by its value (Stefan 28.12. «2.7 erwartet»): the value with a point and the
     * unit as a word, the tolerance if named — «2.7 Ohm», «10k Ohm 1%», «100n F». Null for other materials.
     */
    public static function query(string $label): ?string
    {
        $own = self::ofLabel($label);

        if ($own === null) {
            return null;
        }

        [$number, $prefix] = self::parts($own);
        $text = $own['unit'] === 'ohm' ? $number . $prefix . ' Ohm' : $number . str_replace('µ', 'u', $prefix) . 'F';

        return preg_match('/±\s*(\d+(?:[.,]\d+)?)\s*%/u', $label, $m) === 1 ? $text . ' ' . (DecimalText::typed($m[1]) ?? $m[1]) . '%' : $text;
    }

    /**
     * The searches for a standard part by its value: for a resistor the code with the unit letter in place of the point
     * («2R7», «4K7» — Stefan 28.12.: found at Mouser, Farnell and TME) and in words for marketplaces («2.7 ohm resistor»,
     * AliExpress); for a capacitor its value and in words. Empty for other materials.
     *
     * @return list<string>
     */
    public static function queries(string $label): array
    {
        $own  = self::ofLabel($label);
        $text = self::query($label);

        if ($own === null || $text === null) {
            return [];
        }

        // Stefan 28.12. «bei ali scheint das nicht zu klappen»: marketplaces search words, not codes — the value with what it is.
        $word = preg_replace('/ \d+(?:\.\d+)?%$/', '', $text) . ($own['unit'] === 'ohm' ? ' resistor' : ' capacitor');

        // Stefan 28.12. «nicht bei jeder änderung neu abgerufen»: as few searches as needed — the code reaches Mouser, Farnell and TME.
        return array_values(array_unique($own['unit'] === 'ohm' ? [self::code($own['value']), strtolower($word)] : [preg_replace('/ \d+(?:\.\d+)?%$/', '', $text), $word]));
    }

    /** A resistance as the code shops print: 2.7 → «2R7», 470 → «470R», 4700 → «4K7», 10000 → «10K», 1e6 → «1M». */
    public static function code(float $ohm): string
    {
        foreach (['M' => 1e6, 'K' => 1e3, 'R' => 1.0] as $letter => $factor) {
            if ($ohm >= $factor * 0.999 || $letter === 'R') {
                $parts = explode('.', rtrim(rtrim(number_format($ohm / $factor, 3, '.', ''), '0'), '.'));

                return $parts[0] . $letter . ($parts[1] ?? '');
            }
        }

        return '';
    }

    private static function number(string $text): float
    {
        return (float) (DecimalText::typed($text) ?? 0);
    }
}
