<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Ledger;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\Table;

/** Stock is the sum of the lines, per lot and per thing; a consumption takes from the oldest lot with a rest. */
final class LedgerTest extends TestCase
{
    #[Test]
    public function stock_is_the_sum_of_the_lines_of_its_lots(): void
    {
        $ledger = $this->ledger();

        self::assertSame(2.0, $ledger->restOf(11));
        self::assertSame(10.0, $ledger->restOf(12));
        self::assertSame(12.0, $ledger->stockOf(50));
        self::assertSame(1.0, $ledger->stockOf(60));
    }

    #[Test]
    public function a_lot_counted_in_and_moved_away_is_empty_and_one_below_nothing_is_not(): void
    {
        $ledger = $this->ledger([11 => ['3', '-3'], 12 => ['2', '-5'], 13 => ['1']]);

        self::assertTrue($ledger->isEmpty(11));
        self::assertFalse($ledger->isEmpty(12), 'below nothing stays in sight');
        self::assertFalse($ledger->isEmpty(13));
        self::assertTrue($ledger->isEmpty(99), 'an unknown lot lies nowhere');
    }

    #[Test]
    public function the_oldest_lot_with_a_rest_is_proposed(): void
    {
        self::assertSame(12, $this->ledger([11 => ['5', '-5'], 12 => ['3']])->proposedLot(50), 'the empty older lot is skipped');
        self::assertSame(11, $this->ledger()->proposedLot(50), 'oldest first');
    }

    #[Test]
    public function a_batch_expiring_first_is_taken_first_and_lists_stay_oldest_first(): void
    {
        $ledger = $this->ledger()->expiring([12 => '2027-03-31 00:00:00', 13 => '2026-01-01']);

        self::assertSame(12, $ledger->proposedLot(50), 'FEFO: the younger lot expires first');
        self::assertSame([12, 11], $ledger->lotsToTake(50), 'a lot without an expiry after those with one');
        self::assertSame([11, 12], $ledger->lotsOf(50), 'the list order stays oldest first');
        self::assertSame('2027-03-31', $ledger->expiryOf(12));
        self::assertSame([11, 12], $this->ledger()->lotsToTake(50), 'without expiries FIFO as before');
    }

    #[Test]
    public function without_any_rest_the_oldest_lot_is_proposed_and_without_a_lot_nothing(): void
    {
        self::assertSame(11, $this->ledger([11 => ['1', '-1'], 12 => ['2', '-2']])->proposedLot(50));

        $this->expectException(StockError::class);
        $this->ledger()->proposedLot(99);
    }

    #[Test]
    public function the_lots_of_a_thing_are_oldest_first_then_by_id_and_a_thing_without_lots_has_none(): void
    {
        $s      = Fixture::structure();
        $ledger = new Ledger($s, new Table([
            31 => [$s->field('lot_thing') => ['50'], $s->field('lot_date') => ['2026-10-15 00:00:00']],
            22 => [$s->field('lot_thing') => ['50'], $s->field('lot_date') => ['2026-10-15 00:00:00']],
            40 => [$s->field('lot_thing') => ['60'], $s->field('lot_date') => ['2026-09-01 00:00:00']],
            41 => [$s->field('lot_thing') => ['50'], $s->field('lot_date') => ['2026-10-01 00:00:00']],
        ]), new Table([]));

        self::assertSame([41, 22, 31], $ledger->lotsOf(50));
        self::assertSame([40], $ledger->lotsOf(60));
        self::assertSame([], $ledger->lotsOf(99));
        self::assertSame([41, 22, 31], $ledger->lotsOf(50), 'asked again, same answer');
    }

    /** @param array<int, list<string>>|null $moves lot → quantities */
    private function ledger(?array $moves = null): Ledger
    {
        $s    = Fixture::structure();
        $lots = new Table([
            11 => [$s->field('lot_thing') => ['50'], $s->field('lot_date') => ['2026-10-01 00:00:00']],
            12 => [$s->field('lot_thing') => ['50'], $s->field('lot_date') => ['2026-10-15 00:00:00']],
            13 => [$s->field('lot_thing') => ['60'], $s->field('lot_date') => ['2026-10-02 00:00:00']],
        ]);

        $moves ??= [11 => ['5', '-3'], 12 => ['10'], 13 => ['1']];
        $lines = [];
        $id    = 900;

        foreach ($moves as $lot => $quantities) {
            foreach ($quantities as $q) {
                $lines[$id++] = [$s->field('line_lot') => [(string) $lot], $s->field('line_quantity') => [$q]];
            }
        }

        return new Ledger($s, $lots, new Table($lines));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function a_lot_whose_place_was_changed_by_hand_after_an_umbuchung_is_named(): void
    {
        $s     = Fixture::structure();
        // Came in at 1 (line 80 has no place), moved 1 → 2, then the lot's field was set to 2 by hand.
        $lots  = new \TaxmodStock\Core\Table([60 => [$s->field('lot_thing') => ['5'], $s->field('lot_location') => ['2']]]);
        $lines = new \TaxmodStock\Core\Table([
            80 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['3']],
            81 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['-3'], $s->field('line_location') => ['1']],
            82 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['3'], $s->field('line_location') => ['2']],
        ]);

        self::assertSame([60], (new \TaxmodStock\Core\Ledger($s, $lots, $lines))->misplaced());
    }
    #[Test]
    public function the_other_lots_of_the_material_at_the_place_are_named_and_the_moved_ones_are_not(): void
    {
        $s     = Fixture::structure();
        $lots  = new Table([
            1 => [$s->field('lot_thing') => ['50'], $s->field('lot_date') => ['2026-12-19 00:00:00']],
            2 => [$s->field('lot_thing') => ['50'], $s->field('lot_date') => ['2026-12-19 00:00:00']],
            3 => [$s->field('lot_thing') => ['50'], $s->field('lot_date') => ['2026-12-19 00:00:00']],
            4 => [$s->field('lot_thing') => ['60'], $s->field('lot_date') => ['2026-12-19 00:00:00']],
        ]);
        $lines = new Table([
            80 => [$s->field('line_lot') => ['1'], $s->field('line_quantity') => ['120'], $s->field('line_location') => ['7']],
            81 => [$s->field('line_lot') => ['2'], $s->field('line_quantity') => ['120'], $s->field('line_location') => ['7']],
            82 => [$s->field('line_lot') => ['3'], $s->field('line_quantity') => ['5'], $s->field('line_location') => ['8']],
            83 => [$s->field('line_lot') => ['4'], $s->field('line_quantity') => ['1'], $s->field('line_location') => ['7']],
        ]);
        $ledger = new Ledger($s, $lots, $lines);

        self::assertSame([2 => 120.0], $ledger->otherLotsAt([1], 7), 'same material, same place; another place and another material stay out');
        self::assertSame([], $ledger->otherLotsAt([1, 2], 7), 'all moved, none left');
    }
}
