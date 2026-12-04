<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Ledger;
use TaxmodStock\Core\ReceiptReversal;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\Storno;
use TaxmodStock\Core\Structure;
use TaxmodStock\Core\Table;

/** W1-01 (D-1036 instead of D-1009): a goods receipt goes back as a Storno, only while no Folgebuchung builds on its lots. */
final class ReceiptReversalTest extends TestCase
{
    #[Test]
    public function the_receipt_is_cancelled_by_a_counter_line_and_nothing_is_removed(): void
    {
        $s = Fixture::structure();
        [$orders, $lots, $transactions] = $this->booked();
        $lines = new Table([80 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['1']]]);

        $plan = (new ReceiptReversal($s))->reverseFree(70, $orders, $lots, $lines, $transactions);

        self::assertSame([['lot' => 60, 'place' => 50, 'quantity' => '-1', 'reverses' => 80]], $plan['rows']);
        self::assertSame(['op' => 'set_values', 'record' => '70', 'values' => [(string) $s->field('order_status') => '']], $plan['status']);
        self::assertSame([71], $plan['done']);
        self::assertStringNotContainsString('remove_record', (string) json_encode($plan));
    }

    #[Test]
    public function after_the_storno_the_lot_stands_at_zero_and_the_purchase_is_no_longer_received(): void
    {
        $s     = Fixture::structure();
        [$orders, $lots, $transactions] = $this->booked();
        $lines = new Table([
            80 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['1']],
            87 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['-1'], $s->field('line_location') => ['50'], $s->field('line_reverses') => ['80']],
        ]);

        self::assertSame(0.0, (new Ledger($s, $lots, $lines))->restOf(60));
        self::assertSame([60 => true], (new Storno($s))->takenBackLots($lines));
        self::assertArrayNotHasKey(71, Ledger::receivedPurchases($s, $lots, $lines));
        self::assertArrayHasKey(71, Ledger::receivedPurchases($s, $lots), 'without the lines a lot still names its purchase');

        $this->expectException(StockError::class);
        (new ReceiptReversal($s))->reverseFree(70, $orders, $lots, $lines, $transactions);
    }

    #[Test]
    public function a_lot_with_a_consumption_keeps_the_receipt_and_names_it(): void
    {
        $s = Fixture::structure();
        [$orders, $lots, $transactions] = $this->booked();
        $lines = new Table([
            80 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['1']],
            81 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['-1']],
        ]);

        try {
            (new ReceiptReversal($s))->reverseFree(70, $orders, $lots, $lines, $transactions);
            self::fail('lot 60 was consumed');
        } catch (StockError $e) {
            self::assertSame('follow_up_bookings', $e->reason);
            self::assertSame(['lot' => 60, 'deals' => [91]], $e->followUps());
        }
    }

    #[Test]
    public function a_lot_only_moved_goes_back_out_where_it_lies_and_the_umbuchung_stays(): void
    {
        $s = Fixture::structure();
        [$orders, $lots] = $this->booked();
        $lines = new Table([
            80 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['3']],
            82 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['-2'], $s->field('line_location') => ['50']],
            83 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['2'], $s->field('line_location') => ['51']],
        ]);

        // His report 2026-11-05: a card moved once, not consumed, goes back — now out of both places it lies at.
        $plan = (new ReceiptReversal($s))->reverseFree(70, $orders, $lots, $lines, $this->moved($s));

        self::assertSame([
            ['lot' => 60, 'place' => 50, 'quantity' => '-1', 'reverses' => 80],
            ['lot' => 60, 'place' => 51, 'quantity' => '-2', 'reverses' => 80],
        ], $plan['rows']);
    }

    #[Test]
    public function an_umbuchung_that_does_not_net_to_zero_keeps_the_receipt(): void
    {
        $s = Fixture::structure();
        [$orders, $lots] = $this->booked();
        $lines = new Table([
            80 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['2']],
            82 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['-1']],
        ]);

        $this->expectException(StockError::class);
        (new ReceiptReversal($s))->reverseFree(70, $orders, $lots, $lines, $this->moved($s, ['82']));
    }

    #[Test]
    public function a_consumption_taken_back_by_storno_does_not_keep_the_receipt(): void
    {
        $s = Fixture::structure();
        [$orders, $lots, $transactions] = $this->booked();
        $lines = new Table([
            80 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['1']],
            81 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['-1']],
            85 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['1'], $s->field('line_reverses') => ['81']],
        ]);

        $plan = (new ReceiptReversal($s))->reverseFree(70, $orders, $lots, $lines, $transactions);
        self::assertSame([['lot' => 60, 'place' => 50, 'quantity' => '-1', 'reverses' => 80]], $plan['rows']);
    }

    #[Test]
    public function an_order_without_lots_has_nothing_to_unbook(): void
    {
        [$orders, , $transactions] = $this->booked();

        $this->expectException(StockError::class);
        (new ReceiptReversal(Fixture::structure()))->reverseFree(70, $orders, new Table([]), new Table([]), $transactions);
    }

    #[Test]
    public function taking_back_per_purchase_skips_the_used_one_and_reverses_the_other(): void
    {
        // Architecture 16.11. («alle rückgängig»): purchase 72 has a consumption on its lot 62 and stays; 71 goes back.
        $s      = Fixture::structure();
        $orders = new Table([70 => [$s->field('order_lines') => ['71', '72'], $s->field('order_status') => ['206']]]);
        $lots   = new Table([60 => [$s->field('lot_purchase') => ['71']], 62 => [$s->field('lot_purchase') => ['72']]]);
        $deals  = new Table([
            90 => [$s->field('transaction_order') => ['70'], $s->field('transaction_kind') => ['201'], $s->field('transaction_lines') => ['80', '85']],
            91 => [$s->field('transaction_kind') => ['202'], $s->field('transaction_lines') => ['86']],
        ]);
        $lines  = new Table([
            80 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['1']],
            85 => [$s->field('line_lot') => ['62'], $s->field('line_quantity') => ['1']],
            86 => [$s->field('line_lot') => ['62'], $s->field('line_quantity') => ['-1']],
        ]);

        $plan = (new ReceiptReversal($s))->reverseFree(70, $orders, $lots, $lines, $deals);

        self::assertSame([71], $plan['done']);
        self::assertSame([72 => 62], $plan['skipped']);
        self::assertSame([62 => [91]], $plan['blocking']);
        self::assertSame([80], array_column($plan['rows'], 'reverses'));
        self::assertSame((string) $s->value('status_partial'), $plan['status']['values'][(string) $s->field('order_status')] ?? null);
    }

    #[Test]
    public function taking_back_one_purchase_leaves_the_others_booked(): void
    {
        // His word 2026-11-29 «konsistenz des ganzen we»: «Rückgängig» per position — 71 goes back, 72 untouched stays booked.
        $s      = Fixture::structure();
        $orders = new Table([70 => [$s->field('order_lines') => ['71', '72'], $s->field('order_status') => ['206']]]);
        $lots   = new Table([60 => [$s->field('lot_purchase') => ['71']], 62 => [$s->field('lot_purchase') => ['72']]]);
        $deals  = new Table([90 => [$s->field('transaction_order') => ['70'], $s->field('transaction_kind') => ['201'], $s->field('transaction_lines') => ['80', '85']]]);
        $lines  = new Table([
            80 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['1']],
            85 => [$s->field('line_lot') => ['62'], $s->field('line_quantity') => ['1']],
        ]);

        $plan = (new ReceiptReversal($s))->reverseFree(70, $orders, $lots, $lines, $deals, [71]);

        self::assertSame([71], $plan['done']);
        self::assertSame([], $plan['skipped']);
        self::assertSame([['lot' => 60, 'place' => null, 'quantity' => '-1', 'reverses' => 80]], $plan['rows']);

        $this->expectException(StockError::class);
        (new ReceiptReversal($s))->reverseFree(70, $orders, $lots, $lines, $deals, [73]);
    }

    #[Test]
    public function the_storno_vorgang_is_a_receipt_of_the_order_and_every_line_names_its_receipt_line(): void
    {
        $s       = Fixture::structure();
        $changes = (new \TaxmodStock\Core\Bookings($s, '2026-12-04'))->cancelReceipt([['lot' => 60, 'place' => 50, 'quantity' => '-1', 'reverses' => 80]], 70, 'Storno', '');
        $json    = (string) json_encode($changes);

        self::assertStringNotContainsString('remove_record', $json);
        $head = array_values(array_filter($changes, static fn (array $c): bool => ($c['values'][(string) $s->field('transaction_kind')] ?? null) !== null))[0];
        self::assertSame((string) $s->value('kind_receipt'), $head['values'][(string) $s->field('transaction_kind')]);
        self::assertSame('70', $head['values'][(string) $s->field('transaction_order')]);
        self::assertStringContainsString('"' . $s->field('line_reverses') . '":"80"', $json);
    }

    /** @param list<string> $lines @return Table the receipt 90 and an Umbuchung 92 */
    private function moved(Structure $s, array $lines = ['82', '83']): Table
    {
        return new Table([
            90 => [$s->field('transaction_order') => ['70'], $s->field('transaction_kind') => ['201'], $s->field('transaction_lines') => ['80']],
            92 => [$s->field('transaction_kind') => ['209'], $s->field('transaction_lines') => $lines],
        ]);
    }

    /** @return array{Table, Table, Table} order 70 with purchase 71, its lot 60 (in at place 50) and receipt 90 holding line 80 */
    private function booked(): array
    {
        $s = Fixture::structure();

        return [
            new Table([70 => [$s->field('order_lines') => ['71'], $s->field('order_status') => ['206']]]),
            new Table([60 => [$s->field('lot_purchase') => ['71'], $s->field('lot_location') => ['50']], 61 => [$s->field('lot_purchase') => ['99']]]),
            new Table([
                90 => [$s->field('transaction_order') => ['70'], $s->field('transaction_kind') => ['201'], $s->field('transaction_lines') => ['80']],
                91 => [$s->field('transaction_order') => ['70'], $s->field('transaction_kind') => ['202'], $s->field('transaction_lines') => ['81']],
            ]),
        ];
    }
}
