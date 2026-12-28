<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\Table;
use Taxmod\WordPress\Draw\SelectMarkup;
use Taxmod\WordPress\Admin\Tiles;
use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\StockService;

/**
 * Logistik › Stammdaten › Auswahllisten (D-1474): the model's choice lists (Konstanten, D-1457) kept up in words a person uses —
 * a value added, renamed, merged into another, or deleted when nothing chooses it. Each change is one act of the modeller, and
 * «Rückgängig» takes the last one back.
 *
 * ```mermaid
 * flowchart LR
 *   K["Kacheln: Kategorien"] --> L["Liste: Werte mit «verwendet»"]
 *   L -->|"+ Wert · Umbenennen · Zusammenführen · Löschen"| A["ein Akt des Modellers"] -->|Rückgängig| L
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1474
 */
final class ChoiceListsPage
{
    public const PAGE   = Pages::CHOICES;
    public const ACTION = 'taxmod_stock_choices';

    private const NOTICE    = 'taxmod_stock_choice_notice_';
    private const UNDO      = 'taxmod_stock_choice_undo_';
    private const BULK_FORM = 'taxmod-stock-choices-bulk';

    public function __construct(private readonly StockService $stock = new StockService())
    {
    }

    /** @param array<string, string> $args */
    public static function url(array $args = []): string
    {
        return add_query_arg(array_filter(['page' => self::PAGE] + $args), admin_url('admin.php'));
    }

    public function render(): string
    {
        $html = Notice::take(self::NOTICE, true);
        $page = static fn (string $title, string $body): string => Screen::list($title, [['html' => $body]], '', (string) TAXMOD_STOCK_VERSION);

        if (! $this->stock->canKeepChoiceLists()) {
            return $page(__('Choice lists', 'taxmod-stock'), $html . '<div class="notice notice-warning inline"><p>' . esc_html__('The Taxonomy Modeller is too old for maintaining the choice lists (from 0.2.152).', 'taxmod-stock') . '</p></div>');
        }

        try {
            $tree = $this->stock->choiceTree();
            $root = $this->stock->choiceRoot();
            $node = absint($_GET['tab'] ?? 0);
            $node = isset($tree[$node]) ? $node : $root;

            if ($node === $root) {
                return $page($this->title($tree, $root, $node), $html . Bar::buttons([[$this->undoButton($node)]]) . $this->tiles($tree, $root));
            }

            $record            = $this->list($tree, $root, $node);
            $record['summary'] = $html;

            return Screen::record($this->title($tree, $root, $node), $record, (string) TAXMOD_STOCK_VERSION, __('Logistics', 'taxmod-stock'));
        } catch (StockError $e) {
            return $page(__('Choice lists', 'taxmod-stock'), $html . '<div class="notice notice-error"><p>' . esc_html(Messages::of($e)) . '</p></div>');
        }
    }

    /** admin-post: capability → nonce → validate → sanitize → act → back to the list with a notice. */
    public function handle(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        Acts::nonce(self::ACTION);

        $kind = sanitize_key((string) ($_POST['booking'] ?? ''));
        $list = absint($_POST['liste'] ?? 0);
        $node = absint($_POST['wert'] ?? 0);
        $name = sanitize_text_field(wp_unslash((string) ($_POST['name'] ?? '')));
        $user = get_current_user_id();

        try {
            $done = match ($kind) {
                'neu'            => ['undo' => ['trash', $this->stock->addChoice($list, $name)], 'text' => sprintf(/* translators: %s: value */ __('«%s» created.', 'taxmod-stock'), $name)],
                'umbenennen'     => ['undo' => ['undo', $this->stock->renameChoice($node, $name)], 'text' => sprintf(/* translators: %s: new name */ __('Renamed to «%s».', 'taxmod-stock'), $name)],
                'zusammenfuehren' => ['undo' => ['undo', $this->stock->mergeChoice($node, absint($_POST['in'] ?? 0))], 'text' => __('Merged: all materials now choose the other value, the duplicate is in the trash.', 'taxmod-stock')],
                'loeschen'       => ['undo' => ['undo', $this->stock->trashChoice($node)], 'text' => __('Deleted (trash).', 'taxmod-stock')],
                // D-1755 (Stefan 12.12. «da muss 'n Schalter da sein … das ist erweiterbar und das ist nicht erweiterbar»).
                'erweiterbar'    => ['undo' => ['undo', $this->stock->setExtendable($list, ! empty($_POST['an']))], 'text' => empty($_POST['an'])
                    ? __('«+» in the form switched off for this list.', 'taxmod-stock') : __('«+» in the form switched on for this list.', 'taxmod-stock')],
                'zuruecknehmen'  => ['undo' => null, 'text' => $this->takeBack($user)],
                default          => throw StockError::nothingToBook(),
            };

            if ($done['undo'] === null) {
                delete_transient(self::UNDO . $user);
            } else {
                set_transient(self::UNDO . $user, $done['undo'], 15 * MINUTE_IN_SECONDS);
            }

            Notice::remember('success', $done['text'], self::NOTICE);
        } catch (StockError $e) {
            Notice::remember('error', Messages::of($e), self::NOTICE);
        }

        wp_safe_redirect(self::url(['tab' => (string) $list]));
        exit;
    }

