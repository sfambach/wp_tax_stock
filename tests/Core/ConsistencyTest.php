<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Consistency;
use TaxmodStock\Core\Table;

/** The read-only check of the bookings: below nothing, Umbuchung ≠ 0, a second click, lines without lot or Vorgang. */
final class ConsistencyTest extends TestCase
{
    // Fixture ids: lot_thing 105, lot_location 107, lot_date 109, transaction_kind 110, transaction_date 111,
    // transaction_order 112, transaction_lines 115, line_lot 116, line_quantity 117, line_location 147, transaction_reference 150.

    #[Test]
    public function a_clean_stock_has_no_findings(): void
    {
        $found = $this->check(
            [1 => $this->deal(201, '2026-11-30', [10]), 2 => $this->deal(209, '2026-11-30', [11, 12])],
            [10 => $this->line(50, '5'), 11 => $this->line(50, '-2', 60), 12 => $this->line(50, '2', 71)],
        );

        self::assertSame(['negative' => [], 'unbalanced' => [], 'doubles' => [], 'orphans' => [], 'overbooked' => [], 'import_and_stored' => [], 'same_purchase' => []], $found);
        self::assertSame(Consistency::KINDS, array_keys($found));
    }

    #[Test]
    public function the_same_booking_twice_on_one_day_is_a_suspected_double(): void
    {
        $found = $this->check(
            [1 => $this->deal(201, '2026-11-30', [10], 900), 2 => $this->deal(201, '2026-11-30', [11], 900), 3 => $this->deal(201, '2026-11-30', [12], 901)],
            [10 => $this->line(50, '3'), 11 => $this->line(50, '3'), 12 => $this->line(50, '3')],
        );

        self::assertSame([['deals' => [1, 2], 'kind' => 201, 'date' => '2026-11-30', 'reference' => 900, 'lines' => 1]], $found['doubles']);
    }

    #[Test]
    public function before_the_window_nothing_is_compared(): void
    {
        $found = $this->check(
            [1 => $this->deal(201, '2026-10-01', [10], 900), 2 => $this->deal(201, '2026-10-01', [11], 900)],
            [10 => $this->line(50, '3'), 11 => $this->line(50, '3')],
        );

        self::assertSame([], $found['doubles']);
    }

    #[Test]
    public function an_umbuchung_whose_minus_and_plus_do_not_meet_is_named(): void
    {
        $found = $this->check(
            [1 => $this->deal(201, '2026-11-01', [10]), 2 => $this->deal(209, '2026-11-30', [11, 12])],
            [10 => $this->line(50, '5'), 11 => $this->line(50, '-2', 70), 12 => $this->line(50, '3', 71)],
        );

        self::assertSame([['deal' => 2, 'date' => '2026-11-30', 'lot' => 50, 'sum' => 1.0]], $found['unbalanced']);
        self::assertSame([['lot' => 50, 'place' => 70, 'quantity' => -2.0]], $found['negative']);
    }

    #[Test]
    public function lines_without_lot_or_without_vorgang_are_orphans(): void
    {
        $found = $this->check(
            [1 => $this->deal(201, '2026-11-30', [10, 11])],
            [10 => $this->line(50, '1'), 11 => $this->line(99, '1'), 12 => $this->line(50, '1')],
        );

        self::assertSame([['line' => 11, 'reason' => 'no_lot'], ['line' => 12, 'reason' => 'no_deal']], $found['orphans']);
    }

    #[Test]
    public function lots_of_one_material_put_together_are_no_finding_but_another_material_is(): void
    {
        $lots = new Table([50 => [105 => ['7'], 107 => ['60'], 109 => ['2026-11-01']], 51 => [105 => ['7'], 107 => ['60'], 109 => ['2026-11-01']], 52 => [105 => ['8'], 107 => ['60'], 109 => ['2026-11-01']]]);
        $deals = [1 => $this->deal(201, '2026-11-01', [10, 11, 12]), 2 => $this->deal(209, '2026-11-30', [13, 14]), 3 => $this->deal(209, '2026-11-30', [15, 16])];
        $lines = [10 => $this->line(50, '5'), 11 => $this->line(51, '5'), 12 => $this->line(52, '5'), 13 => $this->line(50, '-2'), 14 => $this->line(51, '2'), 15 => $this->line(51, '-1'), 16 => $this->line(52, '1')];

        $found = (new Consistency(Fixture::structure(), $lots, new Table($lines), new Table($deals)))->findings('2026-11-02');

        self::assertSame([['deal' => 3, 'date' => '2026-11-30', 'lot' => 51, 'sum' => -1.0], ['deal' => 3, 'date' => '2026-11-30', 'lot' => 52, 'sum' => 1.0]], $found['unbalanced']);
    }

