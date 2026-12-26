<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\Table;
use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Listing\ListView;
use Taxmod\Core\Listing\Wildcard;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\Tiles;
use TaxmodStock\Core\Contacts;
use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\StockService;

/**
 * Logistik › Kontakte (D-1184, D-1185): the contact branch of the model — firms, suppliers, manufacturers, persons. Its nodes are the
 * items of the area in the navigation; the area itself lists all contacts, each node its own and those below it, with a tile per node
 * directly below; a contact opens in the modeller's record editor.
 *
 * ```mermaid
 * flowchart LR
 *   T["Menü: Knoten wählen"] --> K["Kacheln: Unterknoten mit Anzahl"] --> L["Liste: Kontakte des Knotens und darunter"]
 *   L -->|Bearbeiten| E["Satz-Editor des Modellers"]
 *   L -->|"+ Neuer Kontakt"| N["Name → anlegen"] -->|Rückgängig| L
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1184
 */
final class ContactsPage
{
    public const PAGE    = Pages::CONTACTS;
    public const ACTION  = 'taxmod_stock_contacts';
    public const DETAILS = 'stock-contact';

    private const NOTICE    = 'taxmod_stock_contact_notice_';
    private const UNDO      = 'taxmod_stock_contact_undo_';
    private const BULK_FORM = 'taxmod-stock-contacts-bulk';
    private const SEARCH    = 'taxmod-stock-contacts-search';
    private const PER_PAGE  = 50;
    /** The tree overview's name for the open branches the modeller keeps per user (`ListPage::sideTree()`). */
    private const TREE      = 'taxmod_stock_contacts';

    public function __construct(private readonly StockService $stock = new StockService())
    {
    }

    /** @param array<string, string> $args */
    public static function url(array $args = []): string
    {
        return add_query_arg(array_filter(['page' => self::PAGE] + $args), admin_url('admin.php'));
    }

    /** @return array{side: string, main: string} */
    public function render(): array
    {
        $html = Notice::take(self::NOTICE, true);
        // D-1373: the page in the modeller's template.
        $page = static fn (string $body): string => Screen::settings(__('Contacts', 'taxmod-stock'), '', '', $body, (string) TAXMOD_STOCK_VERSION);

        try {
            $tree = $this->stock->contactTree();
            $root = $this->stock->contactRoot();

            if ($root === 0 || $tree === []) {
                return ['side' => '', 'main' => $page($html . '<p class="description">' . esc_html__('The model knows no contact branch (nodes.contact in the stock structure).', 'taxmod-stock') . '</p>')];
            }

            $node    = absint($_GET['tab'] ?? 0);
            $node    = isset($tree[$node]) ? $node : $root;
            $contact = absint($_GET['kontakt'] ?? 0);

            if ($contact > 0) {
                $record            = $this->editor($contact, $node);
                $record['summary'] = $html;

                return ['side' => '', 'main' => Screen::record(__('Contacts', 'taxmod-stock'), $record, (string) TAXMOD_STOCK_VERSION, __('Logistics', 'taxmod-stock'))];
            }

            // F21 (BAU-1), Stefan 18.12.2026 «wo der kleine Baum ist, große Baumansicht»: without a group the groups as the tree over
            // the whole width, a group opened over the whole width with «Zurück zum Baum».
            $search = sanitize_text_field(wp_unslash((string) ($_GET['s'] ?? '')));

            if (! isset($_GET['tab']) && $search === '' && ($overview = $this->overview($root)) !== '') {
                return ['side' => '', 'main' => $page($html . $overview)];
            }

            return ['side' => '', 'main' => $page($html . StockPage::backToTree(self::url()) . $this->list($tree, $root, $node))];
        } catch (StockError $e) {
            return ['side' => '', 'main' => $page($html . '<div class="notice notice-error"><p>' . esc_html(Messages::of($e)) . '</p></div>')];
        }
    }