    /** D-1474: the last change of this user — an added value goes to the trash again, any other change is undone by its number. */
    private function takeBack(int $user): string
    {
        $last = get_transient(self::UNDO . $user);

        if (! is_array($last) || count($last) !== 2) {
            throw StockError::nothingToBook();
        }

        [$how, $id] = $last;
        $how === 'trash' ? $this->stock->trashChoice((int) $id) : $this->stock->undoChoice((int) $id);

        return __('Undone.', 'taxmod-stock');
    }

    /** @param array<int, array{name: string, parent: int, class: string, hidden: bool}> $tree */
    private function title(array $tree, int $root, int $node): string
    {
        $path = [];

        for ($at = $node; $at !== $root && isset($tree[$at]); $at = $tree[$at]['parent']) {
            array_unshift($path, $tree[$at]['name']);
        }

        return implode(' › ', [__('Choice lists', 'taxmod-stock'), ...$path]);
    }

    /**
     * The categories below the Konstanten (D-1457: one per module), one tile each with its lists.
     *
     * @param array<int, array{name: string, parent: int, class: string, hidden: bool}> $tree
     */
    private function tiles(array $tree, int $root): string
    {
        $tiles = [];

        foreach ($this->childrenOf($tree, $root) as $child => $name) {
            $tiles[] = Tiles::counted($name, count($this->childrenOf($tree, $child)), self::url(['tab' => (string) $child]));
        }

        return $tiles === [] ? '<p class="description">' . esc_html__('No choice list in the model.', 'taxmod-stock') . '</p>' : Tiles::grid($tiles);
    }

