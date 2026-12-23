<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stage 1.2 step 1 (Stefan 23.12. «Ja, schrittweise»): the place stock as stored rows — material × place × lot × quantity.
 *
 * The bookings stay the truth (D-956): a row is what the {@see Ledger} computes for its lot at its place, written along with every
 * booking and compared every night. Pure: it turns a book into rows, compares stored rows with them and says what to write.
 *
 * ```mermaid
 * flowchart LR
 *   B["Vorgänge Pos"] -->|Ledger| C["computed: lot × place → quantity"]
 *   S["stored Platzbestand"] --> D{"same?"}
 *   C --> D
 *   D -->|no, after a booking| W["write the difference (same act)"]
 *   D -->|no, at night| F["finding «place stock differs», never corrected silently"]
 * ```
 */
final class PlaceStock
{
    /** Below this a quantity counts as nothing — as in the book. */
    private const NOTHING = 0.0000001;

    /**
     * What the book says for these lots: one row per lot and place where something other than nothing lies (below nothing too,
     * so a wrong booking stays in sight).
     *
     * @param list<int> $lots
     * @return array<string, array{lot: int, place: int, thing: int, quantity: float}> key «lot:place»
     */
    public static function computed(Ledger $ledger, array $lots): array
    {
        $out = [];

        foreach ($lots as $lot) {
            $thing = $ledger->thingOf($lot) ?? 0;

            foreach ($ledger->placesOf($lot) as $place => $quantity) {
                $out[$lot . ':' . $place] = ['lot' => $lot, 'place' => (int) $place, 'thing' => $thing, 'quantity' => (float) $quantity];
            }
        }

        return $out;
    }

    /**
     * The stored rows of a table of the node «Platzbestand».
     *
     * @return array<string, array{row: int, lot: int, place: int, thing: int, quantity: float}> key «lot:place»; a second row of
     *         the same key is kept under «lot:place#row» so it is found as a double
     */
    public static function stored(Structure $s, Table $rows): array
    {
        $out = [];

        foreach ($rows->ids() as $row) {
            $lot   = (int) $rows->first($row, $s->field('place_stock_lot'));
            $place = (int) $rows->first($row, $s->field('place_stock_location'));
            $key   = $lot . ':' . $place;
            $key   = isset($out[$key]) ? $key . '#' . $row : $key;

            $out[$key] = [
                'row'      => $row,
                'lot'      => $lot,
                'place'    => $place,
                'thing'    => (int) $rows->first($row, $s->field('place_stock_thing')),
                'quantity' => (float) $rows->first($row, $s->field('place_stock_quantity')),
            ];
        }

        return $out;
    }

    /**
     * Where stored and computed differ: a row missing, a row too many (or twice), a quantity or material that differs.
     *
     * @param array<string, array{lot: int, place: int, thing: int, quantity: float}>            $computed
     * @param array<string, array{row: int, lot: int, place: int, thing: int, quantity: float}> $stored
     * @return list<array{kind: string, lot: int, place: int, thing: int, row: int, stored: float, computed: float}>
     *         kind: missing · extra · quantity
     */
    public static function differences(array $computed, array $stored): array
    {
        $out = [];

        foreach ($computed as $key => $want) {
            $have = $stored[$key] ?? null;

            if ($have === null) {
                $out[] = ['kind' => 'missing', 'lot' => $want['lot'], 'place' => $want['place'], 'thing' => $want['thing'], 'row' => 0, 'stored' => 0.0, 'computed' => $want['quantity']];
            } elseif (abs($have['quantity'] - $want['quantity']) > self::NOTHING || $have['thing'] !== $want['thing']) {
                $out[] = ['kind' => 'quantity', 'lot' => $want['lot'], 'place' => $want['place'], 'thing' => $want['thing'], 'row' => $have['row'], 'stored' => $have['quantity'], 'computed' => $want['quantity']];
            }
        }

        foreach ($stored as $key => $have) {
            if (! isset($computed[$key])) {
                $out[] = ['kind' => 'extra', 'lot' => $have['lot'], 'place' => $have['place'], 'thing' => $have['thing'], 'row' => $have['row'], 'stored' => $have['quantity'], 'computed' => 0.0];
            }
        }

        return $out;
    }

