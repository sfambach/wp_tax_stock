<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\InboundArchive;
use TaxmodStock\Core\InboundChanges;
use TaxmodStock\Core\InboundOrder;
use TaxmodStock\Core\InboundStage;
use TaxmodStock\Core\PurchaseStatus;

/** D-1638, his word 2026-12-02 «zurück in den wareneingang holen»: a purchase of the history comes back under «Angekommen». */
final class FetchBackTest extends TestCase
{
    private function archive(): InboundArchive
    {
        return new InboundArchive('2026-10-01', 30, '2026-12-02');
    }

    #[Test]
    public function a_history_order_stays_archived_until_a_purchase_has_its_own_arrival(): void
    {
        $s       = Fixture::structure();
        $plain   = new InboundOrder(7, null, '2019-10-22', '2019-10-22', [], [], false, false, [1 => PurchaseStatus::Arrived, 2 => PurchaseStatus::Arrived]);
        $fetched = new InboundOrder(7, null, '2019-10-22', '2019-10-22', [], [], false, false, [1 => PurchaseStatus::Arrived, 2 => PurchaseStatus::Shipped], [1 => true]);

        self::assertSame(InboundStage::Archived, $plain->stage($s, $this->archive()), 'the order date alone keeps it history');
        self::assertSame(InboundStage::Arrived, $fetched->stage($s, $this->archive()));
        self::assertSame([InboundStage::Arrived], $fetched->stages($s, $this->archive()), 'the purchase not fetched does not turn up under «Versendet»');
    }

    #[Test]
    public function a_booked_purchase_with_its_own_date_does_not_bring_the_history_forward(): void
    {
        $order = new InboundOrder(7, null, '2019-10-22', null, [], [], false, false, [1 => PurchaseStatus::Booked], [1 => true]);

        self::assertFalse($order->fetchedBack());
        self::assertSame(InboundStage::Archived, $order->stage(Fixture::structure(), $this->archive()));
    }

    #[Test]
    public function the_archive_days_run_from_the_booking(): void
    {
        $s     = Fixture::structure();
        $today = $this->archive();

        self::assertSame(InboundStage::Booked, (new InboundOrder(7, null, '2019-10-22', '2019-10-22', [], [], false, true, [], [], '2026-12-02'))->stage($s, $today), 'booked today: under «Eingebucht» for the set days');
        self::assertSame(InboundStage::Archived, (new InboundOrder(7, null, '2019-10-22', '2019-10-22', [], [], false, true, [], [], '2019-10-22'))->stage($s, $today), 'booked long ago: archived');
        self::assertSame(InboundStage::Archived, (new InboundOrder(7, null, '2019-10-22', '2019-10-22', [], [], false, true))->stage($s, $today), 'without a booking day the receipt day counts, as before');
    }

    #[Test]
    public function fetching_dates_each_purchase_without_its_own_day_and_leaves_closed_ones(): void
    {
        $order = new InboundOrder(7, null, '2019-10-22', '2019-10-22', [], [], false, false, [1 => PurchaseStatus::Booked, 2 => PurchaseStatus::Arrived, 3 => PurchaseStatus::NotStocked, 4 => PurchaseStatus::Arrived]);

        self::assertSame([
            ['op' => 'set_values', 'record' => '1', 'values' => ['60' => '2026-12-02']],
            ['op' => 'set_values', 'record' => '2', 'values' => ['60' => '2026-12-02']],
        ], (new InboundChanges(50, 51, 60))->purchasesFetched($order, [1, 2, 3, 4], [4 => '2026-12-01'], '2026-12-02 11:00'));
    }

    #[Test]
    public function back_out_of_a_fetched_history_order_keeps_its_receipt_day(): void
    {
        $order = new InboundOrder(7, null, '2019-10-22', '2019-10-22', [], [], false, false, [1 => PurchaseStatus::Arrived, 2 => PurchaseStatus::Shipped], [1 => true]);
        $c     = new InboundChanges(50, 51, 60);

        self::assertSame([['op' => 'set_values', 'record' => '1', 'values' => ['60' => '']]], $c->notArrived($order, 0, [1 => '2026-12-02'], true));
        self::assertSame([['op' => 'set_values', 'record' => '1', 'values' => ['60' => '']]], $c->purchasesNotArrived($order, [1, 2], [1 => '2026-12-02'], true));
    }
    #[Test]
    public function a_received_history_order_comes_forward_once_a_purchase_is_fetched(): void
    {
        // Stefan 13.12.: AliExpress order 47797 (2025, status «eingegangen», nothing booked) stayed archived after «Zurück in Wareneingang».
        $s       = Fixture::structure();
        $plain   = new InboundOrder(7, 206, '2025-10-14', null, [], [], false, false, [1 => PurchaseStatus::Arrived]);
        $fetched = new InboundOrder(7, 206, '2025-10-14', null, [], [], false, false, [1 => PurchaseStatus::Arrived], [1 => true]);

        self::assertSame(InboundStage::Archived, $plain->stage($s, $this->archive()));
        self::assertSame(InboundStage::Arrived, $fetched->stage($s, $this->archive()));
        self::assertSame([InboundStage::Arrived], $fetched->stages($s, $this->archive()));
    }
}
