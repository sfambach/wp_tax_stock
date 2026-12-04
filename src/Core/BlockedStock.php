<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * How much of each thing is blocked (D-1342) and not yet counted as held — the third part of «Verfügbar = physisch −
 * reserviert − gesperrt» (Idealbild, W1-07).
 *
 * A blocked lot cannot be reserved or moved (D-1342), yet it may have come in on a reserved area (D-1082) or a
 * Warenausgang place (D-1528), whose stock {@see \TaxmodStock\WordPress\StockService::reservedByThing()} already counts;
 * that part stays out here so no piece is taken off twice.
 *
 * @see docs/NewConcept/90-decision-log.md D-1342 (wp-taxonomy-modeler)
 */
final class BlockedStock
{
    /**
     * @param array<int, array<int, float>> $stockByPlace lot → place → quantity
     * @param list<int>                     $blocked      the blocked lots
     * @param array<int, float>             $bound        lot → quantity a reservation names
     * @param \Closure(int): bool           $isHeld       whether a place's stock already counts as reserved or provided
     * @param \Closure(int): ?int           $thingOf      lot → thing
     * @return array<int, float> thing → quantity
     */
    public static function byThing(array $stockByPlace, array $blocked, array $bound, \Closure $isHeld, \Closure $thingOf): array
    {
        $out = [];

        foreach (array_unique($blocked) as $lot) {
            $free = 0.0;

            foreach ($stockByPlace[$lot] ?? [] as $place => $quantity) {
                $free += $isHeld((int) $place) ? 0.0 : $quantity;
            }

            $free -= min($free, $bound[$lot] ?? 0.0);
            $thing = $thingOf($lot);

            if ($free > 0.0 && $thing !== null) {
                $out[$thing] = ($out[$thing] ?? 0.0) + $free;
            }
        }

        return $out;
    }
}