    #[Test]
    public function the_same_lines_under_another_title_are_no_double(): void
    {
        $deals = [1 => $this->deal(201, '2026-11-30', [10], 900) + [100 => ['74F245']], 2 => $this->deal(201, '2026-11-30', [11], 900) + [100 => ['74F245 Rest']]];

        self::assertSame([], $this->check($deals, [10 => $this->line(50, '3'), 11 => $this->line(50, '3')])['doubles']);
    }

    #[Test]
    public function a_booking_taken_back_and_booked_again_is_no_double(): void
    {
        $deals = [];
        $lines = [];

        foreach (['-9', '9', '-9', '9', '-9'] as $i => $quantity) {
            $deals[$i + 1]  = $this->deal(201, '2026-11-30', [10 + $i], 900);
            $lines[10 + $i] = $this->line(50, $quantity);
        }

        self::assertSame([], $this->check($deals, $lines)['doubles'], '3 takes, 2 back: one booking stands');

        $deals[6]  = $this->deal(201, '2026-11-30', [15], 900);
        $lines[15] = $this->line(50, '-9');

        self::assertSame([1, 3, 5, 6], $this->check($deals, $lines)['doubles'][0]['deals'], '4 takes, 2 back: a double');
    }

    #[Test]
    public function a_consumption_cancelled_by_storno_and_booked_again_is_no_double(): void
    {
        // Prüftor 04.12.: Fertigung «Zurück in Bau» and a second «Bestücken und abschließen» — the first consumption is taken
        // back by a Storno line that names it (line_reverses 148), the second stands once. Lines at another place than the box.
        $deals = [1 => $this->deal(201, '2026-11-30', [10], 900), 2 => $this->deal(201, '2026-11-30', [11], 900), 3 => $this->deal(201, '2026-11-30', [12], 900)];
        $lines = [10 => $this->line(50, '-9', 61), 11 => $this->line(50, '9', 61) + [148 => ['10']], 12 => $this->line(50, '-9', 61)];

        self::assertSame([], $this->check($deals, $lines)['doubles']);

        $deals[4]  = $this->deal(201, '2026-11-30', [13], 900);
        $lines[13] = $this->line(50, '-9', 61);

        self::assertSame([3, 4], $this->check($deals, $lines)['doubles'][0]['deals'], 'two takes left over the Storno pair: a double');
    }

    // W1-06: the three patterns of the double-booking review of 02.12. Fixture ids: lot_purchase 106, order_lines 120,
    // purchase_quantity 121; order_date 900 added; place 60 a storage place, 80 a Wareneingang place.

    #[Test]
    public function a_purchase_that_came_in_more_often_than_bought_is_overbooked(): void
    {
        $lots  = new Table([50 => $this->lot(7, 60, 500), 51 => $this->lot(7, 80, 500), 52 => $this->lot(8, 60, 501)]);
        $deals = [1 => $this->deal(201, '2026-11-01', [10, 11]), 2 => $this->deal(203, '2026-11-05', [12]), 3 => $this->deal(201, '2026-11-01', [13])];
        $lines = [10 => $this->line(50, '10'), 11 => $this->line(51, '10'), 12 => $this->line(52, '3'), 13 => $this->line(50, '-4')];

        $found = $this->withPurchases($lots, $deals, $lines, [500 => $this->purchase('10'), 501 => $this->purchase('4')]);

        self::assertSame([['purchase' => 500, 'thing' => 7, 'bought' => 10.0, 'received' => 20.0, 'lots' => [50, 51]]], $found['overbooked'], '4 pieces bought and 3 counted in is not over');
    }

