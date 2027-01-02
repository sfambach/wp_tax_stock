<?php declare(strict_types=1);

namespace TaxmodStock\WordPress;

use TaxmodStock\Core\Calculation;
use TaxmodStock\Core\LabelKind;
use TaxmodStock\Core\ReservationRow;
use TaxmodStock\Core\PlaceFunctions;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\TestResult;
use TaxmodStock\Core\TestTime;
use TaxmodStock\Core\Structure;
use TaxmodStock\Core\TestSettings;
use TaxmodStock\WordPress\Admin\Acts;
use TaxmodStock\WordPress\Admin\Notice;
use TaxmodStock\WordPress\Admin\CockpitPage;
use TaxmodStock\WordPress\Admin\ChoiceListsPage;
use TaxmodStock\WordPress\Admin\ContactsPage;
use TaxmodStock\WordPress\Admin\MaterialGroupsPage;
use TaxmodStock\Core\InboundStage;
use TaxmodStock\WordPress\Admin\InboundPage;
use TaxmodStock\WordPress\Admin\LogisticsShell;
use TaxmodStock\WordPress\Admin\MaterialPicker;
use TaxmodStock\WordPress\Admin\Messages;
use TaxmodStock\WordPress\Admin\ModulePage;
use TaxmodStock\WordPress\Admin\Pages;
use TaxmodStock\WordPress\Admin\PurchasePage;
use TaxmodStock\WordPress\Admin\SettingsPage;
use TaxmodStock\WordPress\Admin\RulesSetup;
use TaxmodStock\WordPress\Admin\FieldCataloguePage;
use TaxmodStock\WordPress\Admin\RecordPage;
use TaxmodStock\WordPress\Admin\SettingsTab;
use TaxmodStock\WordPress\Admin\StockPage;

/**
 * Wires the module into WordPress: a tab on the modeller's Configuration, and the goods receipt cockpit, the page «Lager» and
 * the page «Einkauf» under the modeller's menu (D-1028: one Taxmod menu, not two; D-1027).
 */
final class Plugin
{
    /** The slug of the goods receipt cockpit; kept from the former menu «Logistik» so bookmarks and links still work (D-1028). */
    public const MENU = Admin\Pages::INBOUND;

    /** The pages that draw the modeller's forms, choosers and dialogs — they get its stylesheet and scripts in the head. */
    public const MODELLER_STYLED = [self::MENU, Pages::COCKPIT, Pages::STOCK, Pages::PURCHASE, Pages::SETTINGS, Pages::MODULE, Pages::INBOUND, Pages::CONTACTS, Pages::CHOICES, Pages::UNITS, Pages::MATERIAL_GROUPS, Pages::RULES, Pages::FIELD_CATALOGUE, Pages::RECORD, Pages::WHOLE_TREE];

    /** The modeller's menu, which every Taxmod module hangs its pages under (D-1028). */
    public const PARENT = 'taxmod';

    /** D-1146: the filter the manufacturing module books a build's consumption through. */
    public const BOOK_BUILD = 'taxmod_stock_book_build';

    /** D-1146: the pick list reads where the things lie free, outside the order's box. */
    public const PLACES_OF = 'taxmod_stock_places_of';
    /** Stefan 23.12.: blocked lots at the places «places_of» would offer, with their reason — shown, never offered. */
    public const BLOCKED_PLACES_OF = 'taxmod_stock_blocked_places_of';

    /** Stefan 21.11. 15:08 «Mengenfeld schon wieder ohne Einheit»: the unit each material is counted in, for a module's quantity field. */
    public const UNITS_OF = 'taxmod_stock_units_of';

    /** N21 (2.0): `apply_filters('taxmod_stock_piece_unit', 0)` answers the id of the unit «Stück» (D-1298), 0 where none is known. */
    public const PIECE_UNIT = 'taxmod_stock_piece_unit';

    /** D-1146: the ticked lines of a pick list go into the box. */
    public const BOOK_PICK = 'taxmod_stock_book_pick';

    /** D-1528: what a subject's picks brought into a box goes back where it came from; others' goods there stay. */
    public const CANCEL_PICK = 'taxmod_stock_cancel_pick';
    /** Prüftor 04.12. (D-1701): `apply_filters(CANCEL_BUILD, null, ['reference' => order, 'date' => Y-m-d])` → the Stornos of a build's consumption. */
    public const CANCEL_BUILD = 'taxmod_stock_cancel_build';

    /** D-1528 (W6): the places with a function (Wareneingang, Warenausgang), those inside them included. */
    public const PLACES_WITH_FUNCTION = 'taxmod_stock_places_with_function';
    /** D-1613: `apply_filters(FIRST_PLACE_FUNCTION, null, ['places' => [ids]])` → place ⇒ the constant of its first function; without `places` every place that has one. */
    public const FIRST_PLACE_FUNCTION = 'taxmod_stock_first_place_function';

    /** D-1143: the finished things of a build order go into stock. */
    public const BOOK_OUTPUT = 'taxmod_stock_book_output';

    /** D-1143: a new material for a finished board, in a group of the things' tree. */
    public const CREATE_THING = 'taxmod_stock_create_thing';

    /** D-1168: the lots a resend can take its goods from, lot → «Material · Datum · Rest». */
    public const LOSS_LOTS = 'taxmod_stock_loss_lots';

    /** D-1168: the goods sent a second time leave as a loss — a Vorgang «Verbrauch» naming the sale. */
    public const BOOK_LOSS = 'taxmod_stock_book_loss';

    /** D-1168: taking the resend back cancels that loss (D-1036). D-1615: also a scrap from a build. */
    public const CANCEL_LOSS = 'taxmod_stock_cancel_loss';

    /** D-1615: one Umbuchung taken back as a Storno (D-1036), e.g. the replacement a scrap brought into the box. */
    public const CANCEL_TRANSFER = 'taxmod_stock_cancel_transfer';

    /** D-1260: the goods of a sale leave as a Vorgang «Verkauf» naming the sale. */
    public const BOOK_SALE = 'taxmod_stock_book_sale';

    /** D-1260, D-1262: taking a sale back cancels its Vorgang «Verkauf» (D-1036) — by the Vorgang, or every open one of a sale. */
    public const CANCEL_SALE = 'taxmod_stock_cancel_sale';

    /** D-1260: an old sale without stock — «Nacherfassung» in, «Verkauf» out, in one act. */
    public const BOOK_BACKFILL = 'taxmod_stock_book_backfill';

    /** D-1260: material → lot → rest, for the sales module to pick lots from. */
    public const LOTS_OF = 'taxmod_stock_lots_of';

    /** Stefan 20.12.2026: the recordings of sales that still stand (read), and one given real stock (write, one act). */
    public const RECORDED_LOTS   = 'taxmod_stock_recorded_lots';
    public const REBOOK_RECORDED = 'taxmod_stock_rebook_recorded';

    /** D-1038: the modeller's inbox reports «versendet» / «zugestellt» for an order (Modeller ≥ 0.2.78, D-1326). */
    public const ORDER_EVENT = 'taxmod_stock_event';

    /** D-1328 (D9): longer strips to cut from, and the cuts booked, for the manufacturing module. */
    public const CUT_SOURCES = 'taxmod_stock_cut_sources';

    /** Stefan 20.12.: thing → pieces lost per cut, from the material's group field or its Lager record ({@see self::cutLosses()}). */
    public const CUT_LOSSES = 'taxmod_stock_cut_losses';

    /** D-1535 (P1): the one cut plan of all pieces of a strip counted in pins, per place — read only. */
    public const PIN_CUT_PLANS = 'taxmod_stock_pin_cut_plans';

    /** D-1535 (P4): plain strip → its round-contact counterpart — read only. */
    public const ROUND_COUNTERPARTS = 'taxmod_stock_round_counterparts';
    public const BOOK_CUT    = 'taxmod_stock_book_cut';

    /** D-1301: the project boxes with their project, path and pieces, for the manufacturing module. */
    public const PROJECT_BOXES = 'taxmod_stock_project_boxes';

    /** D-1301: reservations for a subject (project, sale, production order) as one call each, for the manufacturing module. */
    public const RESERVE          = 'taxmod_stock_reserve';
    public const RESERVATIONS_OF  = 'taxmod_stock_reservations_of';
    public const RELEASE          = 'taxmod_stock_release';

    /** D-1301: «Box leer räumen» — back to where it came from. */
    public const BOOK_RETURN = 'taxmod_stock_book_return';
    /** Stage 1.2: what BOOK_RETURN would move, read only — each lot with its quantity, where it lies and where it goes. */
    public const RETURN_PLAN = 'taxmod_stock_return_plan';

    /** D-1302: scrap from a build, as «Defekt/Ausschuss». */
    public const BOOK_SCRAP = 'taxmod_stock_book_scrap';
    /** D-1419: the test result of ticked lots, and scrapping them, for the production's step «Test». */
    public const TEST_RESULT = 'taxmod_stock_test_result';
    public const SCRAP_LOTS  = 'taxmod_stock_scrap_lots';
    public const TEST_LOTS   = 'taxmod_stock_test_lots';
    /** B25/N6 (2.0): the test plan, protocols, first article and serial numbers of lots — the production's test report. */
    public const TEST_PROTOCOLS = 'taxmod_stock_test_protocols';
    /** Stefan 30.11.: what an order booked — `apply_filters('taxmod_stock_bookings_of', null, ['reference' => order])`. */
    public const BOOKINGS_OF = 'taxmod_stock_bookings_of';
    /** D-1433: whole lots to a place, with their test result in the same act. */
    public const MOVE_LOTS   = 'taxmod_stock_move_lots';
    /** D-1433 (E): the label button of one lot, the stock page's own (D-1296). */
    public const LOT_LABEL_BUTTON = 'taxmod_stock_lot_label_button';
    /** F49 (Stefan 19.12.): «Neue Projektbox» for a project's page — `['project' => id, 'name' => proposal, 'origin' => url back]`. */
    public const PROJECT_BOX_DIALOG = 'taxmod_stock_project_box_dialog';
    /** Stefan 02.01.2027: the fields of a new project box inside another form (the new order's dialog): (string, array{project, name, prefix, form}). */
    public const NEW_BOX_FIELDS = 'taxmod_stock_new_box_fields';
    /** …its unwritten changes from those fields (ref «ort»), or a WP_Error: (null, array{project, prefix}) → array{changes, print}|WP_Error. */
    public const NEW_BOX_CHANGES = 'taxmod_stock_new_box_changes';
    /** …and the new place's label to the print service as its print button prints it: (null, int place) → array{0: kind, 1: text}. */
    public const PRINT_PLACE_LABEL = 'taxmod_stock_print_place_label';
    /** Action after «Neue Projektbox» created a box: (int $place, int $project, string $context) — the context the opener gave the dialog. */
    public const PROJECT_BOX_CREATED = 'taxmod_stock_project_box_created';

    /**
     * Stage 2.0 item 61 (provisional): `apply_filters('taxmod_stock_place_picker', '', ['name' => …, 'chosen' => id, 'form' => …,
     * 'preferred' => [id, …], 'title' => …])` → the stock's place chooser (tree dialog over every storage place), '' without the stock.
     */
    public const PLACE_PICKER = 'taxmod_stock_place_picker';

    /** Stage 2.0 items 66/68: `apply_filters('taxmod_stock_is_kit', null, $thing)` → true for a kit or set (StockService::kitOf), else false. */
    public const IS_KIT = 'taxmod_stock_is_kit';
    /** D-1425: the prices of what a build takes, and the calculation a finished lot carries. */
    public const BUILD_PRICES   = 'taxmod_stock_build_prices';
    public const COST_BREAKDOWN = 'taxmod_stock_cost_breakdown';
    public const RECALCULATE_COST = 'taxmod_stock_recalculate_cost';
    /** D-1728: the purchase price per piece in euro of lots — `apply_filters('taxmod_stock_lot_prices', null, ['lots' => [id, …]])`. */
    public const LOT_PRICES = 'taxmod_stock_lot_prices';

    /** D-1303: the stages of lots from production, and the place finished boards come in. */
    public const LOT_STAGES        = 'taxmod_stock_lot_stages';
    public const SET_LOT_STAGE     = 'taxmod_stock_set_lot_stage';
    public const PRODUCTION_INBOUND = 'taxmod_stock_production_inbound';
    public const TEST_PLACE        = 'taxmod_stock_test_place';

    /** «Aus Bestand zuweisen»: the materials with free stock below a group, for the Fertigung's chooser. */
    public const THINGS_IN_STOCK = 'taxmod_stock_things_in_stock';
    /** D-1720 (for the sales channels): per thing stock, reserved, the part in sales boxes, free. */
    public const RESERVED_OF = 'taxmod_stock_reserved_of';
    /** Stefan 07.12.: per Bezug and thing what is announced, in a supplier's draft and ordered — the staging's supply. */
    public const SUPPLY_OF = 'taxmod_stock_supply_of';
    /** D-1723: «verkaufsbereit» per thing, computed. */
    public const READY_FOR_SALE = 'taxmod_stock_ready_for_sale';

    /**
     * The oldest modeller this release stands on (U3, W1-07): the gate asks it and the notice names it, so the two cannot drift.
     * A plain string — read before the modeller is loaded, it must name none of its classes (outage of 26.11.2026).
     */
    // Stefan 20.12.: the chooser's «+» and the tree's «anlegen» open the page's «Neues Material» (data-browse-mask, modeller PR #876).
    public const MIN_MODELLER = '1.9.12'; // HeadScan (scan field in the head, Modeller #1032, D-1876). Before 1.9.12: SettingsScreen::TAB_LINES_FILTER and a tab's `process` (Einstellungen › Prozesse, D-1861, Modeller #1022). Before 1.9.2: ModelDoor::targetsOf (stale field roles in one query, Modeller #984). Before 1.9.0: ListPage::reportDialog (error log of a bulk action, Modeller #936). Before: Logistik 1.0: every logistics module needs Modeller 1.0; D-1805: ModelDoor::asScheduledReader since 0.2.442 (#903). Split::layout since 0.2.440 (#898); Screen::title and Screen::list sections since 0.2.438.

    /** D-1794: the modeller that opens a group's preset record for the stock (ModelDoor::presetRecordOf, modeller PR #852). */
    public const PRESET_MODELLER = '0.2.420';
    /** Load time 22.12.: from this modeller on the material names come from ModelDoor::firstValuesOf (kept); before, the full read stays. */
    public const KEPT_NAMES_MODELLER = '0.2.444';

    /** Load time 22.12.: from this modeller on a dialog loads its lazy inside when it opens (modeller PR #912). */
    public const LAZY_LABELS_MODELLER = '0.2.444';

    /** Stefan 30.12.: from this modeller on the tree dialog shows and sends a quantity (RecordPick::BROWSE_QUANTITY, modeller PR #1089). */
    public const BROWSE_QUANTITY_MODELLER = '1.9.29';

    /** Stefan 30.12.: from this modeller on the tree dialog carries a second button «Duplicate and adapt» (data-browse-also, modeller PR #1102, D-1910). */
    public const BROWSE_ALSO_MODELLER = '1.9.33';

    /**
     * Stage 2.0 item B2: from this modeller on ModelDoor::quantitiesOf reads key values in their base unit (modeller PR #993);
     * before, the plausibility rules on key values stay quiet. Released with modeller 1.9.5 (Prüftor 26.12.).
     */
    public const QUANTITIES_MODELLER = '1.9.5';

    /** F62 (Stefan 28.12.2026): from this modeller on a step form marked `data-taxmod-leaves` asks before unsaved changes go (wp-taxonomy-modeler#1021); the Prüftor sets the released version. */
    public const LEAVES_MODELLER = '1.9.10';

    /** D-1861 (Stefan 28.12.2026): from this modeller on a tab names its `process` and takes added lines (SettingsScreen::TAB_LINES_FILTER, wp-taxonomy-modeler#1022) — Einstellungen › Prozesse. */
    public const PROCESS_MODELLER = '1.9.11';

    /** Prüftor 29.12. (#874): from this modeller on a module writes acts confirmed by the person and reads its way back from the changelog (ModelDoor::confirming, ::valueSetInAct, wp-taxonomy-modeler#1041; «value appended» of a list field since the follow-up PR); the Prüftor sets the released version. */
    public const TAKEN_MODELLER = '1.9.13';

    /** Stefan 30.12. (Bedarf «Änderungen»): from this modeller on a module reads the acts of a record and its parts and embeds «Undo» (ModelDoor::actsOf, ChangesScreen::undoButton, wp-taxonomy-modeler#1099, D-1906). */
    public const CHANGES_MODELLER = '1.9.32';

    /** D-1921: from this modeller on ModelDoor::controls takes `$required` and marks a choice the form demands (wp-taxonomy-modeler#1123). */
    public const REQUIRED_CHOICE_MODELLER = '1.9.38';

    /** Stefan 31.12. (tablet): from this modeller on the frame draws start, settings, profile and logout itself (FullScreen::links, IN_FRAME_FILTER); the Prüftor sets the released version. */
    public const FRAME_LINKS_MODELLER = '1.9.39';

    /** Whether the modeller has {@see FRAME_LINKS_MODELLER}: the logistics menu carries the person's links instead of the bar above the page. */
    public static function frameLinks(): bool
    {
        return class_exists(\Taxmod\WordPress\Plugin::class) && version_compare(\Taxmod\WordPress\Plugin::VERSION, self::FRAME_LINKS_MODELLER, '>=');
    }

    /** Whether the modeller has {@see CHANGES_MODELLER}: a record's change list with «Undo» in a module. */
    public static function changesOfRecords(): bool
    {
        return class_exists(\Taxmod\WordPress\Plugin::class) && version_compare(\Taxmod\WordPress\Plugin::VERSION, self::CHANGES_MODELLER, '>=');
    }

    /** D-1927: from this modeller on `OrderReported` carries the purchases a message names (`lines`, wp-taxonomy-modeler#1137); the Prüftor sets the released version. */
    public const REPORTED_LINES_MODELLER = '1.9.43';

