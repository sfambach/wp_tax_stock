<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\BookingUndo;
use TaxmodStock\Core\Table;

/** D-1701: an undo never removes a booking — it names the Folgebuchungen, or points to Storno. */
final class BookingUndoTest extends TestCase
{
    private function tables(): array
    {
        $s = Fixture::structure();
        // 90 counts +40 on lot 60; 91 consumes 15 of it.
        $deals = new Table([
            90 => [$s->field('transaction_kind') => ['201'], $s->field('transaction_lines') => ['80']],
            91 => [$s->field('transaction_kind') => ['202'], $s->field('transaction_lines') => ['81']],
        ]);
        $lines = new Table([
            80 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['40']],
            81 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['-15']],
        ]);

        return [$s, $deals, $lines];
    }

    #[Test]
    public function undoing_the_count_names_the_consumption_to_cancel_first(): void
    {
        [$s, $deals, $lines] = $this->tables();
        $refusal = (new BookingUndo($s, $deals, $lines))->refusal([60, 80, 90]);

        self::assertSame('follow_up_bookings', $refusal?->reason);
        self::assertSame(['lot' => 60, 'deals' => [91]], $refusal->followUps());
    }

    #[Test]
    public function undoing_a_booking_without_follow_ups_points_to_storno(): void
    {
        [$s, $deals, $lines] = $this->tables();

        self::assertSame('booking_is_not_undone', (new BookingUndo($s, $deals, $lines))->refusal([81, 91])?->reason);
        self::assertSame('booking_is_not_undone', (new BookingUndo($s, $deals, $lines))->refusal([81])?->reason, 'a line alone is a booking too');
    }

    #[Test]
    public function an_act_without_vorgaenge_or_lines_is_let_through(): void
    {
        [$s, $deals, $lines] = $this->tables();

        self::assertNull((new BookingUndo($s, $deals, $lines))->refusal([60, 4711]));
    }
}
