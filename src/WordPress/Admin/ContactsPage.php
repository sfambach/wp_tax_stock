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
    private const ROW_FORM  = 'taxmod-stock-contacts-row';
    /** Stefan 28.12.2026: the list shows the active contacts, or under this filter value the archived ones only. */
    private const ARCHIVED  = 'archiviert';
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
        $page = static fn (string $body): string => Screen::list(__('Contacts', 'taxmod-stock'), [['html' => $body]], '', (string) TAXMOD_STOCK_VERSION);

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

        $kind = sanitize_key((string) ($_POST['booking'] ?? '')) ?: sanitize_key((string) ($_POST['bulk'] ?? ''));
        $node = absint($_POST['gruppe'] ?? 0);
        $user = get_current_user_id();
        $back = ['tab' => (string) $node, 'status' => sanitize_key((string) ($_POST['status'] ?? ''))];
        // A row's button names its contact in its value («loeschen-123»); the bulk bar sends the ticked ones.
        $one  = preg_match('/^(loeschen|reaktivieren)-(\d+)$/', $kind, $m) === 1 ? (int) $m[2] : 0;
        $kind = $one > 0 ? $m[1] : $kind;

        try {
            if ($kind === 'loeschen' || $kind === 'reaktivieren') {
                $picked = $one > 0 ? [$one] : array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));
                $done   = $this->stock->deleteOrRetireContacts($picked, $kind === 'loeschen');
                Notice::remember('success', $kind === 'reaktivieren'
                    ? __('Reactivated: the contacts are back in the list.', 'taxmod-stock')
                    : self::deletedText($done['deleted'], $done['archived']), self::NOTICE);

                // From the contact's own page: an archived or reactivated contact stays open; a deleted one is gone.
                if (absint($_POST['kontakt'] ?? 0) > 0 && $done['deleted'] === 0) {
                    $back['kontakt'] = (string) absint($_POST['kontakt']);
                }
            } elseif ($kind === 'neu') {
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

    /** Stefan 28.12.2026: what «Löschen / Archivieren» did — the unused contacts deleted, those in use archived. */
    private static function deletedText(int $deleted, int $archived): string
    {
        $parts = [];

        if ($deleted > 0) {
            /* translators: %d: number of contacts */
            $parts[] = sprintf(_n('%d contact deleted (not in use).', '%d contacts deleted (not in use).', $deleted, 'taxmod-stock'), $deleted);
        }

        if ($archived > 0) {
            /* translators: %d: number of contacts */
            $parts[] = sprintf(_n('%d contact archived (in use).', '%d contacts archived (in use).', $archived, 'taxmod-stock'), $archived);
        }

        return implode(' ', $parts) . ' ' . __('Back via the list of recent changes.', 'taxmod-stock');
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
        // Stefan 28.12.2026: archived contacts stand only under the filter «Archived», and only they.
        $status  = sanitize_key((string) ($_GET['status'] ?? '')) === self::ARCHIVED ? self::ARCHIVED : '';
        $retired = $this->stock->retiredContacts(array_column($all, 'id'));
        $active  = array_values(array_filter($all, static fn (array $row): bool => ! isset($retired[$row['id']])));
        $rows    = Contacts::filter(array_values(array_filter($all, static fn (array $row): bool => isset($retired[$row['id']]) === ($status === self::ARCHIVED))), $search, Wildcard::matches(...));
        $paged  = absint($_GET['paged'] ?? 1);
        $url    = static fn (array $change): string => self::url($change + ['tab' => (string) $node, 's' => $search, 'status' => $status]);
        $page   = ListView::page($rows, $paged, self::PER_PAGE);
        $uses   = $status === self::ARCHIVED ? [] : $this->stock->contactUses(array_column($page, 'id'));
        $carrying = $this->stock->contactNodesWithRetired();
        $bulk   = $status === self::ARCHIVED
            ? ['reaktivieren' => [__('Reactivate', 'taxmod-stock'), \Taxmod\WordPress\Rights::WRITE_DATA]]
            : ['loeschen' => [__('Delete / archive', 'taxmod-stock'), \Taxmod\WordPress\Rights::WRITE_DATA, __('Contacts nobody uses are deleted, those in use are archived. Back via the list of recent changes.', 'taxmod-stock')]];
        $filter = ListPage::filters(self::SEARCH, [['status', ['' => __('Active', 'taxmod-stock'), self::ARCHIVED => __('Archived', 'taxmod-stock')], $status, __('Status', 'taxmod-stock')]]);
        $count  = sprintf(/* translators: %d: number of contacts */ _n('%d contact', '%d contacts', count($rows), 'taxmod-stock'), count($rows));
        $html   = Screen::title($node === $root ? __('All contacts', 'taxmod-stock') : $tree[$node]['name'])
            . $this->tiles($tree, $node, $active)
            // D-1403, his word 2026-11-16 «was ist aus der einen toolbar geworden»: «Neu» stands in the bulk bar's row; D-1500: the
            // search on the right of the same row.
            . self::withHidden(Bar::bulk(self::BULK_FORM, self::ACTION, $bulk, $count, ($node === $root ? '' : '<div class="alignleft actions">' . Bar::buttons([[$this->newDialog($node, $tree[$node]['name'])]]) . '</div>') . $filter,
                true, [], ListPage::searchBox(self::SEARCH, $search, $roles ? __('Name, group, role, number …', 'taxmod-stock') : __('Name, group, number …', 'taxmod-stock'), ['page' => self::PAGE, 'tab' => (string) $node]), route: self::ACTION), $node, $status)
            . $this->formStart($node, self::ROW_FORM) . '<input type="hidden" name="status" value="' . esc_attr($status) . '"></form>';
        $body   = '';

        foreach ($page as $row) {
            $edit  = esc_url(self::url(['tab' => (string) $node, 'kontakt' => (string) $row['id']]));
            $body .= ListPage::row(self::BULK_FORM, (string) $row['id'], [
                \Taxmod\WordPress\Admin\Link::to(html_entity_decode($edit), (string) $row['id']),
                '<strong>' . \Taxmod\WordPress\Admin\Link::to(html_entity_decode($edit), (string) $row['name']) . '</strong>',
                esc_html($row['group'] === '' ? '—' : $row['group']),
                ...($roles ? [esc_html(($row['roles'] ?? '') === '' ? '—' : $row['roles'])] : []),
                esc_html((string) $row['sources']),
            ], ListPage::iconButton(ListPage::ICON_EDIT, __('Edit', 'taxmod-stock'), html_entity_decode($edit)) . ' ' . $this->goButton((int) $row['id'], isset($retired[$row['id']]), $uses[$row['id']] ?? 0, self::ROW_FORM, isset($carrying[$row['node']])),
                // Stefan 28.12.2026 «ausklapp button da ohne option»: only a contact some source names opens its materials.
                (int) $row['sources'] > 0 ? ListPage::lazyDetails(self::DETAILS, ['contact' => (string) $row['id']]) : '');
        }

        if ($body === '') {
            $body = '<tr class="no-items"><td class="colspanchange" colspan="6">' . esc_html($status === self::ARCHIVED ? __('No archived contact in this group.', 'taxmod-stock') : __('No contact in this group.', 'taxmod-stock')) . '</td></tr>';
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
        $undo   = [[$this->undoForm($contact, $node), $this->goForm($contact, $node)]];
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

    /**
     * Stefan 28.12.2026: the contact's way out — «Löschen» while nobody uses it, «Archivieren» once something points at it,
     * «Reaktivieren» for an archived one (D-1611). It asks first; the act is taken back via the recent changes.
     */
    private function goButton(int $contact, bool $retired, int $uses, string $form = '', bool $canArchive = true): string
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA)) {
            return '';
        }

        // Earth 28.12.: a contact in use whose node lacks «Archiviert» can be neither deleted nor archived — greyed, with the reason.
        if (! $retired && $uses > 0 && ! $canArchive) {
            return ListPage::iconButton('archive', '', disabled: __('In use; archiving needs the field «Archiviert» at this contact node.', 'taxmod-stock'));
        }

        [$icon, $label, $ask, $value] = match (true) {
            $retired  => [ListPage::ICON_UNDO, __('Reactivate', 'taxmod-stock'), __('Bring this contact back into the list?', 'taxmod-stock'), 'reaktivieren'],
            $uses > 0 => ['archive',
                /* translators: %d: number of records */
                sprintf(_n('Archive (in use by %d record)', 'Archive (in use by %d records)', $uses, 'taxmod-stock'), $uses),
                __('The contact is in use and is archived: records keep it, the list no longer shows it. Back: «Reactivate» under «Archived».', 'taxmod-stock'), 'loeschen'],
            default   => [ListPage::ICON_DELETE, __('Delete (not in use)', 'taxmod-stock'), __('Delete this contact? Nothing uses it. Back via the list of recent changes.', 'taxmod-stock'), 'loeschen'],
        };

        return ListPage::iconButton($icon, $label, '', 'booking', $value . '-' . $contact, $form, attributes: ['data-taxmod-confirm' => $ask]);
    }

    /** Stefan 28.12.2026: {@see self::goButton()} in the contact's own page, in a form of its own. */
    private function goForm(int $contact, int $node): string
    {
        $node   = (int) ($this->stock->nodesOf([$contact])[$contact] ?? 0);
        $button = $this->goButton($contact, isset($this->stock->retiredContacts([$contact])[$contact]), $this->stock->contactUses([$contact])[$contact] ?? 0, '', isset($this->stock->contactNodesWithRetired()[$node]));

        return $button === '' ? '' : $this->formStart($node) . '<input type="hidden" name="kontakt" value="' . esc_attr((string) $contact) . '">' . $button . '</form>';
    }

    /** The bulk bar's own form carries the group and the filter back, like the rows' form. */
    private static function withHidden(string $bar, int $node, string $status): string
    {
        $hidden = '<input type="hidden" name="gruppe" value="' . esc_attr((string) $node) . '"><input type="hidden" name="status" value="' . esc_attr($status) . '">';

        return (string) preg_replace('~(<form[^>]*id="' . preg_quote(self::BULK_FORM, '~') . '"[^>]*>)~', '$1' . $hidden, $bar, 1);
    }

    private function formStart(int $node, string $id = ''): string
    {
        return '<form method="post"' . ($id === '' ? '' : ' id="' . esc_attr($id) . '"') . ' action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="gruppe" value="' . esc_attr((string) $node) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false);
    }


}