    /** Whether the modeller has {@see REPORTED_LINES_MODELLER}: an order report may name only some purchases. */
    public static function hasReportedLines(): bool
    {
        return class_exists(\Taxmod\WordPress\Plugin::class) && version_compare(\Taxmod\WordPress\Plugin::VERSION, self::REPORTED_LINES_MODELLER, '>=');
    }

    /** From this modeller on `EcbRates::quoteWithDayOn()` names the day of the rate used (wp-taxonomy-modeler#1142); the Prüftor sets the released version. */
    public const RATE_DAY_MODELLER = '1.9.44';

    /** Whether the modeller has {@see RATE_DAY_MODELLER}. */
    public static function hasRateDay(): bool
    {
        return class_exists(\Taxmod\WordPress\Plugin::class) && version_compare(\Taxmod\WordPress\Plugin::VERSION, self::RATE_DAY_MODELLER, '>=');
    }

    /** Whether the modeller has {@see TAKEN_MODELLER}: the way back of taken-over numbers from the changelog. */
    public static function takenFromLog(): bool
    {
        return class_exists(\Taxmod\WordPress\Plugin::class) && version_compare(\Taxmod\WordPress\Plugin::VERSION, self::TAKEN_MODELLER, '>=');
    }

    /** ` data-taxmod-leaves` for a step form where the modeller asks on it, else nothing (Einkauf, Wareneingang). */
    public static function leaves(): string
    {
        return class_exists(\Taxmod\WordPress\Plugin::class) && version_compare(\Taxmod\WordPress\Plugin::VERSION, self::LEAVES_MODELLER, '>=') ? ' data-taxmod-leaves' : '';
    }

    /** The modeller's filter for options that say nothing about the model (ShapeSnapshots::QUIET_FILTER). */
    public const QUIET_OPTIONS_FILTER = 'taxmod_quiet_options';

    /** The modeller's filter for options that are state, not settings (SettingsJournal::SKIP_FILTER): kept out of the chronicle. */
    public const JOURNAL_SKIP_FILTER = 'taxmod_settings_journal_skip';

    /** @var list<string> */
    public const QUIET_OPTIONS = [StockService::PLANNED_PLACES, ConsistencyWatch::OPTION, NightOffers::LAST, StockService::BRANCH_MOVE_FAILURES, QuantityConversionAbility::LAST, \TaxmodStock\WordPress\Admin\PurchasePage::REORDER_KEPT];

    public static function boot(): void
    {
        // Checked at runtime rather than with «Requires Plugins»: WordPress matches that header against the folder name, and the
        // modeller lives in a versioned folder on fambach.net, so activation was refused although it was active.
        // The instance waits as well: `new self()` evaluates every constant of this class, MODELLER_STYLED among them, which
        // names the modeller's rules page — fatal while the modeller is not loaded yet (outage of 26.11.2026 in Taxmod Mail).
        add_action('plugins_loaded', static function (): void {
            if (self::modellerIsThere()) {
                (new self())->bootWhenModellerIsThere();
            }
        });
    }

    /** The modeller's answer whether admin-post.php or admin-ajax.php serve this request (D-1187). */
    private static function handlesAdminActions(): bool
    {
        return \Taxmod\WordPress\Plugin::handlesAdminActions();
    }

    /** Whether the modeller this release stands on is loaded; an older or missing one is named rather than failing on a page. */
    private static function modellerIsThere(): bool
    {
        // *The one door into the model and the shared confirm dialog (D-1186) came with the modeller 0.1.175; the Ausbuchen form needs the narrowed choosers of 0.2.64 (D-1298), every form the toolbar of 0.2.67 (D-1308), the view dialog of 0.2.68 and its script of 0.2.69 (D-1309; the 0.2.69 release still says 0.2.68 in its header, so the gate asks 0.2.68); ListPage::grid of 0.2.120 (D-1409); ListPage::number of 0.2.130 (D-1423); ModelDoor::remembering of 0.2.132 (D-1186, G5); DialogNumber at the edge of 0.2.133 (D-1431); number columns, the complete answer and the searched texts of a row of 0.2.146 (D-1462); listBar, iconButton, date, dateCell, money of 0.2.172 (D-1500); an older one is named
        // rather than failing on a page.*
        // Asked by version, not by loading the classes: method_exists() compiled the 43 KB list page on every page view (D-1187).
        // D-1501/D-1504: the fields go through ListPage::field; Tick and Choice came with the modeller 0.2.175. D-1546: the test rules' node chooses under several roots since 0.2.200; D-1558: the one rules page since 0.2.206. D-1585: the rights table, full screen and the taxmod user since 0.2.238. D-1610: the host options of the node page since 0.2.265. D-1644: the one door of the request with its write count (ModelDoor::shared, ::writes) since 0.2.298. R1 (D-1501): every typed number through DecimalText::typed since 0.2.303. R12 (D-1661): every button through ListPage::button/iconButton since 0.2.304. D-1666: the record view (taxmod_record_view) and Screen::record since 0.2.314. D-1675: the Logistik head and the material record page since 0.2.320. D-1695: the similar records before a record is made (filter taxmod_similar_records) since 0.2.327.
        if (! class_exists(\Taxmod\WordPress\Plugin::class, false) || version_compare(\Taxmod\WordPress\Plugin::VERSION, self::MIN_MODELLER, '<')) {
            add_action('admin_notices', static function (): void {
                /* translators: %s: the oldest Taxonomy Modeller version this module runs on */
                echo '<div class="notice notice-error"><p>' . esc_html(sprintf(__('Taxmod Stock needs the active Taxonomy Modeller %s or newer.', 'taxmod-stock'), self::MIN_MODELLER)) . '</p></div>';
            });

            return false;
        }

        return true;
    }

