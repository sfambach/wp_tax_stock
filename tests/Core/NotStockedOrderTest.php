<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\NotStocked;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\Table;

/** His word 2026-12-03: a whole order closed as «privat» at once — only its open purchases — and taken back (D-1611). */
final class NotStockedOrderTest extends TestCase
{
    #[Test]
    public function every_open_purchase_is_closed_and_a_booked_one_stays(): void
    {
        $s       = Fixture::structure();
        $changes = (new NotStocked($s))->closeAll(70, 'privat', $this->orders(), new Table([]), [71 => true]);

        self::assertSame(['72', '73', '70'], array_column($changes, 'record'));
        self::assertSame('privat', $changes[0]['values'][(string) $s->field('purchase_not_stocked')]);
        self::assertSame((string) $s->value('status_received'), $changes[2]['values'][(string) $s->field('order_status')], 'nothing left: received');
    }

    #[Test]
    public function an_order_with_nothing_open_is_refused(): void
    {
        $s = Fixture::structure();
        $this->expectException(StockError::class);
        (new NotStocked($s))->closeAll(70, 'privat', $this->orders(), $this->closed($s, [72, 73]), [71 => true]);
    }

    #[Test]
    public function taking_it_back_opens_every_closed_purchase_and_the_status_follows(): void
    {
        $s       = Fixture::structure();
        $changes = (new NotStocked($s))->reopenAll(70, $this->orders(), $this->closed($s, [72, 73]), [71 => true]);

        self::assertSame(['72', '73', '70'], array_column($changes, 'record'));
        self::assertSame('', $changes[1]['values'][(string) $s->field('purchase_not_stocked')]);
        self::assertSame((string) $s->value('status_partial'), $changes[2]['values'][(string) $s->field('order_status')]);
    }

    private function orders(): Table
    {
        return new Table([70 => [Fixture::structure()->field('order_lines') => ['71', '72', '73']]]);
    }

    /** @param list<int> $ids */
    private function closed(\TaxmodStock\Core\Structure $s, array $ids): Table
    {
        return new Table(array_fill_keys($ids, [$s->field('purchase_not_stocked') => ['privat']]));
    }
}
