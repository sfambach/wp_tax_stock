<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\FollowUpBookings;
use TaxmodStock\Core\Table;

/** Idealbild P0: the Folgebuchungen of a booking, recursively and in the order to cancel them. */
final class FollowUpBookingsTest extends TestCase
{
    #[Test]
    public function later_bookings_on_the_lot_and_on_the_lots_they_put_in_come_latest_first(): void
    {
        $s = Fixture::structure();
        // 90 receipt +5 on lot 60; 91 moves 2 of it; 92 cuts: −1 of 60, +4 on new lot 61; 93 consumes 1 of lot 61.
        $deals = new Table([
            90 => [$s->field('transaction_kind') => ['201'], $s->field('transaction_lines') => ['80']],
            91 => [$s->field('transaction_kind') => ['209'], $s->field('transaction_lines') => ['81', '82']],
            92 => [$s->field('transaction_kind') => ['202'], $s->field('transaction_lines') => ['83', '84']],
            93 => [$s->field('transaction_kind') => ['202'], $s->field('transaction_lines') => ['85']],
            94 => [$s->field('transaction_kind') => ['201'], $s->field('transaction_lines') => ['86']],
        ]);
        $lines = new Table([
            80 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['5']],
            81 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['-2']],
            82 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['2']],
            83 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['-1']],
            84 => [$s->field('line_lot') => ['61'], $s->field('line_quantity') => ['4']],
            85 => [$s->field('line_lot') => ['61'], $s->field('line_quantity') => ['-1']],
            86 => [$s->field('line_lot') => ['62'], $s->field('line_quantity') => ['9']],
        ]);

        $chain = (new FollowUpBookings($s, $deals, $lines))->ofDeal(90);

        self::assertSame([93, 92, 91], FollowUpBookings::deals($chain));
        self::assertSame([92], FollowUpBookings::deals(array_values(array_filter($chain, static fn ($f): bool => $f->deal === 92))));
        self::assertSame(2, array_values(array_filter($chain, static fn ($f): bool => $f->deal === 93))[0]->depth);
        self::assertSame([93, 92], FollowUpBookings::deals(FollowUpBookings::blocking($chain, [209])));
        self::assertSame([], (new FollowUpBookings($s, $deals, $lines))->ofDeal(93), 'a consumption puts nothing in');
    }

    #[Test]
    public function a_storno_pair_counts_for_nothing(): void
    {
        $s     = Fixture::structure();
        $deals = new Table([
            90 => [$s->field('transaction_kind') => ['201'], $s->field('transaction_lines') => ['80']],
            91 => [$s->field('transaction_kind') => ['202'], $s->field('transaction_lines') => ['81']],
            92 => [$s->field('transaction_kind') => ['202'], $s->field('transaction_lines') => ['82']],
        ]);
        $lines = new Table([
            80 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['5']],
            81 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['-1']],
            82 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['1'], $s->field('line_reverses') => ['81']],
        ]);

        self::assertSame([], (new FollowUpBookings($s, $deals, $lines))->ofDeal(90));
    }
}
