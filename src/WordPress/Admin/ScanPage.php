<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\Link;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Printing\ScanLookup;
use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\Plugin;
use TaxmodStock\WordPress\StockService;

/**
 * Stage 1.7 «Scan-Seite», since Stefan 2026-12-28 the find page of the head's scan field (modeller `HeadScan`): a label code, an EAN
 * or a distributor's label that names exactly one record opens it before the page is drawn ({@see self::openTheOne()}); several are
 * shown as cards with the stock's next steps; a text that is no code is searched by name in every module (filter `taxmod_head_find`).
 * The acts stay on their pages (the links), nothing is booked here.
 *
 * ```mermaid
 * flowchart LR
 *   H["head field · camera · hand scanner"] -->|code| E[ScanLookup] --> R{records}
 *   R -- one --> O["opened at once"]
 *   R -- several --> C["cards: places · quantity · links"]
 *   R -- none --> N["by name: hits of every module, grouped"]
 * ```
 */
final class ScanPage
{
    public const VIEW = 'scannen';

    /** The modeller's head sends `taxmod_code`; `code` stays for the links and the home-screen app made before. */
    public const FIELD = 'taxmod_code';

    private const OLD_FIELD = 'code';

    /** How many records a code may name before the page asks for a better one. */
    private const MAX = 10;

    /** How many hits by name a module shows for one text, and how short a text may be to be searched by name. */
    private const NAME_HITS = 10;

    private const NAME_LEAST = 3;

    public function __construct(private readonly StockService $stock = new StockService())
    {
    }

    public static function url(string $code = ''): string
    {
        return add_query_arg(array_filter(['page' => Pages::COCKPIT, self::VIEW => '1', self::FIELD => $code]), admin_url('admin.php'));
    }

    /** The text the page was sent: the head's field, else the field of before. */
    private static function typed(): string
    {
        $raw = $_GET[self::FIELD] ?? $_GET[self::OLD_FIELD] ?? '';

        return is_string($raw) ? trim(sanitize_text_field(wp_unslash($raw))) : '';
    }

    /**
     * Stefan 2026-12-28 «Ein Scan öffnet direkt Box, Material oder Auftrag»: a code naming exactly one record goes to where it opens —
     * the first link its module gives for the kind (`taxmod_scan_links`), else the modeller's home of the record. Runs on `admin_init`,
     * before anything is drawn.
     */
    public static function openTheOne(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || wp_doing_ajax() || sanitize_key((string) ($_GET['page'] ?? '')) !== Pages::COCKPIT
            || ! isset($_GET[self::VIEW]) || ! current_user_can(StockRights::ofPage(Pages::COCKPIT))) {
            return;
        }

        $typed = self::typed();
        $found = $typed === '' ? [] : ScanLookup::records(ScanLookup::read($typed));

        if (count($found) !== 1) {
            return;
        }

        $page  = new self();
        $links = (array) apply_filters('taxmod_scan_links', [], $page->kindOf($found[0]), $found[0]);
        $to    = $links === [] ? ScanLookup::home($found[0]) : (string) reset($links);

