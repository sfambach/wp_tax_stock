<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Renderer\DecimalText;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Draw\SelectMarkup;
use TaxmodStock\Core\LocationSettings;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\TestSettings;
use TaxmodStock\Core\ViewSettings;
use TaxmodStock\WordPress\NightOffers;
use TaxmodStock\WordPress\StockService;

/**
 * Logistik › Einstellungen › Grundeinstellungen (D-1085): the general settings of the stock, inside the stock interface —
 * where material is and the tab view. Since Stefan's word 28.12.2026 the sections of a process (purchasing, goods in,
 * put-away) are drawn here but stand on Einstellungen › Prozesse ({@see ProcessSettings}); before that:
 * branches without material, the place for purchases without material (D-972), the test place (D-1111); the place and the test of a group are group properties (D-1259)
 * (D-1111) and the view of the tabs. The technical structure ids stay on the modeller's Configuration tab «Lager» ({@see SettingsTab}).
 *
 * The options are the ones the Configuration tab wrote before, so nothing set there is lost.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1085
 */
final class SettingsPage
{
    public const PAGE   = Pages::SETTINGS;
    public const ACTION = 'taxmod_stock_basics';
    public const USER_TAB = 'benutzer';
    public const USER_ACTION = 'taxmod_stock_user_settings';

    /**
     * D-1502: a module adds its own lines to Benutzereinstellungen —
     * `apply_filters(USER_SETTINGS_FILTER, [])` → list<array{label: string, control: string, save: callable(): void}>.
     * `control` is the module's escaped HTML inside this form; `save` reads its own fields after the stock checked the nonce.
     */
    public const USER_SETTINGS_FILTER = 'taxmod_user_settings';

    public static function url(): string
    {
        return add_query_arg(['page' => self::PAGE], admin_url('admin.php'));
    }

