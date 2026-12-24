<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Which lot a build takes from its box, or gives back to it (D-1146: «Beim Speichern bucht das Lager den Verbrauch der
 * Differenz … aus dem Gebinde, eine Rücknahme bucht zurück»).
 *
 * Taking: the batch expiring first, then the oldest lot (FEFO/FIFO, as {@see Ledger::lotsToTake()} orders them), at any place of the box or inside it; then,
 * D-1301 with D-1088, from what the order's reservation holds elsewhere, at most its open quantity. What neither covers is
 * refused, never booked in part. Giving back: onto the box, to the lots this order took, the newest
 * first, at most what it took — so the value that comes back is the value that went out.
 *
 * ```mermaid
 * flowchart LR
 *   L["thing × quantity"] -->|"> 0"| T["oldest lots in the box and below"] --> R["lines −quantity at their place"]
 *   L -->|"< 0"| G["lots the order took, newest first"] --> B["lines +quantity at the box"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1146
 */
final class BuildPlan
{
    private const NOTHING = 0.000001;

    /**
     * @param array<int, float>              $lines  thing → pieces: more than 0 taken, less than 0 given back
     * @param list<int>                      $places the box and every place in it
     * @param array<int, array<int, float>>  $taken  thing → lot → pieces this order took so far
     * @param array<int, list<array{lot: int|null, quantity: float}>> $reserved thing → the open positions of the order's reservation
     * @param array<int, float>              $others D-1582: lot → what other subjects' reservations name of it, left in the box
     * @param array<int, true>               $fenced E4 (e2e 11.12.): places in another reserved area (a project's box) — a reserved lot
     *                                               is taken there only when its free places do not cover it
     * @return list<array{lot: int, place: int, quantity: float}> signed: negative is taken
     */
    public static function rows(Ledger $ledger, int $box, array $places, array $lines, array $taken, array $reserved = [], array $others = [], array $fenced = []): array
    {
        $rows = [];

        foreach ($lines as $thing => $quantity) {
            if ($quantity > self::NOTHING) {
                $rows = [...$rows, ...self::take($ledger, $places, $thing, $quantity, $reserved[$thing] ?? [], $others, $fenced)];
            } elseif ($quantity < -self::NOTHING) {
                $rows = [...$rows, ...self::giveBack($box, $thing, -$quantity, $taken[$thing] ?? [])];
            }
        }

        if ($rows === []) {
            throw StockError::nothingToBook();
        }

        return $rows;
    }

    /**
     * What a build order took, net of what came back, from the lines of its Vorgänge in the order they were booked. Pi1541
     * 12.12.: a line coming in counts only against what was taken of its lot — a piece an «Ablängen» for the order put into
     * the box (a Verbrauch naming the order, D-1724) was never taken, and must not cancel its consumption.
     *
     * @param list<array{thing: int, lot: int, quantity: float}> $moves signed: negative is taken
     * @return array<int, array<int, float>> thing → lot → pieces
     */
    public static function taken(array $moves): array
    {
        $out = [];

        foreach ($moves as $move) {
            $out[$move['thing']][$move['lot']] = max(0.0, ($out[$move['thing']][$move['lot']] ?? 0.0) - $move['quantity']);
        }

        return $out;
    }

    /**
     * @param list<int> $places
     * @param list<array{lot: int|null, quantity: float}> $reserved
     * @param array<int, float> $others lot → given to other subjects
     * @param array<int, true>  $fenced places in another reserved area
     * @return list<array{lot: int, place: int, quantity: float}>
     */
    private static function take(Ledger $ledger, array $places, int $thing, float $quantity, array $reserved, array $others, array $fenced = []): array
    {
        $rows = [];
        $left = $quantity;

        foreach ($ledger->lotsToTake($thing) as $lot) {
            foreach ($places as $place) {
                $kept           = min($others[$lot] ?? 0.0, $ledger->restAt($lot, $place));
                $others[$lot]   = ($others[$lot] ?? 0.0) - $kept;
                $there          = $ledger->restAt($lot, $place) - $kept;

                if ($left <= self::NOTHING || $there <= self::NOTHING) {
                    continue;
                }

                $part   = min($there, $left);
                $rows[] = ['lot' => $lot, 'place' => $place, 'quantity' => -$part];
                $left  -= $part;
            }
        }

        $inBox = array_flip($places);

        foreach ($reserved as $position) {
            $open = $position['quantity'];

            foreach ($position['lot'] === null ? $ledger->lotsOf($thing) : [$position['lot']] as $lot) {
                $outside = array_diff_key($ledger->placesOf($lot), $inBox);
                // E4 (e2e 11.12.): a reservation names the lot, not its place — its free places first, another project's box last.
                $outside = array_diff_key($outside, $fenced) + array_intersect_key($outside, $fenced);

                foreach ($outside as $place => $there) {
                    $part = min($there, $left, $open);

                    if ($place === 0 || $part <= self::NOTHING) {
                        continue;
                    }

                    $rows[] = ['lot' => $lot, 'place' => $place, 'quantity' => -$part];
                    $left  -= $part;
                    $open  -= $part;
                }
            }
        }

        return $left > self::NOTHING ? throw StockError::notEnoughForBuild($thing) : $rows;
    }

    /** @param array<int, float> $taken lot → pieces @return list<array{lot: int, place: int, quantity: float}> */
    private static function giveBack(int $box, int $thing, float $quantity, array $taken): array
    {
        krsort($taken);
        $rows = [];
        $left = $quantity;

        foreach ($taken as $lot => $pieces) {
            if ($left <= self::NOTHING || $pieces <= self::NOTHING) {
                continue;
            }

            $part   = min($pieces, $left);
            $rows[] = ['lot' => $lot, 'place' => $box, 'quantity' => $part];
            $left  -= $part;
        }

        return $left > self::NOTHING ? throw StockError::notTakenForBuild($thing) : $rows;
    }
}
