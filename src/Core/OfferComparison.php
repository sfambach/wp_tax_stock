<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The suppliers' offers for one position side by side (his wish 2026-12-05 «so dass man sich entscheiden kann, wo man
 * bestellt»): each with the quantity it really sells — at least its minimum, in its steps — the unit price and that total in
 * the reference currency, cheapest total first. An offer without a price or without a rate for its currency goes last.
 *
 * The conversion is only shown, never stored; a purchase keeps the price in the supplier's currency (D-064).
 */
final class OfferComparison
{
    /**
     * @param list<array<string, mixed>>       $offers   as the filter `taxmod_supplier_offers` brings them
     * @param int                              $quantity the position's quantity in whole pieces
     * @param \Closure(string): ?float          $rate     how many units of a currency one reference unit buys (ECB quote), null when unknown
     * @return list<array<string, mixed>> the offers, each with `buy` (pieces), `each_ref` and `total_ref` (float or null), sorted
     */
    public static function rank(array $offers, int $quantity, \Closure $rate, string $reference = 'EUR'): array
    {
        $rows = [];

        foreach (array_values(array_filter($offers, 'is_array')) as $i => $offer) {
            $min      = max(1, (int) ($offer['min'] ?? 1));
            $mult     = max(1, (int) ($offer['mult'] ?? 1));
            $buy      = max($min, $quantity);
            $buy      = (int) (ceil($buy / $mult) * $mult);
            $price    = trim((string) ($offer['price'] ?? ''));
            $currency = strtoupper(trim((string) ($offer['currency'] ?? '')));
            $quote    = $currency === '' || $currency === strtoupper($reference) ? 1.0 : $rate($currency);
            $each     = is_numeric($price) && $quote !== null && $quote > 0.0 ? (float) $price / $quote : null;

            $rows[] = $offer + ['buy' => $buy, 'each_ref' => $each, 'total_ref' => $each === null ? null : $each * $buy, '_i' => $i];
        }

        usort($rows, static fn (array $a, array $b): int => [$a['total_ref'] === null, $a['total_ref'] ?? 0.0, (int) (($a['stock'] ?? 0) < $a['buy']), $a['_i']]
            <=> [$b['total_ref'] === null, $b['total_ref'] ?? 0.0, (int) (($b['stock'] ?? 0) < $b['buy']), $b['_i']]);

        return array_map(static function (array $row): array {
            unset($row['_i']);

            return $row;
        }, $rows);
    }
}
