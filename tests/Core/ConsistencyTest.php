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

        self::assertSame(['negative' => [], 'unbalanced' => [], 'doubles' => [], 'orphans' => []], $found);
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