    #[Test]
    public function a_count_that_moves_a_purchase_onto_the_right_material_is_not_overbooked(): void
    {
        // Ü1: received 10 on the wrong material's lot, a count takes them off and books them on a new lot of the right one.
        $lots  = new Table([50 => $this->lot(7, 60, 500), 51 => $this->lot(8, 60, 500)]);
        $deals = [1 => $this->deal(201, '2026-11-01', [10]), 2 => $this->deal(203, '2026-11-02', [11, 12])];
        $lines = [10 => $this->line(50, '10'), 11 => $this->line(50, '-10'), 12 => $this->line(51, '10')];

        self::assertSame([], $this->withPurchases($lots, $deals, $lines, [500 => $this->purchase('10')])['overbooked']);
    }

    /** 23.12. (Ablauf-Test WE S08): a set of 55 pieces came in as its head (1 set) and 11 sub-lots «aus Set» — not 56 received. */
    #[Test]
    public function the_sub_lots_of_a_set_do_not_count_again(): void
    {
        $s     = Fixture::with(['fields' => ['lot_from_set' => 303]]);
        $lots  = new Table([50 => $this->lot(7, 60, 500), 51 => $this->lot(8, 60, 500) + [303 => ['50']], 52 => $this->lot(9, 60, 500) + [303 => ['50']]]);
        $deals = [1 => $this->deal(201, '2026-11-01', [10, 11, 12])];
        $lines = [10 => $this->line(50, '1'), 11 => $this->line(51, '30'), 12 => $this->line(52, '25')];

        $found = (new Consistency($s, $lots, new Table($lines), new Table($deals), new Table([500 => $this->purchase('55')]), new Table([])))->findings('2026-11-02');
        self::assertSame([], $found['overbooked'], '1 set bought as 55 pieces');

        $found = (new Consistency($s, $lots, new Table($lines), new Table($deals), new Table([500 => $this->purchase('1')]), new Table([])))->findings('2026-11-02');
        self::assertSame([], $found['overbooked'], '1 set bought as 1 set');

        $lines[13] = $this->line(50, '1');
        $deals[2]  = $this->deal(201, '2026-11-02', [13]);
        $found     = (new Consistency($s, $lots, new Table($lines), new Table($deals), new Table([500 => $this->purchase('1')]), new Table([])))->findings('2026-11-02');
        self::assertSame(2.0, $found['overbooked'][0]['received'] ?? null, 'a second set head is still over');
    }

    #[Test]
    public function a_cancelled_receipt_does_not_count_as_intake(): void
    {
        $lots  = new Table([50 => $this->lot(7, 60, 500)]);
        $deals = [1 => $this->deal(201, '2026-11-01', [10, 11]), 2 => $this->deal(201, '2026-11-02', [12])];
        $lines = [10 => $this->line(50, '10'), 11 => $this->line(50, '10'), 12 => $this->line(50, '-10') + [148 => ['11']]];

        self::assertSame([], $this->withPurchases($lots, $deals, $lines, [500 => $this->purchase('10')])['overbooked']);
    }

    #[Test]
    public function goods_left_on_the_inbound_place_and_stored_again_are_named(): void
    {
        $lots  = new Table([
            50 => $this->lot(7, 80, 500, '2026-11-01'), 51 => $this->lot(7, 60, 0, '2026-11-03'),
            52 => $this->lot(8, 80, 501, '2026-11-01'), 53 => $this->lot(8, 60, 0, '2026-10-01'),
            54 => $this->lot(9, 60, 502), 55 => $this->lot(9, 60, 502),
        ]);
        $deals = [1 => $this->deal(201, '2026-11-01', [10, 11, 12, 13, 14, 15]), 2 => $this->deal(209, '2026-11-02', [16, 17])];
        $lines = [10 => $this->line(50, '5'), 11 => $this->line(51, '5'), 12 => $this->line(52, '2'), 13 => $this->line(53, '2'), 14 => $this->line(54, '0'), 15 => $this->line(55, '4', 80), 16 => $this->line(55, '-1', 80), 17 => $this->line(55, '1', 60)];

        $found = $this->withPurchases($lots, $deals, $lines, [500 => $this->purchase('5'), 501 => $this->purchase('2'), 502 => $this->purchase('4')], [], [80]);

        self::assertSame([['thing' => 7, 'lot' => 50, 'place' => 80, 'quantity' => 5.0, 'purchase' => 500, 'stored' => [51]]], $found['import_and_stored'], 'an older count is stock of its own; part of one lot stored is no double');
    }

