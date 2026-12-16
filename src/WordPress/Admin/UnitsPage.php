<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\Table;
use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\StockService;

/**
 * Logistik › Einstellungen › Einheiten (D-1771): the units in one table — quantity, unit, symbol, factor and offset towards the
 * quantity's reference unit, whether it takes a prefix — and the prefixes with their factors. Stefan 15.12. 10:22: «Wizard-Seite im
 * Logistikmodul … unabhängig von der internen Speicherung leicht zu pflegen»; the nodes stay where D-1770 put them, each change
 * is one act of the modeller and «Rückgängig» takes the last one back.
 *
 * ```mermaid
 * flowchart LR
 *   T["Tabelle: Größe · Einheit · Zeichen · Faktor · Offset · Präfix"] -->|"+ Größe · + Einheit · Bearbeiten · Als Bezugseinheit"| A["ein Akt des Modellers"]
 *   P["Tabelle: Präfixe · Zeichen · Faktor"] -->|"+ Präfix · Bearbeiten"| A
 *   A -->|Rückgängig| T
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1770, D-1771
 */
final class UnitsPage
{
    public const PAGE   = Pages::UNITS;
    public const ACTION = 'taxmod_stock_units';

    private const NOTICE      = 'taxmod_stock_units_notice_';
    private const UNDO        = 'taxmod_stock_units_undo_';
    private const UNITS_FORM  = 'taxmod-stock-units';
    private const PREFIX_FORM = 'taxmod-stock-prefixes';

    public function __construct(private readonly StockService $stock = new StockService())
    {
    }

    public static function url(): string
    {
        return add_query_arg(['page' => self::PAGE], admin_url('admin.php'));
    }

    /** @param array<string, string> $args the list's page and size (D-1545) */
    private static function pageUrl(array $args): string
    {
        return add_query_arg(['page' => self::PAGE] + $args, admin_url('admin.php'));
    }

    public function render(): string
    {
        $html  = Notice::take(self::NOTICE, true);
        $title = __('Units', 'taxmod-stock');

        if (! $this->stock->canKeepUnits()) {
            return Screen::list($title, [['kinds' => $title, 'count' => 0, 'bar' => '', 'table' => '', 'notice' => $html . '<div class="notice notice-warning inline"><p>' . esc_html__('The Taxonomy Modeller is too old for maintaining the units (from 0.2.401).', 'taxmod-stock') . '</p></div>']], '', (string) TAXMOD_STOCK_VERSION);
        }

        try {
            $katalog = $this->stock->unitCatalogue();
        } catch (StockError $e) {
            return Screen::list($title, [['kinds' => $title, 'count' => 0, 'bar' => '', 'table' => '', 'notice' => $html . '<div class="notice notice-error"><p>' . esc_html(Messages::of($e)) . '</p></div>']], '', (string) TAXMOD_STOCK_VERSION);
        }

        $einheiten = 0;

        foreach ($katalog['quantities'] as $menge) {
            $einheiten += count($menge['units']);
        }

        return Screen::list($title, [
            ['kinds' => __('Units', 'taxmod-stock'), 'count' => $einheiten, 'notice' => $html, 'hint' => __('Factor and offset convert into the reference unit of their quantity: reference value = value × factor + offset. Only units of one quantity are comparable; a quantity without a reference unit compares only equal units.', 'taxmod-stock')]
                + $this->unitList($katalog['quantities']),
            ['kinds' => __('Prefixes', 'taxmod-stock'), 'count' => count($katalog['prefixes'])] + $this->prefixList($katalog['prefixes']),
        ], '', (string) TAXMOD_STOCK_VERSION);
    }

