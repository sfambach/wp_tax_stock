<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The suppliers' offers for one position side by side (his wish 2026-12-05 «so dass man sich entscheiden kann, wo man
 * bestellt»): each with the quantity it really sells — at least its minimum, in its steps — the unit price and that total in
 * the reference currency, cheapest total first. An offer without a price or without a rate for its currency goes last.
 *
 * An offer may bring its price breaks raw (`breaks`, list of [from quantity, unit price]); the price is then that of the
 * highest break the quantity really bought reaches, else the lowest break. This is the one place that picks a break
 * (Prüftor G8, 05.12.): the shop modules only read what their API says.
 *
 * The conversion is only shown, never stored; a purchase keeps the price in the supplier's currency (D-064).
 */
final class OfferComparison
{
    /**
     * @param list<array<string, mixed>>       $offers   as the filter `taxmod_supplier_offers` brings them
     * @param int                              $quantity the position's quantity in whole pieces
     * @param \Closure(string): ?float          $rate     how many units of a currency one reference unit buys (ECB quote), null when unknown
     * @return list<array<string, mixed>> the offers, each with `buy` (pieces), `price` (of its break), `each_ref` and `total_ref` (float or null), sorted:
     *         deliverable first, then by total
     */
    public static function rank(array $offers, int $quantity, \Closure $rate, string $reference = 'EUR'): array
    {
        $rows = [];

        foreach (array_values(array_filter($offers, 'is_array')) as $i => $offer) {
            $min      = max(1, (int) ($offer['min'] ?? 1));
            $mult     = max(1, (int) ($offer['mult'] ?? 1));
            $buy      = max($min, $quantity);
            $buy      = (int) (ceil($buy / $mult) * $mult);
            $price    = self::pick((array) ($offer['breaks'] ?? []), $buy) ?? trim((string) ($offer['price'] ?? ''));
            $currency = strtoupper(trim((string) ($offer['currency'] ?? '')));
            $quote    = $currency === '' || $currency === strtoupper($reference) ? 1.0 : $rate($currency);
            $each     = is_numeric($price) && $quote !== null && $quote > 0.0 ? (float) $price / $quote : null;

            $rows[] = ['price' => $price] + $offer + ['buy' => $buy, 'each_ref' => $each, 'total_ref' => $each === null ? null : $each * $buy, '_i' => $i];
        }

        // Lieferbar zuerst (rule «lieferbar zuerst», Earth e2e 16.12.: offers with stock 0 stood on top because only the price
        // counted): an offer known to hold less than is bought goes below every other; an offer without a stock figure counts
        // as deliverable. Within each group: priced before unpriced, cheapest total first, then the order they came in.
        $short = static fn (array $row): int => (int) (isset($row['stock']) && is_numeric($row['stock']) && (float) $row['stock'] < $row['buy']);
        usort($rows, static fn (array $a, array $b): int => [$short($a), $a['total_ref'] === null, $a['total_ref'] ?? 0.0, $a['_i']]
            <=> [$short($b), $b['total_ref'] === null, $b['total_ref'] ?? 0.0, $b['_i']]);

        return array_map(static function (array $row): array {
            unset($row['_i']);

            return $row;
        }, $rows);
    }

    /**
     * Stefan 12.12. «die Prio auf Gehäuse und dann erst auf Preis»: the rows whose description or numbers name the material's
     * Bauform first («DIP-14» finds «PDIP-14», «SOIC-14» also «SO14»), each group in its order; no Bauform, no change.
     *
     * @param list<array<string, mixed>> $ranked
     * @return list<array<string, mixed>>
     */
    public static function formFirst(array $ranked, string $form): array
    {
        $key = static fn (string $text): string => (string) preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($text));
        $own = $key($form);

        if ($own === '') {
            return $ranked;
        }

        $names = [$own];

        if (preg_match('/^SOIC(\d+)$/', $own, $m) === 1) {
            $names[] = 'SO' . $m[1];
        }

        $fits = static function (array $offer) use ($key, $names): bool {
            $text = $key(implode(' ', [(string) ($offer['description'] ?? ''), (string) ($offer['number'] ?? ''), (string) ($offer['maker_number'] ?? '')]));

            foreach ($names as $name) {
                if (str_contains($text, $name)) {
                    return true;
                }
            }

            return false;
        };

