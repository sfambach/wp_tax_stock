<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\InboundChanges;
use TaxmodStock\Core\InboundOrder;
use TaxmodStock\Core\InboundStage;
use TaxmodStock\Core\PurchaseStatus;

/** D-1411, his word 2026-11-16 «Ich glaube hier fehlt ein status auf positionsebene»: each purchase stands in its own stage. */
final class PurchaseStatusTest extends TestCase
{
    #[Test]
    public function each_rule_of_the_purchase_status_holds_in_its_order(): void
    {
        $s       = Fixture::structure();
        $shipped = new InboundOrder(7, null, '2026-11-13', null, ['A1']);
        $all     = PurchaseStatus::of($s, $shipped, [1, 2, 3, 4, 5], [3 => '2026-11-16', 4 => '2026-11-16', 1 => '2026-11-16'], [2 => true, 4 => true], [1 => true]);

        self::assertSame(PurchaseStatus::NotStocked, $all[1], 'closed without stock wins over its date');
        self::assertSame(PurchaseStatus::Booked, $all[2], 'a lot names it');
        self::assertSame(PurchaseStatus::Arrived, $all[3], 'its own date');
        self::assertSame(PurchaseStatus::Booked, $all[4], 'booked wins over its date');
        self::assertSame(PurchaseStatus::Shipped, $all[5], 'the order has a tracking number');
        self::assertSame([1 => PurchaseStatus::Ordered], PurchaseStatus::of($s, new InboundOrder(7, null, '2026-11-13', null, []), [1], [], [], []));
    }

    #[Test]
    public function the_order_date_speaks_for_its_purchases_only_while_none_has_its_own(): void
    {
        $s       = Fixture::structure();
        $arrived = new InboundOrder(7, null, '2026-11-13', '2026-11-16', []);

        self::assertSame([1 => PurchaseStatus::Arrived, 2 => PurchaseStatus::Arrived], PurchaseStatus::of($s, $arrived, [1, 2], [], [], []), 'an order before D-1411');
        self::assertSame([1 => PurchaseStatus::Arrived, 2 => PurchaseStatus::Shipped], PurchaseStatus::of($s, $arrived, [1, 2], [1 => '2026-11-16'], [], []), 'one with its own date: the other is still on its way');
        self::assertSame([1 => PurchaseStatus::Arrived], PurchaseStatus::of($s, new InboundOrder(7, 205, null, null, []), [1], [], [], []), 'status partial, the old way');
    }

    #[Test]
    public function an_order_stands_in_every_stage_one_of_its_purchases_stands_in(): void
    {
        $s     = Fixture::structure();
        $order = new InboundOrder(7, null, '2026-11-13', '2026-11-16', ['A1'], [], false, false,
            [1 => PurchaseStatus::Arrived, 2 => PurchaseStatus::Shipped, 3 => PurchaseStatus::NotStocked]);

        self::assertSame(InboundStage::Arrived, $order->stage($s), 'the furthest open stage');
        self::assertSame([InboundStage::Shipped, InboundStage::Arrived, InboundStage::Booked], $order->stages($s));
        self::assertSame([1], $order->purchasesIn(InboundStage::Arrived, [1, 2, 3]));
        self::assertSame([2], $order->purchasesIn(InboundStage::Shipped, [1, 2, 3]));
        self::assertSame([3], $order->purchasesIn(InboundStage::Booked, [1, 2, 3]));
        self::assertSame([InboundStage::Booked], (new InboundOrder(7, 206, null, '2026-11-16', [], [], false, false, [1 => PurchaseStatus::Booked]))->stages($s));
    }

    #[Test]
    public function arriving_dates_the_ticked_purchases_and_the_order_only_while_it_has_none(): void
    {
        $order = new InboundOrder(7, null, null, null, ['A1'], [], false, false, [1 => PurchaseStatus::Shipped, 2 => PurchaseStatus::Shipped, 3 => PurchaseStatus::Booked]);

        self::assertSame([
            ['op' => 'set_values', 'record' => '7', 'values' => ['50' => '2026-11-16']],
            ['op' => 'set_values', 'record' => '1', 'values' => ['60' => '2026-11-16']],
        ], (new InboundChanges(50, 51, 60))->purchasesArrived($order, [1, 3], '2026-11-16 19:00'));

        $here = new InboundOrder(7, null, null, '2026-11-10', [], [], false, false, [1 => PurchaseStatus::Shipped]);
        self::assertSame([['op' => 'set_values', 'record' => '1', 'values' => ['60' => '2026-11-16']]], (new InboundChanges(50, 51, 60))->purchasesArrived($here, [1], '2026-11-16'), '«Eingegangen am» is not overwritten');
        self::assertSame([['op' => 'set_values', 'record' => '7', 'values' => ['50' => '2026-11-16']]], (new InboundChanges(50, 51))->purchasesArrived($order, [1], '2026-11-16'), 'without the field: the order as before');
    }

