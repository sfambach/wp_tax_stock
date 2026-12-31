<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use TaxmodStock\Core\InboundStage;
use TaxmodStock\Core\Navigation;
use TaxmodStock\Core\ReturnPath;
use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\Plugin;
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
            // Stefan 28.12.2026 (card «Ja, wie im Bild»): «Einkauf» and «Wareneingang» are one area, like «Entwicklung & Fertigung» —
            // the order item is the one Vorgang through both (his card 23.12.). The key stays 'purchasing'; 'inbound' leads here.
            ['key' => 'purchasing', 'label' => __('Purchasing & goods in', 'taxmod-stock'), 'items' => self::purchasingItems($item)],
            ['key' => 'stock', 'label' => __('Stock', 'taxmod-stock'), 'items' => [
                // D-1174: a node of the material tree is a group; its stock holds every group below it.
                $item('group-stock', __('Group stock', 'taxmod-stock'), Pages::STOCK, 'gruppenbestand'),
                // Stefan 19.12.2026: stock questions — a group, conditions on its fields, stock, parts lists and orders.
                $item('stock-query', __('Stock query', 'taxmod-stock'), Pages::STOCK, 'abfrage'),
                // N2 (2.0): one search over materials, places, lots and what other modules add.
                $item('search', __('Search', 'taxmod-stock'), Pages::STOCK, 'suche'),
                // N8 (2.0): stock value, losses of a month, slow movers.
                $item('month-report', __('Month report', 'taxmod-stock'), Pages::STOCK, 'bericht'),
                $item('use', __('Consumption', 'taxmod-stock'), Pages::STOCK, 'verbrauch'),
                $item('reservations', __('Reservations', 'taxmod-stock'), Pages::STOCK, 'reservierungen'),
                $item('places', __('Place stock', 'taxmod-stock'), Pages::STOCK, 'lagerorte'),
            ]],
            // D-957 names «Fertigung» among the module's areas; D-1139 is its first page.
            // Stefan 28.12.2026 «ich will nicht noch ein Hauptmenüpunkt»: Entwicklung and Fertigung share one area, its key stays.
            ['key' => 'production', 'label' => __('Development & manufacturing', 'taxmod-stock'), 'items' => [
                // D-1301: the manufacturing module shows the project boxes itself; this page stays only without it.
                ...(StockPage::boxesInModule() === null ? [$item('project-boxes', __('Project containers', 'taxmod-stock'), Pages::STOCK, 'fertigung')] : []),
                // D-1142: the manufacturing module (wp_tax_manufacturing) and «Entwicklung» hang their pages here, by `position`,
                // so the points of one group stand together whichever module brings them.
                ...self::byGroup(self::modules('production')),
            ]],
            // Stefan 28.12.2026 (card «Ja, mit Verkauf & Versand»): like «Entwicklung & Fertigung», one area with the groups «Verkauf»
            // and «Versand» the sales module brings; the key stays.
            ['key' => 'outbound', 'label' => __('Sales & shipping', 'taxmod-stock'), 'items' => self::byGroup(self::modules('outbound'))],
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
                // Stefan 28.12.2026 (card «Ja, 6 Seiten»): one settings page per process under «Prozesse», in the order of the menu.
                ...ProcessSettings::items(self::modules('settings')),
                ...array_values(array_filter(self::modules('settings'), static fn (array $module): bool => $module['process'] === '')),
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
     * Einkauf › Mindestbestand, Bedarf, Einkaufsliste · Wareneingang (click = Alle) › Bestellt, Unterwegs, Angekommen, Test ·
     * Abgeschlossen › Eingebucht, Verworfen, Archiv · Eingang (click = the modeller's inbox) › the modules' pages (Postfach).
     * «Bestellt» is the goods in's list only; the purchasing page's own «Bestellt» leads there (one list, not two).
     *
     * @param \Closure(string, string, string, string=): array<string, mixed> $item
     * @return list<array<string, mixed>>
     */
    private static function purchasingItems(\Closure $item): array
    {
        $buying = ['path' => [__('Purchasing', 'taxmod-stock')]];
        $in     = ['path' => [__('Goods in', 'taxmod-stock')]];
        $closed = ['path' => [__('Closed', 'taxmod-stock')]];
        $inbox  = __('Inbox', 'taxmod-stock');

        return [
            // D-1242: the list says what it holds; Stefan 28.12. «Mindestbestand» — it feeds the demand, no stage of its own.
            $buying + $item('reorder', __('Minimum stock', 'taxmod-stock'), Pages::PURCHASE, 'nachbestellen'),
            $buying + $item('demand', __('Demand', 'taxmod-stock'), Pages::PURCHASE, 'bedarf'),
            $buying + $item('to-order', __('Shopping list', 'taxmod-stock'), Pages::PURCHASE, 'bestellen'),
            // D-1185 head: the group «Wareneingang» opens every order not archived («Alle», F46).
            $in + ['head' => true] + $item('inbound-all', __('Goods in', 'taxmod-stock'), Pages::INBOUND, 'all'),
            // In the order of the process (his question 2026-11-01: «die reihenfolge im menü stimmt nicht mit dem ablauf in den tabs überein»).
            $in + $item('awaited', __('Ordered', 'taxmod-stock'), Pages::INBOUND, 'ordered'),
            $in + $item('on-the-way', __('In transit', 'taxmod-stock'), Pages::INBOUND, 'shipped'),
            // D-1440, his word 2026-11-18 11:36: «einbuchen … sollte das Teil des angekommenen Bildschirms sein» — no item of its own.
            // Stefan 28.12.: where a click on the area lands.
            $in + ['opens_area' => true] + $item('arrived', __('Arrived', 'taxmod-stock'), Pages::INBOUND, 'arrived'),
            $in + $item('test', __('Test', 'taxmod-stock'), Pages::INBOUND, 'test'),
            $closed + $item('booked', __('Booked in', 'taxmod-stock'), Pages::INBOUND, 'booked'),
            $closed + $item('dropped', __('Discarded', 'taxmod-stock'), Pages::PURCHASE, 'verworfen'),
            $closed + $item('archive', __('Archive', 'taxmod-stock'), Pages::INBOUND, 'archived'),
            // D-1825 (Mail 0.6.31): the modules' purchasing pages, the purchasing mailbox «Postfach» and the modeller's inbox as the
            // group's head, under «Eingang» whatever path they bring — the papers the orders and their states are read from.
            ...array_map(static fn (array $module): array => ['path' => [$inbox]] + $module, self::modules('purchasing')),
        ];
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
     * Stefan 28.12.2026: by position, and the points of one top group together at the place of its first point — «Entwicklung»
     * gets «Projekte» from one module and «Revisionen» from another.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function byGroup(array $items): array
    {
        $first = [];

        foreach ($items as $item) {
            $group         = (string) (((array) ($item['path'] ?? []))[0] ?? "\0" . ($item['key'] ?? ''));
            $first[$group] = min($first[$group] ?? PHP_INT_MAX, (int) ($item['position'] ?? 100));
        }

        $rank = static fn (array $item): array => [$first[(string) (((array) ($item['path'] ?? []))[0] ?? "\0" . ($item['key'] ?? ''))], (int) ($item['position'] ?? 100)];
        usort($items, static fn (array $a, array $b): int => $rank($a) <=> $rank($b));

        return $items;
    }

    /**
     * The connection modules' pages of one area, each opened inside the frame (D-1085).
     *
     * @return list<array{key: string, label: string, page: string, tab: string, module: string, process: string}>
     */
    private static function modules(string $area): array
    {
        $items = [];

        foreach (ModulePage::all() as $module) {
            if ($module['area'] === $area) {
                $items[] = ['key' => 'module-' . sanitize_key($module['slug']), 'label' => $module['label'], 'page' => Pages::MODULE, 'tab' => '', 'module' => $module['slug'], 'path' => $module['path'], 'position' => $module['position'], 'process' => $module['process'] ?? '']
                    + ($module['opens_area'] ? ['opens_area' => true] : [])
                    + ($module['hidden'] ? ['hidden' => true] : [])
                    + (($module['head'] ?? false) ? ['head' => true] : []);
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
        $tab        = $page === Pages::PURCHASE && $tab === 'angebote' ? 'bedarf' : $tab;
        // Stefan 28.12.2026: «Bestellt» is the goods in's list, finished and archived demands stand under «Abgeschlossen › Archiv».
        [$marked, $tab] = $page === Pages::PURCHASE && in_array($tab, ['bestellt', 'beendet', 'archiviert'], true)
            ? [Pages::INBOUND, $tab === 'bestellt' ? InboundStage::Ordered->value : InboundStage::Archived->value]
            : [$page, $tab];
        // Nacht-Review 12.12. (lager-rest Nr. 13, D14): the goods receipt marks the stage it drew — an order opened without `tab`
        // stands where it is now, not under «Bestellt».
        $tab        = $page === Pages::INBOUND && InboundPage::shownTab() !== '' ? InboundPage::shownTab() : $tab;
        $overview   = $page === Pages::COCKPIT ? CockpitPage::areaKey(sanitize_key((string) ($_GET[CockpitPage::AREA] ?? ''))) : '';
        // D-1128: an area's overview opens its area in the navigation, no item marked; D-1134: a group's overview opens the group.
        $group      = $overview === '' ? '' : sanitize_text_field(wp_unslash((string) ($_GET[CockpitPage::GROUP] ?? '')));
        $active     = $overview !== '' && $overview !== 'cockpit' ? ['area' => $overview, 'item' => '', 'group' => $group] : $navigation->active($marked, $tab, $page === Pages::MODULE ? ModulePage::requested() : '');
        // D-1581: a search begun on «Bestand» stays in «Bestand» — its list is the material tab, but the menu marks the area it came from.
        if ($page === Pages::STOCK && $tab === 'material' && StockPage::asksStock()) {
            $active = ['area' => 'stock', 'item' => '', 'group' => ''];
        }

        // D-1675: the record view («Datensatz») is reached from every area and stands in the frame like them, under Stammdaten.
        if ($active === null && $page === Pages::RECORD) {
            $active = ['area' => 'masterdata', 'item' => '', 'group' => ''];
        }

        if ($active === null) {
            // Stefan 31.12.: a framed page without a menu point still offers the person's links, which the bar above it left to the frame.
            return self::linksWithoutMenu() . $side . $html;
        }

        // G3 (Stefan 21.12.): the frame's look is assets/logistics-shell.css, enqueued with the page (Plugin, admin_enqueue_scripts).
        // Stefan 21.12. («Split Layout … für mehrere Splits»): menu | page is the modeller's split layout, the menu 300 px wide.
        return \Taxmod\WordPress\Admin\Split::layout([
            // D-1521, his word 2026-11-20: «wenn … das Menü auf Höhe des unteren Kästchen anfangen würde. Mach doch da einfach mal ein
            // Kästchen drüber in der Größe der Überschrift», «Tax Logistik … diesen oberen Punkt im Menü Logistik einfach weglassen» —
            // the module's name in a box as high as the page head beside it, and no title inside the menu any more.
            ['class' => 'taxmod-shell-column', 'width' => '300px',
                'html' => '<div class="taxmod-shell-head">' . self::toggle() . '<span class="taxmod-shell-name">' . esc_html__('Tax Logistics', 'taxmod-stock') . '</span></div><nav class="taxmod-shell-nav" id="taxmod-shell-nav" data-taxmod-morph aria-label="' . esc_attr__('Logistics', 'taxmod-stock') . '">'
                    . self::menu($navigation, $active) . '</nav>' . ($side === '' ? '' : '<div class="taxmod-shell-side" id="taxmod-shell-side" data-taxmod-morph>' . $side . '</div>')],
            ['class' => 'taxmod-shell-main', 'html' => self::backLink() . $html],
        ], 'taxmod-shell' . (self::isFullscreen() ? ' is-fullscreen' : '') . ($side === '' ? '' : ' has-side'));
    }

    /**
     * Stefan 31.12. («die Idee mit dem Einklappmenü hatte ich auch schon»): the button in the head box that folds the menu away and
     * back (assets/shell-menu.js); folded, the page takes the width. The choice stays per device; a phone starts folded.
     */
    private static function toggle(): string
    {
        $label = __('Show or hide the menu', 'taxmod-stock');

        return \Taxmod\WordPress\Admin\ListPage::button('', '', false, '', '', '', [
            'type' => 'button', 'class' => 'taxmod-shell-toggle', 'title' => $label, 'aria-label' => $label,
            'aria-controls' => 'taxmod-shell-nav', 'aria-expanded' => 'true',
        ], 'menu');
    }

    /** The person's links where the frame draws no menu; '' where the modeller still has its own bar or WordPress shows its bars. */
    private static function linksWithoutMenu(): string
    {
        if (! Plugin::frameLinks() || ! self::isFullscreen()) {
            return '';
        }

        return '<nav class="taxmod-fullscreen-bar taxmod-fullscreen-links" aria-label="' . esc_attr__('Logistics', 'taxmod-stock') . '">'
            . \Taxmod\WordPress\Admin\FullScreen::links(self::thisAddress()) . '</nav>';
    }

    /** The whole address of this request, where a switch returns to. */
    private static function thisAddress(): string
    {
        return esc_url_raw((is_ssl() ? 'https://' : 'http://') . sanitize_text_field(wp_unslash((string) ($_SERVER['HTTP_HOST'] ?? ''))) . wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '')));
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
        $back = self::thisAddress();
        $html = '<ul>';

        foreach ($navigation->areas() as $area) {
            $here  = $area['key'] === $active['area'];
            // D-1241, his word 2026-11-09: «cock pit nun in weiteren unterpunkt cockpit ds sollte so nicht sein nur cockpit einmal» —
            // an area with exactly one item is that item: no list below it, the area opens it. A second item brings both back.
            $single = count($area['items']) === 1 && ! isset($area['items'][0]['path']);
            // D-1128: the area itself opens its overview with a tile per item.
            // His report 2026-11-14 «warum so und nicht so»: an item a module marks `opens_area` is what its area opens.
            // Stefan 28.12.2026: the start page chosen on the area's process page comes first; gone or not allowed, the default.
            $head  = ProcessSettings::home($area['key'], $area['items'])
                ?? array_values(array_filter($area['items'], static fn (array $item): bool => ! empty($item['opens_area'])))[0] ?? null;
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

        // Stefan 31.12. (tablet): in full screen the person's links (start, settings, profile, switch, logout) stand here under the
        // menu instead of in a bar fixed over the page, which covered the tables.
        if ($full && Plugin::frameLinks()) {
            return $html . '</ul><div class="taxmod-shell-mode taxmod-shell-links taxmod-fullscreen-links">' . \Taxmod\WordPress\Admin\FullScreen::links($back) . '</div>'
                . ($appOnly ? '' : '<p class="taxmod-shell-mode"><a href="' . esc_url(admin_url()) . '">' . esc_html__('To WordPress', 'taxmod-stock') . '</a></p>');
        }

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

}