    /** admin-post: capability → nonce → validate → sanitize → act → back to the page with a notice. */
    public function handle(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        Acts::nonce(self::ACTION);

        $text = static fn (string $key): string => sanitize_text_field(wp_unslash((string) ($_POST[$key] ?? '')));
        $node = absint($_POST['knoten'] ?? 0);
        $user = get_current_user_id();

        try {
            $done = match (sanitize_key((string) ($_POST['booking'] ?? ''))) {
                'groesse'     => [$this->stock->addQuantity($text('name')), sprintf(/* translators: %s: quantity */ __('Quantity «%s» created.', 'taxmod-stock'), $text('name'))],
                'einheit'     => [$this->stock->addUnit(absint($_POST['groesse'] ?? 0), $text('name'), $text('zeichen'), $text('faktor'), $text('offset'), ! empty($_POST['praefix'])), sprintf(/* translators: %s: unit */ __('Unit «%s» created.', 'taxmod-stock'), $text('name'))],
                'bearbeiten'  => [$this->stock->editUnit($node, $text('name'), $text('zeichen'), $text('faktor'), $text('offset'), ! empty($_POST['praefix']), absint($_POST['groesse'] ?? 0)), __('Unit saved.', 'taxmod-stock')],
                'bezug'       => [$this->stock->makeReferenceUnit($node), __('Reference unit changed; the factors of the other units are converted.', 'taxmod-stock')],
                'praefix'     => [$this->stock->keepPrefix($node, $text('name'), $text('zeichen'), $text('faktor')), __('Prefix saved.', 'taxmod-stock')],
                'zuruecknehmen' => [0, $this->takeBack($user)],
                default       => throw StockError::nothingToBook(),
            };

            $done[0] > 0 ? set_transient(self::UNDO . $user, $done[0], 15 * MINUTE_IN_SECONDS) : delete_transient(self::UNDO . $user);
            Notice::remember('success', $done[1], self::NOTICE);
        } catch (StockError $e) {
            Notice::remember('error', Messages::of($e), self::NOTICE);
        }

        wp_safe_redirect(self::url());
        exit;
    }

    private function takeBack(int $user): string
    {
        $act = (int) get_transient(self::UNDO . $user);

        if ($act <= 0) {
            throw StockError::nothingToBook();
        }

        $this->stock->undoUnits($act);

        return __('Undone.', 'taxmod-stock');
    }

    /**
     * One row per unit, grouped by its quantity; the reference unit says so instead of a factor.
     *
     * @param array<int, array{name: string, reference: int, units: array<int, array{name: string, symbol: string, factor: string, offset: string, prefix: bool}>}> $mengen
     * @return array{bar: string, table: string}
     */
    private function unitList(array $mengen): array
    {
        $namen = array_map(static fn (array $menge): string => $menge['name'], $mengen);
        $rows  = [];

        foreach ($mengen as $mid => $menge) {
            if ($menge['units'] === []) {
                $rows[] = ListPage::row(self::UNITS_FORM, 'g' . $mid, [esc_html($menge['name']), '—', '', '', '', ''], '', '');
            }

            foreach ($menge['units'] as $uid => $einheit) {
                $bezug = $menge['reference'] === $uid;
                $rows[] = ListPage::row(self::UNITS_FORM, (string) $uid, [
                    esc_html($menge['name']),
                    $bezug ? '<strong>' . esc_html($einheit['name']) . '</strong>' : esc_html($einheit['name']),
                    esc_html($einheit['symbol']),
                    $bezug ? esc_html__('Reference unit', 'taxmod-stock') : ($einheit['factor'] === '' ? ($menge['reference'] === 0 ? '—' : '<span class="taxmod-alert">' . esc_html__('missing', 'taxmod-stock') . '</span>') : self::factorCell($einheit['factor'], $einheit['factorShown'] ?? '')),
                    esc_html($einheit['offset'] === '' || (float) $einheit['offset'] == 0.0 ? '' : ListPage::number($einheit['offset'], 12)),
                    esc_html($einheit['prefix'] ? __('yes', 'taxmod-stock') : __('no', 'taxmod-stock')),
                ], Bar::buttons([[$this->unitDialog($mid, $uid, $einheit, $namen, $bezug), $this->referenceButton($uid, $einheit['name'], $bezug, $menge['reference'] === 0)]]), '');
            }
        }

        $toolbar = '<div class="alignleft actions">' . Bar::buttons([[$this->quantityDialog(), $this->unitDialog(0, 0, null, $namen, false), $this->undoButton()]]) . '</div>';
        $seite   = ListPage::paged(self::UNITS_FORM, $rows, self::pageUrl(...));

        return [
            'bar'   => Bar::bulk(self::UNITS_FORM, self::ACTION, [], '', $toolbar, false, pages: $seite['pages']),
            'table' => Table::list([
                [__('Quantity kind', 'taxmod-stock'), '12em'], [__('Unit', 'taxmod-stock'), ''], [__('Symbol', 'taxmod-stock'), '6em'],
                [__('Factor', 'taxmod-stock'), '12em'], [__('Offset', 'taxmod-stock'), '8em'], [__('Prefix', 'taxmod-stock'), '5em'],
            ], implode('', $seite['rows']), '', $seite['complete']),
        ];
    }