    /** e2e 12.12.: «Nicht angekommen» on the last arrived purchase of a partly booked order stayed under «Angekommen». */
    #[Test]
    public function stepping_back_beside_a_booked_purchase_leaves_the_status_no_word(): void
    {
        $order = new InboundOrder(7, 99, null, null, [], [], false, false, [1 => PurchaseStatus::Arrived, 2 => PurchaseStatus::Booked, 3 => PurchaseStatus::Shipped]);
        $c     = new InboundChanges(50, 51, 60);

        self::assertSame([
            ['op' => 'set_values', 'record' => '1', 'values' => ['60' => '']],
            ['op' => 'set_values', 'record' => '2', 'values' => ['60' => '2026-12-12']],
        ], $c->purchasesNotArrived($order, [1], [1 => '2026-12-10'], false, '2026-12-12'), 'the booked one carries the day, the status «teilweise» no longer speaks');
        self::assertSame([
            ['op' => 'set_values', 'record' => '2', 'values' => ['60' => '2026-12-12']],
        ], $c->purchasesNotArrived($order, [1], [], false, '2026-12-12'), 'only the status spoke: the same');

        $two = new InboundOrder(7, 99, null, null, [], [], false, false, [1 => PurchaseStatus::Arrived, 4 => PurchaseStatus::Arrived, 2 => PurchaseStatus::Booked]);
        self::assertSame([
            ['op' => 'set_values', 'record' => '1', 'values' => ['60' => '']],
            ['op' => 'set_values', 'record' => '4', 'values' => ['60' => '2026-12-12']],
        ], $c->purchasesNotArrived($two, [1], [], false, '2026-12-12'), 'the status alone spoke: the other one gets a day, not an empty one');

        $s       = Fixture::structure();
        $partial = new InboundOrder(7, $s->value('status_partial'), null, null, [], [], false, false, []);
        self::assertSame(PurchaseStatus::Arrived, PurchaseStatus::of($s, $partial, [1, 2], [], [2 => true], [])[1], 'before: «teilweise» spoke for it');
        self::assertSame(PurchaseStatus::Shipped, PurchaseStatus::of($s, $partial, [1, 2], [2 => '2026-12-12'], [2 => true], [])[1], 'afterwards it stands under «Versendet» again');
    }

    /** e2e 12.12. (85063): one purchase, «zugestellt» by the delivery message — the status steps back with it. */
    #[Test]
    public function the_last_arrived_purchase_steps_the_delivered_status_back(): void
    {
        $order = new InboundOrder(7, 41, null, '2026-12-10', [], [], false, false, [1 => PurchaseStatus::Arrived]);
        $c     = new InboundChanges(50, 51, 60);

        self::assertSame([['op' => 'set_values', 'record' => '7', 'values' => ['52' => '40']]], $c->deliveredBack($order, [1], 52, 41, 40));
        self::assertSame([['op' => 'set_values', 'record' => '7', 'values' => ['52' => '40']]], $c->deliveredBack($order, null, 52, 41, 40), 'the whole order likewise');

        $two = new InboundOrder(7, 41, null, '2026-12-10', [], [], false, false, [1 => PurchaseStatus::Arrived, 2 => PurchaseStatus::Arrived]);
        self::assertSame([], $c->deliveredBack($two, [1], 52, 41, 40), 'another one stays arrived: its own day speaks, the status stays');
        self::assertSame([], $c->deliveredBack(new InboundOrder(7, 99, null, null, [], [], false, false, [1 => PurchaseStatus::Arrived]), [1], 52, 41, 40), 'another status is left alone');
    }

    #[Test]
    public function stepping_back_leaves_the_other_purchases_arrived(): void
    {
        $order = new InboundOrder(7, null, null, '2026-11-16', [], [], false, false, [1 => PurchaseStatus::Arrived, 2 => PurchaseStatus::Arrived]);

        self::assertSame([
            ['op' => 'set_values', 'record' => '1', 'values' => ['60' => '']],
            ['op' => 'set_values', 'record' => '2', 'values' => ['60' => '2026-11-16']],
        ], (new InboundChanges(50, 51, 60))->purchasesNotArrived($order, [1], []), 'the order date alone spoke: the other gets it as its own');
        self::assertSame([['op' => 'set_values', 'record' => '1', 'values' => ['60' => '']]], (new InboundChanges(50, 51, 60))->purchasesNotArrived($order, [1], [1 => '2026-11-16', 2 => '2026-11-15']));
        self::assertSame([
            ['op' => 'set_values', 'record' => '1', 'values' => ['60' => '']],
            ['op' => 'set_values', 'record' => '7', 'values' => ['50' => '']],
        ], (new InboundChanges(50, 51, 60))->purchasesNotArrived($order, [1], [1 => '2026-11-16']), 'the last own day goes: the order date would speak for all again, it goes too');
        self::assertSame([['op' => 'set_values', 'record' => '7', 'values' => ['50' => '']]], (new InboundChanges(50, 51, 60))->purchasesNotArrived($order, [1, 2], []), 'all of them: the order steps back');
        self::assertSame([
            ['op' => 'set_values', 'record' => '7', 'values' => ['50' => '']],
            ['op' => 'set_values', 'record' => '2', 'values' => ['60' => '']],
        ], (new InboundChanges(50, 51, 60))->notArrived($order, 0, [2 => '2026-11-15']));
    }
}