        wp_safe_redirect($to);
        exit;
    }

    /**
     * The stock's hits by name for the head's search: materials and storage places.
     *
     * @param  mixed $hits what other modules found
     * @return list<array{kind: string, title: string, url: string, meta?: string}>
     */
    public static function found(mixed $hits, mixed $term): array
    {
        $hits = is_array($hits) ? array_values($hits) : [];
        $term = is_string($term) ? trim($term) : '';

        if (mb_strlen($term) < self::NAME_LEAST || ! current_user_can(StockRights::ofPage(Pages::COCKPIT))) {
            return $hits;
        }

        $stock = new StockService();

        try {
            foreach ($stock->searchThings($term, self::NAME_HITS) as $thing) {
                $hits[] = ['kind' => __('Material', 'taxmod-stock'), 'title' => $thing['word'], 'url' => StockPage::thingUrl($thing['id'], 'bestand'),
                    'meta' => 'M-' . $thing['id'] . ($thing['node'] === '' ? '' : ' · ' . $thing['node'])];
            }

            $shown = 0;

            foreach ($stock->places() as $place => $name) {
                if ($shown >= self::NAME_HITS || mb_stripos($name, $term) === false) {
                    continue;
                }

                $links  = Plugin::scanLinks([], 'O', $place);
                $hits[] = ['kind' => __('Storage place', 'taxmod-stock'), 'title' => $name, 'url' => (string) reset($links), 'meta' => 'O-' . $place];
                $shown++;
            }
        } catch (StockError) {
            return $hits;
        }

        return $hits;
    }

    public function render(): string
    {
        $typed = self::typed();
        $html  = '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="taxmod-stock-scan-form">'
            . '<input type="hidden" name="page" value="' . esc_attr(Pages::COCKPIT) . '"><input type="hidden" name="' . esc_attr(self::VIEW) . '" value="1">'
            . ListPage::field(InputKind::Line, self::FIELD, $typed, ['id' => 'taxmod-stock-scan-code', 'placeholder' => __('Scan or type a code', 'taxmod-stock'), 'label' => __('Scanned code', 'taxmod-stock'), 'scan' => 'text'])
            . ListPage::button(__('Look up', 'taxmod-stock'))
            . '</form>';

        if ($typed !== '') {
            $html .= $this->result($typed);
        }

        return '<div class="taxmod-stock-scan-page">' . Screen::settings(__('Scan', 'taxmod-stock'), '', '', $html, (string) TAXMOD_STOCK_VERSION) . '</div>';
    }

    private function result(string $typed): string
    {
        $found = ScanLookup::records(ScanLookup::read($typed));
        $head  = '<p class="description">' . esc_html(sprintf(/* translators: %s: the scanned text */ __('Scanned: «%s»', 'taxmod-stock'), $typed)) . '</p>';

        if ($found === []) {
            return $head . $this->byName($typed);
        }

        if (count($found) > self::MAX) {
            return $head . '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(/* translators: %d: records */ __('%d records carry this code; scan a more exact one.', 'taxmod-stock'), count($found))) . '</p></div>';
        }

        return $head . implode('', array_map($this->card(...), $found));
    }

    /** No record carries the text as a code: the hits by name of every module, grouped by their kind. */
    private function byName(string $typed): string
    {
        $hits   = (array) apply_filters('taxmod_head_find', [], $typed);
        $groups = [];

        foreach ($hits as $hit) {
            if (is_array($hit) && isset($hit['kind'], $hit['title'], $hit['url']) && $hit['url'] !== '') {
                $groups[(string) $hit['kind']][] = $hit;
            }
        }

        if ($groups === []) {
            return '<div class="notice notice-warning inline"><p>' . esc_html__('Nothing in the stock carries this code or name.', 'taxmod-stock') . '</p></div>';
        }

        $html = '';

        foreach ($groups as $kind => $rows) {
            $items = '';

            foreach ($rows as $row) {
                $items .= '<li>' . Link::to((string) $row['url'], (string) $row['title'])
                    . (empty($row['meta']) ? '' : ' <span class="taxmod-stock-scan-meta">' . esc_html((string) $row['meta']) . '</span>') . '</li>';
            }

            $html .= '<section class="taxmod-stock-scan-card">' . Screen::title($kind) . '<ul class="taxmod-stock-scan-hits">' . $items . '</ul></section>';
        }

        return $html;
    }

    /** The label letter a found record is shown and opened as: material, lot, place stock row, place; '' for any other. */
    private function kindOf(int $record): string
    {
        if (isset($this->stock->things()->all()[$record])) {
            return 'M';
        }

        if ($this->stock->ledger()->thingOf($record) !== null) {
            return 'P';
        }

        if ($this->stock->placeStockRow($record) !== null) {
            return 'S';
        }

        return isset($this->stock->places()[$record]) ? 'O' : '';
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