    /**
     * @param array<int, array{name: string, symbol: string, factor: string}> $praefixe
     * @return array{bar: string, table: string}
     */
    private function prefixList(array $praefixe): array
    {
        $rows = [];

        foreach ($praefixe as $pid => $praefix) {
            $rows[] = ListPage::row(self::PREFIX_FORM, (string) $pid, [
                esc_html($praefix['name']),
                esc_html($praefix['symbol']),
                $praefix['factor'] === '' ? '<span class="taxmod-alert">' . esc_html__('missing', 'taxmod-stock') . '</span>' : self::factorCell($praefix['factor'], $praefix['factorShown'] ?? ''),
            ], Bar::buttons([[$this->prefixDialog($pid, $praefix)]]), '');
        }

        $seite = ListPage::paged(self::PREFIX_FORM, $rows, self::pageUrl(...));

        return [
            'bar'   => Bar::bulk(self::PREFIX_FORM, self::ACTION, [], '', '<div class="alignleft actions">' . Bar::buttons([[$this->prefixDialog(0, null)]]) . '</div>', false, pages: $seite['pages']),
            'table' => Table::list([[__('Prefix', 'taxmod-stock'), ''], [__('Symbol', 'taxmod-stock'), '6em'], [__('Factor', 'taxmod-stock'), '16em']], implode('', $seite['rows']), '', $seite['complete']),
        ];
    }

    /**
     * D-1784: a factor as the model shows it — the converter chosen at the prefixes or the quantity («10²⁴», Stefan 16.12.); the page formats
     * nothing itself. Without one, the number. The cell sorts by the number either way.
     */
    private static function factorCell(string $factor, string $shown): string
    {
        return ListPage::sortedCell($shown !== '' && $shown !== $factor ? $shown : ListPage::number($factor, 12), $factor);
    }

    private function quantityDialog(): string
    {
        return $this->formStart() . ListPage::dialogAction(
            'taxmod-stock-unit-quantity',
            __('+ Quantity kind', 'taxmod-stock'),
            __('New quantity kind', 'taxmod-stock'),
            $this->line(__('Name', 'taxmod-stock'), 'name', '', true)
                . '<p class="description">' . esc_html__('E.g. «Pressure». The quantity\'s first unit becomes its reference unit.', 'taxmod-stock') . '</p>',
            'booking',
            'groesse',
            __('Create', 'taxmod-stock')
        ) . '</form>';
    }

    /**
     * «+ Einheit» (`$unit` 0) or «Bearbeiten» of one: name, symbol, quantity, factor and offset (not at the reference unit), prefix.
     *
     * @param array{name: string, symbol: string, factor: string, offset: string, prefix: bool}|null $einheit
     * @param array<int, string> $mengen
     */
    private function unitDialog(int $quantity, int $unit, ?array $einheit, array $mengen, bool $bezug): string
    {
        if ($mengen === []) {
            return '';
        }

        $neu  = $unit === 0;
        $body = $this->line(__('Name', 'taxmod-stock'), 'name', $einheit['name'] ?? '', true)
            . $this->line(__('Symbol', 'taxmod-stock'), 'zeichen', $einheit['symbol'] ?? '')
            . ($bezug ? '' : '<fieldset class="taxmod-block"><legend>' . esc_html__('Quantity kind', 'taxmod-stock') . '</legend>'
                . ListPage::field(InputKind::Choice, 'groesse', $neu ? '' : (string) $quantity, ['choices' => $mengen, 'lines' => true, 'required' => true]) . '</fieldset>')
            . ($bezug ? '<input type="hidden" name="groesse" value="' . esc_attr((string) $quantity) . '">'
                . '<p class="description">' . esc_html__('Reference unit: factor 1, offset 0. To change, first choose another unit as reference unit.', 'taxmod-stock') . '</p>'
                : $this->decimalField(__('Factor to the reference unit', 'taxmod-stock'), 'faktor', $einheit['factor'] ?? '', ! $neu)
                    . $this->decimalField(__('Offset', 'taxmod-stock'), 'offset', $einheit['offset'] ?? '')
                    . '<p class="description">' . esc_html__('Reference value = value × factor + offset, e.g. inch → metre: 0,0254; Celsius → Kelvin: factor 1, offset 273,15. For the first unit of a quantity both stay empty.', 'taxmod-stock') . '</p>')
            . '<label class="taxmod-block">' . ListPage::field(InputKind::Tick, 'praefix', '1', ['checked' => $einheit['prefix'] ?? false]) . ' ' . esc_html__('takes prefixes (k, M, Ki …)', 'taxmod-stock') . '</label>';

        return $this->formStart($unit) . ListPage::dialogAction(
            'taxmod-stock-unit-' . ($neu ? 'new' : (string) $unit),
            $neu ? __('+ Unit', 'taxmod-stock') : __('Edit', 'taxmod-stock'),
            /* translators: %s: unit */
            $neu ? __('New unit', 'taxmod-stock') : sprintf(__('Edit «%s»', 'taxmod-stock'), $einheit['name'] ?? ''),
            $body,
            'booking',
            $neu ? 'einheit' : 'bearbeiten',
            $neu ? __('Create', 'taxmod-stock') : __('Save', 'taxmod-stock'),
            '',
            $neu ? '' : 'edit'
        ) . '</form>';
    }