    /**
     * The writes that make the stored rows what the book says — for taxmod/apply, in the act of the booking that caused them.
     *
     * @param list<array{kind: string, lot: int, place: int, thing: int, row: int, stored: float, computed: float}> $differences
     * @return list<array<string, mixed>>
     */
    public static function changes(Structure $s, array $differences): array
    {
        $out = [];
        $n   = 0;

        foreach ($differences as $d) {
            if ($d['kind'] === 'extra') {
                $out[] = ['op' => 'remove_record', 'record' => $d['row']];

                continue;
            }

            $values = [
                (string) $s->field('place_stock_lot')      => (string) $d['lot'],
                (string) $s->field('place_stock_location') => (string) $d['place'],
                (string) $s->field('place_stock_thing')    => (string) $d['thing'],
                (string) $s->field('place_stock_quantity') => self::decimal($d['computed']),
            ];

            if ($d['kind'] === 'quantity') {
                $out[] = ['op' => 'set_values', 'record' => $d['row'], 'values' => $values];

                continue;
            }

            $ref   = 'ps' . ++$n;
            $out[] = ['op' => 'create_record', 'ref' => $ref, 'node' => $s->node('place_stock')];
            $out[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $values];
        }

        return $out;
    }

    /**
     * The lots a list of writes touches: every value of «Los» of a Pos line, every lot record set — as ids, or refs to look up in
     * the answer of the write (`@b3`).
     *
     * @param list<array<string, mixed>> $changes
     * @return list<int|string> lot ids, or refs «b3» of lots created in the same write
     */
    public static function touchedLots(Structure $s, array $changes): array
    {
        $lotField = (string) $s->field('line_lot');
        $lotNode  = $s->node('lot');
        $homeField = (string) $s->field('lot_location');
        $created  = [];
        $out      = [];

        foreach ($changes as $change) {
            if (($change['op'] ?? '') === 'create_record' && (int) ($change['node'] ?? 0) === $lotNode) {
                $created['@' . (string) $change['ref']] = true;
            }
        }

        foreach ($changes as $change) {
            if (($change['op'] ?? '') !== 'set_values') {
                continue;
            }

            $record = $change['record'] ?? null;

            if (is_string($record) && isset($created[$record])) {
                $out[] = substr($record, 1);
            }

            // A lot whose own place («Lagerort») is set: its lines without a place move along.
            if ((is_int($record) || (is_string($record) && ctype_digit($record))) && isset($change['values'][$homeField])) {
                $out[] = (int) $record;
            }

            // D-1097: with «Positionen» as a composition the lines are parts inside the Vorgang's values — looked for at any depth.
            array_push($out, ...self::lotValues((array) ($change['values'] ?? []), $lotField));
        }

        return array_values(array_unique($out, SORT_REGULAR));
    }

    /**
     * The values of «Los» anywhere in a set of values, parts included.
     *
     * @param array<array-key, mixed> $values
     * @return list<int|string>
     */
    private static function lotValues(array $values, string $lotField): array
    {
        $out = [];

        foreach ($values as $key => $value) {
            if ((string) $key === $lotField) {
                foreach (is_array($value) ? (array) ($value['values'] ?? $value) : [$value] as $one) {
                    if (is_string($one) && str_starts_with($one, '@')) {
                        $out[] = substr($one, 1);
                    } elseif (is_scalar($one) && (int) $one > 0) {
                        $out[] = (int) $one;
                    }
                }
            } elseif (is_array($value)) {
                array_push($out, ...self::lotValues($value, $lotField));
            }
        }

        return $out;
    }

    private static function decimal(float $value): string
    {
        $text = number_format($value, 6, '.', '');
        $text = rtrim(rtrim($text, '0'), '.');

        return $text === '-0' || $text === '' ? '0' : $text;
    }
}