    /** admin-post: capability → nonce → validate → sanitize → act → back to the list with a notice. */
    public function handle(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA)) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        Acts::nonce(self::ACTION);

        $kind = sanitize_key((string) ($_POST['booking'] ?? ''));
        $node = absint($_POST['gruppe'] ?? 0);
        $user = get_current_user_id();
        $back = ['tab' => (string) $node];

        try {
            if ($kind === 'neu') {
                $created = $this->stock->createContact(
                    $node,
                    sanitize_text_field(wp_unslash((string) ($_POST['name'] ?? ''))),
                    sanitize_text_field(wp_unslash((string) ($_POST['first_name'] ?? '')))
                );
                set_transient(self::UNDO . $user, $created, 15 * MINUTE_IN_SECONDS);
                Notice::remember('success', __('Contact created; the other fields are now ready to fill in.', 'taxmod-stock'), self::NOTICE);
                $back['kontakt'] = (string) $created;
            } elseif ($kind === 'zuruecknehmen') {
                $record = absint($_POST['kontakt'] ?? 0);

                // D-1010: only the step just taken is taken back — the contact this user created, before anything could point at it.
                if ($record === 0 || (int) get_transient(self::UNDO . $user) !== $record) {
                    throw StockError::contactNotUndoable($record);
                }

                $this->stock->removeContact($record);
                delete_transient(self::UNDO . $user);
                Notice::remember('success', __('Undone: the new contact is removed again.', 'taxmod-stock'), self::NOTICE);
            } else {
                throw StockError::nothingToBook();
            }
        } catch (StockError $e) {
            Notice::remember('error', Messages::of($e), self::NOTICE);
        }

        wp_safe_redirect(self::url($back));
        exit;
    }

    /**
     * D-1147: a contact row's materials — those whose «Bezugsquellen» name it — drawn when the row opens.
     *
     * @param array<string, string> $args
     */
    public function listDetails(?string $html, string $source, array $args): ?string
    {
        if ($source !== self::DETAILS || ! current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA)) {
            return $html;
        }

        $things = $this->stock->suppliedBy(absint($args['contact'] ?? 0));

        if ($things === []) {
            return '<p class="description">' . esc_html__('No source in the stock names this contact.', 'taxmod-stock') . '</p>';
        }

        $items = '';

        foreach ($things as $thing => $name) {
            // Nacht-Review 12.12. (lager-rest Nr. 33): the shared link — the material lies in another area and opens in its tab.
            $items .= '<li>' . \Taxmod\WordPress\Admin\Link::to(LogisticsShell::withOrigin(add_query_arg(['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $thing], admin_url('admin.php')), __('Contacts', 'taxmod-stock')),
                $name === '' ? '#' . $thing : $name) . '</li>';
        }

        return '<p><strong>' . esc_html__('Source for', 'taxmod-stock') . '</strong></p><ul class="taxmod-bullets taxmod-flush">' . $items . '</ul>';
    }

    /** @param array<int, array{name: string, parent: int, class: string, hidden: bool}> $tree */
    /** F21: the contact groups as the tree over the whole width, the search above it; a click opens the group's list. */
    private function overview(int $root): string
    {
        $chooser = (string) apply_filters('taxmod_node_chooser', '', [
            'name'     => 'taxmod_stock_contact_group',
            'root'     => $root,
            'inline'   => true,
            'pick_url' => self::url(['tab' => '{id}']),
        ]);

        if ($chooser === '') {
            return '';
        }

        return Bar::list('', '', ListPage::searchBox(self::SEARCH, '', __('Name, group, number …', 'taxmod-stock'), ['page' => self::PAGE, 'tab' => (string) $root]))
            . StockPage::treeOverview(self::TREE, __('Contact groups', 'taxmod-stock'), $chooser, '', __('Click a group to see its contacts and those of the groups below.', 'taxmod-stock'));
    }

    private function list(array $tree, int $root, int $node): string
    {
        $search = sanitize_text_field(wp_unslash((string) ($_GET['s'] ?? '')));
        // Plan 2.0 N7: the column «Rollen» once the model has the field; the search finds a role too.
        $roles  = $this->stock->hasContactRoles();
        $all    = $this->stock->contacts($node);
        $rows   = Contacts::filter($all, $search, Wildcard::matches(...));
        $paged  = absint($_GET['paged'] ?? 1);
        $url    = static fn (array $change): string => self::url($change + ['tab' => (string) $node, 's' => $search]);
        $count  = sprintf(/* translators: %d: number of contacts */ _n('%d contact', '%d contacts', count($rows), 'taxmod-stock'), count($rows));
        $html   = Screen::title($node === $root ? __('All contacts', 'taxmod-stock') : $tree[$node]['name'])
            . $this->tiles($tree, $node, $all)
            // D-1403, his word 2026-11-16 «was ist aus der einen toolbar geworden»: «Neu» stands in the bulk bar's row; D-1500: the
            // search on the right of the same row.
            . Bar::bulk(self::BULK_FORM, self::ACTION, [], $count, $node === $root ? '' : '<div class="alignleft actions">' . Bar::buttons([[$this->newDialog($node, $tree[$node]['name'])]]) . '</div>',
                true, [], ListPage::searchBox(self::SEARCH, $search, $roles ? __('Name, group, role, number …', 'taxmod-stock') : __('Name, group, number …', 'taxmod-stock'), ['page' => self::PAGE, 'tab' => (string) $node]));
        $body   = '';

        foreach (ListView::page($rows, $paged, self::PER_PAGE) as $row) {
            $edit  = esc_url(self::url(['tab' => (string) $node, 'kontakt' => (string) $row['id']]));
            $body .= ListPage::row(self::BULK_FORM, (string) $row['id'], [
                \Taxmod\WordPress\Admin\Link::to(html_entity_decode($edit), (string) $row['id']),
                '<strong>' . \Taxmod\WordPress\Admin\Link::to(html_entity_decode($edit), (string) $row['name']) . '</strong>',
                esc_html($row['group'] === '' ? '—' : $row['group']),
                ...($roles ? [esc_html(($row['roles'] ?? '') === '' ? '—' : $row['roles'])] : []),
                esc_html((string) $row['sources']),
            ], ListPage::iconButton(ListPage::ICON_EDIT, __('Edit', 'taxmod-stock'), html_entity_decode($edit)), ListPage::lazyDetails(self::DETAILS, ['contact' => (string) $row['id']]));
        }

        if ($body === '') {
            $body = '<tr class="no-items"><td class="colspanchange" colspan="6">' . esc_html__('No contact in this group.', 'taxmod-stock') . '</td></tr>';
        }

        $columns = [[__('No.', 'taxmod-stock'), '6em'], [__('Name', 'taxmod-stock'), ''], [__('Group', 'taxmod-stock'), '16em']];
        $columns = array_merge($columns, $roles ? [[__('Roles', 'taxmod-stock'), '14em']] : [], [[__('Sources', 'taxmod-stock'), '9em']]);

        return $html . Table::list($columns, $body)
            . ListPage::pagination(count($rows), $paged, self::PER_PAGE, $url);
    }

    /**
     * D-1185, his word 2026-11-06: «der kontakte knoten selbst ist alle kontakte und zeigt die tiles oben it den unterknoten und anzahl
     * einträge» — one tile per node directly below, with its contacts and those below it; a click opens it.
     *
     * @param array<int, array{name: string, parent: int, class: string, hidden: bool}> $tree
     * @param list<array{id: int, name: string, node: int, group: string, sources: int}> $rows
     */
    private function tiles(array $tree, int $node, array $rows): string
    {
        $children = Contacts::childrenOf($tree, $node);

        if ($children === []) {
            return '';
        }

        $counts = Contacts::counts($tree, $rows);
        $tiles  = [];

        foreach ($children as $child => $name) {
            $tiles[] = Tiles::counted($name, $counts[$child] ?? 0, self::url(['tab' => (string) $child]));
        }

        return Tiles::grid($tiles);
    }

    /**
     * D-1025: the contact in the modeller's record editor as the modeller's record page (D-1665, D-1675); saving comes back here.
     *
     * @return array<string, mixed>
     */
    private function editor(int $contact, int $node): array
    {
        $back   = self::url(['tab' => (string) $node, 'kontakt' => (string) $contact]);
        // D-1308: «Anlegen zurücknehmen» in the bar.
        $undo   = [[$this->undoForm($contact, $node)]];
        $form   = (string) apply_filters('taxmod_record_editor', '', $contact, $back, $undo);
        $word   = (string) ($this->stock->contactTree()[$node]['name'] ?? __('Contact', 'taxmod-stock'));
        // Nacht-Review 12.12. (lager-rest Nr. 30): the page is named after the contact, not after its group.
        $label  = trim((string) ($this->stock->recordLabels([$contact])[$contact] ?? ''));
        $word   = $label !== '' ? $label : $word;

        return [
            'kind'      => __('Contact', 'taxmod-stock'),
            'name'      => $word,
            'back'      => self::url(['tab' => (string) $node]),
            'backLabel' => __('To the list', 'taxmod-stock'),
            // Stefan 2026-12-18: the head every record page has — number, group, the fields `head_fields` names, the logo or photo.
            'head'      => ['record' => $contact],
            'bar'       => $form === '' ? Bar::buttons($undo) : '',
            'details'   => $form === '' ? StockPage::editorMissing() : $form,
        ];
    }

    /** «+ Neuer Kontakt» in the chosen node: the name (and a person's first name) only. */
    private function newDialog(int $node, string $group): string
    {
        $body = '<label class="taxmod-block">' . esc_html__('Name', 'taxmod-stock') . '<br>' . ListPage::field(InputKind::Line, 'name', '', ['required' => true, 'size' => 40]) . '</label>'
            // D-1695: the contacts that look like the one being typed.
            . SimilarHint::element('contact', 'name')
            . ($this->stock->hasContactFirstName($node) ? '<label class="taxmod-block taxmod-space-above">' . esc_html__('First name', 'taxmod-stock') . '<br>' . ListPage::field(InputKind::Line, 'first_name', '', ['size' => 40]) . '</label>' : '');

        return $this->formStart($node) . ListPage::dialogAction(
            'taxmod-stock-new-contact',
            __('+ New contact', 'taxmod-stock'),
            /* translators: %s: name of the contact group */
            sprintf(__('New contact in «%s»', 'taxmod-stock'), $group),
            $body,
            'booking',
            'neu',
            __('Create', 'taxmod-stock')
        ) . '</form>';
    }

    /** D-1010: right after «Anlegen» the step can be taken back; it says what goes with it. */
    private function undoForm(int $contact, int $node): string
    {
        if ((int) get_transient(self::UNDO . get_current_user_id()) !== $contact) {
            return '';
        }

        return $this->formStart($node) . '<input type="hidden" name="kontakt" value="' . esc_attr((string) $contact) . '">'
            . ListPage::button(__('Undo create', 'taxmod-stock'), '', false, 'booking', 'zuruecknehmen', attributes: ['data-taxmod-confirm' => __('Remove the contact just created with all values entered?', 'taxmod-stock')]) . '</form>';
    }

    private function formStart(int $node): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="gruppe" value="' . esc_attr((string) $node) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false);
    }


}
