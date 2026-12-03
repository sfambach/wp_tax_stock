<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Bookings;
use TaxmodStock\Core\NewThing;
use TaxmodStock\Core\ReceiptChoice;
use TaxmodStock\Core\SetReceipt;
use TaxmodStock\Core\SplitRow;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\Structure;
use TaxmodStock\Core\Table;

/** D-1681: a purchase received as a set — the head lot, a sub-lot «aus Set» per row, the price shared by piece. */
final class SetReceiptTest extends TestCase
{
    #[Test]
    public function a_set_books_a_head_worth_nothing_and_a_sub_lot_per_row_at_the_price_per_piece(): void
    {
        $s       = $this->structure();
        $changes = $this->receive($s, new SetReceipt([$this->row(501, '60'), $this->row(502, '40')], false));
        $lots    = $this->created($changes, $s->node('lot'));

        self::assertCount(3, $lots, 'head and two sub-lots');
        self::assertSame('9000', $lots[0][(string) $s->field('lot_thing')], 'the head is the set material');
        self::assertSame('0', $lots[0][(string) $s->field('lot_value')]['neu'][(string) $s->field('money_amount')], 'D-1381 (6): the head keeps 0');
        self::assertArrayNotHasKey((string) $s->field('lot_from_set'), $lots[0]);
        self::assertSame('0.12', $lots[1][(string) $s->field('lot_value')]['neu'][(string) $s->field('money_amount')], '12 € over 100 pieces');
        self::assertSame('0.12', $lots[2][(string) $s->field('lot_value')]['neu'][(string) $s->field('money_amount')]);
        self::assertSame('@l1', $lots[1][(string) $s->field('lot_from_set')], 'the sub-lot names its head');
        self::assertSame('72', $lots[2][(string) $s->field('lot_purchase')], 'the purchase stays the origin of every lot');
        self::assertSame(['1', '60', '40'], $this->quantities($changes, $s));
        self::assertSame([], $this->created($changes, $s->node('lager')), 'no content kept unless asked');
    }

    #[Test]
    public function the_price_per_piece_counts_every_set_bought(): void
    {
        $s    = $this->structure();
        $lots = $this->created($this->receive($s, new SetReceipt([$this->row(501, '50')], false), '2'), $s->node('lot'));

        self::assertSame('0.48', $lots[1][(string) $s->field('lot_value')]['neu'][(string) $s->field('money_amount')], 'two sets of 12 € over 50 pieces');
    }

    #[Test]
    public function asked_for_the_rows_per_set_become_the_heads_content_on_a_new_lager_record(): void
    {
        $s     = $this->structure();
        $lager = $this->created($this->receive($s, new SetReceipt([$this->row(501, '20'), $this->row(502, '10')], true), '2'), $s->node('lager'));

        self::assertCount(1, $lager);
        self::assertSame('9000', $lager[0][(string) $s->field('lager_thing')]);
        self::assertSame([
            'neu0' => [(string) $s->field('set_content_thing') => '501', (string) $s->field('set_content_quantity') => '10'],
            'neu1' => [(string) $s->field('set_content_thing') => '502', (string) $s->field('set_content_quantity') => '5'],
        ], $lager[0][(string) $s->field('lager_set_content')]);
    }

    #[Test]
    public function new_content_replaces_the_old_parts_on_an_existing_lager_record(): void
    {
        $s       = $this->structure();
        $changes = $this->receive($s, (new SetReceipt([$this->row(501, '10')], true))->on(800, [801, 802]));
        $removed = array_values(array_map(static fn (array $c): int => $c['record'], array_filter($changes, static fn (array $c): bool => $c['op'] === 'remove_record')));
        $set     = array_values(array_filter($changes, static fn (array $c): bool => $c['op'] === 'set_values' && $c['record'] === 800));

        self::assertSame([801, 802], $removed);
        self::assertCount(1, $set[0]['values'][(string) $s->field('lager_set_content')]);
    }

    #[Test]
    public function a_row_may_create_its_material(): void
    {
        $s       = $this->structure();
        $changes = $this->receive($s, new SetReceipt([new SplitRow(null, new NewThing(3640, '220 µF 25 V'), '220 µF 25 V', '5', null)], false));
        $lots    = $this->created($changes, $s->node('lot'));
        $things  = $this->created($changes, 3640);

        self::assertSame('220 µF 25 V', $things[0][(string) $s->field('label')]);
        self::assertStringStartsWith('@d', $lots[1][(string) $s->field('lot_thing')]);
    }

    #[Test]
    public function a_set_without_content_is_refused(): void
    {
        $this->expectException(StockError::class);
        new SetReceipt([], false);
    }

    private function structure(): Structure
    {
        return Fixture::with([
            'nodes'  => ['set_content' => 12],
            'fields' => ['lager_set_content' => 300, 'set_content_thing' => 301, 'set_content_quantity' => 302, 'lot_from_set' => 303],
        ]);
    }

    private function row(int $thing, string $quantity): SplitRow
    {
        return new SplitRow($thing, null, '', $quantity, null);
    }

    /** @return list<array<string, mixed>> */
    private function receive(Structure $s, SetReceipt $set, string $bought = '1'): array
    {
        $orders    = new Table([70 => [$s->field('order_lines') => ['72']]]);
        $purchases = new Table([72 => [$s->field('label') => ['Kondensator-Set'], $s->field('purchase_undetermined') => ['0'],
            $s->field('purchase_quantity') => [$bought], $s->field('purchase_unit_price') => ['90'], $s->field('purchase_model') => ['9000']]]);
        $money     = new Table([90 => [$s->field('money_amount') => ['12'], $s->field('money_unit') => ['208']]]);

        return (new Bookings($s, '2026-12-03'))->receipt(70, [72 => ReceiptChoice::keep()->asSet($set)], $orders, $purchases, $money, [], 'WE');
    }

    /** @return list<array<string, mixed>> the values set on each record created in this node, in order */
    private function created(array $changes, int $node): array
    {
        $mine = [];
        $out  = [];

        foreach ($changes as $c) {
            if ($c['op'] === 'create_record' && $c['node'] === $node) {
                $mine['@' . $c['ref']] = count($out);
                $out[] = [];
            } elseif ($c['op'] === 'set_values' && isset($mine[$c['record']])) {
                $out[$mine[$c['record']]] = $c['values'];
            }
        }

        return $out;
    }

    /** @return list<string> the quantity of each line, in order */
    private function quantities(array $changes, Structure $s): array
    {
        return array_values(array_map(static fn (array $c): string => (string) $c['values'][(string) $s->field('line_quantity')],
            array_filter($changes, static fn (array $c): bool => $c['op'] === 'set_values' && isset($c['values'][(string) $s->field('line_lot')]))));
    }
}
