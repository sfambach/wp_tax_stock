<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\WordPress\Admin\ModulePage;

/** Stefan 2026-12-01, «die links … zum material funktionieren nicht»: a `module=` link naming a stock object leads to it. */
final class StrayObjectLinkTest extends TestCase
{
    #[Test]
    public function a_material_link_leads_to_its_stock_view(): void
    {
        self::assertSame(
            ['args' => ['page' => 'taxmod-stock', 'tab' => 'material', 'thing' => 86501, 'view' => 'bestand'], 'anchor' => ''],
            ModulePage::strayObjectTarget(['page' => 'taxmod-lager-modul', 'module' => 'material', 'thing' => '86501'])
        );
    }

    #[Test]
    public function a_known_view_is_kept_and_an_unknown_one_becomes_bestand(): void
    {
        self::assertSame('daten', ModulePage::strayObjectTarget(['thing' => '5', 'view' => 'daten'])['args']['view'] ?? null);
        self::assertSame('bestand', ModulePage::strayObjectTarget(['thing' => '5', 'view' => '<x>'])['args']['view'] ?? null);
    }

    #[Test]
    public function a_lot_link_shows_the_empty_lots_and_jumps_to_its_line(): void
    {
        self::assertSame(
            ['args' => ['page' => 'taxmod-stock', 'tab' => 'material', 'thing' => 45766, 'view' => 'bestand', 'leere' => '1'], 'anchor' => '#taxmod-stock-lot-43386'],
            ModulePage::strayObjectTarget(['module' => 'posten', 'thing' => '45766', 'lot' => '43386'])
        );
    }

    #[Test]
    public function a_place_and_an_order_lead_to_their_pages(): void
    {
        self::assertSame(['page' => 'taxmod-stock', 'tab' => 'lagerstruktur', 'ort' => 7], ModulePage::strayObjectTarget(['ort' => '7'])['args'] ?? null);
        self::assertSame(['page' => 'taxmod-logistik', 'order' => 9], ModulePage::strayObjectTarget(['order' => '9'])['args'] ?? null);
    }

    #[Test]
    public function a_link_naming_no_object_stays_unknown(): void
    {
        self::assertNull(ModulePage::strayObjectTarget(['module' => 'material']));
        self::assertNull(ModulePage::strayObjectTarget(['thing' => '-3']));
        self::assertNull(ModulePage::strayObjectTarget(['thing' => ['1']]));
    }
}
