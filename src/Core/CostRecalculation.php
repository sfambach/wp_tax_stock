<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * A completion's frozen price, priced again (D-1425, Stefan 01.12. «Preis neu berechnen»): each part at today's value per
 * piece of the lots its build took, the quantities, the set-up and the work as they were frozen. Nothing is booked; only
 * the prices of the calculation's parts and the value of the lots that completion brought in change.
 *
 * ```mermaid
 * flowchart LR
 *   F["frozen parts: thing × quantity"] --> P["price per part: weighted over the lots taken"]
 *   L["lots the build took, priced today (BuildPrices)"] --> P
 *   P --> C["Calculation: parts + set-up + work = total"]
 *   C --> W["changes: part prices, lot values"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1425
 */
final class CostRecalculation
{
    /**
     * The frozen parts with today's price. A part whose material the build did not take keeps what it had; one of whose
     * lots has no price stays «ohne Preis» — a part of it priced would read as the full price (D-1425: «never 0»).
     *
     * @param list<array{thing: int, lot: int, quantity: float, unit_price: float|null, source: string}> $parts
     * @param array<int, list<array{lot: int, quantity: float, unit_price: float|null, source: string}>> $taken thing → the lots
     *        the build took, priced today ({@see BuildPrices::of()})
     * @return list<array{thing: int, lot: int, quantity: float, unit_price: float|null, source: string}>
     */
    public static function parts(array $parts, array $taken): array
    {
        return array_map(static function (array $part) use ($taken): array {
            $lots = $taken[$part['thing']] ?? [];

            if ($lots === []) {
                return $part;
            }

            $covered = 0.0;
            $amount  = 0.0;
            $source  = BuildPrices::LOT;

            foreach ($lots as $lot) {
                if ($lot['unit_price'] === null || $lot['source'] === BuildPrices::NONE) {
                    return ['unit_price' => null, 'source' => BuildPrices::NONE] + $part;
                }

                $covered += $lot['quantity'];
                $amount  += $lot['quantity'] * $lot['unit_price'];

                if ($lot['source'] === BuildPrices::LAST_PURCHASE) {
                    $source = BuildPrices::LAST_PURCHASE;
                }
            }

            return $covered <= 0.0 ? $part : ['unit_price' => round($amount / $covered, 6), 'source' => $source] + $part;
        }, $parts);
    }

    /**
     * The model changes: each priced part's price and source at its record, and the total as the value per piece of every
     * lot the completion brought in. Key «0» fills the money part a record holds, a new key adds one (taxmod/apply).
     *
     * @param list<array{record: int, price: int}>                                                       $records the parts' records
     *        in the order of `$parts`, with the money part each holds (0: none)
     * @param list<array{thing: int, lot: int, quantity: float, unit_price: float|null, source: string}> $parts
     * @param array<int, int>                                                                            $lotValues lot → its money part (0: none)
     * @return list<array<string, mixed>>
     */
    public static function changes(Structure $s, array $records, array $parts, array $lotValues, float $total): array
    {
        $sources = [
            BuildPrices::LOT           => $s->hasValue('price_source_lot') ? (string) $s->value('price_source_lot') : '',
            BuildPrices::LAST_PURCHASE => $s->hasValue('price_source_last_purchase') ? (string) $s->value('price_source_last_purchase') : '',
        ];
        $changes = [];

        foreach ($parts as $i => $part) {
            $record = $records[$i] ?? null;

            if ($record === null || $part['unit_price'] === null) {
                continue;
            }

            $values = [(string) $s->field('calc_part_price') => self::money($s, $part['unit_price'], $record['price'] > 0)];

            if (($sources[$part['source']] ?? '') !== '') {
                $values[(string) $s->field('calc_part_source')] = $sources[$part['source']];
            }

            $changes[] = ['op' => 'set_values', 'record' => (string) $record['record'], 'values' => $values];
        }

        foreach ($lotValues as $lot => $money) {
            $changes[] = ['op' => 'set_values', 'record' => (string) $lot, 'values' => [(string) $s->field('lot_value') => self::money($s, $total, $money > 0)]];
        }

        return $changes;
    }

    /** @return array<string, array<string, string>> */
    private static function money(Structure $s, float $amount, bool $held): array
    {
        $text = rtrim(rtrim(number_format($amount, 4, '.', ''), '0'), '.');
        $part = [(string) $s->field('money_amount') => $text === '-0' ? '0' : $text];

        if (! $held && $s->hasValue('currency_default')) {
            $part[(string) $s->field('money_unit')] = (string) $s->value('currency_default');
        }

        return [$held ? '0' : 'neu' => $part];
    }
}
