<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use TaxmodStock\Core\Navigation;
use TaxmodStock\Core\ReturnPath;
use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\StockService;

/**
 * The frame of the stock interface (D-1029, D-1053, D-1085): its own navigation on the left, along the flow of goods, with each page's
 * tabs as sub-items, and the page on the right. Integrated into wp-admin for now; full screen comes later.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1053
 */
final class LogisticsShell
{
    /** admin-post action switching the user's view between integrated and full screen (design 1, 7.9). */

    /** User meta: '1' when the user works in full screen. */

    /**
     * D-1179, the convention for every module: a link that jumps elsewhere carries where it comes from — path and query of
     * the current page in {@see FROM}, its name in {@see FROM_LABEL} — and the frame offers «← Zurück zu …» until the user is
     * back there or takes the navigation.
     */
    public const FROM       = 'taxmod_from';
    public const FROM_LABEL = 'taxmod_from_label';

    /** Set on the navigation's own links: whoever takes the menu starts afresh, the way back is dropped. */
    public const VIA_MENU = 'taxmod_nav';

    /** User meta: the stack of origins (D-1179). */
    private const RETURN_META = 'taxmod_stock_return_path';

    /** D-1232: the same switch, set from Benutzereinstellungen. */
    public static function setFullscreen(bool $on): void
    {
        \Taxmod\WordPress\Admin\FullScreen::set($on);
    }

    public static function isFullscreen(): bool
    {
        // D-1585 step 2: the modeller owns the one full-screen switch for every taxmod page; the stock reads it.
        return class_exists(\Taxmod\WordPress\Admin\FullScreen::class) && \Taxmod\WordPress\Admin\FullScreen::isOn();
    }

