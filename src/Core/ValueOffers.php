<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stefan 30.12. («warum sucht er das nicht im Hintergrund … günstigster 100-Stück-Preis bei Widerständen»): a resistor whose
 * own numbers a shop does not carry gets the shop's cheapest part of the same value — the same or a higher power, the same
 * Bauform; a looser tolerance fits too and is named (Stefan 30.12. «5 % ist okay»). Only resistors (Koordinator 30.12.: Stefan 28.12. «Herstellernummern nachtragen
 * statt Wertesuche» stays for everything else). Such a hit is a proposal in the shop's column, never a «Bezugsquelle»:
 * assigning stays his click in 🔍. What the material or the shop does not say is named in `open`, never assumed.
 */
final class ValueOffers
{
    public const OPEN_TOLERANCE = 'tolerance';
    public const OPEN_POWER     = 'power';
    public const OPEN_FORM      = 'form';
    /** Stefan 30.12. «5 % ist okay»: a looser tolerance than the material's still fits, marked. */
    public const LOOSER         = 'looser';

    /** Bauformen of axial resistors with wires: a shop writes «THT» or «axial» instead. */
    private const AXIAL = ['0204', '0207', '0309', '0411', '0414', '0617'];

    /** The one search for a resistor by its value («15K», «2R7»); null for any other material. */
    public static function query(string $label): ?string
    {
        $own = PartValue::ofLabel($label);

        return $own === null || $own['unit'] !== 'ohm' ? null : PartValue::code($own['value']);
    }

    /**
     * The best fitting offer of `$merchant` for the resistor `$label`: delivered in the quantity bought first, then the cheapest
     * total for what is really bought (minimum, steps), as {@see ApiOffers::best()}.
     *
     * @param list<array<string, mixed>> $offers as the filter `taxmod_supplier_offers` brings them
     * @param string                     $form   the material's Bauform («0207», «THT allgemein», «0805»), '' unknown
     * @param \Closure(string): ?float   $rate
     * @return array<string, mixed>|null the row of {@see ApiOffers::row()} with `value` true and `open` (what could not be compared)
     */
    public static function best(array $offers, string $merchant, string $label, string $form, int $quantity, \Closure $rate): ?array
    {
        if (self::query($label) === null) {
            return null;
        }

        $fit  = [];

        foreach ($offers as $offer) {
            if (! is_array($offer) || ! isset($offer['breaks']) || ! ApiOffers::sameShop($merchant, (string) ($offer['merchant'] ?? ''))) {
                continue;
            }

            $open = self::fits($label, $form, $offer);

            if ($open !== null) {
                $fit[] = $offer + ['open' => $open];
            }
        }

        $row = ApiOffers::pickBest($fit, $quantity, $rate);

        return $row === null ? null : $row + ['value' => true, 'open' => $row['open'] ?? []];
    }

    /**
     * Whether an offer is the same resistor: null when not, else what could not be compared.
     *
     * @param array<string, mixed> $offer
     * @return list<string>|null
     */
    public static function fits(string $label, string $form, array $offer): ?array
    {
        $own  = PartValue::ofLabel($label);
        $text = trim((string) ($offer['description'] ?? ''));

        if ($own === null || $own['unit'] !== 'ohm' || ! self::sameValue($own['value'], $text, $offer)) {
            return null;
        }

        $open = [];

        // Stefan 30.12. («Ja, 5 % ist okay» for 10 kΩ ±1 %): a looser tolerance fits too, named in `open`.
        $want = self::tolerance($label);
        $have = self::tolerance($text);

        if ($want !== null && $have !== null && $have > $want + 1e-9) {
            $open[] = self::LOOSER;
        }

        if ($want === null || $have === null) {
            $open[] = self::OPEN_TOLERANCE;
        }

        // Koordinator 30.12.: 0207 comes with 0,25 W up to 0,6 W — the same or more.
        $want = self::power($label);
        $have = self::power($text);

        if ($want !== null && $have !== null && $have < $want - 1e-9) {
            return null;
        }

        if ($want === null || $have === null) {
            $open[] = self::OPEN_POWER;
        }

        // Without a Bauform at the material, the one its name says («15 kΩ · 0207»).
        $shape = self::form(trim($form) !== '' ? $form : implode(' ', array_slice(explode('·', $label), 1)), $text . ' ' . (string) ($offer['number'] ?? '') . ' ' . (string) ($offer['maker_number'] ?? ''));

        if ($shape === false) {
            return null;
        }

        if ($shape === null) {
            $open[] = self::OPEN_FORM;
        }

        return $open;
    }

    /** The tolerance a text names in percent («±1 %», «1%»), null when none. */
    public static function tolerance(string $text): ?float
    {
        // Found in the shop's free text here; the number read by the one quantity reader (Design-Nachtcheck 31.12.).
        return preg_match('/±\s*(\d+(?:[.,]\d+)?)\s*%/u', $text, $m) === 1 || preg_match('/(?<![\w.,])(\d+(?:[.,]\d+)?)\s*%/u', $text, $m) === 1
            ? KeyValue::size($m[1] . ' %') : null;
    }

    /** The power a text names in watt («0,6 W», «0.25W», «1/4W», «250 mW»), null when none. */
    public static function power(string $text): ?float
    {
        if (preg_match('/(?<![\w.,\/])(\d+)\s*\/\s*(\d+)\s*W\b/u', $text, $m) === 1 && (int) $m[2] > 0) {
            return (int) $m[1] / (int) $m[2];
        }

        if (preg_match('/(?<![\w.,])(\d+(?:[.,]\d+)?)\s*(m?)W\b/u', $text, $m) === 1) {
            // «250 mW»: number and prefix read by the one quantity reader, as a list reads «100 nF».
            return KeyValue::size($m[1] . ' ' . $m[2] . 'W');
        }

        return null;
    }

    /**
     * Whether the shop's text names the material's Bauform: true, false for another one, null when it cannot be told.
     */
    private static function form(string $form, string $text): ?bool
    {
        $form = mb_strtoupper(trim($form));
        $text = mb_strtoupper($text);

        if ($form === '') {
            return null;
        }

        $smd   = preg_match('/\b(SMD|SMT)\b/', $text) === 1;
        $axial = preg_match('/\b(THT|AXIAL|AXIAL-LEADED|THROUGH HOLE)\b/', $text) === 1;

        foreach (self::AXIAL as $code) {
            if (str_contains($form, $code)) {
                return $smd ? false : ($axial || str_contains($text, $code) ? true : null);
            }
        }

        if (str_contains($form, 'THT')) {
            return $smd ? false : ($axial ? true : null);
        }

        if (preg_match('/\b(0201|0402|0603|0805|1206|1210|2010|2512)\b/', $form, $m) === 1) {
            return str_contains($text, $m[1]) ? true : ($axial ? false : null);
        }

        return null;
    }

    /** @param array<string, mixed> $offer */
    private static function sameValue(float $ohm, string $text, array $offer): bool
    {
        $named = array_values(array_filter(PartValue::all($text), static fn (array $v): bool => $v['unit'] === 'ohm'));

        if ($named === []) {
            $named = array_values(array_filter([PartValue::ofCode((string) ($offer['maker_number'] ?? '')), PartValue::ofCode((string) ($offer['number'] ?? ''))]));
        }

        foreach ($named as $value) {
            if (abs($value['value'] - $ohm) <= 0.005 * $ohm) {
                return true;
            }
        }

        return false;
    }
}