    public function render(): string
    {
        // D-1585: the business settings are configuration; whoever may not change them sees their own settings here.
        if (sanitize_key((string) ($_GET['tab'] ?? '')) === self::USER_TAB || ! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            return $this->userSettings();
        }

        // D-1373: the page in the modeller's template.
        return Screen::settings(__('Basic settings', 'taxmod-stock'), '', '', Notice::take()
            . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false) . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            // D-1308: «Speichern» in the toolbar above the form.
            . Bar::buttons([[StockPage::saveButton()]])
            // Stefan 28.12.2026: purchasing, goods in and put-away stand under Einstellungen › Prozesse ({@see ProcessSettings}).
            . $this->materialInSection()
            // Without the modeller's lines (an older modeller) the process sections stay here, with their headings.
            . (ProcessSettings::active() ? '' : $this->placesSection(__('Put-away', 'taxmod-stock')) . $this->inboundSection(__('Goods in', 'taxmod-stock'))
                . $this->purchaseSection(__('Purchasing', 'taxmod-stock')) . ListPage::settings([array_diff_key(self::productionInboundLine(), ['save' => true])]))
            . $this->viewsSection()
            . '</form>', (string) TAXMOD_STOCK_VERSION);
    }

    /** admin-post: capability → nonce → validate and sanitize per field (in {@see save()}) → keep → back to the page. */
    public function handle(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        Acts::nonce(self::ACTION);

        $post = wp_unslash($_POST);
        $this->save(is_array($post) ? $post : []);
        Notice::remember('success', __('Saved.', 'taxmod-stock'));
        wp_safe_redirect(self::url());
        exit;
    }

    /**
     * D-1232: what each person sets for themselves — stored with the user, never as a site option, so one person's choice
     * changes nothing for another.
     */
    private function userSettings(): string
    {
        $own = self::ownSingleHit();

        // Stefan 20.11. 18:16: «Benutzereinstellungen für S-Fambach … dann kann dieser kleine Text da wegbleiben».
        return Screen::settings(sprintf(/* translators: %s: the user's display name */ __('User settings for %s', 'taxmod-stock'), wp_get_current_user()->display_name), '', '', Notice::take()
            . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . wp_nonce_field(self::USER_ACTION, '_wpnonce', true, false) . '<input type="hidden" name="action" value="' . esc_attr(self::USER_ACTION) . '">'
            . Bar::buttons([[StockPage::saveButton()]])
            // D-1521: name | field | explanation in three columns, as on Grundeinstellungen.
            . ListPage::settings([
                ['label' => __('Full screen', 'taxmod-stock'), 'control' => '<label>' . ListPage::field(InputKind::Tick, 'fullscreen', '1', ['checked' => (string) (LogisticsShell::isFullscreen()) === '1']) . ' '
                    . esc_html__('Show logistics without WordPress bars', 'taxmod-stock') . '</label>'],
                ['label' => __('Columns of the lists', 'taxmod-stock'), 'control' => '<label>' . ListPage::field(InputKind::Tick, 'reset_columns', '1') . ' '
                    . esc_html__('Reset own column choice of all lists', 'taxmod-stock') . '</label>'],
                // His wish 2026-11-09: the trees on the left open as he left them; this forgets it.
                ['label' => __('Trees on the left', 'taxmod-stock'), 'control' => '<label>' . ListPage::field(InputKind::Tick, 'reset_trees', '1') . ' '
                    . esc_html__('Forget the remembered branch and open branches of all trees', 'taxmod-stock') . '</label>'],
                // D-1468: the person's own choice wins over the Grundeinstellung.
                ['label' => __('With exactly one hit', 'taxmod-stock'), 'for' => 'taxmod-stock-single', 'control' => SelectMarkup::of('single_hit', ['0' => __('Stay in the list', 'taxmod-stock'), '1' => __('Open at once', 'taxmod-stock')],
                    $own === null ? null : ($own ? '1' : '0'), attributes: ['id' => 'taxmod-stock-single'], nothingWord: __('As in the basic settings', 'taxmod-stock')),
                    'hint' => __('Applies to the material search.', 'taxmod-stock')],
                ...array_map(static fn (array $line): array => ['label' => $line['label'], 'control' => $line['control']], self::moduleSettings()),
            ])
            . '</form>', (string) TAXMOD_STOCK_VERSION);
    }

    /**
     * D-1502: the modules' own lines, each checked for its shape; a line that lacks one part stays out.
     *
     * @return list<array{label: string, control: string, save: callable}>
     */
    public static function moduleSettings(): array
    {
        $lines = [];
        foreach ((array) apply_filters(self::USER_SETTINGS_FILTER, []) as $line) {
            if (is_array($line) && is_string($line['label'] ?? null) && is_string($line['control'] ?? null) && is_callable($line['save'] ?? null)) {
                $lines[] = ['label' => $line['label'], 'control' => $line['control'], 'save' => $line['save']];
            }
        }

        return $lines;
    }

    /** The user meta of D-1468: '' follows the site, '0' stays in the list, '1' opens the one hit. */
    public const SINGLE_HIT_META = 'taxmod_stock_single_hit';

    /** D-1468: the person's own choice for a single hit; null follows the Grundeinstellung. */
    public static function ownSingleHit(): ?bool
    {
        $own = (string) get_user_meta(get_current_user_id(), self::SINGLE_HIT_META, true);

        return $own === '' ? null : $own === '1';
    }

    /** admin-post for Benutzereinstellungen: logged in with access to the stock → nonce → keep for this user → back. */
    public function handleUser(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        Acts::nonce(self::USER_ACTION);
        $this->saveUser(! empty($_POST['fullscreen']), ! empty($_POST['reset_columns']), ! empty($_POST['reset_trees']));
        $single = sanitize_key((string) wp_unslash($_POST['single_hit'] ?? ''));
        update_user_meta(get_current_user_id(), self::SINGLE_HIT_META, in_array($single, ['0', '1'], true) ? $single : '');
        foreach (self::moduleSettings() as $line) {
            ($line['save'])();
        }
        Notice::remember('success', __('Saved.', 'taxmod-stock'));
        wp_safe_redirect(add_query_arg('tab', self::USER_TAB, self::url()));
        exit;
    }

    public function saveUser(bool $fullscreen, bool $resetColumns, bool $resetTrees = false): void
    {
        LogisticsShell::setFullscreen($fullscreen);

        if ($resetTrees) {
            ListPage::resetTreeStates();
        }

        if ($resetColumns) {
            ListPage::resetColumns();
        }
    }

    /** One section per tab of the stock page; «Gleich aufgeklappt» where its rows can be opened. */
    private function viewsSection(): string
    {
        $views  = (new StockService())->viewSettings();
        $titles = [
            'material'     => [__('Material', 'taxmod-stock'), __('Under each material its stock lots (date, rest, price, storage place) are shown open at once.', 'taxmod-stock')],
        ];
        $rows   = [];

        foreach ($titles as $tab => [$title, $explain]) {
            $rows[] = ['label' => $title, 'control' => '<label>' . ListPage::field(InputKind::Tick, 'taxmod_stock_views[' . $tab . ']', '1', ['checked' => (string) ($views->expanded($tab)) === '1']) . ' ' . esc_html__('Expanded at once', 'taxmod-stock') . '</label>', 'hint' => $explain];
            // D-1468: off unless set — the list shows its one row and the person opens it.
            $rows[] = ['label' => '', 'control' => '<label>' . ListPage::field(InputKind::Tick, 'taxmod_stock_single[' . $tab . ']', '1', ['checked' => (string) ($views->opensSingleHit($tab)) === '1']) . ' '
                . esc_html__('Open at once with exactly one hit', 'taxmod-stock') . '</label>', 'hint' => __('Otherwise the list with the one row stays. Everyone can choose differently for themselves in the user settings.', 'taxmod-stock')];
        }

        $rows[] = ['label' => __('Stocktaking, consumption', 'taxmod-stock'), 'control' => '', 'hint' => __('These tabs have no rows to expand.', 'taxmod-stock')];

        // D-1521: name | field | explanation in three columns.
        return self::section(__('Tab view', 'taxmod-stock'), 'taxmod_stock_views_sent', ListPage::settings($rows));
    }

    /** D-972: the place for a purchase without material; the place of a group is set in its Lager view (D-1259). */
    public function placesSection(string $title = ''): string
    {
        $stock = new StockService();

        return self::section($title, 'taxmod_stock_places_sent', ListPage::settings([['label' => __('Storage place for order items without material', 'taxmod-stock'), 'control' => $stock->placeChooser('taxmod_stock_unreferenced', (int) $stock->locationSettings()->unreferenced),
                'hint' => __('Goods in suggests the material\'s storage place, otherwise the default storage place of its group (set in the group\'s stock view, inherited downwards), otherwise the structure\'s default place, otherwise this one.', 'taxmod-stock')],
                // His word 2026-11-22: «mach sie schaltbar und nimm sie standardmäßig raus».
                ['label' => __('Block transfers between reserved areas', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Tick, 'taxmod_stock_area_lock', '1', ['checked' => $stock->locksBetweenAreas()]),
                'hint' => __('Ticked: goods from a reserved area (e.g. a project container) do not go directly into another, only via a free place. Reserved lots always stay blocked.', 'taxmod-stock')]]));
    }

    /**
     * D-1522, his word 2026-11-20 17:52: «Material steht in» — the branches under `Model` that hold material, each chosen in the
     * modeller's node chooser, «+» for one more, the bin for one less; every other branch is left out of the material search,
     * the tree and the groups. No node id is typed.
     */
    private function materialInSection(): string
    {
        $stock = new StockService();
        $in    = $stock->materialIn() ?? [];
        $rows  = [];
        $hint  = __('Only these branches under Model (with everything below) contain material. Material search, tree and material groups leave out all others, such as the source directory.', 'taxmod-stock')
            . ($stock->materialIn() === null && $stock->notMaterial() !== [] ? ' ' . __('Not set yet: the older list «No material» applies.', 'taxmod-stock') : '');

        foreach ($in as $i => $node) {
            $rows[] = ['label' => $i === 0 ? __('Material is in', 'taxmod-stock') : '', 'hint' => $i === 0 ? $hint : '',
                'control' => $stock->branchChooser('taxmod_stock_material_in[' . $i . ']', $node) . ' ' . ListPage::iconButton('trash', __('Remove', 'taxmod-stock'), '', 'taxmod_stock_material_in_remove', (string) $i)];
        }

        $rows[] = ['label' => $in === [] ? __('Material is in', 'taxmod-stock') : '', 'hint' => $in === [] ? $hint : '',
            'control' => $stock->branchChooser('taxmod_stock_material_in[' . count($in) . ']') . ' ' . ListPage::iconButton('plus', __('Add', 'taxmod-stock'), '', 'taxmod_stock_material_in_add', '1')];

        return self::section(__('Material', 'taxmod-stock'), 'taxmod_stock_material_in_sent', ListPage::settings($rows));
    }

    /**
     * Prozesse › Wareneingang (Stefan 28.12.2026): D-1002, D-1111 the goods receipt's test place and its archive; which groups
     * are tested is a group property (D-1259). The demand's archive went to Einkauf, the manufacturing goods-in place to Fertigung.
     */
    public function inboundSection(string $title = ''): string
    {
        $stock    = new StockService();
        $settings = $stock->testSettings();

        // D-1521: name | field | explanation in three columns.
        return self::section($title, 'taxmod_stock_tests_sent', ''
            // D-1541: what needs a test is said by the test rules; until the first rule, by the group property (D-1259).
            . '<p>' . esc_html__('Used stock lots that a test rule fits (Settings › Test rules) appear after goods in under Logistics › Goods in › Test; new goods do not. As long as there is no rule, «Test after goods in» at the group still applies.', 'taxmod-stock') . '</p>'
            . ListPage::settings([
                ['label' => __('Goods in from', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Moment, 'taxmod_stock_inbound_since', (string) $stock->inboundSince(), ['note' => 'date']),
                    'hint' => __('Older orders count as order history and go straight under «Archived».', 'taxmod-stock')],
                ['label' => __('Archive after', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Number, 'taxmod_stock_inbound_archive_days', (string) $stock->inboundArchiveDays(), ['min' => 1]) . ' ' . esc_html__('days', 'taxmod-stock'),
                    'hint' => __('Booked-in orders move under «Archived» this many days after «Received on».', 'taxmod-stock')],
                // D-1375, his wish 2026-11-15 «prozentsatz in den einstellungen festlegbar»; his choice 2026-12-03: 50 %, both ways, one setting for all.
                ['label' => __('Price warning from', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Number, 'taxmod_stock_price_warn_percent', (string) $stock->priceWarnPercent(), ['min' => 1]) . ' ' . esc_html__('% deviation from the last order item', 'taxmod-stock'),
                    'hint' => __('Goods in warns when the unit price lies this much above or below the last order item of the same material; booking in then only works after «Price is right».', 'taxmod-stock')],
                // D-1111: an ordinary place the setting names, never a name in code.
                ['label' => __('Storage place for test', 'taxmod-stock'), 'control' => $stock->placeChooser('taxmod_stock_test_place', (int) $settings->place),
                    'hint' => __('Goods in suggests this place for used goods from these groups (not for new goods); empty: the usual suggestion.', 'taxmod-stock')],
                // D-1440: where «Einlagern» puts a purchase without a place.
                ['label' => __('Goods-in storage place', 'taxmod-stock'), 'control' => $stock->placeChooser('taxmod_stock_receipt_inbound', $stock->receiptInbound()),
                    'hint' => __('«Put away» puts an order item without a storage place here; from there it goes to its place by transfer. Empty: «Put away» needs a storage place in the row.', 'taxmod-stock')],
                // Stefan 01.01.2027 («das Datenblatt von Mouser holen … anstatt von den anderen»): a setting, no shop name in code.
                ['label' => __('Datasheet shop', 'taxmod-stock'), 'control' => \Taxmod\WordPress\Draw\SelectMarkup::of('taxmod_stock_datasheet_shop',
                    array_map('strval', array_replace([], ...array_values($stock->firms() ?: [[]]))), (string) $stock->datasheetShop(), true, nothingWord: __('none', 'taxmod-stock')),
                    'hint' => __('«New material» from a part number takes datasheet and picture from this shop\'s offer of the same maker number where the chosen shop has none.', 'taxmod-stock')],
            ]));
    }

    /** D-1303: where finished boards come in, an ordinary place the setting names — a line of Prozesse › Fertigung. */
    public static function productionInboundLine(): array
    {
        $stock = new StockService();

        return ['label' => __('Production goods-in storage place', 'taxmod-stock'), 'control' => $stock->placeChooser('taxmod_stock_production_inbound', $stock->productionInbound()),
            'hint' => __('Finished boards from manufacturing arrive here.', 'taxmod-stock'),
            'save' => static function (array $post): void {
                if (! array_key_exists('taxmod_stock_production_inbound', $post)) {
                    return;
                }

                update_option(StockService::PRODUCTION_INBOUND, self::knownPlace(absint($post['taxmod_stock_production_inbound'])), false);
            }];
    }

    /** A storage place that exists, else 0. */
    private static function knownPlace(int $place): int
    {
        try {
            return isset((new StockService())->places()[$place]) ? $place : 0;
        } catch (StockError) {
            return 0;
        }
    }

    /**
     * One titled part of the settings form (Nachtcheck 18.12., G24): its heading and the marker that says it was sent, so
     * {@see save()} only touches the parts on the page. The heading is drawn here once, not by hand in every part.
     *
     * @param string $body escaped HTML (CD-8)
     */
    private static function section(string $title, string $sent, string $body): string
    {
        return ($title === '' ? '' : Screen::title($title)) . '<input type="hidden" name="' . esc_attr($sent) . '" value="1">' . $body;
    }

    /**
     * Stefan 16.12. (Karte «Jetzt bauen»): the standard shops — every new demand is asked at them from the start, so their
     * columns stand and «Alle Shops abfragen» asks them in one go. Firms of the register, chosen as anywhere else (D-1182).
     */
    public function purchaseSection(string $title = ''): string
    {
        $stock = new StockService();
        // Stefan 28.12.2026: the demand's archive belongs to purchasing (it stood under «Test after goods in»).
        $noShops = ! $stock->structure()->hasField('order_asked');
        $archive = self::section($noShops ? $title : '', 'taxmod_stock_demand_archive_sent', ListPage::settings([['label' => __('Archive finished demand after', 'taxmod-stock'),
            'control' => ListPage::field(InputKind::Number, 'taxmod_stock_demand_archive_days', (string) $stock->demandArchiveDays(), ['min' => 1]) . ' ' . esc_html__('days', 'taxmod-stock'),
            'hint' => __('A demand that has gone entirely into orders appears under «Finished» and, this many days after its last order, under «Archived».', 'taxmod-stock')]]));

        if ($noShops) {
            return $archive;
        }

        $shops = $stock->standardShops();
        $tree  = $stock->firmTree();
        $hint  = __('Every new demand has these shops as columns right away; «Query all shops» queries them together. A demand can deselect a shop again with ✕.', 'taxmod-stock');
        $rows  = [];

        $shipping = $stock->shopShipping();
        // N14 (2.0): each default shop's shipping beside it, so «Gesamtkosten je Shop» (#714) weighs it.
        $money    = static fn (?float $value): string => $value === null ? '' : DecimalText::stored($value);

        foreach ($shops as $i => $firm) {
            $rows[] = ['label' => $i === 0 ? __('Default shops', 'taxmod-stock') : '', 'hint' => $i === 0 ? $hint . ' ' . __('Shipping, «free from» and the duty per kind of goods make the comparison weigh each shop with them; empty: not weighed.', 'taxmod-stock') : '',
                'control' => FirmChoice::field('taxmod_stock_standard_shops[' . $i . ']', $tree, $firm)
                    . ' ' . ListPage::field(InputKind::Decimal, 'taxmod_stock_shop_shipping[' . $i . '][cost]', $money($shipping[$firm]['cost'] ?? null), ['size' => 6, 'placeholder' => __('Shipping €', 'taxmod-stock'), 'title' => __('Shipping in euro', 'taxmod-stock')])
                    . ' ' . ListPage::field(InputKind::Decimal, 'taxmod_stock_shop_shipping[' . $i . '][free_from]', $money($shipping[$firm]['free_from'] ?? null), ['size' => 6, 'placeholder' => __('free from €', 'taxmod-stock'), 'title' => __('Free shipping from this goods value in euro', 'taxmod-stock')])
                    // Stefan 28.12.: the EU duty per kind of goods (3 € from 1.7.2026) of a shop shipping from outside the EU.
                    . ' ' . ListPage::field(InputKind::Decimal, 'taxmod_stock_shop_shipping[' . $i . '][customs]', $money($shipping[$firm]['customs'] ?? null), ['size' => 6, 'placeholder' => __('Duty €/kind', 'taxmod-stock'), 'title' => __('EU duty per kind of goods in euro for consignments up to 150 € from outside the EU; empty for shops inside the EU', 'taxmod-stock')])
                    // Koordinator 28.12. (cost price with tax): a shop quoting net gets the VAT put on in the comparison.
                    . ' <label>' . ListPage::field(InputKind::Flag, 'taxmod_stock_shop_shipping[' . $i . '][net]', ($shipping[$firm]['net'] ?? false) === true ? '1' : '0') . ' ' . esc_html__('net prices', 'taxmod-stock') . '</label>'
                    . ' ' . ListPage::iconButton('trash', __('Remove', 'taxmod-stock'), '', 'taxmod_stock_standard_shops_remove', (string) $i)];
        }

        $rows[] = ['label' => $shops === [] ? __('Default shops', 'taxmod-stock') : '', 'hint' => $shops === [] ? $hint : '',
            'control' => FirmChoice::field('taxmod_stock_standard_shops[' . count($shops) . ']', $tree, null) . ' ' . ListPage::iconButton('plus', __('Add', 'taxmod-stock'), '', 'taxmod_stock_standard_shops_add', '1')];
        // Stefan 01.01.2027 («bei Platinen … eher die Platinenhersteller»): a demand of bare boards starts with these instead.
        $makers   = $stock->boardShops();
        $makerTip = __('A new demand of bare boards has these as columns instead of the default shops; a board maker is not searched for parts, a default shop not for bare boards.', 'taxmod-stock');

        foreach ($makers as $i => $firm) {
            $rows[] = ['label' => $i === 0 ? __('Board makers', 'taxmod-stock') : '', 'hint' => $i === 0 ? $makerTip : '',
                'control' => FirmChoice::field('taxmod_stock_board_shops[' . $i . ']', $tree, $firm)
                    . ' ' . ListPage::iconButton('trash', __('Remove', 'taxmod-stock'), '', 'taxmod_stock_board_shops_remove', (string) $i)];
        }

        $rows[] = ['label' => $makers === [] ? __('Board makers', 'taxmod-stock') : '', 'hint' => $makers === [] ? $makerTip : '',
            'control' => FirmChoice::field('taxmod_stock_board_shops[' . count($makers) . ']', $tree, null) . ' ' . ListPage::iconButton('plus', __('Add', 'taxmod-stock'), '', 'taxmod_stock_board_shops_add', '1')];
        // Stefan 28.12. «langsam im Hintergrund nachlesen … bis alles da ist»: when the shops of the open demands are asked.
        $rows[] = ['label' => __('Prices in the background', 'taxmod-stock'),
            'hint' => sprintf(/* translators: %d: searches per shop */ __('Asks the shops of every open demand by themselves. Every quarter hour: at most %d searches per shop, until every position has its price.', 'taxmod-stock'), NightOffers::PER_SHOP),
            'control' => ListPage::field(InputKind::Choice, 'taxmod_stock_night_offers', (string) NightOffers::mode(), ['choices' => [
                (string) NightOffers::OFF    => __('Off (only «Query all shops»)', 'taxmod-stock'),
                (string) NightOffers::NIGHT  => __('Every night', 'taxmod-stock'),
                (string) NightOffers::STEADY => __('Every quarter hour, a few at a time', 'taxmod-stock'),
            ]])];

        $rows[] = ['label' => __('VAT on net prices', 'taxmod-stock'),
            'hint' => __('Put on net prices — those a shop module marks net, else those of shops ticked «net prices» — so the comparison shows cost prices with tax. Stored prices are kept with tax.', 'taxmod-stock'),
            'control' => ListPage::field(InputKind::Decimal, 'taxmod_stock_vat', DecimalText::stored((new StockService())->vatRate()), ['size' => 4]) . ' %'];
        // Stefan 28.12.: a price chosen or answered stays at the source with its day; only an older one is asked again.
        $rows[] = ['label' => __('Stored prices are fresh for', 'taxmod-stock'),
            'hint' => __('A price at a source younger than this is used without asking the shop again; an older one is asked anew and written again.', 'taxmod-stock'),
            'control' => ListPage::field(InputKind::Number, 'taxmod_stock_price_days', (string) (new StockService())->priceDays(), ['min' => 1]) . ' ' . esc_html__('days', 'taxmod-stock')];

        return self::section($title, 'taxmod_stock_standard_shops_sent', ListPage::settings($rows)) . $archive;
    }

    /** @param array<string, mixed> $post already unslashed */
    public function save(array $post): void
    {
        if (! empty($post['taxmod_stock_views_sent'])) {
            $chosen = is_array($post['taxmod_stock_views'] ?? null) ? $post['taxmod_stock_views'] : [];
            $single = is_array($post['taxmod_stock_single'] ?? null) ? $post['taxmod_stock_single'] : [];
            $views  = [];

            foreach (array_keys(ViewSettings::DEFAULTS) as $tab) {
                $views[$tab] = ['expand' => ! empty($chosen[$tab]), 'open_single' => ! empty($single[$tab])];
            }

            update_option(StockService::VIEWS, ViewSettings::fromArray($views)->toArray(), false);
        }

        if (! empty($post['taxmod_stock_places_sent'])) {
            $settings = LocationSettings::fromArray(['unreferenced' => absint($post['taxmod_stock_unreferenced'] ?? 0)]);
            update_option(StockService::LOCATIONS, ['unreferenced' => $settings->unreferenced], false);
            update_option(StockService::AREA_LOCK, empty($post['taxmod_stock_area_lock']) ? '0' : '1', false);
        }

        if (! empty($post['taxmod_stock_material_in_sent'])) {
            $nodes  = is_array($post['taxmod_stock_material_in'] ?? null) ? $post['taxmod_stock_material_in'] : [];
            $remove = isset($post['taxmod_stock_material_in_remove']) ? (string) $post['taxmod_stock_material_in_remove'] : null;

            if ($remove !== null) {
                unset($nodes[$remove]);
            }

            update_option(StockService::MATERIAL_IN, array_values(array_unique(array_filter(array_map('absint', $nodes)))), false);
        }

        if (! empty($post['taxmod_stock_standard_shops_sent'])) {
            $firms  = is_array($post['taxmod_stock_standard_shops'] ?? null) ? $post['taxmod_stock_standard_shops'] : [];
            $remove = isset($post['taxmod_stock_standard_shops_remove']) ? (string) $post['taxmod_stock_standard_shops_remove'] : null;

            if ($remove !== null) {
                unset($firms[$remove]);
            }

            $known = array_replace([], ...array_values((new StockService())->firms() ?: [[]]));
            update_option(StockService::STANDARD_SHOPS, array_values(array_unique(array_filter(array_map('absint', $firms), static fn (int $firm): bool => isset($known[$firm])))), false);
            // N14: the shipping typed beside each shop, by the shop's firm; a removed or unknown shop loses it.
            $typed    = is_array($post['taxmod_stock_shop_shipping'] ?? null) ? $post['taxmod_stock_shop_shipping'] : [];
            $shipping = [];

            foreach ($firms as $i => $firm) {
                $cost = DecimalText::typed(trim((string) ($typed[$i]['cost'] ?? '')));
                $free = DecimalText::typed(trim((string) ($typed[$i]['free_from'] ?? '')));
                $duty = DecimalText::typed(trim((string) ($typed[$i]['customs'] ?? '')));

                $duty = $duty === null || (float) $duty <= 0 ? null : (float) $duty;
                $net  = isset($typed[$i]['net']) ? (string) $typed[$i]['net'] === '1' : null;

                // Live 28.12.: the duty alone is kept too — a shop without entered shipping keeps what its module tells.
                // Koordinator 28.12.: «net prices» is kept for every shop, ticked or not.
                if (isset($known[absint($firm)]) && (($cost !== null && (float) $cost >= 0) || $duty !== null || $net !== null)) {
                    $shipping[absint($firm)] = ['cost' => $cost === null ? null : (float) $cost, 'free_from' => $free === null ? null : (float) $free, 'customs' => $duty] + ($net === null ? [] : ['net' => $net]);
                }
            }

            update_option(StockService::SHOP_SHIPPING, $shipping, false);

            $makers = is_array($post['taxmod_stock_board_shops'] ?? null) ? $post['taxmod_stock_board_shops'] : [];
            $gone   = isset($post['taxmod_stock_board_shops_remove']) ? (string) $post['taxmod_stock_board_shops_remove'] : null;

            if ($gone !== null) {
                unset($makers[$gone]);
            }

            update_option(StockService::BOARD_SHOPS, array_values(array_unique(array_filter(array_map('absint', $makers), static fn (int $firm): bool => isset($known[$firm])))), false);

            if (isset($post['taxmod_stock_vat']) && ($vat = DecimalText::typed(trim((string) $post['taxmod_stock_vat']))) !== null && (float) $vat >= 0) {
                update_option(StockService::VAT, (float) $vat, false);
            }

            if (absint($post['taxmod_stock_price_days'] ?? 0) > 0) {
                update_option(StockService::PRICE_DAYS, absint($post['taxmod_stock_price_days']), false);
            }

            if (isset($post['taxmod_stock_night_offers'])) {
                $mode = absint($post['taxmod_stock_night_offers']);
                update_option(NightOffers::OPTION, in_array($mode, [NightOffers::NIGHT, NightOffers::STEADY], true) ? $mode : NightOffers::OFF, false);
            }
        }

        // Without the modeller's lines (ProcessSettings) the manufacturing goods-in place stands on this page.
        if (! ProcessSettings::active()) {
            (self::productionInboundLine()['save'])($post);
        }

        if (! empty($post['taxmod_stock_demand_archive_sent']) && absint($post['taxmod_stock_demand_archive_days'] ?? 0) > 0) {
            update_option(StockService::DEMAND_ARCHIVE_DAYS, absint($post['taxmod_stock_demand_archive_days']), false);
        }

        if (! empty($post['taxmod_stock_tests_sent'])) {
            update_option(StockService::TESTS, ['place' => TestSettings::fromArray(['place' => self::knownPlace(absint($post['taxmod_stock_test_place'] ?? 0))])->place], false);
            update_option(StockService::RECEIPT_INBOUND, self::knownPlace(absint($post['taxmod_stock_receipt_inbound'] ?? 0)), false);
            $shop = absint($post['taxmod_stock_datasheet_shop'] ?? 0);
            update_option(StockService::DATASHEET_SHOP, (new StockService())->firmNamed($shop) !== '' ? $shop : 0, false);
            $since = sanitize_text_field((string) ($post['taxmod_stock_inbound_since'] ?? ''));

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) === 1) {
                update_option(StockService::INBOUND_SINCE, $since, false);
            }

            if (absint($post['taxmod_stock_inbound_archive_days'] ?? 0) > 0) {
                update_option(StockService::INBOUND_ARCHIVE_DAYS, absint($post['taxmod_stock_inbound_archive_days']), false);
            }

            if (absint($post['taxmod_stock_price_warn_percent'] ?? 0) > 0) {
                update_option(StockService::PRICE_WARN_PERCENT, absint($post['taxmod_stock_price_warn_percent']), false);
            }
        }
    }

}
