<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Ledger;
use TaxmodStock\Core\PlaceStock;
use TaxmodStock\Core\Structure;
use TaxmodStock\Core\Table;

/** Stage 1.2 step 1: the stored place stock is what the book says; differences become writes or findings. */
final class PlaceStockTest extends TestCase
{
    private static function structure(): Structure
    {
        return Fixture::with([
            'nodes'  => ['place_stock' => 40],
            'fields' => ['place_stock_lot' => 401, 'place_stock_location' => 402, 'place_stock_thing' => 403, 'place_stock_quantity' => 404, 'place_stock_reference' => 405],
        ]);
    }

    /** Lot 11 (material 50) came in at 1 with 5, 3 moved to 2; lot 12 (material 60) lies wholly at 1 with 2. */
    private static function ledger(Structure $s): Ledger
    {
        return new Ledger($s, new Table([
            11 => [$s->field('lot_thing') => ['50'], $s->field('lot_location') => ['1']],
            12 => [$s->field('lot_thing') => ['60'], $s->field('lot_location') => ['1']],
        ]), new Table([
            900 => [$s->field('line_lot') => ['11'], $s->field('line_quantity') => ['5']],
            901 => [$s->field('line_lot') => ['11'], $s->field('line_quantity') => ['-3'], $s->field('line_location') => ['1']],
            902 => [$s->field('line_lot') => ['11'], $s->field('line_quantity') => ['3'], $s->field('line_location') => ['2']],
            903 => [$s->field('line_lot') => ['12'], $s->field('line_quantity') => ['2']],
        ]));
    }

    #[Test]
    public function the_book_gives_one_row_per_lot_and_place(): void
    {
        $s = self::structure();

        self::assertEquals([
            '11:1:0' => ['lot' => 11, 'place' => 1, 'thing' => 50, 'reference' => 0, 'quantity' => 2.0],
            '11:2:0' => ['lot' => 11, 'place' => 2, 'thing' => 50, 'reference' => 0, 'quantity' => 3.0],
            '12:1:0' => ['lot' => 12, 'place' => 1, 'thing' => 60, 'reference' => 0, 'quantity' => 2.0],
        ], PlaceStock::computed(self::ledger($s), [11, 12]));
    }

    #[Test]
    public function missing_extra_double_and_wrong_rows_are_named_and_agreeing_ones_not(): void
    {
        $s      = self::structure();
        $stored = PlaceStock::stored($s, new Table([
            70 => [401 => ['11'], 402 => ['1'], 403 => ['50'], 404 => ['2']],
            71 => [401 => ['11'], 402 => ['2'], 403 => ['50'], 404 => ['4']],
            72 => [401 => ['12'], 402 => ['9'], 403 => ['60'], 404 => ['1']],
            73 => [401 => ['11'], 402 => ['1'], 403 => ['50'], 404 => ['2']],
        ]));
        $kinds  = array_map(static fn (array $d): string => $d['kind'] . ' ' . $d['lot'] . ':' . $d['place'] . '#' . $d['row'],
            PlaceStock::differences(PlaceStock::computed(self::ledger($s), [11, 12]), $stored));

        sort($kinds);
        self::assertSame(['extra 11:1#73', 'extra 12:9#72', 'missing 12:1#0', 'quantity 11:2#71'], $kinds);
    }

    #[Test]
    public function the_differences_become_writes_and_after_them_nothing_differs(): void
    {
        $s       = self::structure();
        $diffs   = PlaceStock::differences(PlaceStock::computed(self::ledger($s), [11, 12]), PlaceStock::stored($s, new Table([
            71 => [401 => ['11'], 402 => ['2'], 403 => ['50'], 404 => ['4']],
            72 => [401 => ['12'], 402 => ['9'], 403 => ['60'], 404 => ['1']],
        ])));
        $changes = PlaceStock::changes($s, $diffs);
        $ops     = array_count_values(array_column($changes, 'op'));

        self::assertSame(['create_record' => 2, 'set_values' => 3, 'remove_record' => 1], $ops);
        self::assertContains(['op' => 'set_values', 'record' => 71, 'values' => ['401' => '11', '402' => '2', '403' => '50', '404' => '3']], $changes);
        self::assertContains(['op' => 'remove_record', 'record' => 72], $changes);
    }

