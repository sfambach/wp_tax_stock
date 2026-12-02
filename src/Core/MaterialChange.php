<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * D-NEU-FM «Falsches Material»: lots booked to the wrong material move to the right one — the lot, its purchase and the
 * purchase's other lots of the same material, in one write. The Vorgänge name the lot, not the material, so they follow.
 * Nothing is booked; the way back is the same step to the old material (D-1611), the act is undoable (D-1410).
 *
 * ```mermaid
 * flowchart LR
 *   P["Posten (Material A)"] --> K["Kauf (Material A)"]
 *   K --> Q["weitere Posten des Kaufs (Material A)"]
 *   P & K & Q -->|"ein Akt"| B["Material B"]
 * ```
 */
final class MaterialChange
{
    /**
     * The changes that put `$lots` (and what belongs to them) on `$to`. Refused whole, naming the lot, when a lot is unknown,
     * already of `$to`, built by an order (its material is the order's) or named by an open reservation (it belongs to that).
     *
     * @param list<int>          $lots     the lots chosen
     * @param array<int, int>    $produced lot → build order that brought it in
     * @param array<int, float>  $bound    lot → quantity open reservations name
     * @return list<array<string, mixed>>
     */
    public static function changes(Structure $s, array $lots, int $to, Table $lotTable, Table $purchases, array $produced, array $bound): array
    {
        $lots = array_values(array_unique(array_filter($lots, static fn (int $lot): bool => $lot > 0)));

        if ($lots === [] || $to <= 0) {
            throw StockError::nothingToBook();
        }

        $thingOf    = static fn (int $lot): int => (int) ($lotTable->first($lot, $s->field('lot_thing')) ?? 0);
        $purchaseOf = static fn (int $lot): int => (int) ($lotTable->first($lot, $s->field('lot_purchase')) ?? 0);
        $byPurchase = [];

        foreach ($lotTable->ids() as $lot) {
            if ($purchaseOf($lot) > 0) {
                $byPurchase[$purchaseOf($lot)][] = $lot;
            }
        }

        $moving = [];
        $bought = [];

        foreach ($lots as $lot) {
            if (! $lotTable->has($lot)) {
                throw StockError::unknownLot($lot);
            }

            $from = $thingOf($lot);

            if ($from === $to) {
                throw StockError::sameMaterial($lot);
            }

            $moving[$lot] = true;
            $purchase     = $purchaseOf($lot);

            if ($purchase <= 0) {
                continue;
            }

            // A purchase is one material: its other lots of the old material go with it, or purchase and lots would disagree.
            foreach ($byPurchase[$purchase] ?? [] as $sibling) {
                if ($thingOf($sibling) === $from) {
                    $moving[$sibling] = true;
                }
            }

            if ((int) ($purchases->first($purchase, $s->field('purchase_model')) ?? 0) === $from) {
                $bought[$purchase] = true;
            }
        }

        ksort($moving);
        ksort($bought);

        foreach (array_keys($moving) as $lot) {
            if (isset($produced[$lot])) {
                throw StockError::materialOfBuild($lot);
            }

            if (($bound[$lot] ?? 0.0) > 0.0) {
                throw StockError::materialReserved($lot);
            }
        }

        $set = static fn (int $record, string $field): array => ['op' => 'set_values', 'record' => $record, 'values' => [(string) $s->field($field) => (string) $to]];

        return [
            ...array_map(static fn (int $lot): array => $set($lot, 'lot_thing'), array_keys($moving)),
            ...array_map(static fn (int $purchase): array => $set($purchase, 'purchase_model'), array_keys($bought)),
        ];
    }
}