    public static function navigation(): Navigation
    {
        $item = static fn (string $key, string $label, string $page, string $tab = ''): array => ['key' => $key, 'label' => $label, 'page' => $page, 'tab' => $tab];

        return new Navigation(self::allowed([
            // D-1241, his word 2026-11-09: «… unter Cockpit angezeigt werden. Und auch das Zeitraum würde ich einfach unten drunter
            // packen … Sodass wir nur noch Cockpit haben.» — one item, what is due and the period on one page.
            ['key' => 'cockpit', 'label' => __('Cockpit', 'taxmod-stock'), 'items' => [
                $item('cockpit', __('Cockpit', 'taxmod-stock'), Pages::COCKPIT),
            ]],
            ['key' => 'purchasing', 'label' => __('Purchasing', 'taxmod-stock'), 'items' => [
                // D-1242, his word 2026-11-09: «Mindestbestand unterschritten wäre, glaube ich, besser» — the list says what it holds.
                $item('reorder', __('Below minimum stock', 'taxmod-stock'), Pages::PURCHASE, 'nachbestellen'),
                $item('demand', __('Demand', 'taxmod-stock'), Pages::PURCHASE, 'bedarf'),
                $item('to-order', __('To order', 'taxmod-stock'), Pages::PURCHASE, 'bestellen'),
                $item('ordered', __('Ordered', 'taxmod-stock'), Pages::PURCHASE, 'bestellt'),
                $item('dropped', __('Discarded', 'taxmod-stock'), Pages::PURCHASE, 'verworfen'),
            ]],
            ['key' => 'inbound', 'label' => __('Goods in', 'taxmod-stock'), 'items' => [
                // In the order of the process, like the tabs of the page (his question 2026-11-01: «die reihenfolge im menü stimmt nicht mit dem ablauf in den tabs überein»).
                $item('awaited', __('Ordered', 'taxmod-stock'), Pages::INBOUND, 'ordered'),
                $item('on-the-way', __('Shipped', 'taxmod-stock'), Pages::INBOUND, 'shipped'),
                $item('arrived', __('Arrived', 'taxmod-stock'), Pages::INBOUND, 'arrived'),
                // D-1440, his word 2026-11-18 11:36: «einbuchen … sollte das Teil des angekommenen Bildschirms sein» — no item of its own.
                $item('booked', __('Booked in', 'taxmod-stock'), Pages::INBOUND, 'booked'),
                $item('test', __('Test', 'taxmod-stock'), Pages::INBOUND, 'test'),
                $item('archive', __('Archive', 'taxmod-stock'), Pages::INBOUND, 'archived'),
            ]],
            ['key' => 'stock', 'label' => __('Stock', 'taxmod-stock'), 'items' => [
                // D-1174: a node of the material tree is a group; its stock holds every group below it.
                $item('group-stock', __('Group stock', 'taxmod-stock'), Pages::STOCK, 'gruppenbestand'),
                // Stefan 19.12.2026: stock questions — a group, conditions on its fields, stock, parts lists and orders.
                $item('stock-query', __('Stock query', 'taxmod-stock'), Pages::STOCK, 'abfrage'),
                $item('use', __('Consumption', 'taxmod-stock'), Pages::STOCK, 'verbrauch'),
                $item('reservations', __('Reservations', 'taxmod-stock'), Pages::STOCK, 'reservierungen'),
                $item('places', __('Place stock', 'taxmod-stock'), Pages::STOCK, 'lagerorte'),
            ]],
            // D-957 names «Fertigung» among the module's areas; D-1139 is its first page.
            ['key' => 'production', 'label' => __('Manufacturing', 'taxmod-stock'), 'items' => [
                // D-1301: the manufacturing module shows the project boxes itself; this page stays only without it.
                ...(StockPage::boxesInModule() === null ? [$item('project-boxes', __('Project containers', 'taxmod-stock'), Pages::STOCK, 'fertigung')] : []),
                // D-1142: the manufacturing module (wp_tax_manufacturing) hangs its pages here.
                ...self::modules('production'),
            ]],
            ['key' => 'outbound', 'label' => __('Goods out', 'taxmod-stock'), 'items' => self::modules('outbound')],
            // D-1472, his word 2026-11-19: «Stammdaten sollen ein eigenes Stammdatenbereich bekommen. Ja, die Kontakte werden das
            // gleiche.» — what there is (material, contacts) apart from how much lies where; only the menu moves, every address stays.
            ['key' => 'masterdata', 'label' => __('Master data', 'taxmod-stock'), 'items' => [
                $item('material', __('Material', 'taxmod-stock'), Pages::STOCK, 'material'),
                // D-1574, his words 21.11.2026: «was ist mit der materialgruppen pflege», «im grunde haben wir das ja schon du musst das
                // halt nur auf den/die materilast/äste einschränken» — the modeller's node page, scoped to each branch «Material steht in», on a page of this template.
                ...self::materialGroupItems(),
                // D-1474, his word 2026-11-19: «die Konstanten … Dass ich die auf eine gute Art pflegen kann, zum Beispiel eine Farbe hinzufügen».
                $item('choice-lists', __('Choice lists', 'taxmod-stock'), Pages::CHOICES),
                // D-1512, his word 2026-11-20: «lagerstruktur ist auch stammdaten oder» — the places and their kinds are what there is;
                // they leave Einstellungen (D-1129 named the group), the Platzbestand stays under Bestand, every address stays.
                ['path' => [__('Stock structure', 'taxmod-stock')]] + $item('structure', __('Layout', 'taxmod-stock'), Pages::STOCK, 'lagerstruktur'),
                ['path' => [__('Stock structure', 'taxmod-stock')]] + $item('place-types', __('Place types', 'taxmod-stock'), Pages::STOCK, 'platzarten'),
                // D-1666 (Design-Crawl 09.12.), his words «Der Gesamtbaum … weiß gar nicht, wo der verblieben ist»: every data branch, big tree;
                // after the group «Lagerstruktur», which follows the Auswahllisten (D-1512).
                ['right' => \Taxmod\WordPress\Rights::MODEL] + $item('whole-tree', __('Whole tree', 'taxmod-stock'), Pages::WHOLE_TREE),
                // D-1502 Stufe 3, his word 2026-11-20: «ein Arbeitsplatz ist ein Stammdatum» — the modules' master data (the labels module's workplaces).
                ...self::modules('masterdata'),
                ...self::contactItems(),
                // D-1558, his words 21.11.2026: «Den Menüpunkt Test kannst du ja schon mal anlegen … in Stammdaten», «als einziger
                // Unterpunkt ist dann Testregeln aktuell» — test scripts and checklists are open (entry sheet).
                ['path' => [__('Test', 'taxmod-stock')]] + $item('test-rules', __('Test rules', 'taxmod-stock'), Pages::RULES, RulesSetup::testRulesTab()),
            ]],
            // D-1184, his word 2026-11-05: «kontakt ast in logistik menü einbauen» — firms, suppliers, manufacturers, persons.
            // D-1185, his word 2026-11-06: «kontakte hat doch schon unter knoten die bitte im kontakte knoten an zueigen und der kontakte knoten
            // selbst ist alle kontakte», then «ich meine das kontakte menü» — the area itself opens all contacts, the nodes below it are its items.
            // His word 2026-11-01: «einen Punkt Einstellung … die API-Konfiguration, die Grundeinstellung und ja, die Lagerstruktur».
            ['key' => 'settings', 'label' => __('Settings', 'taxmod-stock'), 'items' => [
                // D-1085: the business settings inside the navigation; the technical structure stays on the modeller's Configuration.
                // D-1585: the page also holds each person's own settings; its business settings are configuration.
                ['right' => \Taxmod\WordPress\Rights::CONFIGURE] + $item('basics', __('Basic settings', 'taxmod-stock'), Pages::SETTINGS),
                ...self::modules('settings'),
                // D-1558, his word 21.11.2026: «in Einstellungen einen Regeln … Punkt … darunter dann die unterschiedlichen Regeln».
                ...RulesSetup::menuItems(),
                // D-1555 (his word 09:17 «eher eine Einstellungssache»): the Feldkatalog beside the rules.
                $item('field-catalogue', __('Field catalogue', 'taxmod-stock'), Pages::FIELD_CATALOGUE),
                // D-1771, his card 15.12. 10:23 «Pflegeseite Einheiten jetzt»: quantities, units, factors and prefixes in one table.
                ['right' => \Taxmod\WordPress\Rights::CONFIGURE] + $item('units', __('Units', 'taxmod-stock'), Pages::UNITS),
                // His words 2026-11-03: «pack mal das menü drucken unter einstellungen», «warum hat das nur zwei ebenen», «kannst du
                // das so bauen das es n ebenen zulässt» — an item's `path` puts it any depth below its area (D-1121).
                // D-1296, his report 2026-11-18 «etiketten gibts jetzt zweimal als menüpunkt», «drucker auch»: labels, printers and
                // rolls are the labels module's pages; «Etiketten je Bauform» went with the old preselection (INF-137).
                // His wish 2026-11-18: «Allgemein … Etiketten, Etiketten je Bauform. Dann Drucker, Druckermedium und am Schluss Aufträge» —
                // the modules say their place by `position`.
                ...self::byPosition([
                    ...array_map(static fn (array $item): array => ['path' => [__('Printing', 'taxmod-stock'), ...$item['path']]] + $item, self::modules('print')),
                ]),
                // D-1650, his word 2026-12-02 «die massen buchen den admin überlassen kommt dann zu massen buchungen»: the count form
                // of many rows leaves «Bestand» (one material is counted from its head); its address stays.
                ['path' => [__('Bulk bookings', 'taxmod-stock')]] + $item('count', __('Stocktaking', 'taxmod-stock'), Pages::STOCK, 'inventur'),
                // D-1232, his question 2026-11-08: «was ist eigentlich mit dem Benutzereinstellungen los? Die sind noch nicht sichtbar».
                $item('user', __('User settings', 'taxmod-stock'), Pages::SETTINGS, SettingsPage::USER_TAB),
            ]],
        ]));
    }