    /** «Als Bezugseinheit»: not at the reference unit itself; the factors of the others are counted over in the same act. */
    private function referenceButton(int $unit, string $name, bool $bezug, bool $ohneBezug): string
    {
        if ($bezug) {
            return '';
        }

        $frage = $ohneBezug
            /* translators: %s: unit */
            ? sprintf(__('Set «%s» as the reference unit of this quantity?', 'taxmod-stock'), $name)
            /* translators: %s: unit */
            : sprintf(__('Set «%s» as reference unit? The factors of the other units are converted; no value changes its meaning. Can be undone.', 'taxmod-stock'), $name);

        return $this->formStart($unit, $frage) . ListPage::iconButton('star-filled', __('As reference unit', 'taxmod-stock'), name: 'booking', value: 'bezug') . '</form>';
    }

    /** @param array{name: string, symbol: string, factor: string}|null $praefix */
    private function prefixDialog(int $prefix, ?array $praefix): string
    {
        $neu = $prefix === 0;

        return $this->formStart($prefix) . ListPage::dialogAction(
            'taxmod-stock-prefix-' . ($neu ? 'new' : (string) $prefix),
            $neu ? __('+ Prefix', 'taxmod-stock') : __('Edit', 'taxmod-stock'),
            /* translators: %s: prefix */
            $neu ? __('New prefix', 'taxmod-stock') : sprintf(__('Edit «%s»', 'taxmod-stock'), $praefix['name'] ?? ''),
            $this->line(__('Name', 'taxmod-stock'), 'name', $praefix['name'] ?? '', true)
                . $this->line(__('Symbol', 'taxmod-stock'), 'zeichen', $praefix['symbol'] ?? '')
                . $this->decimalField(__('Factor', 'taxmod-stock'), 'faktor', $praefix['factor'] ?? '', true)
                . '<p class="description">' . esc_html__('E.g. kilo 1000, kibi 1024.', 'taxmod-stock') . '</p>',
            'booking',
            'praefix',
            $neu ? __('Create', 'taxmod-stock') : __('Save', 'taxmod-stock'),
            '',
            $neu ? '' : 'edit'
        ) . '</form>';
    }

    private function undoButton(): string
    {
        if ((int) get_transient(self::UNDO . get_current_user_id()) <= 0) {
            return '';
        }

        return $this->formStart() . ListPage::iconButton('undo', __('Undo last change', 'taxmod-stock'), name: 'booking', value: 'zuruecknehmen') . '</form>';
    }

    private function line(string $label, string $name, string $value, bool $required = false): string
    {
        return '<label class="taxmod-block">' . esc_html($label) . '<br>' . ListPage::field(InputKind::Line, $name, $value, ['required' => $required, 'size' => 30]) . '</label>';
    }

    private function decimalField(string $label, string $name, string $value, bool $required = false): string
    {
        return '<label class="taxmod-block">' . esc_html($label) . '<br>' . ListPage::field(InputKind::Decimal, $name, $value, ['required' => $required, 'size' => 20]) . '</label>';
    }

    /** `$confirm` asks before the form is sent (D-1063). */
    private function formStart(int $node = 0, string $confirm = ''): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline"' . ($confirm === '' ? '' : ListPage::confirm($confirm)) . '>'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . ($node > 0 ? '<input type="hidden" name="knoten" value="' . esc_attr((string) $node) . '">' : '')
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false);
    }
}