    public function bootWhenModellerIsThere(): void
    {
        // D-1585 step 3: the stock's own right «Wareneingang», derived from purchasing or booking stock.
        \TaxmodStock\WordPress\Admin\StockRights::boot();
        // Stefan 21.12.2026: fambach.net/log opens the logistics; its menu link only for whoever may see it.
        Front\LogisticsAddress::boot();
        add_filter('taxmod_config_tabs', [SettingsTab::class, 'register']);
        // Load time 22.12. (live, goods-in acts): where a receipt is planned to go, the last consistency run, the once-only note of
        // a branch row not moved and the last quantity conversion are process state, never a field of the model; named here they no longer make the modeller's kept snapshots stale (an older modeller asks no filter).
        add_filter(self::QUIET_OPTIONS_FILTER, static fn (mixed $names): array => [...(is_array($names) ? $names : []), ...self::QUIET_OPTIONS]);
        // Load time 22.12. (Slot 4, K7): a goods-in post also wrote the planned places into the chronicle as a setting changed, and
        // a row of that kind leaves the chronicle window unknown — the next page read the large nodes anew all the same.
        add_filter(self::JOURNAL_SKIP_FILTER, static fn (mixed $names): array => [...(is_array($names) ? $names : []), ...self::QUIET_OPTIONS]);
        // D-1741 (Stefan 09.12.2026): the modules' Configuration tabs stand under Logistik › Einstellungen › Module.
        \TaxmodStock\WordPress\Admin\ModuleSettings::boot();
        // Stefan 28.12.2026: Einstellungen › Prozesse — the stock's process tabs and the lines it adds to others (start page).
        \TaxmodStock\WordPress\Admin\ProcessSettings::boot();
        // D-1480: a merged material takes its doubled Lager record to the trash, or the merge is vetoed — applied by the modeller.
        // D-1499: on the modeller's core dispatcher (`taxmod_listen`, D-1498) where it has one; the filter only for an older modeller.
        if (class_exists(\Taxmod\Core\Event\RecordsMerging::class)) {
            add_action('taxmod_listen', static function (\Taxmod\Core\Event\ListenerProvider $listeners): void {
                $listeners->listen(\Taxmod\Core\Event\RecordsMerging::class, static function (\Taxmod\Core\Event\RecordsMerging $merging): void {
                    $mine = (new StockService())->mergeAnswer([], $merging->from, $merging->into);
                    $merging->veto((string) ($mine['veto'] ?? ''));
                    $merging->trash(...array_map('intval', $mine['trash'] ?? []));
                });
            });
        } else {
            add_filter('taxmod_merge_record', static fn (mixed $answer, int $from, int $into): array => (new StockService())->mergeAnswer(is_array($answer) ? $answer : [], $from, $into), 10, 3);
        }
        // D-1701: an undo that would remove a booking is refused — a booking goes back by Storno (D-1036).
        if (defined(\Taxmod\WordPress\Plugin::class . '::UNDO_VETO_FILTER')) {
            add_filter(\Taxmod\WordPress\Plugin::UNDO_VETO_FILTER, static fn (mixed $answer, int $act, array $removed): mixed => is_string($answer) && $answer !== ''
                ? $answer
                : (new StockService())->undoVeto(array_map('intval', $removed)), 10, 3);
        }
        // Stefan 10.12.: a shop's cart read back is one more source of offers (D-1027 E6, D-1711) — shown only.
        add_filter(\TaxmodStock\WordPress\Admin\PurchasePage::OFFERS, static function (mixed $answer, mixed $query = ''): array {
            $answer = is_array($answer) ? $answer : ['list' => [], 'errors' => [], 'notes' => []];
            $answer['list'] = [...(array) ($answer['list'] ?? []), ...(new StockService())->cartOffers((string) $query)];

            return $answer;
        }, 20, 2);
        // D-1209: the stock for a reader over MCP, in the modeller's category (registered by the modeller beforehand).
        add_action('wp_abilities_api_init', static fn () => (new StockAbility())->register());
        // The first step of a goods receipt in one call: which order item a delivery belongs to.
        add_action('wp_abilities_api_init', static fn () => (new FindPositionAbility())->register());
        // D-1558, INF-137: the open proposals of the old ways as one data job, read only.
        add_action('wp_abilities_api_init', static fn () => (new RuleProposalsAbility())->register());
        add_action('wp_abilities_api_init', static fn () => (new CorrectionAbility())->register());
        add_action('wp_abilities_api_init', static fn () => (new TransferAbility())->register());
        add_action('wp_abilities_api_init', static fn () => (new ConsistencyAbility())->register());
        add_action('wp_abilities_api_init', static fn () => (new PlaceStockAbility())->register());
        // Plan 2.0 72/B4: the AI queue's door for the service on Earth.
        add_action('wp_abilities_api_init', static fn () => (new \TaxmodStock\WordPress\Ai\QueueAbility())->register());
        // W1-06: the same check every night and after an update, its last answer kept for the cockpit.
        ConsistencyWatch::boot();
        Notify\HomeAssistant::boot();
        // Abhakliste 79 (2.0): the logistics on the phone's home screen.
        WebApp::boot();
        NightOffers::boot();
        // Stefan 30.12.2026: «Mindestbestand» counts in the bar on every page — counted in the background, kept between.
        add_action(\TaxmodStock\WordPress\Admin\PurchasePage::REORDER_HOOK, [\TaxmodStock\WordPress\Admin\PurchasePage::class, 'refreshReorderCount']);
        // D-1656: «Menge» becomes a unit value, once, over the WP upload.
        add_action('wp_abilities_api_init', static fn () => (new QuantityConversionAbility())->register());
        add_action('wp_abilities_api_init', static fn () => (new SetValueRepairAbility())->register());
        // Stefan 12.12. (Bild «Angekommen» mit Bedarf 68480 ohne Haken): a link to an order in «Wareneingang» (material page,
        // Bestellposition) may name a demand or a supplier's draft — nothing to receive there; it opens in «Einkauf» instead.
        add_action('admin_init', static function (): void {
            $order = absint($_GET['order'] ?? 0);

            if ($order <= 0 || sanitize_key((string) ($_GET['page'] ?? '')) !== Pages::INBOUND || wp_doing_ajax()) {
                return;
            }

            $to = \TaxmodStock\WordPress\Admin\PurchasePage::draftUrl($order);

            if ($to !== null) {
                wp_safe_redirect($to);
                exit;
            }
        });
        // Stefan 28.12.2026 (card «Ja, wie im Bild»): «Einkauf › Bestellt» is gone — one list «Bestellt», the goods in's. An old
        // address of the list goes there; an opened order (`order`) keeps its page under purchasing (quantities, way back).
        add_action('admin_init', static function (): void {
            if (sanitize_key((string) ($_GET['page'] ?? '')) !== Pages::PURCHASE || sanitize_key((string) ($_GET['tab'] ?? '')) !== 'bestellt' || absint($_GET['order'] ?? 0) > 0 || wp_doing_ajax()
                || ! current_user_can(\TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::INBOUND))) {
                return;
            }

            wp_safe_redirect(InboundPage::url(['tab' => InboundStage::Ordered->value]));
            exit;
        });
        // Only where a setting is saved (options.php) or read over REST: naming the options compiled the 100 KB stock service on every page view (D-1187).
        if (($GLOBALS['pagenow'] ?? '') === 'options.php') {
            add_action('admin_init', [$this, 'registerSettings']);
            // D-1440: booking is part of «Angekommen»; the old address of «Einbuchen» goes there, the split form stays.
            add_action('admin_init', static function (): void {
                $tab = sanitize_key((string) ($_GET['tab'] ?? ''));

                if (sanitize_key((string) ($_GET['page'] ?? '')) === Pages::STOCK && in_array($tab, ['', 'wareneingang'], true) && absint($_GET['split'] ?? 0) === 0 && current_user_can(\TaxmodStock\WordPress\Admin\StockRights::INBOUND)) {
                    wp_safe_redirect(InboundPage::url(array_filter(['tab' => InboundStage::Arrived->value, 's' => sanitize_text_field(wp_unslash((string) ($_GET['s'] ?? '')))])));
                    exit;
                }
            });
            // D-1259: the old branch rows move to the groups once, as soon as the modeller can hold them.
            add_action('admin_init', static fn () => current_user_can(\Taxmod\WordPress\Rights::CONFIGURE) ? (new StockService())->moveBranchSettingsToGroups() : null);
        }
        add_action('rest_api_init', [$this, 'registerSettings']);
        // After the modeller (priority 10) has created its menu.
        add_action('admin_menu', [$this, 'registerMenu'], 20);
        // Last, when every module has hung its page under the Taxmod menu, and before admin_head takes the entries out.
        add_action('admin_menu', [ModulePage::class, 'capture'], PHP_INT_MAX);
        if (self::handlesAdminActions()) {
            add_action('admin_post_' . StockPage::ACTION, static fn () => Acts::run(static function (): void {
                // Stefan 01.01.2027 («langes Erstellen blockiert andere»): shops and picture before the lock, never inside it.
                StockPage::prepareNewThing(StockPage::ACTION);
                self::serially(static fn () => (new StockPage())->handle());
            }));
            add_action('admin_post_' . StockPage::POSITIONS, static fn () => Acts::json(static fn () => (new StockPage())->positions()));
            add_action('admin_post_' . StockPage::ASSIGN, static fn () => Acts::json(static fn () => self::serially(static fn () => (new StockPage())->assign(), true)));
            add_action('admin_post_' . StockPage::GROUP_PROPERTIES, static fn () => Acts::run(static fn () => (new StockPage())->saveGroupProperties()));
            add_action('admin_post_' . StockPage::GROUP_PRESET, static fn () => Acts::run(static fn () => (new StockPage())->makeGroupPreset()));
            add_action('admin_post_' . StockPage::MAKER, static fn () => Acts::json(static fn () => (new StockPage())->maker()));
            add_action('admin_post_' . StockPage::SHOP_FILL, static fn () => Acts::json(static fn () => (new StockPage())->shopFill()));
            add_action('admin_post_' . StockPage::THING_SEARCH, static fn () => Acts::json(static fn () => (new StockPage())->thingSearch()));
            add_action('admin_post_' . StockPage::THING_UNIT, static fn () => Acts::json(static fn () => (new StockPage())->thingUnit()));
            add_action('admin_post_' . StockPage::LABEL_RULE, static fn () => Acts::json(static fn () => (new StockPage())->labelRule()));
            add_action('admin_post_' . MaterialPicker::PLACES, static fn () => Acts::json(static fn () => MaterialPicker::placesAnswer()));
            add_action('admin_post_' . StockPage::THING_NODES, static fn () => Acts::json(static fn () => (new StockPage())->thingNodes()));
            add_action('admin_post_' . StockPage::THING_BRANCH, static fn () => Acts::json(static fn () => (new StockPage())->thingBranch()));
            add_action('admin_post_' . StockPage::LOT_SEARCH, static fn () => Acts::json(static fn () => (new StockPage())->lotSearch()));
            add_action('admin_post_' . StockPage::LOT_BRANCH, static fn () => Acts::json(static fn () => (new StockPage())->lotBranch()));
            add_action('admin_post_' . InboundPage::ACTION, static fn () => Acts::run(static fn () => self::serially(static fn () => (new InboundPage())->handle())));
            add_action('admin_post_' . PurchasePage::ACTION, static fn () => Acts::run(static function (): void {
                // Stefan 01.01.2027 («langes Erstellen blockiert andere»): shops and picture before the lock, never inside it.
                StockPage::prepareNewThing(PurchasePage::ACTION);
                self::serially(static fn () => (new PurchasePage())->handle());
            }));
            add_action('admin_post_' . ContactsPage::ACTION, static fn () => Acts::run(static fn () => (new ContactsPage())->handle()));
            // D-1474: Stammdaten › Auswahllisten.
            add_action('admin_post_' . ChoiceListsPage::ACTION, static fn () => Acts::run(static fn () => (new ChoiceListsPage())->handle()));
            add_action('admin_post_' . \TaxmodStock\WordPress\Admin\UnitsPage::ACTION, static fn () => Acts::run(static fn () => (new \TaxmodStock\WordPress\Admin\UnitsPage())->handle()));
            // D-1695: the materials or contacts that look like the one about to be made.
            add_action('admin_post_' . \TaxmodStock\WordPress\Admin\SimilarHint::ACTION, static fn () => Acts::json(static fn () => (new \TaxmodStock\WordPress\Admin\SimilarHint())->answer()));
            // W1-06: Korrektur, Storno and «Jetzt prüfen» from the findings of the check of the bookings.
            add_action('admin_post_' . \TaxmodStock\WordPress\Admin\ConsistencyPage::ACTION, static fn () => Acts::run(static fn () => (new \TaxmodStock\WordPress\Admin\ConsistencyPage())->handle()));
            add_action('admin_post_' . SettingsPage::ACTION, static fn () => Acts::run(static fn () => (new SettingsPage())->handle()));
            add_action('admin_post_' . SettingsPage::USER_ACTION, static fn () => Acts::run(static fn () => (new SettingsPage())->handleUser()));
        }
        // D-1585 step 2: the start pages of the stock's rights, and where a person's own settings stand.
        // ⚠️ *Needs the modeller of D-1585 step 2; against an older one the stock keeps working without these two.*
        if (class_exists(\Taxmod\WordPress\Admin\TaxmodUser::class)) {
            add_filter(\Taxmod\WordPress\Admin\TaxmodUser::START_PAGES_FILTER, static fn (array $pages): array => [...$pages,
                ['right' => \TaxmodStock\WordPress\Admin\StockRights::BOOK, 'page' => Pages::STOCK],
                ['right' => \TaxmodStock\WordPress\Admin\StockRights::PURCHASE, 'page' => Pages::PURCHASE],
                ['right' => \Taxmod\WordPress\Rights::VIEW, 'page' => Pages::COCKPIT],
            ]);
            add_filter(\Taxmod\WordPress\Admin\FullScreen::SETTINGS_URL_FILTER, static fn (string $url): string => $url !== '' ? $url : add_query_arg(['page' => Pages::SETTINGS, 'tab' => SettingsPage::USER_TAB], admin_url('admin.php')));
        }
        // D-1558: the Lager registers the one rules page and says its own rule type.
        RulesSetup::boot();
        // D-1235, D-1238: the print thread asks for one material, lot or place label, as the dialog would build it.
        // D-1574, Prüftor zu Live-Check 15: the Materialgruppen page is a host of the modeller's node page — its acts come back here, also from admin-post.
        // D-1610: the Feldkatalog is a host too.
        // D-1680 L6, his card 03.12.: a link area is an area of the logistics menu (Einkauf, Wareneingang, Bestand, Fertigung,
        // Warenausgang, Stammdaten, Einstellungen), read from the navigation per page, tab and module — Material is a tab of the
        // stock page but stands under Stammdaten. The navigation is built once per request. An older modeller never asks.
        add_filter('taxmod_link_area', static function (mixed $area, string $page = '', string $tab = '', string $module = ''): string {
            static $navigation = null;
            $navigation ??= \TaxmodStock\WordPress\Admin\LogisticsShell::navigation();
            // D-1440: the stock page's receipt forms (split, set) are part of Wareneingang, not of the Bestand.
            $active       = $page === Pages::STOCK && $tab === 'wareneingang'
                ? $navigation->active(Pages::INBOUND, '')
                : $navigation->active($page, $tab, $page === Pages::MODULE ? $module : '');

            return $active === null ? (string) $area : 'taxmod-' . $active['area'];
        }, 10, 4);
        // D-1675 (1): the head of a page names its module «Logistik» — every page of the logistics menu, read from the navigation.
        add_filter('taxmod_page_module', static function (mixed $module, string $page = ''): string {
            $tab = sanitize_key((string) wp_unslash($_GET['tab'] ?? ''));
            $mod = sanitize_key((string) wp_unslash($_GET['module'] ?? ''));

            return \TaxmodStock\WordPress\Admin\LogisticsShell::navigation()->active($page, $tab, $page === Pages::MODULE ? $mod : '') === null
                ? (string) $module : __('Logistics', 'taxmod-stock');
        }, 10, 2);
        add_filter('taxmod_node_screen_hosts', static fn (mixed $hosts): array => [...(is_array($hosts) ? $hosts : []), Pages::MATERIAL_GROUPS, Pages::FIELD_CATALOGUE, Pages::WHOLE_TREE]);
        // D-1610, his words 2026-12-01: the big tree and the data view first for the Feldkatalog, «für Feldkatalog verschieben macht
        // wahrscheinlich keinen Sinn» — no move and no reordering there. Every other host keeps its page until he looks at it.
        // D-1704, Stefan 04.12. on Stammdaten › Materialgruppen: «den Baum … auf der vollen Breite des Bildschirms, und wie bei der Tabelle, wenn du
        // draufklickst, kriegst du dann die Detailansicht» — the big tree there too, every tree act kept.
        add_filter('taxmod_node_screen_options', static fn (mixed $options, string $host = ''): array => match ($host) {
            Pages::FIELD_CATALOGUE => ['acts' => ['add', 'rename', 'duplicate', 'trash', 'hide'], 'big_tree' => true, 'data_tab' => true],
            Pages::MATERIAL_GROUPS => ['big_tree' => true] + (is_array($options) ? $options : []),
            // D-1666 (Design-Crawl 09.12.): the whole tree reads like the Feldkatalog — big tree, data view, no move.
            Pages::WHOLE_TREE      => ['acts' => ['add', 'rename', 'duplicate', 'trash', 'hide'], 'big_tree' => true, 'data_tab' => true],
            default                => is_array($options) ? $options : [],
        }, 10, 2);
        // D-1574 (Prüftor C): on Stammdaten › Materialgruppen the chosen group's materials are a tab — the «Gruppenbestand» list,
        // its addresses those of the node page (the modeller's way back carries tree, node and scope). O2 (Stefan 19.12.): the modeller
        // puts it last and, where it says so (`$lazy`), runs the Closure only when the tab is open — the list took over 5 s on every click.
        add_filter('taxmod_scoped_tabs', static function (mixed $tabs, int $node = 0, int $scope = 0, string $back = '', bool $lazy = false): array {
            $tabs = is_array($tabs) ? $tabs : [];

            try {
                if ($node <= 0 || ! in_array($scope, (new StockService())->materialRoots(), true)) {
                    return $tabs;
                }
            } catch (\TaxmodStock\Core\StockError) {
                return $tabs;
            }

            parse_str((string) parse_url($back, PHP_URL_QUERY), $query);
            $host = ['page' => Pages::MATERIAL_GROUPS, 'taxmod_scoped_tab' => 'materials'] + array_map('strval', array_filter($query, 'is_scalar'));

            $draw = static fn (): string => (new StockPage())->groupMaterials($node, $host);

            return [...$tabs, ['key' => 'materials', 'label' => __('Materials', 'taxmod-stock'), 'html' => $lazy ? $draw : $draw()]];
        }, 10, 5);
        add_filter('taxmod_label_for', static fn (?array $found, string $prefix, int $id, int $template, int $printer): ?array => $found ?? (in_array($prefix, StockPage::LABEL_PREFIXES, true) ? (new StockPage())->labelFor($prefix, $id, $template, $printer) : null), 10, 5);
        // D-1259: what a group of material carries for the stock, inherited down the tree and set in its Lager view.
        add_filter('taxmod_node_properties', static fn (array $properties): array => $properties + [
            StockService::TEST_PROPERTY  => __('Test after receipt', 'taxmod-stock'),
            StockService::PLACE_PROPERTY => ['label' => __('Default storage place', 'taxmod-stock'), 'type' => 'id'],
            StockService::MATERIAL_LABEL_PROPERTY => ['label' => __('Default material label', 'taxmod-stock'), 'type' => 'id'],
            StockService::LOT_LABEL_PROPERTY      => ['label' => __('Default lot label', 'taxmod-stock'), 'type' => 'id'],
        ]);
        // D-1546, D-1548: where material lies, as «Material steht in» says (D-1522) — the roots of a rule's node in other modules.
        add_filter(StockService::MATERIAL_ROOTS, static fn (mixed $roots): array => (new StockService())->materialRoots());
        // N14 (2.0): the shipping he entered per default shop joins what shop modules answer; his numbers win.
        add_filter(StockService::SHOP_SHIPPING_FILTER, static fn (mixed $given): array => (new StockService())->shippingByName($given), 20);
        // Stage 1.4: the manufacturing asks whether a build without a box (place 0) is understood.
        add_filter('taxmod_stock_builds_without_box', '__return_true');
        // Stage 1.4: the manufacturing asks whether a build without a box (place 0) is understood.
        add_filter('taxmod_stock_builds_without_box', '__return_true');
        add_filter(self::BOOK_BUILD, self::booked([self::class, 'bookBuild']), 10, 2);
        add_filter(self::PLACES_OF, [self::class, 'placesOf'], 10, 2);
        add_filter(self::BLOCKED_PLACES_OF, [self::class, 'blockedPlacesOf'], 10, 2);
        add_filter(self::UNITS_OF, [self::class, 'unitsOf'], 10, 2);
        // N21 (2.0): the unit «Stück» for a module writing a unit value of pieces (Fertigung «Menge» of a fitting).
        add_filter(self::PIECE_UNIT, [self::class, 'pieceUnit']);
        // D-1387: the material search as a building block for other modules' dialogs.
        add_filter(MaterialPicker::FILTER, [MaterialPicker::class, 'filter'], 10, 2);
        add_filter(self::BOOK_PICK, self::booked([self::class, 'bookPick']), 10, 2);
        add_filter(self::CANCEL_PICK, self::booked([self::class, 'cancelPick']), 10, 2);
        add_filter(self::CANCEL_BUILD, self::booked([self::class, 'cancelBuild']), 10, 2);
        add_filter(self::PLACES_WITH_FUNCTION, [self::class, 'placesWithFunction'], 10, 2);
        add_filter(self::FIRST_PLACE_FUNCTION, [self::class, 'firstPlaceFunction'], 10, 2);
        add_filter(self::BOOK_OUTPUT, self::booked([self::class, 'bookOutput']), 10, 2);
        add_filter(self::CREATE_THING, self::booked([self::class, 'createThing']), 10, 2);
        add_filter(self::LOSS_LOTS, [self::class, 'lossLots'], 10, 2);
        add_filter(self::BOOK_LOSS, self::booked([self::class, 'bookLoss']), 10, 2);
        add_filter(self::CANCEL_LOSS, self::booked([self::class, 'cancelLoss']), 10, 2);
        add_filter(self::CANCEL_TRANSFER, self::booked([self::class, 'cancelTransfer']), 10, 2);
        add_filter(self::BOOK_SALE, self::booked([self::class, 'bookSale']), 10, 2);
        add_filter(self::CANCEL_SALE, self::booked([self::class, 'cancelSale']), 10, 2);
        add_filter(self::BOOK_BACKFILL, self::booked([self::class, 'bookBackfill']), 10, 2);
        add_filter(self::LOTS_OF, [self::class, 'lotsOf'], 10, 2);
        add_filter(self::RECORDED_LOTS, [self::class, 'recordedLots'], 10, 1);
        add_filter(self::REBOOK_RECORDED, self::booked([self::class, 'rebookRecorded']), 10, 2);
        // D-1499: the inbox's report as a core event where the modeller sends one; the action only for an older modeller.
        if (class_exists(\Taxmod\Core\Event\OrderReported::class)) {
            add_action('taxmod_listen', static function (\Taxmod\Core\Event\ListenerProvider $listeners): void {
                $listeners->listen(\Taxmod\Core\Event\OrderReported::class, static fn (\Taxmod\Core\Event\OrderReported $report) => self::orderEvent($report->orderRecordId, $report->kind, self::hasReportedLines() ? $report->lines : [], $report->date));
            });
        } else {
            add_action(self::ORDER_EVENT, [self::class, 'orderEvent'], 10, 2);
        }
        add_filter(self::CUT_SOURCES, [self::class, 'cutSources'], 10, 2);
        add_filter(self::CUT_LOSSES, [self::class, 'cutLosses'], 10, 2);
        add_filter(self::PIN_CUT_PLANS, [self::class, 'pinCutPlans'], 10, 2);
        add_filter(self::ROUND_COUNTERPARTS, [self::class, 'roundCounterparts'], 10, 2);
        add_filter(self::BOOK_CUT, self::booked([self::class, 'bookCut']), 10, 2);
        add_filter(self::PROJECT_BOXES, [self::class, 'projectBoxes'], 10, 2);
        add_filter(self::RESERVE, self::booked([self::class, 'reserve']), 10, 2);
        add_filter(self::RESERVATIONS_OF, [self::class, 'reservationsOf'], 10, 2);
        add_filter(self::RELEASE, self::booked([self::class, 'release']), 10, 2);
        add_filter(self::BOOK_RETURN, self::booked([self::class, 'bookReturn']), 10, 2);
        add_filter(self::RETURN_PLAN, [self::class, 'returnPlan'], 10, 2);
        add_filter(self::BOOK_SCRAP, self::booked([self::class, 'bookScrap']), 10, 2);
        add_filter(self::TEST_RESULT, self::booked([self::class, 'testResult']), 10, 2);
        add_filter(self::SCRAP_LOTS, self::booked([self::class, 'scrapLots']), 10, 2);
        add_filter(self::TEST_LOTS, [self::class, 'testLots'], 10, 2);
        add_filter(self::TEST_PROTOCOLS, [self::class, 'testProtocols'], 10, 2);
        add_filter(self::BOOKINGS_OF, [self::class, 'bookingsOf'], 10, 2);
        add_filter(self::MOVE_LOTS, self::booked([self::class, 'moveLots']), 10, 2);
        add_filter(self::LOT_LABEL_BUTTON, [self::class, 'lotLabelButton'], 10, 2);
        add_filter(self::PROJECT_BOX_DIALOG, [self::class, 'projectBoxDialog'], 10, 2);
        add_filter(self::NEW_BOX_FIELDS, [self::class, 'newBoxFields'], 10, 2);
        add_filter(self::NEW_BOX_CHANGES, [self::class, 'newBoxChanges'], 10, 2);
        add_filter(self::PRINT_PLACE_LABEL, [self::class, 'printPlaceLabel'], 10, 2);
        add_filter(self::PLACE_PICKER, [self::class, 'placePicker'], 10, 2);
        add_filter(self::IS_KIT, static function (mixed $previous, mixed $thing): bool {
            if (is_bool($previous)) {
                return $previous;
            }

            try {
                return (new StockService())->kitOf(absint($thing)) !== null;
            } catch (StockError) {
                return false;
            }
        }, 10, 2);
        add_filter(self::BUILD_PRICES, [self::class, 'buildPrices'], 10, 2);
        add_filter(self::COST_BREAKDOWN, [self::class, 'costBreakdown'], 10, 2);
        add_filter(self::LOT_PRICES, [self::class, 'lotPrices'], 10, 2);
        add_filter(self::RECALCULATE_COST, self::booked([self::class, 'recalculateCost']), 10, 2);
        add_filter(self::LOT_STAGES, [self::class, 'lotStages'], 10, 2);
        add_filter(self::SET_LOT_STAGE, self::booked([self::class, 'setLotStage']), 10, 2);
        add_filter(self::PRODUCTION_INBOUND, [self::class, 'productionInbound'], 10, 1);
        add_filter(self::TEST_PLACE, [self::class, 'testPlace'], 10, 1);
        add_filter(self::THINGS_IN_STOCK, [self::class, 'thingsInStock'], 10, 2);
        add_filter(self::RESERVED_OF, [self::class, 'reservedOf'], 10, 2);
        add_filter(self::SUPPLY_OF, [self::class, 'supplyOf'], 10, 2);
        add_filter(self::READY_FOR_SALE, [self::class, 'readyForSale'], 10, 2);
        // D-1315 with the modeller's D-1334: the kind of a place with places inside changes only through «Platzart ändern …».
        add_filter('taxmod_claimed_fields', [self::class, 'claimedFields'], 10, 3);
        // D-1147: the rows of the material and purchase lists draw their details when opened.
        // The filter's name stands as text, so an older modeller without it does not stop the module.
        add_filter('taxmod_list_details', static fn (?string $html, string $source, array $args): ?string => match ($source) {
            StockPage::DETAILS_MATERIAL => (new StockPage())->listDetails($html, $source, $args),
            ContactsPage::DETAILS       => (new ContactsPage())->listDetails($html, $source, $args),
            RecordPage::DETAILS         => (new RecordPage())->referrers($args),
            StockPage::DETAILS_LOT_LABEL => (new StockPage())->lotLabelInside($args),
            default                     => $html,
        }, 10, 3);
        // D-1203: the modeller's scanner test page opens a scanned place, box or material here.
        add_filter('taxmod_scan_links', [self::class, 'scanLinks'], 10, 3);
        // Stefan 2026-12-28 «Scan-Modul zentral in den Kopf»: the modeller's head field sends a code or a name to the scan page, which
        // opens the one record it names or lists the hits (it replaces the old scan listener of Plan 2.0 item 80).
        add_filter('taxmod_head_scan_url', static fn (): string => \TaxmodStock\WordPress\Admin\ScanPage::url());
        add_filter('taxmod_head_find', [\TaxmodStock\WordPress\Admin\ScanPage::class, 'found'], 10, 2);
        add_action('admin_init', [\TaxmodStock\WordPress\Admin\ScanPage::class, 'openTheOne']);
        // D-1632: the kinds of stock label are this module's; the modeller's scanner reads only the letters registered here.
        add_filter('taxmod_label_kinds', [self::class, 'labelKinds']);
        // D-1705: the list «Nummernkreise» names the module of each letter and whether a label is printed for it.
        add_filter('taxmod_label_kind_details', static fn (mixed $details): array => (is_array($details) ? $details : [])
            + array_combine(
                array_map(static fn (LabelKind $kind): string => $kind->value, LabelKind::cases()),
                array_map(static fn (LabelKind $kind): array => ['module' => __('Warehouse', 'taxmod-stock'), 'printed' => in_array($kind->value, StockPage::LABEL_PREFIXES, true)], LabelKind::cases())
            ));
        // D-1483: a record this module keeps opens on its page wherever the modeller links to it.
        add_filter('taxmod_record_home', [self::class, 'recordHome'], 10, 4);
        // The modeller's abilities hand an agent the page each record opens on; for this module's records that is its own page.
        add_filter('taxmod_agent_links', [self::class, 'agentLinks'], 10, 2);
        // D-1666, Design-Crawl 09.12.: a node a tile names opens its logistics overview, never the modeller's node page.
        add_filter('taxmod_node_home', [self::class, 'nodeHome'], 10, 3);
        // D-1666, Design-Crawl 09.12.: «Hier neu anlegen» in a record dialog opened the modeller; here a record is made on the Gesamtbaum.
        add_filter('taxmod_record_create_url', static fn (mixed $url, int $node = 0): string => is_string($url) && $url !== '' ? $url : self::wholeTreeUrl($node), 10, 2);
    }

    /** The Gesamtbaum at a node (D-1666); empty while the modeller cannot name the node's branch. */
    private static function wholeTreeUrl(int $node): string
    {
        return method_exists(\Taxmod\WordPress\ModelDoor::class, 'branchOf') && current_user_can(\Taxmod\WordPress\Rights::MODEL)
            ? \TaxmodStock\WordPress\Admin\WholeTreePage::nodeUrl($node)
            : '';
    }

    /** The logistics overview of a node (D-1666): contacts, choice lists, material groups, storage structure, orders; else none. */
    public static function nodeHome(mixed $url, int $node = 0, string $page = ''): string
    {
        if (is_string($url) && $url !== '' || $node <= 0) {
            return is_string($url) ? $url : '';
        }

        $stock = self::reading();
        $door  = \Taxmod\WordPress\ModelDoor::shared();

        try {
            $contacts = $stock->contactRoot();

            if ($contacts > 0 && isset($door->tree($contacts)[$node])) {
                return ContactsPage::url(['tab' => (string) $node]);
            }

            $choices = $stock->choiceRoot();

            if ($choices > 0 && isset($door->tree($choices)[$node])) {
                return ChoiceListsPage::url(['tab' => (string) $node]);
            }

            foreach ($stock->materialRoots() as $root) {
                if (isset($door->tree($root)[$node])) {
                    return add_query_arg(['page' => Pages::MATERIAL_GROUPS, 'taxmod_scope' => $root, 'taxmod_node' => $node], admin_url('admin.php'));
                }
            }

            return match (self::homeOf($node, $stock)) {
                'location', 'lot' => add_query_arg(['page' => Pages::STOCK, 'tab' => 'lagerstruktur'], admin_url('admin.php')),
                'order'           => InboundPage::url(),
                'sale'            => add_query_arg(['page' => Pages::MODULE, 'module' => 'taxmod-verkauf'], admin_url('admin.php')),
                'lager'           => add_query_arg(['page' => Pages::STOCK, 'tab' => 'gruppenbestand'], admin_url('admin.php')),
                default           => self::wholeTreeUrl($node),
            };
        } catch (StockError) {
            return '';
        }
    }

    /** @var array<string, array<int, true>>|null The branches whose records open here, read once per request: key → node ids. */
    private static ?array $homes = null;

    /**
     * D-1483: orders open in logistics, materials and lots at their stock, places and boxes in the storage structure, sales in
     * the sales module. The node the modeller names is tried first; only a node above every branch asks for the record's own.
     *
     * The modeller hands over the record's own node where it has read it (`$own`, else 0), so a list of rows does not ask once per
     * row (CD-7) — measured 2026-11-26: 33 single reads for the parts list of one revision.
     */
    public static function recordHome(?string $url, int $record, int $node, int $own = 0): ?string
    {
        if ($url !== null && $url !== '' || $record <= 0) {
            return $url;
        }

        $stock = self::reading();

        try {
            $key = self::homeOf($node, $stock);

            if ($key === null) {
                $own = $own > 0 ? $own : ($stock->nodesOf([$record])[$record] ?? 0);
                $key = self::homeOf($own, $stock) ?? ($own > 0 && self::onOwnPage() ? 'record' : null);
            }
        } catch (StockError) {
            return $url;
        }

        return match ($key) {
            'order'    => InboundPage::url(['order' => $record]),
            'lot'      => array_values(self::lotLink($record))[0] ?? $url,
            'location' => add_query_arg(['page' => Pages::STOCK, 'tab' => 'lagerstruktur', 'ort' => $record], admin_url('admin.php')),
            'lager'    => StockPage::thingUrl($record, 'bestand'),
            // D-1666 kept: in the modeller a material stays the modeller's; on the module's pages it opens on its material page.
            'thing'    => self::onOwnPage() ? StockPage::thingUrl($record, 'daten') : $url,
            'sale'     => add_query_arg(['page' => Pages::MODULE, 'module' => 'taxmod-verkauf'], admin_url('admin.php')),
            'contact'  => ContactsPage::url(['tab' => (string) ($own > 0 ? $own : $node), 'kontakt' => (string) $record]),
            // D-1666: every other record that exists opens on this module's record page, never on the modeller's.
            'record'   => RecordPage::url($record),
            default    => $url,
        };
    }

    /**
     * The page an agent hands the owner for each record (his rule: material, lot, place, order and order item always in
     * Logistik, never in the modeller): unlike {@see recordHome()}, a material opens on its stock page from anywhere.
     * One read of the order items for the whole list (CD-7); records this module does not keep are left to the next filter.
     *
     * @param mixed $links record → URL other callbacks gave; `mixed`: whatever they handed on
     * @param mixed $nodes record → node of the answer; `mixed`: checked here
     * @return array<int, string>
     */
    public static function agentLinks(mixed $links, mixed $nodes): array
    {
        $links = is_array($links) ? $links : [];

        if (! is_array($nodes) || $nodes === []) {
            return $links;
        }

        try {
            $stock   = self::reading();
            $orderOf = null;
            // An agent asks after records made since the branches were read in this request: read them afresh once per answer.
            self::$homes = null;

            foreach ($nodes as $record => $node) {
                $record = (int) $record;

                if ($record <= 0 || isset($links[$record])) {
                    continue;
                }

                $key = self::homeOf((int) $node, $stock);

                if ($key === 'order' || $key === null) {
                    $orderOf ??= (new InboundService($stock))->orderOfPurchase();

                    if (isset($orderOf[$record])) {
                        $links[$record] = InboundPage::url(['order' => $orderOf[$record]]) . '#taxmod-stock-purchase-' . $record;
                        continue;
                    }
                }

                $key ??= self::materialOf((int) $node, $stock);
                $url   = match ($key) {
                    'thing'    => StockPage::thingUrl($record, 'bestand'),
                    'lot'      => self::lotUrl($record, $stock),
                    'location' => add_query_arg(['page' => Pages::STOCK, 'tab' => 'lagerstruktur', 'ort' => $record], admin_url('admin.php')),
                    'order'    => InboundPage::orderUrl($record, ''),
                    default    => '',
                };

                if ($url !== '') {
                    $links[$record] = $url;
                }
            }
        } catch (StockError) {
            // A stock not set up yet keeps nothing to link; the modeller's own link stands.
        }

        return $links;
    }

    /** Without «Material steht in» and a material root, a node under the target of the Lager's material field holds materials. */
    private static function materialOf(int $node, StockService $stock): ?string
    {
        $s = $stock->structure();

        if ($node <= 0 || $stock->materialRoots() !== [] || ! $s->hasNode('lager') || ! $s->hasField('lager_thing')) {
            return null;
        }

        $target = (int) (\Taxmod\WordPress\ModelDoor::shared()->fields($s->node('lager'))[$s->field('lager_thing')]['target'] ?? 0);

        return $target > 0 && isset(\Taxmod\WordPress\ModelDoor::shared()->tree($target)[$node]) ? 'thing' : null;
    }

    /** A lot on the stock page of its material, scrolled to its row (empty lots shown, since a booked-out lot is still asked about). */
    private static function lotUrl(int $lot, StockService $stock): string
    {
        $s     = $stock->structure();
        $thing = $s->hasField('lot_thing') ? (int) $stock->table('lot')->first($lot, $s->field('lot_thing')) : 0;

        return $thing > 0 ? add_query_arg('leere', '1', StockPage::thingUrl($thing, 'bestand')) . '#taxmod-stock-lot-' . $lot : '';
    }

    /**
     * D-1666: a record no branch here keeps opens on this module's record page only from this module's pages — in the modeller it
     * stays the modeller's. An AJAX request (a lazy section, a dialog) is asked from the page it was sent from.
     */
    private static function onOwnPage(): bool
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';

        if ($page === '' && wp_doing_ajax()) {
            $from = wp_get_referer();
            parse_str((string) wp_parse_url(is_string($from) ? $from : '', PHP_URL_QUERY), $query);
            $page = sanitize_key((string) ($query['page'] ?? ''));
        }

        return in_array($page, self::MODELLER_STYLED, true);
    }

    /** The branch `$node` lies in — the narrower ones first, since lots and places may hang below the materials. */
    private static function homeOf(int $node, StockService $stock): ?string
    {
        if ($node <= 0) {
            return null;
        }

        if (self::$homes === null) {
            $s           = $stock->structure();
            self::$homes = [];

            foreach (['lot', 'location', 'order', 'sale', 'lager'] as $key) {
                self::$homes[$key] = $s->hasNode($key) ? array_fill_keys(array_keys(\Taxmod\WordPress\ModelDoor::shared()->tree($s->node($key))), true) : [];
            }

            // D-1666: the contact branch is the one the structure names (D-1184), not a node found by its name.
            $contacts               = $stock->contactRoot();
            self::$homes['contact'] = $contacts > 0 ? array_fill_keys(array_keys(\Taxmod\WordPress\ModelDoor::shared()->tree($contacts)), true) : [];
            // F43 (Abnahme 18.12.): a material opens on its material page, not on the record page — asked last, the branches above
            // never lie under «Material».
            self::$homes['thing']   = [];

            foreach ($stock->materialRoots() as $branch) {
                self::$homes['thing'] += array_fill_keys(array_keys(\Taxmod\WordPress\ModelDoor::shared()->tree($branch)), true);
            }
        }

        foreach (self::$homes as $key => $nodes) {
            if (isset($nodes[$node])) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Links for a scanned label code (D-1203): O and K open the place in the storage structure, M the material's stock.
     *
     * @param array<string, string> $links label → URL
     * @return array<string, string>
     */
    /**
     * @param array<string, string> $kinds
     * @return array<string, string>
     */
    public static function labelKinds(array $kinds): array
    {
        return $kinds + [
            LabelKind::Place->value    => __('Storage place', 'taxmod-stock'),
            LabelKind::Box->value      => __('Box', 'taxmod-stock'),
            LabelKind::Material->value => __('Material', 'taxmod-stock'),
            LabelKind::Copy->value     => __('Item', 'taxmod-stock'),
            LabelKind::Lot->value      => __('Lot', 'taxmod-stock'),
            LabelKind::Order->value    => __('Goods in', 'taxmod-stock'),
            LabelKind::Purchase->value => __('Order item', 'taxmod-stock'),
            LabelKind::PlaceStock->value => __('Place stock', 'taxmod-stock'),
        ];
    }

    public static function scanLinks(array $links, string $kind, int $record): array
    {
        return $links + match ($kind) {
            'O', 'K' => [__('Open storage place', 'taxmod-stock') => add_query_arg(['page' => Pages::STOCK, 'tab' => 'lagerstruktur', 'ort' => $record], admin_url('admin.php'))],
            'M'      => [__('Open material in stock', 'taxmod-stock') => StockPage::thingUrl($record, 'bestand')],
            // D-1223: a lot label opens the stock of its material, where the lot stands with its places.
            'P'      => self::lotLink($record),
            // Plan 2.0 B9: a place stock label opens its material's stock, as its lot's label does.
            'S'      => self::placeStockLink($record),
            // D-1703: an order opens its own view in the Wareneingang, a purchase that view at its row.
            'W'      => [__('Open goods in', 'taxmod-stock') => InboundPage::orderUrl($record, '')],
            'B'      => self::purchaseLink($record),
            default  => [],
        };
    }

    /** The service the read filters share within one request: a page of the manufacturing module asks several of them. */
    private static ?StockService $reading = null;

    /** The module's write count when {@see $reading} was made. */
    private static int $readAt = -1;

    /** One read of the stock per request for every read filter; any write of the module in between starts it afresh. */
    private static function reading(): StockService
    {
        if (self::$reading === null || self::$readAt !== \Taxmod\WordPress\ModelDoor::writes()) {
            self::$reading = new StockService();
            self::$readAt  = \Taxmod\WordPress\ModelDoor::writes();
        }

        return self::$reading;
    }

    /** A write filter's own service; what the read filters read before it is forgotten. */
    private static function writing(): StockService
    {
        self::$reading = null;

        return new StockService();
    }

    /** @return array<string, string> */
    private static function purchaseLink(int $purchase): array
    {
        try {
            $order = (new InboundService())->orderOfPurchase()[$purchase] ?? null;
        } catch (StockError) {
            // A stock not set up yet has no purchase to open; the scan still shows the record.
            return [];
        }

        return $order === null ? [] : [__('Open order item in goods in', 'taxmod-stock') => InboundPage::url(['order' => $order]) . '#taxmod-stock-purchase-' . $purchase];
    }

    /** @return array<string, string> */
    /** @return array<string, string> Plan 2.0 B9: the links of a place stock row — those of its lot. */
    private static function placeStockLink(int $row): array
    {
        $found = (new StockService())->placeStockRow($row);

        return $found === null ? [] : self::lotLink($found['lot']);
    }

    private static function lotLink(int $lot): array
    {
        $stock = self::reading();
        $s     = $stock->structure();
        $thing = $s->hasField('lot_thing') ? (int) $stock->table('lot')->first($lot, $s->field('lot_thing')) : 0;

        return $thing > 0 ? [__('Open batch in stock', 'taxmod-stock') => StockPage::thingUrl($thing, 'bestand')] : [];
    }

    /**
     * D-1146 for wp_tax_manufacturing (D-1142): `apply_filters('taxmod_stock_book_build', null, $args)` books what a build
     * order takes from its box or gives back. `$args`: reference (the order's record), place (the box; 0 = no box, stage 1.4: only the order's own reservation, where it lies), lines (thing →
     * pieces, more than 0 taken, less than 0 given back), title, date (Y-m-d), optionally position (D-1652: the parts-list
     * position a refill is for, written on each line). Answers the Vorgang's id or a WP_Error.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the booking as the caller sends it; `mixed`: checked here
     */
    public static function bookBuild(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args  = is_array($args) ? $args : [];
        $date  = sanitize_text_field((string) ($args['date'] ?? ''));
        $lines = [];

        foreach (is_array($args['lines'] ?? null) ? $args['lines'] : [] as $thing => $quantity) {
            if (absint($thing) > 0 && is_numeric($quantity)) {
                $lines[absint($thing)] = (float) $quantity;
            }
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return new \WP_Error('taxmod_stock_not_a_date', Messages::of(StockError::notADate($date)));
        }

        try {
            return self::writing()->bookBuild(absint($args['reference'] ?? 0), absint($args['place'] ?? 0), $lines, $date, sanitize_text_field((string) ($args['title'] ?? __('Manufacturing', 'taxmod-stock'))), absint($args['position'] ?? 0));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1328: `apply_filters('taxmod_stock_cut_sources', null, ['things' => [thing => missing pieces], 'except' => box])`
     * answers thing → list of ['thing', 'pins', 'lot', 'place', 'left'], shortest strip first — read only, one call.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     */
    public static function cutSources(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args   = is_array($args) ? $args : [];
        $wanted = [];

        foreach (is_array($args['things'] ?? null) ? $args['things'] : [] as $thing => $pieces) {
            if (absint($thing) > 0 && is_numeric($pieces) && (float) $pieces > 0) {
                $wanted[absint($thing)] = (float) $pieces;
            }
        }

        try {
            return self::reading()->cutSources($wanted, absint($args['except'] ?? 0));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * Stefan 20.12.: `apply_filters('taxmod_stock_cut_losses', null, ['things' => [id, …]])` answers thing → pieces lost per cut
     * — «Verlust je Schnitt» at the material's group, else in its Lager record, else 0 — so the Fertigung reads it the one way
     * the stock does. Read only, one call.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     */
    public static function cutLosses(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args   = is_array($args) ? $args : [];
        $things = array_values(array_unique(array_filter(array_map('absint', is_array($args['things'] ?? null) ? $args['things'] : []))));

        try {
            return $things === [] ? [] : self::reading()->cutLossesOf($things);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1535 (P1): `apply_filters('taxmod_stock_pin_cut_plans', null, ['thing' => id, 'places' => [place, …], 'cuts'
     * => [pins per piece => pieces]])` answers place → ['opened' => whole strips opened, 'strips' => [['pins', 'whole',
     * 'cuts', 'rest', 'scrap'], …]] — read only, places the pieces do not fit are left out.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     */
    public static function pinCutPlans(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args   = is_array($args) ? $args : [];
        $places = array_values(array_filter(array_map('absint', is_array($args['places'] ?? null) ? $args['places'] : [])));
        $cuts   = self::cutsOf(is_array($args['cuts'] ?? null) ? $args['cuts'] : []);

        try {
            return self::reading()->pinCutPlans(absint($args['thing'] ?? 0), $places, $cuts);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1535 (P4): `apply_filters('taxmod_stock_round_counterparts', null, ['things' => [id, …]])` answers plain strip →
     * its round-contact counterpart, only where there is one — read only, one call.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     */
    public static function roundCounterparts(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args   = is_array($args) ? $args : [];
        $things = array_values(array_unique(array_filter(array_map('absint', is_array($args['things'] ?? null) ? $args['things'] : []))));

        try {
            return self::reading()->roundCounterparts($things);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * Pins per piece → pieces, both whole numbers above 0.
     *
     * @param array<mixed> $cuts `mixed`: as the caller sends it
     * @return array<int, int>
     */
    private static function cutsOf(array $cuts): array
    {
        $out = [];

        foreach ($cuts as $pins => $pieces) {
            if (absint($pins) > 0 && is_numeric($pieces) && (int) $pieces > 0) {
                $out[absint($pins)] = (int) $pieces;
            }
        }

        return $out;
    }

    /**
     * D-1301: `apply_filters('taxmod_stock_project_boxes', null, [])` → `[place => ['project' => id, 'label' => path,
     * 'pieces' => n]]`, the pieces counted in the box and every place below it. With `['pieces' => false]` no pieces, and the
     * book is not read.
     */
    public static function projectBoxes(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        try {
            return self::reading()->projectBoxSummary(! (is_array($args) && ($args['pieces'] ?? true) === false));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1301: `apply_filters('taxmod_stock_reserve', null, ['subject' => id, 'rows' => [['thing' => id, 'quantity' => n,
     * 'lot' => id|0, 'place' => id|0, 'position' => bill-of-materials position|0], …], 'deadline' => Y-m-d|'', 'date' => Y-m-d, 'title' => …])` — all rows into the subject's open
     * reservation, in one act. Answers the modeller's answer. D-1582: `'project' => id` names the project the subject is an
     * order of — then a lot in that project's box may be named, and the box's reservation becomes the order's.
     */
    public static function reserve(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::SELL) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::SHIP))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args     = is_array($args) ? $args : [];
        $date     = sanitize_text_field((string) ($args['date'] ?? ''));
        $deadline = sanitize_text_field((string) ($args['deadline'] ?? ''));
        $rows     = [];
        $places   = [];

        foreach (is_array($args['rows'] ?? null) ? $args['rows'] : [] as $row) {
            if (is_array($row) && absint($row['thing'] ?? 0) > 0 && is_numeric($row['quantity'] ?? null) && (float) $row['quantity'] > 0) {
                if (absint($row['place'] ?? 0) > 0) {
                    $places[count($rows)] = absint($row['place']);
                }

                $rows[] = new ReservationRow(absint($row['thing']), (string) (float) $row['quantity'], absint($row['lot'] ?? 0) ?: null, absint($row['position'] ?? 0) ?: null);
            }
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || ($deadline !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline) !== 1)) {
            return new \WP_Error('taxmod_stock_not_a_date', __('Date missing or not a date (YYYY-MM-DD).', 'taxmod-stock'));
        }

        if ($rows === []) {
            return new \WP_Error('taxmod_stock_no_rows', __('No position to reserve.', 'taxmod-stock'));
        }

        try {
            return self::writing()->reserveRows(absint($args['subject'] ?? 0), $deadline, $rows, $date, sanitize_text_field((string) ($args['title'] ?? __('Reservation', 'taxmod-stock'))), $places, absint($args['project'] ?? 0));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1301: `apply_filters('taxmod_stock_reservations_of', null, ['subjects' => [id, …]])` → `[subject => [['deal', 'line',
     * 'thing', 'lot', 'quantity', 'places' => [place => n], 'position' => bill-of-materials position|0], …]]`, the open positions only.
     */
    public static function reservationsOf(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args     = is_array($args) ? $args : [];
        $subjects = array_values(array_unique(array_filter(array_map('absint', is_array($args['subjects'] ?? null) ? $args['subjects'] : []))));

        try {
            return $subjects === [] ? [] : self::reading()->reservationsOf($subjects);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1301: `apply_filters('taxmod_stock_release', null, ['subject' => id, 'lines' => [line, …]|null])` gives the
     * subject's reservation free — whole, or those positions — in one Storno.
     */
    public static function release(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::SELL) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::SHIP))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args  = is_array($args) ? $args : [];
        $lines = is_array($args['lines'] ?? null) ? array_values(array_filter(array_map('absint', $args['lines']))) : null;

        try {
            return self::writing()->releaseReservations(absint($args['subject'] ?? 0), $lines, current_time('Y-m-d H:i:s'), wp_get_current_user()->display_name);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1301: `apply_filters('taxmod_stock_book_return', null, ['box' => place, 'reference' => order, 'date' => Y-m-d,
     * 'title' => …])` moves what lies in the box back to its places, one Umbuchung; answers the Vorgang.
     */
    public static function bookReturn(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];
        $date = sanitize_text_field((string) ($args['date'] ?? current_time('Y-m-d')));

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return new \WP_Error('taxmod_stock_not_a_date', __('Date missing or not a date (YYYY-MM-DD).', 'taxmod-stock'));
        }

        try {
            return self::writing()->bookReturn(absint($args['box'] ?? 0), absint($args['reference'] ?? 0), $date, sanitize_text_field((string) ($args['title'] ?? __('Empty the box', 'taxmod-stock'))));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * Stage 1.2: `apply_filters('taxmod_stock_return_plan', null, ['box' => place, 'reference' => order])` → what
     * {@see self::bookReturn()} would move, nothing booked: list of lot, name, quantity, from, to.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     * @return list<array{lot: int, name: string, quantity: float, from: string, to: string}>|\WP_Error
     */
    public static function returnPlan(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];

        try {
            return (new StockService())->returnPlan(absint($args['box'] ?? 0), absint($args['reference'] ?? 0));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1528: `apply_filters('taxmod_stock_cancel_pick', null, ['box' => place, 'reference' => subject, 'title' => …, 'date' =>
     * Y-m-d])` → the Vorgang's id: what the subject's picks brought into the box and still lies there goes back.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     */
    /**
     * Prüftor 04.12. (D-1701): the Stornos of a build's open consumption, {@see StockService::cancelBuild()}.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     * @return list<int>|\WP_Error
     */
    public static function cancelBuild(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];
        $date = sanitize_text_field((string) ($args['date'] ?? current_time('Y-m-d')));

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return new \WP_Error('taxmod_stock_not_a_date', Messages::of(StockError::notADate($date)));
        }

        try {
            return self::writing()->cancelBuild(absint($args['reference'] ?? 0), $date . current_time(' H:i:s'), wp_get_current_user()->display_name);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    public static function cancelPick(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::SELL) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::SHIP))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];
        $date = sanitize_text_field((string) ($args['date'] ?? current_time('Y-m-d')));

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return new \WP_Error('taxmod_stock_not_a_date', Messages::of(StockError::notADate($date)));
        }

        try {
            return self::writing()->bookUnpick(absint($args['box'] ?? 0), absint($args['reference'] ?? 0), $date, sanitize_text_field((string) ($args['title'] ?? __('Staging back', 'taxmod-stock'))));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1528 (W6): `apply_filters('taxmod_stock_places_with_function', null, ['function' => 'outbound'|'inbound'])` → the place
     * ids with that function, those inside them included; D-1613: those the person's workplace names for it, where it names any.
     * «Test» and «Klärung» are not answered until D-1503 is decided.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     * @return list<int>|\WP_Error
     */
    public static function placesWithFunction(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $key = match (sanitize_key((string) (is_array($args) ? ($args['function'] ?? '') : ''))) {
            'outbound'  => PlaceFunctions::OUTBOUND,
            'inbound'   => PlaceFunctions::INBOUND,
            'workplace' => PlaceFunctions::WORKPLACE,
            default     => null,
        };

        try {
            // N10: the workplaces themselves, not the drawers inside them.
            if ($key === PlaceFunctions::WORKPLACE) {
                $places = self::reading()->placesFor($key);
                $tree   = self::reading()->locationTree();

                return array_values(array_filter($places, static fn (int $place): bool => ! in_array($tree->parentOf($place), $places, true)));
            }

            return $key === null ? [] : self::reading()->placesFor($key);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1613: a place's first function (order of the list «Platzfunktionen», one source: `PlaceFunctions`) — what a workplace
     * row without a function of its own stands for. Read only; nothing is written.
     *
     * @param mixed $previous `mixed`: an answer another callback gave already
     * @param mixed $args     `mixed`: checked here
     * @return array<int, int>|\WP_Error
     */
    public static function firstPlaceFunction(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        // Without `places`: every place that has a function (the workplace form preselects from it).
        $places = is_array($args) && is_array($args['places'] ?? null) ? array_values(array_filter(array_map('absint', $args['places']))) : null;

        try {
            return $places === [] ? [] : self::reading()->firstFunctionOf($places);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1302: `apply_filters('taxmod_stock_book_scrap', null, ['reference' => order, 'place' => box, 'lines' => [thing =>
     * pieces], 'reason' => 'Ausschuss Fertigung[: …]', 'title' => …, 'date' => Y-m-d])` → the Vorgang's id.
     */
    public static function bookScrap(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args  = is_array($args) ? $args : [];
        $date  = sanitize_text_field((string) ($args['date'] ?? ''));
        $lines = [];

        foreach (is_array($args['lines'] ?? null) ? $args['lines'] : [] as $thing => $pieces) {
            if (absint($thing) > 0 && is_numeric($pieces) && (float) $pieces > 0) {
                $lines[absint($thing)] = (float) $pieces;
            }
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return new \WP_Error('taxmod_stock_not_a_date', Messages::of(StockError::notADate($date)));
        }

        try {
            return self::writing()->bookScrap(absint($args['reference'] ?? 0), absint($args['place'] ?? 0), $lines, sanitize_text_field((string) ($args['reason'] ?? __('Manufacturing scrap', 'taxmod-stock'))), $date, sanitize_text_field((string) ($args['title'] ?? __('Scrap', 'taxmod-stock'))));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1303: `apply_filters('taxmod_stock_lot_stages', null, ['lots' => [id, …]])` → `['lots' => [lot => stage value id|0],
     * 'stages' => [key => value id]]`, the configured stages in their order; with `['place' => id]` instead every lot at
     * the place and below it, as `lot => ['stage', 'thing', 'quantity']`.
     */
    public static function lotStages(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];
        $lots = array_values(array_unique(array_filter(array_map('absint', is_array($args['lots'] ?? null) ? $args['lots'] : []))));

        try {
            $stock = self::reading();
            $s     = $stock->structure();

            $keys  = array_values(array_filter(Structure::STAGES, $s->hasValue(...)));

            $place = absint($args['place'] ?? 0);
            $found = $place > 0 ? $stock->lotStagesAt($place) : ($lots === [] ? [] : $stock->lotStages($lots));

            return ['lots' => $found, 'stages' => array_combine($keys, array_map($s->value(...), $keys))];
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /** D-1303: `apply_filters('taxmod_stock_set_lot_stage', null, ['lots' => [id, …], 'stage' => value id])` → the modeller's answer. */
    public static function setLotStage(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];
        $lots = array_values(array_unique(array_filter(array_map('absint', is_array($args['lots'] ?? null) ? $args['lots'] : []))));

        try {
            return self::writing()->setLotStage($lots, absint($args['stage'] ?? 0));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1315: the field «Platzart» of a place with fixed places inside, claimed for the dialog «Platzart ändern …» (D-1334).
     *
     * @param array<int, array{label: string, url: string}> $claims
     * @return array<int, array{label: string, url: string}>
     */
    public static function claimedFields(mixed $claims, int $recordId, int $nodeId): array
    {
        $claims = is_array($claims) ? $claims : [];

        try {
            $stock = self::reading();
            $s     = $stock->structure();

            // Stefan 20.12. (Earth probe): a material's «Extras» are edited on their own tab, not among its data.
            foreach (array_keys($stock->extrasFieldsOf($nodeId)) as $relation) {
                $claims[$relation] = ['label' => __('Edit in «Extras»', 'taxmod-stock'), 'url' => StockPage::thingUrl($recordId, 'extras')];
            }

            if (! $s->hasNode('location') || $nodeId !== $s->node('location') || ! $s->hasField('location_place_type') || $stock->locationTree()->nestedBelow($recordId) === []) {
                return $claims;
            }

            $claims[$s->field('location_place_type')] = ['label' => __('Change place type …', 'taxmod-stock'), 'url' => StockPage::kindChangeUrl($recordId)];
        } catch (StockError) {
            return $claims;
        }

        return $claims;
    }

    /**
     * D-1419: `apply_filters('taxmod_stock_test_result', null, ['lots' => [id, …], 'result' => 'passed'|'failed', 'note' => '…',
     * 'date' => Y-m-d])` → the change number (undo it with `undo_act`, D-1410) or a WP_Error. «passed» sets «funktioniert»,
     * «failed» «defekt»; both free the lot (D-1342). D-1433: «untested» sets «ungetestet» with the note as finding and blocks
     * it again (rework done, back to test).
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the result as the caller sends it; `mixed`: checked here
     */
    public static function testResult(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args   = is_array($args) ? $args : [];
        $date   = sanitize_text_field((string) ($args['date'] ?? ''));
        $result = self::resultOf($args['result'] ?? '');

        if ($result === false) {
            return new \WP_Error('taxmod_stock_no_result', __('The test result must be «passed», «failed» or «untested».', 'taxmod-stock'));
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return new \WP_Error('taxmod_stock_not_a_date', Messages::of(StockError::notADate($date)));
        }

        try {
            $answer = self::writing()->recordTests(array_values(array_map('absint', is_array($args['lots'] ?? null) ? $args['lots'] : [])), $result, sanitize_textarea_field((string) ($args['note'] ?? '')), $date, self::stepsOf($args['steps'] ?? []), absint($args['reference'] ?? 0));

            return (int) ($answer['act'] ?? 0);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1433 (E): `apply_filters('taxmod_stock_lot_label_button', '', ['lot' => id])` → the HTML of the lot's label button
     * (template preselected by group or form, its batch), printed only on a click; '' for no such lot or no right.
     *
     * @param mixed $previous a button another callback drew already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     */
    /** Stefan 02.01.2027: {@see self::NEW_BOX_FIELDS}. */
    public static function newBoxFields(mixed $previous, mixed $args): string
    {
        if (is_string($previous) && $previous !== '') {
            return $previous;
        }

        $args = is_array($args) ? $args : [];

        try {
            return (new StockPage())->newBoxFields(absint($args['project'] ?? 0), (string) ($args['name'] ?? ''), sanitize_key((string) ($args['prefix'] ?? '')), (string) ($args['form'] ?? ''));
        } catch (StockError) {
            return '';
        }
    }

    /** Stefan 02.01.2027: {@see self::NEW_BOX_CHANGES}; read from the posted fields of {@see self::newBoxFields()}. */
    public static function newBoxChanges(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        $args = is_array($args) ? $args : [];

        if (! current_user_can(\TaxmodStock\WordPress\Admin\StockRights::ofKind('ort'))) {
            return new \WP_Error('taxmod_stock_rights', __('You may not set up storage places.', 'taxmod-stock'));
        }

        try {
            return StockPage::newBoxChanges(new StockService(), absint($args['project'] ?? 0), sanitize_key((string) ($args['prefix'] ?? '')));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_new_box', $e->getMessage());
        }
    }

    /** Stefan 02.01.2027: {@see self::PRINT_PLACE_LABEL}. */
    public static function printPlaceLabel(mixed $previous, mixed $place): array
    {
        return is_array($previous) ? $previous : (new StockPage())->printNewPlaceLabel(absint($place));
    }

    /** F49: the dialog «Neue Projektbox» of the stock page, for the production's project page. */
    public static function projectBoxDialog(mixed $previous, mixed $args): string
    {
        if (is_string($previous) && $previous !== '') {
            return $previous;
        }

        $args = is_array($args) ? $args : [];

        try {
            return (new StockPage())->projectBoxDialog(absint($args['project'] ?? 0), (string) ($args['name'] ?? ''), (string) ($args['origin'] ?? ''), (string) ($args['context'] ?? ''));
        } catch (StockError) {
            return '';
        }
    }

    /** Stage 2.0 item 61: see {@see self::PLACE_PICKER}. */
    public static function placePicker(mixed $previous, mixed $args): string
    {
        if (is_string($previous) && $previous !== '') {
            return $previous;
        }

        $args = is_array($args) ? $args : [];

        try {
            $service = new StockService();
            // Without places the caller keeps its own choice — an empty, greyed chooser would only hide it.
            if ($service->places() === []) {
                return '';
            }

            return $service->placeChooser((string) ($args['name'] ?? 'place'), absint($args['chosen'] ?? 0), (string) ($args['form'] ?? ''),
                preferred: array_values(array_map('absint', (array) ($args['preferred'] ?? []))), title: (string) ($args['title'] ?? ''));
        } catch (StockError) {
            return '';
        }
    }

    public static function lotLabelButton(mixed $previous, mixed $args): string
    {
        if (is_string($previous) && $previous !== '') {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return '';
        }

        try {
            return (new StockPage())->lotLabelButton(absint((is_array($args) ? $args : [])['lot'] ?? 0));
        } catch (StockError) {
            return '';
        }
    }

    /** @return TestResult|false|null the result asked for; null is «untested» (D-1433), false none of the three */
    private static function resultOf(mixed $given): TestResult|false|null
    {
        return match (sanitize_key((string) $given)) {
            'passed'   => TestResult::Ok,
            'failed'   => TestResult::Defect,
            'untested' => null,
            default    => false,
        };
    }

    /**
     * D-1433: `apply_filters('taxmod_stock_move_lots', null, ['lots' => [id, …], 'place' => id, 'date' => Y-m-d, 'title' => …,
     * 'reference' => order (optional), 'result' => 'passed'|'untested' (optional), 'note' => …])` → the change number or a
     * WP_Error. Whole lots from wherever they lie to the place (D-1233), the result in the same act — one undo (D-1410).
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the booking as the caller sends it; `mixed`: checked here
     */
    public static function moveLots(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args   = is_array($args) ? $args : [];
        $date   = sanitize_text_field((string) ($args['date'] ?? ''));
        $result = isset($args['result']) ? self::resultOf($args['result']) : false;

        if (isset($args['result']) && ! in_array($result, [TestResult::Ok, null], true)) {
            return new \WP_Error('taxmod_stock_no_result', __('When transferring, the test result may only be «passed» or «untested».', 'taxmod-stock'));
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return new \WP_Error('taxmod_stock_not_a_date', Messages::of(StockError::notADate($date)));
        }

        try {
            $answer = self::writing()->moveLotsTested(
                array_values(array_map('absint', is_array($args['lots'] ?? null) ? $args['lots'] : [])),
                absint($args['place'] ?? 0),
                $date,
                sanitize_text_field((string) ($args['title'] ?? __('Transfer', 'taxmod-stock'))),
                absint($args['reference'] ?? 0),
                $result,
                sanitize_textarea_field((string) ($args['note'] ?? '')),
                self::stepsOf($args['steps'] ?? [])
            );

            return (int) ($answer['act'] ?? 0);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * B25 (2.0): the step results a caller sends — lot → [['instruction', 'kind', 'target', 'tolerance', 'unit', 'firmware',
     * 'ok' => true|false|null, 'value' => number|null, 'version'], …] — as {@see ProtocolStep}s; anything else is dropped.
     *
     * @param mixed $given `mixed`: as the caller sends it, checked here
     * @return array<int, list<\TaxmodStock\Core\ProtocolStep>>
     */
    private static function stepsOf(mixed $given): array
    {
        $out = [];

        foreach (is_array($given) ? $given : [] as $lot => $steps) {
            foreach (is_array($steps) ? $steps : [] as $step) {
                $instruction = is_array($step) ? sanitize_text_field((string) ($step['instruction'] ?? '')) : '';

                if ($instruction === '') {
                    continue;
                }

                $number = static fn (mixed $v): ?float => is_numeric($v) ? (float) $v : null;
                $kind   = sanitize_key((string) ($step['kind'] ?? ''));
                $out[absint($lot)][] = new \TaxmodStock\Core\ProtocolStep(
                    $instruction,
                    in_array($kind, \TaxmodStock\Core\ProtocolStep::KINDS, true) ? $kind : \TaxmodStock\Core\ProtocolStep::CHECK,
                    $number($step['target'] ?? null),
                    $number($step['tolerance'] ?? null),
                    absint($step['unit'] ?? 0),
                    sanitize_text_field((string) ($step['firmware'] ?? '')),
                    is_bool($step['ok'] ?? null) ? $step['ok'] : null,
                    $number($step['value'] ?? null),
                    sanitize_text_field((string) ($step['version'] ?? '')),
                );
            }
        }

        return $out;
    }

    /**
     * B25/N6 (2.0): `apply_filters('taxmod_stock_test_protocols', null, ['lots' => [id, …]])` → ['plan' => lot → test steps of its
     * revision, 'protocols' => lot → [['date', 'result' => passed|failed|partial|maintenance|'', 'note', 'order', 'steps'], …]
     * oldest first, 'first' => [lot, …] the first articles among them, 'serials' => lot → serial number ('' none),
     * 'keeps' => whether the model keeps protocols] or a WP_Error. Read only.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the question as the caller sends it; `mixed`: checked here
     */
    public static function testProtocols(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $lots  = array_values(array_unique(array_filter(array_map('absint', is_array((is_array($args) ? $args : [])['lots'] ?? null) ? $args['lots'] : []))));
        $words = [TestResult::Ok->value => 'passed', TestResult::Defect->value => 'failed', TestResult::Partial->value => 'partial', TestResult::Maintenance->value => 'maintenance'];

        try {
            $stock     = self::reading();
            $protocols = array_map(static fn (array $rows): array => array_map(static fn (array $row): array => ['result' => $row['result'] === null ? '' : $words[$row['result']->value]] + $row, $rows), $stock->protocolsOf($lots));
            $things    = array_values(array_unique(array_filter(array_map(static fn (int $lot): int => $stock->thingOfLot($lot), $lots))));
            $serials   = [];

            foreach ($lots as $lot) {
                $serials[$lot] = $stock->serialOf($lot);
            }

            return [
                'plan'      => $stock->testStepsOf($lots),
                'protocols' => $protocols,
                'first'     => array_values(array_intersect(array_values($stock->firstArticles($things)), $lots)),
                'serials'   => $serials,
                'keeps'     => (new \TaxmodStock\Core\TestProtocol($stock->structure()))->isConfigured(),
            ];
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1419: `apply_filters('taxmod_stock_test_lots', null, ['reference' => order])` → lot => ['thing', 'place', 'quantity',
     * 'state' => untested|passed|failed|scrapped, 'tested_on', 'note'] for the lots the order's receipts brought in, or a WP_Error.
     * D-1433: with ['references' => [order, …]] → order → (lot → the same row), all orders in one read.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the question as the caller sends it; `mixed`: checked here
     */
    /** {@see StockService::bookingsOf()}, read only. */
    public static function bookingsOf(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        try {
            return self::reading()->bookingsOf(absint((is_array($args) ? $args : [])['reference'] ?? 0));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    public static function testLots(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        try {
            $args = is_array($args) ? $args : [];

            // D-1433: the order list asks for all its orders at once.
            if (is_array($args['references'] ?? null)) {
                return self::reading()->testLotsOf(array_values(array_filter(array_map('absint', $args['references']))));
            }

            return self::reading()->testLots(absint($args['reference'] ?? 0));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1425: `apply_filters('taxmod_stock_build_prices', null, ['reference' => order, 'place' => box, 'lines' => [thing => pieces]])`
     * → ['parts' => thing → [['lot', 'quantity', 'unit_price' (euro per piece|null), 'source' => lot|last_purchase|none], …],
     * 'scrap' => thing → pieces this order scrapped] or a WP_Error — read only, the plan `taxmod_stock_book_build` books.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     */
    public static function buildPrices(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args  = is_array($args) ? $args : [];
        $lines = [];

        foreach (is_array($args['lines'] ?? null) ? $args['lines'] : [] as $thing => $quantity) {
            if (absint($thing) > 0 && is_numeric($quantity)) {
                $lines[absint($thing)] = (float) $quantity;
            }
        }

        try {
            return (new InboundService(self::reading()))->buildPrices(absint($args['reference'] ?? 0), absint($args['place'] ?? 0), $lines);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1728, Stefan 07.12.: `apply_filters('taxmod_stock_lot_prices', null, ['lots' => [id, …]])` → lot → euro per piece (the lot's
     * own value, else its purchase's price — as a build is priced, D-1425); lots without a price are left out. Read only.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     * @return array<int, float>|\WP_Error
     */
    public static function lotPrices(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];
        $lots = array_values(array_filter(array_map('absint', is_array($args['lots'] ?? null) ? $args['lots'] : [])));

        try {
            return (new InboundService(self::reading()))->lotPrices($lots);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1425: `apply_filters('taxmod_stock_cost_breakdown', null, ['lots' => [id, …]])` → lot → breakdown|null, or with
     * `['thing' => id]` the newest breakdown of that material|null. A breakdown: parts [{thing, lot, quantity, unit_price|null,
     * source}], parts_total, complete, setup {hours, wage, divisor, amount}, work {minutes|null, wage, amount}, scrap
     * [{thing, quantity}], total — per board in euro — and order, date, deal (the receipt); by lots also outdated (D-1645),
     * and for an incomplete price parts_today: its parts priced with today's values (D-1624, read only).
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     * @return array<int|string, mixed>|null|\WP_Error
     */
    public static function costBreakdown(mixed $previous, mixed $args): array|null|\WP_Error
    {
        if ($previous !== null) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];

        if (isset($args['thing'])) {
            return self::reading()->latestCostBreakdown(absint($args['thing']));
        }

        $lots     = array_values(array_filter(array_map('absint', is_array($args['lots'] ?? null) ? $args['lots'] : [])));
        $found    = self::reading()->costBreakdown($lots);
        // D-1645: a complete price a part would price otherwise today is «veraltet» (D-1627) — «Preis neu berechnen» is offered.
        try {
            $outdated = (new InboundService(self::reading()))->outdatedOf(array_keys(array_filter($found)));
        } catch (StockError $e) {
            // Not markable is not «veraltet»: the price is shown as frozen, the stock's own message stays with the recalculation.
            $outdated = [];
        }

        // D-1624, Stefan 23.12.: an incomplete price also says which parts today's values would price — a value entered since.
        $incomplete = array_keys(array_filter($found, static fn (?array $b): bool => $b !== null && ($b['complete'] ?? true) === false));
        try {
            $today = $incomplete === [] ? [] : (new InboundService(self::reading()))->partsTodayOf($incomplete);
        } catch (StockError $e) {
            $today = [];
        }

        foreach ($found as $lot => $breakdown) {
            if ($breakdown !== null) {
                $found[$lot] = $breakdown + ['outdated' => $outdated[$lot] ?? false] + (isset($today[$lot]) ? ['parts_today' => $today[$lot]] : []);
            }
        }

        return $found;
    }

    /**
     * D-1609, Stefan 01.12. «Preis neu berechnen»: `apply_filters('taxmod_stock_recalculate_cost', null, ['lot' => id])` → the
     * completion's breakdown priced again with today's value per piece of the lots its build took, written into its
     * calculation and the value of its lots in one act — nothing booked — or a WP_Error. D-1624: with `'test_minutes' =>
     * minutes per board` the test time is set (the boards passed), with `'test_minutes' => null` it is cleared (D-1611).
     * Stefan 30.12.2026: `'setup_hours'` (per order) and `'work_minutes'` (per board) set those times anew.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     * @return array<string, mixed>|\WP_Error
     */
    public static function recalculateCost(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];

        try {
            // D-1624: 'test_minutes' per board sets the test time when the boards pass; given as null it clears it (D-1611).
            $test = ! array_key_exists('test_minutes', $args) ? null : ($args['test_minutes'] === null ? TestTime::cleared()
                : (is_numeric($args['test_minutes']) ? TestTime::perBoard((float) $args['test_minutes']) : throw StockError::notAQuantity(is_scalar($args['test_minutes']) ? (string) $args['test_minutes'] : '')));

            // Stefan 30.12.2026: 'setup_hours' (per order) and 'work_minutes' (per board) set the times anew, from the time entries.
            $time = static fn (string $key): ?float => ! isset($args[$key]) ? null : (is_numeric($args[$key]) && (float) $args[$key] >= 0.0 ? (float) $args[$key] : throw StockError::notAQuantity(is_scalar($args[$key]) ? (string) $args[$key] : ''));

            return (new InboundService(self::writing()))->recalculateCost(absint($args['lot'] ?? 0), $test, $time('setup_hours'), $time('work_minutes'));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1419: `apply_filters('taxmod_stock_scrap_lots', null, ['lots' => [id, …], 'reference' => order, 'reason' => '…',
     * 'title' => …, 'date' => Y-m-d])` → the Vorgang «Defekt/Ausschuss»'s id or a WP_Error; the lots leave whole and their
     * test report says «defekt», one act.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the booking as the caller sends it; `mixed`: checked here
     */
    public static function scrapLots(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];
        $date = sanitize_text_field((string) ($args['date'] ?? ''));

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return new \WP_Error('taxmod_stock_not_a_date', Messages::of(StockError::notADate($date)));
        }

        try {
            return self::writing()->scrapLots(
                array_values(array_map('absint', is_array($args['lots'] ?? null) ? $args['lots'] : [])),
                absint($args['reference'] ?? 0),
                sanitize_text_field((string) ($args['reason'] ?? __('Manufacturing scrap', 'taxmod-stock'))),
                $date,
                sanitize_text_field((string) ($args['title'] ?? __('Scrap', 'taxmod-stock')))
            );
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /** D-1342: `apply_filters('taxmod_stock_test_place', null)` → the place «Test» (D-1111 setting) untested boards come in at, 0 while none is set. */
    public static function testPlace(mixed $previous): int
    {
        if (is_int($previous) && $previous > 0) {
            return $previous;
        }

        try {
            $stock = self::reading();
            $place = (int) ($stock->testSettings([])->place ?? 0);

            return $place > 0 && $stock->table('location')->has($place) ? $place : 0;
        } catch (StockError) {
            return 0;
        }
    }

    /** D-1303: `apply_filters('taxmod_stock_production_inbound', null)` → the place finished boards come in, 0 while none is set. */
    public static function productionInbound(mixed $previous): int
    {
        if (is_int($previous) && $previous > 0) {
            return $previous;
        }

        try {
            return self::reading()->productionInbound();
        } catch (StockError) {
            return 0;
        }
    }

    /**
     * D-1328: `apply_filters('taxmod_stock_book_cut', null, ['reference' => order, 'into' => box, 'cuts' => [['from' =>
     * lot, 'thing' => material, 'pieces' => n], …], 'title' => …, 'date' => Y-m-d])` books all cuts in one Vorgang.
     * Answers its id or a WP_Error; with `'pieces' => true` (D-1724) ['deal' => id, 'pieces' => [['thing', 'quantity', 'lot'], …]]
     * per cut. A cut may give single strips for a piece of more rows (2×4 from 1×40, see {@see \TaxmodStock\Core\CutSources}).
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     * @return int|array{deal: int, pieces: list<array{thing: int, quantity: int, lot: int}>}|\WP_Error
     */
    public static function bookCut(mixed $previous, mixed $args): int|array|\WP_Error
    {
        if (is_int($previous) || is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];
        $date = sanitize_text_field((string) ($args['date'] ?? ''));
        $cuts = [];

        foreach (is_array($args['cuts'] ?? null) ? $args['cuts'] : [] as $cut) {
            if (is_array($cut) && absint($cut['from'] ?? 0) > 0 && absint($cut['thing'] ?? 0) > 0 && absint($cut['pieces'] ?? 0) > 0) {
                $cuts[] = ['from' => absint($cut['from']), 'thing' => absint($cut['thing']), 'pieces' => absint($cut['pieces'])];
            }
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return new \WP_Error('taxmod_stock_not_a_date', __('Date missing or not a date (YYYY-MM-DD).', 'taxmod-stock'));
        }

        try {
            $pieces = [];
            $deal   = self::writing()->bookCut(absint($args['reference'] ?? 0), absint($args['into'] ?? 0), $cuts, $date, sanitize_text_field((string) ($args['title'] ?? __('Cut to length', 'taxmod-stock'))), $pieces);

            // D-1724: who asks for the pieces gets, per cut, the material and pieces that came into the box (to reserve them).
            return ! empty($args['pieces']) ? ['deal' => $deal, 'pieces' => array_values($pieces)] : $deal;
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1038: sets the order status the inbox's event names. No capability check: the event is not a request but the
     * modeller's own import, which may run from cron after its checks; it writes nothing but the forward status.
     */
    public static function orderEvent(mixed $order, mixed $event, mixed $lines = [], mixed $date = ''): void
    {
        try {
            // D-1927: a delivery of some purchases only — those get their «Angekommen am», the status follows.
            $purchases = is_array($lines) ? array_values(array_filter(array_map('absint', $lines))) : [];

            if (sanitize_key((string) $event) === 'delivered' && $purchases !== []) {
                $day = preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $date) === 1 ? substr((string) $date, 0, 10) : current_time('Y-m-d');
                (new InboundService(self::writing()))->reportedArrived(absint($order), $purchases, $day);

                return;
            }

            $arrives = sanitize_key((string) $event) === 'delivered' ? (new InboundService(self::writing()))->arrivesNow(absint($order), current_time('Y-m-d')) : [];
            self::writing()->orderEvent(absint($order), sanitize_key((string) $event), $arrives);
        } catch (StockError $refused) {
            // CD-10: not silenced — the import goes on, the refusal is logged for the order.
            error_log(sprintf('taxmod-stock: status of order %d after «%s» not set: %s', absint($order), sanitize_key((string) $event), $refused->getMessage()));
        }
    }

    /**
     * D-1143 for wp_tax_manufacturing: `apply_filters('taxmod_stock_book_output', null, $args)` brings the finished things of
     * a build order into stock. `$args`: reference (the order's record), place (where they go), lines (thing → pieces, less
     * than 0 cancels what this order brought in), title, date (Y-m-d), tested (true: tested in the manufacturing, D-1177),
     * stage (D-1303: a key of the stages, e.g. «stage_from_production», set on the new lots in the same act), cost (D-1425:
     * the calculation per piece; its «total» in euro becomes each new lot's value in the same act).
     * Answers the Vorgang's id or a WP_Error.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the booking as the caller sends it; `mixed`: checked here
     */
    public static function bookOutput(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args  = is_array($args) ? $args : [];
        $date  = sanitize_text_field((string) ($args['date'] ?? ''));
        $lines = [];

        foreach (is_array($args['lines'] ?? null) ? $args['lines'] : [] as $thing => $quantity) {
            if (absint($thing) > 0 && is_numeric($quantity)) {
                $lines[absint($thing)] = (float) $quantity;
            }
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return new \WP_Error('taxmod_stock_not_a_date', Messages::of(StockError::notADate($date)));
        }

        $cost  = is_array($args['cost'] ?? null) ? $args['cost'] : null;
        $total = $cost['total'] ?? null;

        if ($total !== null && (! is_numeric($total) || (float) $total < 0.0)) {
            return new \WP_Error('taxmod_stock_not_a_price', __('The calculation\'s unit price must be a number from 0.', 'taxmod-stock'));
        }

        try {
            // D-1425: the inputs are kept with the receipt where the caller sent them (set-up given); the total alone is the lot's value.
            $calculation = $cost !== null && is_array($cost['setup'] ?? null) ? Calculation::fromCost($cost) : null;

            return self::writing()->bookOutput(absint($args['reference'] ?? 0), absint($args['place'] ?? 0), $lines, $date, sanitize_text_field((string) ($args['title'] ?? __('Manufacturing', 'taxmod-stock'))), ($args['tested'] ?? false) === true, sanitize_key((string) ($args['stage'] ?? '')), $total === null ? null : (float) $total, $calculation);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1143: `apply_filters('taxmod_stock_create_thing', null, ['name' => …, 'group' => node])` creates a material in a
     * group of the things' tree. Answers its record id or a WP_Error.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     name and group as the caller sends them; `mixed`: checked here
     */
    public static function createThing(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];

        try {
            return self::writing()->createThing(sanitize_text_field((string) ($args['name'] ?? '')), absint($args['group'] ?? 0));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * One booking at a time (D-1147): two pickers who both read «1 left» must not both book it.
     *
     * The second waits for the first, then reads the stock again inside its own request and is refused if it is no longer there.
     * The lock lasts one request and is dropped with the connection, so a closed browser holds nothing; it is the modeller's,
     * through its one door (D-1186).
     *
     * @param bool $answers in an ajax answer: a booking in progress is thrown on, for `ListPage::json()` to say (D-1254)
     */
    public static function serially(callable $work, bool $answers = false): void
    {
        try {
            self::locked($work);
        } catch (\Taxmod\Core\Exception\ConcurrentChange $e) {
            $said = self::busyText($e);

            if ($answers) {
                throw new \RuntimeException($said, 409, $e);
            }

            // B10 (Stefan 23.12.: concurrent bookings in 3.0): back to the page, drawn anew with the place stock as it stands now.
            $back = wp_get_referer();

            if ($back !== false && $back !== '') {
                Notice::remember('warning', $said);
                wp_safe_redirect($back);
                exit;
            }

            Acts::deny($said, 409);
        }
    }

    /** B10: who is booking right now, kept while the stock's lock is held — for the refusal of the one waiting. */
    private const RUNNING = 'taxmod_stock_running_booking';

    /**
     * B10 (2.0; concurrent bookings themselves come with 3.0, Stefan 23.12.): a booking that waited in vain says which booking
     * is running — kind, by whom, since when — and that the page shows the place stock as it stands now. A refusal that is no
     * busy lock (A22, a changed record) keeps its own words.
     */
    public static function busyText(\Taxmod\Core\Exception\ConcurrentChange $e): string
    {
        $running = get_transient(self::RUNNING);

        if (! str_contains($e->getMessage(), 'still being written')) {
            return $e->getMessage();
        }

        // Stefan 01.01.2027: past the note's two minutes the modeller's English words stood — said in the page's language.
        if (! is_array($running)) {
            return __('Nothing booked: another booking is still being written. Wait a moment, then book again.', 'taxmod-stock');
        }

        return sprintf(
            /* translators: 1: booking kind, 2: user, 3: time */
            __('Nothing booked: another booking is running («%1$s» by %2$s since %3$s). The page shows the place stock as it stands now — check it, then book again.', 'taxmod-stock'),
            (string) ($running['kind'] ?? '?'),
            (string) ($running['user'] ?? '?'),
            (string) ($running['since'] ?? '?')
        );
    }

    /** B10: what this request books, as its form names it. */
    private static function runningKind(): string
    {
        foreach (['booking', 'act', 'op', 'bulk', 'action'] as $key) {
            $kind = sanitize_key((string) ($_POST[$key] ?? ''));

            if ($kind !== '') {
                return $kind;
            }
        }

        return wp_doing_ajax() ? 'ajax' : (defined('REST_REQUEST') && REST_REQUEST ? 'mcp' : 'booking');
    }

    /** How deep this request is inside the stock's lock: a booking inside a booking does not wait for itself. */
    private static int $lockDepth = 0;

    /**
     * The Verbucher (his word 2026-11-30 19:18 «Buchung … LUW … wenn eins davon schief geht, muss es zurückgerollt werden»): one booking
     * is one unit — it waits for every other booking of the stock, and everything it writes stands whole or not at all, one undo.
     * Every write filter and write ability of the stock runs through here (`scripts/dev/booking-check.php`).
     *
     * ```mermaid
     * flowchart LR
     *   C["filter · ability · page"] --> L["lock «stock» (D-1147)"] --> A["one act (D-1419): write · write …"]
     *   A -->|all ok| K[COMMIT]
     *   A -->|throws or WP_Error| R["ROLLBACK all"]
     * ```
     *
     * @template T
     * @param callable(): T $work
     * @return T|\WP_Error a WP_Error `$work` answered comes back after everything it wrote was rolled back
     */
    public static function booking(callable $work): mixed
    {
        $whole = static function () use ($work): mixed {
            if (! method_exists(\Taxmod\WordPress\ModelDoor::class, 'inAct')) {
                return $work();
            }

            try {
                return \Taxmod\WordPress\ModelDoor::inAct(static function () use ($work): mixed {
                    $answer = $work();

                    // A refusal after a first write must not leave that write standing.
                    if ($answer instanceof \WP_Error) {
                        throw new BookingRefused($answer);
                    }

                    return $answer;
                })['result'];
            } catch (BookingRefused $refused) {
                return $refused->error;
            }
        };

        try {
            return self::locked($whole);
        } catch (\Taxmod\Core\Exception\ConcurrentChange $e) {
            return new \WP_Error('taxmod_stock_busy', self::busyText($e), ['status' => 409]);
        }
    }

    /**
     * A write filter as a booking of the Verbucher.
     *
     * @param callable(mixed, mixed): mixed $filter
     */
    private static function booked(callable $filter): \Closure
    {
        // *An answer another callback gave already is handed on by the filter itself, without waiting for the lock.*
        return static fn (mixed $previous, mixed $args = null): mixed => $previous !== null
            ? $filter($previous, $args)
            : self::once(current_filter(), $args, static fn (): mixed => self::booking(static fn (): mixed => $filter($previous, $args)));
    }

    /**
     * A booking asked for with `request_key` books once (A23): a repeat with the same key — a retry after a broken connection,
     * a second click — gets the first answer from the modeller's key store ({@see \Taxmod\WordPress\ModelDoor::once()}) and
     * books nothing. Without a key, or under a modeller that has no key store yet, it books as before.
     *
     * @param mixed $args the call's arguments; `mixed`: a filter hands in whatever its caller passed
     * @param callable(): mixed $work
     */
    public static function once(string $scope, mixed $args, callable $work): mixed
    {
        $key = is_array($args) && is_string($args['request_key'] ?? null) ? trim($args['request_key']) : '';

        if ($key === '' || ! method_exists(\Taxmod\WordPress\ModelDoor::class, 'once')) {
            return $work();
        }

        return \Taxmod\WordPress\ModelDoor::once($scope, $key, $work);
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private static function locked(callable $work): mixed
    {
        if (self::$lockDepth > 0) {
            return $work();
        }

        ++self::$lockDepth;

        try {
            // D-1692 (booking ≤ 500 ms): what a booking reads of the model before and after its write is asked once — measured
            // 03.12. on Earth, one «Umbuchen» read single nodes 349 times outside any memory. Any write still makes it forget.
            return \Taxmod\WordPress\ModelDoor::serially('stock', static function () use ($work): mixed {
                // B10: named while it runs, for a booking that has to wait for it.
                set_transient(self::RUNNING, ['kind' => self::runningKind(), 'user' => wp_get_current_user()->display_name ?: '#' . get_current_user_id(), 'since' => wp_date('H:i:s')], 2 * MINUTE_IN_SECONDS);

                try {
                    return \Taxmod\WordPress\ModelDoor::remembering($work);
                } finally {
                    delete_transient(self::RUNNING);
                }
            });
        } finally {
            --self::$lockDepth;
        }
    }

    /** N21 (2.0): the id of the unit «Stück» for {@see self::PIECE_UNIT}; `mixed`: an answer another callback gave. */
    public static function pieceUnit(mixed $previous): int
    {
        if (is_int($previous) && $previous > 0) {
            return $previous;
        }

        $s = self::reading()->structure();

        return $s->hasValue('unit_piece') ? $s->value('unit_piece') : 0;
    }



    /**
     * `apply_filters('taxmod_stock_units_of', null, ['things' => [ids]])` answers thing → the word of the unit the Lager counts it
     * in (D-1298: «Stück» where none is set), all in one call — so a module's quantity field says its unit (Stefan 21.11. 15:08).
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the request as the caller sends it; `mixed`: checked here
     * @return array<int, string>|\WP_Error
     */
    public static function unitsOf(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];

        try {
            return self::reading()->unitWords(array_values(array_unique(array_filter(array_map('absint', is_array($args['things'] ?? null) ? $args['things'] : [])))));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1146: `apply_filters('taxmod_stock_places_of', null, ['things' => [ids], 'except' => box, 'within' => project])` answers
     * thing → place → pieces lying free (no reserved area, no lot a reservation names), outside the box and its places; with
     * `within` also the project's own places, as the picker offers them (D-1582).
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the request as the caller sends it; `mixed`: checked here
     * @return array<int, array<int, float>>|\WP_Error
     */
    public static function placesOf(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];

        try {
            return self::reading()->freeStockByPlace(array_values(array_filter(array_map('absint', is_array($args['things'] ?? null) ? $args['things'] : []))), absint($args['except'] ?? 0), absint($args['within'] ?? 0));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * Stefan 23.12. «einer der Posten gesperrt ist, aber … steht da frei»: `apply_filters('taxmod_stock_blocked_places_of', null,
     * ['things' => [ids], 'except' => box, 'within' => project])` → thing → place → `[['lot' => id, 'quantity' => n,
     * 'reason' => 'untested'|'test'|'blocked', 'note'?: reason text], …]`, the blocked lots (D-1342) that `taxmod_stock_places_of` leaves out. Read only.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the request as the caller sends it; `mixed`: checked here
     */
    public static function blockedPlacesOf(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];

        try {
            return self::reading()->blockedStockByPlace(array_values(array_filter(array_map('absint', is_array($args['things'] ?? null) ? $args['things'] : []))), absint($args['except'] ?? 0), absint($args['within'] ?? 0));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * Stefan 07.12.: `apply_filters('taxmod_stock_supply_of', null, ['references' => [id, …]])` → Bezug → thing →
     * `['announced' => n, 'drafted' => n, 'ordered' => n]` in the material's stock unit. Read only, nothing stored.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: the filter's arguments as given
     */
    public static function supplyOf(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args       = is_array($args) ? $args : [];
        $references = array_values(array_filter(array_map('absint', is_array($args['references'] ?? null) ? $args['references'] : [])));

        try {
            return $references === [] ? [] : self::reading()->supplyOf($references);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1720: `apply_filters('taxmod_stock_reserved_of', null, ['things' => [ids]])` → `[thing => ['stock' => n, 'reserved' => n,
     * 'for_sale' => n, 'free' => n]]` — reserved: open reservations and reserved areas, one per piece (D-1582); for_sale: the
     * part of it lying in sales boxes (D-1721) not named by an offer; free: stock − reserved − provided − blocked.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     */
    public static function reservedOf(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args   = is_array($args) ? $args : [];
        $things = array_values(array_filter(array_map('absint', is_array($args['things'] ?? null) ? $args['things'] : [])));

        try {
            return $things === [] ? [] : self::reading()->reservedOf($things);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1723: `apply_filters('taxmod_stock_ready_for_sale', null, [])` → thing → pieces «verkaufsbereit»: in a sales box or
     * reserved for an offer, not blocked by a test, not «defekt». Computed, nothing stored.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: unused
     */
    public static function readyForSale(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        try {
            return self::reading()->readyForSale();
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * `apply_filters('taxmod_stock_things_in_stock', null, ['group' => node] or ['node' => node], 'except' => box)` → thing →
     * free pieces below that node (D-1298 root), outside the box; reserved places and bound lots do not count. D-1539: with
     * `['nodes' => [node, …], 'except' => box]` → node → thing → free pieces, in one read.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     */
    public static function thingsInStock(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];
        $root = absint($args['group'] ?? 0) ?: absint($args['node'] ?? 0);

        try {
            // D-1539 (CD-7): with 'nodes' all at once, node → thing → free pieces.
            if (is_array($args['nodes'] ?? null)) {
                return self::reading()->thingsInStockByNode(array_values(array_filter(array_map('absint', $args['nodes']))), absint($args['except'] ?? 0));
            }

            return $root === 0 ? [] : self::reading()->thingsInStock($root, absint($args['except'] ?? 0));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1146: `apply_filters('taxmod_stock_book_pick', null, ['reference' => order, 'place' => box, 'lines' => [['thing' =>
     * id, 'from' => place, 'qty' => pieces], …], 'title' => …, 'date' => Y-m-d])` moves them into the box as one Umbuchung
     * naming the order; answers the Vorgang's id or a WP_Error.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the booking as the caller sends it; `mixed`: checked here
     */
    /**
     * D-1168: `apply_filters('taxmod_stock_loss_lots', [])` answers lot → «Material · Datum · Rest n», lots with a rest only.
     * With `['things' => [id, …]]` only the lots of those materials, read by id instead of the whole book (Live-Check 50:
     * the whole book took 70–78 MB on eBay's «Versendet»).
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `['things' => list<int>]` or nothing; `mixed`: as the caller sends it, checked here
     * @return array<int, string>
     */
    public static function lossLots(mixed $previous, mixed $args = null): array
    {
        if (is_array($previous) && $previous !== []) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return [];
        }

        $things = is_array($args) && is_array($args['things'] ?? null) ? array_values(array_unique(array_filter(array_map(absint(...), $args['things'])))) : [];

        try {
            return $things === [] ? self::reading()->lotChoices() : self::reading()->scopedToThings($things)->lotChoices();
        } catch (StockError) {
            return [];
        }
    }

    /**
     * D-1168: `apply_filters('taxmod_stock_book_loss', null, ['sale' => id, 'lot' => id, 'quantity' => '1', 'reason' => '…',
     * 'date' => 'Y-m-d', 'title' => '…'])` books the goods sent again as a consumption with the sale as Bezug and the reason
     * as Grund; answers the Vorgang's id or a WP_Error.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the booking as the caller sends it; `mixed`: checked here
     */
    public static function bookLoss(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];
        $date = sanitize_text_field((string) ($args['date'] ?? ''));

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return new \WP_Error('taxmod_stock_not_a_date', Messages::of(StockError::notADate($date)));
        }

        try {
            return self::writing()->bookLoss(
                absint($args['lot'] ?? 0),
                sanitize_text_field((string) ($args['quantity'] ?? '')),
                absint($args['sale'] ?? 0),
                sanitize_text_field((string) ($args['reason'] ?? '')),
                $date,
                sanitize_text_field((string) ($args['title'] ?? __('Loss', 'taxmod-stock')))
            );
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1260: `apply_filters('taxmod_stock_book_sale', null, ['sale' => id, 'lines' => [lot => '2', …], 'date' => 'Y-m-d',
     * 'title' => '…'])` books the goods of a sale as one Vorgang «Verkauf» with the sale as Bezug; answers its id or a
     * WP_Error. `taxmod_stock_cancel_sale` with ['deal' => id] takes it back. D-1720: with `'offer' => id` the sale comes from
     * the offer's quota — the same act takes as much back of the offer's reservation; cancelling the sale (['sale' => id])
     * gives it back.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the booking as the caller sends it; `mixed`: checked here
     */
    public static function bookSale(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::SELL) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::SHIP))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args  = is_array($args) ? $args : [];
        $date  = sanitize_text_field((string) ($args['date'] ?? ''));
        $lines = [];

        foreach (is_array($args['lines'] ?? null) ? $args['lines'] : [] as $lot => $quantity) {
            if (absint($lot) > 0 && is_numeric($quantity) && (float) $quantity > 0) {
                $lines[absint($lot)] = (string) $quantity;
            }
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return new \WP_Error('taxmod_stock_not_a_date', Messages::of(StockError::notADate($date)));
        }

        try {
            return self::writing()->bookSale(absint($args['sale'] ?? 0), $lines, $date, sanitize_text_field((string) ($args['title'] ?? __('Sale', 'taxmod-stock'))), absint($args['offer'] ?? 0));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1262: `apply_filters('taxmod_stock_cancel_sale', null, ['sale' => id, 'who' => name])` cancels every open Vorgang
     * «Verkauf» of the sale in one act and answers how many; with ['deal' => id] it cancels that one Vorgang and answers the
     * Storno's id, as `taxmod_stock_cancel_loss` does.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     */
    public static function cancelSale(mixed $previous, mixed $args): int|\WP_Error
    {
        $args = is_array($args) ? $args : [];

        if (is_int($previous) || $previous instanceof \WP_Error || ! isset($args['sale'])) {
            return self::cancelLoss($previous, $args);
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::SELL) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::SHIP))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        try {
            return self::writing()->cancelSale(absint($args['sale']), current_time('Y-m-d H:i:s'), sanitize_text_field((string) ($args['who'] ?? wp_get_current_user()->display_name)));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * Stefan 20.12.2026: `apply_filters('taxmod_stock_recorded_lots', null)` — the recordings («Nacherfassung») of sales that
     * still stand: list of `{lot, sale, thing, quantity, receipt, out, place}`, or a WP_Error.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     */
    public static function recordedLots(mixed $previous): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        try {
            return self::reading()->recordedLots();
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * Stefan 20.12.2026: `apply_filters('taxmod_stock_rebook_recorded', null, ['lot' => recorded lot, 'to' => real lot])` —
     * the recording back by Storno and the pieces out of the real lot, one act; answers the new goods out or a WP_Error.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the lots as the caller sends them; `mixed`: checked here
     */
    public static function rebookRecorded(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::SELL))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];

        try {
            return self::writing()->rebookRecorded(absint($args['lot'] ?? 0), absint($args['to'] ?? 0), current_time('Y-m-d H:i:s'), wp_get_current_user()->display_name);
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1260: `apply_filters('taxmod_stock_book_backfill', null, ['material' => id, 'quantity' => '1', 'date' => 'Y-m-d' (the
     * day of the sale), 'reference' => sale, 'value' => '12.50' (per piece, optional), 'place' => id (optional), 'title' =>
     * '…'])` brings the goods in as «Nacherfassung» and out as «Verkauf» in one act; answers the new lot or a WP_Error.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     the booking as the caller sends it; `mixed`: checked here
     */
    public static function bookBackfill(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args  = is_array($args) ? $args : [];
        $date  = sanitize_text_field((string) ($args['date'] ?? ''));
        $value = isset($args['value']) && is_numeric($args['value']) ? (string) $args['value'] : null;

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return new \WP_Error('taxmod_stock_not_a_date', Messages::of(StockError::notADate($date)));
        }

        try {
            return self::writing()->bookBackfill(
                absint($args['material'] ?? 0),
                sanitize_text_field((string) ($args['quantity'] ?? '')),
                absint($args['reference'] ?? 0),
                $date,
                $value,
                absint($args['place'] ?? 0),
                sanitize_text_field((string) ($args['title'] ?? __('Sale', 'taxmod-stock')))
            );
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1260: `apply_filters('taxmod_stock_lots_of', null, ['materials' => [ids]])` answers material → lot → rest, only lots
     * with something left, oldest first; read only. Ablauf-Test 23.12.: lots lying only on places reserved for another Bezug
     * come after all others ({@see StockService::lotsWithRestFreeFirst()}), so a sale takes free stock first.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     * @return array<int, array<int, float>>|\WP_Error
     */
    public static function lotsOf(mixed $previous, mixed $args): array|\WP_Error
    {
        if (is_array($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];

        try {
            return self::reading()->lotsWithRestFreeFirst(array_values(array_filter(array_map('absint', is_array($args['materials'] ?? null) ? $args['materials'] : []))));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1168: `apply_filters('taxmod_stock_cancel_loss', null, ['deal' => id, 'who' => name])` cancels a loss booked
     * through `taxmod_stock_book_loss` (D-1036: a Storno, nothing is deleted); answers the Storno's id or a WP_Error.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     */
    public static function cancelLoss(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        // D-1615: whoever may book a build's scrap may take it back.
        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];

        try {
            return self::writing()->cancelLoss(absint($args['deal'] ?? 0), current_time('Y-m-d H:i:s'), sanitize_text_field((string) ($args['who'] ?? wp_get_current_user()->display_name)));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /**
     * D-1615: `apply_filters('taxmod_stock_cancel_transfer', null, ['deal' => id, 'who' => name])` takes one Umbuchung back as
     * a Storno (D-1036) and answers the Storno's id, or a WP_Error — refused when the goods have left the place it brought them to.
     *
     * @param mixed $previous an answer another callback gave already; `mixed`: whatever it handed on
     * @param mixed $args     `mixed`: checked here
     */
    public static function cancelTransfer(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::MANUFACTURE))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args = is_array($args) ? $args : [];

        try {
            return self::writing()->cancelTransferDeal(absint($args['deal'] ?? 0), current_time('Y-m-d H:i:s'), sanitize_text_field((string) ($args['who'] ?? wp_get_current_user()->display_name)));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    public static function bookPick(mixed $previous, mixed $args): int|\WP_Error
    {
        if (is_int($previous) || $previous instanceof \WP_Error) {
            return $previous;
        }

        if (! (current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::SELL) || current_user_can(\TaxmodStock\WordPress\Admin\StockRights::SHIP))) {
            return new \WP_Error('taxmod_stock_forbidden', __('No permission for stock bookings.', 'taxmod-stock'));
        }

        $args  = is_array($args) ? $args : [];
        $date  = sanitize_text_field((string) ($args['date'] ?? ''));
        $lines = [];

        foreach (is_array($args['lines'] ?? null) ? $args['lines'] : [] as $line) {
            if (is_array($line) && absint($line['thing'] ?? 0) > 0 && absint($line['from'] ?? 0) > 0 && is_numeric($line['qty'] ?? null) && (float) $line['qty'] > 0) {
                // D-1398: «pieces» pieces of «piece» pins each, for a strip counted in pins.
                $lines[] = ['thing' => absint($line['thing']), 'from' => absint($line['from']), 'quantity' => (float) $line['qty'], 'pieces' => absint($line['pieces'] ?? 0), 'piece' => absint($line['piece'] ?? 0)]
                    // D-1535 (P1): «cuts» = pins per piece → pieces, all lengths of the material in one plan.
                    + (is_array($line['cuts'] ?? null) && ($cuts = self::cutsOf($line['cuts'])) !== [] ? ['cuts' => $cuts] : []);
            }
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return new \WP_Error('taxmod_stock_not_a_date', Messages::of(StockError::notADate($date)));
        }

        if ($lines === []) {
            return new \WP_Error('taxmod_stock_nothing_to_book', Messages::of(StockError::nothingToBook()));
        }

        try {
            return self::writing()->bookPick(absint($args['reference'] ?? 0), absint($args['place'] ?? 0), $lines, $date, sanitize_text_field((string) ($args['title'] ?? __('Manufacturing', 'taxmod-stock'))));
        } catch (StockError $e) {
            return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
        }
    }

    /** The branches without material and the test settings, settable over REST (/wp/v2/settings) as well as on Logistik › Einstellungen. */
    public function registerSettings(): void
    {
        register_setting('taxmod_stock', StockService::NOT_MATERIAL, [
            'type'              => 'array',
            'default'           => [],
            'sanitize_callback' => static fn ($value): array => array_values(array_filter(array_map('absint', is_array($value) ? $value : []))),
            'show_in_rest'      => ['schema' => ['type' => 'array', 'items' => ['type' => 'integer']]],
        ]);

        // D-1522: «Material steht in»; no default, so «never set» stays apart from «none» and the older list holds until then.
        register_setting('taxmod_stock', StockService::MATERIAL_IN, [
            'type'              => 'array',
            'sanitize_callback' => static fn ($value): array => array_values(array_unique(array_filter(array_map('absint', is_array($value) ? $value : [])))),
            'show_in_rest'      => ['schema' => ['type' => 'array', 'items' => ['type' => 'integer']]],
        ]);

        // D-1440: «Lagerort Wareneingang», like D-1303.
        register_setting('taxmod_stock', StockService::RECEIPT_INBOUND, [
            'type'              => 'integer',
            'default'           => 0,
            'sanitize_callback' => 'absint',
            'show_in_rest'      => true,
        ]);

        // D-1303: «Lagerort Wareneingang Produktion», like D-1111.
        register_setting('taxmod_stock', StockService::PRODUCTION_INBOUND, [
            'type'              => 'integer',
            'default'           => 0,
            'sanitize_callback' => 'absint',
            'show_in_rest'      => true,
        ]);

        // D-1111: «Lagerort für Test» (the tested groups are a group property since D-1259), so the place can be named over REST once it is created.
        register_setting('taxmod_stock', StockService::TESTS, [
            'type'              => 'object',
            'default'           => ['place' => null],
            'sanitize_callback' => static fn ($value): array => ['place' => TestSettings::fromArray(is_array($value) ? $value : [])->place],
            'show_in_rest'      => ['schema' => ['type' => 'object', 'properties' => [
                'place' => ['type' => ['integer', 'null']],
            ]]],
        ]);
    }

    /**
     * D-1053: «Logistik» is the one entry in the Taxmod menu; the pages behind it keep their addresses (bookmarks, links of
     * other modules) but leave the menu, since the stock interface's own navigation reaches them.
     */
    public function registerMenu(): void
    {
        // A page hands back its HTML, or (D-1092) `side` and `main` when it shows a box under the navigation.
        $page = static fn (string $slug, callable $render): \Closure => static function () use ($slug, $render): void {
            // His report 2026-11-16 «platz auswahl zeigt graue seite»: an error no page caught ends as a message on the page,
            // named with where it happened, never as an empty screen (D-1254).
            try {
                // Review 2026-11-17 (E3): the modeller's read memory, as its node page has it (D-814) — the same statement asked twice
                // while one page is drawn is answered once. Any write makes it forget, so nothing reads a stale state. Through the
                // door, not the persistence layer (D-1186, design guard G5).
                $out = \Taxmod\WordPress\ModelDoor::remembering($render);
            } catch (\Throwable $e) {
                error_log('taxmod-stock ' . $slug . ': ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
                $out = \Taxmod\WordPress\Admin\Screen::settings(__('Logistics', 'taxmod-stock'), '', '', '<div class="notice notice-error"><p>' . esc_html(sprintf(
                    /* translators: 1: error text, 2: file and line */
                    __('The page could not be drawn: %1$s (%2$s)', 'taxmod-stock'),
                    $e->getMessage(),
                    basename($e->getFile()) . ':' . $e->getLine()
                )) . '</p></div>', (string) TAXMOD_STOCK_VERSION);
            }

            print is_array($out) ? LogisticsShell::wrap($slug, $out['main'], $out['side']) : LogisticsShell::wrap($slug, $out);
        };

        $hooks = [
            add_submenu_page(self::PARENT, __('Logistics', 'taxmod-stock'), __('Logistics', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::COCKPIT), Pages::COCKPIT, $page(Pages::COCKPIT, static fn (): string => (new CockpitPage())->render())),
            // D-1027: demand, source, order per supplier — he orders at the shop himself.
            add_submenu_page(self::PARENT, __('Purchasing', 'taxmod-stock'), __('Purchasing', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::PURCHASE), Pages::PURCHASE, $page(Pages::PURCHASE, static fn (): string => (new PurchasePage())->render())),
            add_submenu_page(self::PARENT, __('Goods in', 'taxmod-stock'), __('Goods in', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(self::MENU), self::MENU, $page(self::MENU, static fn (): string => (new InboundPage())->render())),
            add_submenu_page(self::PARENT, __('Warehouse', 'taxmod-stock'), __('Warehouse', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::STOCK), Pages::STOCK, $page(Pages::STOCK, static fn (): array => (new StockPage())->parts())),
            // D-1184: Logistik › Kontakte, the model's contact branch.
            add_submenu_page(self::PARENT, __('Contacts', 'taxmod-stock'), __('Contacts', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::CONTACTS), Pages::CONTACTS, $page(Pages::CONTACTS, static fn (): array => (new ContactsPage())->render())),
            // D-1474: Logistik › Stammdaten › Auswahllisten, the model's choice lists.
            add_submenu_page(self::PARENT, __('Choice lists', 'taxmod-stock'), __('Choice lists', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::CHOICES), Pages::CHOICES, $page(Pages::CHOICES, static fn (): string => (new ChoiceListsPage())->render())),
            // D-1771: Logistik › Einstellungen › Einheiten.
            add_submenu_page(self::PARENT, __('Units', 'taxmod-stock'), __('Units', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::UNITS), Pages::UNITS, $page(Pages::UNITS, static fn (): string => (new \TaxmodStock\WordPress\Admin\UnitsPage())->render())),
            // D-1574, Live-Check 15: Logistik › Stammdaten › Materialgruppen, the modeller's node page in this template.
            add_submenu_page(self::PARENT, __('Material groups', 'taxmod-stock'), __('Material groups', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::MATERIAL_GROUPS), Pages::MATERIAL_GROUPS, $page(Pages::MATERIAL_GROUPS, static fn (): string => (new MaterialGroupsPage())->render())),
            add_submenu_page(self::PARENT, __('Whole tree', 'taxmod-stock'), __('Whole tree', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::WHOLE_TREE), Pages::WHOLE_TREE, $page(Pages::WHOLE_TREE, static fn (): string => (new \TaxmodStock\WordPress\Admin\WholeTreePage())->render())),
            // D-1558: the one rules page (the modeller's building block), Einstellungen › Regeln › one item per type.
            add_submenu_page(self::PARENT, __('Rules', 'taxmod-stock'), __('Rules', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::RULES), Pages::RULES, $page(Pages::RULES, static fn (): string => \Taxmod\WordPress\Admin\RulesPage::fromSetup()?->render()
                ?? \Taxmod\WordPress\Admin\Screen::settings(__('Rules', 'taxmod-stock'), '', '', '<div class="notice notice-warning inline"><p>' . esc_html__('No node «Rules» is set up in the model yet.', 'taxmod-stock') . '</p></div>', (string) TAXMOD_STOCK_VERSION))),
            // D-1555: Logistik › Einstellungen › Feldkatalog.
            add_submenu_page(self::PARENT, __('Field catalogue', 'taxmod-stock'), __('Field catalogue', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::FIELD_CATALOGUE), Pages::FIELD_CATALOGUE, $page(Pages::FIELD_CATALOGUE, static fn (): string => (new FieldCataloguePage())->render())),
            // D-1666: Logistik › Datensatz, where the eye opens a record no page here keeps; no menu entry.
            add_submenu_page(self::PARENT, __('Record', 'taxmod-stock'), __('Record', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::RECORD), Pages::RECORD, $page(Pages::RECORD, static fn (): string => (new RecordPage())->render())),
            // D-1085: Logistik › Einstellungen › Grundeinstellungen, inside the navigation.
            add_submenu_page(self::PARENT, __('Basic settings', 'taxmod-stock'), __('Basic settings', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::SETTINGS), Pages::SETTINGS, $page(Pages::SETTINGS, static fn (): string => (new SettingsPage())->render())),
        ];

        // D-1085: a connection module's page inside the navigation; one address for all of them, the module named in the query.
        $moduleHook = add_submenu_page(self::PARENT, __('Logistics', 'taxmod-stock'), __('Logistics', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::MODULE), Pages::MODULE, $page(Pages::MODULE, static fn (): string => (new ModulePage())->render(ModulePage::requested())));
        $hooks[]    = $moduleHook;

        if (is_string($moduleHook) && $moduleHook !== '') {
            add_action('load-' . $moduleHook, [ModulePage::class, 'load'], 20);
        }

        // The old address of the test rules leads to their tab on the one page (D-1558).
        $oldTestRules = add_submenu_page(self::PARENT, __('Test rules', 'taxmod-stock'), __('Test rules', 'taxmod-stock'), \TaxmodStock\WordPress\Admin\StockRights::ofPage(Pages::TEST_RULES), Pages::TEST_RULES, static function (): void {
        });
        add_action('load-' . (string) $oldTestRules, static function (): void {
            wp_safe_redirect(\Taxmod\WordPress\Admin\RulesPage::url((int) RulesSetup::testRulesTab()));
            exit;
        });

        // Notices of other plugins do not show inside the stock interface (design 7.3); its own stand inside the page.
        foreach (array_filter($hooks) as $hook) {
            add_action('load-' . $hook, static function (): void {
                remove_all_actions('admin_notices');
                remove_all_actions('all_admin_notices');
            });
        }

        // Removed only when the menu is drawn: WordPress checks access to a page against the submenu, so removing them here
        // would lock the pages. D-1085: the modules' entries go too — the menu keeps Modeller, Logistik, maintenance, Configuration.
        add_action('admin_head', static function (): void {
            foreach ([self::MENU, Pages::STOCK, Pages::PURCHASE, Pages::SETTINGS, Pages::CONTACTS, Pages::CHOICES, Pages::UNITS, Pages::MATERIAL_GROUPS, Pages::WHOLE_TREE, Pages::RULES, Pages::TEST_RULES, Pages::MODULE, Pages::RECORD, ...ModulePage::menuEntries()] as $hidden) {
                remove_submenu_page(self::PARENT, $hidden);
            }
        });

        // The modeller's forms (record editor, choosers, dialogs) on a logistics page need its stylesheet in the head: enqueued late,
        // from inside the filter, it came too late, and a chosen project showed its hidden search field beside it (2026-11-03).
        add_action('admin_enqueue_scripts', static function (): void {
            if (in_array(sanitize_key((string) ($_GET['page'] ?? '')), self::MODELLER_STYLED, true)) {
                do_action('taxmod_enqueue_admin_style');
            }
        });

        // Stefan 31.12. (tablet): on the pages drawn in the logistics frame the menu carries the person's links (LogisticsShell::menu),
        // so the modeller's bar above the page stays away. The frame's pages are the ones the modeller styles.
        if (self::frameLinks()) {
            add_filter('taxmod_fullscreen_links_in_frame', static fn (bool $inFrame): bool => $inFrame || in_array(sanitize_key((string) ($_GET['page'] ?? '')), self::MODELLER_STYLED, true));
        }

        // G3 (Stefan 21.12.): the logistics frame's look as a stylesheet in the head, not an inline style tag in the page.
        add_action('admin_enqueue_scripts', static function (): void {
            if (str_starts_with(sanitize_key((string) ($_GET['page'] ?? '')), 'taxmod')) {
                wp_enqueue_style('taxmod-stock-shell', plugins_url('assets/logistics-shell.css', dirname(__DIR__, 2) . '/wp_tax_stock.php'), [], (string) TAXMOD_STOCK_VERSION);
                // Stefan 31.12. (tablet): the menu folds away; in the head, so a folded menu is folded before the page shows.
                wp_enqueue_script('taxmod-stock-shell-menu', plugins_url('assets/shell-menu.js', dirname(__DIR__, 2) . '/wp_tax_stock.php'), [], (string) TAXMOD_STOCK_VERSION, false);

            }
        });

        // D-1069: the material page inside a goods receipt dialog shows only itself — no admin menu, bar or logistics navigation.
        add_action('admin_enqueue_scripts', static function (): void {
            if (! in_array(sanitize_key((string) ($_GET['page'] ?? '')), [Pages::STOCK, 'taxmod'], true)) {
                return;
            }

            wp_register_script('taxmod-stock-frame', false, [], (string) TAXMOD_STOCK_VERSION, false);
            wp_enqueue_script('taxmod-stock-frame');
            wp_add_inline_script('taxmod-stock-frame', 'if(window.self!==window.top){document.documentElement.classList.add("taxmod-in-frame");}');
            wp_register_style('taxmod-stock-frame', false, [], (string) TAXMOD_STOCK_VERSION);
            wp_enqueue_style('taxmod-stock-frame');
            wp_add_inline_style('taxmod-stock-frame', 'html.taxmod-in-frame #adminmenumain,html.taxmod-in-frame #wpadminbar,html.taxmod-in-frame #wpfooter,html.taxmod-in-frame .taxmod-shell-nav,html.taxmod-in-frame h1.wp-heading-inline,html.taxmod-in-frame .taxmod-version{display:none!important}html.taxmod-in-frame .taxmod-shell{display:block}'
                . 'html.taxmod-in-frame.wp-toolbar{padding-top:0}html.taxmod-in-frame #wpcontent{margin-left:0}');
        });

        // On a page behind «Logistik» the menu still marks «Logistik».
        add_filter('submenu_file', static fn (?string $file): ?string => in_array(sanitize_key((string) ($_GET['page'] ?? '')), [self::MENU, Pages::STOCK, Pages::PURCHASE, Pages::SETTINGS, Pages::MODULE], true) ? Pages::COCKPIT : $file);
    }
}
