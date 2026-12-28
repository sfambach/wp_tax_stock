<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\StatusBar;
use TaxmodStock\Core\InboundStage;

/**
 * Stefan 28.12.2026 (card «Ja, wie im Bild»): purchasing and goods in are one area «Einkauf & Wareneingang» with one process
 * bar — Bedarf · Einkaufsliste · Bestellt · Unterwegs · Angekommen · Test · Alle. The order item is the one Vorgang (his card
 * 23.12., stages Bedarf → Angebot → Einkaufsliste → bestellt → angekommen); «Angebot» is the item's stage inside «Bedarf».
 * The same bar stands on the purchasing page, the goods in page and the area's overview. «Mindestbestand» feeds the demand
 * and the closed lists (Eingebucht, Verworfen, Archiv) are menu items, not arrows.
 *
 * ```mermaid
 * flowchart LR
 *   B["Bedarf"] --> E["Einkaufsliste"] --> O["Bestellt"] --> U["Unterwegs"] --> A["Angekommen"] --> T["Test"]
 * ```
 */
final class PurchaseProcess
{
    /** The arrows that open the purchasing page; the others open the goods in page. */
    private const PURCHASE_TABS = ['bedarf', 'bestellen'];

    /**
     * @param array<string, int>|null $purchase lists of the purchasing page by tab (bedarf, bestellen); null reads the kept counts
     * @param array<string, int>|null $inbound  orders per goods in stage by tab, `test` and `all`; null reads the kept counts
     */
    public static function bar(string $active, ?array $purchase = null, ?array $inbound = null): string
    {
        $purchase ??= PurchasePage::stageCounts();
        $inbound  ??= CockpitPage::inboundCounts();

        $steps = [
            ['bedarf', __('Demand', 'taxmod-stock'), $purchase['bedarf'] ?? 0],
            ['bestellen', __('Shopping list', 'taxmod-stock'), $purchase['bestellen'] ?? 0],
            [InboundStage::Ordered->value, __('Ordered', 'taxmod-stock'), $inbound[InboundStage::Ordered->value] ?? 0],
            [InboundStage::Shipped->value, __('In transit', 'taxmod-stock'), $inbound[InboundStage::Shipped->value] ?? 0],
            [InboundStage::Arrived->value, __('Arrived', 'taxmod-stock'), $inbound[InboundStage::Arrived->value] ?? 0],
        ];

        // D-1002: «Test» only where testing is set up.
        if (isset($inbound['test'])) {
            $steps[] = ['test', __('Test', 'taxmod-stock'), $inbound['test']];
        }

        return StatusBar::process($steps, self::arrow($active), static fn (string $slug): string => self::url($slug), [],
            isset($inbound['all']) ? ['all', __('All', 'taxmod-stock'), $inbound['all']] : ['all', __('All', 'taxmod-stock')]);
    }

    /** The address an arrow opens. */
    public static function url(string $slug): string
    {
        return in_array($slug, self::PURCHASE_TABS, true) ? PurchasePage::url(['tab' => $slug]) : InboundPage::url(['tab' => $slug]);
    }

    /** The arrow a tab of either page stands under; '' for a list beside the process (Mindestbestand, the closed lists). */
    private static function arrow(string $tab): string
    {
        return match ($tab) {
            'bedarf', 'angebote'     => 'bedarf',
            'bestellen', 'einlesen'  => 'bestellen',
            'bestellt'               => InboundStage::Ordered->value,
            InboundStage::Ordered->value, InboundStage::Shipped->value, InboundStage::Arrived->value, 'test', 'all' => $tab,
            default                  => '',
        };
    }
}