    /**
     * A node's children as rows: a child with values of its own opens as a list, every row says how often it is chosen.
     *
     * Drawn as the modeller's record page (D-1665, D-1675): «← Zurück» first in the bar, the values as its list.
     *
     * @param array<int, array{name: string, parent: int, class: string, hidden: bool}> $tree
     * @return array<string, mixed>
     */
    private function list(array $tree, int $root, int $node): array
    {
        $children = $this->childrenOf($tree, $node);
        $uses     = $this->stock->choiceUses(array_keys($children));
        $up       = $tree[$node]['parent'];
        $count    = sprintf(/* translators: %d: number of values */ _n('%d value', '%d values', count($children), 'taxmod-stock'), count($children));
        // D-1755: the state of the switch stands in words beside the count, not only in the button's tooltip.
        if (($tree[$node]['class'] ?? '') === 'Choice' && $this->stock->canSwitchExtendable()) {
            $count .= ' · ' . (($this->stock->extendableLists([$node])[$node] ?? true) ? __('«+» in the form: on', 'taxmod-stock') : __('«+» in the form: off (list fixed)', 'taxmod-stock'));
        }
        $toolbar  = '<div class="alignleft actions">' . Bar::buttons([[$this->newDialog($node, $tree[$node]['name']), $this->extendableButton($tree, $node), $this->undoButton($node)]]) . '</div>';
        $body     = '';

        foreach ($children as $child => $name) {
            $below = count($this->childrenOf($tree, $child));
            $used  = $uses[$child] ?? 0;
            $label = $below > 0 ? '<strong>' . \Taxmod\WordPress\Admin\Link::to(self::url(['tab' => (string) $child]), $name) . '</strong>' : esc_html($name);

            $body .= ListPage::row(self::BULK_FORM, (string) $child, [
                $label,
                esc_html($below > 0 ? sprintf(/* translators: %d: number of values */ _n('%d value', '%d values', $below, 'taxmod-stock'), $below) : '—'),
                esc_html(ListPage::number($used, 0)),
            ], Bar::buttons([[$this->renameDialog($node, $child, $name), $this->mergeDialog($node, $child, $name, $children), $this->trashButton($node, $child, $name, $used, $below)]]), '');
        }

        if ($body === '') {
            $body = '<tr class="no-items"><td class="colspanchange" colspan="5">' . esc_html__('This list has no value yet.', 'taxmod-stock') . '</td></tr>';
        }

        return [
            'kind'      => __('Choice list', 'taxmod-stock'),
            'name'      => $tree[$node]['name'],
            'back'      => self::url(['tab' => $up === $root ? '' : (string) $up]),
            'backLabel' => __('Back', 'taxmod-stock'),
            // Stefan 2026-12-18: the head every record page has — a list is a node, so its number, its path and how many values it holds.
            'head'      => [
                'line'  => esc_html(sprintf(/* translators: %d: node id */ __('No. %d', 'taxmod-stock'), $node)) . ' · ' . esc_html($this->pathOf($tree, $root, $node)),
                'facts' => [[__('Values', 'taxmod-stock'), esc_html((string) count($children))]],
            ],
            'details'   => Bar::bulk(self::BULK_FORM, self::ACTION, [], $count, $toolbar, false)
                . Table::list([[__('Value', 'taxmod-stock'), ''], [__('Below', 'taxmod-stock'), '8em'], [__('Used', 'taxmod-stock'), '8em']], $body),
        ];
    }

    /**
     * The names from below the lists' root down to the node, joined by «›».
     *
     * @param array<int, array{name: string, parent: int, class: string, hidden: bool}> $tree
     */
    private function pathOf(array $tree, int $root, int $node): string
    {
        $names = [];

        for ($at = $node; $at !== $root && isset($tree[$at]) && count($names) < 32; $at = (int) $tree[$at]['parent']) {
            array_unshift($names, $tree[$at]['name']);
        }

        return implode(' › ', $names);
    }

    /**
     * @param array<int, array{name: string, parent: int, class: string, hidden: bool}> $tree
     * @return array<int, string> child id → name, hidden ones left out
     */
    private function childrenOf(array $tree, int $node): array
    {
        $out = [];

        foreach ($tree as $id => $row) {
            if ($row['parent'] === $node && ! $row['hidden']) {
                $out[$id] = $row['name'];
            }
        }

        return $out;
    }

    private function newDialog(int $list, string $name): string
    {
        return $this->formStart($list) . ListPage::dialogAction(
            'taxmod-stock-choice-new',
            __('+ Value', 'taxmod-stock'),
            /* translators: %s: list */
            sprintf(__('New value in «%s»', 'taxmod-stock'), $name),
            '<label class="taxmod-block">' . esc_html__('Name', 'taxmod-stock') . '<br>' . ListPage::field(InputKind::Line, 'name', '', ['required' => true, 'size' => 40]) . '</label>',
            'booking',
            'neu',
            __('Create', 'taxmod-stock')
        ) . '</form>';
    }

    private function renameDialog(int $list, int $value, string $name): string
    {
        return $this->formStart($list, $value) . ListPage::dialogAction(
            'taxmod-stock-choice-rename-' . $value,
            __('Rename', 'taxmod-stock'),
            /* translators: %s: value */
            sprintf(__('Rename «%s»', 'taxmod-stock'), $name),
            '<label class="taxmod-block">' . esc_html__('New name', 'taxmod-stock') . '<br>' . ListPage::field(InputKind::Line, 'name', $name, ['required' => true, 'size' => 40]) . '</label>',
            'booking',
            'umbenennen',
            __('Rename', 'taxmod-stock'),
            '',
            'edit'
        ) . '</form>';
    }

