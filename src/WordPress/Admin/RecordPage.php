<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\StockService;

/**
 * Logistik › Datensatz (D-1666): any record the eye opens that no page of this module keeps — read-only through the modeller's
 * `taxmod_record_view`, «Bearbeiten» through its record editor and that editor's right, «Verwendet von» drawn when opened.
 *
 * ```mermaid
 * flowchart LR
 *   A["Auge"] -->|"taxmod_record_home: kein eigener Ast"| R["Datensatz"]
 *   R --> V["taxmod_record_view (lesen)"]
 *   R -->|"Recht Daten schreiben"| E["taxmod_record_editor"]
 *   R -->|"aufgeklappt"| U["Verwendet von (nachgeladen)"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1666, D-1483, D-1025
 */
final class RecordPage
{
    public const PAGE = Pages::RECORD;

    /** The lazy section «Verwendet von» (D-1147's loader). */
    public const DETAILS = 'stock_record_referrers';

    private const EDIT = 'bearbeiten';

    public function __construct(private readonly StockService $stock = new StockService())
    {
    }

    public static function url(int $record, bool $edit = false): string
    {
        return add_query_arg(array_filter([
            'page'                                                      => self::PAGE,
            \Taxmod\WordPress\Admin\NodesScreen::openRecordArgument() => (string) $record,
            self::EDIT                                                  => $edit ? '1' : '',
        ]), admin_url('admin.php'));
    }

    /** The host's own address the modeller's links come back to; the record is named by them. */
    public static function hostUrl(): string
    {
        return add_query_arg(['page' => self::PAGE], admin_url('admin.php'));
    }

    public function render(): string
    {
        $record = absint(wp_unslash((string) ($_GET[\Taxmod\WordPress\Admin\NodesScreen::openRecordArgument()] ?? '0')));
        $title  = __('Record', 'taxmod-stock');
        $word   = '';

        if ($record > 0) {
            try {
                $word = $this->stock->recordLabels([$record])[$record] ?? '';
            } catch (StockError) {
                $word = '';
            }
        }

        $back = wp_get_referer();
        $back = is_string($back) && $back !== '' ? $back : add_query_arg(['page' => Pages::COCKPIT], admin_url('admin.php'));
        // Earth r89: the modeller's save comes back here with its refusal in `taxmod_message`; the page draws it like the modeller's.
        $said = self::refusal();
        // D-1665: the page type «Satz» — head «← Datensatz – Name», the bar, the details, the folded sections.
        $page = static fn (string $details, string $bar = '', array $sections = []): string => Screen::record($title, [
            'kind'      => $title,
            'name'      => $record <= 0 ? '' : ($word === '' ? '#' . $record : $word) . ' · #' . $record,
            'back'      => $back,
            'backLabel' => __('Back', 'taxmod-stock'),
            // Stefan 2026-12-18: the head every record page has, here for any record the eye opens.
            'head'      => $record > 0 ? ['record' => $record] : [],
            'bar'       => $bar,
            'details'   => $said . $details,
            'sections'  => $sections,
        ], (string) TAXMOD_STOCK_VERSION, __('Logistics', 'taxmod-stock'));

        if ($record <= 0) {
            return $page('<div class="notice notice-warning inline"><p>' . esc_html__('No record chosen.', 'taxmod-stock') . '</p></div>');
        }

        if (isset($_GET[self::EDIT]) && current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA)) {
            // D-1025: changing the record is the record editor's, with its right and its own bar — no second way to write.
            $form = (string) apply_filters('taxmod_record_editor', '', $record, self::url($record), []);

            return $page($form === '' ? StockPage::editorMissing() : $form);
        }

        $view = (string) apply_filters('taxmod_record_view', '', $record, self::hostUrl(), 'record');

        if ($view === '') {
            return $page('<div class="notice notice-warning inline"><p>' . esc_html__('This record does not exist, or the Taxonomy Modeller is too old for the record view.', 'taxmod-stock') . '</p></div>');
        }

        $bar = current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA)
            ? Bar::buttons([[ListPage::button(__('Edit', 'taxmod-stock'), self::url($record, true), icon: 'edit')]])
            : '';

        // A folded section loads what it holds on its first opening (ListPage's loader), so nothing is asked until then (D-1666).
        return $page($view, $bar, [
            ['title' => __('Used by', 'taxmod-stock'), 'open' => false, 'html' => ListPage::lazyDetails(self::DETAILS, ['record' => (string) $record])],
        ]);
    }

    /**
     * Earth r89: a refusal of the record editor's save («taxmod_message», as on the modeller's page, D-1909) — on the page,
     * whole, as an error (D-1916); «ok» and nothing say nothing here.
     */
    private static function refusal(): string
    {
        $message = isset($_GET['taxmod_message']) ? sanitize_text_field(rawurldecode(wp_unslash((string) $_GET['taxmod_message']))) : '';

        return $message === '' || $message === 'ok' ? '' : '<div class="notice notice-error inline is-dismissible"><p>' . esc_html($message) . '</p></div>';
    }

    /**
     * The section «Verwendet von», asked only when it is opened (his word 2026-12-03: «nicht automatisch laden sondern nur wenn der
     * bereich aufgeklappt wird»).
     *
     * @param array<string, string> $args
     */
    public function referrers(array $args): string
    {
        $record = absint($args['record'] ?? '0');
        $html   = $record > 0 ? (string) apply_filters('taxmod_record_view', '', $record, self::hostUrl(), 'referrers') : '';

        return $html !== '' ? $html : '<p class="description">' . esc_html__('No other record refers to this.', 'taxmod-stock') . '</p>';
    }
}