    /**
     * D-1472: «Kontakte» under Stammdaten. F21 (BAU-1), Stefan 18.12.2026 «wo der kleine Baum im Menü ist, große Baumansicht»:
     * one item; the contact groups stand in the page's tree over the whole width, no longer as a small tree in the menu (D-1185).
     *
     * @return list<array<string, mixed>>
     */
    private static function contactItems(): array
    {
        return [['key' => 'contacts', 'label' => __('Contacts', 'taxmod-stock'), 'page' => Pages::CONTACTS, 'tab' => '']];
    }

    /**
     * One item for the material branch, or one per branch below «Materialgruppen» when «Material steht in» names several (D-1522).
     *
     * @return list<array<string, mixed>>
     */
    private static function materialGroupItems(): array
    {
        $group = __('Material groups', 'taxmod-stock');

        try {
            $stock = new StockService();
            $roots = $stock->materialRoots();
            $tree  = $roots === [] ? [] : $stock->tree();
        } catch (StockError) {
            return [];
        }

        // Live-Check 15: the page of this template (MaterialGroupsPage), not the modeller's own — the navigation stays beside it.
        if (count($roots) === 1) {
            return [['key' => 'material-groups', 'label' => $group, 'page' => Pages::MATERIAL_GROUPS, 'tab' => '']];
        }

        return array_map(static fn (int $root): array => ['key' => 'material-groups-' . $root, 'label' => (string) ($tree[$root]['name'] ?? '#' . $root),
            'page' => Pages::MATERIAL_GROUPS, 'tab' => (string) $root, 'path' => [$group]], $roots);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function byPosition(array $items): array
    {
        usort($items, static fn (array $a, array $b): int => ((int) ($a['position'] ?? 100)) <=> ((int) ($b['position'] ?? 100)));

        return $items;
    }

    /**
     * The connection modules' pages of one area, each opened inside the frame (D-1085).
     *
     * @return list<array{key: string, label: string, page: string, tab: string, module: string}>
     */
    private static function modules(string $area): array
    {
        $items = [];

        foreach (ModulePage::all() as $module) {
            if ($module['area'] === $area) {
                $items[] = ['key' => 'module-' . sanitize_key($module['slug']), 'label' => $module['label'], 'page' => Pages::MODULE, 'tab' => '', 'module' => $module['slug'], 'path' => $module['path'], 'position' => $module['position']]
                    + ($module['opens_area'] ? ['opens_area' => true] : [])
                    + ($module['hidden'] ? ['hidden' => true] : []);
            }
        }

        return $items;
    }

    /**
     * D-1586: only the items a person may open — the right an item names, else its tab's, else its page's menu entry or module.
     *
     * @param list<array{key: string, label: string, items: list<array<string, mixed>>}> $areas
     * @return list<array{key: string, label: string, items: list<array<string, mixed>>}>
     */
    private static function allowed(array $areas): array
    {
        $modules = ModulePage::all();
        $right   = static fn (array $item): string => (string) ($item['right'] ?? match (true) {
            ($item['module'] ?? '') !== '' => $modules[$item['module']]['capability'] ?? \Taxmod\WordPress\Rights::MODEL,
            $item['page'] === Pages::STOCK => StockRights::ofTab((string) $item['tab']),
            default                        => StockRights::ofPage((string) $item['page']),
        });

        foreach ($areas as $at => $area) {
            $areas[$at]['items'] = array_values(array_filter($area['items'], static fn (array $item): bool => current_user_can($right($item))));
        }

        return $areas;
    }

    /**
     * Puts a page of the stock interface into the frame; a page outside it comes back unchanged. `$side` is what the page
     * shows under the navigation, in its own box of the same width (D-1092); most pages have none.
     */
    public static function wrap(string $page, string $html, string $side = ''): string
    {
        $navigation = self::navigation();
        $tab        = sanitize_key((string) ($_GET['tab'] ?? ''));
        // Stefan 07.12.2026: the list «Inventur offen» hangs at «Platzbestand» (no item of its own), so the menu marks that.
        $tab        = $page === Pages::STOCK && $tab === 'inventuroffen' ? 'lagerorte' : $tab;
        // Review 10.12.: «Warenkorb einlesen» has no item of its own — it belongs to the demand it was opened from, else to «Zu bestellen».
        $tab        = $page === Pages::PURCHASE && $tab === 'einlesen' ? (absint($_GET['bedarf'] ?? 0) > 0 ? 'bedarf' : 'bestellen') : $tab;
        // Nacht-Review 12.12. (lager-rest Nr. 12): «Beendet», «Archiviert» and «Angebote» are views of the demand without an item of
        // their own — the menu marks «Bedarf», not the page's first item.
        $tab        = $page === Pages::PURCHASE && in_array($tab, ['beendet', 'archiviert', 'angebote'], true) ? 'bedarf' : $tab;
        // Nacht-Review 12.12. (lager-rest Nr. 13, D14): the goods receipt marks the stage it drew — an order opened without `tab`
        // stands where it is now, not under «Bestellt».
        $tab        = $page === Pages::INBOUND && InboundPage::shownTab() !== '' ? InboundPage::shownTab() : $tab;
        $overview   = $page === Pages::COCKPIT ? sanitize_key((string) ($_GET[CockpitPage::AREA] ?? '')) : '';
        // D-1128: an area's overview opens its area in the navigation, no item marked; D-1134: a group's overview opens the group.
        $group      = $overview === '' ? '' : sanitize_text_field(wp_unslash((string) ($_GET[CockpitPage::GROUP] ?? '')));
        $active     = $overview !== '' && $overview !== 'cockpit' ? ['area' => $overview, 'item' => '', 'group' => $group] : $navigation->active($page, $tab, $page === Pages::MODULE ? ModulePage::requested() : '');
        // D-1581: a search begun on «Bestand» stays in «Bestand» — its list is the material tab, but the menu marks the area it came from.
        if ($page === Pages::STOCK && $tab === 'material' && StockPage::asksStock()) {
            $active = ['area' => 'stock', 'item' => '', 'group' => ''];
        }

        // D-1675: the record view («Datensatz») is reached from every area and stands in the frame like them, under Stammdaten.
        if ($active === null && $page === Pages::RECORD) {
            $active = ['area' => 'masterdata', 'item' => '', 'group' => ''];
        }

        if ($active === null) {
            return $side . $html;
        }

        return self::style() . (self::isFullscreen() ? self::fullscreenStyle() : '') . '<div class="taxmod-shell' . ($side === '' ? '' : ' has-side') . '">'
            // D-1521, his word 2026-11-20: «wenn … das Menü auf Höhe des unteren Kästchen anfangen würde. Mach doch da einfach mal ein
            // Kästchen drüber in der Größe der Überschrift», «Tax Logistik … diesen oberen Punkt im Menü Logistik einfach weglassen» —
            // the module's name in a box as high as the page head beside it, and no title inside the menu any more.
            . '<div class="taxmod-shell-column"><div class="taxmod-shell-head">' . esc_html__('Tax Logistics', 'taxmod-stock') . '</div><nav class="taxmod-shell-nav" aria-label="' . esc_attr__('Logistics', 'taxmod-stock') . '">'
            . self::menu($navigation, $active) . '</nav>' . ($side === '' ? '' : '<div class="taxmod-shell-side" id="taxmod-shell-side" data-taxmod-morph>' . $side . '</div>')
            . '</div><div class="taxmod-shell-main">' . self::backLink() . $html . '</div></div>';
    }

    /**
     * A link to `$url` that remembers the current page as its origin (D-1179).
     */
    public static function withOrigin(string $url, string $label): string
    {
        return add_query_arg([self::FROM => rawurlencode(self::here()), self::FROM_LABEL => rawurlencode($label)], $url);
    }

    /** D-1179: the way back for this request, kept per user; '' when there is none. */
    private static function backLink(): string
    {
        $user   = get_current_user_id();
        $stored = get_user_meta($user, self::RETURN_META, true);
        $path   = isset($_GET[self::VIA_MENU]) ? ReturnPath::empty() : ReturnPath::fromStored($stored)->arrive(self::here(), self::origin());

        if ($path->toStored() !== (is_array($stored) ? $stored : [])) {
            update_user_meta($user, self::RETURN_META, $path->toStored());
        }

        $top = $path->top();

        return $top === null ? '' : '<p class="taxmod-shell-back"><a href="' . esc_url($top['url']) . '">&larr; '
            . esc_html(sprintf(__('Back to %s', 'taxmod-stock'), $top['label'])) . '</a></p>';
    }

    /** Path and query of this request, without the arguments of D-1179. */
    private static function here(): string
    {
        return remove_query_arg([self::FROM, self::FROM_LABEL, self::VIA_MENU], wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '')));
    }

    /** The origin the request names as a whole address (a form posts it back to return there); '' when there is none. */
    public static function originUrl(): string
    {
        $origin = self::origin();

        return $origin === null ? '' : esc_url_raw((is_ssl() ? 'https://' : 'http://') . sanitize_text_field(wp_unslash((string) ($_SERVER['HTTP_HOST'] ?? ''))) . $origin['url']);
    }

    /**
     * The origin the request names; only a page of this admin counts, anything else is ignored.
     *
     * @return array{url: string, label: string}|null
     */
    private static function origin(): ?array
    {
        $url   = esc_url_raw(wp_unslash((string) ($_GET[self::FROM] ?? '')));
        $admin = (string) wp_parse_url(admin_url(), PHP_URL_PATH);

        if ($url === '' || $admin === '' || ! str_starts_with($url, $admin)) {
            return null;
        }

        $label = mb_substr(sanitize_text_field(wp_unslash((string) ($_GET[self::FROM_LABEL] ?? ''))), 0, 120);

        return ['url' => $url, 'label' => $label === '' ? __('previous page', 'taxmod-stock') : $label];
    }

    /**
     * F44: the page is an area's own overview of tiles (D-1128) — not a list that only keeps its area open, like a search
     * begun on «Bestand» (D-1581), which marks no point.
     *
     * @param array{area: string, item: string, group?: string} $active
     */
    private static function onAreaOverview(array $active): bool
    {
        return $active['item'] === '' && (string) ($active['group'] ?? '') === ''
            && sanitize_key((string) ($_GET['page'] ?? '')) === CockpitPage::PAGE && sanitize_key((string) ($_GET[CockpitPage::AREA] ?? '')) !== '';
    }

    /** @param array{area: string, item: string, group?: string} $active `group`: the open group's path, joined by «/» */
    private static function menu(Navigation $navigation, array $active): string
    {
        $full = self::isFullscreen();
        $back = esc_url_raw((is_ssl() ? 'https://' : 'http://') . sanitize_text_field(wp_unslash((string) ($_SERVER['HTTP_HOST'] ?? ''))) . wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '')));
        $html = '<ul>';

        foreach ($navigation->areas() as $area) {
            $here  = $area['key'] === $active['area'];
            // D-1241, his word 2026-11-09: «cock pit nun in weiteren unterpunkt cockpit ds sollte so nicht sein nur cockpit einmal» —
            // an area with exactly one item is that item: no list below it, the area opens it. A second item brings both back.
            $single = count($area['items']) === 1 && ! isset($area['items'][0]['path']);
            // D-1128: the area itself opens its overview with a tile per item.
            // His report 2026-11-14 «warum so und nicht so»: an item a module marks `opens_area` is what its area opens.
            $head  = array_values(array_filter($area['items'], static fn (array $item): bool => ! empty($item['opens_area'])))[0] ?? null;
            $link  = $area['url'] ?? ($single ? self::url($area['items'][0]) : ($head !== null ? self::url($head) : CockpitPage::overviewUrl($area['key'])));
            $html .= '<li class="taxmod-shell-area' . ($here ? ' is-open' : '') . '"><a href="' . esc_url(add_query_arg(self::VIA_MENU, '1', $link)) . '"'
                // F44 (Abnahme 18.12.): an area's overview (D-1128) marks no item, so the area itself is the marked point of the menu.
                . ($here && ($single || self::onAreaOverview($active)) ? ' class="is-current" aria-current="page"' : '') . '>' . esc_html($area['label']) . '</a>';

            if (! $single && $area['items'] !== []) {
                $html .= self::items($area['items'], 0, $here ? $active['item'] : '', $area['key'], $here ? (string) ($active['group'] ?? '') : '');
            }

            $html .= '</li>';
        }

        // D-1585 step 2: the modeller's switch; a taxmod user has neither the switch nor a way to WordPress.
        $appOnly = current_user_can(\Taxmod\WordPress\Rights::APP_ONLY);

        return $html . '</ul>' . ($appOnly || ! class_exists(\Taxmod\WordPress\Admin\FullScreen::class) ? '' : '<div class="taxmod-shell-mode">' . \Taxmod\WordPress\Admin\FullScreen::switchForm($back) . '</div>')
            . ($full && ! $appOnly ? '<p class="taxmod-shell-mode"><a href="' . esc_url(admin_url()) . '">' . esc_html__('To WordPress', 'taxmod-stock') . '</a></p>' : '');
    }

    /**
     * The items of an area as nested lists: an item's `path` names the groups above it, any number (D-1121). A group links to
     * its overview and opens when the current item lies in it or its overview is shown (D-1134).
     *
     * @param list<array{key: string, label: string, page: string, tab: string, module?: string, path?: list<string>}> $items
     */
    private static function items(array $items, int $depth, string $current, string $area = '', string $openGroup = ''): string
    {
        $html  = '<ul>';
        $count = count($items);

        for ($i = 0; $i < $count; $i++) {
            $item = $items[$i];
            $path = array_values($item['path'] ?? []);

            if (! empty($item['hidden'])) {
                continue;
            }

            if (count($path) <= $depth) {
                $html .= '<li><a href="' . esc_url(add_query_arg(self::VIA_MENU, '1', self::url($item))) . '"' . self::indented($depth, $item['key'] === $current) . '>' . esc_html($item['label']) . '</a></li>';
                continue;
            }

            $group   = $path[$depth];
            $members = [];
            while ($i < $count && ($items[$i]['path'][$depth] ?? null) === $group) {
                $members[] = $items[$i];
                $i++;
            }
            $i--;
            $groupPath = implode('/', array_slice($path, 0, $depth + 1));
            $open      = in_array($current, array_column($members, 'key'), true) || $openGroup === $groupPath || str_starts_with($openGroup, $groupPath . '/');
            // D-1185: a group with a head item (a node with nodes below it) opens that item's page; the head is not listed inside it.
            $head      = null;
            foreach ($members as $at => $member) {
                if (! empty($member['head']) && count((array) $member['path']) === $depth + 1) {
                    $head = $member;
                    unset($members[$at]);
                    break;
                }
            }
            $members   = array_values($members);
            // D-1128: a group opens its own overview, like an area.
            $target    = $head !== null ? self::url($head) : ($area === '' ? self::url($members[0]) : CockpitPage::overviewUrl($area, $groupPath));
            $here      = $head !== null ? $head['key'] === $current : $openGroup === $groupPath;
            $html .= '<li class="taxmod-shell-group' . ($open ? ' is-open' : '') . '"><a href="' . esc_url(add_query_arg(self::VIA_MENU, '1', $target)) . '"' . self::indented($depth, $here) . '>'
                . esc_html($head !== null ? (string) $head['label'] : $group) . '</a>' . ($members === [] ? '' : self::items($members, $depth + 1, $current, $area, $openGroup)) . '</li>';
        }

        return $html . '</ul>';
    }

    /** Full screen: the modeller hides the WordPress bars (D-1585 step 2); the shell only moves up into the room they leave. */
    private static function fullscreenStyle(): string
    {
        return '<style>.taxmod-shell-column{top:10px}.taxmod-shell.has-side .taxmod-shell-column{height:auto;min-height:calc(100vh - 20px)}</style>';
    }

    /**
     * The address of a navigation item: always a page of the stock interface (D-1085).
     *
     * @param array{page: string, tab: string, module?: string} $item
     */
    public static function url(array $item): string
    {
        return add_query_arg(array_filter(['page' => $item['page'], 'tab' => $item['tab'], 'module' => $item['module'] ?? '']), admin_url('admin.php'));
    }

    /** A menu entry's depth goes in as a CSS variable; how far that indents is said in admin.css (G7). */
    private static function indented(int $depth, bool $current): string
    {
        return ' style="--taxmod-depth:' . $depth . '" class="taxmod-shell-indent' . ($current ? ' is-current" aria-current="page"' : '"');
    }

    private static function style(): string
    {
        // The current item is marked by weight and a bar, not by colour alone (design 29).
        // His word 2026-11-09: «das genaze menü etwas breiter machen 1,5 mal so viel» — 300 px. Inline because the module has
        // no stylesheet of its own yet (G3, noted for the architecture thread).
        return '<style>'
            . '.taxmod-shell{display:grid;grid-template-columns:300px minmax(0,1fr);gap:20px;margin:10px 20px 0 0;box-sizing:border-box;max-width:calc(100% - 20px)}'
            . '.taxmod-shell-column{align-self:start;position:sticky;top:42px;display:flex;flex-direction:column;gap:12px;min-width:0}'
            . '.taxmod-shell-nav{background:#fff;border:1px solid #c3c4c7;padding:8px 0;flex:none}'
            . '.taxmod-shell-title{margin:0 12px 6px;font-weight:600;font-size:14px}'
            // D-1521: the box above the menu and the page head (ListPage::head, or a page's first title) share one height.
            . '.taxmod-shell-head,.taxmod-shell-main>h2:first-child{display:flex;align-items:center;min-height:var(--taxmod-head-height,44px);box-sizing:border-box;margin:0 0 12px;padding:4px 12px;background:#fff;border:1px solid #c3c4c7;font-weight:600;font-size:14px}'
            . '.taxmod-shell-main>h2:first-child{font-size:1.3em}'
            // Stefan 04.12. «links die Überschrift über dem Menü genauso groß wie die Überschrift über den Seiten»: the box is drawn like
            // the page head's card of the modeller (D-1675), same height, frame, corners and type (D-1702).
            . '.taxmod-shell-head{border-color:#e2e4e7;border-radius:8px;box-shadow:0 1px 2px rgba(0,0,0,.04),0 2px 8px rgba(0,0,0,.04);font-size:16px}'
            . '.taxmod-shell-nav ul{margin:0;list-style:none}.taxmod-shell-nav li{margin:0}'
            . '.taxmod-shell-nav a{display:block;padding:5px 12px;text-decoration:none;border-left:3px solid transparent}'
            . '.taxmod-shell-area>a{font-weight:600;color:#1d2327}'
            . '.taxmod-shell-area ul a{padding-left:24px;color:#2271b1}'
            . '.taxmod-shell-area:not(.is-open) ul{display:none}'
            . '.taxmod-shell-group>a{color:#2271b1}.taxmod-shell-group:not(.is-open)>ul{display:none}'
            . '.taxmod-shell-nav a.is-current{font-weight:600;border-left-color:#2271b1;background:#f0f6fc}'
            . '.taxmod-shell-nav a:focus{box-shadow:0 0 0 2px #2271b1;outline:none}'
            . '.taxmod-shell-mode{margin:10px 12px 0;padding-top:8px;border-top:1px solid #dcdcde}.taxmod-shell-mode+.taxmod-shell-mode{border-top:0;padding-top:0;margin-top:4px}'
            // Live-Check 16: the frame of what scrolls here, or a clipped screen-reader text inside escapes to #wpbody and widens the page.
            . '.taxmod-shell-main{overflow-x:auto;position:relative}.taxmod-shell-main>.wrap{margin-top:0}'
            . '.taxmod-shell-back{margin:0 0 6px}.taxmod-shell-back a{text-decoration:none;font-weight:600}'
            // The narrower column leaves fixed layout too little room for a header without a width.
            . '.taxmod-shell-main .wp-list-table{table-layout:auto}'
            // e2e 04.12.: a table whose heads carry widths keeps its fixed layout, or «auto» ignores them and the last column leaves the card.
            . '.taxmod-shell-main .wp-list-table.fixed:has(> thead .taxmod-column-width){table-layout:fixed}'
            // e2e 12.12. (0.64.390): a quantity box in a list is as wide as a quantity, so «Position» keeps the room (Bedarf, 1137 px).
            . '.taxmod-shell-main .wp-list-table input[type="number"][name^="quantity["]{width:6em;max-width:100%}'
            . self::sideStyle()
            // F21 (BAU-1): the tree overview over the whole width — the modeller's card (.taxmod-card, design check 19.12.), flush for the
            // tree; the tree unbounded (the page scrolls, not the tree).
            . '.taxmod-page .taxmod-card.taxmod-stock-tree-overview{margin:0 0 16px;padding:8px 0 4px}'
            . '.taxmod-stock-tree-overview .taxmod-record-tree,.taxmod-stock-tree-overview .taxmod-chooser{max-height:none;overflow:visible;min-width:0;width:100%;padding:0}'
            . '.taxmod-stock-tree-overview .taxmod-chooser-tree{max-height:none;overflow:visible;min-width:0;border:0;border-top:1px solid #dcdcde;border-radius:0;margin:0;padding:4px 8px}'
            . '.taxmod-stock-tree-overview .taxmod-tree-search{padding:6px 12px}'
            . '@media (max-width:782px){.taxmod-shell{grid-template-columns:1fr}.taxmod-shell-column{position:static}.taxmod-shell.has-side .taxmod-shell-column{height:auto}.taxmod-shell-side .taxmod-chooser-tree{max-height:50vh}}'
            . '</style>';
    }

    /**
     * D-1092: the page's box under the navigation runs to the bottom of the window and scrolls inside; in the modeller's
     * tree only the frame changes here — its rows, folding and highlight stay as the modeller draws them. In the frame of
     * another page (html.taxmod-in-frame) the navigation is hidden and the box stands above the content.
     * Stefan 21.11.2026 «den auschnitt für den tree … bitte etwas länger nach unten»: the box is at least 70 % of the window
     * high even under an open navigation, never higher than the window, and only the tree list in it scrolls (D-1575); the column
     * then grows past the window instead of squeezing the tree.
     */
    private static function sideStyle(): string
    {
        $css = '.taxmod-shell.has-side .taxmod-shell-column{height:auto;min-height:calc(100vh - 52px)}'
            . '.taxmod-shell-side{flex:none;height:max(16em,70vh);max-height:max(16em,calc(100vh - 52px));display:flex;flex-direction:column;background:#fff;border:1px solid #c3c4c7;padding:8px 0 0;overflow:hidden}'
            . '.taxmod-shell-side>*{flex:none}'
            . '.taxmod-shell-side>.taxmod-stock-places{flex:1 1 auto;min-height:0;min-width:0;display:flex;flex-direction:column}'
            . '.taxmod-stock-places-head{display:flex;align-items:center;justify-content:space-between;gap:6px;margin:0 8px 6px 0}'
            . '.taxmod-stock-places-head{flex-wrap:wrap;padding-left:12px}.taxmod-stock-places-head .taxmod-shell-title{margin:0}'
            . '.wp-core-ui .taxmod-stock-places-head .button-small{padding:0 6px;font-size:12px;white-space:nowrap}'
            . '.taxmod-stock-places-top{margin:0 8px 4px 12px;padding:3px 6px;border:1px dashed #c3c4c7;border-radius:3px;color:#50575e;font-size:12px}'
            . '.taxmod-shell-side .taxmod-record-tree,.taxmod-shell-side .taxmod-record-tree>.taxmod-chooser{flex:1 1 auto;min-height:0;display:flex;flex-direction:column;width:100%;min-width:0}'
            // Live-Check 15 (D-1575): the record tree's own dialog limit (60vh, overflow) would be a second scroller here; only the tree list scrolls.
            . '.taxmod-shell-side .taxmod-record-tree{max-height:none;overflow:hidden;padding:0}'
            . '.taxmod-shell-side .taxmod-chooser-tree{flex:1 1 auto;min-height:0;max-height:none;overflow-x:hidden;overflow-y:auto;border:0;border-top:1px solid #dcdcde;border-radius:0;padding:0;margin:0}'
            . '.taxmod-shell-side .taxmod-tree-search{padding:6px 8px}.taxmod-shell-side .taxmod-tree-filter{min-width:0;width:100%}'
            . '.taxmod-shell-side .taxmod-tree-row{padding:1px 4px}'
            . '.taxmod-shell-side .taxmod-tree-fold-box{width:1.1em}'
            . '.taxmod-shell-side .taxmod-chooser-row{display:flex;min-width:0;max-width:100%}'
            . '.taxmod-shell-side .taxmod-tree-node{min-width:0;overflow:hidden}'
            . '.taxmod-shell-side .taxmod-tree-label{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}'
            . 'html.taxmod-in-frame .taxmod-shell.has-side .taxmod-shell-column{position:static;height:auto;margin-bottom:16px}'
            . 'html.taxmod-in-frame .taxmod-shell-side .taxmod-chooser-tree{max-height:40vh}';

        // A deep tree in a narrow box: each level indents less than the modeller's 1.4em (its width stands inline per row).
        for ($depth = 1; $depth <= 16; $depth++) {
            $css .= '.taxmod-shell-side .taxmod-tree-row[data-depth="' . $depth . '"]>.taxmod-tree-indent{width:' . ($depth * 0.8) . 'em!important}';
        }

        return $css;
    }
}