        return [...array_values(array_filter($ranked, $fits)), ...array_values(array_filter($ranked, static fn (array $o): bool => ! $fits($o)))];
    }

    /**
     * Stefan 13.12. «nur die 500er sollten priorisiert werden»: the rows naming more of the material's own values first — the
     * parts of its name («Rückstellsicherung (PTC) · 500 mA · 1812»), each a value of a field by the category's naming rule.
     * A quantity matches by its value, whatever prefix the shop writes («500 mA» = «0.5A» = «500mA»); other words match as
     * whole words, ignoring case. Stable: rows with as many matches keep their order (cheapest first).
     *
     * @param list<array<string, mixed>> $ranked
     * @param list<string>               $values the material's values, e.g. its name split at «·»
     * @return list<array<string, mixed>>
     */
    public static function matchFirst(array $ranked, array $values): array
    {
        $wanted = array_values(array_filter(array_map(self::terms(...), $values)));

        if ($wanted === []) {
            return $ranked;
        }

        $score = static function (array $offer) use ($wanted): int {
            $text   = implode(' ', [(string) ($offer['description'] ?? ''), (string) ($offer['number'] ?? ''), (string) ($offer['maker_number'] ?? '')]);
            $have   = self::terms($text);
            $count  = 0;

            foreach ($wanted as $terms) {
                $count += array_diff($terms, $have) === [] ? 1 : 0;
            }

            return $count;
        };
        $scored = array_map(static fn (array $o, int $i): array => [$score($o), $i, $o], $ranked, array_keys($ranked));
        usort($scored, static fn (array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);

        return array_map(static fn (array $row): array => $row[2], $scored);
    }

    /**
     * The words of a text as shops and names may write them: a quantity as «value|unit» in the unit without prefix
     * («500 mA», «0,5A» → «0.5|A»), any other word of letters and digits upper-cased; words with letters outside ASCII are
     * left out (the German category word is no shop's word).
     *
     * @return list<string>
     */
    public static function terms(string $text): array
    {
        $scale = ['p' => 1e-12, 'n' => 1e-9, 'u' => 1e-6, 'µ' => 1e-6, 'μ' => 1e-6, 'm' => 1e-3, '' => 1.0, 'k' => 1e3, 'K' => 1e3, 'M' => 1e6, 'G' => 1e9];
        $out   = [];
        $text  = (string) preg_replace_callback('/(\d+(?:[.,]\d+)?|[.,]\d+)\s*([pnuµμmkKMG]?)(A|V|W|F|H|Hz|Ω|Ohm|ohm)(?![A-Za-z])/u', static function (array $m) use ($scale, &$out): string {
            $unit  = in_array($m[3], ['Ω', 'Ohm', 'ohm'], true) ? 'OHM' : strtoupper($m[3]);
            $out[] = rtrim(rtrim(sprintf('%.9F', (float) \Taxmod\Core\Renderer\DecimalText::typed($m[1]) * $scale[$m[2]]), '0'), '.') . '|' . $unit;

            return ' ';
        }, $text);

        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [] as $word) {
            if ($word !== '' && preg_match('/^[A-Za-z0-9]+$/', $word) === 1) {
                $out[] = strtoupper($word);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Stefan 12.12. «das sind die gleichen … unterschiedliche Mengen, Bezeichnung jeweils gleich»: a shop sells one part in
     * several packagings (cut tape, reel, ammo), each its own article number with its own minimum. Of the ranked rows only the
     * best of each part at each shop stays (the first, rank sorts by total); `variants` counts the others it stands for.
     * A row without maker number is its own part.
     *
     * @param list<array<string, mixed>> $ranked as {@see self::rank()} returns them
     * @return list<array<string, mixed>>
     */
    public static function onePerPart(array $ranked): array
    {
        $out = [];
        $at  = [];

        foreach ($ranked as $i => $row) {
            $maker = SourcePack::key((string) ($row['maker_number'] ?? ''));
            $key   = $maker === '' ? '#' . $i : mb_strtolower(trim((string) ($row['merchant'] ?? ''))) . '|' . mb_strtolower(trim((string) ($row['maker'] ?? ''))) . '|' . $maker;

            if (isset($at[$key])) {
                $out[$at[$key]]['variants'] = (int) ($out[$at[$key]]['variants'] ?? 0) + 1;
                continue;
            }

            $at[$key] = count($out);
            $out[]    = $row;
        }

        return $out;
    }

    /**
     * The unit price of the highest break the quantity reaches, else of the lowest; null without breaks.
     *
     * @param array<mixed> $breaks list of [from quantity, unit price]
     */
    public static function pick(array $breaks, int $quantity): ?string
    {
        $valid = [];

        foreach ($breaks as $break) {
            $break = array_values((array) $break);
            $each  = trim((string) ($break[1] ?? ''));

            if (is_numeric($each)) {
                $valid[] = [max(1, (int) ($break[0] ?? 1)), $each];
            }
        }

        if ($valid === []) {
            return null;
        }

        usort($valid, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $chosen = $valid[0];

        foreach ($valid as $break) {
            if ($break[0] <= $quantity) {
                $chosen = $break;
            }
        }

        return self::decimal($chosen[1]);
    }

    /** A price as a plain decimal string, never in exponent notation, trailing zeros cut to at least two places. */
    private static function decimal(string $price): string
    {
        $text = rtrim(rtrim(number_format((float) $price, 6, '.', ''), '0'), '.');
        $dot  = strpos($text, '.');

        return $dot === false ? $text . '.00' : (strlen($text) - $dot - 1 < 2 ? $text . '0' : $text);
    }
}