    /** @param array<int, string> $siblings */
    private function mergeDialog(int $list, int $value, string $name, array $siblings): string
    {
        $options = $siblings;
        unset($options[$value]);

        if ($options === []) {
            return '';
        }

        return $this->formStart($list, $value) . ListPage::dialogAction(
            'taxmod-stock-choice-merge-' . $value,
            __('Merge …', 'taxmod-stock'),
            /* translators: %s: value */
            sprintf(__('Merge «%s»', 'taxmod-stock'), $name),
            '<label class="taxmod-block">' . esc_html__('into', 'taxmod-stock') . '<br>' . SelectMarkup::of('in', $options, null, false, attributes: ['class' => 'taxmod-full-width', 'required' => 'required']) . '</label>'
                . '<p class="description">' . esc_html__('Every material that chose this value then chooses the other; this value goes to the trash. Can be undone.', 'taxmod-stock') . '</p>',
            'booking',
            'zusammenfuehren',
            __('Merge', 'taxmod-stock'),
            '',
            'randomize'
        ) . '</form>';
    }

    /** Only a value nothing chooses and with nothing below it may go; otherwise the button says why it is not offered. */
    private function trashButton(int $list, int $value, string $name, int $used, int $below): string
    {
        if ($used > 0 || $below > 0) {
            $why = $used > 0
                /* translators: %d: number of values choosing it */
                ? sprintf(_n('Chosen %d times – merge first.', 'Chosen %d times – merge first.', $used, 'taxmod-stock'), $used)
                : __('Has values below.', 'taxmod-stock');

            return ListPage::iconButton('trash', __('Delete', 'taxmod-stock'), disabled: $why);
        }

        /* translators: %s: value */
        return $this->formStart($list, $value, sprintf(__('Delete «%s»? It then lies in the trash and can be taken back.', 'taxmod-stock'), $name))
            . ListPage::iconButton('trash', __('Delete', 'taxmod-stock'), name: 'booking', value: 'loeschen') . '</form>';
    }

    /**
     * D-1755: the switch «+ im Formular» of a choice list — on: beside its select in a form a new value can be added; off: the list is
     * fixed there (values the software knows, units …). Only a list of class Auswahl holds it.
     *
     * @param array<int, array{name: string, parent: int, class: string, hidden: bool}> $tree
     */
    private function extendableButton(array $tree, int $node): string
    {
        if (($tree[$node]['class'] ?? '') !== 'Choice' || ! $this->stock->canSwitchExtendable()) {
            return '';
        }

        $on    = $this->stock->extendableLists([$node])[$node] ?? true;
        $label = $on
            ? __('«+» in the form: on – new values directly at the choice field. Click switches off (list fixed).', 'taxmod-stock')
            : __('«+» in the form: off – list fixed. Click switches on.', 'taxmod-stock');

        return $this->formStart($node) . '<input type="hidden" name="an" value="' . ($on ? '' : '1') . '">'
            . ListPage::iconButton($on ? 'unlock' : 'lock', $label, name: 'booking', value: 'erweiterbar') . '</form>';
    }

    /** D-1474: «Rückgängig» for this user's last change on this page, while it is fresh. */
    /** «Letzte Änderung rückgängig» as an icon in the one toolbar, only while this user has a change to take back. */
    private function undoButton(int $node): string
    {
        if (! is_array(get_transient(self::UNDO . get_current_user_id()))) {
            return '';
        }

        $label = __('Undo last change', 'taxmod-stock');

        return $this->formStart($node) . ListPage::iconButton('undo', $label, name: 'booking', value: 'zuruecknehmen') . '</form>';
    }

    /** `$confirm` asks before the form is sent (D-1063), so its button can be the shared one (D-1661). */
    private function formStart(int $list, int $value = 0, string $confirm = ''): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline"' . ($confirm === '' ? '' : ListPage::confirm($confirm)) . '>'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="liste" value="' . esc_attr((string) $list) . '">'
            . ($value > 0 ? '<input type="hidden" name="wert" value="' . esc_attr((string) $value) . '">' : '')
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false);
    }
}
