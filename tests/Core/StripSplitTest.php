<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\StripSplit;

/** D-1596: a strip split by hand into marked pieces; the rest is a piece of its own length, rows stay. */
final class StripSplitTest extends TestCase
{
    #[Test]
    public function his_example_1x40_spring_contact_two_12_leave_a_14_and_two_pins_loss(): void
    {
        $split = StripSplit::of(40, [12, 12], 1, 2);

        self::assertSame([14 => 1, 12 => 2], $split->pieces);
        self::assertSame(14, $split->rest);
        self::assertSame(2, $split->scrap);
        self::assertSame(2, $split->cuts);
    }

    #[Test]
    public function without_loss_the_cut_is_between_pins_and_nothing_is_lost(): void
    {
        $split = StripSplit::of(40, [12, 12], 0, 2);

        self::assertSame([16 => 1, 12 => 2], $split->pieces);
        self::assertSame(0, $split->scrap);
    }

    #[Test]
    public function a_last_piece_at_the_strip_end_needs_no_cut_behind_it(): void
    {
        self::assertSame([20 => 2], StripSplit::of(40, [20, 20])->pieces);
        self::assertSame(1, StripSplit::of(40, [20, 20])->cuts);

        $loss = StripSplit::of(40, [20, 19], 1, 2);
        self::assertSame([20 => 1, 19 => 1], $loss->pieces);
        self::assertSame(1, $loss->scrap);
    }

    #[Test]
    public function a_rest_below_the_minimum_is_scrap(): void
    {
        $split = StripSplit::of(40, [12, 12, 13], 1, 2);

        self::assertSame([13 => 1, 12 => 2], $split->pieces);
        self::assertSame(0, $split->rest);
        self::assertSame(3, $split->scrap);
    }

    #[Test]
    public function too_long_or_one_whole_piece_is_refused(): void
    {
        foreach ([[[30, 12], 0], [[40], 0], [[0], 0]] as [$pattern, $loss]) {
            try {
                StripSplit::of(40, $pattern, $loss, 2);
                self::fail('refused: ' . implode('+', $pattern));
            } catch (StockError) {
                self::addToAssertionCount(1);
            }
        }
    }
}