    #[Test]
    public function the_same_purchase_entered_twice_is_named_but_a_split_one_is_not(): void
    {
        $s     = Fixture::with(['fields' => ['order_date' => 900]]);
        $lots  = new Table([50 => $this->lot(7, 60, 500), 51 => $this->lot(7, 60, 501), 52 => $this->lot(7, 60, 502, '2026-09-29'), 53 => $this->lot(8, 60, 503), 54 => $this->lot(8, 60, 504)]);
        $buys  = new Table([500 => $this->purchase('1'), 501 => $this->purchase('1'), 502 => $this->purchase('1'), 503 => $this->purchase('2'), 504 => $this->purchase('2')]);
        $order = new Table([600 => [120 => ['500'], 900 => ['2020-09-29']], 601 => [120 => ['501'], 900 => ['2020-09-29']], 602 => [120 => ['503', '504'], 900 => ['2020-09-29']]]);

        $found = (new Consistency($s, $lots, new Table([]), new Table([]), $buys, $order))->findings('2026-11-02');

        self::assertSame([['purchases' => [500, 501], 'thing' => 7, 'date' => '2020-09-29', 'quantity' => 1.0]], $found['same_purchase']);
    }

    #[Test]
    public function a_demand_position_split_between_two_suppliers_is_no_double_purchase(): void
    {
        $s      = Fixture::with(['fields' => ['order_date' => 900]]);
        $demand = (string) $s->field('purchase_demand');
        $lots   = new Table([50 => $this->lot(7, 60, 500), 51 => $this->lot(7, 60, 501)]);
        $buys   = new Table([500 => $this->purchase('1') + [(int) $demand => ['99']], 501 => $this->purchase('1') + [(int) $demand => ['99']]]);
        $order  = new Table([600 => [120 => ['500'], 900 => ['2026-12-07']], 601 => [120 => ['501'], 900 => ['2026-12-07']]]);

        $found = (new Consistency($s, $lots, new Table([]), new Table([]), $buys, $order))->findings('2026-12-07');

        self::assertSame([], $found['same_purchase'], 'e2e 07.12.: both halves point back to demand 99');
    }

    /** @return array<int, list<string>> */
    private function lot(int $thing, int $place, int $purchase, string $date = '2026-11-01'): array
    {
        return [105 => [(string) $thing], 107 => [(string) $place], 109 => [$date]] + ($purchase > 0 ? [106 => [(string) $purchase]] : []);
    }

    /** @return array<int, list<string>> */
    private function purchase(string $quantity): array
    {
        return [121 => [$quantity]];
    }

    /**
     * @param array<int, array<int, list<string>>> $deals
     * @param array<int, array<int, list<string>>> $lines
     * @param array<int, array<int, list<string>>> $purchases
     * @param array<int, array<int, list<string>>> $orders
     * @param list<int> $inbound
     * @return array<string, mixed>
     */
    private function withPurchases(Table $lots, array $deals, array $lines, array $purchases, array $orders = [], array $inbound = []): array
    {
        return (new Consistency(Fixture::structure(), $lots, new Table($lines), new Table($deals), new Table($purchases), new Table($orders), $inbound))->findings('2026-11-02');
    }

    /**
     * @param array<int, array<int, list<string>>> $deals
     * @param array<int, array<int, list<string>>> $lines
     * @return array<string, mixed>
     */
    private function check(array $deals, array $lines): array
    {
        $lots = new Table([50 => [105 => ['7'], 107 => ['60'], 109 => ['2026-11-01']]]);

        return (new Consistency(Fixture::structure(), $lots, new Table($lines), new Table($deals)))->findings('2026-11-02');
    }

    /** @param list<int> $lines @return array<int, list<string>> */
    private function deal(int $kind, string $date, array $lines, int $reference = 0): array
    {
        return [110 => [(string) $kind], 111 => [$date], 115 => array_map('strval', $lines)] + ($reference > 0 ? [150 => [(string) $reference]] : []);
    }

    /** @return array<int, list<string>> */
    private function line(int $lot, string $quantity, int $place = 0): array
    {
        return [116 => [(string) $lot], 117 => [$quantity]] + ($place > 0 ? [147 => [(string) $place]] : []);
    }
}
