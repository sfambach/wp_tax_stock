<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * A completion's frozen price, priced again (D-1609, Stefan 01.12. «Preis neu berechnen»): each part at today's value per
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
     * D-1609 (Prüftor 01.12.: «nicht raten — gleicher Bezug UND gleicher Tag/Akt; bei 0 oder >1 Kandidaten Fehler»): the build
     * a receipt's calculation was priced from. The production books a build and its receipt one after the other; the
     * candidates are the order's Vorgänge «Verbrauch» of the receipt's day booked after the order's previous receipt and
     * before this one that take more than they give back (a cut for the order brings pieces in).
     *
     * @param list<array{deal: int, receipt: bool, date: string, rows: list<array{lot: int, place: int, quantity: float}>}> $ofOrder the
     *        order's receipts and consumptions
     * @return list<array{lot: int, place: int, quantity: float}> the build's lines, signed: negative is taken
     */
    public static function buildOf(array $ofOrder, int $receipt, string $date, int $lot): array
    {
        $since = max([0, ...array_map(static fn (array $d): int => $d['deal'], array_filter($ofOrder, static fn (array $d): bool => $d['receipt'] && $d['deal'] < $receipt))]);
        $found = array_values(array_filter($ofOrder, static fn (array $d): bool => ! $d['receipt'] && $d['deal'] > $since && $d['deal'] < $receipt && $d['date'] === $date
            && array_sum(array_column($d['rows'], 'quantity')) < 0.0));

        return match (count($found)) {
            0       => throw StockError::noBuildFound($lot),
            1       => $found[0]['rows'],
            default => throw StockError::buildAmbiguous($lot),
        };
    }

    /**
     * D-1652 «Nachbestücken»: the refills of a board's order booked after its completion, for the parts-list positions of
     * its revision — each shared out over the boards of this material that had arrived before it, as the refill was booked
     * for them (count × finished boards).
     *
     * @param list<array{deal: int, receipt: bool, refill: list<array{lot: int, place: int, quantity: float, position: int}>, arrived: list<array{lot: int, place: int, quantity: float}>}> $ofOrder
     * @param list<int> $positions the parts-list positions of the board's revision
     * @param callable(int): int $thingOf lot → its material
     * @return array{taken: list<array{lot: int, place: int, quantity: float}>, per_board: array<int, float>} the refills' lines (signed,
     *         negative is taken) and material → pieces per board
     */
    public static function refillsOf(array $ofOrder, int $receipt, array $positions, callable $thingOf, int $material): array
    {
        $taken    = [];
        $perBoard = [];

        foreach ($ofOrder as $deal) {
            $rows = array_values(array_filter($deal['refill'] ?? [], static fn (array $r): bool => in_array($r['position'], $positions, true)));

            if ($deal['receipt'] || $deal['deal'] <= $receipt || $rows === []) {
                continue;
            }

            $boards = 0.0;

            foreach ($ofOrder as $earlier) {
                if ($earlier['receipt'] && $earlier['deal'] < $deal['deal']) {
                    foreach ($earlier['arrived'] ?? [] as $row) {
                        $boards += $thingOf($row['lot']) === $material ? $row['quantity'] : 0.0;
                    }
                }
            }

            if ($boards <= 0.0) {
                continue;
            }

            foreach ($rows as $row) {
                $thing            = $thingOf($row['lot']);
                $perBoard[$thing] = ($perBoard[$thing] ?? 0.0) - $row['quantity'] / $boards;
                $taken[]          = ['lot' => $row['lot'], 'place' => $row['place'], 'quantity' => $row['quantity']];
            }
        }

        return ['taken' => $taken, 'per_board' => array_filter($perBoard, static fn (float $q): bool => $q > 1e-9)];
    }

    /**
     * D-1652: what the frozen price lacks of the refills — per material, the pieces per board refilled less what the frozen
     * parts hold beyond the build's own. Nothing missing: the refills are priced already.
     *
     * @param list<array{thing: int, quantity: float}> $frozen
     * @param array<int, float> $build    material → pieces per board the build itself took
     * @param array<int, float> $refilled material → pieces per board refilled ({@see refillsOf()})
     * @return array<int, float> material → pieces per board still to price
     */
    public static function refillMissing(array $frozen, array $build, array $refilled): array
    {
        $held = [];

        foreach ($frozen as $part) {
            $held[$part['thing']] = ($held[$part['thing']] ?? 0.0) + $part['quantity'];
        }

        $out = [];

        foreach ($refilled as $thing => $quantity) {
            $missing = $quantity - (($held[$thing] ?? 0.0) - ($build[$thing] ?? 0.0));

            if ($missing > 1e-6) {
                $out[$thing] = round($missing, 6);
            }
        }

        return $out;
    }

    /**
     * D-1652: the refilled parts a recalculation adds to the calculation — new part records with quantity, lot and price.
     *
     * @param list<array{thing: int, lot: int, quantity: float, unit_price: float|null, source: string}> $parts
     * @return list<array<string, mixed>>
     */
    public static function addedParts(Structure $s, int $calc, array $parts): array
    {
        if ($parts === []) {
            return [];
        }

        $sources = [
            BuildPrices::LOT           => $s->hasValue('price_source_lot') ? (string) $s->value('price_source_lot') : '',
            BuildPrices::LAST_PURCHASE => $s->hasValue('price_source_last_purchase') ? (string) $s->value('price_source_last_purchase') : '',
        ];
        $rows    = [];

        foreach ($parts as $i => $part) {
            $row = [
                (string) $s->field('calc_part_thing')    => (string) $part['thing'],
                (string) $s->field('calc_part_quantity') => rtrim(rtrim(number_format($part['quantity'], 6, '.', ''), '0'), '.'),
            ];

            if ($part['lot'] > 0) {
                $row[(string) $s->field('calc_part_lot')] = (string) $part['lot'];
            }

            if ($part['unit_price'] !== null) {
                $row[(string) $s->field('calc_part_price')] = self::money($s, $part['unit_price'], false);
            }

            if (($sources[$part['source']] ?? '') !== '') {
                $row[(string) $s->field('calc_part_source')] = $sources[$part['source']];
            }

            // A non-numeric key adds a new part (taxmod/apply, set_values).
            $rows['nach' . $i] = $row;
        }

        return [['op' => 'set_values', 'record' => (string) $calc, 'values' => [(string) $s->field('calc_parts') => $rows]]];
    }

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
                    return array_replace($part, ['unit_price' => null, 'source' => BuildPrices::NONE]);
                }

                $covered += $lot['quantity'];
                $amount  += $lot['quantity'] * $lot['unit_price'];

                if ($lot['source'] === BuildPrices::LAST_PURCHASE) {
                    $source = BuildPrices::LAST_PURCHASE;
                }
            }

            return $covered <= 0.0 ? $part : array_replace($part, ['unit_price' => round($amount / $covered, 6), 'source' => $source]);
        }, $parts);
    }

    /**
     * D-1645 (extends D-1609 by the marker of D-1627): a complete frozen price is «veraltet» once a part it priced would take
     * another price today — the value per piece of a lot its build took changed since the completion. A part without price
     * on either side does not count: an incomplete price is offered again anyway, and a price lost today stays as it was.
     * Prices are kept to four places, so a difference below half the last place is the same price.
     *
     * @param list<array{thing: int, lot: int, quantity: float, unit_price: float|null, source: string}> $frozen
     * @param list<array{thing: int, lot: int, quantity: float, unit_price: float|null, source: string}> $today {@see parts()}
     */
    public static function outdated(array $frozen, array $today): bool
    {
        foreach ($frozen as $i => $part) {
            $now = $today[$i]['unit_price'] ?? null;

            if ($part['unit_price'] !== null && $now !== null && abs($now - $part['unit_price']) >= 0.00005) {
                return true;
            }
        }

        return false;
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
            $changes[] = ['op' => 'set_values', 'record' => (string) $lot, 'values' => [(string) $s->lotValueInput() => self::money($s, $total, $money > 0)]];
        }

        return $changes;
    }

    /**
     * Stefan 30.12.2026 «löschen oder reduzieren wenn der preis zu hoch ist»: the staging and the work time at the calculation set
     * anew, in seconds like the test time; a time not given (null) stays. `$workHeld`: the calculation holds a work time already.
     *
     * @param array{calc: int} $records
     * @return list<array<string, mixed>>
     */
    public static function timeChanges(Structure $s, array $records, ?float $setupSeconds, ?float $workSeconds, bool $workHeld): array
    {
        $unit   = $s->hasValue('unit_second') ? (string) $s->value('unit_second') : null;
        $values = ($setupSeconds === null ? [] : [(string) $s->field('calc_setup_hours') => self::money($s, $setupSeconds, true, $unit)])
            + ($workSeconds === null ? [] : [(string) $s->field('calc_minutes') => self::money($s, $workSeconds, $workHeld, $unit)]);

        return $values === [] ? [] : [['op' => 'set_values', 'record' => (string) $records['calc'], 'values' => $values]];
    }

    /**
     * D-1624: the test time at the calculation — set (key «0» fills the part it holds), or cleared again (D-1611), in
     * seconds like the other times; nothing when `$test` is null.
     *
     * @param array{calc: int, test: int} $records the calculation and the money part of its test time (0: none)
     * @return list<array<string, mixed>>
     */
    public static function testChanges(Structure $s, array $records, ?TestTime $test): array
    {
        if ($test === null) {
            return [];
        }

        if (! $s->hasField('calc_test_minutes')) {
            throw StockError::notConfigured('fields.calc_test_minutes');
        }

        if ($test->seconds === null) {
            return $records['test'] > 0 ? [['op' => 'remove_record', 'record' => (string) $records['test']]] : [];
        }

        $unit = $s->hasValue('unit_second') ? (string) $s->value('unit_second') : null;

        return [['op' => 'set_values', 'record' => (string) $records['calc'], 'values' => [(string) $s->field('calc_test_minutes') => self::money($s, $test->seconds, $records['test'] > 0, $unit)]]];
    }

    /** @return array<string, array<string, string>> */
    private static function money(Structure $s, float $amount, bool $held, ?string $unit = null): array
    {
        $text = rtrim(rtrim(number_format($amount, 4, '.', ''), '0'), '.');
        $part = [(string) $s->field('money_amount') => $text === '-0' ? '0' : $text];
        $unit ??= $s->hasValue('currency_default') ? (string) $s->value('currency_default') : null;

        if (! $held && $unit !== null) {
            $part[(string) $s->field('money_unit')] = $unit;
        }

        return [$held ? '0' : 'neu' => $part];
    }
}