    #[Test]
    public function batches_count_operations_not_rows_and_keep_a_rows_two_together(): void
    {
        $s     = self::structure();
        $diffs = [];

        for ($i = 1; $i <= 300; $i++) {
            $diffs[] = ['kind' => 'missing', 'lot' => $i, 'place' => 1, 'thing' => 50, 'computed' => 1.0, 'reference' => 0];
        }

        $diffs[] = ['kind' => 'extra', 'row' => 900];
        $batches = PlaceStock::batches($s, $diffs, 400);

        self::assertCount(2, $batches, '601 operations in batches of 400');

        foreach ($batches as $changes) {
            self::assertLessThanOrEqual(400, count($changes));
            $refs = array_column(array_filter($changes, static fn (array $c): bool => $c['op'] === 'create_record'), 'ref');
            self::assertSame(count($refs), count(array_unique($refs)), 'refs are unique within a write');

            foreach ($changes as $c) {
                if ($c['op'] === 'set_values' && is_string($c['record'])) {
                    self::assertContains(substr($c['record'], 1), $refs, 'a row\'s set stays with its create');
                }
            }
        }

        self::assertSame(301, array_sum(array_map(static fn (array $c): int => count(array_filter($c, static fn (array $o): bool => $o['op'] !== 'create_record')), $batches)));
    }

    #[Test]
    public function a_reservation_at_a_place_is_a_row_with_its_bezug_and_the_rest_stays_free(): void
    {
        $s        = self::structure();
        $computed = PlaceStock::computed(self::ledger($s), [11, 12], [
            ['lot' => 11, 'place' => 2, 'subject' => 77, 'quantity' => 1.0],
            // More than lies there: holds what lies there.
            ['lot' => 12, 'place' => 1, 'subject' => 78, 'quantity' => 5.0],
        ]);

        self::assertSame(['11:1:0', '11:2:77', '11:2:0', '12:1:78'], array_keys($computed));
        self::assertSame([1.0, 2.0, 2.0], [$computed['11:2:77']['quantity'], $computed['11:2:0']['quantity'], $computed['12:1:78']['quantity']]);

        $changes = PlaceStock::changes($s, PlaceStock::differences($computed, []));
        self::assertContains(['op' => 'set_values', 'record' => '@ps2', 'values' => ['401' => '11', '402' => '2', '403' => '50', '404' => '1', '405' => '77']], $changes);
    }

    #[Test]
    public function a_write_names_the_lots_it_touches_by_id_and_by_ref(): void
    {
        $s       = self::structure();
        $changes = [
            ['op' => 'create_record', 'ref' => 'b1', 'node' => $s->node('lot')],
            ['op' => 'set_values', 'record' => '@b1', 'values' => [(string) $s->field('lot_thing') => '50']],
            ['op' => 'create_record', 'ref' => 'z2', 'node' => $s->node('line')],
            ['op' => 'set_values', 'record' => '@z2', 'values' => [(string) $s->field('line_lot') => '@b1', (string) $s->field('line_quantity') => '4']],
            ['op' => 'set_values', 'record' => '@z3', 'values' => [(string) $s->field('line_lot') => '12']],
            ['op' => 'set_values', 'record' => 13, 'values' => [(string) $s->field('lot_location') => '5']],
            // D-1097: lines as parts of the Vorgang.
            ['op' => 'set_values', 'record' => '@v4', 'values' => [(string) $s->field('transaction_lines') => ['n1' => [(string) $s->field('line_lot') => '14'], 'n2' => [(string) $s->field('line_lot') => '@b1']]]],
        ];

        self::assertSame(['b1', 12, 13, 14], PlaceStock::touchedLots($s, $changes));
    }
}
