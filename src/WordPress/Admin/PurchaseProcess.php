<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\StatusBar;
use TaxmodStock\Core\InboundStage;

/**
 * Stefan 28.12.2026 (card «Ja, wie im Bild»): purchasing and goods in are one area «Einkauf & Wareneingang» with one process
 * bar. The order item is the one Vorgang (his card 23.12., stages Bedarf → Angebot → Einkaufsliste → bestellt → angekommen);
 * «Angebot» is the item's stage inside «Bedarf». The same bar stands on the purchasing page, the goods in page and the area's
 * overviews.
 *
 * Stefan 30.12.2026 (screenshots): «Mindestbestand fehlt jetzt als erstes Kästchen ohne Pfeil. So wie alle, nur davor»; the closed
 * lists stood loose in the menu, so a just booked order was hard to find: «eingebucht und verworfen übereinander und Archiv dann
 * danach». #869 had taken «Eingebucht» and «Archiviert» out of the goods in's bar; they are back, «Verworfen» with its count.
 *
 * ```mermaid
 * flowchart LR
 *   M["Mindestbestand"] -.-> B["Bedarf"] --> E["Einkaufsliste"] --> O["Bestellt"] --> U["Unterwegs"] --> A["Angekommen"] --> T["Test"]
 *   T --> X["Eingebucht | Verworfen"] --> R["Archiv"]
 * ```
 */
final class PurchaseProcess
{
    /** The views that open the purchasing page; the others open the goods in page. */
    private const PURCHASE_TABS = ['nachbestellen', 'bedarf', 'bestellen', 'verworfen'];

    /**
     * @param array<string, int>|null $purchase lists of the purchasing page by tab (bedarf, bestellen, verworfen; nachbestellen only
     *        where its page counted it, D-1692, else the kept count); null reads the kept counts
     * @param array<string, int>|null $inbound  orders per goods in stage by tab, `test` and `all`; null reads the kept counts
     */
    public static function bar(string $active, ?array $purchase = null, ?array $inbound = null): string
    {
        $purchase ??= PurchasePage::stageCounts();
        $inbound  ??= CockpitPage::inboundCounts();
        $stage      = static fn (InboundStage $s, string $label): array => [$s->value, $label, $inbound[$s->value] ?? 0];

        $steps = [
            ['bedarf', __('Demand', 'taxmod-stock'), $purchase['bedarf'] ?? 0],
            ['bestellen', __('Shopping list', 'taxmod-stock'), $purchase['bestellen'] ?? 0],
            $stage(InboundStage::Ordered, __('Ordered', 'taxmod-stock')),
            $stage(InboundStage::Shipped, __('In transit', 'taxmod-stock')),
            $stage(InboundStage::Arrived, __('Arrived', 'taxmod-stock')),
        ];

        // D-1002: «Test» only where testing is set up.
        if (isset($inbound['test'])) {
            $steps[] = ['test', __('Test', 'taxmod-stock'), $inbound['test']];
        }

        // D-1346: the two ends side by side, stacked; the archive after them closes the row (Stefan 19.12. «Archiv gerades Ende»).
        $steps[] = [$stage(InboundStage::Booked, __('Booked in', 'taxmod-stock')), ['verworfen', __('Discarded', 'taxmod-stock'), $purchase['verworfen'] ?? 0]];
        $steps[] = $stage(InboundStage::Archived, __('Archive', 'taxmod-stock'));

        $all  = isset($inbound['all']) ? ['all', __('All', 'taxmod-stock'), $inbound['all']] : ['all', __('All', 'taxmod-stock')];
        // D-1692: the list below minimum reads the whole book; only its own page counts it. Stefan 30.12.2026 («eine 0 erwartet»):
        // the other pages show the count kept from the last run ({@see PurchasePage::keptReorderCount()}).
        $reorder = $purchase['nachbestellen'] ?? PurchasePage::keptReorderCount();
        $lead    = $reorder !== null ? ['nachbestellen', __('Minimum stock', 'taxmod-stock'), $reorder] : ['nachbestellen', __('Minimum stock', 'taxmod-stock')];

        // The box before the arrows needs the modeller's `$lead` (StatusBar since Modeller #1034); an older modeller ignores it.
        return StatusBar::process($steps, self::arrow($active), static fn (string $slug): string => self::url($slug), [], $all, $lead);
    }

    /** The address an arrow opens. */
    public static function url(string $slug): string
    {
        return in_array($slug, self::PURCHASE_TABS, true) ? PurchasePage::url(['tab' => $slug]) : InboundPage::url(['tab' => $slug]);
    }

    /** The arrow a tab of either page stands under; '' for a page beside the process. */
    private static function arrow(string $tab): string
    {
        return match ($tab) {
            'bedarf', 'angebote'     => 'bedarf',
            'bestellen', 'einlesen'  => 'bestellen',
            'bestellt'               => InboundStage::Ordered->value,
            // The demand lists handed on (finished, archived) are found on the archive's page (#869).
            'beendet', 'archiviert'  => InboundStage::Archived->value,
            'nachbestellen', 'verworfen', InboundStage::Ordered->value, InboundStage::Shipped->value, InboundStage::Arrived->value,
            InboundStage::Booked->value, InboundStage::Archived->value, 'test', 'all' => $tab,
            default                  => '',
        };
    }
}
