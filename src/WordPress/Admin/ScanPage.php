<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\Link;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Printing\ScanLookup;
use TaxmodStock\WordPress\StockService;

/**
 * Stage 1.7 «Scan-Seite» (provisional, web only): one field for the phone or a hand scanner — a label code, an EAN or a
 * distributor's label — and what it names with the stock's next steps. A material shows where it lies and how much; a lot
 * its places; a place opens itself. The acts stay on their pages (the links), nothing is booked here.
 *
 * ```mermaid
 * flowchart LR
 *   F["field + camera"] -->|code| E[ScanLookup] --> R{records}
 *   R -- material --> M["places · quantity · links"]
 *   R -- lot --> L["its places · links"]
 *   R -- other --> H["module links / home"]
 * ```
 */
final class ScanPage
{
    public const VIEW = 'scannen';

    public const FIELD = 'code';

    /** How many records a code may name before the page asks for a better one. */
    private const MAX = 10;

    public function __construct(private readonly StockService $stock = new StockService())
    {
    }

    public static function url(string $code = ''): string
    {
        return add_query_arg(array_filter(['page' => Pages::COCKPIT, self::VIEW => '1', self::FIELD => $code]), admin_url('admin.php'));
    }

    public function render(): string
    {
        $typed = sanitize_text_field(wp_unslash((string) ($_GET[self::FIELD] ?? '')));
        $html  = '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="taxmod-stock-scan-form">'
            . '<input type="hidden" name="page" value="' . esc_attr(Pages::COCKPIT) . '"><input type="hidden" name="' . esc_attr(self::VIEW) . '" value="1">'
            . ListPage::field(InputKind::Line, self::FIELD, '', ['id' => 'taxmod-stock-scan-code', 'placeholder' => __('Scan or type a code', 'taxmod-stock'), 'label' => __('Scanned code', 'taxmod-stock'), 'scan' => 'text'])
            . ListPage::button(__('Look up', 'taxmod-stock'))
            . '</form>';

        if ($typed !== '') {
            $html .= $this->result($typed);
        }

        return '<div class="taxmod-stock-scan-page">' . Screen::list(__('Scan', 'taxmod-stock'), [['html' => $html]], '', (string) TAXMOD_STOCK_VERSION) . '</div>';
    }

    private function result(string $typed): string
    {
        $found = ScanLookup::records(ScanLookup::read($typed));
        $head  = '<p class="description">' . esc_html(sprintf(/* translators: %s: the scanned text */ __('Scanned: «%s»', 'taxmod-stock'), $typed)) . '</p>';

        if ($found === []) {
            return $head . '<div class="notice notice-warning inline"><p>' . esc_html__('Nothing in the stock carries this code.', 'taxmod-stock') . '</p></div>';
        }

        if (count($found) > self::MAX) {
            return $head . '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(/* translators: %d: records */ __('%d records carry this code; scan a more exact one.', 'taxmod-stock'), count($found))) . '</p></div>';
        }

        return $head . implode('', array_map($this->card(...), $found));
    }

    /** One found record as a card: its name, the stock it holds and the links of its kind. */
    private function card(int $record): string
    {
        $things = $this->stock->things();
        $ledger = $this->stock->ledger();
        $places = $this->stock->places();

        if (isset($things->all()[$record])) {
            $rows = '';

            foreach ($ledger->lotsOf($record) as $lot) {
                $rows .= $this->lotRows($lot, $places);
            }

            return $this->box($things->word($record), $rows === '' ? '<p>' . esc_html__('Not in stock.', 'taxmod-stock') . '</p>' : '<ul class="taxmod-stock-scan-places">' . $rows . '</ul>', 'M', $record);
        }

        $thing = $ledger->thingOf($record);

        if ($thing !== null) {
            return $this->box($things->word($thing) . ' · #' . $record, '<ul class="taxmod-stock-scan-places">' . $this->lotRows($record, $places) . '</ul>', 'P', $record);
        }

        // Plan 2.0 B9: a place stock label names one row — its material, lot and place with what lies there.
        $row = $this->stock->placeStockRow($record);

        if ($row !== null) {
            $body = '<ul class="taxmod-stock-scan-places"><li><span class="taxmod-stock-scan-qty">' . esc_html(ListPage::number($row['quantity'])) . '</span> '
                . esc_html($places[$row['place']] ?? __('without place', 'taxmod-stock')) . '</li></ul>';

            return $this->box($things->word($row['thing']) . ' · #' . $row['lot'], $body, 'S', $record);
        }

        if (isset($places[$record])) {
            return $this->box($places[$record], '', 'O', $record);
        }

        return $this->box('#' . $record, '', '', $record);
    }

    /** @param array<int, string> $places */
    private function lotRows(int $lot, array $places): string
    {
        $rows = '';

        foreach ($this->stock->ledger()->placesOf($lot) as $place => $quantity) {
            $rows .= '<li><span class="taxmod-stock-scan-qty">' . esc_html(ListPage::number($quantity)) . '</span> '
                . esc_html($places[$place] ?? __('without place', 'taxmod-stock')) . '</li>';
        }

        return $rows;
    }

    private function box(string $title, string $body, string $kind, int $record): string
    {
        /** @var array<string, string> $links */
        $links = (array) apply_filters('taxmod_scan_links', [], $kind, $record);

        if ($links === []) {
            $links = [__('Open', 'taxmod-stock') => ScanLookup::home($record)];
        }

        $acts = '';

        foreach ($links as $label => $url) {
            $acts .= Link::to((string) $url, (string) $label, 'button button-large');
        }

        return '<section class="taxmod-stock-scan-card">' . Screen::title($title) . $body . '<p class="taxmod-stock-scan-acts">' . $acts . '</p></section>';
    }
}
