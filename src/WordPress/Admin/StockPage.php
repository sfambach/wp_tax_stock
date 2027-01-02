<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\Core\Renderer\DecimalText;
use Taxmod\Core\Listing\ListColumn;
use Taxmod\Core\Listing\ListView;
use Taxmod\Core\Listing\Wildcard;
use TaxmodStock\Core\LabelKind;
use Taxmod\Core\Renderer\DialogMarkup;
use Taxmod\Core\Tile\Tile;
use Taxmod\Core\Tile\TileTone;
use Taxmod\WordPress\Draw\SelectMarkup;
use TaxmodStock\Core\StockQuery;
use TaxmodStock\Core\SetFold;
use Taxmod\Core\Renderer\GridMarkup;
use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\Tiles;
use Taxmod\WordPress\Printing\PrintService;
use TaxmodStock\Core\FitLevel;
use TaxmodStock\Core\GroupStock;
use TaxmodStock\Core\TakeOver;
use TaxmodStock\Core\InventoryRow;
use TaxmodStock\Core\LagerInput;
use TaxmodStock\Core\Pack;
use TaxmodStock\Core\QuantityParts;
use TaxmodStock\Core\SourceRow;
use TaxmodStock\Core\NewThing;
use TaxmodStock\Core\LocationStock;
use TaxmodStock\Core\LocationTree;
use TaxmodStock\Core\ReceiptChoice;
use TaxmodStock\Core\SetReceipt;
use TaxmodStock\Core\SplitRow;
use TaxmodStock\Core\SourcePack;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\StockList;
use TaxmodStock\Core\SearchFirst;
use TaxmodStock\Core\Purpose;
use TaxmodStock\Core\FollowUpBookings;
use TaxmodStock\Core\Storno;
use TaxmodStock\Core\Table;
use TaxmodStock\Core\Ledger;
use TaxmodStock\Core\Things;
use TaxmodStock\WordPress\StockService;

/**
 * The page «Lager» under the Taxonomy Modeller: goods receipt, materials, stock count, consumption (stage 1, D-958 F7).
 *
 * D-995: the thing in the tree is the material. D-997: «Material» lists the things the stock knows; a click opens the
 * whole thing — its head fixed, the views as tabs below (Technische Daten, Einkauf, Lager, Bestand, Verkauf).
 *
 * Drawn with the modeller's shared list page (D-989): heading, tabs with counts, search, filters, bulk bar with
 * «Expand all», sortable columns, the row's buttons on the right, its details in a row below.
 * «Wareneingang» comes first, as the daily task.
 *
 * Every form posts to one handler, which works in the order of CD-5 and books in one write (all or nothing).
 */
final class StockPage
{
    /** D-1223: the layout field that prints a lot's batch number. */
    public const CHARGE_FIELD = 'Charge';
    /** Plan 1.1 item 3 (2.0): the sorts of a set or kit for its label, «2× Drehgeber · 2× Knopf»; a layout shows it by this field name. */
    public const SET_CONTENT_FIELD = 'Set-Inhalt';

    /** D-1567: the Bezug choice that names a Bestandsposten. */
    private const PURPOSE_LOT = 'bestand';

    /** The actions column of the material list: four icon squares (Lager 0.64.201). */
    private const MATERIAL_ACTIONS = '10.5em';

    /** Whether this page drew the lot-mode words already ({@see self::lotWords()}). */
    private bool $lotWordsDrawn = false;

    /** @var array<string, string> D-1574: the query of the page this list is drawn on, when not this one ({@see groupMaterials()}) */
    private array $host = [];

    /** The codes «print-label» may ask this page for (D-1235, D-1238): material, lot, place, box. */
    public const LABEL_PREFIXES = [LabelKind::Material->value, LabelKind::Lot->value, LabelKind::Place->value, LabelKind::Box->value];

    public const PAGE       = Pages::STOCK;
    public const ACTION     = 'taxmod_stock_book';
    public const POSITIONS  = 'taxmod_stock_positions';

    /** D-1256: the manufacturer control of the group chosen in a «Neues Material» dialog. */
    public const MAKER      = 'taxmod_stock_maker';
    /** Stefan 01.01.2027: ajax — what the chosen shop says about a number, for the mask «Neues Material». */
    public const SHOP_FILL  = 'taxmod_stock_shop_fill';

    /** INF-116: the choice of material saved from an order not yet arrived, answered without a reload. */
    public const ASSIGN     = 'taxmod_stock_assign';

    /** D-1259: a group's properties, set in its Lager view. */
    public const GROUP_PROPERTIES = 'taxmod_stock_group_properties';

    /** D-1794: admin-post action — make the group's preset record, then open it on the group page. */
    public const GROUP_PRESET = 'taxmod_stock_group_preset';
    /** The notice after a booking; the goods receipt cockpit shows it too, when the booking came from there. */
    public const NOTICE     = 'taxmod_stock_notice';
    /** Stefan 02.01.2027: the tick «Etikett drucken» of «Neuer Lagerort» / «Neue Projektbox», ticked by default. */
    private const PLACE_PRINT = 'print_place_label';
    /** Earth r80/r83: posted by a row's «Ausbuchen» dialog — refused, it goes back to the dialog's page, not to «Verbrauch buchen». */
    private const IN_DIALOG = 'in_dialog';
    private const LAST_LIST = 'taxmod_stock_last_list_';

    /** Load time 22.12.: the lot's print dialog drawn when it opens ({@see self::lotLabelInside()}). */
    public const DETAILS_LOT_LABEL = 'stock_lot_label';

    public const LAZY_LABELS = 'taxmod_stock_lazy_labels';

    /** D-1597: the lots the last «Zerlegen» brought in, per user, until the next Bestand page offers their labels. */
    private const SPLIT_LOTS = 'taxmod_stock_split_lots_';
    /** D-1574: the hosted list's way back, posted with its bulk form. */
    private const HOST_RETURN = 'host_return';

    /** Stefan 30.12.: a goods-in row drawn on the order item's own page goes back there ({@see self::receiptTable()}). */
    private const PURCHASE_RETURN = 'purchase_return';

    /** D-1579: the query key that opens «Aus <Elterngruppe> übernehmen» on the tab «Materialien». */
    private const TAKE_OVER = 'uebernehmen';
    /** The address word of a search begun on the page «Bestand» ({@see self::asksStock()}). */
    public const ASKS_STOCK = 'bestand';

    /** The pages of the area «Bestand» besides the material list asked from there. */
    private const STOCK_AREA_TABS = ['gruppenbestand', 'abfrage', 'verbrauch', 'reservierungen', 'platzbestand'];
    /** The address word of «Auch leere Posten zeigen» in a material's «Bestand» — without it, empty lots stay out. */
    private const SHOWS_EMPTY = 'leere';

    /** A22 (D-1148): the versions the tab «Lager» read, sent back with its save. */
    private const VERSIONS = 'taxmod_record_versions';

    /** A22: the key of the input a conflict kept, in the address and in «Meine Eingabe trotzdem speichern». */
    private const CONFLICT = 'taxmod_stock_conflict';

    /** The fields of the tab «Lager» a conflict keeps for an hour. */
    private const LAGER_FIELDS = ['locations', 'location', 'minimum', 'single', 'use', 'unit', 'prefix'];
    private const LOT_FILTER_FORM = 'taxmod-stock-lot-filter';
    /** D-1438: the Umbuchung held back by the question «Platz leer?», per user, until the page draws it. */
    private const EMPTY_QUESTION = 'taxmod_stock_empty_question_';
    /** Umbuchung #140497: the Umbuchung held back by the question «Weitere Posten am Platz?», per user. */
    private const OTHERS_QUESTION = 'taxmod_stock_others_question_';

    /** D-1147: the source name under which the material list's rows draw their lots when opened. */
    public const DETAILS_MATERIAL = 'stock-material';

    private const BACK_TO_LIST = 'materialliste';
    /** Rows per page of the material list (design 20: a list of thousands draws only what is seen). */
    private const PER_PAGE  = 50;
    /** Where {@see self::tools()} puts the search into the bar (D-1462). */
    private const SEARCH_SPOT = '<!--taxmod-stock-search-->';
    private const ROWS      = 6;
    /**
     * D-1681: what the set form of a purchase holds until the set is put away — the rows of a set taken back with «Set ändern»,
     * or what was typed and kept with «Speichern», «Zeile hinzufügen» or «Zeile entfernen» (Stefan 22.12.: 11 kinds, 6 rows, and
     * «kann das set auch nicht zwischenspeichern»). Per purchase, so it waits for whoever opens the set again.
     */
    private const SET_DRAFT = 'taxmod_stock_set_draft_';
    /** How long a kept set form waits for its booking. */
    private const SET_DRAFT_DAYS = 30;
    /** The place of the row's index in the names of the count's controls, drawn once (CD-7); survives sanitize_key. */
    private const ROW_TOKEN = 'countrowx';
    /** D-1649: the post key of the material head's count dialog. */
    private const COUNT_PREFIX = 'kopf';
    /** D-1649: the post key of a lot's «Wert übernehmen» dialog. */
    private const VALUE_PREFIX = 'wert';
    private const MANUFACTURING = 'taxmod-fertigung';
    /** D-1377: the bookings that go back to where their form was opened. */
    /** The bookings of one order's receipt: they go back to that order (D-1001). */
    /** e2e 10.12.: user transient — the purchases whose booking waited for «Preis stimmt», marked in their rows. */
    private const PRICE_REFUSED = 'taxmod_stock_price_refused_';

    private const RECEIPT_KINDS = ['bestellungprivat', 'positioneinlagern', 'eingangumbuchen', 'eingangsammelumbuchen', 'eingangetiketten', 'wareneingang', 'aufteilen', 'zuordnen', 'kopiezuweisen', 'nichteinlagern', 'einlagern', 'sammelnichteinlagern', 'wareneingangzurueck', 'angekommen', 'nichtangekommen', 'bilduebernehmen'];
    private const RETURNING = ['verbrauch', 'umbuchen', 'postenumbuchen', 'postenheim', 'sammelumbuchen', 'inventur', 'wareneingang', 'einlagern', 'ablegen'];

    private const TABS      = ['wareneingang', 'material', 'gruppenbestand', 'abfrage', 'bericht', 'suche', 'inventur', 'verbrauch', 'reservierungen', 'inventuroffen', 'lagerorte', 'lagerstruktur', 'platzarten', 'fertigung'];
    private const VIEWS     = ['daten', 'technik', 'bearbeiten', 'einkauf', 'lager', 'extras', 'bestand', 'verkauf'];

    /** Stefan 20.12.: the prefix the «Extras» controls post under. */
    private const EXTRAS_PREFIX = 'extras';
    private const FILTER_FORM = 'taxmod-stock-filter';
    private const BULK_FORM   = 'taxmod-stock-bulk';
    /** D-1611: the ticks of the closed counts, apart from the open ones on the same page. */
    private const CLOSED_FORM = 'taxmod-stock-inventory-closed';
    /** D-1637: the bulk form over a material's lots on «Bestand». */
    private const LOT_FORM    = 'taxmod-stock-lot-bulk';
    /** The bulk form of a place's list of Unterorte on «Lagerstruktur». */
    private const CHILD_FORM  = 'taxmod-stock-children';
    private const PLACE_FORM  = 'taxmod-stock-place-lots';

    /** The thing's own fields that its head shows, or that say nothing in «Technische Daten». */
    private const HEAD_FIELDS = ['label', 'description', 'title_image'];

    /** The modeller's search over every record under `Model` (D-958 F3a), reused to pick a thing. */
    public const THING_SEARCH = 'taxmod_stock_thing_search';
    /** D-1504: the unit word of one material, for the quantity beside a chooser — shown only, never read back. */
    public const THING_UNIT = 'taxmod_stock_thing_unit';
    /** F37: whether a group composes the «Bezeichnung» of its materials — the dialog «Neues Material» then asks for none. */
    public const LABEL_RULE = 'taxmod_stock_label_rule';
    public const THING_NODES  = 'taxmod_stock_thing_nodes';
    public const THING_BRANCH = 'taxmod_stock_thing_branch';
    /** D-1299: the lot chooser of Ausbuchen — search and a group's lots. */
    public const LOT_SEARCH   = 'taxmod_stock_lot_search';
    public const LOT_BRANCH   = 'taxmod_stock_lot_branch';

    /** The side trees' names for the state the modeller keeps per user (`ListPage::sideTree()`). */
    private const PLACE_TREE = 'taxmod_stock_places';
    private const GROUP_TREE = 'taxmod_stock_groups';

    /** What {@see parts()} puts beside the navigation; filled while the page is drawn. */
    private string $side = '';

    /**
     * The material opened on this request, drawn as a record page instead of a list (D-1675); null while none is.
     *
     * @var array<string, mixed>|null
     */
    private ?array $opened = null;

    /** @var list<int> F59: the ticked order items «Put away ticked» left out for want of a material. */
    private array $leftOut = [];

    /** Zwischenlauf 4: why «Neues Material» from a part number came without alias or source, '' when nothing went wrong. */
    private string $partNote = '';

    /** Zwischenlauf 5: why the model refused the set form's rows as «Unterpositionen»; empty when kept. */
    private string $subLinesRefused = '';

    /** @var list<int> Stefan 22.12.: the ticked order items «Put away ticked» left out because their price waits for «Price is right». */
    private array $priceLeftOut = [];

    /** How many order items «Put away ticked» booked — the error log says it beside the ones left out. */
    private int $receiptBooked = 0;

    /** How many order items «Put away ticked» was asked for — «n of m» counts the rows an all-or-nothing stop kept back too. */
    private int $receiptTicked = 0;

    /** The page title above an opened record: «Material», or «Warehouse» for a place, a place type or a stock query. */
    private string $openedScreen = '';

    /** @var array<int, array{categories: list<string>, materials: list<string>}> D-1199: what lies on a place, read once per request */
    private array $contents = [];

    public function __construct(private readonly StockService $stock = new StockService())
    {
    }

    /**
     * The page alone, for a caller without the logistics frame: what the frame shows beside the navigation stands above it.
     */
    public function render(): string
    {
        $parts = $this->parts();

        return $parts['side'] . $parts['main'];
    }

    /**
     * D-1092: the page split for the logistics frame — `side` goes into the left column under the navigation, `main` is the
     * page. F21 (BAU-1): the trees of «Lagerorte», «Lagerstruktur» and «Gruppenbestand» stand in the page now, so `side` stays empty.
     *
     * @return array{side: string, main: string}
     */
    public function parts(): array
    {
        // Gesamttest 1.9.2/1.9.3 (W4.1): a page fetched live keeps the scripts it has; the question «Platz leer?» comes after an
        // act and needs this one, so every stock page brings it — here, as the menu «Bestand» draws through parts(), not render().
        self::enqueueDialogAlone();
        $this->side = '';
        $main       = $this->main();

        return ['side' => $this->side, 'main' => $main];
    }

    private function main(): string
    {
        $tab  = sanitize_key((string) ($_GET['tab'] ?? self::TABS[0]));
        $tab  = in_array($tab, self::TABS, true) ? $tab : self::TABS[0];

        // D-1586: a tab without its right is not drawn — the navigation hides it, an address typed by hand gets this.
        if (! current_user_can(StockRights::ofTab($tab))) {
            return Screen::settings(__('Warehouse', 'taxmod-stock'), '', '', '<div class="notice notice-warning inline"><p>' . esc_html__('No permission.', 'taxmod-stock') . '</p></div>', (string) TAXMOD_STOCK_VERSION);
        }

        $list = $this->listRequest();
        $html = Notice::take(self::NOTICE, true);
        // His word 2026-11-21: «die null durchgangs abfrage dialog ist immer hinter dem umbuchen dialog» — the question is
        // drawn after the page, so it stacks on top of every other dialog.
        $question = $this->sourceEmptyQuestion() . $this->otherLotsQuestion();

        try {
            $thing = absint($_GET['thing'] ?? 0);
            // D-1243, his word 2026-11-09: «Ich überlege, ob wir die Tabs nicht ganz rausmachen … Kannst du die mal bei Bestand
            // rausnehmen?» — the pages of «Bestand» are reached through the navigation on the left only.
            $html .= match ($tab) {
                // D-1195: one material reads only its own purchases, lots and bookings.
                'material'  => $thing > 0 ? $this->openThing($thing) : (isset($_GET[self::MASS]) ? $this->massEditForm() : $this->materialList($list)),
                'gruppenbestand' => $this->groupStock($list),
                'abfrage'   => $this->stockQuery(),
                'bericht'   => $this->monthReport(),
                'suche'     => $this->globalSearch(),
                'inventur'  => $this->placeCountForm(absint($_GET['platz'] ?? 0)) . $this->inventoryForm(),
                'verbrauch' => $this->consumptionForm($thing, absint($_GET['lot'] ?? 0), absint($_GET['place'] ?? 0)),
                'lagerorte' => $this->locationSplit(false),
                'reservierungen' => $this->reservationList(),
                // Stefan 07.12.2026 «Inventur-Flag an Platz»: every place whose content is not counted yet.
                'inventuroffen' => $this->inventoryOpenList() . $this->inventoryClosedList(),
                'lagerstruktur' => $this->locationSplit(true),
                'platzarten' => $this->placeTypesPage(absint($_GET['typ'] ?? 0)),
                'fertigung' => self::boxesInModule() === null ? $this->projectBoxList() : Bar::buttons([[ListPage::button(__('Open project container in manufacturing', 'taxmod-stock'), (string) self::boxesInModule())]]),
                default     => absint($_GET['split'] ?? 0) > 0
                    ? $this->splitForm(absint($_GET['order'] ?? 0), absint($_GET['split']), sanitize_key((string) ($_GET['back'] ?? '')))
                    : (absint($_GET['set'] ?? 0) > 0 ? $this->setForm(absint($_GET['order'] ?? 0), absint($_GET['set']), sanitize_key((string) ($_GET['back'] ?? ''))) 
                    // D-1440: booking is part of «Angekommen»; the old address is sent there before the page is drawn.
                    : '<p>' . \Taxmod\WordPress\Admin\Link::to(InboundPage::url(['tab' => \TaxmodStock\Core\InboundStage::Arrived->value]), __('Booking in happens under «Arrived».', 'taxmod-stock')) . '</p>'),
            };
        } catch (StockError $e) {
            $html .= '<div class="notice notice-error"><p>' . esc_html(Messages::of($e)) . '</p></div>';
        }

        if ($this->opened !== null) {
            // The stock's own notices stand above the summary; the question and the scripts after the open view.
            $record             = $this->opened;
            $record['summary']  = $html . ($record['summary'] ?? '');
            $record['details'] .= $question . $this->script(false);

            return Screen::record($this->openedScreen === '' ? __('Material', 'taxmod-stock') : $this->openedScreen, $record, (string) TAXMOD_STOCK_VERSION);
        }

        // D-1373: the page in the modeller's template. Stefan 28.12. («da fehlt irgendwie der Kopf»): the head names the list it
        // shows — «Bestand» reached from the menu «Bestand», «Material» under Stammdaten, «Gruppenbestand» — not only «Lager».
        $title = match (true) {
            $tab === 'material' => self::asksStock() ? __('Stock', 'taxmod-stock') : __('Material', 'taxmod-stock'),
            $tab === 'gruppenbestand' => __('Group stock', 'taxmod-stock'),
            default => __('Warehouse', 'taxmod-stock'),
        };

        return Screen::settings($title, '', '', $html . $question . $this->script($tab === 'wareneingang'), (string) TAXMOD_STOCK_VERSION);
    }

    /** admin-post handler: capability → nonce → validate → sanitize → act → back to the page with a notice. */
    public function handle(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        Acts::nonce(self::ACTION);

        $kind  = sanitize_key((string) ($_POST['booking'] ?? ''));

        // Stefan 22.12.: the set form keeps what was typed and opens again — «Speichern», a row more, a row less; nothing is booked.
        if (preg_match('/^set(entwurfweg|entwurf|zeile|zeileweg-(\d+))$/', $kind, $draftAct) === 1) {
            if (! current_user_can(StockRights::ofKind('seteinlagern'))) {
                Acts::deny(__('No permission.', 'taxmod-stock'));
            }

            // Stage 1.1 P1: the way back from «Speichern» — the kept form is dropped, the form opens as it would the first time.
            if ($draftAct[1] === 'entwurfweg') {
                delete_transient(self::SET_DRAFT . absint($_POST['purchase'] ?? 0));

                // Stage 2.0 item B1: the kept rows in the model go too.
                if ($this->stock->keepsSubLines()) {
                    $this->stock->setSubLines(absint($_POST['purchase'] ?? 0), []);
                }
                Notice::remember('success', __('Saved set form discarded.', 'taxmod-stock'));
                wp_safe_redirect(self::setUrl(absint($_POST['order'] ?? 0), absint($_POST['purchase'] ?? 0), sanitize_key((string) ($_POST['back'] ?? ''))));
                exit;
            }

            $this->keepSetDraft(absint($_POST['purchase'] ?? 0), $draftAct[1] === 'zeile', isset($draftAct[2]) ? (int) $draftAct[2] : null);

            if ($draftAct[1] === 'entwurf') {
                Notice::remember('success', __('Set form saved; nothing is put away yet.', 'taxmod-stock'));
            }

            if ($this->subLinesRefused !== '') {
                Notice::append('warning', sprintf(__('The rows are kept for this form only — the model refused them as «Unterpositionen»: %s', 'taxmod-stock'), $this->subLinesRefused));
            }

            wp_safe_redirect(self::setUrl(absint($_POST['order'] ?? 0), absint($_POST['purchase'] ?? 0), sanitize_key((string) ($_POST['back'] ?? ''))) . '#taxmod-stock-set-rows');
            exit;
        }

        // D-1058: the row buttons carry their purchase in the value, «nichteinlagern-<id>» and «einlagern-<id>».
        $rowPurchase = preg_match('/^(setaendern|positioneinlagern|eingangumbuchen|angekommen|nichtangekommen|wareneingangzurueck|nichteinlagern|einlagern|bilduebernehmen|umhaengen|reservieren|freigeben|inventurzu|inventurauf|ortkopieren|ortloeschen|artkopieren|artloeschen|unterplaetze|artwechsel|kurzzeichen|gebindereservieren|ortarchivieren|ortaktivieren|artarchivieren|artaktivieren)-(\d+)$/', $kind, $m) === 1 ? (int) $m[2] : 0;
        $kind        = $rowPurchase > 0 ? $m[1] : $kind;
        // Review 12.12.2026: «reservieren-<Ort>» (D-1082, the flag of a place) and «reservieren» (a reservation of material) met in one
        // arm of the matches below, and the first arm won: the flag was never set, the booking refused it for want of a subject. The
        // flag of a place carries its own word from here on.
        $kind        = $rowPurchase > 0 && $kind === 'reservieren' ? 'ortreservieren' : $kind;

        // D-1585 step 3: each kind of booking asks its own right, the same one its tab and button are drawn with.
        // D-1650: the count from a material's head is the same booking as the mass form, entered with the right to book stock.
        if (! current_user_can($kind === 'inventur' && isset($_POST[self::COUNT_PREFIX]) ? StockRights::ofHeadCount() : StockRights::ofKind($kind))) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        // Stefan 07.12.2026: closing the count of many ticked places at once is a mass change too.
        if (in_array($kind, ['inventurensammelzu', 'inventurensammelauf'], true) && ! current_user_can(StockRights::BULK)) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        // Abhakliste 37/N20 (2.0): setting one field in many materials is a mass change; the choice opens its own page first.
        if (in_array($kind, ['sammelfeld', 'sammelfeldsetzen'], true) && ! current_user_can(StockRights::BULK)) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        if ($kind === 'sammelfeld') {
            $ticked = array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));
            wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'tab' => 'material', self::MASS => implode(',', $ticked)], admin_url('admin.php')));
            exit;
        }

        // D-1693 (2): the Storno of many reservations at once is a mass change as well.
        if ($kind === 'reservierungensammelstorno' && ! StockRights::mayCancelMany()) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }
        // D-1440: the one table of «Angekommen» holds the purchases of several orders; each row names its own.
        $multi       = ($_POST['multi'] ?? '') === '1';

        if ($multi && $rowPurchase > 0) {
            $_POST['order'] = (string) absint(((array) ($_POST['order_of'] ?? []))[$rowPurchase] ?? 0);
        }
        // D-1414 as changed on 2026-11-18: «Umbuchen» with «Quelle danach leer» ticked also books the rest left there out.
        $emptySource = $kind === 'umbuchen' && ($_POST['source_empty'] ?? '') === '1';
        $today = current_time('Y-m-d');
        $arrivedPick = array_values(array_filter(array_map('absint', (array) ($_POST['purchases'] ?? []))));
        // His word 2026-11-29 «der Angekommen-Button ist ja pro Position»: a row's own «Angekommen» moves just that purchase.
        // His word 2026-11-29 «konsistenz des ganzen we»: each act of the bulk bar also per position — back to «Versendet» likewise.
        if (in_array($kind, ['angekommen', 'nichtangekommen'], true) && $rowPurchase > 0) {
            $arrivedPick = [$rowPurchase];
        }
        $undone      = ['done' => [], 'skipped' => []];
        // The goods receipt sends «thing» as a list (one per purchase); only the other forms send one thing.
        $thing = is_array($_POST['thing'] ?? null) ? 0 : absint($_POST['thing'] ?? 0);
        $back  = ['material', []];
        // D-1001: a receipt booked from the goods receipt cockpit goes back there.
        $fromCockpit = in_array($kind, self::RECEIPT_KINDS, true) && sanitize_key((string) ($_POST['back'] ?? '')) === InboundPage::BACK;

        // D-1438, his word 2026-11-18 08:18: «Wenn der Platz laut System leer ist, aber beim Absenden die Tickbox nicht getickt
        // ist, dann soll nochmal ein Dialog erscheinen mit einer Frage» — this submit books nothing, the question answers it.
        if ($kind === 'umbuchen' && ! $emptySource && ($_POST['source_checked'] ?? '') !== '1') {
            $this->askIfSourceEmpty();
        }

        // Umbuchung #140497 (Stefan 19.12. «er hat wohl die anderen beiden positionen storniert»): «Quelle danach leer» while
        // other lots of the material still lie at the place is held back — the question names them; none is booked out unasked.
        if ($kind === 'umbuchen' && $emptySource && ($_POST['others_checked'] ?? '') !== '1') {
            $this->askAboutOtherLots();
        }

        // D-1438: «Noch dort» of that question — booked back in at the old place with the Umbuchung, in one write.
        $found = $kind === 'umbuchen' && ($_POST['source_answer'] ?? '') === 'noch' && is_array($_POST['menge'] ?? null) ? $this->stock->consumptionTyped($_POST['menge'], [])['quantity'] : '';

        // His wish 2026-11-04: «liste mit kindern und massen funktion bsp alle etiketten drucken» — a PDF or the print service.
        if ($kind === 'etiketten-service' || $kind === 'etiketten-pdf') {
            $this->printPlaceLabels(array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))), absint($_POST['return_ort'] ?? 0), $kind === 'etiketten-service');
        }

        // D-1202, his wish 2026-11-06: «Drucken» in the material and group stock lists — one label per ticked material.
        if ($kind === 'materialetiketten-service' || $kind === 'materialetiketten-pdf') {
            $this->printMaterialLabels(
                // A ticked lot on «Platzbestand» posts «lot:place:thing» (D-1224); since D-1225 it prints the label of that lot.
                self::labelItems(array_map('strval', (array) ($_POST['selected'] ?? []))),
                absint($_POST['label_choice'] ?? 0),
                absint($_POST['label_printer'] ?? 0),
                absint($_POST['copies'] ?? 0),
                $kind === 'materialetiketten-service'
            );
        }

        // D-1072: the material just created with «Neues Material» opens in its dialog once the page is back.
        $open = 0;
        // D-1130: a copy opens at once, to change what differs.
        $copy = 0;

        try {
            // D-1298: «Menge» and «Art» of Ausbuchen come from the modeller's controls and are read back by it.
            $consumption = $kind === 'verbrauch'
                ? $this->stock->consumptionTyped(is_array($_POST['menge'] ?? null) ? $_POST['menge'] : [], is_array($_POST[StockService::CONSUMPTION_KIND] ?? null) ? $_POST[StockService::CONSUMPTION_KIND] : [])
                : ['quantity' => '', 'kind' => 0];
            $result = match ($kind) {
                // D-1650: one booking, two ways in — the material head's dialog posts one row under its own key.
                'wertuebernehmen' => $this->stock->giveLotValue(absint($_POST['lot'] ?? 0), $this->offeredTyped()),
                'seriennummer'    => $this->stock->setLotSerial(absint($_POST['lot'] ?? 0), sanitize_text_field(wp_unslash((string) ($_POST['serial'] ?? '')))),
                // Stage 2.0 item B5: the lot's batch by number, with its expiry date.
                'charge'          => $this->stock->setLotBatch(absint($_POST['lot'] ?? 0), sanitize_text_field(wp_unslash((string) ($_POST['batch'] ?? ''))), sanitize_text_field(wp_unslash((string) ($_POST['expiry'] ?? '')))),
                // Stage 1.2: the count of one place — Ist per lot, the differences as one correction.
                'platzinventur' => $this->stock->bookPlaceCount(absint($_POST['place'] ?? 0), array_map('strval', array_map('wp_unslash', array_filter((array) ($_POST['counted'] ?? []), 'is_scalar'))), $today, wp_get_current_user()->display_name),
                'inventur'     => $this->stock->bookInventory(isset($_POST[self::COUNT_PREFIX]) ? [$this->countRow($thing)] : $this->inventoryRows(), $today, $this->title(__('Stocktaking', 'taxmod-stock'), $today)),
                'lager'        => $this->saveLagerTab($thing),
                'extras'       => $this->stock->saveExtras($thing, is_array($_POST[self::EXTRAS_PREFIX] ?? null) ? wp_unslash($_POST[self::EXTRAS_PREFIX]) : []),
                'verschieben'  => $this->stock->moveThing($thing, absint($_POST['group'] ?? 0)),
                'postenumbuchen' => $this->stock->moveLotsWhole(self::lotsAt(), absint($_POST['location'] ?? 0), $today, $this->title(__('Transfer', 'taxmod-stock'), $today)),
                // Stefan 07.12. «könnte ich sie jetzt hier nicht umlagern bei eingebucht. Das würde ich als Korrektur erwarten»: the
                // purchase's lots, each whole from where it lies, to the place chosen in the row's dialog — one Vorgang «Umbuchung».
                'eingangumbuchen' => $this->stock->moveLotsWhole($this->lotsOfPurchaseAt($rowPurchase), absint(((array) ($_POST['relocate'] ?? []))[$rowPurchase] ?? 0), $today, $this->title(__('Transfer', 'taxmod-stock'), $today)),
                // Stefan 22.12.: the same Umbuchung for every ticked order item of «Eingebucht», never out of a project box or a reservation.
                'eingangsammelumbuchen' => $this->stock->moveReceivedLots($this->lotsOfTickedPurchases(), absint($_POST['location'] ?? 0), $today, $this->title(__('Transfer', 'taxmod-stock'), $today)),
                // Stefan 22.12.: the ticked order items' labels, each lot by its print rule — printed below, after the notice.
                'eingangetiketten' => $this->tickedPurchases(),
                'postenheim'     => $this->stock->moveLotsHome(self::lotsAt(), $today, $this->title(__('Transfer', 'taxmod-stock'), $today)),
                'postenausbuchen' => $this->stock->bookOutLots(
                    self::lotsAt() ?: throw StockError::nothingToBook(),
                    $this->purpose(sanitize_key(wp_unslash((string) ($_POST['purpose'] ?? '')))),
                    $today,
                    $this->title(__('Consumption', 'taxmod-stock'), $today),
                    sanitize_text_field(wp_unslash((string) ($_POST['reason'] ?? ''))),
                    $this->stock->consumptionTyped([], is_array($_POST[StockService::CONSUMPTION_KIND] ?? null) ? $_POST[StockService::CONSUMPTION_KIND] : [])['kind']
                ),
                'postenreservieren' => $this->stock->reserveLots(
                    absint($_POST['subject'] ?? 0),
                    sanitize_text_field(wp_unslash((string) ($_POST['deadline'] ?? ''))),
                    self::lotsAt() ?: throw StockError::nothingToBook(),
                    $today,
                    $this->title(__('Reservation', 'taxmod-stock'), $today)
                ),
                // D-1794: a variant group is a node of its own whose presets live; the way back dissolves it.
                'sammelgruppe' => $this->stock->groupAsVariants(sanitize_text_field(wp_unslash((string) ($_POST['group_name'] ?? ''))), array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))))),
                'sammelgruppeaufloesen' => $this->stock->dissolveGroups(array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))))),
                'gruppeaufloesen' => $this->stock->dissolveGroups([$thing]),
                'sammelvarianten' => $this->stock->makeVariants(array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))))),
                // D-1765: «Neue Variante», «Zu Variantengruppe», «Aus Variantengruppe lösen» — data only, the modeller writes.
                'neuevariante'    => $copy = $this->stock->addVariant($thing),
                'variantegruppe'  => $this->stock->joinVariants(absint($_POST['material'] ?? 0), [$thing]),
                'varianteloesen'  => $this->stock->releaseVariants([$thing]),
                'sammelvariantenloesen' => $this->stock->releaseVariants(array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))))),
                'uebernehmen' => $this->stock->takeOver(absint($_POST['group'] ?? 0), $this->takeOverRequest(absint($_POST['parent'] ?? 0)), TakeOver::skipped(self::ids('skip'), self::ids('shown'), self::ids('selected'))),
                // F42 step 2: laid still and back, at the material and ticked in the list.
                'materialstilllegen', 'materialaktivieren' => $this->stock->retireThings([$thing], $kind === 'materialstilllegen'),
                'sammelstilllegen', 'sammelaktivieren' => $this->stock->retireThings(array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))), $kind === 'sammelstilllegen'),
                'sammelfeldsetzen' => $this->stock->massSet(self::massThings((string) ($_POST[self::MASS] ?? '')), absint($_POST['mass_field'] ?? 0), (array) wp_unslash($_POST[self::MASS_PREFIX] ?? [])),
                'sammelverschieben' => $this->stock->moveThingsToGroup(array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))), absint($_POST['group'] ?? 0)),
                'gruppeanlegen' => $copy = $this->stock->createGroup(absint($_POST['group'] ?? 0), sanitize_text_field(wp_unslash((string) ($_POST['name'] ?? '')))),
                // F26 (Stefan 17.12. 22:31): a new material straight from a material list, not only by copying one.
                // Stage 2.0 items 75/77 (provisional): with a part number or shop link the shops fill designation, maker number and source.
                'materialanlegen' => $copy = trim((string) ($_POST['part'] ?? '')) === ''
                    ? $this->stock->createThing(sanitize_text_field(wp_unslash((string) ($_POST['name'] ?? ''))), absint($_POST['group'] ?? 0))
                    : $this->materialFromPart(sanitize_text_field(wp_unslash((string) ($_POST['name'] ?? ''))), absint($_POST['group'] ?? 0), self::postedPart()),
                'sammelumbuchen' => $this->stock->moveThings(
                    array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))),
                    absint($_POST['location'] ?? 0),
                    $today,
                    $this->title(__('Transfer', 'taxmod-stock'), $today)
                ),
                // Umbuchung #140497: «Alle mitnehmen» moves the other lots of the material at the place along, whole.
                'umbuchen'     => $emptySource && ($_POST['others_answer'] ?? '') === 'mit' ? $this->stock->moveLotsWithOthers(
                    self::postedLots(),
                    absint($_POST['from'] ?? 0),
                    absint($_POST['location'] ?? 0),
                    sanitize_text_field(wp_unslash((string) ($_POST['quantity'] ?? ''))),
                    $today,
                    $this->title(__('Transfer', 'taxmod-stock'), $today)
                ) : (isset($_POST['lots']) && str_contains((string) $_POST['lots'], ',') ? $this->stock->moveLots(
                    array_values(array_filter(array_map('absint', explode(',', sanitize_text_field(wp_unslash((string) $_POST['lots'])))))),
                    absint($_POST['from'] ?? 0),
                    absint($_POST['location'] ?? 0),
                    sanitize_text_field(wp_unslash((string) ($_POST['quantity'] ?? ''))),
                    $today,
                    $this->title(__('Transfer', 'taxmod-stock'), $today),
                    $emptySource,
                    $found
                ) : $this->stock->moveLot(
                    absint($_POST['lot'] ?? 0),
                    absint($_POST['from'] ?? 0),
                    absint($_POST['location'] ?? 0),
                    sanitize_text_field(wp_unslash((string) ($_POST['quantity'] ?? ''))),
                    $today,
                    $this->title(__('Transfer', 'taxmod-stock'), $today),
                    $emptySource,
                    $found
                )),
                'reservieren'  => $this->stock->reserve(
                    absint($_POST['subject'] ?? 0),
                    sanitize_text_field(wp_unslash((string) ($_POST['deadline'] ?? ''))),
                    $thing,
                    sanitize_text_field(wp_unslash((string) ($_POST['quantity'] ?? ''))),
                    absint($_POST['lot'] ?? 0) ?: null,
                    $today,
                    $this->title(__('Reservation', 'taxmod-stock'), $today)
                ),
                'reservierungstorno' => $this->stock->cancelReservation(absint($_POST['transaction'] ?? 0), absint($_POST['line'] ?? 0) ?: null, current_time('Y-m-d H:i:s'), wp_get_current_user()->display_name),
                // D-1127: «Stornieren …» over the ticked reservations of the list; a reserved place («o…») is no Vorgang and is left.
                'reservierungensammelstorno' => $this->cancelReservations(array_values(array_filter(array_map(
                    static fn (mixed $row): int => str_starts_with((string) $row, 'r') ? absint(substr((string) $row, 1)) : 0,
                    (array) ($_POST['selected'] ?? [])
                )))),
                // W1-01 (D-1611 Rückweg als Mehrfachaktion): the ticked Vorgänge, latest first, as one booking.
                'sammelstorno' => $this->cancelMany(self::stornoPicks()),
                'storno'       => $this->stock->cancelTransfer(absint($_POST['transaction'] ?? 0), current_time('Y-m-d H:i:s'), wp_get_current_user()->display_name),
                'verbrauchstorno' => $this->stock->cancelConsumption(absint($_POST['transaction'] ?? 0), current_time('Y-m-d H:i:s'), wp_get_current_user()->display_name),
                'inventurstorno' => $this->stock->cancelCount(absint($_POST['transaction'] ?? 0), absint($_POST['line'] ?? 0) ?: null, current_time('Y-m-d H:i:s'), wp_get_current_user()->display_name),
                'positioneinlagern' => $this->storePosition(absint($_POST['order'] ?? 0), $rowPurchase, $today),
                'wareneingang' => $this->bookReceiptConfirmed($multi, $today),
                'aufteilen'    => $this->stock->splitPurchase(absint($_POST['order'] ?? 0), absint($_POST['purchase'] ?? 0), $this->splitRows()),
                'bestellungprivat' => $this->stock->closeOrdersWithoutStock($this->ordersOfTicked($multi), __('private', 'taxmod-stock')),
                'seteinlagern' => $this->bookSet(absint($_POST['order'] ?? 0), absint($_POST['purchase'] ?? 0), $today),
                // D-1681: the set goes back to the goods receipt as a whole; its rows wait for the form that opens next.
                'setaendern'   => $reopened = $this->reopenSet($rowPurchase),
                'nichteinlagern' => $this->stock->closeWithoutStock(
                    absint($_POST['order'] ?? 0),
                    $rowPurchase,
                    sanitize_text_field(wp_unslash((string) ((array) ($_POST['reason'] ?? []))[$rowPurchase] ?? ''))
                ),
                'einlagern'    => $this->stock->reopenForStock(absint($_POST['order'] ?? 0), $rowPurchase),
                // D-1030: the row buttons of the structure page carry their place the same way.
                'umhaengen'    => $this->stock->movePlace($rowPurchase, absint(((array) ($_POST['parent'] ?? []))[$rowPurchase] ?? 0), $today, $this->title(__('Relocation', 'taxmod-stock'), $today)),
                'orteverschieben' => $this->stock->movePlaces(
                    array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))),
                    absint($_POST['children_parent'] ?? 0),
                    $today,
                    $this->title(__('Relocation', 'taxmod-stock'), $today)
                ),
                // D-1082: the flag «reserviert für Produktion», set and taken off from the row's dialog.
                'ortreservieren', 'freigeben' => $this->stock->reservePlace($rowPurchase, $kind === 'ortreservieren'),
                'gebindereservieren' => $this->stock->reserveBox(
                    $rowPurchase,
                    absint($_POST['subject'] ?? 0),
                    sanitize_text_field(wp_unslash((string) ($_POST['deadline'] ?? ''))),
                    $today,
                    $this->title(__('Reservation', 'taxmod-stock'), $today)
                ),
                // Stefan 07.12.2026: «Inventur abgeschlossen» and its way back «Inventur wieder öffnen» (D-1611), per place or ticked.
                'inventurzu', 'inventurauf' => $this->stock->setInventoryOpen([$rowPurchase], $kind === 'inventurauf'),
                'inventurensammelzu' => $this->stock->setInventoryOpen(array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))), false),
                // D-1611 (Stefan 08.12.): the way back ticked too, from the list of closed counts.
                'inventurensammelauf' => $this->stock->setInventoryOpen(array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))), true),
                'ort'          => $this->stock->createPlace(
                    sanitize_text_field(wp_unslash((string) ($_POST['name'] ?? ''))),
                    absint($_POST['new_parent'] ?? 0),
                    ! empty($_POST['movable']),
                    absint($_POST['project'] ?? 0),
                    ! empty($_POST['reserved']),
                    absint($_POST['place_type'] ?? 0),
                    ! empty($_POST['inventory_open'])
                ),
                'platzart'     => $this->stock->createPlaceType(sanitize_text_field(wp_unslash((string) ($_POST['name'] ?? '')))),
                // D-1267: the page goes back to the parent of the place deleted.
                'ortloeschen'  => $copy = $this->stock->deletePlace($rowPurchase, current_time('Y-m-d'), __('Storage place deleted', 'taxmod-stock'), ! empty($_POST['below'])),
                'unterplaetze' => $this->stock->createSubPlaces($rowPurchase),
                'ortarchivieren', 'ortaktivieren' => $this->stock->retirePlace($rowPurchase, $kind === 'ortarchivieren'),
                'artarchivieren', 'artaktivieren' => $this->stock->retirePlaceType($rowPurchase, $kind === 'artarchivieren'),
                'kurzzeichen'  => $this->stock->fillShortMarks($rowPurchase),
                // D-1095: dragged above or below a sibling in the place tree.
                'reihenfolge'  => $this->stock->rankPlace(absint($_POST['place'] ?? 0), absint($_POST['target'] ?? 0), ($_POST['where'] ?? '') === 'after'),
                // C1: only the «Bezugsquellen» lines, read back through the modeller's controls (D-1250).
                'quellen'      => $this->stock->saveSources($thing, is_array($_POST['quelle'] ?? null) ? wp_unslash($_POST['quelle']) : []),
                // D-1315: the way comes from the dialog, never a default.
                'artwechsel'   => $this->stock->changePlaceKind($rowPurchase, absint($_POST['place_type'] ?? 0), sanitize_key((string) ($_POST['way'] ?? '')), $today, $this->title(__('Transfer', 'taxmod-stock'), $today)),
                'artkopieren'  => $copy = $this->stock->copyPlaceType($rowPurchase, sanitize_text_field(wp_unslash((string) ($_POST['name'] ?? '')))),
                // D-1130: «Kopieren» — the copy's id is what the page goes back to.
                'ortkopieren'  => $copy = $this->stock->copyPlace($rowPurchase, sanitize_text_field(wp_unslash((string) ($_POST['name'] ?? ''))), ! empty($_POST['below'])),
                'kopieren'     => $copy = $this->stock->copyThing($thing),
                // F42: deleting a material or a place type nothing needs.
                'materialloeschen' => $this->stock->deleteThing($thing),
                'artloeschen'  => $this->stock->deletePlaceType($rowPurchase),
                'sammelnichteinlagern' => array_map(fn (int $purchase): array => $this->stock->closeWithoutStock($multi ? absint(((array) ($_POST['order_of'] ?? []))[$purchase] ?? 0) : absint($_POST['order'] ?? 0), $purchase, sanitize_text_field(wp_unslash((string) ($_POST['bulk_reason'] ?? '')))),
                    array_values(array_filter(array_map('absint', (array) ($_POST['purchases'] ?? [])))) ?: throw StockError::nothingToBook()),
                // His word 2026-11-29: «Rückgängig» per position takes back just that purchase; the order's others stay booked.
                'wareneingangzurueck' => $undone = $rowPurchase > 0
                    ? (new \TaxmodStock\WordPress\InboundService($this->stock))->unbookFree($multi ? absint(((array) ($_POST['order_of'] ?? []))[$rowPurchase] ?? 0) : absint($_POST['order'] ?? 0), [$rowPurchase])
                    : ($multi ? $this->unbookOrders() : (new \TaxmodStock\WordPress\InboundService($this->stock))->unbookFree(absint($_POST['order'] ?? 0), array_values(array_filter(array_map('absint', (array) ($_POST['purchases'] ?? [])))))),
                // Stefan 16.11. «nicht möglich zu sagen dass einzelne teile angekommen sind»: the choice is kept, the order
                // arrives («Eingegangen am» only when empty), and the receipt opens with the ticked purchases alone.
                'angekommen'   => $this->arriveTicked(absint($_POST['order'] ?? 0), $arrivedPick, $today),
                // D-1411: ticked purchases step back from «Angekommen»; the others stay.
                'nichtangekommen' => $multi ? $this->receiptPerOrder($arrivedPick, fn (int $order, array $only): array => (new \TaxmodStock\WordPress\InboundService($this->stock))->markPurchasesNotArrived($order, $only))
                    : (new \TaxmodStock\WordPress\InboundService($this->stock))->markPurchasesNotArrived(absint($_POST['order'] ?? 0), $arrivedPick ?: throw StockError::nothingToBook()),
                'bilduebernehmen' => $this->stock->takePurchasePicture($rowPurchase),
                'zuordnen'     => $multi ? $this->receiptPerOrder(array_keys(array_map('absint', (array) ($_POST['order_of'] ?? []))), fn (int $order, array $only): array => $this->stock->assignPurchases(
                    $order,
                    array_intersect_key($this->assignedThings(), array_flip($only)),
                    array_intersect_key($this->assignedPlaces(), array_flip($only)),
                    array_intersect_key($this->newThings(), array_flip($only)),
                    array_intersect_key($this->receiptQuantities(false), array_flip($only))
                )) : $this->stock->assignPurchases(absint($_POST['order'] ?? 0), $this->assignedThings(), $this->assignedPlaces(), $this->newThings(), $this->receiptQuantities(false)),
                // Stefan 22.12. (card «Kopieren jetzt, KI nach 1.0»): a similar material copied and assigned to each ticked row at once,
                // the other choices saved as «Zuordnen» does; one copy then opens in its row's material dialog to change what differs.
                'kopiezuweisen' => $this->copyAndAssign($arrivedPick, $multi),
                'materialwechsel' => $this->stock->changeLotMaterial([absint($_POST['lot'] ?? 0)], absint($_POST['material'] ?? 0)),
                // A ticked row is a lot («Bestand») or «lot:place:thing» («Platzbestand»); the lot is the first part either way.
                'sammelmaterialwechsel' => $this->stock->changeLotMaterial(
                    array_values(array_filter(array_map(static fn (mixed $one): int => absint(explode(':', (string) $one)[0]), (array) ($_POST['selected'] ?? [])))),
                    absint($_POST['material'] ?? 0)
                ),
                'zerlegen'     => $this->stock->splitStrips(
                    absint($_POST['lot'] ?? 0),
                    absint($_POST['place'] ?? 0),
                    self::splitPattern(sanitize_text_field(wp_unslash((string) ($_POST['pattern'] ?? '')))),
                    absint($_POST['strips'] ?? 0),
                    absint($_POST['extra_loss'] ?? 0),
                    $today,
                    $this->title(__('Split', 'taxmod-stock'), $today)
                ),
                'vereinzeln'   => $this->stock->separateLot(absint($_POST['lot'] ?? 0), absint($_POST['place'] ?? 0), absint($_POST['sets'] ?? 0), $today),
                'satzpacken'   => $this->stock->packSet($thing, absint($_POST['sets'] ?? 0), absint($_POST['location'] ?? 0), $today),
                'ablegen'      => $this->stock->putDown(absint($_POST['lot'] ?? 0), absint($_POST['from'] ?? 0), absint($_POST['location'] ?? 0), DecimalText::typed((string) wp_unslash($_POST['quantity'] ?? '')), $today, $this->title(__('Put down', 'taxmod-stock'), $today)),
                'demontieren'  => $this->stock->dismantleLot(absint($_POST['lot'] ?? 0), absint($_POST['place'] ?? 0), absint($_POST['pieces'] ?? 0), self::wonParts(), $today),
                'verbrauch'    => $this->stock->bookConsumption(
                    $thing,
                    absint($_POST['lot'] ?? 0) ?: null,
                    $consumption['quantity'] !== '' ? $consumption['quantity'] : sanitize_text_field(wp_unslash((string) ($_POST['quantity'] ?? ''))),
                    $this->purpose(sanitize_key(wp_unslash((string) ($_POST['purpose'] ?? ''))), absint($_POST['purpose_lot'] ?? 0)),
                    $today,
                    $this->title(__('Consumption', 'taxmod-stock'), $today),
                    absint($_POST['place'] ?? 0) ?: null,
                    sanitize_text_field(wp_unslash((string) ($_POST['reason'] ?? ''))),
                    $consumption['kind'],
                    absint($_POST['pieces'] ?? 0),
                    absint($_POST['piece_pins'] ?? 0)
                ),
                default        => throw StockError::nothingToBook(),
            };
            Notice::remember('success', match ($kind) {
                'umhaengen'      => __('Re-hung: the place now lies there, with everything that lies in it.', 'taxmod-stock'),
                'orteverschieben' => __('Moved: the chosen places now lie there, with everything that lies in them.', 'taxmod-stock'),
                // Nacht-Review 12.12., A7 (D-1701): a booking goes back by Storno only — no text promises an Undo.
                'umbuchen'       => $emptySource && ($_POST['others_answer'] ?? '') === 'mit'
                    ? __('Transferred together with the other lots of the material at the old place. Back: «Cancel booking» at the transactions.', 'taxmod-stock')
                    : ($emptySource
                    ? __('Transferred; the rest at the old place is booked out to 0 by stocktaking. Back: «Cancel booking» at the transactions, for transfer and stocktaking.', 'taxmod-stock')
                    : ((float) DecimalText::typed($found) > 0.0
                        ? __('Transferred; whatever still lies at the old place is booked in there by stocktaking. Back: «Cancel booking» at the transactions, for transfer and stocktaking.', 'taxmod-stock')
                            : __('Transferred: one transaction «Transfer» with issue at the old and receipt at the new place.', 'taxmod-stock'))),
                'sammelverschieben' => __('Moved: the chosen materials are now in the new group.', 'taxmod-stock'),
                'sammelfeldsetzen' => __('Field set in every chosen material — one change, back under «Changes».', 'taxmod-stock'),
                'materialstilllegen', 'sammelstilllegen' => __('Retired: left out of lists, search and choosers; records still show it. Back: «Reactivate».', 'taxmod-stock'),
                'materialaktivieren', 'sammelaktivieren' => __('Reactivated: shown again in lists, search and choosers.', 'taxmod-stock'),
                'uebernehmen'    => __('Taken over: the chosen materials are now in this group.', 'taxmod-stock'),
                'sammelgruppe' => __('Combined: the chosen materials now stand in a variant group of their own; what they hold alike is the group\'s preset, numbers, stock and labels stay. Back: «Dissolve group».', 'taxmod-stock'),
                'sammelgruppeaufloesen', 'gruppeaufloesen' => __('Dissolved: the materials stand in the group above again and carry the group\'s values themselves; numbers, stock and labels stay.', 'taxmod-stock'),
                'sammelvarianten' => __('Combined: the chosen materials are now variants of one material; numbers, stock and labels stay. Back: «Release from variant group».', 'taxmod-stock'),
                'neuevariante'    => __('New variant created: please fill in its fields «Per variant». Back: delete the variant while it has no stock.', 'taxmod-stock'),
                'variantegruppe'  => __('Assigned: the material is now a variant of the group; number, stock and labels stay. Back: «Release from variant group».', 'taxmod-stock'),
                'varianteloesen', 'sammelvariantenloesen' => __('Released: the material is free again and carries the parent material\'s values itself; number, stock and labels stay. The parent material stays.', 'taxmod-stock'),
                'gruppeanlegen'  => __('Group created.', 'taxmod-stock'),
                'materialanlegen' => __('Material created: fill in its fields now.', 'taxmod-stock'),
                'sammelumbuchen' => __('Transferred: all chosen materials now lie at the new place, as one transaction «Transfer».', 'taxmod-stock'),
                'postenumbuchen' => __('Transferred: the chosen lots now lie entirely at the new place, as one transaction «Transfer».', 'taxmod-stock'),
                'eingangumbuchen' => __('Transferred: the order item\'s lots now lie entirely at the new place, as one transaction «Transfer».', 'taxmod-stock'),
                'eingangsammelumbuchen' => __('Transferred: the ticked order items\' lots now lie entirely at the new place, as one transaction «Transfer».', 'taxmod-stock'),
                /* translators: %d: number of order items */
                'eingangetiketten' => sprintf(_n('Labels of %d order item:', 'Labels of %d order items:', count((array) $result), 'taxmod-stock'), count((array) $result)),
                'postenheim'     => __('Transferred: each chosen lot now lies entirely at its default storage place, as one transaction «Transfer».', 'taxmod-stock'),
                'postenausbuchen' => __('Booked out: the chosen lots have left the stock, as one transaction «Consumption». «Cancel booking» at the transactions takes it back.', 'taxmod-stock'),
                'postenreservieren' => __('Reserved: the available stock drops, the stock stays. «Cancel booking» under «Reservations» releases it again.', 'taxmod-stock'),
                'storno', 'reservierungstorno', 'reservierungensammelstorno', 'verbrauchstorno', 'inventurstorno', 'sammelstorno' => __('Cancelled: the counter-booking cancels the transaction, both stay in the log.', 'taxmod-stock'),
                'reservieren'    => __('Reserved: the available stock drops, the stock stays.', 'taxmod-stock'),
                'ort'            => __('Storage place created.', 'taxmod-stock'),
                'platzart'       => __('Place type created; the other fields are now ready to fill in.', 'taxmod-stock'),
                'unterplaetze'   => __('Sub-places created as the place type specifies.', 'taxmod-stock'),
                'quellen'        => __('Sources saved.', 'taxmod-stock'),
                'extras'         => __('Extras saved.', 'taxmod-stock'),
                'kurzzeichen'    => __('Short codes created; existing ones stayed.', 'taxmod-stock'),
                'reihenfolge'    => __('Ordered: the places of this level are now in the new order.', 'taxmod-stock'),
                'artwechsel'     => __('Type changed: the new sub-places stand, the stock is transferred, the old sub-places are removed.', 'taxmod-stock'),
                'artkopieren'    => __('Copied: the new place type carries the old one\'s fields and parts; the places stay with the old one.', 'taxmod-stock'),
                'ortkopieren'    => __('Copied: the new place carries the old one\'s fields, but nothing of what lies there.', 'taxmod-stock'),
                // Nacht-Review 12.12. (lager-stockpage Nr. 3, D-1701): with goods moved the act is a booking and no Undo takes it back.
                'ortloeschen'    => __('Deleted: whatever lay there is now in the parent place. An empty place comes back via the list of recent changes; if goods were transferred, the step is a booking and cannot go back that way.', 'taxmod-stock'),
                'materialloeschen' => __('Deleted: the material and its stock view are in the bin; back via the list of recent changes.', 'taxmod-stock'),
                'artloeschen'    => __('Deleted: the place type is in the bin; back via the list of recent changes.', 'taxmod-stock'),
                'ortarchivieren' => __('Archived: the place and those below it are left out of the choosers and the stock tree; bookings still name it. Back: «Reactivate».', 'taxmod-stock'),
                'ortaktivieren'  => __('Reactivated: the place can be chosen again.', 'taxmod-stock'),
                'artarchivieren' => __('Archived: places of this type keep it; new places can no longer choose it. Back: «Reactivate».', 'taxmod-stock'),
                'artaktivieren'  => __('Reactivated: the place type can be chosen again.', 'taxmod-stock'),
                'kopieren'       => __('Copied: the new material carries the old one\'s data and stock view, but no stock; please enter order numbers again.', 'taxmod-stock'),
                'ortreservieren' => __('Reserved for production: everything that lies there and below is reserved.', 'taxmod-stock'),
                'gebindereservieren' => __('Reserved: what lies in the box and below now belongs to the reference; the stock stays where it is.', 'taxmod-stock'),
                'freigeben'      => __('Mark removed: whatever lies there is no longer reserved.', 'taxmod-stock'),
                'inventurzu', 'inventurensammelzu' => __('Stocktaking closed: the flag «Stocktaking open» is gone. Back: «Reopen stocktaking» at the storage place.', 'taxmod-stock'),
                'inventurauf', 'inventurensammelauf' => __('Stocktaking open again: the storage place is back in the list «Stocktaking open».', 'taxmod-stock'),
                'verschieben'    => __('Moved: the material is now in the new group, its additional fields are empty.', 'taxmod-stock'),
                'positioneinlagern' => __('Put away: the order item is in stock; without a storage place it lies at the «Goods-in storage place» and moves on from there by transfer.', 'taxmod-stock'),
                /* translators: %d: number of orders */
                'wareneingang' => $multi ? sprintf(_n('Put away: the ticked order items from %d order are in stock.', 'Put away: the ticked order items from %d orders are in stock, one step per order.', count($result), 'taxmod-stock'), count($result))
                    : sprintf(__('Booked: %d changes in one step.', 'taxmod-stock'), count((array) ($result['applied'] ?? []))),
                'nichteinlagern' => __('Closed without stock: no stock, the reason is at the order item.', 'taxmod-stock'),
                'einlagern'      => __('Undone: the order item can be booked in again.', 'taxmod-stock'),
                'zerlegen'  => __('Split: the pieces lie as their own lots at the same place, one material per length.', 'taxmod-stock'),
                'vereinzeln' => __('Separated: the content lies as its own lots at the same place, with the order item of the set. Back: «Storno» of the transaction.', 'taxmod-stock'),
                'satzpacken' => __('Packed: the parts left their lots, the sets lie as a new lot at the same place. Back: «Storno» of the transaction.', 'taxmod-stock'),
                'ablegen'    => __('Put down: the lot lies at its target place, its reservation with it. Back: «Storno» of the transfer.', 'taxmod-stock'),
                'seriennummer' => __('Serial number saved at the lot. Back via the list of recent changes.', 'taxmod-stock'),
                'charge'       => __('Batch saved at the lot. Back via the list of recent changes.', 'taxmod-stock'),
                'demontieren' => __('Dismantled: the parts won lie as their own lots at the same place, without value. Back: «Storno» of the transaction.', 'taxmod-stock'),
                'materialwechsel', 'sammelmaterialwechsel' => __('Material changed: lot and order item now belong to the chosen material, the transactions went along. Back: there again «Wrong material» and choose the old one.', 'taxmod-stock'),
                'aufteilen' => __('Split: each row is now an order item with its material and can be booked in.', 'taxmod-stock'),
                'bestellungprivat' => __('Private: all open order items of the order are closed without stock. Back: «Undo do-not-put-away» at the order.', 'taxmod-stock'),
                'seteinlagern' => __('Set put away: the head lot with value 0, per row a sub-lot «from set» with the price per piece. Back: «Undo» at the order item or «Change set» at the set.', 'taxmod-stock'),
                'setaendern'   => __('Set back in goods in: change the content and put away again; the price per piece is recalculated.', 'taxmod-stock'),
                'zuordnen'  => __('Assignment saved: material and storage place stay, nothing booked in yet.', 'taxmod-stock'),
                'kopiezuweisen' => __('Copied and assigned: the new material carries the data of the chosen one and the order item\'s source; change what differs in the dialog. Back: «Reset» in the row, then delete the copy.', 'taxmod-stock'),
                /* translators: %d: number of purchases */
                'sammelnichteinlagern' => sprintf(_n('%d order item closed without stock, the reason is at the order item.', '%d order items closed without stock, the reason is at each order item.', count($result), 'taxmod-stock'), count($result)),
                'wareneingangzurueck' => $this->unbookedText($undone),
                /* translators: %d: number of purchases */
                'angekommen' => sprintf(_n('Arrived: %d order item is now under «Arrived».', 'Arrived: %d order items are now under «Arrived».', count($arrivedPick), 'taxmod-stock'), count($arrivedPick)),
                'nichtangekommen' => sprintf(_n('%d order item is in transit again.', '%d order items are in transit again.', count($arrivedPick), 'taxmod-stock'), count($arrivedPick)),
                'bilduebernehmen' => __('Image taken over: it is now also at the material.', 'taxmod-stock'),
                /* translators: %d: number of changes the modeller applied */
                default     => sprintf(__('Booked: %d changes in one step.', 'taxmod-stock'), count((array) ($result['applied'] ?? []))),
            });

            // Stefan 22.12.: after the notice, so the print service's answer stands beside it.
            if ($kind === 'eingangetiketten') {
                $this->printReceivedLabels(array_map('intval', (array) $result), false);
            }

            // D-1597: the new lots' labels are offered on the next Bestand page, never printed by themselves.
            if (in_array($kind, ['zerlegen', 'vereinzeln', 'demontieren', 'satzpacken'], true) && is_int($result)) {
                set_transient(self::SPLIT_LOTS . get_current_user_id(), $this->stock->lotsBroughtInBy($result), 10 * MINUTE_IN_SECONDS);
            }

            // D-1158: hung where it does not fit — done all the same, but said.
            $misfits = match ($kind) {
                'umhaengen'       => $this->stock->misfits([$rowPurchase], absint(((array) ($_POST['parent'] ?? []))[$rowPurchase] ?? 0)),
                'orteverschieben' => $this->stock->misfits(array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))), absint($_POST['children_parent'] ?? 0)),
                'ort'             => $this->stock->fitsNew(absint($_POST['place_type'] ?? 0), absint($_POST['new_parent'] ?? 0)) === false ? [0] : [],
                default           => [],
            };

            if ($misfits !== []) {
                $info = $this->stock->fitLevelOf(absint($kind === 'ort' ? ($_POST['new_parent'] ?? 0) : ($kind === 'umhaengen' ? (((array) ($_POST['parent'] ?? []))[$rowPurchase] ?? 0) : ($_POST['children_parent'] ?? 0)))) === FitLevel::Info;
                Notice::remember($info ? 'info' : 'warning', __('Done, but: the outer dimension does not fit into the inner dimension of the place above (fit calculation of its place type).', 'taxmod-stock'));
            }

            // e2e 07.12.: a receipt whose Bezug could not reserve it says so — booked all the same, the goods stay free.
            $missed = [];

            foreach (in_array($kind, ['wareneingang', 'positioneinlagern'], true) && is_array($result) ? (isset($result['unreserved']) ? [$result] : array_filter($result, 'is_array')) : [] as $one) {
                foreach ((array) ($one['unreserved'] ?? []) as $miss) {
                    $missed[] = '#' . (int) $miss['reference'] . ': ' . Messages::of($miss['error']);
                }
            }

            if ($missed !== []) {
                /* translators: %s: Bezug ids with the reason */
                Notice::remember('warning', sprintf(__('Put away, but not reserved (%s). The goods are free in stock; reserve them in staging if needed.', 'taxmod-stock'), implode('; ', $missed)));
            }

            // Stefan 22.12.: ticked order items whose lots lie nowhere any more (consumed, sold) are left out of the transfer — said.
            if ($kind === 'eingangsammelumbuchen' && $this->leftOut !== []) {
                /* translators: %s: order item ids */
                Notice::append('warning', sprintf(__('Left out, no lot of theirs lies in stock any more: %s.', 'taxmod-stock'), '#' . implode(', #', $this->leftOut)));
            }

            // F59 (Earth 22.12.): ticked order items without a material are left out of «Put away ticked» — said, never silent.
            if ($kind === 'wareneingang' && $this->leftOut !== []) {
                /* translators: %s: order item ids */
                Notice::append('warning', sprintf(__('Left out without a material: %s — choose one in the row, then put away.', 'taxmod-stock'), '#' . implode(', #', $this->leftOut)));
            }

            if ($kind === 'wareneingang' && $this->priceLeftOut !== []) {
                set_transient(self::PRICE_REFUSED . get_current_user_id(), $this->priceLeftOut, 5 * MINUTE_IN_SECONDS);
                /* translators: %s: order item ids */
                // Ablauf-Test 23.12. (S09): the ids alone made him search the rows — named as «#id name», as the dialog does (F59).
                Notice::append('warning', sprintf(__('Left out for the price check: %s — check the price, tick «Price is right», then put away.', 'taxmod-stock'), $this->namedPurchases($this->priceLeftOut)));
            }

            if ($kind === 'wareneingang') {
                $this->reportReceipt($this->receiptBooked);
            }

            // Zwischenlauf 4: what the shop could not give the new material is said, not swallowed.
            if ($kind === 'materialanlegen' && $this->partNote !== '') {
                Notice::append('warning', $this->partNote);
            }

            // F33, Stefan 17.12. «ein Häkchen setzen, Etikett drucken»: ticked, the new lots' labels go to the print service as the print button would.
            if ($kind === 'wareneingang' && ! empty($_POST['print_labels'])) {
                // Read afresh: the lots were written by the booking just now, after this page read its books.
                (new self(new StockService()))->printReceivedLabels(array_keys($this->receiptChoices()));
            }

            // Stefan 30.12.: the row's «Put away» asks for the label too ({@see self::storeRowButton()}).
            if ($kind === 'positioneinlagern' && $rowPurchase > 0 && ! empty($_POST[self::STORE_PRINT])) {
                (new self(new StockService()))->printReceivedLabels([$rowPurchase]);
            }

            $open = $kind === 'zuordnen' ? (int) array_key_first(array_filter(array_map('absint', (array) ($_POST['newgroup'] ?? [])))) : ($kind === 'kopiezuweisen' && count($arrivedPick) === 1 ? $arrivedPick[0] : 0);
            $back = match ($kind) {
                'verschieben'  => ['material', ['thing' => $thing, 'view' => 'daten']],
                'kopieren'     => ['material', ['thing' => $copy, 'view' => 'bearbeiten']],
                'materialanlegen' => ['material', ['thing' => $copy, 'view' => 'bearbeiten']],
                'neuevariante' => ['material', ['thing' => $copy, 'view' => 'bearbeiten']],
                'variantegruppe', 'varianteloesen', 'gruppeaufloesen' => ['material', ['thing' => $thing, 'view' => 'daten']],
                'lager'        => ['material', ['thing' => $thing, 'view' => 'lager']],
                'extras'       => ['material', ['thing' => $thing, 'view' => 'extras']],
                'quellen'      => ['material', ['thing' => $thing, 'view' => 'einkauf']],
                'umbuchen', 'storno', 'verbrauchstorno', 'inventurstorno', 'sammelstorno', 'zerlegen', 'vereinzeln', 'demontieren', 'satzpacken' => ['material', ['thing' => $thing, 'view' => 'bestand']],
                'materialwechsel', 'sammelmaterialwechsel' => ['material', ['thing' => absint($_POST['material'] ?? 0), 'view' => 'bestand']],
                'reservierungensammelstorno' => ['reservierungen', []],
                'reservieren', 'reservierungstorno' => sanitize_key((string) ($_POST['back'] ?? '')) === 'bestand' && $thing > 0
                    ? ['material', ['thing' => $thing, 'view' => 'bestand']] : ['reservierungen', []],
                // Stefan 30.12.: «Copy similar material» and «Duplicate and adapt» go back to the goods receipt, the copy's dialog open.
                'positioneinlagern', 'eingangumbuchen', 'eingangsammelumbuchen', 'eingangetiketten', 'wareneingang', 'aufteilen', 'zuordnen', 'kopiezuweisen', 'nichteinlagern', 'einlagern', 'sammelnichteinlagern', 'wareneingangzurueck', 'angekommen', 'nichtangekommen', 'bilduebernehmen', 'seteinlagern', 'bestellungprivat' => ['wareneingang', ['order' => absint($_POST['order'] ?? 0)]],
                'setaendern'   => ['wareneingang', ['order' => (int) ($reopened['order'] ?? 0), 'set' => (int) ($reopened['purchase'] ?? 0)]],
                'platzart'     => ['platzarten', array_filter(['typ' => (int) (((array) ($result['refs'] ?? []))['art'] ?? 0)])],
                'artkopieren'  => ['platzarten', array_filter(['typ' => $copy])],
                'artloeschen'  => ['platzarten', []],
                'artarchivieren', 'artaktivieren' => ['platzarten', array_filter(['typ' => $rowPurchase])],
                'materialloeschen' => ['material', []],
                'gruppeanlegen' => ['gruppenbestand', array_filter(['group' => $copy])],
                'umhaengen', 'orteverschieben', 'ort', 'ortreservieren', 'freigeben', 'gebindereservieren', 'ortarchivieren', 'ortaktivieren' => ['lagerstruktur', []],
                'reihenfolge'  => ['lagerstruktur', ['ort' => absint($_POST['place'] ?? 0)]],
                'inventurzu', 'inventurauf', 'inventurensammelzu', 'inventurensammelauf' => ['inventuroffen', []],
                // D-1650, his word 2026-12-02 «guck mal da landet er nach der inventur buchung»: the head's count stays on its
                // material, the mass count on its own form.
                'inventur'     => $thing > 0 ? ['material', ['thing' => $thing, 'view' => 'bestand']] : ['inventur', []],
                'platzinventur' => ['inventur', ['platz' => absint($_POST['place'] ?? 0)]],
                default        => ['material', $thing > 0 ? ['thing' => $thing, 'view' => 'bestand'] : []],
            };
        } catch (\Taxmod\Core\Exception\ConcurrentChange $conflict) {
            // A busy lock of a booking is not this form's conflict.
            if ($kind !== 'lager') {
                throw $conflict;
            }

            // A22 (D-1148): somebody saved the Lager record since this form was drawn — nothing written, the input kept for the dialog.
            $failed = true;
            $back   = ['material', ['thing' => $thing, 'view' => 'lager', self::CONFLICT => $this->keepLagerInput()]];
        } catch (StockError $e) {
            $failed = true;
            Notice::remember('error', Messages::of($e));
            // e2e 10.12.: «Einlagern» refused for «Preis stimmt» came back without a word he could see — the row says it too.
            if ($e->reason === 'price_unconfirmed' && preg_match_all('/#(\d+)/', $e->detail, $refused) > 0) {
                set_transient(self::PRICE_REFUSED . get_current_user_id(), array_map('intval', $refused[1]), 5 * MINUTE_IN_SECONDS);
                $open = 0;
                $jump = '#taxmod-stock-purchase-' . $refused[1][0];
            }
            // Stefan 22.12.: «Put away ticked» refused as a whole shows its error log too — nothing booked, each row with its reason.
            if ($kind === 'wareneingang' && in_array($e->reason, ['price_unconfirmed', 'purchase_without_thing'], true)) {
                if ($e->reason === 'price_unconfirmed' && $this->priceLeftOut === []) {
                    $this->priceLeftOut = array_map('intval', $refused[1] ?? []);
                }
                $this->reportReceipt(0);
            }
            $back = match ($kind) {
                'positioneinlagern', 'eingangumbuchen', 'eingangsammelumbuchen', 'eingangetiketten', 'wareneingang', 'zuordnen', 'kopiezuweisen', 'nichteinlagern', 'einlagern', 'sammelnichteinlagern', 'wareneingangzurueck', 'angekommen', 'nichtangekommen', 'bilduebernehmen', 'bestellungprivat' => ['wareneingang', ['order' => absint($_POST['order'] ?? 0)]],
                'platzart'          => ['platzarten', []],
                'artkopieren', 'artloeschen' => ['platzarten', array_filter(['typ' => $rowPurchase])],
                'materialloeschen'  => ['material', ['thing' => $thing, 'view' => 'daten']],
                'materialstilllegen', 'materialaktivieren' => ['material', ['thing' => $thing, 'view' => 'daten']],
                'sammelstilllegen', 'sammelaktivieren', 'sammelfeldsetzen' => ['material', []],
                'gruppeanlegen'     => ['gruppenbestand', array_filter(['group' => absint($_POST['group'] ?? 0)])],
                'materialanlegen'   => ['gruppenbestand', array_filter(['group' => absint($_POST['group'] ?? 0)])],
                'umhaengen', 'orteverschieben', 'ort', 'ortreservieren', 'freigeben', 'reihenfolge', 'gebindereservieren' => ['lagerstruktur', []],
                'inventurzu', 'inventurauf', 'inventurensammelzu', 'inventurensammelauf' => ['inventuroffen', []],
                'aufteilen'         => ['wareneingang', ['order' => absint($_POST['order'] ?? 0), 'split' => absint($_POST['purchase'] ?? 0)]],
                'seteinlagern'      => ['wareneingang', ['order' => absint($_POST['order'] ?? 0), 'set' => absint($_POST['purchase'] ?? 0)]],
                'setaendern'        => ['material', ['thing' => $thing, 'view' => 'bestand']],
                'quellen'           => ['material', ['thing' => $thing, 'view' => 'einkauf']],
                'extras'            => ['material', ['thing' => $thing, 'view' => 'extras']],
                'lager', 'umbuchen', 'storno', 'verbrauchstorno', 'inventurstorno', 'sammelstorno', 'zerlegen', 'vereinzeln', 'demontieren', 'satzpacken', 'materialwechsel', 'sammelmaterialwechsel' => ['material', ['thing' => $thing, 'view' => $kind === 'lager' ? 'lager' : 'bestand']],
                'postenumbuchen', 'postenheim', 'postenausbuchen', 'postenreservieren' => ['material', $thing > 0 ? ['thing' => $thing, 'view' => 'bestand'] : []],
                // D-1073: refused because values would fall — named, nothing moved (his doubt 2026-11-01: «das verschieben ist problematisch»).
                'verschieben'       => ['material', ['thing' => $thing, 'view' => 'daten']],
                // Earth r83: refused on the page «Verbrauch buchen», it opens again with its lot, material and place — not empty.
                'verbrauch'         => ['verbrauch', $this->consumptionAgain($thing)],
                'kopieren'          => ['material', ['thing' => $thing, 'view' => 'daten']],
                'neuevariante', 'variantegruppe', 'varianteloesen', 'gruppeaufloesen' => ['material', ['thing' => $thing, 'view' => 'daten']],
                'reservierungensammelstorno' => ['reservierungen', []],
                'reservieren', 'reservierungstorno' => sanitize_key((string) ($_POST['back'] ?? '')) === 'bestand' && $thing > 0
                    ? ['material', ['thing' => $thing, 'view' => 'bestand']] : ['reservierungen', []],
                'inventur'          => $thing > 0 ? ['material', ['thing' => $thing, 'view' => 'bestand']] : ['inventur', []],
                'platzinventur'     => ['inventur', ['platz' => absint($_POST['place'] ?? 0)]],
                'wertuebernehmen'   => ['material', ['thing' => $thing, 'view' => 'bestand']],
                'seriennummer'      => ['material', ['thing' => $thing, 'view' => 'bestand']],
                'charge'            => ['material', ['thing' => $thing, 'view' => 'bestand']],
                default             => [$kind, []],
            };
        }

        // D-1574: a list drawn on Stammdaten › Materialgruppen goes back there — after success and refusal alike, the notice is kept.
        if (($hosted = self::hostReturn((string) ($_POST[self::HOST_RETURN] ?? ''))) !== '') {
            wp_safe_redirect($hosted);
            exit;
        }

        // Stefan 30.12.: an act of the goods-in row on the order item's page goes back there — after success and refusal alike.
        if (in_array($kind, self::RECEIPT_KINDS, true) && ($own = self::returnUrl((string) ($_POST[self::PURCHASE_RETURN] ?? ''))) !== '') {
            wp_safe_redirect($own);
            exit;
        }

        // Stefan 2026-12-01: «Zerlegen» opened from another page (the Bereitstellung) goes back there; the new lots' labels wait on the material's Bestand.
        // F49 (Stefan 19.12.): «Neue Projektbox» opened on a project's page goes back there.
        // Stefan 02.01.2027 «beim Anlegen so ein Häkchen … Etikett drucken, standardmäßig getickt»: the new place's label goes to the
        // print service as its print button would (K box, O fixed place, by the print rule); the place stands either way.
        $placeLabel = null;

        if ($kind === 'ort' && ! ($failed ?? false) && ! empty($_POST[self::PLACE_PRINT]) && ($made = (int) ($result['refs']['ort'] ?? 0)) > 0) {
            $placeLabel = (new self(new StockService()))->printNewPlaceLabel($made);

            if (self::returnUrl((string) ($_POST['origin'] ?? '')) === '') {
                Notice::append($placeLabel[0], $placeLabel[1]);
            }
        }

        if (in_array($kind, ['zerlegen', 'ort'], true) && ! ($failed ?? false) && ($origin = self::returnUrl((string) ($_POST['origin'] ?? ''))) !== '') {
            // Stefan 02.01.2027 «neue Projektbox im Fertigungsauftrag wird nicht gleich dem Gebinde zugeordnet»: the opener learns
            // the new box, with what it gave the dialog, and takes it (the production sets it as the order's box).
            if ($kind === 'ort' && ($place = (int) ($result['refs']['ort'] ?? 0)) > 0 && ($context = sanitize_text_field(wp_unslash((string) ($_POST['box_context'] ?? '')))) !== '') {
                do_action(\TaxmodStock\WordPress\Plugin::PROJECT_BOX_CREATED, $place, absint($_POST['project'] ?? 0), $context);
            }

            // The opener's page shows its own notices: a label that did not print is said there as its error («err»).
            if ($placeLabel !== null && $placeLabel[0] !== 'success') {
                $origin = add_query_arg('err', rawurlencode(__('Project box created.', 'taxmod-stock') . ' ' . $placeLabel[1]), $origin);
            }

            wp_safe_redirect($origin);
            exit;
        }

        // D-1377, his word 2026-11-15 «nach ausbuchen des verbrauch sollte der zurück springen woher er kam»: a booking goes back
        // to where its form was opened; without that, to where it always went.
        // Earth r80 (1.9.21): a refused «Ausbuchen» of a row's dialog went to the page «Verbrauch buchen», away from the row and
        // without its words — it goes back to the dialog's page too, where the error waits.
        if (in_array($kind, self::RETURNING, true) && (! ($failed ?? false) || ($kind === 'verbrauch' && isset($_POST[self::IN_DIALOG]))) && ($return = self::returnUrl((string) ($_POST['return'] ?? ''))) !== '') {
            wp_safe_redirect($return);
            exit;
        }

        // D-1090: the split pages go back to the place that was open.
        $returnTab = sanitize_key((string) ($_POST['return_tab'] ?? ''));

        if (in_array($returnTab, ['lagerorte', 'lagerstruktur'], true)) {
            $back = [$returnTab, array_filter(['ort' => in_array($kind, ['ortkopieren', 'ortloeschen'], true) ? $copy : absint($_POST['return_ort'] ?? 0)])];
        }

        // An Umbuchung started in the material list goes back to that very list, search and page included.
        $last = $returnTab === self::BACK_TO_LIST ? get_transient(self::LAST_LIST . get_current_user_id()) : false;

        if (is_string($last) && $last !== '') {
            wp_safe_redirect($last);
            exit;
        }

        // Stefan 22.12. (an empty page after «Set einlagern»): a set put away, or a bundle split, goes back to the goods receipt
        // with its notice, wherever its form was opened; refused, it stays on its form.
        if (in_array($kind, ['seteinlagern', 'aufteilen'], true) && ! ($failed ?? false)) {
            $fromCockpit = true;
        }

        // D-1440: the one table of «Angekommen» stays the list it was; no order's own view opens.
        if ($fromCockpit && $multi) {
            wp_safe_redirect(InboundPage::url(['tab' => sanitize_key((string) ($_POST['stage'] ?? '')) ?: \TaxmodStock\Core\InboundStage::Arrived->value]) . ($jump ?? ''));
            exit;
        }

        if ($fromCockpit) {
            // His word 2026-11-29 «manchmal … springt die gui zu der position im anderen status und manchmal nicht. das sollte konsistent
            // sein»: after every act the order stays in the stage its form stood in, while something is still there (D-1411); the
            // notice says where the purchases went. Only an order with nothing left there moves to where it stands now.
            $stay = sanitize_key((string) ($_POST['stage'] ?? ''));
            $to   = InboundPage::orderUrl(absint($_POST['order'] ?? 0), \TaxmodStock\Core\InboundStage::tryFrom($stay) !== null ? $stay : \TaxmodStock\Core\InboundStage::Arrived->value);
            wp_safe_redirect(($open > 0 ? add_query_arg('material', $open, $to) : $to) . ($jump ?? ''));
            exit;
        }

        // Plan 2.0 B3: «Ablegen» stays on «Unterwegs», success or refusal.
        if ($kind === 'ablegen') {
            wp_safe_redirect(UnderwayPage::url());
            exit;
        }

        // Stefan 23.12. 12:18: an act on a material opened from «Bestand» comes back with the menu still on «Bestand».
        $stayInStock = $back[0] === 'material' && str_contains((string) wp_get_referer(), self::ASKS_STOCK . '=1') ? [self::ASKS_STOCK => '1'] : [];
        wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'tab' => $back[0]] + $back[1] + $stayInStock + ($open > 0 ? ['material' => $open] : []), admin_url('admin.php')) . ($jump ?? ''));
        exit;
    }

    /**
     * Load time 22.12.: the list «← Zur Liste» comes back to, written only when it changed or half its day is gone — before, every
     * view of the material list wrote two options (value and timeout), 2 × 15 ms on Slot 4 and more live.
     */
    private static function keepLastList(string $url): void
    {
        $key     = self::LAST_LIST . get_current_user_id();
        $expires = (int) get_option('_transient_timeout_' . $key, 0);

        if (get_transient($key) === $url && $expires - time() > DAY_IN_SECONDS / 2) {
            return;
        }

        set_transient($key, $url, DAY_IN_SECONDS);
    }

    /**
     * D-997: the things the stock knows as one list; a group chosen adds the columns of its technical data, and a
     * row's details are its lots.
     */
    private function materialList(StockList $list, bool $branch = false, int $chosen = 0): string
    {
        $tab    = $branch ? 'gruppenbestand' : 'material';
        $s      = $this->stock->structure();
        $things = $this->stock->things();
        $all    = $things->all();
        // His screenshot 2026-11-19 05:47: on «Gruppenbestand» the group is the one the tree holds (kept per user), not only the address's.
        $group  = $branch && $chosen > 0 ? $chosen : absint($_GET['group'] ?? 0);

        // F26: «Neues Material» above every material list (Material, Gruppenbestand, Stammdaten › Materialgruppen).
        $create = $this->createDrawn ? '' : $this->newMaterialDialog($group);

        if ($all === []) {
            return ($create === '' ? '' : Bar::buttons([[$create]])) . '<p>' . esc_html__('No material yet. A stocktaking or a goods in brings the first.', 'taxmod-stock') . '</p>';
        }

        // D-1174: on «Gruppenbestand» the group holds the groups below it; their technical data differ, so no such columns.
        $within    = $branch && $group > 0 ? GroupStock::branch($this->stock->groupParents(), $group) : [];
        $technical = $group > 0 && ! $branch ? $this->technicalColumns($group) : [];
        // Plan 2.0 (Stefan 23.12.: «diese Felder, die zur Bildung der Beschreibung dienen … in eigenen Spalten»): with a group
        // chosen, the parts of its naming rule stand as columns of their own, in the rule's order, so the main values line up
        // and compare; the composed name then repeats them and starts hidden. The values are read below, once the rows are.
        $parts     = $group > 0 && ! $branch ? $this->stock->namePartsOf($group, [])['parts'] : [];
        $technical = array_diff_key($technical, $parts);
        $data      = $technical !== [] ? $this->stock->tableOf($group) : null;
        // D-1204: a picture per row, unless the Configuration has pictures in lists off.
        $images    = ListPage::showsImages();
        // D-1462: a picture has nothing to filter by; stock and minimum filter by number (2, >2, <2, 2-10).
        // Live-Check 7 (21.11.2026, 706 px beside the navigation): the picture gives way first where the list is narrow; under
        // «Spalten» it can be kept. The flag exists from Modeller 0.2.226 on.
        $narrow    = property_exists(ListColumn::class, 'secondary') ? ['secondary' => true] : [];
        $stockView = $branch || self::asksStock();
        // Plan 2.0: beside the naming columns the picture starts under «Spalten», so the values fit; the group stands between number
        // and name (Stefan 23.12. «Zwischen Nummer und Art»), by its last name, the whole path on pointing.
        // In «Bestand» with a category chosen its name stands in the head already; the group starts under «Spalten» there, so the
        // stock columns fit 1500 px (Koordinator 23.12.: «bei 1500 px nichts verdeckt»).
        $image     = $images ? [new ListColumn('image', __('Image', 'taxmod-stock'), ...['default' => $parts === [], 'width' => '56px', 'filterable' => false] + $narrow)] : [];
        $number    = new ListColumn('nr', __('No.', 'taxmod-stock'), fixed: true, width: '5em');
        $groupCol  = new ListColumn('group', __('Group', 'taxmod-stock'), ! ($stockView && $parts !== []));
        $nameCol   = new ListColumn('name', __('Material', 'taxmod-stock'), $parts === [], fixed: $parts === []);
        // Stefan 28.12. (Bestandsliste: «Materialnummer, Bild, Material, Gruppe»): in «Bestand» the number leads and the group
        // follows the name; under Stammdaten the order stays as above.
        $columns   = $stockView ? [$number, ...$image, $nameCol, $groupCol] : [...$image, $number, $groupCol, $nameCol];

        foreach ($parts as $relation => $name) {
            $columns[] = new ListColumn('p' . $relation, $name);
        }

        // Plan 2.0: the mixed list shows what every material has — Bauform, free/reserved/ordered, place, value per piece;
        // the group and the minimum stand under «Spalten».
        $forms     = $parts === [] && $s->hasField('thing_form');

        // Stefan 28.12. (Bestandsliste): in «Bestand» the Bauform starts under «Spalten».
        if ($forms) {
            $columns[] = new ListColumn('form', __('Package', 'taxmod-stock'), ! $stockView);
        }
        // D-1030: where it lies, by path and project — so a search for a project finds the parts in its box.
        // Live-Check 7: name, group and place share what the fixed columns leave — a share of their own overran 706 px.
        // Stefan 23.12. 12:17: under Stammdaten › Material the stock columns start hidden; reached from «Bestand» (and on
        // «Gruppenbestand») they show — each way with its own choice of columns.
        $columns[] = new ListColumn('places', __('Storage place', 'taxmod-stock'), $stockView);
        $position  = 0;

        foreach ($technical as $relation => $name) {
            // D-1054: every plain field of the group can be a column; the first four are the starting set.
            $columns[] = new ListColumn('f' . $relation, $name, $position++ < 4);
        }

        // Plan 2.0: «Bestand» is free plus reserved — under «Spalten»; «Frei» takes its red mark below the minimum.
        $columns[] = new ListColumn('stock', __('Stock', 'taxmod-stock'), false, width: '5.5em', number: true);
        // Stefan 28.12. («ein Kombifeld … Menge Schrägstrich frei»): one column «Menge / frei», ordered by what is free.
        $columns[] = new ListColumn('free', __('Quantity / free', 'taxmod-stock'), $stockView, width: '7em', number: true);
        $columns[] = new ListColumn('reserved', __('Reserved', 'taxmod-stock'), false, width: '5.5em', number: true);
        $columns[] = new ListColumn('ordered', __('Ordered', 'taxmod-stock'), false, width: '5.5em', number: true);
        // Stefan 28.12.: «Wert je Stück ist bei der Bestandsliste nicht wichtig» — under «Spalten» there too.
        $columns[] = new ListColumn('value', __('Value per piece', 'taxmod-stock'), false, width: '6em', number: true);
        // The head breaks «Mindest-bestand» at its syllables (modeller list style).
        $columns[] = new ListColumn('min', __('Minimum stock', 'taxmod-stock'), false, width: '6.5em', number: true);
        $listId    = ($branch ? 'stock-groupstock' : 'stock-material' . (self::asksStock() ? '-stock' : '')) . ($group > 0 ? '-' . $group : '');
        $view      = ListPage::view($listId, $columns, 'name');
        $groups    = [];
        $rows      = [];
        // D-1147: nothing is drawn until a search, a filter or a group asks for it, or «Alle anzeigen».
        $waits     = $branch ? $group === 0 : ListPage::waitsForSearch($view, $group > 0 || $list->filter !== '');

        // Load time 28.12. (Bestandsliste 5.7 s with a search for four rows): with a search, only the materials that can match are
        // read — the service scoped to them reads their lots, lines and Vorgänge along the references, not the whole book.
        $parentOf = $waits ? [] : $this->stock->variantParents();
        $scope    = $waits ? null : $this->searchScope($list->search, $all, $things, $parentOf);
        $stock    = $scope === null ? $this->stock : $this->stock->scopedToThings($scope);
        $ids      = $scope ?? array_keys($all);

        $packs = $waits ? [] : $this->stock->packsOf($ids);
        // Ladezeit (17.11.2026): a list waiting for a search draws no row, so it reads no book — before, every opening of
        // «Material» read every lot, line and transaction to show an empty list.
        $ledger = $waits ? null : $stock->ledger();
        $lager  = $waits ? null : $this->stock->table('lager');
        // D-1568: the search also finds a material by its other names («DB9», «Sub-D 9») — read once for all, never per row (CD-7).
        $aliases = $waits ? [] : ($scope === null ? $this->stock->fieldWords($ids, ['thing_aliases'])['thing_aliases'] ?? [] : $this->aliasesRead);

        // F42 step 2: retired materials stand only under the filter «Retired», and only they.
        $retired = $waits ? [] : $this->stock->retiredThings();
        $asksRetired = $list->filter === StockList::RETIRED;

        // Plan 2.0: the naming parts, the Bauform, what is reserved and ordered and the value per piece — each read once for
        // the whole list (CD-7), only when rows are drawn.
        $members  = $waits ? [] : array_values(array_filter($ids, static fn (int $id): bool => $group <= 0 || $things->nodeOf($id) === $group || $branch));
        $partOf   = $parts === [] || $members === [] ? [] : $this->stock->namePartsOf($group, $members)['values'];
        // Load time 28.12. (5.7 s): the Bauform, what is ordered and the value per piece are read only where their column shows.
        $shows    = array_flip(array_map(static fn (ListColumn $column): string => $column->key, $view->visible()));
        $formOf   = $forms && $members !== [] && isset($shows['form']) ? ($scope === null ? $this->formNames($members) : array_intersect_key($this->formsRead, array_flip($members))) : [];
        $reserved = $waits ? [] : $stock->reservedByThing();
        $ordered  = $waits || ! isset($shows['ordered']) ? [] : $stock->orderedByThing();
        $values   = $members === [] || ! isset($shows['value']) ? [] : $stock->valuePerPieceByThing($members);
        $numeric  = [];

        foreach (array_keys($parts) as $relation) {
            $numeric[$relation] = \TaxmodStock\Core\KeyValue::numeric(array_map(static fn (array $one): string => (string) ($one[$relation] ?? ''), $partOf));
        }

        foreach ($waits ? [] : $ids as $id) {
            if (isset($retired[$id]) !== $asksRetired) {
                continue;
            }

            $node = $things->nodeOf($id);

            if ($node !== null) {
                $groups[$node] ??= $this->stock->path($node);
            }

            if ($branch ? ! isset($within[$node ?? 0]) : $group > 0 && $node !== $group) {
                continue;
            }

            assert($ledger !== null && $lager !== null);
            $record = $things->lagerOf($id);
            $min    = $record === null ? null : $lager->first($record, $s->field('lager_min'));
            $stock  = $ledger->stockOf($id);
            $name   = $things->word($id);
            // His word 2026-11-05: «bei mehreren positionen den platz in der zusammenfassung weg lassen».
            $at     = count(array_unique(array_column($this->heldAt($id, $ledger), 1))) > 1 ? [] : $this->placesOf($id, $ledger);
            $cells  = ['nr' => (string) $id, 'name' => $name, 'group' => $node === null ? '' : $groups[$node], 'places' => implode('; ', $at)];
            $order  = [];

            foreach (array_keys($parts) as $relation) {
                $cells['p' . $relation] = (string) ($partOf[$id][$relation] ?? '');
                $size                   = $numeric[$relation] ? \TaxmodStock\Core\KeyValue::size($cells['p' . $relation]) : null;
                // B13: by size where the column holds numbers, a value without one after them.
                $order['p' . $relation] = $numeric[$relation] ? ($size ?? PHP_FLOAT_MAX) : mb_strtolower($cells['p' . $relation]);
            }

            if ($forms) {
                $cells['form'] = (string) ($formOf[$id] ?? '');
            }

            $held     = (float) ($reserved[$id] ?? 0.0);
            $value    = $values[$id] ?? null;
            $cells   += ['free' => ListPage::number($stock) . ' / ' . ListPage::number(max(0.0, $stock - $held)), 'reserved' => ListPage::number($held), 'ordered' => ListPage::number((float) ($ordered[$id] ?? 0.0)),
                'value' => $value === null ? '' : DecimalText::shown(DecimalText::padded(DecimalText::stored($value, 4), 2), \Taxmod\WordPress\Plugin::siteDecimalSeparator())];
            $order   += ['free' => max(0.0, $stock - $held), 'reserved' => $held, 'ordered' => (float) ($ordered[$id] ?? 0.0), 'value' => $value ?? -1.0];

            foreach (array_keys($technical) as $relation) {
                $cells['f' . $relation] = implode(', ', (array) $data?->all($id, $relation));
            }

            $rows[] = ['id' => $id, 'name' => $name, 'stock' => $stock, 'groupId' => $node ?? 0, 'placeIds' => $at, 'low' => $min !== null && $stock < (float) $min, 'words' => isset($aliases[$id]) ? [$aliases[$id]] : [],
                // Optional fields (Structure::OPTIONAL_FIELDS): a model without a base unit has none to group by.
                'unit' => $record === null || ! $s->hasField('lager_unit') ? '' : $lager->first($record, $s->field('lager_unit')) . '/' . ($s->hasField('lager_prefix') ? $lager->first($record, $s->field('lager_prefix')) : ''),
                'cells' => $cells + ['stock' => ListPage::number($stock) . (isset($packs[$id]) ? ' ' . $this->inPacks($packs[$id], $stock) : ''), 'min' => $min === null ? '' : (string) $min],
                'sort'  => $order + ['nr' => $id, 'stock' => $stock, 'min' => $min === null ? -1.0 : (float) $min,
                    // B13: a name that starts with a value orders by its size (1 Ω before 1 kΩ), the others by their words.
                    'name' => \TaxmodStock\Core\KeyValue::orderKey((string) preg_replace('/^#\d+( · )?/u', '', $name))]];
        }

        // D-1479: a parent stands as a row of its own with the sum of its variants' stock.
        $rows     = $this->withParentRows($rows, $parentOf, $technical, $groups, $things);

        if ($waits) {
            foreach ($things->nodes() as $node) {
                $groups[$node] ??= $this->stock->path($node);
            }
        }

        asort($groups, SORT_NATURAL | SORT_FLAG_CASE);

        // The preset filter (with stock, below minimum) stays the page's own; search, column filters and order are the list's.
        $shown   = self::variantsBeneath($view->apply((new StockList('', $list->filter))->apply($rows)), $parentOf);

        $visible = $view->visible();
        // His word 2026-11-22: «wenn ich im filter suche werden die positionen alle aufgeklappt» — a search keeps the rows closed;
        // only the setting «Automatisch aufklappen» opens them, and a single hit still opens its stock (self::asksStock()).
        $open    = $this->stock->viewSettings()->expanded('material');
        $url     = fn (array $change): string => $this->listUrl($tab, $list, $change + ['group' => $group > 0 ? (string) $group : '', ListPage::SHOW_ALL => ListPage::showsAll() ? '1' : '', 'f' => $view->filters(), 'orderby' => $view->orderBy === 'name' ? '' : $view->orderBy, 'order' => $view->descending ? 'desc' : '']);

        // «← Zur Liste» in the material view comes back to exactly this list (design 7.3) — kept before a single hit opens, so
        // «back» shows this list with its one row, not the one before.
        self::keepLastList($url(['paged' => absint($_GET['paged'] ?? 0) > 1 ? (string) absint($_GET['paged']) : '']));

        // D-1329, changed by D-1468: a search with exactly one hit opens that material only where it is chosen — in the
        // Grundeinstellungen, or by the person, whose choice wins. Otherwise the list stays with its one row. A search begun on
        // «Bestand» opens its single hit always (D-1581, his word 2026-11-20 20:23: «ich möchte den Bestand wissen»).
        if (! $branch && trim($list->search) !== '' && count($shown) === 1
            && (self::asksStock() || $this->stock->viewSettings()->opensSingleHit('material', SettingsPage::ownSingleHit()))) {
            $one = (int) reset($shown)['id'];

            return $this->openThing($one);
        }

        $html    = ($branch ? $this->groupTotals(array_values(array_filter($rows, static fn (array $row): bool => empty($row['parent'])))) : '') . $this->tools($tab, $list, [
            ['filter', $this->materialFilters(), $list->filter, __('Filter', 'taxmod-stock')],
            ...($branch ? [] : [['group', ['' => __('All groups', 'taxmod-stock')] + $groups, $group > 0 ? (string) $group : '', __('Group', 'taxmod-stock')]]),
        ], ['group' => $group > 0 ? (string) $group : '', self::ASKS_STOCK => self::asksStock() ? '1' : '', 'orderby' => $view->orderBy === 'name' ? '' : $view->orderBy, 'order' => $view->descending ? 'desc' : ''],
            __('Material, number, group …', 'taxmod-stock'), $waits ? sprintf(
            /* translators: %d: number of materials */
            _n('%d material in stock', '%d materials in stock', count($all), 'taxmod-stock'),
            count($all)
        ) : sprintf(
            /* translators: %d: number of materials */
            _n('%d material', '%d materials', count($shown), 'taxmod-stock'),
            count($shown)
        // Stefan 28.12. («neues Material ein Plus, aber warum eine extra Zeile?»): the «+» stands in the list's one bar.
        ), ($create === '' ? '' : '<div class="alignleft actions">' . $create . '</div>') . ListPage::filterToggle() . ListPage::columnMenu($listId, $view, $url([])), $this->bulkTransferAsk() + $this->bulkGroupAsk() + $this->bulkVariantsAsk() + $this->bulkReleaseVariantsAsk() + $this->bulkDissolveGroupsAsk() + $this->materialLabelsAsk() + $this->bulkRetireAsk($list->filter === StockList::RETIRED) + $this->bulkFieldAsk());
        $body    = $waits ? ($branch ? '<tr class="no-items"><td class="colspanchange" colspan="' . esc_attr((string) (count($visible) + 2)) . '">'
            . esc_html__('Choose a material group on the left: everything in it and in the groups below is shown.', 'taxmod-stock') . '</td></tr>'
            : ListPage::searchPrompt(count($visible), $url([ListPage::SHOW_ALL => '1']), count($all))) : ($shown === [] ? ($branch && $list->search === '' && $list->filter === ''
                ? '<tr class="no-items"><td class="colspanchange" colspan="' . esc_attr((string) (count($visible) + 2)) . '">' . esc_html__('No materials in this group and the groups below.', 'taxmod-stock') . '</td></tr>'
                : $this->noItems(count($visible))) : '');

        $paged  = absint($_GET['paged'] ?? 1);
        // D-1479: a parent and its variants count as one unit, so a page never separates them.
        $units  = self::units($shown);
        $page   = array_merge(...array_values(ListView::page($units, $paged, self::PER_PAGE)) ?: [[]]);
        $places = $page === [] ? [] : $this->stock->places();
        // Only the rows of this page, in one read (CD-7).
        $thumbs = $images ? ListPage::thumbnails($this->stock->titleImages(array_column($page, 'id'))) : [];
        $this->prefetchRowFacts(array_column($page, 'id'));
        $mayRelease = $parentOf !== [] && $this->stock->knowsJoinVariants() && current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA);
        // D-1794 (D-1611 «Zeile»): a material in a variant group carries the way back in its row; one read for the page.
        $inGroup    = current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA) ? $this->stock->liveGroups(array_column($page, 'groupId')) : [];

        // Plan 2.0: with the name hidden, the first naming part carries the link to the material — and, where a material has no
        // naming values (a name only typed), its name, so no row stands without one.
        $keys      = array_map(static fn (ListColumn $column): string => $column->key, $visible);
        $carrier   = in_array('name', $keys, true) ? '' : (string) (array_values(array_filter($keys, static fn (string $key): bool => self::isNamePart($key)))[0] ?? '');

        foreach ($page as $row) {
            $id    = $row['id'];
            // Stefan 23.12. 12:17 («für Bestand 'ne Bestandseinzelansicht»): from «Bestand» a row opens its material on the tab
            // «Bestand» — the same view, no second one.
            $link  = esc_url(self::thingUrl($id, $stockView ? 'bestand' : 'daten'));
            $cells = [];
            $typed = $carrier !== '' && array_filter(array_keys($parts), static fn (int $relation): bool => ($row['cells']['p' . $relation] ?? '') !== '') === [];

            foreach ($visible as $column) {
                $text    = $row['cells'][$column->key] ?? '';
                $cells[] = match (true) {
                    $column->key === $carrier && $typed => '<strong><a href="' . $link . '" class="taxmod-list-name" title="' . esc_attr((string) $row['name']) . '">' . esc_html((string) $row['name'] === '' ? '—' : (string) $row['name']) . '</a></strong>',
                    $column->key === $carrier => '<a href="' . $link . '" class="taxmod-list-name" title="' . esc_attr($text) . '">' . self::keyValueCell($text) . '</a>',
                    self::isNamePart($column->key) => self::keyValueCell($text),
                    default => null,
                } ?? match ($column->key) {
                    // Nacht-Review 12.12. (Bild-Link ohne Tooltip): the picture's link says where it leads.
                    'image' => ($thumbs[$id] ?? '') === '' ? '' : '<a href="' . $link . '" title="' . esc_attr((string) $row['name']) . '" aria-label="' . esc_attr((string) $row['name']) . '">' . $thumbs[$id] . '</a>',
                    'nr'    => '<a id="taxmod-stock-row-' . esc_attr((string) $id) . '" href="' . $link . '">' . esc_html($text) . '</a>',
                    // Plan 2.0 (Stefan 23.12.: «der bricht ja um in den ersten Feld»): the name keeps one line, the whole of it on pointing.
                    'name'  => '<strong><a href="' . $link . '" class="taxmod-list-name" title="' . esc_attr($text) . '">' . esc_html($text === '' ? '—' : $text) . '</a></strong>',
                    'stock', 'free' => '<span class="taxmod-key-number' . ($row['low'] ? ' taxmod-error taxmod-semibold' : '') . '">' . esc_html($text) . '</span>',
                    'reserved', 'ordered', 'value' => '<span class="taxmod-key-number">' . esc_html($text === '' ? '—' : $text) . '</span>',
                    // His word 2026-11-20 20:23: «ich kann nicht zu dem Platz springen. Oder … zu der Gruppe».
                    'group'  => ($row['groupId'] ?? 0) > 0 && $text !== '' ? '<span class="taxmod-nowrap" title="' . esc_attr($text) . '">' . \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => self::PAGE, 'tab' => 'material', 'group' => $row['groupId']], admin_url('admin.php')), self::lastOfPath($text)) . '</span>' : esc_html($text === '' ? '—' : $text),
                    'places' => ($row['placeIds'] ?? []) === [] ? esc_html($text === '' ? '—' : $text) : implode('; ', array_map(
                        // Stefan 28.12. («Lagerort kürzer, nur den letzten»): the last place by name, the whole path on pointing.
                        static fn (int $place, string $path): string => \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => self::PAGE, 'tab' => 'lagerorte', 'ort' => $place], admin_url('admin.php')), self::lastOfPath($path), title: $path),
                        array_keys($row['placeIds']), $row['placeIds'])),
                    default => esc_html($text === '' ? '—' : $text),
                };
            }

            // His wish 2026-11-03: «vielleicht könnte man den button umbuchen schon hier anzeigen» — one lot at one place
            // moves straight from the row; with more, each lies in the details below with its own «Umbuchen».
            $held  = $ledger === null ? [] : $this->heldAt($id, $ledger);
            // His screenshot 2026-11-21 17:14: with more lots the square stays, locked, so every row's actions line up (D-1511 rule 3).
            $move  = match (true) {
                count($held) === 1 => $this->transferDialog($id, $held[0][0], $held[0][1], $held[0][2], $places, 0, true) . ' ',
                // Stefan 03.12. «auch klappt die umbuchung bei mehreren positionen nicht»: with more lots the row moves all of them to
                // one place — the same booking as the bulk «Bestand an anderen Lagerort …» for this one material.
                count($held) > 1 => $this->wholeTransferDialog($id, $held, $places) . ' ',
                default => '',
            };
            // D-1147: the lots are drawn when the row opens, not with the list.
            // His wish 2026-11-06: «druck button pro positon» — the material label from the row; the modeller reads the
            // material's own words when it prints, so the rows cost no query each.
            $print = $this->materialLabel($id, (string) ($row['cells']['name'] ?? ''));
            // D-1765, Prüftor 13.12. (D-1611 «Zeile»): a variant's row carries its way back out of the group.
            $move  = (isset($parentOf[$id]) && $mayRelease ? $this->releaseVariantDialog($id, '-list') . ' ' : '')
                . (isset($inGroup[(int) ($row['groupId'] ?? 0)]) ? $this->dissolveGroupDialog($id, '-list') . ' ' : '') . $move;
            // D-1462: the row carries what the search looked at, so the head narrows by the same words.
            $body .= ListPage::row(self::BULK_FORM, (string) $id, $cells, $move . ($print === '' ? '' : $print . ' ') . ListPage::iconButton('visibility', __('Open', 'taxmod-stock'), html_entity_decode($link)), ListPage::lazyDetails(self::DETAILS_MATERIAL, ['thing' => $id]), $open, ListView::searched($row));
        }

        // D-1462: every hit on this page — the head narrows and sorts it without asking again.
        // His screenshot 2026-11-21 17:14: four icon squares at most (open details, Umbuchen, print, open), not the 21em default;
        // Live-Check 7: all four are squares now, 10.5em holds them.
        return $html . \Taxmod\WordPress\Admin\Table::list(ListPage::heads($view, $url), $body, ListPage::filterRow(self::FILTER_FORM, $view), ! $waits && ListView::onePage(count($units), self::PER_PAGE), self::MATERIAL_ACTIONS)
            . ListPage::pagination(count($units), $paged, self::PER_PAGE, $url);
    }

    /** Plan 2.0 (Material-Liste): a column of one part of the name rule — «p» and its relation, not «places». */
    private static function isNamePart(string $key): bool
    {
        return preg_match('/^p\d+$/', $key) === 1;
    }

    /**
     * The materials with something left at one of these places — read along the references ({@see StockService::ledgerAt()});
     * that ledger may hold other lots of the node too, so only those lying here count.
     *
     * @param list<int> $places
     * @return list<int>
     */
    private function thingsLyingAt(array $places): array
    {
        $ledger = $this->stock->ledgerAt($places);
        $wanted = array_flip($places);
        $out    = [];

        foreach ($ledger->things() as $thing) {
            foreach ($ledger->lotsOf($thing) as $lot) {
                if (array_intersect_key(array_filter($ledger->placesOf($lot), static fn (float $q): bool => $q > 0.0), $wanted) !== []) {
                    $out[] = $thing;
                    break;
                }
            }
        }

        return $out;
    }

    /** @var array<int, string> the other names read for {@see searchScope()}, kept for the rows (one read, CD-7) */
    private array $aliasesRead = [];

    /** @var array<int, string> the Bauform names read for {@see searchScope()}, kept for the rows (one read, CD-7) */
    private array $formsRead = [];

    /**
     * Load time 28.12.: the materials a search can match ({@see SearchFirst}) — by number, name, group path and other names, or by
     * the path of a place they lie at, or by their Bauform; null without a search, and null where a word is a number (it may
     * stand in a quantity or a value, which only the book knows) — then the whole list is read as before.
     *
     * @param array<int, mixed> $all
     * @param array<int, int>   $parentOf
     * @return list<int>|null
     */
    private function searchScope(string $search, array $all, \TaxmodStock\Core\Things $things, array $parentOf): ?array
    {
        $words = array_values(array_filter(preg_split('/\s+/u', trim(\Taxmod\Core\Listing\Wildcard::canonical($search))) ?: [], static fn (string $word): bool => $word !== ''));

        // Prüftor 28.12. (#856): a word that is a number may be a quantity or a value — the narrow read would miss its row.
        if ($words === [] || array_filter($words, static fn (string $word): bool => preg_match('/^[\d.,\/*?+-]+$/u', $word) === 1) !== []) {
            return null;
        }

        $this->aliasesRead = $this->stock->fieldWords(array_keys($all), ['thing_aliases'])['thing_aliases'] ?? [];
        // Prüftor 28.12. (#856): the Bauform is a column of the list since D-1857, so the search finds it here too.
        $this->formsRead   = $this->stock->structure()->hasField('thing_form') && $this->wordNamesAForm($words) ? $this->formNames(array_keys($all)) : [];
        $paths             = [];
        $texts             = [];

        foreach (array_keys($all) as $id) {
            $node        = $things->nodeOf($id);
            $paths[$node ?? 0] ??= $node === null ? '' : $this->stock->path($node);
            $texts[$id]  = array_values(array_filter([(string) $id, $things->word($id), $paths[$node ?? 0], (string) ($this->aliasesRead[$id] ?? ''), (string) ($this->formsRead[$id] ?? '')]));
        }

        return SearchFirst::candidates($words, $texts, $this->stock->places(), $this->thingsLyingAt(...),
            \Taxmod\Core\Listing\Wildcard::matches(...), $parentOf);
    }

    /**
     * Load time 29.12. (search 2.9 s live): the Bauform of every material is read only where a word of the search can be one —
     * the names of the Bauform tree are a handful, the values a read over all materials. A Bauform that is no node of a tree
     * (the field points at records) cannot be told apart this way, so then it is read as before.
     *
     * @param list<string> $words
     */
    private function wordNamesAForm(array $words): bool
    {
        $door  = \Taxmod\WordPress\ModelDoor::shared();
        $names = array_column($door->tree($door->targetOf($this->stock->structure()->field('thing_form'))), 'name');

        if ($names === []) {
            return true;
        }

        foreach ($words as $word) {
            foreach ($names as $name) {
                if (\Taxmod\Core\Listing\Wildcard::matches((string) $name, $word)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Stefan 28.12. (the Bauform showed «149000108992»): the Bauform of these materials by its name — the field points at a node
     * of the Bauform tree, whose name the tree holds; the modeller's words where it points at a record instead. One read (CD-7).
     *
     * @param list<int> $things
     * @return array<int, string> material → Bauform name
     */
    private function formNames(array $things): array
    {
        $field  = $this->stock->structure()->field('thing_form');
        $tree   = $this->stock->tree();
        $values = \Taxmod\WordPress\ModelDoor::shared()->firstValuesOf($things, [$field]);
        $out    = [];
        $rest   = [];

        foreach ($values as $thing => $value) {
            $node = (int) ($value[$field] ?? 0);

            if (isset($tree[$node])) {
                $out[(int) $thing] = (string) $tree[$node]['name'];
            } elseif ($node > 0) {
                $rest[] = (int) $thing;
            }
        }

        return $out + ($rest === [] ? [] : $this->stock->fieldWords($rest, ['thing_form'])['thing_form'] ?? []);
    }

    /** Plan 2.0 (Material-Liste): the last name of a group's path — «Kondensatoren» of «Electronic Parts › Kondensatoren». */
    private static function lastOfPath(string $path): string
    {
        $parts = preg_split('/\s*[›▸>]\s*/u', $path) ?: [$path];

        return (string) end($parts);
    }

    /**
     * Plan 2.0 (Material-Liste): a key value with its number and unit apart, so the numbers of a column stand right under each
     * other and the units after them; a text stays as it is.
     */
    private static function keyValueCell(string $text): string
    {
        $parts = \TaxmodStock\Core\KeyValue::split($text);

        if ($text === '') {
            return '—';
        }

        return $parts === null ? '<span class="taxmod-nowrap">' . esc_html($text) . '</span>' : '<span class="taxmod-key-value"><span class="taxmod-key-number">' . esc_html($parts['number'])
            . '</span> <span class="taxmod-key-unit">' . esc_html($parts['unit']) . '</span></span>';
    }

    /**
     * D-1479: each parent of the variants listed as a row of its own, its stock the sum of theirs; a parent the stock knows
     * already only takes the sum. The names of new parents in one read (CD-7).
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, int>            $parentOf variant → parent
     * @param array<int, string>         $technical
     * @param array<int, string>         $groups
     * @return list<array<string, mixed>>
     */
    private function withParentRows(array $rows, array $parentOf, array $technical, array $groups, \TaxmodStock\Core\Things $things): array
    {
        $sums = [];
        $node = [];

        foreach ($rows as $row) {
            if (isset($parentOf[$row['id']])) {
                $parent        = $parentOf[$row['id']];
                $sums[$parent] = ($sums[$parent] ?? 0.0) + (float) $row['stock'];
                $node[$parent] ??= $things->nodeOf($row['id']);
            }
        }

        if ($sums === []) {
            return $rows;
        }

        foreach ($rows as $index => $row) {
            if (isset($sums[$row['id']])) {
                $rows[$index]['stock']          = $sums[$row['id']];
                $rows[$index]['cells']['stock'] = ListPage::number($sums[$row['id']]);
                $rows[$index]['sort']['stock']  = $sums[$row['id']];
                $rows[$index]['parent']         = true;
                unset($sums[$row['id']]);
            }
        }

        $names = $sums === [] ? [] : $this->stock->recordLabels(array_keys($sums));

        foreach ($sums as $parent => $stock) {
            $name   = $names[$parent] ?? '';
            $cells  = ['nr' => (string) $parent, 'name' => $name, 'group' => $groups[$node[$parent] ?? 0] ?? '', 'places' => ''];

            foreach (array_keys($technical) as $relation) {
                $cells['f' . $relation] = '';
            }

            $rows[] = ['id' => $parent, 'parent' => true, 'name' => $name, 'stock' => $stock, 'low' => false, 'words' => [], 'unit' => '',
                'cells' => $cells + ['stock' => ListPage::number($stock), 'min' => ''],
                'sort'  => ['nr' => $parent, 'stock' => $stock, 'min' => -1.0, 'name' => \TaxmodStock\Core\KeyValue::orderKey($name)]];
        }

        return $rows;
    }

    /**
     * D-1479: the variants of a parent shown stand indented right beneath it, in their own order; a variant whose parent is not
     * shown keeps its place.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, int>            $parentOf
     * @return list<array<string, mixed>>
     */
    private static function variantsBeneath(array $rows, array $parentOf): array
    {
        if ($parentOf === []) {
            return $rows;
        }

        $shown    = array_flip(array_map(static fn (array $row): int => (int) $row['id'], $rows));
        $beneath  = [];
        $out      = [];

        foreach ($rows as $row) {
            $parent = $parentOf[$row['id']] ?? 0;

            if ($parent > 0 && isset($shown[$parent])) {
                $row['cells']['name'] = '↳ ' . $row['cells']['name'];
                $row['beneath']       = true;
                $beneath[$parent][]   = $row;
            }
        }

        foreach ($rows as $row) {
            if (isset($beneath[$parentOf[$row['id']] ?? 0])) {
                continue;
            }

            $out[] = $row;

            foreach ($beneath[$row['id']] ?? [] as $variant) {
                $out[] = $variant;
            }
        }

        return $out;
    }

    /**
     * D-1479: the rows as units for paging — a variant drawn beneath its parent belongs to the parent's unit.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<list<array<string, mixed>>>
     */
    private static function units(array $rows): array
    {
        $units = [];

        foreach ($rows as $row) {
            if (! empty($row['beneath']) && $units !== []) {
                $units[count($units) - 1][] = $row;
            } else {
                $units[] = [$row];
            }
        }

        return $units;
    }

    /**
     * D-1174, his word 2026-11-05: «gruppen bestand auswahl aus material tax baum knoten wird alles angezeigt unter dem knoten» —
     * the material tree on the left (the modeller's node tree, fixed on the page), on the right everything in the chosen group
     * and the groups below it, in the material list's table with its lots opened lazily.
     */
    private function groupStock(StockList $list): string
    {
        $group  = absint($_GET['group'] ?? 0);
        $group  = isset($this->stock->tree()[$group]) ? $group : 0;
        $back   = add_query_arg(['page' => self::PAGE, 'tab' => 'gruppenbestand'], admin_url('admin.php'));

        // F21 (BAU-1), Stefan 17.12.2026: the tree over the whole width, a group opened over the whole width with «Zurück zum Baum».
        if ($group > 0) {
            $newGroup = $this->newGroupDialog($group);

            // F26: «Neues Material» beside «Neue Untergruppe», not under the group's properties.
            $newThing = $this->newMaterialDialog($group);
            $this->createDrawn = $newThing !== '';
            $bar      = array_values(array_filter([$newGroup, $newThing]));

            return $this->backToTree($back) . Screen::title($this->stock->path($group)) . ($bar === [] ? '' : Bar::buttons([$bar]))
                . $this->groupProperties($group) . $this->groupPreset($group) . $this->materialList($list, true, $group);
        }

        $pick = add_query_arg(['page' => self::PAGE, 'tab' => 'gruppenbestand', 'group' => '{id}'], admin_url('admin.php'));
        $tree = $this->stock->groupChooser('taxmod_stock_group', 0, '', $pick);

        return $tree === '' ? $this->materialList($list, true, 0)
            : $this->treeOverview(self::GROUP_TREE, __('Material groups', 'taxmod-stock'), $tree, '', __('Click a group to see everything in it and in the groups below.', 'taxmod-stock'));
    }

    /**
     * Stock questions (Stefan 19.12.2026, card «Ja, wie vorgeschlagen»): a group from the material tree, conditions on its
     * fields (e.g. «Bauform» SOP, a choice matching what lies below it) and the scopes — stock, the projects' parts lists,
     * wanted or ordered. One row per material. The question stands in the address, so it can be sent on.
     */
    private function stockQuery(): string
    {
        $group = absint($_GET['group'] ?? 0);
        $group = isset($this->stock->tree()[$group]) ? $group : 0;
        $base  = ['page' => self::PAGE, 'tab' => 'abfrage'];

        if ($group === 0) {
            $tree = $this->stock->groupChooser('taxmod_stock_query_group', 0, '', add_query_arg($base + ['group' => '{id}'], admin_url('admin.php')));

            return self::treeOverview(self::GROUP_TREE, __('Material groups', 'taxmod-stock'), $tree, '', __('Choose the group to ask about; the groups below it are included.', 'taxmod-stock'));
        }

        $fields = $this->stock->queryFields($group);
        $input  = is_array($_GET['q'] ?? null) ? array_map(static fn (mixed $v): string => sanitize_text_field(wp_unslash((string) (is_scalar($v) ? $v : ''))), $_GET['q']) : [];
        $scopes = StockQuery::scopes($_GET['scope'] ?? []);
        $asked  = isset($_GET['ask']);
        $rows   = [];

        foreach ($fields as $relation => $field) {
            $id      = 'taxmod-stock-query-' . $relation;
            $control = $field['op'] === 'fits'
                ? SelectMarkup::of('q[' . $relation . ']', array_map('strval', $field['options']), ($input[$relation] ?? '') === '' ? null : $input[$relation], attributes: ['id' => $id], nothingWord: __('any', 'taxmod-stock'))
                : ListPage::field(InputKind::Line, 'q[' . $relation . ']', $input[$relation] ?? '', ['id' => $id, 'size' => '20']);
            $rows[]  = ['label' => $field['name'], 'for' => $id, 'control' => $control,
                'hint' => $field['op'] === 'contains' ? __('Contains this text.', 'taxmod-stock') : ($field['op'] === 'fits' ? __('This value or one below it.', 'taxmod-stock') : '')];
        }

        $names = [StockQuery::SCOPE_STOCK => __('In stock', 'taxmod-stock'), StockQuery::SCOPE_PARTS => __('In the projects\' parts lists', 'taxmod-stock'), StockQuery::SCOPE_ORDERED => __('Wanted or ordered', 'taxmod-stock')];
        $ticks = '';

        foreach ($names as $key => $word) {
            if ($key === StockQuery::SCOPE_PARTS && ! $this->stock->knowsUsage()) {
                continue;
            }

            $ticks .= '<label>' . ListPage::field(InputKind::Tick, 'scope[]', $key, ['checked' => in_array($key, $scopes, true)]) . ' ' . esc_html($word) . '</label> ';
        }

        $rows[] = ['label' => __('Show material', 'taxmod-stock'), 'control' => $ticks, 'hint' => __('Nothing ticked: every material found.', 'taxmod-stock')];
        $hidden = '';

        foreach ($base + ['group' => (string) $group, 'ask' => '1'] as $name => $value) {
            $hidden .= '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
        }

        // Design-Nachtcheck 20.12.: «Ask» not blue at page level (G27, D-1683). Stefan 21.12. «gleiche Darstellung = gleicher
        // Baustein»: the question about one group is the modeller's record page — «Abfrage – <Gruppe>», the way back to the tree.
        $html = '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="taxmod-stock-query">' . $hidden
            . self::actForm($rows, ListPage::button(__('Ask', 'taxmod-stock'))) . '</form>';

        $this->openedScreen = __('Warehouse', 'taxmod-stock');
        $this->opened       = [
            'kind'      => __('Query', 'taxmod-stock'),
            'name'      => $this->stock->path($group),
            'back'      => add_query_arg($base, admin_url('admin.php')),
            'backLabel' => __('Back to the tree', 'taxmod-stock'),
            'details'   => $asked ? $html . $this->stockQueryResult($group, StockQuery::where($fields, $input), $scopes) : $html,
        ];

        return '';
    }

    /**
     * @param list<array{field: int, op: string, value: int|string}> $where
     * @param list<string> $scopes
     */
    private function stockQueryResult(int $group, array $where, array $scopes): string
    {
        $labels  = $this->stock->queryThings($group, $where);
        $figures = $this->stock->queryFigures(array_keys($labels));
        $usage   = $this->stock->usageOf(array_keys($labels));
        $found   = StockQuery::rows($labels, $figures['stock'], $figures['held'], $figures['ordered'], $usage, $scopes);
        $body    = [];

        foreach ($found as $row) {
            // Earth-e2e 20.12.: a revision whose word begins with its project's name stands alone, not «Cart · Cart - Nano-Platine 1.2».
            $word = static fn (array $use): string => $use['project_label'] !== '' && str_starts_with($use['revision_label'], $use['project_label']) ? $use['revision_label'] : $use['project_label'] . ' · ' . $use['revision_label'];
            $uses = array_map(static fn (array $use): string => ($use['url'] !== '' ? \Taxmod\WordPress\Admin\Link::to($use['url'], $word($use)) : esc_html($word($use)))
                . ' (' . esc_html(ListPage::number($use['count'])) . ')', $row['usage']);
            $body[] = [
                \Taxmod\WordPress\Admin\Link::to(self::thingUrl($row['thing'], 'bestand'), $row['name'] . ' (' . \Taxmod\WordPress\Admin\ObjectNumber::text('M', $row['thing']) . ')'),
                esc_html(ListPage::number($row['stock'])),
                esc_html(ListPage::number($row['free'])),
                esc_html(ListPage::number($row['ordered'])),
                esc_html(ListPage::number($row['needed'])),
                $uses === [] ? '—' : implode('<br>', $uses),
            ];
        }

        // Design-Nachtcheck 20.12. (G17, D-1462): an answer without ticks or row actions is the shared grid, not a list without its bar.
        return '<p class="description">' . esc_html(sprintf(/* translators: %d: number of materials */ _n('%d material', '%d materials', count($found), 'taxmod-stock'), count($found))) . '</p>'
            . \Taxmod\WordPress\Admin\Table::plain([[__('Material', 'taxmod-stock')], [__('In stock', 'taxmod-stock'), GridMarkup::NUMBER], [__('Available', 'taxmod-stock'), GridMarkup::NUMBER],
                [__('Wanted / ordered', 'taxmod-stock'), GridMarkup::NUMBER], [__('In parts lists', 'taxmod-stock'), GridMarkup::NUMBER], [__('Projects', 'taxmod-stock')]], $body, __('No material matches.', 'taxmod-stock'));
    }

    /**
     * D-1259, his word «wir müssen einstellungen auch an der material gruppe ermöglichen … so etwas wie hazardous»: what the
     * group carries for the stock, inherited from the group above unless set here. A value equal to the parent's reads as
     * inherited, since the modeller answers the resolved value only.
     */
    private function groupProperties(int $group): string
    {
        $parent = $this->stock->groupParents()[$group] ?? 0;
        $tested = $this->stock->groupProperty(StockService::TEST_PROPERTY);
        $places = $this->stock->groupProperty(StockService::PLACE_PROPERTY);
        $label  = static fn (bool|int|null $on): string => $on === true ? __('Yes', 'taxmod-stock') : __('No', 'taxmod-stock');
        $test   = $this->stock->ownGroupProperty($group, StockService::TEST_PROPERTY);
        $place  = $this->stock->ownGroupProperty($group, StockService::PLACE_PROPERTY);
        $above  = $places[$parent] ?? null;
        $names  = $this->stock->places();

        $rows = [
            ['label' => __('Test after receipt', 'taxmod-stock'), 'for' => 'taxmod-stock-group-test', 'control' => SelectMarkup::of('test', ['1' => __('Yes', 'taxmod-stock'), '0' => __('No', 'taxmod-stock')], $test === null ? null : ($test ? '1' : '0'),
                    attributes: ['id' => 'taxmod-stock-group-test'], nothingWord: sprintf(/* translators: %s: Ja or Nein, from the group above */ __('as above (%s)', 'taxmod-stock'), $label($tested[$parent] ?? null))),
                'hint' => __('Used goods of this group and all groups below appear under «Test» after goods in.', 'taxmod-stock')],
            ['label' => __('Default storage place', 'taxmod-stock'), 'control' => $this->stock->placeChooser('place', is_int($place) ? $place : 0),
                'hint' => is_int($above) && isset($names[$above])
                    ? sprintf(/* translators: %s: the place of the group above */ __('Empty: as above, %s. A storage place at the material takes precedence.', 'taxmod-stock'), $names[$above])
                    : __('Empty: as above, otherwise the default place. A storage place at the material takes precedence.', 'taxmod-stock')],
        ];

        // D-1794, Stefan 19.12.: the switch «Vorbelegung lebend» beside the other group properties, inherited like them.
        if ($this->stock->knowsLiveGroups()) {
            $live   = $this->stock->ownGroupProperty($group, StockService::LIVE_PRESETS);
            $rows[] = ['label' => __('Live preset', 'taxmod-stock'), 'for' => 'taxmod-stock-group-live', 'control' => SelectMarkup::of('live', ['1' => __('Yes', 'taxmod-stock'), '0' => __('No', 'taxmod-stock')], $live === null ? null : ($live ? '1' : '0'),
                    attributes: ['id' => 'taxmod-stock-group-live'], nothingWord: sprintf(/* translators: %s: Ja or Nein, from the group above */ __('as above (%s)', 'taxmod-stock'), $label($this->stock->groupProperty(StockService::LIVE_PRESETS, [$parent])[$parent] ?? null))),
                'hint' => __('Yes: materials of this group and the groups below show the preset as long as they hold no own value; a change of the preset shows at once. No: a new material gets a copy of the preset.', 'taxmod-stock')];
        }

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-stock-group-properties">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::GROUP_PROPERTIES) . '"><input type="hidden" name="group" value="' . esc_attr((string) $group) . '">'
            . wp_nonce_field(self::GROUP_PROPERTIES, '_wpnonce', true, false)
            . self::actForm($rows, self::saveButton(__('Save group', 'taxmod-stock')))
            . '</form>';
    }

    /** D-1259: admin-post — set the group's own values; «wie darüber» and an empty place let it inherit again. */
    public function saveGroupProperties(): never
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        Acts::nonce(self::GROUP_PROPERTIES);
        $group = absint($_POST['group'] ?? 0);

        if (! isset($this->stock->tree()[$group])) {
            throw StockError::fromModel(__('This group does not exist.', 'taxmod-stock'));
        }

        $test  = sanitize_key((string) ($_POST['test'] ?? ''));
        $place = absint($_POST['place'] ?? 0);
        $this->stock->setGroupProperty($group, StockService::TEST_PROPERTY, $test === '' ? null : $test === '1');
        $this->stock->setGroupProperty($group, StockService::PLACE_PROPERTY, $place > 0 && isset($this->stock->places()[$place]) ? $place : null);

        if ($this->stock->knowsLiveGroups() && isset($_POST['live'])) {
            $live = sanitize_key((string) $_POST['live']);
            $this->stock->setGroupProperty($group, StockService::LIVE_PRESETS, $live === '' ? null : $live === '1');
        }
        // Nacht-Review 12.12. (lager-stockpage Nr. 32): every save confirms.
        Notice::remember('success', __('Group saved.', 'taxmod-stock'));

        wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'tab' => 'gruppenbestand', 'group' => $group], admin_url('admin.php')));
        exit;
    }

    /**
     * D-1794, Stefan 19.12. «bau die Einstellung auch im Lager … mach sie da verfügbar»: the group's preset (D-654) in the
     * modeller's record editor, saved and coming back to the group page. A group without one offers to make it.
     */
    private function groupPreset(int $group): string
    {
        if (! $this->stock->knowsGroupPresets() || ! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            return '';
        }

        $head   = '<h3>' . esc_html__('Preset', 'taxmod-stock') . '</h3>';
        $record = $this->stock->presetRecord($group);

        if ($record === 0) {
            return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-stock-group-preset">' . $head
                . '<p class="description">' . esc_html__('This group has no preset yet. Values set there are taken by its materials.', 'taxmod-stock') . '</p>'
                . '<input type="hidden" name="action" value="' . esc_attr(self::GROUP_PRESET) . '"><input type="hidden" name="group" value="' . esc_attr((string) $group) . '">'
                . wp_nonce_field(self::GROUP_PRESET, '_wpnonce', true, false)
                . '<p>' . ListPage::iconButton(ListPage::ICON_NEW, __('Create preset', 'taxmod-stock'), name: 'submit', value: '1', primary: true) . '</p></form>';
        }

        $back = add_query_arg(['page' => self::PAGE, 'tab' => 'gruppenbestand', 'group' => $group], admin_url('admin.php'));
        $form = (string) apply_filters('taxmod_record_editor', '', $record, $back, []);

        return '<div class="taxmod-stock-group-preset">' . $head . ($form === '' ? self::editorMissing() : $form) . '</div>';
    }

    /** D-1794: admin-post — make the group's empty preset record (one act, undoable), then show it on the group page. */
    public function makeGroupPreset(): never
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        Acts::nonce(self::GROUP_PRESET);
        $group = absint($_POST['group'] ?? 0);

        if (! isset($this->stock->tree()[$group])) {
            throw StockError::fromModel(__('This group does not exist.', 'taxmod-stock'));
        }

        $this->stock->presetRecord($group, true);
        Notice::remember('success', __('Preset created.', 'taxmod-stock'));

        wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'tab' => 'gruppenbestand', 'group' => $group], admin_url('admin.php')));
        exit;
    }

    /**
     * D-1174: what the group's rows add up to, as the modeller's shared tiles. The quantity is left out when the materials count
     * in different units.
     *
     * @param list<array{stock: float, low: bool, unit: string}> $rows
     */
    private function groupTotals(array $rows): string
    {
        if ($rows === []) {
            return '';
        }

        $totals = GroupStock::totals($rows);
        $tile   = static fn (string $label, string $value, TileTone $tone = TileTone::Normal): Tile => new Tile($label, '', $value, [], $tone);

        return Tiles::grid([
            $tile(__('Materials', 'taxmod-stock'), (string) $totals['materials']),
            $tile(__('With stock', 'taxmod-stock'), (string) $totals['inStock'], $totals['inStock'] > 0 ? TileTone::Normal : TileTone::Empty),
            $tile(__('Under minimum stock', 'taxmod-stock'), (string) $totals['low'], $totals['low'] > 0 ? TileTone::Alert : TileTone::Empty),
            $tile(__('Total quantity', 'taxmod-stock'), $totals['quantity'] === null ? __('mixed units', 'taxmod-stock') : ListPage::number($totals['quantity']),
                $totals['quantity'] === null ? TileTone::Empty : TileTone::Normal),
        ]);
    }

    /**
     * D-1147: a material row's lots, drawn when the row opens. Capability as for the page; the nonce was checked by the
     * modeller's handler.
     *
     * @param array<string, string> $args
     */
    public function listDetails(?string $html, string $source, array $args): ?string
    {
        if ($source !== self::DETAILS_MATERIAL || ! current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK)) {
            return $html;
        }

        $thing  = absint($args['thing'] ?? 0);
        // D-1195: an opened row reads its own lots and bookings, not the whole ledger.
        $view   = new self($this->stock->scopedTo($thing));
        $ledger = $view->stock->ledger();

        return $view->lotList($thing, $ledger, count($view->heldAt($thing, $ledger)) > 1);
    }

    /**
     * The fields of a group that make sense as list columns: plain values, not the head's.
     *
     * @return array<int, string> relation id → name
     */
    private function technicalColumns(int $group): array
    {
        $out = [];

        foreach ($this->technicalFields($group) as $relation => $field) {
            if (in_array($field['type'], ['text', 'int', 'decimal'], true)) {
                $out[$relation] = $field['name'];
            }
        }

        return $out;
    }

    /**
     * The fields of a thing's node that belong to «Technische Daten»: all but the head's and the tree's own settings.
     *
     * @return array<int, array{name: string, target: int, type: string|null}>
     */
    private function technicalFields(int $node): array
    {
        $s    = $this->stock->structure();
        $skip = [];

        foreach (self::HEAD_FIELDS as $key) {
            if ($s->hasField($key)) {
                $skip[$s->field($key)] = true;
            }
        }

        // Stefan 20.12.: the «Extras» fields have their own tab.
        $skip += $this->extrasFields($node);

        // 2.0 R3 (Earth 196): the link to the technical data has its own tab «Technical data»; in «Material data» it only
        // showed the bare record id in red, as that record has no name of its own.
        if ($s->hasField('thing_tech_data')) {
            $skip[$s->field('thing_tech_data')] = true;
        }

        return array_filter(
            $this->stock->fieldsOf($node),
            static fn (array $field, int $relation): bool => ! isset($skip[$relation]) && $field['name'] !== 'position',
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Stefan 20.12.: the fields of this group that point at an «Extras» element of the Feldkatalog.
     *
     * @return array<int, array<string, mixed>> relation id → field, as {@see StockService::fieldsOf()} gives it
     */
    private function extrasFields(int $node): array
    {
        return $this->stock->extrasFieldsOf($node);
    }

    /** The places where a thing has a rest, by path and project; a lot may lie at several (D-1039). */
    /** @return array<int, string> place id => path */
    private function placesOf(int $thing, \TaxmodStock\Core\Ledger $ledger): array
    {
        $places = $this->stock->places();
        $out    = [];

        foreach ($ledger->lotsOf($thing) as $lot) {
            foreach ($ledger->placesOf($lot) as $place => $quantity) {
                if ($place > 0 && $quantity > 0.0) {
                    $out[$place] = $places[$place] ?? $this->stock->locationTree()->pathOf($place);
                }
            }
        }

        return $out;
    }

    /**
     * The positions of a thing, one line each: date, quantity, price, origin, place — a lot lying at two places is two
     * positions, each with its own «Umbuchen» (his word 2026-11-05: «das müssten zwei positonen … des geleichen materials sein»).
     */
    private function lotList(int $thing, \TaxmodStock\Core\Ledger $ledger, bool $withTransfer = false): string
    {
        $s      = $this->stock->structure();
        $lots   = $this->stock->table('lot');
        $money  = $this->stock->lotMoney($ledger->lotsOf($thing));
        $places = $this->stock->places();
        $lines  = [];
        $rows   = [];
        // Nacht-Review 12.12. (Preise ohne €): the price in the modeller's words, as in the lot table of «Bestand».
        $valueWords = $this->stock->fieldWords($ledger->lotsOf($thing), ['lot_value'])['lot_value'] ?? [];

        foreach ($ledger->lotsOf($thing) as $lot) {
            $value    = $lots->first($lot, $s->field('lot_value'));
            $amount   = $value === null ? null : $money->first((int) $value, $s->field('money_amount'));
            $purchase = $lots->first($lot, $s->field('lot_purchase'));
            $built    = $purchase === null ? ($this->stock->producedLots()[$lot] ?? 0) : 0;
            $price    = $amount === null ? '—' : esc_html($valueWords[$lot] ?? ListPage::number((float) $amount, 4));
            // Stefan 21.11. 15:08: a lot an order built says «Produktion», not «Inventur».
            // B14 (Nacht-Review 12.12., U2): the origin as a link to its page, not as bare text.
            $origin   = $purchase !== null ? \Taxmod\WordPress\Admin\Link::to(PurchasePage::url(['kauf' => (string) (int) $purchase]), __('Order item', 'taxmod-stock') . ' #' . $purchase)
                : ($built > 0 ? $this->recordLink($built, __('Production', 'taxmod-stock') . ' #' . $built) : $this->unboughtOrigin($lot));
            $date     = esc_html(ListPage::date(substr((string) $lots->first($lot, $s->field('lot_date')), 0, 10)));
            $at       = array_filter($ledger->placesOf($lot), static fn (float $q): bool => $q > 0.0);

            if ($at === []) {
                $rows[] = [$date, esc_html(ListPage::number($ledger->restOf($lot))), $price, $origin, esc_html('#' . $lot), '—', ''];

                continue;
            }

            // D-1181, his word «verschmilzt es solange die daten gleich sind» — «können wir so bauen»: lots of the same data
            // at the same place stand as one line; the lots themselves stay apart.
            $condition = $s->hasField('lot_condition') ? (string) $lots->first($lot, $s->field('lot_condition')) : '';

            foreach ($at as $place => $quantity) {
                $key = $place . '|' . $date . '|' . $price . '|' . $origin . '|' . $condition;
                $lines[$key] ??= ['place' => (int) $place, 'date' => $date, 'price' => $price, 'origin' => $origin, 'quantity' => 0.0, 'lots' => []];
                $lines[$key]['quantity'] += $quantity;
                $lines[$key]['lots'][]    = $lot;
            }
        }

        // His word 2026-11-21: «zwei felder und das untere kann ich nicht drucken» — each line names its lots and prints their
        // label (P-<lot>), the row above prints the material's.
        $charges = $lines === [] ? [] : $this->charges($ledger->lotsOf($thing));
        $name    = $lines === [] ? '' : (string) ($this->stock->recordLabels([$thing])[$thing] ?? '');

        foreach ($lines as $line) {
            $rows[] = [$line['date'], esc_html(ListPage::number($line['quantity'])), $line['price'], $line['origin'],
                esc_html(implode(', ', array_map(static fn (int $lot): string => '#' . $lot, $line['lots']))),
                // Stefan 28.12.: the place by its last name as in the row above, the whole path on pointing.
                \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => self::PAGE, 'tab' => 'lagerorte', 'ort' => $line['place']], admin_url('admin.php')), self::lastOfPath($places[$line['place']] ?? '#' . $line['place']), title: $places[$line['place']] ?? ''),
                ltrim(($withTransfer ? $this->transferDialog($thing, $line['lots'][0], $line['place'], $line['quantity'], $places, 0, true, $line['lots']) : '')
                    . implode('', array_map(fn (int $lot): string => ' ' . $this->lotLabel($thing, $lot, $name, $charges[$lot] ?? ''), $line['lots'])))];
        }

        // Stefan 28.12. («da fehlt irgendwie der Kopf»): the lots of an opened row stand as a small table with its own titles,
        // not as running text.
        return $rows === [] ? '—' : \Taxmod\WordPress\Admin\Table::plain([[__('Booking date', 'taxmod-stock')], [__('Quantity', 'taxmod-stock'), GridMarkup::NUMBER],
            [__('Value per piece', 'taxmod-stock'), GridMarkup::NUMBER], [__('Origin', 'taxmod-stock')], [__('Lot', 'taxmod-stock')], [__('Storage place', 'taxmod-stock')], [__('Actions', 'taxmod-stock')]], $rows);
    }

    /**
     * Where a thing lies, one entry per lot and place with something left — the cases «Umbuchen» can act on.
     *
     * @return list<array{0: int, 1: int, 2: float}> lot, place, quantity
     */
    private function heldAt(int $thing, \TaxmodStock\Core\Ledger $ledger): array
    {
        $held = [];

        foreach ($ledger->lotsOf($thing) as $lot) {
            foreach ($ledger->placesOf($lot) as $place => $quantity) {
                if ($quantity > 0.0) {
                    $held[] = [$lot, (int) $place, $quantity];
                }
            }
        }

        return $held;
    }

    /**
     * D-1223, his word 2026-11-07: «im grunde drucken wir etiketten für einen bestimmt bestand … charge material und die charge
     * müsste auch textuell auf den etiketten stehen» — the label of one lot: its code is P-<lot>, its fields come from the material,
     * and «Charge» carries the lot's batch number (D-1043).
     */
    /**
     * How many labels, as the model's own integer field (his word 2026-11-08: «kein Standard-Int-Feld. Sondern wieder was
     * Eigenes.»); empty means each record's own number, said beside the field.
     */
    private static function copiesInput(string $formId, string $emptyMeans, ?int $value = null): string
    {
        $input = \Taxmod\WordPress\Draw\DialogNumber::input('copies', $value, 1, 50, $formId);

        return $input . ' <span class="description">' . esc_html($emptyMeans) . '</span>';
    }

    /**
     * D-1433 (E), D-1296: the label button of one lot, as the stock page draws it — for the production's positions, so labels
     * have one way only. '' for no such lot.
     */
    public function lotLabelButton(int $lot): string
    {
        // D-1644 S3: as the buttons of many lots — read for this lot, not the whole book and all materials.
        return $this->lotLabelButtons([$lot])[$lot] ?? '';
    }

    /**
     * D-1461, his wish 2026-11-18 18:41 «bei eingebucht … ein Bestandsetikett»: the label buttons of many lots, names and batch
     * numbers read once for all (CD-7). Lots without material are left out.
     *
     * @param list<int> $lots
     * @return array<int, string> lot → button
     */
    public function lotLabelButtons(array $lots, bool $lazy = false): array
    {
        // Load time 22.12.: «Eingebucht» draws a print dialog per lot; there each dialog gets its inside when it opens.
        if ($lazy && self::lazyLabels()) {
            $thingOf = array_filter($this->stock->thingsOfLots($lots));
            $names   = $this->stock->recordLabels(array_values(array_unique($thingOf)));
            $out     = [];

            foreach ($thingOf as $lot => $thing) {
                $label     = (string) ($names[$thing] ?? '');
                $out[$lot] = (string) apply_filters('taxmod_label_button', '', 'P', $lot, $label === '' ? '#' . $thing : $label, '', 1,
                    ['lazy' => ['source' => self::DETAILS_LOT_LABEL, 'args' => ['lot' => (string) $lot]]]);
            }

            return $out;
        }

        // D-1644 S3: only these lots — their materials, groups and places — not the whole book and all materials.
        $thingOf = array_filter($this->stock->thingsOfLots($lots));
        $names   = $this->stock->recordLabels(array_values(array_unique($thingOf)));
        $this->stock->rememberLots(array_keys($thingOf));
        // Load time 12.12.: the values the print rules' filters read, for all these materials in one go, not once per lot.
        $labels = $this->stock->labelTemplates();
        method_exists($labels, 'remember') && $labels->remember(array_values(array_unique($thingOf)));
        $charges = $this->charges(array_keys($thingOf));
        $out     = [];

        foreach ($thingOf as $lot => $thing) {
            $out[$lot] = $this->lotLabel($thing, $lot, (string) ($names[$thing] ?? ''), $charges[$lot] ?? '');
        }

        return $out;
    }

    private function lotLabel(int $thing, int $lot, string $label, string $charge): string
    {
        [$copies, $template] = $this->lotLabelTemplate($thing, $lot, $charge);

        return (string) apply_filters('taxmod_label_button', '', 'P', $lot, $label === '' ? '#' . $thing : $label, '', $copies, $template);
    }

    /** @return array{0: int, 1: array<string, mixed>} copies, the template for the dialog */
    private function lotLabelTemplate(int $thing, int $lot, string $charge): array
    {
        [$templates, $first, $origin, $copies] = $this->thingLabel($thing, 'lot', $lot);
        $chosen   = $first > 0 ? $templates->get($first) : null;
        $template = $chosen === null ? ['no_rule' => true] : $templates->dialog($first, $origin + ['record' => $thing, 'values' => [self::CHARGE_FIELD => sprintf(/* translators: %s: batch number */ __('Batch: %s', 'taxmod-stock'), $charge)] + $this->setContentValue($thing)]);

        return [(int) ($copies ?? $chosen['copies'] ?? 1), $template];
    }

    /** B18 (2.0, provisional): «Abgekündigt» at a material's head, with its successor linked where one is named. */
    private function discontinuedNote(int $thing): string
    {
        $all = $this->stock->discontinued();

        if (! isset($all[$thing])) {
            return '';
        }

        $next = $all[$thing];

        return '<p class="taxmod-warning taxmod-semibold">' . ($next > 0
            ? sprintf(/* translators: %s: the successor material, linked */ esc_html__('Discontinued by the manufacturer. Successor: %s', 'taxmod-stock'),
                \Taxmod\WordPress\Admin\Link::to(self::thingUrl($next, 'daten'), (string) ($this->stock->recordLabels([$next])[$next] ?? '#' . $next)))
            : esc_html__('Discontinued by the manufacturer; no successor named yet.', 'taxmod-stock')) . '</p>';
    }

    /**
     * Plan 1.1 item 3 (2.0, provisional): a set's or kit's sorts as one line for its label ({@see self::SET_CONTENT_FIELD}), empty
     * for any other material — the label's layout decides whether and where it stands.
     *
     * @return array<string, string>
     */
    private function setContentValue(int $thing): array
    {
        $content = $this->stock->kitOf($thing)['content'] ?? [];

        if ($content === []) {
            return [];
        }

        $names = $this->stock->recordLabels(array_keys($content));
        $parts = [];

        foreach ($content as $part => $quantity) {
            $name    = (string) ($names[$part] ?? '#' . $part);
            $parts[] = $quantity > 0.0 ? ListPage::number($quantity) . '× ' . $name : $name;
        }

        return [self::SET_CONTENT_FIELD => implode(' · ', $parts)];
    }

    /**
     * Load time 22.12.: the inside of a lot's print dialog, asked when the dialog opens ({@see self::lotLabelButtons()} `lazy`) —
     * the same label, printer and copies the dialog had when it was drawn with the page.
     *
     * @param array<string, string> $args
     */
    public function lotLabelInside(array $args): ?string
    {
        $lot   = absint($args['lot'] ?? 0);
        $thing = (int) ($this->stock->thingsOfLots([$lot])[$lot] ?? 0);

        if ($lot <= 0 || $thing <= 0 || ! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            return null;
        }

        $label = (string) ($this->stock->recordLabels([$thing])[$thing] ?? '');
        [$copies, $template] = $this->lotLabelTemplate($thing, $lot, $this->charges([$lot])[$lot] ?? '');

        return (string) apply_filters('taxmod_label_inside', '', 'P', $lot, $label === '' ? '#' . $thing : $label, '', $copies, $template);
    }

    /** Lazy print dialogs need the modeller's loader on opening and Etiketten's inside; option taxmod_stock_lazy_labels '0' turns them off. */
    private static function lazyLabels(): bool
    {
        return get_option(self::LAZY_LABELS, '1') !== '0' && has_filter('taxmod_label_inside') !== false
            && version_compare((string) \Taxmod\WordPress\Plugin::VERSION, \TaxmodStock\WordPress\Plugin::LAZY_LABELS_MODELLER, '>=');
    }

    /**
     * D-1519: the label a material or a lot starts with — the first print rule that holds, on its printer and with its count;
     * where none holds, none (the catch-all rules per «Wofür» are data). The old preselection by Bauform or group is gone (INF-137).
     *
     * @return array{0: \TaxmodLabel\Core\LabelCatalog|\TaxmodStock\WordPress\NoLabels, 1: int, 2: array<string, mixed>, 3: int|null} labels, label, origin, copies
     */
    private function thingLabel(int $thing, string $kind, int $lot = 0): array
    {
        $templates = $this->stock->labelTemplates();
        $rule      = $this->stock->labelRule($kind, $thing, 0, $lot);
        if ($rule !== null) {
            return [$templates->preferring($rule['printer']), $rule['label'], self::ruleOrigin($rule), $rule['copies']];
        }

        // Prüftor 21.11.: no rule, no preselection — the catch-all rule per «Wofür» is data, never a fallback here.
        return [$templates, 0, [], null];
    }

    /**
     * D-1519: the dialog names the rule that chose, and links to it (the labels module knows where its rules are).
     *
     * @param array{id: int, name: string} $rule
     * @return array{origin: string, rule: int}
     */
    private static function ruleOrigin(array $rule): array
    {
        return ['origin' => sprintf(/* translators: %s: the print rule */ __('Preselected by rule: %s', 'taxmod-stock'), $rule['name'] === '' ? '#' . $rule['id'] : $rule['name']), 'rule' => $rule['id']];
    }

    /**
     * D-1043: the batch number of each lot — the order number of the purchase it came from; a lot without one (an Inventur) is
     * known by its own code. One pass over the orders, not one per lot (CD-7).
     *
     * @param list<int> $lots
     * @return array<int, string>
     */
    private function charges(array $lots): array
    {
        $s       = $this->stock->structure();
        // D-1644 S3: these lots and the orders holding their purchases, along the references — the whole books as fallback.
        $table   = $this->stock->recordsOf('lot', $lots);
        $held    = $this->stock->referringTo(array_map(static fn (int $lot): int => (int) $table->first($lot, $s->field('lot_purchase')), $lots), 'order_lines', 'order');
        $orders  = $held === null ? $this->stock->table('order') : $this->stock->recordsOf('order', $held);
        $orderOf = [];
        if ($s->hasField('order_lines') && $s->hasField('order_number')) {
            $ids = $orders->ids();
            sort($ids);
            foreach ($ids as $order) {
                foreach ($orders->all($order, $s->field('order_lines')) as $purchase) {
                    $orderOf[(int) $purchase] ??= $order;
                }
            }
        }
        $out = [];
        // Stage 2.0 item B5: a lot's batch record names its charge before the order number.
        $batchOf = $this->stock->batchesKept() ? array_filter(array_map(static fn (int $lot): int => (int) ($table->first($lot, $s->field('lot_batch')) ?? 0), array_combine($lots, $lots))) : [];
        $batches = $batchOf === [] ? null : $this->stock->recordsOf('batch', array_values(array_unique($batchOf)));
        foreach ($lots as $lot) {
            $named = $batches === null || ! isset($batchOf[$lot]) ? '' : trim((string) ($batches->first($batchOf[$lot], $s->field('label')) ?? ''));
            if ($named !== '') {
                $out[$lot] = $named;
                continue;
            }
            $purchase = (int) $table->first($lot, $s->field('lot_purchase'));
            $number   = isset($orderOf[$purchase]) ? trim((string) $orders->first($orderOf[$purchase], $s->field('order_number'))) : '';
            $out[$lot] = $number !== '' ? $number : LabelKind::Lot->code($lot);
        }

        return $out;
    }

    /**
     * D-1235: one label for the print thread's «print-label» — a material (M) or a lot (P), on this label of «Materialetiketten»
     * and, when given, this printer; built as the dialog builds it. Null when the code, the label or the printer does not fit.
     *
     * @return array{title: string, copies: int, template: array<string, mixed>}|null
     */
    public function labelFor(string $prefix, int $id, int $template, int $printer): ?array
    {
        $s         = $this->stock->structure();
        $templates = $this->stock->labelTemplates();
        if ($prefix === 'O' || $prefix === 'K') {
            return $this->placeLabelFor($id, $template, $printer);
        }
        $lot   = $prefix === 'P' ? $id : 0;
        $thing = $prefix === 'M' ? $id : ($lot > 0 ? (int) ($this->stock->ledger()->thingOf($lot) ?? 0) : 0);
        if ($thing <= 0) {
            return null;
        }
        // D-1519: without a label named, the print rule chooses label, printer and count — as «Etikett drucken» preselects; the rule's
        // label named outright keeps the rule's count.
        [$ruled, $first, , $copies] = $this->thingLabel($thing, $lot > 0 ? 'lot' : 'material', $lot);
        if ($template <= 0) {
            [$templates, $template] = [$ruled, $first];
            if ($template <= 0) {
                return null;
            }
        } elseif ($template !== $first) {
            $copies = null;
        }
        $chosen = $templates->get($template);
        if ($chosen === null || ! $s->hasNode('label_materials') || ($chosen['node'] ?? 0) !== $s->node('label_materials')) {
            return null;
        }
        $more   = ['record' => $thing, 'values' => ($lot > 0 ? [self::CHARGE_FIELD => sprintf(/* translators: %s: batch number */ __('Batch: %s', 'taxmod-stock'), $this->charges([$lot])[$lot] ?? LabelKind::Lot->code($lot))] : []) + $this->setContentValue($thing)];
        $dialog = $templates->dialog($template, $more);
        if ($printer > 0) {
            $one = $dialog['printers'][$printer] ?? null;
            if (! is_array($one) || ! in_array($template, $one['allows'] ?? [], true)) {
                return null;
            }
            $dialog['printer'] = array_diff_key($one, ['allows' => 1, 'roll_name' => 1]);
        }
        $title = $this->stock->recordLabels([$thing])[$thing] ?? '';

        return ['title' => $title === '' ? '#' . $thing : $title, 'copies' => $copies ?? (int) ($chosen['copies'] ?? 1), 'template' => array_diff_key($dialog, ['choices' => 1, 'chosen' => 1, 'printers' => 1])];
    }

    /**
     * D-1238: a place (O, or K for a movable one) for «print-label», on the label asked for, filled as «Etikett drucken» at the place fills it.
     *
     * @return array{code: string, title: string, subtitle: string, copies: int, template: array<string, mixed>}|null
     */
    private function placeLabelFor(int $place, int $template, int $printer): ?array
    {
        $tree = $this->stock->locationTree();
        if ($template < 0 || ($template > 0 && $this->stock->labelTemplates()->get($template) === null) || ! $this->stock->table('location')->has($place)) {
            return null;
        }
        // D-1519: without a label named, the print rule of the place type chooses label and count, as at the place.
        [$prefix, , $title, $subtitle, $copies, $dialog] = $this->placeLabel($place, $tree, $template);
        if ($dialog === [] || isset($dialog['no_rule'])) {
            return null;
        }
        // Stefan 07.12.: the rule's label named outright still prints the rule's count (the box: 2).
        if ($template > 0) {
            $s    = $this->stock->structure();
            $type = $s->hasField('location_place_type') ? (int) $this->stock->table('location')->first($place, $s->field('location_place_type')) : 0;
            $rule = $this->stock->labelRule('location', $place, $type);
            $copies = $rule !== null && $rule['label'] === $template && $rule['copies'] !== null ? $rule['copies'] : $copies;
        }
        if ($printer > 0) {
            $one = $dialog['printers'][$printer] ?? null;
            if (! is_array($one) || ! in_array($template, $one['allows'] ?? [], true)) {
                return null;
            }
            $dialog['printer'] = array_diff_key($one, ['allows' => 1, 'roll_name' => 1]);
        }

        // Stefan 13.12.: the letter is the place's own (K movable, O fixed), as the print button prints it — whatever the caller asked with.
        return ['code' => $prefix . '-' . $place, 'title' => $title, 'subtitle' => $subtitle, 'copies' => $copies, 'template' => array_diff_key($dialog, ['choices' => 1, 'chosen' => 1, 'printers' => 1, 'words' => 1])];
    }

    /** D-997: one thing opened whole — the head fixed, the views as tabs below. */
    /**
     * D-1153 step 3, D-1160: «Etikett drucken» for a material — the first label of the category «Materialetiketten», its fields
     * read by the modeller from the material itself. Without such a label the modeller's fixed material format stands.
     */
    private function materialLabel(int $thing, string $label): string
    {
        [$templates, $first, $origin, $copies] = $this->thingLabel($thing, 'material');
        $chosen   = $first > 0 ? $templates->get($first) : null;
        $template = $chosen === null ? ['no_rule' => true] : $templates->dialog($first, $origin + ['record' => $thing]);

        return (string) apply_filters('taxmod_label_button', '', 'M', $thing, $label === '' ? '#' . $thing : $label, '', $copies ?? $chosen['copies'] ?? 1, $template);
    }

    /**
     * D-997, D-1675 (2), D-1676 (1): one thing opened whole as the modeller's record page — the summary (picture, Nr, path,
     * description, chips), the bar, the key figures, the views as tabs, the open view below and, on «Bestand», its lots as a
     * list card of their own (D-1675 (4)).
     *
     * @return array{kind: string, name: string, back: string, backLabel: string, head: array{record: int, line: string, text: string}, bar: string, tiles: list<Tile>,
     *               views: string, details: string, sections: list<array{title: string, html: string}>}
     */
    private function thingRecord(int $thing): array
    {
        $s     = $this->stock->structure();
        $nodes = $this->stock->nodesOf([$thing]);
        $node  = $nodes[$thing] ?? null;
        $tree  = $this->stock->tree();

        if ($node === null || ! isset($tree[$node])) {
            throw StockError::notAThing($thing);
        }

        $view   = sanitize_key((string) ($_GET['view'] ?? (self::asksStock() ? 'bestand' : 'daten')));
        $view   = in_array($view, self::VIEWS, true) ? $view : 'daten';
        $table  = $this->stock->tableOf($node);
        $label  = (string) $table->first($thing, $s->field('label'));
        $about  = $s->hasField('description') ? (string) $table->first($thing, $s->field('description')) : '';
        $tabs   = [
            ['daten', __('Material data', 'taxmod-stock')],
            ['einkauf', __('Purchasing', 'taxmod-stock')],
            ['lager', __('Warehouse', 'taxmod-stock')],
            ['bestand', __('Stock', 'taxmod-stock')],
            ['verkauf', __('Sale', 'taxmod-stock')],
        ];

        // Stefan 19.12. (plan «Material und technische Daten trennen»): «Technische Daten» only where the material points at a
        // record of technical data; that record is kept once and shown here, read only.
        $tech = $this->techRecordOf($thing, $node);

        if ($tech > 0) {
            array_splice($tabs, 1, 0, [['technik', __('Technical data', 'taxmod-stock')]]);
        } elseif ($view === 'technik') {
            $view = 'daten';
        }

        // Stefan 20.12.: «Extras» only where the material's group carries such fields (e.g. «Teilbar nach» at Stift-/Buchsenleiste).
        if ($this->extrasFields($node) !== []) {
            array_splice($tabs, 3, 0, [['extras', __('Extras', 'taxmod-stock')]]);
        } elseif ($view === 'extras') {
            $view = 'daten';
        }

        // Stefan 2026-12-18: the head every record page has, from the modeller — number and path (each group a link), the fields
        // `head_fields` names, the description and chips below, the pictures right of them.
        $head = [
            'record' => $thing,
            'line'   => esc_html(sprintf(/* translators: %d: record id of the thing */ __('No. %d', 'taxmod-stock'), $thing)) . ' · ' . $this->pathLinks($node),
            // Stage 1.4 (Stefan 23.12.): a kit says so at its head, whatever way it came in.
            'text'   => (($kit = $this->stock->kitOf($thing)) === null ? '' : '<p><span class="taxmod-reserved-badge">' . esc_html__('Kit', 'taxmod-stock') . '</span> '
                    . ($kit['content'] === []
                        ? '<span class="taxmod-warning">' . esc_html__('Content missing: enter the «Set-Inhalt» in the material\'s data.', 'taxmod-stock') . '</span>'
                        : esc_html(sprintf(/* translators: %d: parts */ _n('%d kind of part, see «Kit content» under Stock', '%d kinds of parts, see «Kit content» under Stock', count($kit['content']), 'taxmod-stock'), count($kit['content'])))) . '</p>')
                . (isset($this->stock->retiredAmong([$thing])[$thing]) ? '<p class="taxmod-warning taxmod-semibold">' . esc_html__('Retired: left out of lists, search and choosers; records still show it.', 'taxmod-stock') . '</p>' : '')
                . $this->discontinuedNote($thing)
                . ($about === '' ? '' : '<p>' . esc_html($about) . '</p>') . $this->boardKinLine($thing, $node, $table) . $this->chips($thing),
        ];

        // D-1677: «Bearbeiten» only for whoever may change the record; without the right the material is only read.
        $edit = current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA) ? ListPage::button(__('Edit', 'taxmod-stock'), $this->thingUrl($thing, 'bearbeiten'), icon: 'edit') : '';
        // D-1329 (his wish 2026-11-13): the list's search in the bar, to go on to the next material without going back.
        // D-1668 (3): no highlighted main button, so «Nachbestellen» is drawn like the others.
        // Stefan 01.01.2027 «für den Bedarf hätte ich eine neue Tab erwartet»: «Nachbestellen» opens apart and ends in the demand,
        // the material stays in its tab (replaces D-1377's way back into this tab).
        $bar = Bar::buttons([
            [$edit, ListPage::button(__('Reorder', 'taxmod-stock'), PurchasePage::reorderUrl($thing), attributes: ['target' => '_blank', 'rel' => 'noopener'], icon: 'plus-alt2'), $this->countDialog($thing),
                $this->copyDialog($thing), ...$this->variantDialogs($thing), $this->moveDialog($thing, $node), $this->materialLabel($thing, $label), $this->deleteThingDialog($thing)],
            [ListPage::searchBox('taxmod-stock-thing-search', '', __('Find next material …', 'taxmod-stock'), ['page' => self::PAGE, 'tab' => 'material'], __('Search', 'taxmod-stock'))],
        ]);

        $stock   = $view === 'bestand' ? $this->stockView($thing) : ['details' => '', 'sections' => []];
        $details = match ($view) {
            'bearbeiten' => $this->editView($thing, $node),
            'einkauf' => $this->purchaseView($thing),
            'lager'   => $this->lagerView($thing),
            'extras'  => $this->extrasView($thing, $node),
            'technik' => $this->techView($tech),
            'bestand' => $stock['details'],
            'verkauf' => '<p>' . esc_html__('The sales view (sales price, offers) comes later.', 'taxmod-stock') . '</p>',
            default   => $this->dataView($thing, $node),
        };

        return [
            'kind'      => __('Material', 'taxmod-stock'),
            'name'      => $label === '' ? '—' : $label,
            // D-1373: «← Zur Liste» first in the bar, back to the list the material was opened from.
            'back'      => $this->lastList() . '#taxmod-stock-row-' . $thing,
            'backLabel' => __('To the list', 'taxmod-stock'),
            'head'      => $head,
            'bar'       => $bar,
            'tiles'     => $this->keyTiles($thing),
            'views'     => Screen::recordViews($tabs, $view === 'bearbeiten' ? 'daten' : $view, fn (string $slug): string => $this->thingUrl($thing, $slug)),
            'details'   => $details,
            'sections'  => $stock['sections'],
        ];
    }

    /**
     * Opens one material as a record page (D-1675): its parts are kept for {@see main()}, which draws them instead of a list.
     * D-1195: the material reads only its own purchases, lots and bookings.
     */
    private function openThing(int $thing): string
    {
        $this->opened = (new self($this->stock->scopedTo($thing)))->thingRecord($thing);

        return '';
    }

    /** The path of the head, each group a link to its group stock — his word: «damit ich auf display drücken kann sollte dann im gruppen bestand anzeigen». */
    private function pathLinks(int $node): string
    {
        $links = [];

        foreach ($this->stock->pathNodes($node) as $group => $name) {
            $links[] = \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => self::PAGE, 'tab' => 'gruppenbestand', 'group' => $group], admin_url('admin.php')), $name);
        }

        return implode(' ▸ ', $links);
    }

    /** The list the material was opened from, if it was this user's last one today; else the plain material list. */
    private function lastList(): string
    {
        $plain = add_query_arg(['page' => self::PAGE, 'tab' => 'material'], admin_url('admin.php'));
        $group = add_query_arg(['page' => self::PAGE, 'tab' => 'gruppenbestand'], admin_url('admin.php'));
        $last  = get_transient(self::LAST_LIST . get_current_user_id());

        // His report 2026-11-18 19:52: from «Gruppenbestand» back goes to that group, not to «Material».
        return is_string($last) && (str_starts_with($last, $plain) || str_starts_with($last, $group)) ? $last : $plain;
    }

    /**
     * The links of the head (design 7.3): how many purchases and lots the material has, each opening its tab; a chip with
     * nothing behind it is left out.
     */
    private function chips(int $thing): string
    {
        $s         = $this->stock->structure();
        $purchases = $this->stock->table('purchase');
        $bought    = count(array_filter($purchases->ids(), static fn (int $id): bool => (int) $purchases->first($id, $s->field('purchase_model')) === $thing));
        $lots      = count($this->stock->ledger()->lotsOf($thing));
        $chips     = [];

        if ($bought > 0) {
            $chips[] = \Taxmod\WordPress\Admin\Link::to($this->thingUrl($thing, 'einkauf'), sprintf(/* translators: %d: purchases */ _n('%d order item', '%d order items', $bought, 'taxmod-stock'), $bought));
        }

        if ($lots > 0) {
            $chips[] = \Taxmod\WordPress\Admin\Link::to($this->thingUrl($thing, 'bestand'), sprintf(/* translators: %d: lots */ _n('%d batch', '%d batches', $lots, 'taxmod-stock'), $lots));
        }

        return $chips === [] ? '' : '<p class="taxmod-stock-chips">' . implode(' · ', $chips) . '</p>';
    }

    /**
     * D-1025: the modeller's own form for the thing, saved here and coming back here. A modeller without that form still
     * opens its own page.
     */
    private function editView(int $thing, int $node): string
    {
        // D-1308: «Abbrechen» joins the editor's toolbar, after «Speichern». Saving comes back to the editor, not the
        // reading view — his report 2026-11-21 16:55 «speichert man material eigenschaften springt er aus dem editionsmodus raus».
        $form = (string) apply_filters('taxmod_record_editor', '', $thing, $this->thingUrl($thing, 'bearbeiten'),
            [[ListPage::button(__('Cancel', 'taxmod-stock'), $this->thingUrl($thing, 'daten'))]]);

        if ($form === '') {
            return self::editorMissing();
        }

        return $form;
    }

    /** Every field of the thing's node but the head's; references show the name of what they point at. */
    private function dataView(int $thing, int $node): string
    {
        // His finding 2026-11-19 20:56 «bearbeiten button bei material details immer noch unten»: «Bearbeiten» stands in the
        // record's one bar on top (D-1373, D-1403, D-1677), not here a second time.
        return $this->recordFieldsView($thing, $node, $this->technicalFields($node)) . $this->techAlong($thing, $node) . $this->conformitySection($thing, $node);
    }

    /**
     * Plan 2.0 N7 (Koordinator 26.12., Earth-Test: a CE source did not show): the conformity documents — CE, RoHS, FCC with document,
     * version and date — on the material page, only when one is entered; no empty section.
     */
    private function conformitySection(int $thing, int $node): string
    {
        $rows = [];

        foreach ($this->stock->conformityOf($thing, $node) as $doc) {
            $name   = $doc['label'] === '' ? '#' . $doc['id'] : $doc['label'];
            $rows[] = [
                esc_html($doc['kind']),
                $doc['url'] === '' ? esc_html($name) : \Taxmod\WordPress\Admin\Link::to($doc['url'], $name),
                esc_html($doc['version'] === '' ? '—' : $doc['version']),
                $doc['issued'] === '' ? '—' : ListPage::dateCell($doc['issued']),
            ];
        }

        if ($rows === []) {
            return '';
        }

        $head = [[__('Kind', 'taxmod-stock')], [__('Document', 'taxmod-stock')], [__('Version', 'taxmod-stock')], [__('Date of issue', 'taxmod-stock')]];

        return '<section class="taxmod-record-section taxmod-stock-conformity"><h3>' . esc_html__('Conformity', 'taxmod-stock') . '</h3>' . \Taxmod\WordPress\Admin\Table::plain($head, $rows) . '</section>';
    }

    /**
     * Stefan 19.12. 09:32: «Abmessungen» and «Gewicht» are technical data, and the material shows them along — read from the
     * linked record of technical data, the one place they are kept.
     */
    private function techAlong(int $thing, int $node): string
    {
        $tech = $this->techRecordOf($thing, $node);
        $s    = $this->stock->structure();

        if ($tech <= 0 || ! \WP_Block_Type_Registry::get_instance()->is_registered('taxmod/record')) {
            return '';
        }

        $wanted = [];

        foreach (['dimensions_element', 'weight_element'] as $role) {
            if ($s->hasNode($role)) {
                $wanted[$s->node($role)] = true;
            }
        }

        $techNode = (int) ($this->stock->nodesOf([$tech])[$tech] ?? 0);
        $fields   = [];

        foreach ($wanted === [] || $techNode <= 0 ? [] : $this->stock->fieldsOf($techNode) as $relation => $field) {
            if (isset($wanted[(int) ($field['target'] ?? 0)])) {
                $fields[] = $relation;
            }
        }

        if ($fields === []) {
            return '';
        }

        wp_enqueue_style('taxmod-record-block');

        return render_block(['blockName' => 'taxmod/record', 'attrs' => ['record' => $tech, 'rowFields' => implode(',', $fields)], 'innerBlocks' => []]);
    }

    /**
     * The record of technical data the material points at through the field with the role `thing_tech_data`; 0 without the
     * role, without such a field at the material's group, or without a value.
     */
    private function techRecordOf(int $thing, int $node): int
    {
        $s = $this->stock->structure();

        if (! $s->hasField('thing_tech_data') || ! isset($this->stock->fieldsOf($node)[$s->field('thing_tech_data')])) {
            return 0;
        }

        return absint($this->stock->tableOf($node)->first($thing, $s->field('thing_tech_data')) ?? 0);
    }

    /**
     * Stefan 19.12.: the linked technical data, drawn by the modeller as readers see them; changing them happens on the record
     * of technical data itself, which lists under «Verwendet von» every material pointing at it.
     */
    private function techView(int $tech): string
    {
        $name = (string) ($this->stock->recordLabels([$tech])[$tech] ?? '');
        $link = '<p>' . esc_html__('Kept once for every material that points at it:', 'taxmod-stock') . ' '
            . \Taxmod\WordPress\Admin\Link::to(RecordPage::url($tech), $name === '' ? '#' . $tech : $name) . '</p>';

        if (! \WP_Block_Type_Registry::get_instance()->is_registered('taxmod/record')) {
            return $link . '<div class="notice notice-warning inline"><p>' . esc_html__('This record does not exist, or the Taxonomy Modeller is too old for the record view.', 'taxmod-stock') . '</p></div>';
        }

        wp_enqueue_style('taxmod-record-block');

        return $link . render_block(['blockName' => 'taxmod/record', 'attrs' => ['record' => $tech], 'innerBlocks' => []]);
    }

    /**
     * Stefan 20.12.: the material's «Extras» — with the right to change data a form of the modeller's own controls (Earth probe:
     * «Bearbeiten» showed bare text boxes), else read only like «Technische Daten».
     */
    private function extrasView(int $thing, int $node): string
    {
        $fields = $this->extrasFields($node);

        if (! current_user_can(StockRights::ofKind('extras'))) {
            return $this->recordFieldsView($thing, $node, $fields);
        }

        $formId   = 'taxmod-stock-extras-' . $thing;
        $controls = $this->stock->extrasControls($thing, self::EXTRAS_PREFIX, $formId);
        $rows     = [];

        foreach ($fields as $relation => $field) {
            $rows[] = ['label' => (string) $field['name'], 'control' => $controls[$relation] ?? ''];
        }

        return str_replace('<form ', '<form id="' . esc_attr($formId) . '" ', $this->formStart('extras'))
            . '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">'
            . ListPage::form($rows, self::saveButton()) . '</form>';
    }

    /**
     * These fields of the thing, read only.
     *
     * @param array<int, array<string, mixed>> $fields relation id → field
     */
    private function recordFieldsView(int $thing, int $node, array $fields): string
    {
        // The modeller draws the record as readers see it — units, parts and choices in their own words; the plain table
        // below is only for a modeller without that block.
        if (\WP_Block_Type_Registry::get_instance()->is_registered('taxmod/record')) {
            wp_enqueue_style('taxmod-record-block');

            return render_block(['blockName' => 'taxmod/record', 'attrs' => ['record' => $thing, 'rowFields' => implode(',', array_keys($fields))], 'innerBlocks' => []]);
        }

        $table  = $this->stock->tableOf($node);
        $refs   = [];

        foreach ($fields as $relation => $field) {
            if (! in_array($field['type'], ['text', 'int', 'decimal', 'bool', 'date', 'datetime', 'media'], true)) {
                foreach ($table->all($thing, $relation) as $value) {
                    $refs[] = (int) $value;
                }
            }
        }

        $labels = $this->stock->recordLabels(array_values(array_unique(array_filter($refs))));
        $rows   = [];

        foreach ($fields as $relation => $field) {
            $values = $table->all($thing, $relation);
            $shown  = array_map(static fn (string $v): string => isset($labels[(int) $v]) && $labels[(int) $v] !== '' ? $labels[(int) $v] : $v, $values);
            $rows[] = ['label' => $field['name'], 'control' => esc_html($shown === [] ? '—' : implode(', ', $shown))];
        }

        return ListPage::form($rows);
    }

    /** The purchases whose «Modell» is this thing. ⚠️ «Preisangaben» are not listed yet: no ability finds what points here. */
    private function purchaseView(int $thing): string
    {
        $s         = $this->stock->structure();
        $purchases = $this->stock->table('purchase');
        $about     = [];

        foreach ($purchases->ids() as $id) {
            if ((int) $purchases->first($id, $s->field('purchase_model')) === $thing) {
                $about[] = $id;
            }
        }

        $priced = [];

        if ($about === []) {
            return $this->sourcesSection($thing, []) . '<p>' . esc_html__('No order item points to this material yet.', 'taxmod-stock') . '</p>';
        }

        $money   = $this->stock->purchaseMoney($about);
        $orders  = $this->stock->table('order');
        $orderOf = $this->ordersOfPurchases();
        $name    = (string) ($this->stock->recordLabels([$thing])[$thing] ?? '');
        $group   = (string) (array_reverse($this->stock->groupPaths([$thing])[$thing] ?? [])[0] ?? '');

        $orderValue = static fn (?int $order, string $key): string => $order === null || ! $s->hasField($key) ? '' : trim((string) $orders->first($order, $s->field($key)));
        $amountOf   = static function (?string $part) use ($money, $s): string {
            $amount = $part === null ? null : $money->first((int) $part, $s->field('money_amount'));

            return $amount === null ? '—' : ListPage::number((float) $amount, 4);
        };

        // D-1249 on the material's purchases too (his report 2026-11-09 «habe kein link zur bestellung wie wirs vereinbart hatten»).
        $inbound = new \TaxmodStock\WordPress\InboundService($this->stock);

        $rows   = [];
        $firmOf = [];
        // Stage 1.3 «Wofür bestellt» am Material: each order item names its Bezug (production order, project, sale), linked home.
        $p      = $this->stock->purchasing();
        $refs   = array_filter(array_combine($about, array_map(static fn (int $id): int => $p->referenceOf($id, $purchases), $about)));
        $refIds = array_values(array_unique($refs));
        $labels = $refIds === [] ? [] : $this->stock->recordLabels($refIds);
        $nodes  = $refIds === [] ? [] : $this->stock->nodesOf($refIds);
        // Stage 1.3 (Stefan 23.12. «Ja, Bestellposition»): the item is the Vorgang — its stage beside it.
        $lotRows  = $this->stock->table('lot');
        $received = [];

        foreach ($lotRows->ids() as $lot) {
            $received[(int) $lotRows->first($lot, $s->field('lot_purchase'))] = true;
        }

        $stageWord = [
            'demand' => __('Demand', 'taxmod-stock'), 'offer' => __('Offer chosen', 'taxmod-stock'), 'list' => __('Shopping list', 'taxmod-stock'),
            'ordered' => __('Ordered', 'taxmod-stock'), 'received' => __('Received', 'taxmod-stock'), 'cancelled' => __('Cancelled', 'taxmod-stock'),
        ];
        $forOf  = static function (int $id) use ($refs, $labels, $nodes): string {
            if (! isset($refs[$id])) {
                return '';
            }

            $reference = $refs[$id];
            $node      = (int) ($nodes[$reference] ?? 0);
            $home      = (string) apply_filters('taxmod_record_home', null, $reference, $node, $node);
            $name      = (string) ($labels[$reference] ?? '#' . $reference);

            return '<br><span class="description">' . esc_html__('for', 'taxmod-stock') . ' '
                . ($home === '' ? esc_html($name) : \Taxmod\WordPress\Admin\Link::to(LogisticsShell::withOrigin($home, __('Stock', 'taxmod-stock')), $name)) . '</span>';
        };

        foreach ($about as $id) {
            $order    = $orderOf[$id] ?? null;
            $total    = $s->hasField('purchase_total_price') ? $purchases->first($id, $s->field('purchase_total_price')) : null;
            // D-933, D-1022: «Preis je Stück» is what the merchant asked, «Einstandspreis je Stück» adds the shares of shipping and fees.
            // Both are shown, each under its own name, so the row reads like the Wareneingang and Menge × Preis je Stück = Gesamtpreis.
            $net      = $purchases->first($id, $s->field('purchase_unit_price'));
            $unit     = $purchases->first($id, $s->field('purchase_landed_price')) ?? $net;
            $count    = (float) ($purchases->first($id, $s->field('purchase_quantity')) ?? 0);
            $each     = $unit === null ? null : $money->first((int) $unit, $s->field('money_amount'));
            $netEach  = $net === null ? null : $money->first((int) $net, $s->field('money_amount'));
            // Without a total of its own, the price per piece times the quantity.
            $sum      = $total !== null ? $amountOf($total) : ($netEach === null || $count <= 0.0 ? '—' : ListPage::number((float) $netEach * $count, 4));
            $article  = $s->hasField('purchase_number') ? trim((string) ($purchases->first($id, $s->field('purchase_number')) ?? '')) : '';
            // Stefan 09.12. (Design-Crawl): a purchase's name that only repeats the material of the page head is not repeated — the row
            // names it by its article number instead; never a bare record number (D-1282).
            $word     = (string) $purchases->first($id, $s->field('label'));
            $same     = \TaxmodStock\Core\PurchaseWording::repeatsMaterial($word, $name, $group);
            // Prüftor 09.12. (e2e 0.64.347): without an article number the linked «#Id», never a bare word.
            $word     = $same ? ($article !== '' ? $article : '#' . $id) : $word;
            $priced[] = ['purchase' => $id, 'number' => $article, 'date' => substr($orderValue($order, 'order_date'), 0, 10), 'price' => $each === null ? null : (float) $each,
                'firm' => $order === null ? null : ($firmOf[$order] ??= $this->stock->firmOfOrder($order))];
            // Stefan 30.12. («oben intern und unten Lieferant»): order item and order in two lines each ({@see TwoWayCell}); the
            // shop's name («Professional Sample Kit Store») said nothing the order does not, its column is gone.
            $rows[]   = [TwoWayCell::purchase($inbound, $id, $order, $word, $article) . $forOf($id),
                $order === null ? '—' : TwoWayCell::order($inbound, $order),
                esc_html($stageWord[$p->stageOf($id, $order, $orders, $purchases, $received)] ?? '—'),
                // Nacht-Review 12.12. (Datum/Zahl): date and quantity as the site writes them.
                esc_html(($date = substr($orderValue($order, 'order_date'), 0, 10)) === '' ? '—' : (ListPage::date($date) ?: $date)),
                esc_html(($bought = $purchases->first($id, $s->field('purchase_quantity'))) === null ? '—' : ListPage::number((string) $bought)),
                esc_html($amountOf($net)),
                esc_html($amountOf($unit)),
                esc_html($sum)];
        }

        return $this->sourcesSection($thing, $priced) . '<h3>' . esc_html__('Order items', 'taxmod-stock') . '</h3>'
            . \Taxmod\WordPress\Admin\Table::plain([[__('Order item', 'taxmod-stock')], [__('Order', 'taxmod-stock')], [__('Stage', 'taxmod-stock')], [__('Date', 'taxmod-stock')],
                [__('Quantity', 'taxmod-stock'), GridMarkup::NUMBER], [__('Price per piece', 'taxmod-stock'), GridMarkup::NUMBER], [__('Cost price per piece', 'taxmod-stock'), GridMarkup::NUMBER], [__('Total price', 'taxmod-stock'), GridMarkup::NUMBER]], $rows);
    }

    /**
     * C2 (D-1320): per source with a number, the supplier's current offer through `taxmod_supplier_offers` — the one with the
     * source's number, else the first of the source's firm; none found, none shown. Errors name the supplier.
     *
     * @param list<array{part: ?int, controls: array<int, string>, row: SourceRow}> $lines
     * @param array<int, string> $firms
     * @return array{rows: array<int, string>, errors: list<string>}
     */
    private function currentOffers(array $lines, array $firms): array
    {
        $rows   = [];
        $errors = [];
        $same   = static fn (string $a, string $b): bool => $a !== '' && mb_strtolower(trim($a)) === mb_strtolower(trim($b));

        foreach ($lines as $i => $line) {
            $row = $line['row'];

            if (trim($row->number) === '') {
                continue;
            }

            $answer = apply_filters(PurchasePage::OFFERS, ['list' => [], 'errors' => []], $row->number, 1);
            $list   = array_values(array_filter(is_array($answer['list'] ?? null) ? $answer['list'] : [], 'is_array'));
            $firm   = (string) ($firms[(int) $row->firm] ?? '');
            $offer  = array_values(array_filter($list, static fn (array $o): bool => $same((string) ($o['number'] ?? ''), $row->number)))[0]
                ?? array_values(array_filter($list, static fn (array $o): bool => $same((string) ($o['merchant'] ?? ''), $firm)))[0] ?? null;

            foreach ((array) ($answer['errors'] ?? []) as $merchant => $error) {
                $errors[(string) $merchant] = $merchant . ': ' . $error;
            }

            if ($offer !== null) {
                $text     = static fn (string $key): string => trim((string) ($offer[$key] ?? ''));
                // Stefan 13.12. «keine Preise»: shops like Mouser answer with price breaks only — the one for a single piece.
                $unit     = \TaxmodStock\Core\OfferComparison::pick((array) ($offer['breaks'] ?? []), 1) ?? $text('price');
                $said     = trim($text('merchant') . ' ' . ($unit === '' ? '—' : $unit . ' ' . $text('currency'))) . (isset($offer['stock']) && is_numeric($offer['stock']) ? ' · ' . sprintf(/* translators: %d: pieces in stock */ __('%d in stock', 'taxmod-stock'), (int) $offer['stock']) : '');
                $rows[$i] = $text('url') === '' ? esc_html($said) : \Taxmod\WordPress\Admin\Link::to($text('url'), $said);
            }
        }

        return ['rows' => $rows, 'errors' => array_values($errors)];
    }

    /**
     * C1 (D-1320): «Bezugsquellen» in the material's «Einkauf» — firm, number and pack content in the modeller's own controls
     * (D-1250, D-1018), the link from the firm's template (D-1249) and the price from the purchases with that number, the
     * latest and the ones before (D-1314); both only shown, never stored. No purchase, no price: «—».
     *
     * @param list<array{purchase: int, number: string, date: string, price: ?float}> $priced
     */
    private function sourcesSection(int $thing, array $priced): string
    {
        $formId = 'taxmod-stock-sources-' . $thing;
        $blank  = max(1, min(10, absint($_GET['zeilen'] ?? 1)));
        $lines  = $this->stock->sourceLines($thing, $formId, $blank);

        if ($lines === []) {
            return '';
        }

        $s      = $this->stock->structure();
        $firms  = array_replace([], ...array_values($this->stock->firms()));
        $prices = \TaxmodStock\Core\SourcePrices::of(array_map(static fn (array $l): SourceRow => $l['row'], $lines), $priced);
        $cell   = static fn (array $l, string $key): string => $s->hasField($key) ? ($l['controls'][$s->field($key)] ?? '') : '';
        // D-1019: the pack content counts in the material's base unit — shown beside the number, never typed; an empty one
        // means one piece only where that unit is «Stück», otherwise nothing is known (architecture, 2026-11-13).
        $unit    = $this->stock->unitWords([$thing])[$thing];
        $empty   = $unit === __('pcs', 'taxmod-stock') ? '1' : '—';
        // Nacht-Review 12.12. (N1): the modeller's frame for a quantity sizes the input to a number (6em instead of a text
        // field), so the table keeps inside the card on a usual window.
        $content = static fn (array $l): string => '<span class="taxmod-quantity">' . preg_replace('/<input\b(?![^>]*type="hidden")/', '<input placeholder="' . esc_attr($empty) . '"', $cell($l, 'source_content'), 1)
            . '<span class="taxmod-quantity-unit taxmod-stock-unit">' . esc_html($unit) . '</span></span>';
        $price  = static fn (array $p): string => $p['price'] === null ? '—' : ListPage::number($p['price'], 4) . ($p['date'] === '' ? '' : ' (' . ListPage::date(substr($p['date'], 0, 10)) . ')');
        $more   = add_query_arg(['page' => self::PAGE, 'tab' => 'material', 'thing' => $thing, 'view' => 'einkauf', 'zeilen' => $blank + 1], admin_url('admin.php'));
        // C2 (D-1320): the suppliers' current offer per source, asked only on request — each a call to the supplier.
        $asking = has_filter(PurchasePage::OFFERS) !== false;
        $offers = $asking && absint($_GET['angebote'] ?? 0) === 1 ? $this->currentOffers($lines, $firms) : null;
        $fetch  = add_query_arg(['page' => self::PAGE, 'tab' => 'material', 'thing' => $thing, 'view' => 'einkauf', 'angebote' => 1], admin_url('admin.php'));
        // Stefan 13.12. («da passiert nix … kann man nicht suchen»): without a source number the suppliers are searched as in the
        // offers of a demand — maker numbers, then the name made searchable (offerQueries); the hits stand below the sources.
        $numbered = array_filter($lines, static fn (array $l): bool => trim($l['row']->number) !== '') !== [];
        $search   = $offers !== null && ! $numbered ? $this->searchOffers($thing) : null;
        $fetchBtn = ListPage::button(__('Get quotes', 'taxmod-stock'), $fetch, attributes: ['title' => $numbered
            ? __('Asks the connected suppliers (e.g. DigiKey, Farnell, TME, Mouser) per source number for the current price and stock; the result is in the column «Quote». Nothing is saved.', 'taxmod-stock')
            : __('No source with a number yet: searches the connected suppliers with the material\'s manufacturer number or name; the hits are listed under the sources. Nothing is saved.', 'taxmod-stock')]);
        $nothing  = $offers !== null && $numbered && $offers['rows'] === [] && $offers['errors'] === []
            ? '<div class="notice notice-info inline"><p>' . esc_html__('No supplier delivered a quote for the sources\' numbers.', 'taxmod-stock') . '</p></div>' : '';
        $html   = '<h3>' . esc_html__('Sources', 'taxmod-stock') . '</h3>'
            . '<form method="post" id="' . esc_attr($formId) . '" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="booking" value="quellen">'
            . '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . Bar::buttons([[self::saveButton()], [ListPage::button(__('+ Row', 'taxmod-stock'), $more, attributes: ['title' => __('Show another empty row for a source.', 'taxmod-stock')])],
                ...($asking ? [[$fetchBtn]] : [])])
            . ($offers === null ? '' : implode('', array_map(static fn (string $e): string => '<div class="notice notice-warning inline"><p>' . esc_html($e) . '</p></div>', $offers['errors'])))
            . $nothing;
        // G24 (Stefan 21.12. «same look = same building block»): the modeller's plain table (Nacht-Review 12.12., N1: it rolls in its frame).
        $columns = [[__('Company', 'taxmod-stock')], [__('Number', 'taxmod-stock')], ...($s->hasField('source_content') ? [[__('Pack content', 'taxmod-stock')]] : []),
            [sprintf(/* translators: %s: the material's base unit */ __('Last price per %s', 'taxmod-stock'), $unit)], [__('History', 'taxmod-stock')],
            ...($offers === null ? [] : [[__('Quote', 'taxmod-stock')]]), [__('Remove', 'taxmod-stock')]];
        $cells   = [];

        foreach ($lines as $i => $line) {
            $row     = $line['row'];
            $link    = $row->firm === null ? null : \TaxmodStock\Core\PlatformLink::filled($this->stock->linkTemplates((string) ($firms[$row->firm] ?? ''))['product'], $row->number);
            $history = $prices[$i] ?? [];
            // Stefan 10.12. («Alle Sätze durch…» abgeschnitten): the firm's chooser takes the modeller's standard width.
            $cells[] = [
                '<span class="taxmod-cell-chooser">' . ($line['part'] === null ? '' : '<input type="hidden" name="quelle[' . $i . '][part]" value="' . esc_attr((string) $line['part']) . '">') . $cell($line, 'source_firm') . '</span>',
                // D-1680: the supplier's page opens where Link decides (a foreign site: a new tab).
                $cell($line, 'source_number') . ($link === null ? '' : ' ' . ListPage::iconLink('external', __('Open at the supplier', 'taxmod-stock'), $link)),
                ...($s->hasField('source_content') ? ['<span class="taxmod-nowrap">' . $content($line) . '</span>'] : []),
                esc_html($history === [] ? '—' : $price($history[0])),
                count($history) < 2 ? '' : '<details><summary>' . esc_html(sprintf(/* translators: %d: earlier purchases */ _n('%d earlier order item', '%d earlier order items', count($history) - 1, 'taxmod-stock'), count($history) - 1)) . '</summary>'
                    . implode('<br>', array_map(static fn (array $p): string => esc_html($price($p)), array_slice($history, 1))) . '</details>',
                ...($offers === null ? [] : [$offers['rows'][$i] ?? '—']),
                $line['part'] === null ? '' : ListPage::field(InputKind::Tick, 'quelle[' . $i . '][remove]', '1'),
            ];
        }

        return $html . \Taxmod\WordPress\Admin\Table::plain($columns, $cells) . '</form>' . ($search ?? '');
    }

    /**
     * Stefan 13.12.: the suppliers searched for a material without a source number — the same terms as the offers of a demand
     * (D-1758: maker numbers first, the name only when they found nothing), shown as a plain list with the shop's link.
     */
    private function searchOffers(int $thing): string
    {
        $label  = (string) ($this->stock->recordLabels([$thing])[$thing] ?? '');
        $found  = [];
        $errors = [];
        $asked  = [];
        $seen   = [];

        foreach (array_slice($this->stock->offerQueries($thing, $label), 0, 4) as $term) {
            if ($term['name'] && $found !== []) {
                continue;
            }

            $answer  = apply_filters(PurchasePage::OFFERS, ['list' => [], 'errors' => [], 'notes' => []], $term['query'], 1);
            $asked[] = $term['query'] . ' (' . $term['why'] . ')';
            $errors += (array) ($answer['errors'] ?? []);

            foreach (is_array($answer['list'] ?? null) ? array_filter($answer['list'], 'is_array') : [] as $offer) {
                $key = mb_strtolower(trim((string) ($offer['merchant'] ?? '')) . '|' . trim((string) ($offer['number'] ?? '')));

                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    $found[]    = $offer;
                }
            }
        }

        $html = '<h3>' . esc_html__('Quotes found', 'taxmod-stock') . '</h3>'
            . ($asked === [] ? '' : '<p class="description">' . esc_html(sprintf(/* translators: %s: the terms searched */ __('Searched with: %s', 'taxmod-stock'), implode(' · ', $asked))) . '</p>');

        foreach ($errors as $merchant => $error) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html($merchant . ': ' . $error) . '</p></div>';
        }

        // Stefan 13.12. «nicht verfügbare rausfiltern»: only what a shop has in stock; how many were left out is said. An offer
        // without a stock figure (AliExpress search) is not known to be out of stock and stays (Earth e2e 18.12., as #534).
        $all   = count($found);
        $found = array_values(array_filter($found, static fn (array $o): bool => ! isset($o['stock']) || ! is_numeric($o['stock']) || (int) $o['stock'] > 0));

        if ($all > count($found)) {
            $html .= '<p class="description">' . esc_html(sprintf(/* translators: %d: offers left out */ _n('%d hits without stock hidden.', '%d hits without stock hidden.', $all - count($found), 'taxmod-stock'), $all - count($found))) . '</p>';
        }

        if ($found === []) {
            return $html . '<div class="notice notice-info inline"><p>' . esc_html__('No supplier delivered an available quote. Enter the source by hand above.', 'taxmod-stock') . '</p></div>';
        }

        // Stefan 13.12. «nur die 500er sollten priorisiert werden»: cheapest first, then those naming more of
        // the material's values ahead (the parts of its name, quantities by value).
        $each  = static fn (array $o): float => (float) (\TaxmodStock\Core\OfferComparison::pick((array) ($o['breaks'] ?? []), 1) ?? (is_numeric($o['price'] ?? null) ? $o['price'] : PHP_FLOAT_MAX));
        usort($found, static fn (array $a, array $b): int => $each($a) <=> $each($b));
        $found = \TaxmodStock\Core\OfferComparison::matchFirst($found, explode('·', $label));
        $rows  = [];
        // Stefan 13.12. «keine Preise»: shops like Mouser answer with price breaks only — the one for a single piece.
        $unit = static fn (array $o): string => \TaxmodStock\Core\OfferComparison::pick((array) ($o['breaks'] ?? []), 1) ?? trim((string) ($o['price'] ?? ''));

        foreach (array_slice($found, 0, 20) as $offer) {
            $text   = static fn (string $key): string => trim((string) ($offer[$key] ?? ''));
            $number = $text('url') === '' ? esc_html($text('number')) : \Taxmod\WordPress\Admin\Link::to($text('url'), $text('number'));
            $rows[] = [esc_html($text('merchant')), $number, esc_html($text('name') !== '' ? $text('name') : $text('description')),
                esc_html($unit($offer) === '' ? '—' : $unit($offer) . ' ' . $text('currency')),
                esc_html(isset($offer['stock']) && is_numeric($offer['stock']) ? (string) (int) $offer['stock'] : '—')];
        }

        return $html . \Taxmod\WordPress\Admin\Table::plain([[__('Supplier', 'taxmod-stock')], [__('Item no.', 'taxmod-stock')], [__('Description', 'taxmod-stock')],
            [__('Price per piece', 'taxmod-stock'), GridMarkup::NUMBER], [__('In stock', 'taxmod-stock'), GridMarkup::NUMBER]], $rows);
    }

    /** D-997, tab «Lager»: Standard-Lagerort, Mindestbestand, Einzelstück (and «Verwendung» where it is set up). */
    private function lagerView(int $thing): string
    {
        $s      = $this->stock->structure();
        $record = $this->stock->things()->lagerOf($thing);
        $lager  = $this->stock->table('lager');
        $value  = static fn (string $key): string => $record === null || ! $s->hasField($key) ? '' : (string) $lager->first($record, $s->field($key));
        // D-1308: «Speichern» in the toolbar above the form.
        // A22, D-089: who else has this Lager record open — advisory only.
        $html   = $this->lagerConflict($thing) . ($record !== null && method_exists(\Taxmod\WordPress\ModelDoor::class, 'presence') ? \Taxmod\WordPress\ModelDoor::presence($record) : '')
            . $this->formStart('lager') . '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">'
            // A22 (D-1148): what the form read, so a save over somebody else's is refused instead of overwriting it.
            . '<input type="hidden" name="' . esc_attr(self::VERSIONS) . '" value="' . esc_attr($this->stock->stampOf($record === null ? [] : [$record])) . '">';
        $rows   = [];

        if ($s->hasField('lager_location')) {
            // D-1360, his word 2026-11-14 «einmal im Erdgeschoss und einmal im Obergeschoss … das erste erstmal angezeigt»: every
            // Standard-Lagerort in its order, the first is the proposal, and one free chooser for another.
            $places  = $record === null ? [] : array_values(array_filter(array_map('intval', $lager->all($record, $s->field('lager_location')))));
            $control = '';

            foreach ([...$places, 0] as $i => $place) {
                $control .= '<div class="taxmod-space-below-4px">' . $this->stock->placeChooser('locations[' . $i . ']', $place) . '</div>';
            }

            $rows[] = ['label' => __('Default storage places', 'taxmod-stock'), 'control' => $control
                . '<p class="description">' . esc_html__('The first is the suggestion in goods in and when booking in; leaving one empty removes it.', 'taxmod-stock') . '</p>'];
        }

        $rows[] = ['label' => __('Minimum stock', 'taxmod-stock'), 'control' => ListPage::quantity('minimum', $this->stock->unitWords([$thing])[$thing] ?? '', (string) $value('lager_min'), ['pattern' => '[0-9]*'])];
        $rows[] = ['label' => __('Single item', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Tick, 'single', '1', ['checked' => (string) $value('lager_single') === '1'])];

        if ($s->hasField('lager_use') && $this->stock->uses() !== []) {
            $rows[] = ['label' => __('Use', 'taxmod-stock'), 'control' => SelectMarkup::of('use', $this->stock->uses(), $value('lager_use'), nothingWord: '—')];
        }

        if ($s->hasField('lager_unit') && $s->hasField('lager_prefix')) {
            $units  = $this->stock->baseUnits();
            $rows[] = ['label' => __('Base unit', 'taxmod-stock'), 'control' => SelectMarkup::of('prefix', $units['prefixes'], $value('lager_prefix'), nothingWord: '—') . ' '
                . SelectMarkup::of('unit', $units['units'], $value('lager_unit'), nothingWord: '—')
                . '<p class="description">' . esc_html__('What the stock counts in, e.g. milli + litre for ml. Without a value: pieces.', 'taxmod-stock') . '</p>'];
        }

        return $html . ListPage::form($rows, self::saveButton()) . '</form>';
    }

    /**
     * D-997, tab «Bestand»: where the lots lie — one row per lot and place, since an Umbuchung may move part of a lot
     * (D-1039) — with «Umbuchen» and «Ausbuchen», and the Vorgänge of each lot below. The list is a card of its own below the
     * record (D-1675 (4)); reservations, misplaced lots, the set and the cost breakdown stay in the tab.
     *
     * @return array{details: string, sections: list<array{title: string, html: string}>}
     */
    private function stockView(int $thing): array
    {
        $s       = $this->stock->structure();
        $ledger  = $this->stock->ledger();
        $lots    = $this->stock->table('lot');
        $money   = $this->stock->lotMoney($ledger->lotsOf($thing));
        $places  = $this->stock->places();
        $moves   = $this->movements($ledger->lotsOf($thing), $thing);
        $flags   = $this->stock->reservedPlaces();
        $rows    = '';
        $charges = $this->charges($ledger->lotsOf($thing));
        $name    = (string) ($this->stock->recordLabels([$thing])[$thing] ?? '');
        $orderOf = $this->ordersOfPurchases();
        // D-1342, his wish «ein Kreis mit einem Strich durch in Rot … Tooltip … muss noch getestet werden».
        $blocked = $this->stock->blockedLots($ledger->lotsOf($thing));
        // Stage 1.2 «Sperren mit Grund»: a lot blocked at itself or at its place, the reason as tooltip.
        $reasons = $this->stock->blockReasons($ledger->lotsOf($thing));
        // His question 2026-11-30 «'Ne Position mit Menge null»: a lot that lies nowhere stays out unless asked for.
        $empties = array_values(array_filter($ledger->lotsOf($thing), $ledger->isEmpty(...)));
        $showAll = ($_GET[self::SHOWS_EMPTY] ?? '') === '1';
        $ticks   = 0;
        // Stefan 2026-12-02 «wert ohne einheit … kein feld aus dem feldkatalog?»: «Wert je Stück» in the modeller's words, with
        // its unit (D-1291), one run for all lots.
        $valueWords = $this->stock->fieldWords($ledger->lotsOf($thing), ['lot_value'])['lot_value'] ?? [];
        // Prüftor 09.12. (e2e 0.64.347): the purchase by its article number, as on «Einkauf»; the linked «#Id» only without one.
        $bought     = array_values(array_unique(array_filter(array_map(static fn (int $lot): int => (int) ($lots->first($lot, $s->field('lot_purchase')) ?? 0), $ledger->lotsOf($thing)))));
        $boughtAs   = $this->stock->recordsOf('purchase', $bought);
        $articleOf  = static fn (int $purchase): string => $s->hasField('purchase_number') ? trim((string) ($boughtAs->first($purchase, $s->field('purchase_number')) ?? '')) : '';
        $twoWay     = new \TaxmodStock\WordPress\InboundService($this->stock);

        foreach ($ledger->lotsOf($thing) as $lot) {
            if (! $showAll && in_array($lot, $empties, true)) {
                continue;
            }

            $value    = $lots->first($lot, $s->field('lot_value'));
            $amount   = $value === null ? null : $money->first((int) $value, $s->field('money_amount'));
            $purchase = $lots->first($lot, $s->field('lot_purchase'));
            $where    = $ledger->placesOf($lot) ?: [$ledger->homeOf($lot) => 0.0];
            $first    = true;

            foreach ($where as $place => $quantity) {
                // D-1227: a lot's further places and its «Vorgänge» move with its first row when the list is sorted or grouped.
                // Stefan 2026-12-02 «Massenfunktion, also umbuchen, ausbuchen, drucken»: each lot at each place can be ticked.
                $tick  = $quantity > 0.0 && $place > 0 ? ListPage::field(InputKind::Tick, 'selected[]', $lot . ':' . $place . ':' . $thing, ['form' => self::LOT_FORM, 'label' => __('Select', 'taxmod-stock')]) : '';
                $ticks += $tick === '' ? 0 : 1;
                $rows .= '<tr' . ($first ? ' id="taxmod-stock-lot-' . esc_attr((string) $lot) . '"' : ' class="taxmod-list-more"') . '><th scope="row" class="check-column">' . $tick . '</th><td>' . ($first ? '#' . esc_html((string) $lot) . (isset($reasons[$lot]) ? self::blockedMark($reasons[$lot]) : (in_array($lot, $blocked, true) ? self::blockedMark() : '')) . $this->fromSetMark($this->stock->setHeadOf($lot)) : '') . '</td>'
                    // Stefan 09.12. (Design-Crawl): «Link zum Material brauchen wir nicht, weil wir im Material uns befinden … warum nochmal
                    // auflisten?» — no column repeats the record of the page; the purchase stands between lot and place.
                    // D-1310, his wishes 2026-11-11 «Absprung zum Kauf … in einem neuen Tab», «link zur internen bestellung»: the purchase opens
                    // its order's view in the Wareneingang; without an order, its own view in «Einkauf».
                    . '<td>' . ($first ? ($purchase === null ? (($built = $this->stock->producedLots()[$lot] ?? 0) > 0 ? $this->recordLink($built, __('Production', 'taxmod-stock') . ' #' . $built) : $this->unboughtOrigin((int) $lot))
                        // Stefan 30.12.: «intern» our order item page (back to this lot), «Lieferant» its article at the platform ({@see TwoWayCell}).
                        : TwoWayCell::of('#' . (int) $purchase, PurchasePage::url(['kauf' => (string) (int) $purchase, 'return' => rawurlencode(self::lotUrl($thing, $lot))]),
                            $articleOf((int) $purchase), isset($orderOf[(int) $purchase]) && $articleOf((int) $purchase) !== '' ? $twoWay->productLink($orderOf[(int) $purchase], $articleOf((int) $purchase)) : null)) : '') . '</td>'
                    // His word 2026-11-21: «kein absprung zum ort in item» — the place opens its own page, as in the material list.
                    . '<td>'
                    . ($place > 0 && isset($places[$place]) ? \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => self::PAGE, 'tab' => 'lagerorte', 'ort' => $place], admin_url('admin.php')), $places[$place]) : esc_html($places[$place] ?? '—'))
                    . $this->reservedMark($place, $flags) . '</td><td>' . esc_html(ListPage::number($quantity)) . '</td>'
                    // Stefan 23.12. «Gesamtposition hat Preis, die Unterposition nicht»: the lot's value per piece stands in each of its rows.
                    . '<td>' . ($amount === null ? '—' : '<span data-taxmod-sort="' . esc_attr((string) $amount) . '">' . esc_html($valueWords[$lot] ?? ListPage::number((float) $amount, 4)) . '</span>') . '</td>'
                    . '<td>' . ($first ? ListPage::dateCell(substr((string) $lots->first($lot, $s->field('lot_date')), 0, 10)) : '') . '</td>'
                    . '<td class="taxmod-right taxmod-nowrap">' . ($quantity > 0.0 ? $this->transferDialog($thing, $lot, $place, $quantity, $places) : '')
                    . ' ' . $this->bookOutDialog($thing, $lot, $place, $quantity)
                    . $this->splitDialog($thing, $lot, $place, $quantity)
                    . $this->separateDialog($thing, $lot, $place, $quantity)
                    . $this->dismantleDialog($thing, $lot, $place, $quantity)
                    . ($first ? ' ' . $this->materialChangeDialog($thing, $lot) . ' ' . $this->lotLabel($thing, $lot, $name, $charges[$lot] ?? '') . ($value === null ? $this->valueDialog($thing, $lot) : '') . $this->serialDialog($thing, $lot) . $this->batchMissing($thing, $lot, $charges[$lot] ?? '') : '') . '</td></tr>';
                $first = false;
            }

            $rows .= '<tr class="taxmod-list-more"><th scope="row" class="check-column"></th><td></td><td colspan="6"><details><summary>' . esc_html__('Transactions', 'taxmod-stock') . '</summary>' . ($moves[$lot] ?? '—') . '</details></td></tr>';
        }

        $shown = count(array_filter($ledger->lotsOf($thing), static fn (int $lot): bool => $showAll || ! in_array($lot, $empties, true)));

        // Stefan 04.12.: «beim Bestand hätte ich erwartet, dass das in der Tab ist und nicht drunter» — the lots stand inside the tab,
        // with the head «Was (n)» of every list (D-1526), between the notes on top and the set and cost sections below.
        return [
            'details'  => $this->reservedOf($thing, $ledger, $flags)
                . $this->misplacedNotice(array_values(array_intersect($ledger->misplaced(), $ledger->lotsOf($thing))))
                . Screen::title(sprintf('%s (%s)', __('Stocks', 'taxmod-stock'), ListPage::count($shown))) . $this->splitLabels()
                // D-1462: one bar — the bulk choice and the filter of empty lots in the same row.
                . ($rows === '' ? $this->emptyLotsFilter($thing, count($empties), $showAll) : $this->lotsBar($thing, $this->emptyLotsFilter($thing, count($empties), $showAll, true), $ticks))
                . ($rows === '' ? '<p>' . esc_html__('No stock lot.', 'taxmod-stock') . '</p>' : \Taxmod\WordPress\Admin\Table::list([
                    [__('Lot', 'taxmod-stock'), '6em'], [__('Order item', 'taxmod-stock'), '7em'], [__('Place', 'taxmod-stock'), ''], [__('Quantity', 'taxmod-stock'), '6em'],
                    [__('Value per piece', 'taxmod-stock'), '8em'], [__('Booking date', 'taxmod-stock'), '8em'],
                ], $rows))
                . $this->setSection($thing, $ledger->lotsOf($thing))
                . $this->costSection($ledger->lotsOf($thing))
                . $this->whereUsedSection($thing)
                . $this->traceSection($thing, $ledger->lotsOf($thing))
                . $this->measureSection($thing)
                . $this->lifeSection($thing, $ledger->lotsOf($thing)),
            'sections' => [],
        ];
    }

    /**
     * The key figures of one material above its views (D-1675 (2), D-1672 (1)): the modeller's shared tiles (D-1149) — nothing
     * reserved or blocked is the shrunk tile, a stock below its minimum the red one. «Verfügbar» = Menge − reserviert − gesperrt (W1-07). The value counts each lot's rest in the site's
     * currency (D-1500).
     *
     * @return list<Tile>
     */
    private function keyTiles(int $thing): array
    {
        $s      = $this->stock->structure();
        $ledger = $this->stock->ledger();
        $lots   = $this->stock->table('lot');
        $record = $this->stock->things()->lagerOf($thing);
        $min    = $record === null ? null : $this->stock->table('lager')->first($record, $s->field('lager_min'));
        $stock  = $ledger->stockOf($thing);
        $held   = $this->stock->reservedByThing()[$thing] ?? 0.0;
        $locked = $this->stock->blockedByThing([$thing])[$thing] ?? 0.0;
        $mine   = $ledger->lotsOf($thing);
        $values = array_combine($mine, array_map(static fn (int $lot): mixed => $lots->first($lot, $s->field('lot_value')), $mine));
        $inEuro = (new \TaxmodStock\WordPress\InboundService($this->stock))->inEuro(array_map('intval', array_filter($values)));
        $worth  = 0.0;

        foreach ($values as $lot => $value) {
            $worth += $value === null ? 0.0 : $ledger->restOf($lot) * ($inEuro[(int) $value] ?? 0.0);
        }

        $tile = static fn (string $label, string $value, TileTone $tone = TileTone::Normal): Tile => new Tile($label, '', $value, [], $tone);
        $low  = $min !== null && $stock < (float) $min;

        return [
            $tile(__('Quantity', 'taxmod-stock'), ListPage::number($stock)),
            $tile(__('Reserved', 'taxmod-stock'), ListPage::number($held), $held > 0.0 ? TileTone::Normal : TileTone::Empty),
            // W1-07 (D-1342): blocked lots wait for their test — not available until it frees them.
            $tile(__('Blocked', 'taxmod-stock'), ListPage::number($locked), $locked > 0.0 ? TileTone::Normal : TileTone::Empty),
            // Stage 1.1: what is on its way, ordered and not received yet.
            $tile(__('Ordered', 'taxmod-stock'), ListPage::number($ordered = $this->stock->orderedOf($thing)), $ordered > 0.0 ? TileTone::Normal : TileTone::Empty),
            // Stage 1.2 step 3 (question 4, provisional): available = free + ordered − reserved; free already takes off reserved and blocked.
            $tile(__('Available', 'taxmod-stock'), ListPage::number($this->stock->availableOf($stock - $held - $locked, $ordered))),
            $tile(__('Value', 'taxmod-stock'), ListPage::money($worth)),
            $tile(__('Minimum stock', 'taxmod-stock'), $min === null ? '—' : ListPage::number((string) $min) . ' ' . ($low ? '✗' : '✓'), $min === null ? TileTone::Empty : ($low ? TileTone::Alert : TileTone::Normal)),
        ];
    }

    /**
     * The shared list filter (ListPage::filters) over a material's lots: without a choice, empty lots stay out; drawn only
     * where there are any.
     */
    private function emptyLotsFilter(int $thing, int $empty, bool $showAll, bool $inBar = false): string
    {
        if ($empty === 0) {
            return '';
        }

        $form = '<form method="get" id="' . esc_attr(self::LOT_FILTER_FORM) . '" action="' . esc_url(admin_url('admin.php')) . '">';

        foreach (['page' => self::PAGE, 'tab' => 'material', 'thing' => (string) $thing, 'view' => 'bestand'] as $name => $value) {
            $form .= '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }

        $filters = ListPage::filters(self::LOT_FILTER_FORM, [[self::SHOWS_EMPTY, [
            ''  => __('Without empty lots', 'taxmod-stock'),
            /* translators: %d: number of empty lots */
            '1' => sprintf(__('Also show empty lots (%d)', 'taxmod-stock'), $empty),
        ], $showAll ? '1' : '', __('Empty lots', 'taxmod-stock')]]);

        return $form . '</form>' . ($inBar ? $filters : Bar::buttons([[$filters]]));
    }

    /**
     * D-1425, his word 2026-11-17 «der presi soll transparent sein so das man das späte beim verkauf angeben kann»: per
     * completion that brought these lots in, how the price per board came about — parts, set-up, work — frozen at the receipt.
     *
     * @param list<int> $lots this material's lots
     */
    private function costSection(array $lots): string
    {
        $byDeal = [];

        foreach ($this->stock->costBreakdown($lots) as $lot => $breakdown) {
            if ($breakdown !== null) {
                $byDeal[$breakdown['deal']] ??= ['breakdown' => $breakdown, 'lots' => []];
                $byDeal[$breakdown['deal']]['lots'][] = $lot;
            }
        }

        if ($byDeal === []) {
            return '';
        }

        $things  = [];

        foreach ($byDeal as $deal) {
            $things = [...$things, ...array_column($deal['breakdown']['parts'], 'thing'), ...array_column($deal['breakdown']['scrap'], 'thing')];
        }

        $names   = $this->stock->recordLabels(array_values(array_unique($things)));
        $euro    = static fn (?float $amount): string => $amount === null ? '—' : esc_html(ListPage::number($amount, 4) . ' €');
        $name    = static fn (int $thing): string => \Taxmod\WordPress\Admin\Link::to(self::thingUrl($thing, 'bestand'), ($names[$thing] ?? '') !== '' ? $names[$thing] : '#' . $thing);
        $sources = ['lot' => __('Lot', 'taxmod-stock'), 'last_purchase' => __('last order item', 'taxmod-stock'), 'none' => __('without price', 'taxmod-stock')];
        $html    = '';

        foreach ($byDeal as $deal) {
            $b    = $deal['breakdown'];
            $rows = [];

            foreach ($b['parts'] as $part) {
                $rows[] = [
                    $name($part['thing']),
                    $part['lot'] > 0 ? \Taxmod\WordPress\Admin\ObjectNumber::link('P', (int) $part['lot'], self::lotUrl($part['thing'], $part['lot'])) : '—',
                    esc_html(ListPage::number($part['quantity'])),
                    $euro($part['unit_price']),
                    esc_html($sources[$part['source']] ?? $part['source']),
                    $part['unit_price'] === null ? '—' : $euro($part['quantity'] * $part['unit_price']),
                ];
            }

            $rows[] = ['<strong>' . esc_html__('Parts', 'taxmod-stock') . '</strong>', '', '', '', $b['complete'] ? '' : esc_html__('incomplete', 'taxmod-stock'), $euro($b['parts_total'])];
            /* translators: 1: hours, 2: wage, 3: divisor */
            $rows[] = [esc_html__('Staging', 'taxmod-stock'), '', '', '', esc_html(sprintf(__('%1$s h × %2$s €/h ÷ %3$s', 'taxmod-stock'), ListPage::number($b['setup']['hours']), ListPage::number($b['setup']['wage'], 2), ListPage::number($b['setup']['divisor']))), $euro($b['setup']['amount'])];
            /* translators: 1: minutes, 2: wage */
            $rows[] = [esc_html__('Labour', 'taxmod-stock'), '', '', '', $b['work']['minutes'] === null ? esc_html__('no time entered', 'taxmod-stock') : esc_html(sprintf(__('%1$s min × %2$s €/h', 'taxmod-stock'), ListPage::number($b['work']['minutes']), ListPage::number($b['work']['wage'], 2))), $euro($b['work']['amount'])];
            // D-1624: the test time, given when the board passed.
            if (($b['test']['minutes'] ?? null) !== null) {
                /* translators: 1: minutes, 2: wage */
                $rows[] = [esc_html__('Test', 'taxmod-stock'), '', '', '', esc_html(sprintf(__('%1$s min × %2$s €/h', 'taxmod-stock'), ListPage::number($b['test']['minutes']), ListPage::number($b['test']['wage'], 2))), $euro($b['test']['amount'])];
            }

            $rows[] = ['<strong>' . esc_html__('Sum per board', 'taxmod-stock') . '</strong>', '', '', '', '', '<strong>' . $euro($b['total']) . '</strong>'];

            $scrap = array_map(static fn (array $piece): string => esc_html(ListPage::number($piece['quantity'])) . ' × ' . $name($piece['thing']), $b['scrap']);
            $lotsShown = implode(', ', array_map(static fn (int $lot): string => LabelKind::Lot->code($lot), $deal['lots']));
            /* translators: 1: the order's record, 2: date, 3: the lots */
            $title = sprintf(__('Calculation order #%1$d of %2$s (%3$s)', 'taxmod-stock'), $b['order'], ListPage::date(substr((string) $b['date'], 0, 10)), $lotsShown);

            $html .= '<section class="taxmod-record-section"><h3>' . esc_html($title) . '</h3>'
                . \Taxmod\WordPress\Admin\Table::plain([[__('Material', 'taxmod-stock')], [__('Lot', 'taxmod-stock')], [__('Quantity per board', 'taxmod-stock'), GridMarkup::NUMBER],
                    [__('Unit price', 'taxmod-stock'), GridMarkup::NUMBER], [__('Source lot', 'taxmod-stock')], [__('Amount', 'taxmod-stock'), GridMarkup::NUMBER]], $rows)
                . ($scrap === [] ? '' : '<p class="description">' . esc_html__('Scrap, not included:', 'taxmod-stock') . ' ' . implode(', ', $scrap) . '</p>')
                . '</section>';
        }

        return $html;
    }

    /** D-1381: on a sub-lot, the set lot it came from, linked to that lot's row. */
    private function fromSetMark(int $head): string
    {
        if ($head <= 0) {
            return '';
        }

        $thing = $this->stock->thingOfLot($head);

        return '<br><span class="description">' . esc_html__('from set', 'taxmod-stock') . ' ' . \Taxmod\WordPress\Admin\ObjectNumber::link('P', $head, self::lotUrl($thing, $head)) . '</span>';
    }

    /**
     * Stage 1.3 «Wo verwendet» (Stefan 22.12., 74ACT00): every parts list naming this material — project, board, revision and
     * how many per board, each opening its record. Read only; nothing when no list names it.
     */
    /**
     * N3 (2.0, Idealbild «Rückverfolgung»): per lot of the material what it went into (order, sale) and, for a lot built for an
     * order, which lots it contains — each a link.
     *
     * @param list<int> $lots
     */
    private function traceSection(int $thing, array $lots): string
    {
        $trace = $this->stock->traceOfLots($lots);

        if ($trace['used'] === [] && $trace['contains'] === []) {
            return '';
        }

        $words = ['build' => __('built in', 'taxmod-stock'), 'consumption' => __('used for', 'taxmod-stock'), 'sale' => __('sold in', 'taxmod-stock'), 'loss' => __('lost', 'taxmod-stock'), 'scrap' => __('scrapped', 'taxmod-stock'), 'receipt' => __('taken for', 'taxmod-stock')];
        $refs  = array_merge([], ...array_map(static fn (array $rows): array => array_column($rows, 'reference'), array_values($trace['used'])), ...array_map(static fn (array $rows): array => array_column($rows, 'thing'), array_values($trace['contains'])));
        $names = $this->stock->recordLabels(array_values(array_unique(array_filter($refs))));
        $link  = static fn (int $id): string => \Taxmod\WordPress\Admin\Link::to(RecordPage::url($id), ($names[$id] ?? '') !== '' ? $names[$id] : '#' . $id);
        $rows  = '';

        foreach (array_values(array_unique([...array_keys($trace['used']), ...array_keys($trace['contains'])])) as $lot) {
            $into = implode('<br>', array_map(fn (array $one): string => esc_html(($words[$one['kind']] ?? $one['kind']) . ' ') . $link($one['reference'])
                . esc_html(' · ' . ListPage::number($one['quantity']) . ' · ' . ListPage::date($one['date'])), $trace['used'][$lot] ?? []));
            $has  = implode('<br>', array_map(fn (array $one): string => \Taxmod\WordPress\Admin\ObjectNumber::link('P', $one['lot'], self::lotUrl($one['thing'], $one['lot'])) . ' '
                . \Taxmod\WordPress\Admin\Link::to(self::thingUrl($one['thing'], 'bestand'), ($names[$one['thing']] ?? '') !== '' ? $names[$one['thing']] : '#' . $one['thing']) . esc_html(' · ' . ListPage::number($one['quantity'])), $trace['contains'][$lot] ?? []));
            $rows .= '<tr><td>' . \Taxmod\WordPress\Admin\ObjectNumber::link('P', $lot, self::lotUrl($thing, $lot)) . '</td><td>' . ($into === '' ? '—' : $into) . '</td><td>' . ($has === '' ? '—' : $has) . '</td></tr>';
        }

        return '<section class="taxmod-record-section"><h3>' . esc_html__('Traceability', 'taxmod-stock') . '</h3>'
            . \Taxmod\WordPress\Admin\Table::list([[__('Lot', 'taxmod-stock'), '6em'], [__('Went into', 'taxmod-stock'), ''], [__('Contains', 'taxmod-stock'), '']], $rows) . '</section>';
    }

    /**
     * N6 (2.0, Idealbild «Lebenslauf je Einzelstück»): per lot what happened to it — bookings and tests with their step results —
     * oldest first, each lot folded. Shown for a material whose pieces are tested (a protocol exists) or need a serial number;
     * the Erstmuster (B25) is marked.
     *
     * @param list<int> $lots
     */
    private function lifeSection(int $thing, array $lots): string
    {
        $protocols = $this->stock->protocolsOf($lots);
        $tested    = array_filter($protocols) !== [];

        if ($lots === [] || ! ($tested || $this->stock->serialRequired($thing))) {
            return '';
        }

        $first  = $this->stock->firstArticles([$thing])[$thing] ?? null;
        $life   = $this->stock->lifeOfLots($lots, $first);
        $refs   = [];
        $units  = [];

        foreach ($life as $events) {
            foreach ($events as $event) {
                $refs[] = (int) $event['reference'];
                $refs[] = (int) $event['place'];

                foreach ($event['steps'] as $step) {
                    $units[] = (int) $step['unit'];
                }
            }
        }

        // Units are nodes of the unit catalogue, not records: their symbol («V») comes from there (Earth 196).
        $names  = $this->stock->recordLabels(array_values(array_unique(array_filter($refs)))) + $this->stock->unitSymbols(array_values(array_unique($units)));
        $link   = static fn (int $id): string => $id > 0 ? \Taxmod\WordPress\Admin\Link::to(RecordPage::url($id), ($names[$id] ?? '') !== '' ? $names[$id] : '#' . $id) : '';
        $kinds  = ['receipt' => __('Goods in', 'taxmod-stock'), 'build' => __('Built in', 'taxmod-stock'), 'consumption' => __('Used', 'taxmod-stock'), 'sale' => __('Sold', 'taxmod-stock'),
            'loss' => __('Lost', 'taxmod-stock'), 'scrap' => __('Scrapped', 'taxmod-stock'), 'transfer' => __('Transfer', 'taxmod-stock'), 'relocation' => __('Relocation', 'taxmod-stock'),
            'count' => __('Stocktaking', 'taxmod-stock'), 'dismantle' => __('Dismantled', 'taxmod-stock'), 'other' => __('Booking', 'taxmod-stock')];
        $result = static fn (?\TaxmodStock\Core\TestResult $r): string => match ($r) {
            \TaxmodStock\Core\TestResult::Ok          => __('passed', 'taxmod-stock'),
            \TaxmodStock\Core\TestResult::Defect      => __('failed', 'taxmod-stock'),
            \TaxmodStock\Core\TestResult::Partial     => __('partly OK', 'taxmod-stock'),
            \TaxmodStock\Core\TestResult::Maintenance => __('needs maintenance', 'taxmod-stock'),
            default                                     => '—',
        };
        $html   = '';

        foreach ($life as $lot => $events) {
            if ($events === []) {
                continue;
            }

            $rows = [];

            foreach ($events as $event) {
                if ($event['what'] === 'test') {
                    $steps = implode('<br>', array_map(static fn (array $step): string => esc_html(($step['ok'] === null ? '○' : ($step['ok'] ? '✓' : '✗')) . ' ' . $step['instruction']
                        . ($step['value'] === null ? '' : ' · ' . ListPage::number($step['value']) . (($names[$step['unit']] ?? '') !== '' ? ' ' . $names[$step['unit']] : ''))
                        . ($step['firmware'] === '' ? '' : ' · ' . $step['firmware'])), $event['steps']));
                    $what  = esc_html__('Test', 'taxmod-stock') . ($event['first'] ? ' <strong>' . esc_html__('First article', 'taxmod-stock') . '</strong>' : '');
                    $rows[] = [esc_html(ListPage::date($event['date'])), $what, esc_html($result($event['result'])) . ($event['note'] === '' ? '' : '<br>' . esc_html($event['note'])) . ($steps === '' ? '' : '<br>' . $steps), $link((int) $event['reference'])];
                    continue;
                }

                $rows[] = [esc_html(ListPage::date($event['date'])), esc_html($kinds[$event['kind']] ?? $event['kind']),
                    esc_html(ListPage::number($event['quantity'])) . ($event['place'] > 0 ? ' · ' . $link((int) $event['place']) : ''), $link((int) $event['reference'])];
            }

            $serial = $this->stock->serialOf($lot);
            $title  = \Taxmod\WordPress\Admin\ObjectNumber::link('P', $lot, self::lotUrl($thing, $lot)) . ($serial === '' ? '' : ' · ' . esc_html($serial)) . ($first === $lot ? ' · ' . esc_html__('First article', 'taxmod-stock') : '');
            $html  .= '<details><summary>' . $title . '</summary>' . \Taxmod\WordPress\Admin\Table::plain([[__('Date', 'taxmod-stock')], [__('What', 'taxmod-stock')], [__('Result / quantity', 'taxmod-stock')], [__('Reference', 'taxmod-stock')]], $rows) . '</details>';
        }

        return $html === '' ? '' : '<section class="taxmod-record-section"><h3>' . esc_html__('Life history per piece', 'taxmod-stock') . '</h3>' . $html . '</section>';
    }

    /**
     * N6 (2.0, Idealbild «Messreihen»): the measured values of the material's pieces side by side — a column per measured step with
     * its unit, the latest value per lot, and smallest, largest and mean below. Nothing while no test measured anything.
     */
    private function measureSection(int $thing): string
    {
        $series = $this->stock->measureSeriesOf($thing);

        if ($series['columns'] === []) {
            return '';
        }

        $names = $this->stock->unitSymbols(array_values(array_unique(array_map('intval', array_column($series['columns'], 'unit')))));
        $head  = [[__('Lot', 'taxmod-stock')]];

        foreach ($series['columns'] as $column) {
            $head[] = [$column['instruction'] . (($names[$column['unit']] ?? '') !== '' ? ' (' . $names[$column['unit']] . ')' : ''), \Taxmod\WordPress\Draw\GridMarkup::NUMBER];
        }

        $rows = [];

        foreach ($series['rows'] as $lot => $values) {
            $row = [\Taxmod\WordPress\Admin\ObjectNumber::link('P', $lot, self::lotUrl($thing, $lot))];

            foreach (array_keys($series['columns']) as $col) {
                $row[] = isset($values[$col]) ? esc_html(ListPage::number($values[$col]['value'])) . ($values[$col]['tests'] > 1 ? ' <span class="description">(' . esc_html(sprintf(/* translators: %d: how many tests measured it */ __('%d tests', 'taxmod-stock'), $values[$col]['tests'])) . ')</span>' : '') : '—';
            }

            $rows[] = $row;
        }

        foreach (['min' => __('Smallest', 'taxmod-stock'), 'max' => __('Largest', 'taxmod-stock'), 'mean' => __('Mean', 'taxmod-stock')] as $key => $label) {
            $rows[] = ['<strong>' . esc_html($label) . '</strong>', ...array_map(static fn (array $c): string => esc_html(ListPage::number($c[$key])), $series['columns'])];
        }

        return '<section class="taxmod-record-section"><h3>' . esc_html__('Measurement series', 'taxmod-stock') . '</h3>' . \Taxmod\WordPress\Admin\Table::plain($head, $rows) . '</section>';
    }

    private function whereUsedSection(int $thing): string
    {
        $used = $this->stock->whereUsed($thing);

        if ($used === []) {
            return '';
        }

        $names = $this->stock->recordLabels(array_values(array_unique(array_filter(array_merge(array_column($used, 'project'), array_column($used, 'board'), array_column($used, 'revision'))))));
        $link  = static fn (int $id): string => $id > 0 ? \Taxmod\WordPress\Admin\Link::to(RecordPage::url($id), ($names[$id] ?? '') !== '' ? $names[$id] : '#' . $id) : '—';
        $rows  = '';

        foreach ($used as $row) {
            $rows .= '<tr><td>' . $link($row['project']) . '</td><td>' . $link($row['board']) . '</td><td>' . $link($row['revision']) . '</td><td>' . esc_html(ListPage::number($row['count'])) . '</td></tr>';
        }

        return '<section class="taxmod-record-section"><h3>' . esc_html(sprintf('%s (%s)', __('Where used', 'taxmod-stock'), ListPage::count(count($used)))) . '</h3>'
            . \Taxmod\WordPress\Admin\Table::list([
                [__('Project', 'taxmod-stock'), ''], [__('Board', 'taxmod-stock'), ''], [__('Revision', 'taxmod-stock'), ''], [__('Per board', 'taxmod-stock'), '7em'],
            ], $rows) . '</section>';
    }

    /**
     * D-1381, his words 2026-11-15 «ein bestand der unterbestände hat»: below a set's lots, what each set lot holds against
     * what the set should contain — a section per set lot in the record's layout (D-1376); the set's wanted content alone
     * while no lot of it holds anything yet.
     *
     * @param list<int> $lots this material's lots
     */
    private function setSection(int $thing, array $lots): string
    {
        // Stage 1.4: a kit of the manufacturing shows its revision's content as the target, like a set its «Set-Inhalt».
        $kit      = $this->stock->kitOf($thing);
        $wanted   = $kit['content'] ?? [];
        $holdings = $this->stock->setHoldings($lots);
        $mine     = array_keys($holdings);

        if ($wanted === [] && $mine === []) {
            return '';
        }

        $places = $this->stock->places();
        $names  = $this->stock->recordLabels(array_values(array_unique(array_merge(array_keys($wanted), ...array_map(static fn (array $held): array => array_column($held, 'thing'), array_values($holdings))))));
        $words  = ['ok' => __('complete', 'taxmod-stock'), 'weniger' => __('less', 'taxmod-stock'), 'mehr' => __('more', 'taxmod-stock'),
            'fehlt' => __('missing', 'taxmod-stock'), 'nicht im Set' => __('not in the set', 'taxmod-stock')];
        $html   = '';
        $broken = [];

        foreach ($mine === [] ? [0] : $mine as $head) {
            $held   = $holdings[$head] ?? [];

            // L1: checked against what the lot holds now — a part taken out later makes the kit incomplete.
            if ($head > 0 && $wanted !== [] && ! \TaxmodStock\Core\SetContent::complete(\TaxmodStock\Core\SetContent::rows($wanted, array_map(static fn (array $one): array => ['lot' => $one['lot'], 'thing' => $one['thing'], 'quantity' => $one['quantity']], $held)))) {
                $broken[] = \Taxmod\WordPress\Admin\ObjectNumber::link('P', $head, self::lotUrl($thing, $head));
            }
            $where  = array_column($held, 'places', 'lot');

            $rows = '';

            foreach (\TaxmodStock\Core\SetContent::rows($wanted, array_map(static fn (array $one): array => ['lot' => $one['lot'], 'thing' => $one['thing'], 'quantity' => $one['quantity']], $held)) as $row) {
                $at = [];

                foreach ($row['lots'] as $sub) {
                    foreach (array_keys(array_filter($where[$sub] ?? [], static fn (float $q): bool => $q > 0.0)) as $place) {
                        $at[] = \Taxmod\WordPress\Admin\ObjectNumber::link('P', (int) $sub, self::lotUrl($row['thing'], $sub)) . ' ' . esc_html($places[$place] ?? '#' . $place);
                    }
                }

                $rows .= '<tr><th scope="row" class="check-column"></th><td>' . \Taxmod\WordPress\Admin\Link::to(self::thingUrl($row['thing'], 'bestand'), ($names[$row['thing']] ?? '') !== '' ? $names[$row['thing']] : '#' . $row['thing']) . '</td>'
                    . '<td>' . ($at === [] ? '—' : implode('<br>', $at)) . '</td>'
                    . '<td>' . esc_html(ListPage::number($row['held'])) . '</td><td>' . esc_html($row['wanted'] === null ? '—' : ListPage::number($row['wanted'])) . '</td>'
                    . '<td>' . esc_html($words[$row['state']] ?? $row['state']) . '</td><td></td></tr>';
            }

            $title = $head > 0
                /* translators: %s: the set lot's code (P-123) */
                ? sprintf(__('Content of set lot %s', 'taxmod-stock'), LabelKind::Lot->code($head))
                : (($kit['source'] ?? '') === 'revision' ? __('Kit content (target, from the revision\'s parts list)', 'taxmod-stock') : __('Set content (target)', 'taxmod-stock'));
            $html .= '<section class="taxmod-record-section"><h3>' . esc_html($title) . '</h3>' . ($head > 0 ? $this->setChangeForm($thing, $head) : '') . Bar::list('') . \Taxmod\WordPress\Admin\Table::list([
                [__('Material', 'taxmod-stock'), ''], [__('Lot and place', 'taxmod-stock'), ''], [__('Actual', 'taxmod-stock'), '6em'], [__('Expected', 'taxmod-stock'), '6em'], [__('Status', 'taxmod-stock'), '8em'],
            ], $rows) . '</section>';
        }

        return $this->packDialog($thing, $wanted, $names) . ($broken === [] ? '' : '<p class="taxmod-warning taxmod-semibold">'
            /* translators: %s: links to the incomplete set lots */
            . sprintf(esc_html(_n('Incomplete: %s — a part is missing or short against the target.', 'Incomplete: %s — parts are missing or short against the target.', count($broken), 'taxmod-stock')), implode(', ', $broken)) . '</p>') . $html;
    }

    /** The lots an «Umbuchen» names: the line's lots (D-1181) or its one lot. @return list<int> */
    private static function postedLots(): array
    {
        $lots = isset($_POST['lots']) ? array_values(array_filter(array_map('absint', explode(',', sanitize_text_field(wp_unslash((string) $_POST['lots'])))))) : [];

        return $lots !== [] ? $lots : array_values(array_filter([absint($_POST['lot'] ?? 0)]));
    }

    /**
     * Umbuchung #140497: an «Umbuchen» with «Quelle danach leer» while other lots of its material still lie at the place is held
     * back like D-1438 — the posted fields wait per user, the page comes back with the question open. Nothing is booked.
     */
    private function askAboutOtherLots(): void
    {
        $lots = self::postedLots();
        $from = absint($_POST['from'] ?? 0);

        if ($lots === [] || $from <= 0) {
            return;
        }

        $others = $this->stock->otherLotsAt($lots, $from);

        if ($others === []) {
            return;
        }

        set_transient(self::OTHERS_QUESTION . get_current_user_id(), [
            'thing'      => absint($_POST['thing'] ?? 0),
            'lot'        => $lots[0],
            'lots'       => count($lots) > 1 ? implode(',', $lots) : '',
            'from'       => $from,
            'location'   => absint($_POST['location'] ?? 0),
            'quantity'   => sanitize_text_field(wp_unslash((string) ($_POST['quantity'] ?? ''))),
            'return_tab' => sanitize_key((string) ($_POST['return_tab'] ?? '')),
            'return_ort' => absint($_POST['return_ort'] ?? 0),
            'others'     => $others,
        ], HOUR_IN_SECONDS);

        wp_safe_redirect(wp_get_referer() ?: add_query_arg(['page' => self::PAGE, 'tab' => 'material'], admin_url('admin.php')));
        exit;
    }

    /**
     * Umbuchung #140497: the question for the held-back Umbuchung — «Alle mitnehmen» moves the other lots along, «Trotzdem
     * ausbuchen» books them out by stocktaking as D-1438 does, «Abbrechen» books nothing.
     */
    private function otherLotsQuestion(): string
    {
        $key  = self::OTHERS_QUESTION . get_current_user_id();
        $held = get_transient($key);

        if (! is_array($held) || ! is_array($held['others'] ?? null)) {
            return '';
        }

        delete_transient($key);

        $thing  = (int) $held['thing'];
        $from   = (int) $held['from'];
        $this->prefetchRowFacts([$thing]);
        $name   = $this->rowFacts['name'][$thing] ?? '';
        $name   = $name === '' ? '#' . $thing : $name;
        $place  = $this->stock->places()[$from] ?? '#' . $from;
        $hidden = '<input type="hidden" name="source_empty" value="1"><input type="hidden" name="others_checked" value="1">';

        foreach (['thing', 'lot', 'lots', 'from', 'location', 'quantity', 'return_tab', 'return_ort'] as $field) {
            if ((string) $held[$field] !== '' && (string) $held[$field] !== '0') {
                $hidden .= '<input type="hidden" name="' . esc_attr($field) . '" value="' . esc_attr((string) $held[$field]) . '">';
            }
        }

        $items = '';
        $sum   = 0.0;

        foreach ($held['others'] as $lot => $rest) {
            $sum   += (float) $rest;
            $items .= '<li>' . esc_html(LabelKind::Lot->code((int) $lot) . ' · ' . ListPage::number((float) $rest)) . '</li>';
        }

        $switch = 'taxmod-stock-other-lots-' . (int) $held['lot'] . '-' . $from;
        $body   = '<p>' . esc_html(sprintf(
            /* translators: 1: number of lots, 2: material, 3: place, 4: their quantity */
            __('%1$d more lot(s) of %2$s still lie at %3$s (together %4$s). «Source empty afterwards» would book them out to 0 by stocktaking.', 'taxmod-stock'),
            count($held['others']),
            $name,
            $place,
            ListPage::number($sum)
        )) . '</p><ul>' . $items . '</ul>' . $hidden;
        $foot   = '<input type="hidden" name="booking" value="umbuchen">'
            . ListPage::button(__('Move them along', 'taxmod-stock'), '', true, 'others_answer', 'mit')
            . ListPage::button(__('Book them out anyway', 'taxmod-stock'), '', false, 'others_answer', 'aus');

        // His word 2026-11-21: «evtl umbuche vorher verstecken» — the question stays alone (assets/dialog-alone.js).
        self::enqueueDialogAlone();

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-taxmod-stock-alone="' . esc_attr($switch) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . DialogMarkup::of(
                $switch,
                '',
                esc_html(sprintf(
                    /* translators: 1: material, 2: place */
                    __('More lots at the place? %1$s at %2$s', 'taxmod-stock'),
                    $name,
                    $place
                )),
                $body,
                $foot,
                'screen-reader-text',
                '',
                __('Cancel', 'taxmod-stock'),
                true
            )
            . '</form>';
    }

    /**
     * D-1438: an «Umbuchen» without the tick that leaves its material's place empty in the system is held back — the posted
     * fields wait per user and the page comes back with the question open. Nothing is booked by this submit.
     */
    private function askIfSourceEmpty(): void
    {
        $lots     = isset($_POST['lots']) ? array_values(array_filter(array_map('absint', explode(',', sanitize_text_field(wp_unslash((string) $_POST['lots'])))))) : [];
        $lot      = $lots[0] ?? absint($_POST['lot'] ?? 0);
        $from     = absint($_POST['from'] ?? 0);
        $quantity = sanitize_text_field(wp_unslash((string) ($_POST['quantity'] ?? '')));
        $amount   = (float) DecimalText::typed($quantity);

        $rest     = $lot > 0 && $from > 0 ? $this->stock->restOfThingAt($lot, $from) : 0.0;

        // Earth r85: more than lies there is no «empty afterwards» — not asked, the booking refuses it with its words.
        if ($lot <= 0 || $from <= 0 || $amount <= 0.0 || $amount < $rest - 1e-9 || $amount > $rest + 1e-9) {
            return;
        }

        set_transient(self::EMPTY_QUESTION . get_current_user_id(), [
            'thing'      => absint($_POST['thing'] ?? 0),
            'lot'        => $lot,
            'lots'       => count($lots) > 1 ? implode(',', $lots) : '',
            'from'       => $from,
            'location'   => absint($_POST['location'] ?? 0),
            'quantity'   => $quantity,
            'return_tab' => sanitize_key((string) ($_POST['return_tab'] ?? '')),
            'return_ort' => absint($_POST['return_ort'] ?? 0),
        ], HOUR_IN_SECONDS);

        wp_safe_redirect(wp_get_referer() ?: add_query_arg(['page' => self::PAGE, 'tab' => 'material'], admin_url('admin.php')));
        exit;
    }

    /**
     * D-1438: the question «Platz leer?» for the held-back Umbuchung, open as the page arrives — «Platz ist leer» moves
     * only, «Noch dort» moves and books that much back in at the old place, as «Inventur», in the same act.
     */
    private function sourceEmptyQuestion(): string
    {
        $key  = self::EMPTY_QUESTION . get_current_user_id();
        $held = get_transient($key);

        if (! is_array($held)) {
            return '';
        }

        delete_transient($key);

        $thing  = (int) $held['thing'];
        $lot    = (int) $held['lot'];
        $from   = (int) $held['from'];
        $this->prefetchRowFacts([$thing]);
        $name   = $this->rowFacts['name'][$thing] ?? '';
        $place  = $this->stock->places()[$from] ?? '#' . $from;
        $hidden = '';

        foreach (['thing', 'lot', 'lots', 'from', 'location', 'quantity', 'return_tab', 'return_ort'] as $field) {
            if ((string) $held[$field] !== '' && (string) $held[$field] !== '0') {
                $hidden .= '<input type="hidden" name="' . esc_attr($field) . '" value="' . esc_attr((string) $held[$field]) . '">';
            }
        }

        $switch = 'taxmod-stock-source-empty-' . $lot . '-' . $from;
        $body   = '<p>' . esc_html(sprintf(
            /* translators: 1: material, 2: place */
            __('After the transfer, according to the system nothing of %1$s lies at %2$s. Is there still stock?', 'taxmod-stock'),
            $name === '' ? '#' . $thing : $name,
            $place
        )) . '</p>'
            . $hidden . '<input type="hidden" name="source_checked" value="1">'
            . self::actForm([['label' => __('Still there', 'taxmod-stock'), 'control' => $this->stock->consumptionControls()['quantity'],
                'hint' => __('Whatever still lies at the old place: booked in there with the transfer as stocktaking. Leave empty if the place is empty.', 'taxmod-stock')]]);
        $foot   = '<input type="hidden" name="booking" value="umbuchen">'
            . ListPage::button(__('Place is empty', 'taxmod-stock'), '', true, 'source_answer', 'leer')
            . ListPage::button(__('Book in still there', 'taxmod-stock'), '', false, 'source_answer', 'noch');

        // His word 2026-11-21: «evtl umbuche vorher verstecken» — the question stays alone (assets/dialog-alone.js).
        self::enqueueDialogAlone();

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-taxmod-stock-alone="' . esc_attr($switch) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . DialogMarkup::of(
                $switch,
                '',
                esc_html(sprintf(
                    /* translators: 1: material, 2: place */
                    __('Place empty? %1$s at %2$s', 'taxmod-stock'),
                    $name === '' ? '#' . $thing : $name,
                    $place
                )),
                $body,
                $foot,
                'screen-reader-text',
                '',
                __('Cancel', 'taxmod-stock'),
                true
            )
            . '</form>';
    }

    /**
     * D-1039: «Umbuchen» in the shared dialog — how much (all of it unless he says less) and to which place.
     *
     * @param array<int, string> $places
     */
    private function transferDialog(int $thing, int $lot, int $from, float $quantity, array $places, int $returnPlace = 0, bool $toList = false, array $merged = [], int $preset = 0): string
    {
        $body = '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '"><input type="hidden" name="lot" value="' . esc_attr((string) $lot) . '">'
            // D-1181: a line standing for several lots of the same data moves from them oldest first.
            . (count($merged) > 1 ? '<input type="hidden" name="lots" value="' . esc_attr(implode(',', array_map('intval', $merged))) . '">' : '')
            . '<input type="hidden" name="from" value="' . esc_attr((string) $from) . '">'
            . self::actForm([
                ['label' => __('Quantity', 'taxmod-stock'), 'control' => ListPage::quantity('quantity', $this->stock->unitWords([$thing])[$thing] ?? '', ListPage::number($quantity)),
                    'hint' => __('Less than everything splits the lot over two places.', 'taxmod-stock')],
                ['label' => __('To', 'taxmod-stock'), 'control' => $this->stock->placeChooser('location', $preset !== $from ? $preset : 0, '', [$from], title: __('Target storage place', 'taxmod-stock')),
                    // Stefan 03.12. «beim zweiten Mal taucht die Box nicht in der Suche auf»: the place the lot lies at now cannot be its
                    // goal, and the dialog says which one that is.
                    'hint' => __('Books the quantity off the previous place and onto the new one, as transaction «Transfer»; «Cancel booking» at the transactions takes it back.', 'taxmod-stock')
                        . ' ' . sprintf(
                            /* translators: %s: the place the lot lies at now */
                            __('The place where the lot lies now cannot be chosen: %s.', 'taxmod-stock'),
                            $places[$from] ?? '#' . $from
                        )],
                // D-1414, changed by his word 2026-11-18 08:08 «eher … so eine Checkbox … Wenn der Benutzer sagt, ach, jetzt ist der
                // Platz leer, dann kann er das ticken. Ansonsten wird nichts Inventur gebucht»: off by default; the tick is the consent.
                ['label' => __('Source empty', 'taxmod-stock'), 'control' => '<label>' . ListPage::field(InputKind::Tick, 'source_empty', '1') . ' '
                    . esc_html(sprintf(
                        /* translators: %s: quantity at the source now */
                        __('Source empty afterwards: book out what remains at the old place (now %s) to 0 by stocktaking', 'taxmod-stock'),
                        ListPage::number($quantity)
                    )) . '</label>',
                    // Nacht-Review 12.12., A7 (D-1701): the way back of a booking is its Storno.
                    'hint' => __('Only tick when really nothing lies at the old place any more. Back: «Cancel booking» at the transactions, for transfer and stocktaking.', 'taxmod-stock')],
            ]);

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ($returnPlace > 0 ? $this->returnFields('lagerorte', $returnPlace) : '')
            . ($toList ? '<input type="hidden" name="return_tab" value="' . esc_attr(self::BACK_TO_LIST) . '">' : '')
            . ListPage::dialogAction('taxmod-stock-transfer-' . $lot . '-' . $from . ($toList ? '-list' : ''), __('Move stock', 'taxmod-stock'), $this->dialogTitle(__('Move stock', 'taxmod-stock'), $thing, $lot), $body, 'booking', 'umbuchen', __('Move stock', 'taxmod-stock'), '', self::icon('ICON_TRANSFER'))
            . '</form>';
    }

    /**
     * Stefan 03.12. «auch klappt die umbuchung bei mehreren positionen nicht»: «Umbuchen» of a material held as several lots or
     * at several places — every lot from every place to one place, one Umbuchung («sammelumbuchen»), taken back by «Stornieren».
     *
     * @param list<array{0: int, 1: int, 2: float}> $held   lot, place, quantity
     * @param array<int, string>                    $places
     */
    private function wholeTransferDialog(int $thing, array $held, array $places): string
    {
        $from = implode('; ', array_map(static fn (array $line): string => ($places[$line[1]] ?? '#' . $line[1]) . ' · ' . ListPage::number($line[2]), $held));
        $body = '<input type="hidden" name="selected[]" value="' . esc_attr((string) $thing) . '">'
            . '<input type="hidden" name="return_tab" value="' . esc_attr(self::BACK_TO_LIST) . '">'
            . self::actForm([['label' => __('To', 'taxmod-stock'), 'control' => $this->stock->placeChooser('location', title: __('Target storage place', 'taxmod-stock')),
                'hint' => sprintf(
                    /* translators: %s: every place the material lies at now, with its quantity */
                    __('Transfers all lots of this material to the chosen place (now: %s) — one transaction «Transfer», «Cancel booking» at the transactions takes it back.', 'taxmod-stock'),
                    $from
                )]]);

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-stock-transfer-all-' . $thing, __('Move stock', 'taxmod-stock'), $this->dialogTitle(__('Move stock', 'taxmod-stock'), $thing, 0), $body, 'booking', 'sammelumbuchen', __('Move stock', 'taxmod-stock'), '', self::icon('ICON_TRANSFER'))
            . '</form>';
    }

    /**
     * D8 (D-1320): «Verschieben nach …» for the rows ticked — into another group, as «Verschieben» does for one material.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function bulkGroupAsk(): array
    {
        // His wish 2026-11-18 19:52: «wenn die Gruppe, in der es gerade ist, also der Ast zumindest vorausgewählt wäre».
        $chooser = $this->stock->groupChooser('group', absint($_GET['group'] ?? 0), self::BULK_FORM);
        $body    = self::actForm([['label' => __('Group', 'taxmod-stock'), 'control' => $chooser,
                'hint' => __('Fields the new group additionally has are added empty. If values of a material would be lost, none is moved.', 'taxmod-stock')]])
            . '<input type="hidden" name="return_tab" value="' . esc_attr(self::BACK_TO_LIST) . '" form="' . esc_attr(self::BULK_FORM) . '">';

        // His report 2026-11-18 19:52: «umbuchen nach, verschieben nach sind nicht weit auseinander» — each names what it moves.
        return ['taxmod-stock-bulk-group' => [__('Material to another group …', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction('taxmod-stock-bulk-group', __('Material to another group …', 'taxmod-stock'), __('Move material to another group', 'taxmod-stock'), $body, 'booking', 'sammelverschieben', __('Move', 'taxmod-stock'), self::BULK_FORM) . '</div>']];
    }

    /**
     * D-1478, his question 2026-11-19 «wie legt man eine variante an, über eigenen button?»: no button of its own — the ticked
     * materials become the variants of a new material in the bulk choice; nothing while the modeller does not know variants.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function bulkVariantsAsk(): array
    {
        if ($this->stock->knowsLiveGroups()) {
            return $this->bulkGroupAsVariantsAsk();
        }

        if (! $this->stock->knowsVariants()) {
            return [];
        }

        $body = '<p class="description taxmod-flush-top">' . esc_html__('A new material takes over what the ticked ones have in common; they become its variants and keep number, stock, labels and their fields «Per variant» (colour, with/without pins …). If another field differs, nothing is combined and the field is named. Can be undone.', 'taxmod-stock') . '</p>'
            . ($this->stock->knowsJoinVariants() ? '<p class="description">' . esc_html__('If a ticked material is already in a variant group, the others go into that group (D-1765). Back: «Release from variant group».', 'taxmod-stock') . '</p>' : '')
            . '<input type="hidden" name="return_tab" value="' . esc_attr(self::BACK_TO_LIST) . '" form="' . esc_attr(self::BULK_FORM) . '">';

        return ['taxmod-stock-bulk-variants' => [__('Combine as variants …', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction('taxmod-stock-bulk-variants', __('Combine as variants …', 'taxmod-stock'), __('Combine as variants', 'taxmod-stock'), $body, 'booking', 'sammelvarianten', __('Combine', 'taxmod-stock'), self::BULK_FORM) . '</div>']];
    }

    /**
     * D-1794 «Zu Variantengruppe zusammenfassen»: the ticked materials go into a new group of their own, named here; what they
     * hold alike becomes the group's living preset.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function bulkGroupAsVariantsAsk(): array
    {
        $body = '<p class="description taxmod-flush-top">' . esc_html__('A new group in the group the ticked materials share takes over what they all hold alike as its preset; the materials move into it and follow the preset as long as they hold no value of their own. What differs stays at each material. Numbers, stock and labels stay. Can be undone.', 'taxmod-stock') . '</p>'
            // e2e 19.12.: no `required` — the field belongs to the bulk form while its dialog is closed, so the browser refused
            // every bulk action of the list; the service refuses an empty name (group_without_name).
            . '<label class="taxmod-block">' . esc_html__('Name of the variant group', 'taxmod-stock') . '<br>' . ListPage::field(InputKind::Line, 'group_name', '', ['size' => 40, 'form' => self::BULK_FORM]) . '</label>'
            . '<input type="hidden" name="return_tab" value="' . esc_attr(self::BACK_TO_LIST) . '" form="' . esc_attr(self::BULK_FORM) . '">';

        return ['taxmod-stock-bulk-variant-group' => [__('Combine into variant group …', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction('taxmod-stock-bulk-variant-group', __('Combine into variant group …', 'taxmod-stock'), __('Combine into variant group', 'taxmod-stock'), $body, 'booking', 'sammelgruppe', __('Combine', 'taxmod-stock'), self::BULK_FORM) . '</div>']];
    }

    /**
     * D-1794 «Gruppe auflösen» for the ticked materials (D-1611: row, bulk and overview): their groups dissolve — every material of
     * them carries the group's values itself again and stands in the group above.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function bulkDissolveGroupsAsk(): array
    {
        if (! $this->stock->knowsLiveGroups()) {
            return [];
        }

        $body = '<p class="description taxmod-flush-top">' . esc_html__('The variant groups of the ticked materials dissolve: all their materials carry the group\'s values themselves again and stand in the group above; the emptied group goes to the trash. Numbers, stock and labels stay. Tick only materials in variant groups.', 'taxmod-stock') . '</p>'
            . '<input type="hidden" name="return_tab" value="' . esc_attr(self::BACK_TO_LIST) . '" form="' . esc_attr(self::BULK_FORM) . '">';

        return ['taxmod-stock-bulk-group-dissolve' => [__('Dissolve group …', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction('taxmod-stock-bulk-group-dissolve', __('Dissolve group …', 'taxmod-stock'), __('Dissolve group', 'taxmod-stock'), $body, 'booking', 'sammelgruppeaufloesen', __('Dissolve', 'taxmod-stock'), self::BULK_FORM) . '</div>']];
    }

    /**
     * D-1794 «Gruppe auflösen» of the group one material stands in — in its head and in its row of the material list.
     */
    private function dissolveGroupDialog(int $thing, string $where): string
    {
        $id = 'taxmod-stock-group-dissolve-' . $thing . $where;

        return '<form id="' . esc_attr($id . '-form') . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">'
            . ($where === '' ? '' : '<input type="hidden" name="return_tab" value="' . esc_attr(self::BACK_TO_LIST) . '">')
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction($id, __('Dissolve group', 'taxmod-stock'), __('Dissolve variant group', 'taxmod-stock'),
                '<p>' . esc_html__('The variant group this material stands in dissolves: all its materials carry the group\'s values themselves again and stand in the group above; the emptied group goes to the trash. Numbers, stock and labels stay.', 'taxmod-stock') . '</p>',
                'booking', 'gruppeaufloesen', __('Dissolve', 'taxmod-stock'), '', 'editor-unlink', tooltip: __('Dissolve the variant group', 'taxmod-stock'))
            . '</form>';
    }

    /**
     * D-1765: the way back of «Als Varianten zusammenfassen» and «Zu Variantengruppe» for the ticked materials — each stands free
     * again with its parent's values; the parent stays (never delete).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function bulkReleaseVariantsAsk(): array
    {
        if (! $this->stock->knowsJoinVariants()) {
            return [];
        }

        $body = '<p class="description taxmod-flush-top">' . esc_html__('Each ticked variant is free again and carries its parent material\'s values itself; number, stock and labels stay. The parent material stays, even without variants. Tick only variants.', 'taxmod-stock') . '</p>'
            . '<input type="hidden" name="return_tab" value="' . esc_attr(self::BACK_TO_LIST) . '" form="' . esc_attr(self::BULK_FORM) . '">';

        return ['taxmod-stock-bulk-variants-release' => [__('Release from variant group …', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction('taxmod-stock-bulk-variants-release', __('Release from variant group …', 'taxmod-stock'), __('Release from variant group', 'taxmod-stock'), $body, 'booking', 'sammelvariantenloesen', __('Release', 'taxmod-stock'), self::BULK_FORM) . '</div>']];
    }

    /**
     * D-1765 (Stefan 13.12.): the variant acts of one material in its head — «Neue Variante» always; a free material «Zu
     * Variantengruppe …» with the one tree dialog; a variant «Aus Variantengruppe lösen», the way back. Nothing without the right
     * or while the modeller cannot.
     *
     * @return list<string>
     */
    private function variantDialogs(int $thing): array
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA)) {
            return [];
        }

        // D-1794: groups replace variants — no new variant any more; old variants keep their way out until they are moved.
        if ($this->stock->knowsLiveGroups()) {
            return array_values(array_filter([
                $this->stock->knowsJoinVariants() && $this->stock->variantRoleOf($thing)['parent'] > 0 ? $this->releaseVariantDialog($thing, '') : '',
                $this->stock->liveGroupOf($thing) > 0 ? $this->dissolveGroupDialog($thing, '') : '',
            ]));
        }

        if (! $this->stock->knowsJoinVariants()) {
            return [];
        }

        $form   = static fn (string $id, string $inner): string => '<form id="' . esc_attr($id) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false) . $inner . '</form>';
        ['parent' => $parent, 'hasVariants' => $hasVariants] = $this->stock->variantRoleOf($thing);
        $out    = [$form('taxmod-stock-variant-new-' . $thing . '-form', ListPage::dialogAction('taxmod-stock-variant-new-' . $thing, __('New variant', 'taxmod-stock'), __('Create new variant', 'taxmod-stock'),
            '<p>' . esc_html__('A new variant next to this material: it reads all fields from the parent material except those «Per variant» (colour, version …) and opens for editing at once. If this material is still free, it becomes the first variant of a new parent material.', 'taxmod-stock') . '</p>',
            'booking', 'neuevariante', __('Create', 'taxmod-stock'), '', 'networking', tooltip: __('Create a new variant of this material', 'taxmod-stock')))];

        if ($parent === 0 && ! $hasVariants) {
            $id    = 'taxmod-stock-variant-join-' . $thing;
            $out[] = $form($id . '-form', ListPage::dialogAction($id, __('To variant group …', 'taxmod-stock'), __('Add to variant group', 'taxmod-stock'),
                self::actForm([$this->variantGroupRow($id . '-form')]), 'booking', 'variantegruppe', __('Add', 'taxmod-stock'), '', 'groups', tooltip: __('Assign this material to an existing variant group', 'taxmod-stock')));
        } elseif ($parent > 0) {
            $out[] = $this->releaseVariantDialog($thing, '');
        }

        return $out;
    }

    /**
     * D-1765 «Aus Variantengruppe lösen» of one variant, the way back (D-1611) — in the material's head and, Prüftor 13.12.
     * («Zeile» is the list row), as an icon square in its row of the material list.
     */
    private function releaseVariantDialog(int $thing, string $where): string
    {
        $id = 'taxmod-stock-variant-release-' . $thing . $where;

        return '<form id="' . esc_attr($id . '-form') . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">'
            . ($where === '' ? '' : '<input type="hidden" name="return_tab" value="' . esc_attr(self::BACK_TO_LIST) . '">')
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction($id, __('Release from variant group', 'taxmod-stock'), __('Release from variant group', 'taxmod-stock'),
                '<p>' . esc_html__('The material is free again and carries its parent material\'s values itself; number, stock and labels stay. The parent material stays, even if it has no variant left.', 'taxmod-stock') . '</p>',
                'booking', 'varianteloesen', __('Release', 'taxmod-stock'), '', 'editor-unlink', tooltip: __('Release from the variant group', 'taxmod-stock'))
            . '</form>';
    }

    /** @return array{label: string, control: string, hint: string} D-1765: the group to join — any material of it, from the one tree dialog */
    private function variantGroupRow(string $formId): array
    {
        $address = static fn (string $action): string => add_query_arg(['action' => $action, '_ajax_nonce' => wp_create_nonce($action)], admin_url('admin-post.php'));

        return ['label' => __('Material of the group', 'taxmod-stock'),
            'control' => \Taxmod\WordPress\Admin\RecordPick::remote('material', null, '', [
                'search' => __('Find material …', 'taxmod-stock'),
                'tree'   => __('Choose in the tree', 'taxmod-stock'),
                'clear'  => __('Reset', 'taxmod-stock'),
            ], false, '', $formId, [], ['search' => $address(self::THING_SEARCH), 'branch' => $address(self::THING_BRANCH), 'title' => __('Choose material of the variant group', 'taxmod-stock')]),
            'hint' => __('The parent material or one of its variants. All fields except «Per variant» must be equal, otherwise nothing is assigned and the field is named. If the chosen material is still free, both become variants of a new parent material.', 'taxmod-stock')];
    }

    /** His wish 2026-11-11: no link out into the modeller; without its record editor the page says the modeller is too old. */
    public static function editorMissing(): string
    {
        return '<div class="notice notice-warning inline"><p>' . esc_html__('The Taxonomy Modeller is too old: it lacks the record editor for this page. Please update the modeller.', 'taxmod-stock') . '</p></div>';
    }

    /** D8, D-1331: «+ Neue Untergruppe» of the group chosen in «Gruppenbestand»; nothing while the modeller cannot make one. */
    /**
     * F26, Stefan 17.12.2026 22:31 «kein Anlegen-Knopf unter Material … einziger Weg heute: Material kopieren»: «Neues Material»
     * on every material list — group (preset where the list shows one) and designation asked, the material made at once and
     * opened to fill its fields, as «Kopieren» does.
     */
    /** F26: «Neues Material» already stands in the page's own bar (Gruppenbestand), so the list draws none. */
    private bool $createDrawn = false;

    private function newMaterialDialog(int $group): string
    {
        if (! current_user_can(StockRights::ofKind('materialanlegen'))) {
            return '';
        }

        $chooser = $this->stock->groupChooser('group', isset($this->stock->tree()[$group]) ? $group : 0, '', '', true);

        if ($chooser === '') {
            return '';
        }

        $body = self::actForm([
            ['label' => __('Group', 'taxmod-stock'), 'control' => $chooser],
            ['label' => __('Designation', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Line, 'name', '', ['required' => true, 'size' => 40, 'id' => 'taxmod-stock-new-name']) . SimilarHint::element('material', 'name'),
                'hint' => __('Created at once; its fields are filled in the material view that opens.', 'taxmod-stock')],
            // Stage 2.0 items 75/77 (provisional): the shops fill what they know.
            ['label' => __('Part number or shop link', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Line, 'part', '', ['size' => 40]),
                'hint' => __('Optional: the shops are asked for it; the found offer gives the maker number, the first source of supply and the designation where the number itself was typed as designation.', 'taxmod-stock')],
        ]) . self::labelRuleNote($group > 0 && $this->stock->labelComposedAt($group));

        return $this->formStart('materialanlegen') . ListPage::dialogAction('taxmod-stock-new-material', __('New material', 'taxmod-stock'), __('Create new material', 'taxmod-stock'),
            $body, 'booking', 'materialanlegen', __('Create', 'taxmod-stock'), '', self::icon('ICON_NEW')) . '</form>';
    }

    /**
     * F37 (Stefan 18.12. «Namensregel gewinnt»): in a group that composes the «Bezeichnung» the dialog asks for none — the row
     * hides and is no longer required as soon as such a group is chosen. Without the script the server ignores a typed name there.
     */
    private static function labelRuleNote(bool $composedNow): string
    {
        $url = add_query_arg(['action' => self::LABEL_RULE, '_ajax_nonce' => wp_create_nonce(self::LABEL_RULE)], admin_url('admin-post.php'));
        // Design check 19.12.: the script is an asset of its own, nothing inline in the page; a failed answer says so via taxmodMessage.
        wp_enqueue_script('taxmod-stock-label-rule', plugins_url('assets/label-rule.js', dirname(__DIR__, 3) . '/wp_tax_stock.php'), wp_script_is('taxmod-messages', 'registered') ? ['taxmod-messages'] : [], (string) TAXMOD_STOCK_VERSION, true);

        return '<p id="taxmod-stock-label-rule" class="description" data-composed="' . ($composedNow ? '1' : '0') . '" data-url="' . esc_url($url) . '"'
            . ' data-failed="' . esc_attr__('Could not check the naming rule of the group; the designation stays asked.', 'taxmod-stock') . '"' . ($composedNow ? '' : ' hidden') . '>'
            . esc_html__('The designation is composed from the group and the features of the material.', 'taxmod-stock') . '</p>';
    }

    private function newGroupDialog(int $parent): string
    {
        if (! $this->stock->canCreateGroup()) {
            return '';
        }

        $body = '<label class="taxmod-block">' . esc_html__('Name', 'taxmod-stock') . '<br>' . ListPage::field(InputKind::Line, 'name', '', ['required' => true, 'size' => 40]) . '</label>'
            . '<input type="hidden" name="group" value="' . esc_attr((string) $parent) . '">';

        return $this->formStart('gruppeanlegen') . ListPage::dialogAction('taxmod-stock-new-group', __('+ New subgroup', 'taxmod-stock'), __('New subgroup', 'taxmod-stock'), $body, 'booking', 'gruppeanlegen', __('Create', 'taxmod-stock')) . '</form>';
    }

    /**
     * «Umbuchen nach …» for the rows ticked: the target in the shared dialog; the fields join the bulk form.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function bulkTransferAsk(): array
    {
        $body = self::actForm([['label' => __('To', 'taxmod-stock'), 'control' => $this->stock->placeChooser('location', 0, self::BULK_FORM, title: __('Target storage place', 'taxmod-stock')),
                'hint' => __('Transfers everything of the ticked materials, every lot from every place, to the chosen place: one transaction «Transfer», «Cancel booking» at the transactions takes it back.', 'taxmod-stock')]])
            . '<input type="hidden" name="return_tab" value="' . esc_attr(self::BACK_TO_LIST) . '" form="' . esc_attr(self::BULK_FORM) . '">';

        return ['taxmod-stock-bulk-transfer' => [__('Stock to another storage place …', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction('taxmod-stock-bulk-transfer', __('Stock to another storage place …', 'taxmod-stock'), __('Transfer stock to another storage place', 'taxmod-stock'), $body, 'booking', 'sammelumbuchen', __('Move stock', 'taxmod-stock'), self::BULK_FORM) . '</div>']];
    }

    /**
     * D-1202: «Etiketten drucken …» for the ticked materials — a label of «Materialetiketten», a printer its roll allows, and
     * how many each; every label reads its material's own fields when it prints (D-1160).
     *
     * @return array<string, array{0: string, 1: string, 2: bool, 3: string}>
     */
    private function materialLabelsAsk(string $formId = self::BULK_FORM, string $per = ''): array
    {
        $s = $this->stock->structure();

        if (! $s->hasNode('label_materials')) {
            return [];
        }

        $templates = $this->stock->labelTemplates();
        $node      = $s->node('label_materials');
        $first     = $templates->firstIn($node);
        $labels    = [];

        foreach ($templates->all() as $id => $template) {
            if (($template['node'] ?? 0) === $node) {
                $labels[$id] = (string) $template['name'];
            }
        }

        if ($labels === []) {
            return [];
        }

        $printers = [];

        foreach ($templates->printerList() as $id => $printer) {
            $printers[$id] = (string) ($printer['name'] ?? '#' . $id);
        }

        $service = PrintService::isSetUp();
        $field   = static fn (string $title, string $control): string => '<label class="taxmod-stacked"><span class="taxmod-stacked-name">' . esc_html($title) . '</span>' . $control . '</label>';
        $label   = SelectMarkup::of('label_choice', $labels, $first > 0 ? (string) $first : null, false, $formId);
        $body    = $field(__('Label', 'taxmod-stock'), $label)
            . ($service ? $field(__('Printer', 'taxmod-stock'), SelectMarkup::of('label_printer', $printers, formId: $formId, nothingWord: __('As stored with the label', 'taxmod-stock'))) : '')
            . $field(__('Copies per material', 'taxmod-stock'), self::copiesInput($formId, __('empty: as with the label', 'taxmod-stock')))
            . '<span class="description taxmod-block">' . esc_html($per !== '' ? $per : __('One label per ticked material, printed with its own fields.', 'taxmod-stock'))
            . ($service ? '' : ' ' . esc_html__('No print service set up: the labels open as PDF.', 'taxmod-stock')) . '</span>';
        $foot    = ($service ? ListPage::button(__('Print', 'taxmod-stock'), '', true, 'booking', 'materialetiketten-service', $formId) : '')
            . ListPage::button(__('Open as PDF', 'taxmod-stock'), '', ! $service, 'booking', 'materialetiketten-pdf', $formId, ['formtarget' => '_blank']);

        $dialog = $formId === self::BULK_FORM ? 'taxmod-stock-material-labels' : $formId . '-labels';

        return [$dialog => [__('Print labels …', 'taxmod-stock'), '<div class="alignleft actions">' . DialogMarkup::of(
            $dialog,
            esc_html__('Print labels …', 'taxmod-stock'),
            esc_html__('Print labels', 'taxmod-stock'),
            '<span class="taxmod-dialog-body taxmod-dialog-body-text">' . $body . '</span>',
            $foot,
            'button taxmod-dialog-open',
            '',
            __('Cancel', 'taxmod-stock')
        ) . '</div>', false, \Taxmod\WordPress\Rights::VIEW]];
    }

    /**
     * D-1225: what the bulk print got ticked — a material id, or «lot:place:thing» for a lot; each lot once, each material once.
     *
     * @param list<string> $ticked
     * @return list<array{0: int, 1: int}> material, lot (0 for a material label)
     */
    private static function labelItems(array $ticked): array
    {
        $items = [];
        foreach ($ticked as $one) {
            $parts = explode(':', $one);
            $thing = absint((string) end($parts));
            $lot   = count($parts) === 3 ? absint($parts[0]) : 0;
            $place = count($parts) === 3 ? absint($parts[1]) : 0;
            if ($thing > 0) {
                $items[$lot > 0 ? 'p' . $lot . ':' . $place : 'm' . $thing] = [$thing, $lot, $place];
            }
        }

        return array_values($items);
    }

    /**
     * The labels of the ticked materials or lots: queued for the print service, or one PDF with a page each. Ends the request.
     * D-1225: a lot prints as P-<lot> with its «Charge» (D-1223). Plan 2.0 B9 (provisional): a lot ticked at a place whose
     * stored place stock row is kept prints as S-<row> — the scan then names material, lot and place; the place is never text.
     *
     * @param list<array{0: int, 1: int, 2?: int}> $items material, lot (0 for a material label), place (0: the lot as a whole)
     */
    private function printMaterialLabels(array $items, int $chosen, int $printer, int $asked, bool $toService): void
    {
        $things = array_values(array_unique(array_map(static fn (array $item): int => $item[0], $items)));
        $last      = get_transient(self::LAST_LIST . get_current_user_id());
        $url       = is_string($last) && $last !== '' ? $last : $this->lastList();
        $url       = sanitize_key((string) ($_POST['return_tab'] ?? '')) === 'lagerorte' && absint($_POST['return_ort'] ?? 0) > 0
            ? add_query_arg(['page' => self::PAGE, 'tab' => 'lagerorte', 'ort' => absint($_POST['return_ort'])], admin_url('admin.php')) : $url;
        $url       = sanitize_key((string) ($_POST['return_tab'] ?? '')) === 'bestand' && absint($_POST['thing'] ?? 0) > 0 ? self::thingUrl(absint($_POST['thing']), 'bestand') : $url;
        $s         = $this->stock->structure();
        $templates = $this->stock->labelTemplates();
        $template  = $templates->get($chosen);
        $printers  = method_exists($templates, 'printerList') ? $templates->printerList() : [];
        $fail      = function (string $message) use ($url): never {
            Notice::remember('error', $message);
            wp_safe_redirect($url);
            exit;
        };

        if ($things === []) {
            $fail(__('No material ticked.', 'taxmod-stock'));
        }

        if ($template === null || ! $s->hasNode('label_materials') || ($template['node'] ?? 0) !== $s->node('label_materials')) {
            $fail(__('Unknown material label.', 'taxmod-stock'));
        }

        if ($printer > 0 && ! in_array($chosen, $printers[$printer]['allows'] ?? [], true)) {
            $fail(__('This printer holds no roll for this label.', 'taxmod-stock'));
        }

        $names  = $this->stock->recordLabels($things);
        $count  = min(50, $asked > 0 ? $asked : max(1, (int) ($template['copies'] ?? 1)));
        $labels = [];

        $charges = $this->charges(array_values(array_filter(array_map(static fn (array $item): int => $item[1], $items))));

        foreach ($items as $item) {
            [$thing, $lot] = $item;
            $asLot  = $lot > 0;
            $row    = $asLot ? $this->stock->placeStockRowAt($lot, (int) ($item[2] ?? 0)) : 0;
            $dialog = $templates->dialog($chosen, ['record' => $thing] + ($asLot ? ['values' => [self::CHARGE_FIELD => sprintf(/* translators: %s: batch number */ __('Batch: %s', 'taxmod-stock'), $charges[$lot] ?? LabelKind::Lot->code($lot))]] : []));
            if ($printer > 0) {
                $dialog['printer'] = array_diff_key($printers[$printer], ['allows' => 1, 'roll_name' => 1]);
            }
            // D-1162: the copies of one material travel together, as one job with that many pages.
            $labels[] = [
                'code'     => $row > 0 ? LabelKind::PlaceStock->code($row) : LabelKind::from($asLot ? 'P' : 'M')->code($asLot ? $lot : $thing),
                'title'    => (string) ($names[$thing] ?? '#' . $thing),
                'copies'   => $count,
                'template' => array_diff_key($dialog, ['choices' => 1, 'chosen' => 1, 'printers' => 1]),
            ];
        }

        $this->printLabels($labels, $toService, $url, 'material-etiketten');
    }

    /** F33: «Etikett drucken» in the booking dialog, off unless ticked — nothing prints unasked. */
    /** Stefan 24.12. «abbruch möglichkeit alles nicht buchen»: put away only if every ticked row can go in, else nothing. */
    private static function allOrNothingTick(string $formId): string
    {
        return self::actForm([['label' => __('All or nothing', 'taxmod-stock'), 'control' => '<label>' . ListPage::field(InputKind::Tick, 'all_or_nothing', '1', ['form' => $formId]) . ' '
            . esc_html__('Book nothing if one row cannot go in', 'taxmod-stock') . '</label>', 'hint' => __('Ticked, a row without a material or with a price still to confirm stops the whole booking; the error log names the rows. Unticked, the other rows go in.', 'taxmod-stock')]]);
    }

    /** @param string $name Prüftor 30.12.: a row's dialog ticks its own field ({@see self::storeRowButton()}), never the bulk one */
    private function printTick(string $formId, string $name = 'print_labels'): string
    {
        if (! class_exists(PrintService::class) || ! PrintService::isSetUp()) {
            return '';
        }

        return self::actForm([['label' => __('Labels', 'taxmod-stock'), 'control' => '<label>' . ListPage::field(InputKind::Tick, $name, '1', ['form' => $formId]) . ' '
            . esc_html__('Print label', 'taxmod-stock') . '</label>', 'hint' => __('After booking in, each new stock lot\'s label goes to the print service, as its print rule says.', 'taxmod-stock')]]);
    }

    /** Stefan 02.01.2027: «Etikett drucken» when creating a place, ticked — visible, so nothing prints unasked. Empty without the print service. */
    private static function placePrintTick(): string
    {
        if (! class_exists(PrintService::class) || ! PrintService::isSetUp()) {
            return '';
        }

        return '<label class="taxmod-block taxmod-space-above-half">' . ListPage::field(InputKind::Tick, self::PLACE_PRINT, '1', ['checked' => true]) . ' '
            . esc_html__('Print label', 'taxmod-stock') . '</label>';
    }

    /**
     * Stefan 02.01.2027: the label of a place just created, to the print service as its print button prints it (D-1238/D-1519:
     * K or O, label and count by the print rule). Never throws: the place stands either way.
     *
     * @return array{0: string, 1: string} notice kind and text
     */
    public function printNewPlaceLabel(int $place): array
    {
        if (! class_exists(PrintService::class) || ! PrintService::isSetUp()) {
            return ['warning', __('No label printed: the print service is not set up. Print at the place as PDF.', 'taxmod-stock')];
        }

        try {
            $label = $this->placeLabelFor($place, 0, 0);
        } catch (StockError | \RuntimeException) {
            $label = null;
        }

        if ($label === null) {
            return ['warning', __('No label printed: no print rule holds for this place. Print at the place.', 'taxmod-stock')];
        }

        $answer = apply_filters('taxmod_label_render', null, [$label], 'service');

        if (! is_array($answer)) {
            return ['error', sprintf(/* translators: %s: the reason */ __('Label not printed: %s', 'taxmod-stock'),
                $answer instanceof \WP_Error ? $answer->get_error_message() : __('Labels need the module «Taxmod Labels».', 'taxmod-stock'))];
        }

        $total = (int) ($answer['labels'] ?? 1);

        return ['success', sprintf(/* translators: %d: number of labels */ _n('%d label is waiting for the print service.', '%d labels are waiting for the print service.', $total, 'taxmod-stock'), $total)];
    }

    /**
     * F33: the labels of the lots these purchases brought in — each by its print rule (label, printer, copies), as «Etikett drucken»
     * at the lot would (D-1519); a lot no rule holds for is left and said. Queued for the print service; the booking stands either way.
     *
     * @param list<int> $purchases
     */
    private function printReceivedLabels(array $purchases, bool $afterBooking = true): void
    {
        if (! class_exists(PrintService::class) || ! PrintService::isSetUp()) {
            Notice::append('warning', $afterBooking ? __('Booked in, but no label printed: the print service is not set up.', 'taxmod-stock')
                : __('No label printed: the print service is not set up. Print at the lot as PDF.', 'taxmod-stock'));
            return;
        }

        $inbound = new \TaxmodStock\WordPress\InboundService($this->stock);
        $lots    = array_values(array_unique(array_merge([], ...array_map(static fn (int $p): array => array_map('intval', $inbound->lotsOf($p)), $purchases))));
        $thingOf = array_filter($this->stock->thingsOfLots($lots));
        $names   = $this->stock->recordLabels(array_values(array_unique($thingOf)));
        $this->stock->rememberLots(array_keys($thingOf));
        $base     = $this->stock->labelTemplates();
        $printers = method_exists($base, 'printerList') ? $base->printerList() : [];
        $charges  = $this->charges(array_keys($thingOf));
        $labels   = [];
        $without  = 0;

        foreach ($thingOf as $lot => $thing) {
            $rule = $this->stock->labelRule('lot', $thing, 0, $lot);

            if ($rule === null || $base->get($rule['label']) === null) {
                $without++;
                continue;
            }

            $dialog = $base->preferring($rule['printer'])->dialog($rule['label'], self::ruleOrigin($rule) + ['record' => $thing,
                'values' => [self::CHARGE_FIELD => sprintf(/* translators: %s: batch number */ __('Batch: %s', 'taxmod-stock'), $charges[$lot] ?? LabelKind::Lot->code($lot))]]);

            if ($rule['printer'] > 0 && isset($printers[$rule['printer']])) {
                $dialog['printer'] = array_diff_key($printers[$rule['printer']], ['allows' => 1, 'roll_name' => 1]);
            }

            $labels[] = [
                'code'     => LabelKind::Lot->code($lot),
                'title'    => (string) ($names[$thing] ?? '#' . $thing),
                'copies'   => min(50, max(1, (int) ($rule['copies'] ?? $dialog['copies'] ?? 1))),
                'template' => array_diff_key($dialog, ['choices' => 1, 'chosen' => 1, 'printers' => 1]),
            ];
        }

        $answer = $labels === [] ? null : apply_filters('taxmod_label_render', null, $labels, 'service');

        if ($labels !== [] && ! is_array($answer)) {
            Notice::append('error', $answer instanceof \WP_Error ? $answer->get_error_message() : __('Labels need the module «Taxmod Labels».', 'taxmod-stock'));
        } elseif ($labels !== []) {
            $total = (int) ($answer['labels'] ?? count($labels));
            Notice::append('success', sprintf(/* translators: %d: number of labels */ _n('%d label is waiting for the print service.', '%d labels are waiting for the print service.', $total, 'taxmod-stock'), $total));
        }

        if ($without > 0) {
            /* translators: %d: number of stock lots */
            Notice::append('warning', sprintf(_n('%d stock lot has no print rule; print its label at the lot.', '%d stock lots have no print rule; print their labels at the lot.', $without, 'taxmod-stock'), $without));
        }
    }

    /**
     * D-1439: the labels drawn by the labels module — its one render path, a list of labels; the stock draws none itself. Ends
     * the request: back to $url with a notice, or the PDF. Without the labels module it says so and nothing breaks.
     *
     * @param list<array{code: string, title: string, subtitle?: string, copies: int, template?: array<string, mixed>, format?: string}> $labels
     */
    private function printLabels(array $labels, bool $toService, string $url, string $file): never
    {
        $toService = $toService && class_exists(PrintService::class) && PrintService::isSetUp();
        $answer    = $labels === [] ? null : apply_filters('taxmod_label_render', null, $labels, $toService ? 'service' : 'pdf');

        if (! is_array($answer)) {
            Notice::remember('error', $answer instanceof \WP_Error ? $answer->get_error_message() : ($labels === []
                ? __('No place ticked.', 'taxmod-stock')
                : __('Labels need the module «Taxmod Labels».', 'taxmod-stock')));
            wp_safe_redirect($url);
            exit;
        }

        if ($toService) {
            $total = (int) ($answer['labels'] ?? 0);
            Notice::remember('success', sprintf(/* translators: %d: number of labels */ _n('%d label is waiting for the print service.', '%d labels are waiting for the print service.', $total, 'taxmod-stock'), $total));
            wp_safe_redirect($url);
            exit;
        }

        $pdf = (string) ($answer['pdf'] ?? '');
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $file . '-' . gmdate('Ymd-His') . '.pdf"');
        header('Content-Length: ' . (string) strlen($pdf));
        echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF, not HTML.
        exit;
    }

    /**
     * D-1083: «n reserviert → Reservierung …» — each reservation holding some of the thing, and each reserved place where
     * some of it lies.
     */
    private function reservedOf(int $thing, Ledger $ledger, \TaxmodStock\Core\ReservedPlaces $flags): string
    {
        $s        = $this->stock->structure();
        $list     = $this->stock->reservations();
        $places   = $this->stock->places();
        $subjects = $this->stock->recordLabels(array_values(array_filter(array_map(static fn (array $h): int => $h['subject'], $list->all()))));
        $items    = [];

        foreach ($list->ofThing($thing) as $deal => $quantity) {
            $subject = $list->all()[$deal]['subject'];
            $items[] = '<li>' . esc_html(ListPage::number($quantity)) . ' ' . esc_html__('reserved', 'taxmod-stock') . ' → ' . \Taxmod\WordPress\Admin\Link::to($this->reservationUrl('r' . $deal),
                sprintf(/* translators: %s: the subject of the reservation */ __('Reservation for %s', 'taxmod-stock'), $subjects[$subject] ?? '#' . $subject)) . '</li>';
        }

        $named = $list->boundLots();

        foreach ($flags->holdings($ledger) as $holder => $lots) {
            $quantity = 0.0;

            // D-1582: what an order was given there is listed with its reservation above, once.
            foreach ($lots as $lot => $at) {
                $quantity += $ledger->thingOf($lot) === $thing ? max(0.0, array_sum($at) - ($named[$lot] ?? 0.0)) : 0.0;
            }

            if ($quantity > 0.0) {
                $items[] = '<li>' . esc_html(ListPage::number($quantity)) . ' ' . esc_html__('reserved', 'taxmod-stock') . ' → ' . \Taxmod\WordPress\Admin\Link::to($this->reservationUrl('o' . $holder),
                    sprintf(/* translators: %s: the reserved place, by its path */ __('Reservation of place %s', 'taxmod-stock'), $places[$holder] ?? $this->stock->locationTree()->pathOf($holder))) . '</li>';
            }
        }

        // Stefan 2026-12-02 «Warum ist denn da oben ein Reservieren-Button?»: reserving is an act on ticked lots, in the bulk bar.
        return $items === [] ? '' : '<ul class="taxmod-flush taxmod-space-below-12px">' . implode('', $items) . '</ul>';
    }

    private function reservationUrl(string $anchor): string
    {
        return add_query_arg(['page' => self::PAGE, 'tab' => 'reservierungen'], admin_url('admin.php')) . '#taxmod-stock-' . $anchor;
    }

    /** A form around one shared dialog, posting to the page's one handler (CD-5 there). */
    private function dialogForm(string $dialog): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . $dialog . '</form>';
    }

    /**
     * D-1083: «Reservieren» in the shared dialog — subject, deadline, material, quantity, lot 0..1. A subject that has an
     * open reservation gets the position there (one per subject).
     *
     * @param int $thing the material already known (Bestand tab), 0 to pick one
     * @param int $subject the subject already known (a reservation's row), 0 to pick one
     */
    private function reserveFormDialog(int $thing, string $back, int $subject = 0): string
    {
        $ledger  = $this->stock->ledger();
        $lots    = $this->stock->table('lot');
        $date    = $this->stock->structure()->field('lot_date');
        $choices = [];

        foreach ($this->stock->subjects() as $group => $records) {
            foreach ($records as $id => $word) {
                $choices[$id] = $group . ' · ' . $word;
            }
        }

        $lotChoice = [];

        foreach ($thing > 0 ? $ledger->lotsOf($thing) : [] as $lot) {
            if ($ledger->restOf($lot) > 0.0) {
                $lotChoice[$lot] = '#' . $lot . ' · ' . ListPage::date(substr((string) $lots->first($lot, $date), 0, 10)) . ' · ' . __('Rest', 'taxmod-stock') . ' ' . ListPage::number($ledger->restOf($lot));
            }
        }

        $id   = 'taxmod-stock-reserve-' . $thing . '-' . $subject . '-' . $back;
        $body = '<input type="hidden" name="back" value="' . esc_attr($back) . '">'
            . ($subject > 0 ? '<input type="hidden" name="subject" value="' . esc_attr((string) $subject) . '">'
                : '<label class="taxmod-block">' . esc_html__('Reference', 'taxmod-stock') . '<br>' . SelectMarkup::of('subject', $choices, attributes: ['class' => 'taxmod-full-width', 'required' => 'required'], nothingWord: '—') . '</label>')
            . ($thing > 0 ? '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">'
                : '<span class="taxmod-block taxmod-space-above-half">' . esc_html__('Material', 'taxmod-stock') . '<br>' . $this->thingField('thing', null) . '</span>')
            . '<label class="taxmod-block taxmod-space-above-half">' . esc_html__('Quantity', 'taxmod-stock') . '<br>' . ListPage::quantity('quantity', $thing > 0 ? ($this->stock->unitWords([$thing])[$thing] ?? '') : '', '', ['required' => 'required']) . '</label>'
            . ($thing > 0 ? '<label class="taxmod-block taxmod-space-above-half">' . esc_html__('Stock lot', 'taxmod-stock') . '<br>' . SelectMarkup::of('lot', $lotChoice, attributes: ['class' => 'taxmod-full-width'], nothingWord: __('— no particular lot —', 'taxmod-stock')) . '</label>'
                : '<label class="taxmod-block taxmod-space-above-half">' . esc_html__('Stock lot (no., optional)', 'taxmod-stock') . '<br>' . ListPage::field(InputKind::Number, 'lot', '', ['min' => 1]) . '</label>')
            . ($this->stock->structure()->hasField('transaction_deadline') ? '<label class="taxmod-block taxmod-space-above-half">' . esc_html__('Deadline (optional)', 'taxmod-stock') . '<br>' . ListPage::field(InputKind::Moment, 'deadline', '', ['note' => 'date']) . '</label>' : '')
            . '<p class="description">' . esc_html__('Lowers the available stock, not the stock. If the reference already has an open reservation, the position goes there.', 'taxmod-stock') . '</p>';

        return $this->dialogForm(ListPage::dialogAction($id, $subject > 0 ? __('Add position', 'taxmod-stock') : __('Reserve', 'taxmod-stock'), $this->reserveTitle($thing), $body, 'booking', 'reservieren', __('Reserve', 'taxmod-stock')));
    }

    /** D-1436: the reservation dialog names its material when it has one, otherwise what it reserves. */
    private function reserveTitle(int $thing): string
    {
        if ($thing <= 0) {
            return __('Reserve material', 'taxmod-stock');
        }

        $this->prefetchRowFacts([$thing]);
        $name = $this->rowFacts['name'][$thing];

        return sprintf(__('Reserve: %s', 'taxmod-stock'), $name === '' ? '#' . $thing : $name);
    }

    /** D-1036: the Storno of a reservation, whole or one position, asked in the shared dialog. */
    /**
     * D-1127: each ticked reservation cancelled whole, one Gegenbuchung each — the same act as its row's «Stornieren».
     *
     * @param list<int> $deals
     * @return array<string, mixed>
     */
    private function cancelReservations(array $deals): array
    {
        if ($deals === []) {
            throw StockError::nothingToBook();
        }

        $result = [];

        foreach ($deals as $deal) {
            $result = $this->stock->cancelReservation($deal, null, current_time('Y-m-d H:i:s'), wp_get_current_user()->display_name);
        }

        return $result;
    }

    /**
     * W1-01 «Mehrfach-Storno» (D-1611: every step's way back also as a bulk act): the ticked Vorgänge on a material's Bestand,
     * each by its own Storno, latest first — a Folgebuchung before what it builds on — and all of it one booking: one refused,
     * none stands (D-1605).
     *
     * @param list<array{deal: int, line: int|null, kind: string}> $picks
     * @return array<string, mixed>
     */
    private function cancelMany(array $picks): array
    {
        if ($picks === []) {
            throw StockError::nothingToBook();
        }

        usort($picks, static fn (array $a, array $b): int => [$b['deal'], $b['line'] ?? 0] <=> [$a['deal'], $a['line'] ?? 0]);
        $now = current_time('Y-m-d H:i:s');
        $who = wp_get_current_user()->display_name;

        $refused = null;
        $answer  = \TaxmodStock\WordPress\Plugin::booking(function () use ($picks, $now, $who, &$refused): array|\WP_Error {
            $result = [];

            try {
                foreach ($picks as $pick) {
                    // Each Storno reads the book as the one before it left it: a service holds the tables it read.
                    $book   = new StockService();
                    $result = match ($pick['kind']) {
                        'storno'          => $book->cancelTransfer($pick['deal'], $now, $who),
                        'verbrauchstorno' => $book->cancelConsumption($pick['deal'], $now, $who),
                        'inventurstorno'  => $book->cancelCount($pick['deal'], $pick['line'], $now, $who),
                    };
                }
            } catch (StockError $e) {
                // A refusal after a first Storno takes that one back too (D-1605); the page names why.
                $refused = $e;

                return new \WP_Error('taxmod_stock_' . $e->reason, Messages::of($e));
            }

            return $result;
        });

        if ($refused instanceof StockError) {
            throw $refused;
        }

        if ($answer instanceof \WP_Error) {
            Acts::deny($answer->get_error_message());
        }

        return $answer;
    }

    /**
     * The ticks of «Vorgänge stornieren …», each `deal:line:kind`; a kind other than the three Stornos of the Bestand is dropped.
     *
     * @return list<array{deal: int, line: int|null, kind: string}>
     */
    private static function stornoPicks(): array
    {
        $out = [];

        foreach ((array) ($_POST['stornos'] ?? []) as $pick) {
            $parts = explode(':', sanitize_text_field(wp_unslash((string) $pick)));
            $kind  = sanitize_key($parts[2] ?? '');

            if (count($parts) === 3 && absint($parts[0]) > 0 && in_array($kind, ['storno', 'verbrauchstorno', 'inventurstorno'], true)) {
                $out[$parts[0] . ':' . $parts[1] . ':' . $kind] = ['deal' => absint($parts[0]), 'line' => absint($parts[1]) ?: null, 'kind' => $kind];
            }
        }

        return array_values($out);
    }

    private function reservationStornoDialog(int $deal, ?int $line, string $what): string
    {
        // D-1693 (1), D-1586: without the right to cancel the button is not drawn.
        if (! current_user_can(StockRights::CANCEL)) {
            return '';
        }

        $body = '<input type="hidden" name="transaction" value="' . esc_attr((string) $deal) . '">'
            . ($line === null ? '' : '<input type="hidden" name="line" value="' . esc_attr((string) $line) . '">')
            . '<p class="taxmod-flush">' . esc_html($what) . '</p><p class="description">' . esc_html__('A counter-booking releases the quantity again; both stay and are hidden in the lists.', 'taxmod-stock') . '</p>';

        return $this->dialogForm(ListPage::dialogAction(
            'taxmod-stock-rstorno-' . $deal . '-' . ($line ?? 0),
            __('Cancel booking', 'taxmod-stock'),
            $line === null ? __('Cancel reservation', 'taxmod-stock') : __('Cancel position', 'taxmod-stock'),
            $body,
            'booking',
            'reservierungstorno',
            __('Cancel booking', 'taxmod-stock')
        ));
    }

    /**
     * D-1083, the tab «Reservierungen»: every open reservation of a subject with its positions, and the one reservation of
     * each reserved place (D-1082), whose positions are computed from what lies there and can only be read.
     */
    /** N2 (2.0): other modules add their hits — `apply_filters(SEARCH_FILTER, [], $term)` → list of {group, label, url}. */
    public const SEARCH_FILTER = 'taxmod_logistics_search';

    /**
     * N2 (2.0, Idealbild «Globale Suche»): one field over the logistics — a label code (P-, K-, O-, M-) opens its object at once,
     * then materials (the material search, D-1287), places by name or short code, and what other modules add by the filter.
     */
    private function globalSearch(): string
    {
        $term = trim(sanitize_text_field(wp_unslash((string) ($_GET['q'] ?? ''))));
        $form = '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '"><input type="hidden" name="tab" value="suche">'
            . ListPage::field(InputKind::Line, 'q', $term, ['size' => 40, 'label' => __('Search', 'taxmod-stock')]) . ' '
            . ListPage::button(__('Search', 'taxmod-stock')) . '</form>';

        if ($term === '') {
            return Bar::buttons([$form]) . '<p class="description">' . esc_html__('Searches materials, storage places and lots; a label code such as P-123, K-45, O-7 or M-900 opens its object.', 'taxmod-stock') . '</p>';
        }

        $groups = [];

        // A code as printed on the labels opens its object.
        if (preg_match('/^([PKOM])-?([1-9][0-9]*)$/i', $term, $m) === 1) {
            $id   = (int) $m[2];
            $code = strtoupper($m[1]);
            $hit  = match (true) {
                $code === 'P' && ($thing = (int) ($this->stock->thingOfLot($id))) > 0 => [LabelKind::Lot->code($id), self::lotUrl($thing, $id)],
                in_array($code, ['K', 'O'], true) && $this->stock->table('location')->has($id) => [($code === 'K' ? LabelKind::Box : LabelKind::Place)->code($id) . ' ' . ($this->stock->places()[$id] ?? ''), add_query_arg(['page' => self::PAGE, 'tab' => 'lagerorte', 'ort' => $id], admin_url('admin.php'))],
                $code === 'M' => [LabelKind::Material->code($id), self::thingUrl($id, 'bestand')],
                default => null,
            };

            if ($hit !== null) {
                $groups[__('Label code', 'taxmod-stock')][] = \Taxmod\WordPress\Admin\Link::to($hit[1], trim($hit[0]));
            }
        }

        foreach ($this->stock->searchThings($term, 30) as $hit) {
            $groups[__('Materials', 'taxmod-stock')][] = \Taxmod\WordPress\Admin\Link::to(self::thingUrl($hit['id'], 'bestand'), $hit['word']) . ' <span class="description">' . esc_html($hit['node']) . '</span>';
        }

        $words   = array_values(array_filter(preg_split('/\s+/', mb_strtolower($term)) ?: []));
        $tree    = $this->stock->locationTree();
        $retired = $this->stock->retiredPlaces();
        $short   = $this->stock->structure()->hasField('location_short') ? ($this->stock->fieldWords($this->stock->table('location')->ids(), ['location_short'])['location_short'] ?? []) : [];

        foreach ($this->stock->places() as $place => $label) {
            $text = mb_strtolower($label . ' ' . ($short[$place] ?? ''));

            if (! isset($retired[$place]) && $words !== [] && array_filter($words, static fn (string $word): bool => ! str_contains($text, $word)) === []) {
                $groups[__('Storage places', 'taxmod-stock')][] = \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => self::PAGE, 'tab' => 'lagerorte', 'ort' => $place], admin_url('admin.php')), $tree->pathOf($place));
            }
        }

        foreach ((array) apply_filters(self::SEARCH_FILTER, [], $term) as $hit) {
            if (is_array($hit) && ($hit['label'] ?? '') !== '' && ($hit['url'] ?? '') !== '') {
                $groups[(string) ($hit['group'] ?? __('More', 'taxmod-stock'))][] = \Taxmod\WordPress\Admin\Link::to((string) $hit['url'], (string) $hit['label']);
            }
        }

        $html = '';

        foreach ($groups as $group => $hits) {
            $html .= '<section class="taxmod-record-section"><h3>' . esc_html(sprintf('%s (%s)', $group, ListPage::count(count($hits)))) . '</h3><ul><li>' . implode('</li><li>', array_slice($hits, 0, 50)) . '</li></ul>'
                . ($group === __('Materials', 'taxmod-stock') && count($hits) >= 30 ? '<p>' . \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => self::PAGE, 'tab' => 'material', 's' => $term], admin_url('admin.php')), __('All materials in the list →', 'taxmod-stock')) . '</p>' : '')
                . '</section>';
        }

        return Bar::buttons([$form]) . ($html === '' ? '<p>' . esc_html__('Nothing found.', 'taxmod-stock') . '</p>' : $html);
    }

    /**
     * N8 (2.0, Idealbild «Monatsbericht»): the stock's value now, the losses of a month and the slow movers — each list with the
     * modeller's «Als CSV exportieren» in its columns menu, which is the export for the tax adviser.
     */
    private function monthReport(): string
    {
        $today  = current_time('Y-m-d');
        $months = [];

        for ($i = 0; $i < 13; $i++) {
            $month          = (new \DateTimeImmutable(substr($today, 0, 7) . '-01'))->modify('-' . $i . ' months')->format('Y-m');
            $months[$month] = $month;
        }

        $month  = sanitize_text_field(wp_unslash((string) ($_GET['monat'] ?? '')));
        $month  = isset($months[$month]) ? $month : (string) array_key_first($months);
        $report = $this->stock->monthReport($month, $today);
        $things = $this->stock->things()->all();
        $name   = fn (int $thing): string => \Taxmod\WordPress\Admin\Link::to($this->thingUrl($thing, 'bestand'), $things[$thing] ?? '#' . $thing);
        $form   = '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '"><input type="hidden" name="tab" value="bericht">'
            . '<label>' . esc_html__('Month', 'taxmod-stock') . ' ' . SelectMarkup::of('monat', $months, $month, false) . '</label> '
            . ListPage::button(__('Show', 'taxmod-stock')) . '</form>';

        $losses = [];

        foreach ($report['losses']['rows'] as $row) {
            $losses[] = [$name($row['thing']), esc_html(ListPage::number($row['pieces'])),
                esc_html(ListPage::money($row['value'])) . ($row['unpriced'] > 0 ? ' <span class="taxmod-warning">' . esc_html__('price missing', 'taxmod-stock') . '</span>' : '')];
        }

        $slow = [];

        foreach (array_slice($report['slow'], 0, 200) as $row) {
            $slow[] = [$name($row['thing']), esc_html(ListPage::number($row['pieces'])), esc_html(ListPage::money($row['value'])),
                esc_html($row['last'] === '' ? __('never', 'taxmod-stock') : ListPage::date($row['last']))];
        }

        // Design-Nachtcheck 25.12. (G17): sections of a report, no list to tick — the plain grid, not a list without its bar.
        $number = \Taxmod\WordPress\Draw\GridMarkup::NUMBER;

        return Bar::buttons([$form])
            . '<ul>'
            . '<li>' . esc_html(sprintf(/* translators: %s: amount */ __('Stock value now: %s', 'taxmod-stock'), ListPage::money($report['value'])))
            . ($report['unpriced'] > 0 ? ' <span class="taxmod-warning">' . esc_html(sprintf(/* translators: %d: lots */ _n('%d lot without price', '%d lots without price', $report['unpriced'], 'taxmod-stock'), $report['unpriced'])) . '</span>' : '') . '</li>'
            /* translators: 1: month, 2: amount */
            . '<li>' . esc_html(sprintf(__('Losses and scrap in %1$s: %2$s', 'taxmod-stock'), $month, ListPage::money($report['losses']['total']))) . '</li>'
            /* translators: 1: materials, 2: amount */
            . '<li>' . esc_html(sprintf(__('Slow movers (nothing taken out for a year): %1$d, worth %2$s', 'taxmod-stock'), count($report['slow']), ListPage::money(array_sum(array_column($report['slow'], 'value'))))) . '</li></ul>'
            . '<section class="taxmod-record-section"><h3>' . esc_html(sprintf(/* translators: %s: month */ __('Losses and scrap in %s', 'taxmod-stock'), $month)) . '</h3>'
            . \Taxmod\WordPress\Admin\Table::plain([[__('Material', 'taxmod-stock')], [__('Pieces', 'taxmod-stock'), $number], [__('Value', 'taxmod-stock'), $number]], $losses, __('None.', 'taxmod-stock')) . '</section>'
            . '<section class="taxmod-record-section"><h3>' . esc_html__('Slow movers', 'taxmod-stock') . '</h3>'
            . \Taxmod\WordPress\Admin\Table::plain([[__('Material', 'taxmod-stock')], [__('Pieces', 'taxmod-stock'), $number], [__('Value', 'taxmod-stock'), $number], [__('Last taken out', 'taxmod-stock')]], $slow, __('None.', 'taxmod-stock')) . '</section>'
            . $this->documentJournal($month);
    }

    /** N11 (2.0, provisional): the month's transactions as documents — date, kind, reference, lines, pieces in and out. */
    private function documentJournal(string $month): string
    {
        $s       = $this->stock->structure();
        $journal = $this->stock->documentJournal($month);
        $names   = $this->stock->recordLabels(array_values(array_unique(array_filter(array_column($journal, 'reference')))));
        $rows    = '';

        foreach (array_slice($journal, 0, 500) as $row) {
            $reference = $row['reference'] > 0 ? \Taxmod\WordPress\Admin\Link::to(RecordPage::url($row['reference']), ($names[$row['reference']] ?? '') !== '' ? $names[$row['reference']] : '#' . $row['reference']) : '—';
            $rows     .= '<tr><td>' . \Taxmod\WordPress\Admin\Link::to(RecordPage::url($row['deal']), '#' . $row['deal']) . '</td><td>' . esc_html(ListPage::date(substr($row['date'], 0, 10))) . '</td>'
                . '<td>' . esc_html($this->kindName($s, $row['kind'])) . '</td><td>' . $reference . '</td><td class="taxmod-right">' . esc_html((string) $row['lines']) . '</td>'
                . '<td class="taxmod-right">' . esc_html(ListPage::number($row['in'])) . '</td><td class="taxmod-right">' . esc_html(ListPage::number($row['out'])) . '</td><td></td></tr>';
        }

        $rows = $rows === '' ? '<tr class="no-items"><td class="colspanchange" colspan="8">' . esc_html__('None.', 'taxmod-stock') . '</td></tr>' : $rows;

        return '<section class="taxmod-record-section"><h3>' . esc_html(sprintf(/* translators: 1: month, 2: transactions */ _n('Document journal %1$s (%2$d transaction)', 'Document journal %1$s (%2$d transactions)', count($journal), 'taxmod-stock'), $month, count($journal))) . '</h3>'
            . \Taxmod\WordPress\Admin\Table::list([[__('Transaction', 'taxmod-stock'), '7em'], [__('Date', 'taxmod-stock'), '8em'], [__('Kind', 'taxmod-stock'), '9em'], [__('Reference', 'taxmod-stock')], [__('Lines', 'taxmod-stock'), '5em'], [__('In', 'taxmod-stock'), '6em'], [__('Out', 'taxmod-stock'), '6em']], $rows, '', true, '', false) . '</section>';
    }

    private function reservationList(): string
    {
        $s = $this->stock->structure();

        if (! $s->hasValue('kind_reservation')) {
            return '<div class="notice notice-warning inline"><p>' . esc_html__('Reservations need the transaction kind «Reservation» and the fields «Reference», «Deadline» and «Material» (values.kind_reservation, fields.transaction_reference, fields.transaction_deadline, fields.line_thing in the stock structure).', 'taxmod-stock') . '</p></div>';
        }

        $ledger   = $this->stock->ledger();
        $list     = $this->stock->reservations();
        $flags    = $this->stock->reservedPlaces();
        $tree     = $this->stock->locationTree();
        $places   = $this->stock->places();
        $things   = $this->stock->things()->all();
        $open     = $list->open();
        $subjects = $this->stock->recordLabels(array_values(array_unique(array_filter(array_map(static fn (array $h): int => $h['subject'], $open)))));
        // B14: every quantity with its unit, read once for the materials of the page.
        $shownThings = [];

        foreach ($open as $head) {
            foreach ($head['positions'] as $position) {
                $shownThings[(int) $position['thing']] = true;
            }
        }

        foreach ($flags->holdings($ledger) as $held) {
            foreach (array_keys($held) as $lot) {
                $shownThings[(int) $ledger->thingOf((int) $lot)] = true;
            }
        }

        $units = $this->stock->unitWords(array_keys($shownThings));
        $name     = fn (int $thing): string => \Taxmod\WordPress\Admin\Link::to($this->thingUrl($thing, 'bestand'), $things[$thing] ?? '#' . $thing);
        $body     = '';

        foreach ($open as $deal => $head) {
            $subject = $subjects[$head['subject']] ?? '#' . $head['subject'];
            $lines   = '';

            foreach ($head['positions'] as $line => $position) {
                $lines .= '<li>' . $name($position['thing']) . ' · ' . esc_html(ListPage::number($position['quantity']) . ' ' . ($units[$position['thing']] ?? ''))
                    . ($position['lot'] === null ? '' : ' · ' . \Taxmod\WordPress\Admin\Link::to(self::lotUrl((int) $position['thing'], (int) $position['lot']), __('Lot', 'taxmod-stock') . ' #' . $position['lot']))
                    . ' ' . $this->reservationStornoDialog($deal, $line, sprintf(/* translators: 1: material, 2: quantity */ __('%1$s, %2$s', 'taxmod-stock'), $things[$position['thing']] ?? '#' . $position['thing'], ListPage::number($position['quantity']))) . '</li>';
            }

            $body .= str_replace('<tr>', '<tr id="taxmod-stock-r' . esc_attr((string) $deal) . '">', ListPage::row(
                self::BULK_FORM,
                'r' . $deal,
                [esc_html($head['label']), esc_html($subject), ListPage::dateCell($head['date']), $head['deadline'] === '' ? '—' : ListPage::dateCell($head['deadline']), esc_html((string) count($head['positions']))],
                $this->reserveFormDialog(0, 'reservierungen', $head['subject']) . ' ' . $this->reservationStornoDialog($deal, null, $head['label'] . ' · ' . $subject),
                '<ul class="taxmod-flush">' . $lines . '</ul>'
            ));
        }

        // D-1582: what an order of the box was given, per lot — the box's reservation made more exact, not a second one.
        $given = [];

        foreach ($open as $deal => $head) {
            foreach ($head['positions'] as $position) {
                if ($position['lot'] !== null) {
                    $given[$position['lot']][$deal] = ($given[$position['lot']][$deal] ?? 0.0) + $position['quantity'];
                }
            }
        }

        foreach ($flags->holdings($ledger) + array_fill_keys($flags->flagged(), []) as $holder => $lots) {
            $lines   = '';
            $project = $tree->projectOf($holder) ?? __('Production', 'taxmod-stock');

            foreach ($lots as $lot => $at) {
                foreach ($at as $place => $quantity) {
                    $held   = (int) $ledger->thingOf($lot);
                    $lines .= '<li>' . $name($held) . ' · ' . esc_html(ListPage::number($quantity) . ' ' . ($units[$held] ?? '')) . ' · ' . \Taxmod\WordPress\Admin\Link::to(self::lotUrl($held, (int) $lot), __('Lot', 'taxmod-stock') . ' #' . $lot)
                        . ' · ' . $this->placeLink((int) $place, $places[$place] ?? $this->stock->locationTree()->pathOf($place)) . '</li>';
                }

                $here  = array_sum($at);
                $split = '';

                foreach ($given[$lot] ?? [] as $deal => $pieces) {
                    $pieces = min($pieces, $here);
                    $here  -= $pieces;
                    $split .= '<li>' . esc_html(ListPage::number($pieces)) . ' → ' . \Taxmod\WordPress\Admin\Link::to($this->reservationUrl('r' . $deal), (string) ($subjects[$open[$deal]['subject']] ?? '#' . $open[$deal]['subject'])) . '</li>';
                }

                if ($split !== '') {
                    $lines .= '<li class="taxmod-unbulleted"><ul class="taxmod-flush taxmod-indent-1-5em">' . $split
                        . '<li>' . esc_html(ListPage::number(max(0.0, $here))) . ' → ' . esc_html(sprintf(/* translators: %s: the project of the box */ __('free for %s', 'taxmod-stock'), $project)) . '</li></ul></li>';
                }
            }

            $body .= str_replace('<tr>', '<tr id="taxmod-stock-o' . esc_attr((string) $holder) . '">', ListPage::row(
                self::BULK_FORM,
                'o' . $holder,
                [esc_html(sprintf(/* translators: %s: the reserved place, by its path */ __('Place %s', 'taxmod-stock'), $tree->pathOf($holder))), esc_html($project), '', '—', esc_html((string) count($lots))],
                '<span class="description">' . esc_html__('read-only, calculated from the place', 'taxmod-stock') . '</span>',
                $lines === '' ? '<p class="description">' . esc_html__('Nothing lies there.', 'taxmod-stock') . '</p>' : '<ul class="taxmod-flush">' . $lines . '</ul>'
            ));
        }

        // D-1127: the row's «Stornieren» for every ticked reservation; a reserved place is freed only by moving its goods out.
        $storno = ! StockRights::mayCancelMany() ? [] : ['taxmod-stock-reservations-storno' => [__('Cancel booking …', 'taxmod-stock'), '<div class="alignleft actions">'
            . ListPage::dialogAction('taxmod-stock-reservations-storno', __('Cancel booking …', 'taxmod-stock'), __('Cancel selected reservations', 'taxmod-stock'),
                '<p class="description taxmod-flush-top">' . esc_html__('One counter-booking per ticked reservation that releases its quantities again; reserved places stay as they are.', 'taxmod-stock') . '</p>',
                'booking', 'reservierungensammelstorno', __('Cancel booking', 'taxmod-stock'), self::BULK_FORM) . '</div>']];
        $count  = sprintf(/* translators: %d: number of reservations */ _n('%d reservation', '%d reservations', count($open), 'taxmod-stock'), count($open));
        $bar    = str_replace(
            ['name="action" id="' . self::BULK_FORM . '-action"', '</form>'],
            ['name="bulk" id="' . self::BULK_FORM . '-action"', '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"></form>'],
            // D-1403, his word 2026-11-16 «was ist aus der einen toolbar geworden»: «Neue Reservierung» stands in the bulk bar's row.
            self::bulkBar(self::BULK_FORM, $count, '<div class="alignleft actions">' . Bar::buttons([[$this->reserveFormDialog(0, 'reservierungen')]]) . '</div>', $storno)
        );

        return '<p>' . esc_html__('One reservation per reference: project or sale. A storage place reserved for production has exactly one reservation, calculated from what lies there.', 'taxmod-stock') . '</p>'
            . $bar
            . \Taxmod\WordPress\Admin\Table::list([[__('Reservation', 'taxmod-stock'), ''], [__('Reference', 'taxmod-stock'), '14em'], [__('Date', 'taxmod-stock'), '7em'], [__('Deadline', 'taxmod-stock'), '7em'], [__('Positions', 'taxmod-stock'), '6em']],
                $body === '' ? $this->noItems(5) : $body);
    }

    /** D-1301: where the manufacturing module lists the project boxes; null while that module is not there. */
    public static function boxesInModule(): ?string
    {
        return isset(ModulePage::all()[self::MANUFACTURING]) ? add_query_arg('tab', 'boxes', ModulePage::url(self::MANUFACTURING)) : null;
    }

    /**
     * D-1139, his word «projekt gebinde … haben die ja ein bom und auch evtl einen bestand … ob der übereinstimmt bzw was
     * fehlt»: each project box against its project's parts list, read only.
     */
    private function projectBoxList(): string
    {
        $boxes = $this->stock->projectBoxes();

        if ($this->stock->projectBill(0) === null) {
            return '<div class="notice notice-warning inline"><p>' . esc_html__('The comparison needs the path from the project to the parts list: nodes.project, nodes.board, nodes.board_revision, nodes.bom_position and fields.project_boards, board_revisions, revision_positions, position_part, position_count in the stock structure.', 'taxmod-stock') . '</p></div>';
        }

        $tree     = $this->stock->locationTree();
        $things   = $this->stock->things()->all();
        $bills    = [];
        $wanted   = [];

        foreach ($boxes as $place => $project) {
            $bill           = $this->stock->projectBill($project);
            $rows           = $bill === null ? [] : $bill->compare($this->stock->presentIn($place));
            $bills[$place]  = [$bill, $rows];
            $wanted         = [...$wanted, $project, ...($bill?->revisions ?? []), ...array_column($rows, 'thing')];
        }

        $names = $this->stock->recordLabels(array_values(array_unique(array_filter($wanted, static fn (int $id): bool => $id > 0))));
        $name  = static fn (int $id): string => $things[$id] ?? $names[$id] ?? '#' . $id;
        $body  = '';

        foreach ($bills as $place => [$bill, $rows]) {
            $missing = count(array_filter($rows, static fn (array $row): bool => $row['missing'] > 0.0));
            $surplus = count(array_filter($rows, static fn (array $row): bool => $row['surplus'] > 0.0));
            $lines   = [];

            foreach ($rows as $row) {
                $lines[] = [\Taxmod\WordPress\Admin\Link::to(self::thingUrl($row['thing'], 'bestand'), $name($row['thing'])),
                    esc_html(ListPage::number($row['needed'])), esc_html(ListPage::number($row['present'])),
                    $row['missing'] > 0.0 ? '<strong>' . esc_html(ListPage::number($row['missing'])) . '</strong>' : '',
                    $row['surplus'] > 0.0 ? esc_html(ListPage::number($row['surplus'])) : ''];
            }

            $revisions = $bill === null || $bill->revisions === [] ? '' : '<p class="description">' . esc_html(sprintf(
                /* translators: %s: the revisions the parts list was read from */
                __('Parts list from: %s (newest revision per board, for 1 piece)', 'taxmod-stock'),
                implode(', ', array_map($name, $bill->revisions))
            )) . '</p>';
            $details = $bill === null || $bill->needed === []
                ? '<p class="description">' . esc_html__('The project has no parts list (board › revision › positions).', 'taxmod-stock') . '</p>'
                : $revisions . \Taxmod\WordPress\Admin\Table::plain([[__('Part', 'taxmod-stock')], [__('Expected', 'taxmod-stock'), GridMarkup::NUMBER],
                    [__('In container', 'taxmod-stock'), GridMarkup::NUMBER], [__('Missing', 'taxmod-stock'), GridMarkup::NUMBER], [__('Too much', 'taxmod-stock'), GridMarkup::NUMBER]], $lines, '', 'taxmod-max-720px');
            $state   = $bill === null || $bill->needed === [] ? __('no parts list', 'taxmod-stock') : ($missing === 0 ? __('complete', 'taxmod-stock') : sprintf(
                /* translators: %d: number of parts that are short */
                _n('%d part missing', '%d parts missing', $missing, 'taxmod-stock'),
                $missing
            ));

            $body .= ListPage::row(
                self::BULK_FORM,
                'g' . $place,
                [esc_html($tree->pathOf($place)), esc_html($name($boxes[$place])), esc_html((string) count($bill?->needed ?? [])), esc_html($state), esc_html($surplus === 0 ? '—' : (string) $surplus)],
                ListPage::iconButton('location', __('To the place', 'taxmod-stock'), add_query_arg(['page' => self::PAGE, 'tab' => 'lagerstruktur', 'ort' => $place], admin_url('admin.php'))),
                $details
            );
        }

        return Screen::title(__('Project containers', 'taxmod-stock')) . '<p>' . esc_html__('Each storage place with a project against its project\'s parts list: what is there, what is missing, what is too much. Everything in the container and in the places in it is counted.', 'taxmod-stock') . '</p>'
            . Bar::list(sprintf(/* translators: %d: boxes */ _n('%d container', '%d container', count($boxes), 'taxmod-stock'), count($boxes)), '', '', true)
            . \Taxmod\WordPress\Admin\Table::list([[__('Container', 'taxmod-stock'), ''], [__('Project', 'taxmod-stock'), '14em'], [__('Parts', 'taxmod-stock'), '5em'], [__('Status', 'taxmod-stock'), '10em'], [__('Too much', 'taxmod-stock'), '6em']],
                $body === '' ? $this->noItems(5) : $body);
    }

    /**
     * D-1036: «Stornieren» of a Vorgang, asked in the shared dialog; the Storno names who and when. Idealbild P0: with
     * Folgebuchungen the dialog lists them in the order to cancel them, each linked; `$blocks` says the Storno waits for them.
     *
     * @param list<\TaxmodStock\Core\FollowUp> $chain
     */
    private function stornoDialog(int $thing, int $deal, string $what, string $booking = 'storno', ?int $line = null, array $chain = [], bool $blocks = false): string
    {
        // D-1693 (1), D-1586: without the right to cancel the button is not drawn.
        if (! current_user_can(StockRights::CANCEL)) {
            return '';
        }

        $body = '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '"><input type="hidden" name="transaction" value="' . esc_attr((string) $deal) . '">'
            . ($line === null ? '' : '<input type="hidden" name="line" value="' . esc_attr((string) $line) . '">')
            . '<p class="taxmod-flush">' . esc_html($what) . '</p>'
            . ($chain === [] ? '<p class="description">' . esc_html__('A counter-booking cancels the transaction; both stay and are hidden in the lists.', 'taxmod-stock') . '</p>' : $this->followUpList($chain, $blocks))
            . $this->forecastNote($deal);

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-stock-storno-' . $deal . '-' . ($line ?? 0), __('Cancel booking', 'taxmod-stock'), $line === null ? __('Cancel transaction', 'taxmod-stock') : __('Cancel position', 'taxmod-stock'), $body, 'booking', $booking, __('Cancel booking', 'taxmod-stock'))
            . '</form>';
    }

    /** Plan 1.2 «Prognose» (provisional): the reservations and sales a Storno would leave short, before it is booked. */
    private function forecastNote(int $deal): string
    {
        $forecast = $this->stock->cancelForecast($deal);

        if ($forecast['short'] === []) {
            return '';
        }

        $things = $this->stock->things();
        $items  = '';

        foreach ($forecast['short'] as $thing => $missing) {
            /* translators: 1: quantity, 2: material */
            $items .= '<li>' . esc_html(sprintf(__('%1$s of %2$s would then be missing for:', 'taxmod-stock'), ListPage::number($missing), $things->word($thing)));
            $names  = [];

            foreach ($forecast['hits'] as $hit) {
                if ($hit['thing'] === $thing) {
                    $names[] = esc_html(($hit['label'] !== '' ? $hit['label'] : '#' . $hit['reservation']) . ' (' . ListPage::number($hit['quantity']) . ')');
                }
            }

            $items .= ' ' . implode(', ', $names) . '</li>';
        }

        return '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(/* translators: %d: reservations */ _n('Forecast: this hits %d reservation or sale.', 'Forecast: this hits %d reservations or sales.', count($forecast['hits']), 'taxmod-stock'), count($forecast['hits']))) . '</p><ul>' . $items . '</ul></div>';
    }

    /**
     * Idealbild P0 «Das System zeigt den Abhängigkeitsbaum»: the Folgebuchungen, latest first — the order to cancel them —
     * each linked to where it came from, else to the Bestand of its material (D-1682: the link says when it leaves the area).
     *
     * @param list<\TaxmodStock\Core\FollowUp> $chain
     */
    private function followUpList(array $chain, bool $blocks): string
    {
        $s       = $this->stock->structureWithKinds();
        $deals   = $this->stock->table('transaction');
        $origins = $this->origins($deals, array_map(static fn (\TaxmodStock\Core\FollowUp $f): int => $f->deal, $chain));
        $ledger  = $this->stock->ledger();
        $items   = '';

        foreach ($chain as $follow) {
            $thing = (int) ($ledger->thingOf($follow->lots[0] ?? 0) ?? 0);
            $url   = $origins[$follow->deal] ?? ($thing > 0 ? self::thingUrl($thing, 'bestand') : '');
            /* translators: 1: date, 2: name of the Vorgang, 3: its record id */
            $label = sprintf(__('%1$s · %2$s #%3$s', 'taxmod-stock'), ListPage::date(substr($follow->date, 0, 10)), $follow->title === '' ? $this->kindName($s, $follow->kind) : $follow->title, $follow->deal);
            $items .= '<li>' . ($url === '' ? esc_html($label) : \Taxmod\WordPress\Admin\Link::to($url, $label)) . '</li>';
        }

        return '<p class="taxmod-flush">' . ($blocks
                ? esc_html__('Follow-up bookings build on this stock. Cancel those first, in this order:', 'taxmod-stock')
                : esc_html__('Follow-up bookings on this lot (the cancellation works while the quantity still lies at the place):', 'taxmod-stock')) . '</p>'
            . '<ol class="taxmod-flush">' . $items . '</ol>';
    }

    /** The word for a kind of Vorgang, for a Folgebuchung without a name of its own. */
    private function kindName(\TaxmodStock\Core\Structure $s, int $kind): string
    {
        return match (true) {
            $kind === $s->value('kind_receipt')                                  => __('Goods in', 'taxmod-stock'),
            $kind === $s->value('kind_count')                                    => __('Stocktaking', 'taxmod-stock'),
            $s->hasValue('kind_transfer') && $kind === $s->value('kind_transfer') => __('Transfer', 'taxmod-stock'),
            in_array($kind, $s->consumptionKinds(), true)                        => __('Consumption', 'taxmod-stock'),
            default                                                              => __('Transaction', 'taxmod-stock'),
        };
    }

    /**
     * The movements per lot: date, kind, place and quantity of each line, read from the Vorgänge in one go (CD-7). A Storno
     * and what it cancels are left out (D-1036); an Umbuchung and a consumption offer their own Storno, a count one per lot.
     *
     * @param list<int> $lots
     * @return array<int, string> lot → its movements as a list
     */
    private function movements(array $lots, int $thing): array
    {
        $s       = $this->stock->structureWithKinds();
        $lines   = $this->stock->table('line');
        $deals   = $this->stock->table('transaction');
        $places  = $this->stock->places();
        $kinds   = [
            $s->value('kind_receipt')     => __('Goods in', 'taxmod-stock'),
            $s->value('kind_consumption') => __('Consumption', 'taxmod-stock'),
            $s->value('kind_count')       => __('Stocktaking', 'taxmod-stock'),
        ] + ($s->hasValue('kind_transfer') ? [$s->value('kind_transfer') => __('Transfer', 'taxmod-stock')] : [])
            + ($s->hasValue('kind_sale') ? [$s->value('kind_sale') => __('Sale', 'taxmod-stock')] : []);
        // D-1297: a kind below «Verbrauch» is shown with its own name from the model.
        foreach ($this->stock->consumptionKindTree() as $art => $node) {
            $kinds[$art] = __('Consumption', 'taxmod-stock') . ' · ' . $node['name'];
        }
        $wanted  = array_flip($lots);
        $hidden  = (new Storno($s))->pairedLines($lines) + Ledger::reservationLines($s, $deals);
        $where   = $s->hasField('line_location') ? $s->field('line_location') : null;
        $dealOf  = [];
        $offered = [];
        $out     = [];

        foreach ($deals->ids() as $deal) {
            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $dealOf[(int) $line] = $deal;
            }
        }

        $shown = [];

        foreach ($lines->ids() as $line) {
            if (isset($dealOf[$line]) && ! isset($hidden[$line]) && isset($wanted[(int) $lines->first($line, $s->field('line_lot'))])) {
                $shown[$dealOf[$line]] = true;
            }
        }

        $origins = $this->origins($deals, array_keys($shown));
        $follow  = new FollowUpBookings($s, $deals, $lines);

        foreach ($lines->ids() as $line) {
            $lot = (int) $lines->first($line, $s->field('line_lot'));

            if (! isset($wanted[$lot]) || isset($hidden[$line])) {
                continue;
            }

            $deal     = $dealOf[$line] ?? null;
            $kind     = $deal === null ? 0 : (int) $deals->first($deal, $s->field('transaction_kind'));
            $place    = $where === null ? 0 : (int) $lines->first($line, $where);
            $transfer = $deal !== null && $s->hasValue('kind_transfer') && $kind === $s->value('kind_transfer');
            // Earth-e2e 19.12.: a sale's goods out counts as consumption but is taken back in the sale («Handed over» one step back),
            // so it gets the greyed way back below, not a Storno of its own.
            $sold     = $s->hasValue('kind_sale') && $kind === $s->value('kind_sale');
            $consumed = $deal !== null && ! $sold && in_array($kind, $s->consumptionKinds(), true) && $s->hasField('line_reverses');
            $counted  = $deal !== null && $kind === $s->value('kind_count') && $s->hasField('line_reverses');
            // One Storno per Umbuchung or consumption, at its first line on this lot; a count only for this lot's position.
            // Idealbild P0: a count that put stock in waits for its Folgebuchungen; an Umbuchung names them as a hint.
            $chain    = $counted || ($transfer && ! isset($offered[$deal])) ? $follow->ofDeal($deal, $counted ? $line : null) : [];
            $storno   = match (true) {
                $counted                                         => ' ' . $this->stornoDialog($thing, $deal, sprintf(/* translators: 1: the Inventur, 2: record id of the lot */ __('%1$s · lot #%2$s', 'taxmod-stock'), (string) $deals->first($deal, $s->field('label')), $lot), 'inventurstorno', $line, $chain, true),
                ($transfer || $consumed) && ! isset($offered[$deal]) => ' ' . $this->stornoDialog($thing, $deal, (string) $deals->first($deal, $s->field('label')), $transfer ? 'storno' : 'verbrauchstorno', null, $chain),
                default                                          => '',
            };

            // Stefan 19.12. «was gerade nicht umkehrbar ist, erscheint grau, mit dem Hinweis, welcher Status-Rücksprung nötig ist»:
            // a Vorgang whose way back lies elsewhere shows the ↶ greyed, once, its tooltip naming that way.
            if ($storno === '' && $deal !== null && ! isset($offered[$deal]) && current_user_can(StockRights::CANCEL)) {
                $offered[$deal] = true;
                $storno         = ' ' . ListPage::iconButton(ListPage::ICON_UNDO, '', disabled: $this->wayBack($s, $deals, $deal, $kind));
            }

            // W1-01: each Vorgang offering its Storno can also be ticked for «Vorgänge stornieren …» of the Bestand's bulk bar.
            if ($storno !== '' && ($counted || $transfer || $consumed)) {
                $booking = $counted ? 'inventurstorno' : ($transfer ? 'storno' : 'verbrauchstorno');
                $storno  = ' ' . ListPage::field(InputKind::Tick, 'stornos[]', $deal . ':' . ($counted ? $line : 0) . ':' . $booking, ['form' => self::LOT_FORM, 'label' => __('Select for cancellation', 'taxmod-stock')]) . $storno;
            }

            if ($transfer || $consumed) {
                $offered[$deal] = true;
            }

            // Stefan 2026-12-02 «die we nummer mit anzeigen damit man in den beständen sieht ob sie gleich sind»: each Vorgang
            // carries its record number, so two lots from one Wareneingang — or a double booking from two — show at a glance.
            $out[$lot]  = ($out[$lot] ?? '') . '<li>' . esc_html($deal === null ? '—' : ListPage::date(substr((string) $deals->first($deal, $s->field('transaction_date')), 0, 10)))
                . ' · ' . (isset($origins[$deal ?? 0]) ? \Taxmod\WordPress\Admin\Link::to($origins[$deal], $kinds[$kind] ?? '') : esc_html($kinds[$kind] ?? ''))
                . ($deal === null ? '' : ' #' . esc_html((string) $deal))
                . ($place > 0 ? ' · ' . $this->placeLink($place, $places[$place] ?? $this->stock->locationTree()->pathOf($place)) : '')
                . ' · ' . esc_html(ListPage::number((string) $lines->first($line, $s->field('line_quantity')))) . $storno . '</li>';
        }

        return array_map(static fn (string $html): string => '<ul class="taxmod-flush taxmod-space-above-4px">' . $html . '</ul>', $out);
    }

    /**
     * Stefan 19.12.: where a Vorgang without its own Storno here is taken back — the step to go back to, in the module that
     * booked it (D-1611, D-1701). The Vorgang's link (its origin) opens that page.
     */
    private function wayBack(\TaxmodStock\Core\Structure $s, Table $deals, int $deal, int $kind): string
    {
        $order     = $s->hasField('transaction_order') ? (int) $deals->first($deal, $s->field('transaction_order')) : 0;
        $reference = $s->hasField('transaction_reference') ? (int) $deals->first($deal, $s->field('transaction_reference')) : 0;

        return match (true) {
            $kind === $s->value('kind_receipt') && $order > 0      => __('Not cancellable here: cancel the goods in at its order (Wareneingang › «Cancel booking»).', 'taxmod-stock'),
            $kind === $s->value('kind_receipt') && $reference > 0  => __('Not cancellable here: go back a step where it was booked — a build order «Back to build», a sale «back from Handed over».', 'taxmod-stock'),
            $s->hasValue('kind_sale') && $kind === $s->value('kind_sale') => __('Not cancellable here: in the sale, move «Handed over» back one step; that cancels the goods out.', 'taxmod-stock'),
            $s->hasValue('kind_relocation') && $kind === $s->value('kind_relocation') => __('Not cancellable here: move the container back to its old place.', 'taxmod-stock'),
            default                                                => __('Not cancellable on its own.', 'taxmod-stock'),
        };
    }

    /**
     * Stefan 01.12. «warum dann da kein Link zum Wareneingang ist»: each Vorgang links to where it came from — the order of a
     * Wareneingang, the Fertigungsauftrag, sale or project it names. The page belongs to whichever module answers the modeller's
     * `taxmod_record_home` (D-1483) for that record, so no kind is special-cased here; a record nobody answers for (a purpose)
     * stays plain text. The nodes are read in one go (CD-7), and the link carries the way back (D-1179).
     *
     * @param list<int> $wanted the Vorgänge shown
     * @return array<int, string> Vorgang → the page of its origin
     */
    private function origins(Table $deals, array $wanted): array
    {
        $s      = $this->stock->structure();
        $fields = array_values(array_filter(['transaction_order', 'transaction_reference'], [$s, 'hasField']));
        $origin = [];

        foreach ($wanted as $deal) {
            foreach ($fields as $field) {
                $record = (int) $deals->first($deal, $s->field($field));

                if ($record > 0) {
                    $origin[$deal] = $record;
                    break;
                }
            }
        }

        if ($origin === []) {
            return [];
        }

        $nodes = $this->stock->nodesOf(array_values(array_unique($origin)));
        $pages = [];

        foreach (array_unique($origin) as $record) {
            $node           = (int) ($nodes[$record] ?? 0);
            $pages[$record] = (string) apply_filters('taxmod_record_home', null, $record, $node, $node);
        }

        $back = __('Stock', 'taxmod-stock');

        return array_filter(array_map(static fn (int $record): string => $pages[$record] === '' ? '' : LogisticsShell::withOrigin($pages[$record], $back), $origin));
    }

    public static function thingUrl(int $thing, string $view): string
    {
        // Stefan 23.12. 12:18 («die gleiche Ansicht … aber der nicht auf Material springt»): a material opened from a page of
        // «Bestand» is the same view, but it keeps the menu on «Bestand» (D-1581) — and so do its tabs, which come back here.
        $page      = sanitize_key((string) ($_GET['page'] ?? ''));
        $fromStock = $page === self::PAGE && (self::asksStock() || in_array(sanitize_key((string) ($_GET['tab'] ?? '')), self::STOCK_AREA_TABS, true));

        return add_query_arg(['page' => self::PAGE, 'tab' => 'material', 'thing' => $thing, 'view' => $view] + ($fromStock ? [self::ASKS_STOCK => '1'] : []), admin_url('admin.php'));
    }

    /**
     * D-1230, his word «generell drucken knopf durch icon drucker ersetzten … umbuchen zwei gegenläufige pfeile … ein icon für
     * ausbuchen»: the modeller's icon for an act, or none on a modeller without them (the word stays then).
     */
    private static function icon(string $constant): string
    {
        return defined(ListPage::class . '::' . $constant) ? (string) constant(ListPage::class . '::' . $constant) : '';
    }

    /** D-1451: a button of its own drawn as the modeller's icon with the word as tooltip, or the word where the icon is missing. */
    /**
     * The row act whose icon the settings may leave empty (D-1661): the shared icon button, or the shared text button with the word.
     * Without `$value` it is shown locked, `$why` as its tooltip.
     */
    private function iconOrWordButton(string $constant, string $word, string $value, bool $primary = false, string $why = '', string $form = '', string $needs = ''): string
    {
        $icon = self::icon($constant);
        // F59: off until the field named holds a value — the modeller's script turns it on (data-taxmod-needs).
        $wait = $needs === '' ? [] : ['disabled' => '', 'data-taxmod-needs' => $needs];

        if ($icon !== '') {
            // D-1683: a row's main function is blue, grey while it cannot be done; an older modeller without the flag draws it plain.
            static $knows = null;
            $knows ??= (new \ReflectionMethod(ListPage::class, 'iconButton'))->getNumberOfParameters() >= 11;
            $main    = $primary && $knows;

            return $main
                ? ListPage::iconButton($icon, $word, name: $value === '' ? '' : 'booking', value: $value, form: $form, disabled: $why, attributes: $wait, primary: true)
                : ListPage::iconButton($icon, $word, name: $value === '' ? '' : 'booking', value: $value, form: $form, disabled: $why, attributes: $wait);
        }

        return $why !== ''
            ? ListPage::button($word, attributes: ['type' => 'button', 'disabled' => '', 'title' => $why])
            : ListPage::button($word, '', $primary, 'booking', $value, $form, ['title' => $word] + $wait);
    }


    /** Beta 1.0.1 (S13): the purchases' lots for «Ausbuchen» on «Eingebucht», read once per page. */
    private ?\TaxmodStock\WordPress\InboundService $bookOutInbound = null;

    /** @var array{quantity: string, kind: string}|null the consumption controls, drawn once for all «Ausbuchen» dialogs of a page */
    private ?array $bookOutControls = null;

    /** @var array<string, array<int, string>>|null the purposes, read once for all «Ausbuchen» forms of a page */
    private ?array $purposes = null;

    /** @var array{name: array<int, string>, unit: array<int, string>, pack: array<int, bool>} what the row dialogs need per material */
    private array $rowFacts = ['name' => [], 'unit' => [], 'pack' => []];

    /** @var array<int, array{poles: int, rows: int, loss: int}|false> D-1596: per material whether «Zerlegen» is offered, read once. */
    private array $splittable = [];

    /** D-1596: one dialog opened per page, the first that the link names. */
    private bool $splitOpened = false;

    /**
     * CD-7: the names, units and packs of the materials whose rows get dialogs, one read each for all of them.
     *
     * @param list<int> $things
     */
    private function prefetchRowFacts(array $things): void
    {
        $missing = array_values(array_diff(array_unique(array_map('intval', $things)), array_keys($this->rowFacts['name'])));

        if ($missing === []) {
            return;
        }

        // The label each row's print button starts with is read from the material's Bauform — for all rows at once.
        $this->stock->rememberForms($missing);
        $names = $this->stock->recordLabels($missing);
        $units = $this->stock->unitWords($missing);
        $packs = $this->stock->packsOf($missing);

        foreach ($missing as $thing) {
            $this->rowFacts['name'][$thing] = (string) ($names[$thing] ?? '');
            $this->rowFacts['unit'][$thing] = (string) ($units[$thing] ?? '');
            $this->rowFacts['pack'][$thing] = ($packs[$thing] ?? null) !== null;
        }
    }

    /** D-1436: a dialog's title names the act and its subject — «Umbuchen: <material> (P-<lot>)». */
    private function dialogTitle(string $verb, int $thing, int $lot): string
    {
        $this->prefetchRowFacts([$thing]);
        $name = $this->rowFacts['name'][$thing];

        // Gesamttest 2.0 run 7: a dialog of the material, not of one lot, names no lot (no «(P-0)»).
        return $lot > 0 ? sprintf('%s: %s (P-%d)', $verb, $name === '' ? '#' . $thing : $name, $lot) : sprintf('%s: %s', $verb, $name === '' ? '#' . $thing : $name);
    }

    /** The origin of a lot without purchase or build: the «Satz packen» that made it (B12), else the stocktaking. */
    private function unboughtOrigin(int $lot): string
    {
        $deal = $this->stock->packedLots()[$lot] ?? 0;

        return $deal > 0 ? $this->recordLink($deal, __('Packed', 'taxmod-stock') . ' #' . $deal) : esc_html__('Stocktaking', 'taxmod-stock');
    }

    /**
     * D-1637 «Falsches Material» of one lot: the right material from the one tree dialog (D-1619); lot, purchase and the
     * purchase's other lots of the old material move to it in one act. Back: the same step to the old material (D-1611).
     */
    private function materialChangeDialog(int $thing, int $lot, int $returnPlace = 0): string
    {
        $switch = 'taxmod-stock-material-change-' . $lot;
        // From a place's stock back to that place; from a material's Bestand on to the new material's, where the lot is now.
        $body   = '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '"><input type="hidden" name="lot" value="' . esc_attr((string) $lot) . '">'
            . ($returnPlace > 0 ? $this->returnFields('lagerorte', $returnPlace) : '')
            . self::actForm([$this->materialChangeRow($switch . '-form', '')]);

        return '<form id="' . esc_attr($switch . '-form') . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction($switch, __('Wrong material', 'taxmod-stock'), $this->dialogTitle(__('Wrong material', 'taxmod-stock'), $thing, $lot), $body, 'booking', 'materialwechsel', __('Change material', 'taxmod-stock'), '', 'tag')
            . '</form>';
    }

    /**
     * D-1637: «Falsches Material …» for the ticked lots of a list — the same choice in the shared bulk dialog.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function materialChangeAsk(string $formId): array
    {
        $switch = $formId . '-material-change';
        $body   = self::actForm([$this->materialChangeRow($formId, __('Each ticked lot goes to the chosen material, with its order item.', 'taxmod-stock'))]);

        return [$switch => [__('Wrong material …', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction($switch, __('Wrong material …', 'taxmod-stock'), __('Assign selected to another material', 'taxmod-stock'),
            $body, 'booking', 'sammelmaterialwechsel', __('Change material', 'taxmod-stock'), $formId) . '</div>']];
    }

    /** @return array{label: string, control: string, hint: string} the material choice of «Falsches Material», searching materials only */
    private function materialChangeRow(string $formId, string $lead): array
    {
        $address = static fn (string $action): string => add_query_arg(['action' => $action, '_ajax_nonce' => wp_create_nonce($action)], admin_url('admin-post.php'));

        return ['label' => __('Right material', 'taxmod-stock'),
            'control' => \Taxmod\WordPress\Admin\RecordPick::remote('material', null, '', [
                'search' => __('Find material …', 'taxmod-stock'),
                'tree'   => __('Choose in the tree', 'taxmod-stock'),
                'clear'  => __('Reset', 'taxmod-stock'),
            ], false, '', $formId, [], ['search' => $address(self::THING_SEARCH), 'branch' => $address(self::THING_BRANCH), 'title' => __('Choose the right material', 'taxmod-stock')]),
            'hint' => trim($lead . ' ' . __('Lot, order item and the other lots of the same order item go to the chosen material; the transactions follow the lots, nothing is booked. Back: here again «Wrong material» and choose the old one.', 'taxmod-stock'))];
    }

    /**
     * D-1596: «Zerlegen» of one row — a strip split by hand. The strip is drawn pin by pin: a click cuts (on the pin where
     * a cut costs one, between the pins where it costs none), a click on a cut takes it back; the same pieces for as many
     * strips as he says, at most what lies here. Only for a material that can be split.
     */
    private function splitDialog(int $thing, int $lot, int $place, float $quantity): string
    {
        $this->splittable[$thing] ??= $this->stock->splittable([$thing])[$thing] ?? false;
        $strip = $this->splittable[$thing];

        if ($strip === false || $quantity < 1.0) {
            return '';
        }

        $switch  = 'taxmod-stock-split-' . $lot . '-' . $place;
        $form    = $switch . '-form';
        $columns = intdiv($strip['poles'], $strip['rows']);
        $most    = (int) floor($quantity + 1e-9);
        // D-1596: the manufacturing module opens the same dialog by linking here with «zerlegen=<lot>-<place>».
        // «0-<place>» opens the first such lot at that place: the Bereitstellung knows the place, not the lot.
        $asked   = sanitize_text_field(wp_unslash((string) ($_GET['zerlegen'] ?? '')));
        $open    = ! $this->splitOpened && ($asked === $lot . '-' . $place || $asked === '0-' . $place) ? ' data-open="' . esc_attr($switch) . '"' : '';
        $this->splitOpened = $this->splitOpened || $open !== '';
        // Stefan 2026-12-01 «mach den dialog ruhig größer»: the strip spans the whole dialog, above the form rows, so 40 pins fit unscrolled.
        $how     = $strip['loss'] > 0
            /* translators: %d: pins lost per cut */
            ? sprintf(__('A click on a pin cuts there, the pin is lost (loss %d per cut). A click on a cut takes it back.', 'taxmod-stock'), $strip['loss'])
            : __('A click between two pins cuts there. A click on a cut takes it back.', 'taxmod-stock');
        $drawing = '<div class="taxmod-stock-split-head">' . esc_html__('Cuts', 'taxmod-stock') . ' <span class="description">' . esc_html($how) . '</span></div>'
            . '<div class="taxmod-stock-split" data-columns="' . esc_attr((string) $columns) . '" data-rows="' . esc_attr((string) $strip['rows'])
            // Earth-e2e 19.12. (Lagerort 67972): the drawing may stand outside its form in the page — its fields name the form, and the
            // script finds the form by its id.
            . '" data-loss="' . esc_attr((string) $strip['loss']) . '" data-min="2" data-form="' . esc_attr($form) . '"' . $open . '><div class="taxmod-stock-split-strip"></div><div class="taxmod-stock-split-labels"></div><input type="hidden" name="pattern" value="" form="' . esc_attr($form) . '"></div>';
        $rows    = [
            // Stefan 2026-12-01 «was bedeutet leiste so zerlegen ?»: the number of strips cut with this one pattern.
            // Stefan 2026-12-05 «habe 59 leisten anstatt eine zerstückelt»: one strip proposed, at most what the lot holds here.
            ['label' => __('Number of strips', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Number, 'strips', '1', ['min' => 1, 'max' => $most, 'step' => 1, 'required' => true, 'form' => $form]),
                /* translators: %s: strips at this place */
                'hint' => sprintf(__('This many strips are split with this cutting pattern. %s lie at this place.', 'taxmod-stock'), ListPage::number($quantity))],
            ['label' => __('Result', 'taxmod-stock'), 'control' => '<div class="taxmod-stock-split-result">—</div>'],
            ['label' => __('Additional loss (pins)', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Number, 'extra_loss', '0', ['min' => 0, 'step' => 1, 'form' => $form]),
                'hint' => __('In case something broke while breaking.', 'taxmod-stock')],
        ];
        $body = '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '"><input type="hidden" name="lot" value="' . esc_attr((string) $lot) . '">'
            . '<input type="hidden" name="place" value="' . esc_attr((string) $place) . '">'
            . (self::here() === '' ? '' : '<input type="hidden" name="return" value="' . esc_attr(rawurlencode(self::returnUrl(rawurlencode(self::here())))) . '">')
            // Stefan 2026-12-01 «wenn ich schneide … springt er in die material ansicht»: opened from elsewhere (the Bereitstellung), «Zerlegen» goes back there.
            . (($origin = self::returnUrl(rawurlencode(LogisticsShell::originUrl()))) === '' ? '' : '<input type="hidden" name="origin" value="' . esc_attr(rawurlencode($origin)) . '">')
            . $drawing . self::actForm($rows);
        self::splitAssets();

        return ' <form id="' . esc_attr($form) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            // ⚠️ *INFERRED: the modeller has no scissors icon; «image-crop» stands for cutting until it names one.*
            . ListPage::dialogAction($switch, __('Split', 'taxmod-stock'), $this->dialogTitle(__('Split', 'taxmod-stock'), $thing, $lot), $body, 'booking', 'zerlegen', __('Split now', 'taxmod-stock'), '', 'image-crop', true)
            . '</form>';
    }

    /** @var array<int, array{source: string, revision: int, content: array<int, float>}|null> Plan 1.2: per material its set or kit content, read once. */
    private array $kits = [];

    /**
     * Plan 1.2 «Vereinzeln» (provisional): a set or kit lot taken apart into its content at the same place — the dialog
     * names what comes out per set, the number of sets is asked.
     */
    private function separateDialog(int $thing, int $lot, int $place, float $quantity): string
    {
        if (! array_key_exists($thing, $this->kits)) {
            $this->kits[$thing] = $this->stock->kitOf($thing);
        }

        $kit = $this->kits[$thing];

        if ($kit === null || $kit['content'] === [] || $quantity < 1.0 || ! current_user_can(StockRights::BOOK)) {
            return '';
        }

        $things = $this->stock->things();
        $items  = '';

        foreach ($kit['content'] as $part => $count) {
            $items .= '<li>' . esc_html(ListPage::number($count) . ' × ' . $things->word($part)) . '</li>';
        }

        $switch = 'taxmod-stock-separate-' . $lot . '-' . $place;
        $rows   = [
            ['label' => __('Number of sets', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Number, 'sets', '1', ['min' => 1, 'max' => (int) floor($quantity + 1e-9), 'step' => 1, 'required' => true]),
                /* translators: %s: sets at this place */
                'hint' => sprintf(__('%s lie at this place.', 'taxmod-stock'), ListPage::number($quantity))],
            ['label' => __('Each set comes apart into', 'taxmod-stock'), 'control' => '<ul class="taxmod-stock-separate-parts">' . $items . '</ul>'],
        ];
        $body = '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '"><input type="hidden" name="lot" value="' . esc_attr((string) $lot) . '">'
            . '<input type="hidden" name="place" value="' . esc_attr((string) $place) . '">' . self::actForm($rows);

        return ' <form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction($switch, __('Separate', 'taxmod-stock'), $this->dialogTitle(__('Separate', 'taxmod-stock'), $thing, $lot), $body, 'booking', 'vereinzeln', __('Separate now', 'taxmod-stock'), '', 'screenoptions', true)
            . '</form>';
    }

    /**
     * Plan 2.0 B12 «Satz packen» (provisional): sets of this set or kit material packed from their parts at one place — the
     * dialog names the parts per set and asks how many sets and where; the parts must lie free there.
     *
     * @param array<int, float>  $wanted part → pieces per set
     * @param array<int, string> $names
     */
    private function packDialog(int $thing, array $wanted, array $names): string
    {
        if ($wanted === [] || ! current_user_can(StockRights::BOOK)) {
            return '';
        }

        $items = '';

        foreach ($wanted as $part => $count) {
            $items .= '<li>' . esc_html(ListPage::number($count) . ' × ' . (($names[$part] ?? '') !== '' ? $names[$part] : '#' . $part)) . '</li>';
        }

        $rows = [
            ['label' => __('Number of sets', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Number, 'sets', '1', ['min' => 1, 'step' => 1, 'required' => true])],
            ['label' => __('Place', 'taxmod-stock'), 'control' => $this->stock->placeChooser('location', 0, '', [], title: __('Where the parts lie and the sets go', 'taxmod-stock')),
                'hint' => __('The parts are taken from what lies free there, oldest lot first; the sets come in there as one new lot.', 'taxmod-stock')],
            ['label' => __('Each set takes', 'taxmod-stock'), 'control' => '<ul class="taxmod-stock-separate-parts">' . $items . '</ul>'],
        ];
        $body = '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">' . self::actForm($rows);

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-stock-pack-' . $thing, __('Pack sets', 'taxmod-stock'), $this->dialogTitle(__('Pack sets', 'taxmod-stock'), $thing, 0), $body, 'booking', 'satzpacken', __('Pack now', 'taxmod-stock'), '', 'screenoptions', true)
            . '</form>';
    }

    /** 2.0 item 36: rows for parts won in the «Demontage» dialog. */
    private const DISMANTLE_ROWS = 5;

    /**
     * 2.0 item 36 «Demontage» (provisional): a device lot taken apart at its place — how many devices, and what each part
     * won is with its number; left empty, an own board gives the parts list of its revision. Only where the model has the
     * kind «Demontage» (act 894660).
     */
    private function dismantleDialog(int $thing, int $lot, int $place, float $quantity): string
    {
        if ($quantity < 1.0 || ! current_user_can(StockRights::BOOK) || ! $this->stock->structureWithKinds()->hasValue('kind_dismantle')) {
            return '';
        }

        $form    = 'taxmod-stock-dismantle-form-' . $lot . '-' . $place;
        $switch  = 'taxmod-stock-dismantle-' . $lot . '-' . $place;
        $address = static fn (string $action): string => add_query_arg(['action' => $action, '_ajax_nonce' => wp_create_nonce($action)], admin_url('admin-post.php'));
        $rows    = [
            ['label' => __('Number of devices', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Number, 'pieces', '1', ['min' => 1, 'max' => (int) floor($quantity + 1e-9), 'step' => 1, 'required' => true]),
                /* translators: %s: pieces at this place */
                'hint' => sprintf(__('%s lie at this place.', 'taxmod-stock'), ListPage::number($quantity))],
        ];

        for ($i = 1; $i <= self::DISMANTLE_ROWS; $i++) {
            $rows[] = [
                /* translators: %d: the row */
                'label'   => sprintf(__('Part won %d', 'taxmod-stock'), $i),
                'control' => \Taxmod\WordPress\Admin\RecordPick::remote('part_thing_' . $i, null, '', [
                    'search' => __('Find material …', 'taxmod-stock'),
                    'tree'   => __('Choose in the tree', 'taxmod-stock'),
                    'clear'  => __('Reset', 'taxmod-stock'),
                ], false, '', $form, [], ['search' => $address(self::THING_SEARCH), 'branch' => $address(self::THING_BRANCH), 'title' => __('Choose the part won', 'taxmod-stock')])
                    . ' ' . ListPage::field(InputKind::Number, 'part_quantity_' . $i, '', ['min' => 0, 'step' => 'any', 'form' => $form, 'placeholder' => __('Pieces in all', 'taxmod-stock')]),
                'hint'    => $i === 1 ? __('Pieces won from all devices together. Left empty, an own board comes apart into the parts list of its revision.', 'taxmod-stock') : '',
            ];
        }

        $body = '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '"><input type="hidden" name="lot" value="' . esc_attr((string) $lot) . '">'
            . '<input type="hidden" name="place" value="' . esc_attr((string) $place) . '">' . self::actForm($rows);

        return ' <form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline" id="' . esc_attr($form) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction($switch, __('Dismantle', 'taxmod-stock'), $this->dialogTitle(__('Dismantle', 'taxmod-stock'), $thing, $lot), $body, 'booking', 'demontieren', __('Dismantle now', 'taxmod-stock'), '', 'hammer', true)
            . '</form>';
    }

    /** @return array<int, float> 2.0 item 36: the parts won as posted, thing → pieces */
    private static function wonParts(): array
    {
        $parts = [];

        for ($i = 1; $i <= self::DISMANTLE_ROWS; $i++) {
            $thing    = absint($_POST['part_thing_' . $i] ?? 0);
            $quantity = (float) (\Taxmod\Core\Renderer\DecimalText::typed(sanitize_text_field(wp_unslash((string) ($_POST['part_quantity_' . $i] ?? '')))) ?? 0);

            if ($thing > 0 && $quantity > 0.0) {
                $parts[$thing] = ($parts[$thing] ?? 0.0) + $quantity;
            }
        }

        return $parts;
    }

    /** D-1597: after «Zerlegen» one «Etikett drucken» per new lot (the label module prints through the Druckdienst); shown once. */
    private function splitLabels(): string
    {
        $key  = self::SPLIT_LOTS . get_current_user_id();
        $lots = get_transient($key);

        if (! is_array($lots) || $lots === []) {
            return '';
        }

        delete_transient($key);
        $buttons = array_filter($this->lotLabelButtons(array_map('intval', $lots)));

        if ($buttons === []) {
            return '';
        }

        $ledger = $this->stock->ledger();
        $names  = $this->stock->recordLabels(array_values(array_unique(array_map(static fn (int $lot): int => (int) ($ledger->thingOf($lot) ?? 0), array_keys($buttons)))));
        $items  = '';

        foreach ($buttons as $lot => $button) {
            $items .= '<li>' . esc_html(LabelKind::Lot->code($lot) . ' · ' . ($names[(int) ($ledger->thingOf($lot) ?? 0)] ?? '')) . ' ' . $button . '</li>';
        }

        return '<div class="taxmod-stock-split-labels-new"><h3>' . esc_html__('Labels for the new lots', 'taxmod-stock') . '</h3><ul>' . $items . '</ul></div>';
    }

    /**
     * D-1596: the pieces as posted («12,12»), each a whole number of columns.
     *
     * @return list<int>
     */
    private static function splitPattern(string $posted): array
    {
        return array_values(array_filter(array_map('intval', explode(',', $posted)), static fn (int $columns): bool => $columns > 0));
    }

    /** The drawing of «Zerlegen», once per page; each dialog's strip reads its columns, rows and loss from its own data. */
    private static function splitAssets(): void
    {
        if (wp_script_is('taxmod-stock-split')) {
            return;
        }

        $words = ['piece' => __('%d-pin', 'taxmod-stock'), 'rest' => __('Rest %d', 'taxmod-stock'), 'loss' => __('Loss: %d pins', 'taxmod-stock'), 'cut' => __('Remove cut', 'taxmod-stock'),
            'here' => __('Cut here', 'taxmod-stock'), 'none' => __('No cut yet.', 'taxmod-stock')];

        wp_register_style('taxmod-stock-split', false, [], (string) TAXMOD_STOCK_VERSION);
        wp_enqueue_style('taxmod-stock-split');
        wp_register_script('taxmod-stock-split', false, [], (string) TAXMOD_STOCK_VERSION, true);
        wp_enqueue_script('taxmod-stock-split');
        wp_add_inline_style('taxmod-stock-split', '.taxmod-dialog-panel:has(.taxmod-stock-split){width:min(1200px,calc(100vw - 2em));max-width:min(1200px,calc(100vw - 2em))}'
            . '.taxmod-stock-split-head{font-weight:600;margin-bottom:.25em}.taxmod-stock-split-head .description{font-weight:400;margin-left:.5em}'
            . '.taxmod-stock-split-strip,.taxmod-stock-split-labels{display:grid}.taxmod-stock-split{overflow-x:auto;padding:22px 2px 6px;margin-bottom:1em}'
            . '.taxmod-stock-split-pin{height:34px;min-width:14px;border-radius:2px;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:600;color:#fff;position:relative;overflow:visible;user-select:none;font-variant-numeric:tabular-nums}'
            . '.taxmod-stock-split-pin.p0{background:#2271b1}.taxmod-stock-split-pin.p1{background:#72aee6}.taxmod-stock-split-pin.rest{background:#00a32a}.taxmod-stock-split-pin.scrap,.taxmod-stock-split-pin.loss{background:repeating-linear-gradient(45deg,#d63638 0 3px,#f6c9ca 3px 6px)}'
            . '[data-cut],[data-merge]{cursor:pointer}.taxmod-stock-split-pin[data-cut]:hover{outline:2px solid #1d2327}.taxmod-stock-split-gap{position:relative;z-index:1}.taxmod-stock-split-gap[data-cut]::before,.taxmod-stock-split-gap.cut::before{content:"";position:absolute;top:0;bottom:0;left:-5px;right:-5px;cursor:pointer}.taxmod-stock-split-gap[data-cut]:hover{background:#2271b1}'
            . '.taxmod-stock-split-gap.cut{background:linear-gradient(#1d2327,#1d2327) center/2px 100% no-repeat}'
            . '[data-cut]:hover::after,.taxmod-stock-split-gap.cut::after{content:"\2702";position:absolute;left:50%;top:-20px;transform:translateX(-50%);font-size:14px;color:#1d2327;pointer-events:none}'
            . '.taxmod-stock-split-gap.lower::after,.taxmod-stock-split-pin.lower[data-cut]:hover::after{content:none}.taxmod-stock-split-labels div{text-align:center;font-size:12px;color:#646970}');
        wp_add_inline_script('taxmod-stock-split', '(function(){var w=' . wp_json_encode($words) . ';function f(t,n){return t.replace("%d",n);}'
            // Earth-e2e 19.12.: the form by the id the drawing names, its fields by name (also those that only name it); the result
            // in the dialog the drawing stands in.
            . 'function formOf(b){return document.getElementById(b.dataset.form)||b.closest("form");}function panelOf(b){return b.closest(".taxmod-dialog-panel")||formOf(b);}'
            . 'function field(form,name){var e=form&&form.elements?form.elements.namedItem(name):null;return e?e.value:"";}'
            . 'function plan(c,cuts,loss,min){var used=0,seg=[];cuts.forEach(function(p,i){seg.push({k:"p"+(i%2),n:p,i:i});used+=p;seg.push({k:"loss",n:loss,m:i});used+=loss;});var left=c-used;'
            . 'if(cuts.length&&left<=0&&left+loss===0){seg.pop();left=0;}if(left<0)return null;if(left>0)seg.push({k:left<min?"scrap":"rest",n:left});return {seg:seg,left:left};}'
            . 'function draw(box){var c=+box.dataset.columns,r=+box.dataset.rows,loss=+box.dataset.loss,min=+box.dataset.min,cuts=box._cuts||(box._cuts=[]),p=plan(c,cuts,loss,min);'
            . 'if(!p){cuts.pop();return draw(box);}var s=box.querySelector(".taxmod-stock-split-strip"),l=box.querySelector(".taxmod-stock-split-labels"),on=loss>0;s.innerHTML="";l.innerHTML="";'
            . 's.style.gridTemplateColumns=l.style.gridTemplateColumns=on?"repeat("+c+",minmax(14px,1fr))":"repeat("+(c-1)+",minmax(14px,1fr) 8px) minmax(14px,1fr)";s.style.gap=on?"2px":"0";s.style.rowGap="4px";l.style.gap=s.style.gap;'
            . 'for(var row=0;row<r;row++){var pin=1,col=1;p.seg.forEach(function(g){if(!g.n)return;var from=col;for(var i=0;i<g.n;i++){var d=document.createElement("div");d.className="taxmod-stock-split-pin "+g.k+(row?" lower":"");d.style.gridRow=row+1;d.style.gridColumn=col;d.textContent=pin+row*c;'
            . 'if(on&&g.k==="loss"){d.dataset.merge=g.m;d.title=w.cut;}if(on&&g.k!=="loss"){d.dataset.cut=1;d.dataset.at=i+1;if(g.i!==undefined)d.dataset.piece=g.i;d.title=w.here;}s.appendChild(d);col++;'
            . 'if(!on&&pin<c){var x=document.createElement("div");x.style.gridRow=row+1;x.style.gridColumn=col;x.className="taxmod-stock-split-gap"+(row?" lower":"");if(i===g.n-1){x.className+=" cut";x.title=w.cut;if(g.i!==undefined)x.dataset.merge=g.i;}else{x.dataset.cut=1;x.dataset.at=i+1;if(g.i!==undefined)x.dataset.piece=g.i;x.title=w.here;}s.appendChild(x);col++;}pin++;}'
            . 'if(!row){var t=document.createElement("div");t.style.gridColumn=from+" / "+(on?col:col-(pin<=c?1:0));t.textContent=g.k==="loss"?"":(g.k==="scrap"?"":(r>1?r+"×"+g.n:(g.k==="rest"?f(w.rest,g.n):f(w.piece,g.n))));l.appendChild(t);}});}'
            . 'box.querySelector("input[name=pattern]").value=cuts.join(",");var form=formOf(box),put=panelOf(box),n=+(field(form,"strips")||1),out={};cuts.forEach(function(k){out[k]=(out[k]||0)+1;});if(p.left>=min)out[p.left]=(out[p.left]||0)+1;'
            . 'var lost=(p.seg.filter(function(g){return g.k==="loss";}).length*loss+(p.left<min?p.left:0))*r*n+(+(field(form,"extra_loss")||0));var res=put&&put.querySelector(".taxmod-stock-split-result");if(!res)return;'
            . 'res.textContent=cuts.length?Object.keys(out).sort(function(a,b){return b-a;}).map(function(k){return (out[k]*n)+" × "+(r>1?r+"×"+k:f(w.piece,k));}).join(", ")+" · "+f(w.loss,lost):w.none;}'
            . 'document.addEventListener("click",function(e){var box=e.target.closest(".taxmod-stock-split");if(!box)return;var loss=+box.dataset.loss,cuts=box._cuts||(box._cuts=[]),m=e.target.closest("[data-merge]");'
            . 'if(m){var i=+m.dataset.merge;if(i+1<cuts.length)cuts.splice(i,2,cuts[i]+loss+cuts[i+1]);else cuts.splice(i,1);draw(box);return;}var d=e.target.closest("[data-cut]");if(!d)return;var at=+d.dataset.at,first=loss>0?at-1:at;if(first<1)return;'
            . 'if(d.dataset.piece!==undefined){var j=+d.dataset.piece,rest=cuts[j]-first-loss;if(rest>0)cuts.splice(j,1,first,rest);}else cuts.push(first);draw(box);});'
            . 'document.addEventListener("input",function(e){var t=e.target,id=t.form?t.form.id:"",box=id?document.querySelector(".taxmod-stock-split[data-form=\""+id+"\"]"):null;if(box)draw(box);});'
            . 'function all(r){(r||document).querySelectorAll(".taxmod-stock-split").forEach(function(b){if(!b.querySelector(".taxmod-stock-split-strip"))return;draw(b);if(b.dataset.open){var o=document.getElementById(b.dataset.open);if(o){o.checked=true;}delete b.dataset.open;}});}'
            // D-1408: a dialog the modeller swapped in after an act is drawn again.
            . 'document.addEventListener("taxmod:replaced",function(e){all(e.target&&e.target.querySelectorAll?e.target:document);});if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",function(){all();});else all();})();');
    }

    /**
     * «Ausbuchen» of one row as a dialog (his finding 2026-11-18 08:03: the link to the page «Verbrauch buchen» read as the
     * wrong dialog): the lot and its place are fixed, the rest is the consumption form. A material counted in pins
     * (D-1398) still goes to the page, which cuts whole pieces.
     */
    private function bookOutDialog(int $thing, int $lot, int $place, float $quantity): string
    {
        $page = add_query_arg(['page' => self::PAGE, 'tab' => 'verbrauch', 'thing' => $thing, 'lot' => $lot, 'place' => $place], admin_url('admin.php'));

        $this->prefetchRowFacts([$thing]);

        if ($quantity <= 0.0 || $this->rowFacts['pack'][$thing]) {
            return $this->bookOutButton($page);
        }

        $switch   = 'taxmod-stock-bookout-' . $lot . '-' . $place;
        $form     = $switch . '-form';
        // CD-7: the modeller's controls are drawn once per page; they stand inside the row's form, so they need no form id.
        $controls = $this->bookOutControls ??= $this->stock->consumptionControls();
        $unit     = $this->rowFacts['unit'][$thing];
        $rows     = [
            ['label' => __('Quantity', 'taxmod-stock'), 'control' => $this->consumptionQuantity($controls['quantity'], $unit),
                /* translators: %s: quantity at this place */
                'hint' => sprintf(__('%s lie at this place.', 'taxmod-stock'), ListPage::number($quantity))],
            // Lagerorte 0.64.199: with the lot chooser in every row's dialog the Platzbestand did not finish loading (17:07).
            $this->purposeRow($place, $switch),
        ];

        if ($controls['kind'] !== '') {
            $rows[] = ['label' => __('Kind', 'taxmod-stock'), 'control' => $controls['kind'], 'hint' => __('Required: what the goods leave the stock for.', 'taxmod-stock')];
        }

        $rows[] = ['label' => __('Reason (optional)', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Line, 'reason', '', ['list' => 'taxmod-stock-consumption-reasons', 'size' => 32])];
        $body   = '<input type="hidden" name="' . self::IN_DIALOG . '" value="1">'
            . '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '"><input type="hidden" name="lot" value="' . esc_attr((string) $lot) . '">'
            . '<input type="hidden" name="place" value="' . esc_attr((string) $place) . '">'
            . (self::here() === '' ? '' : '<input type="hidden" name="return" value="' . esc_attr(rawurlencode(self::returnUrl(rawurlencode(self::here())))) . '">')
            . self::actForm($rows) . self::consumptionReasonList();

        return '<form id="' . esc_attr($form) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction($switch, __('Book out', 'taxmod-stock'), $this->dialogTitle(__('Book out', 'taxmod-stock'), $thing, $lot), $body, 'booking', 'verbrauch', __('Book out', 'taxmod-stock'), '', self::icon('ICON_BOOK_OUT'))
            . '</form>';
    }

    /**
     * Earth r83: where a refused «Verbrauch buchen» opens again — its lot, the lot's material and the place, and where the
     * page itself was to return to.
     *
     * @return array<string, int|string>
     */
    private function consumptionAgain(int $thing): array
    {
        $lot    = is_array($_POST['lot'] ?? null) ? 0 : absint($_POST['lot'] ?? 0);
        $thing  = $thing > 0 ? $thing : ($lot > 0 ? (int) ($this->stock->ledger()->thingOf($lot) ?? 0) : 0);
        $return = self::returnUrl((string) ($_POST['return'] ?? ''));

        return array_filter(['thing' => $thing, 'lot' => $lot, 'place' => absint($_POST['place'] ?? 0), 'return' => $return === '' ? '' : rawurlencode($return)]);
    }

    /** The reasons offered for a consumption, once per page (the dialogs and the page share it). */
    private static function consumptionReasonList(): string
    {
        static $drawn = false;

        if ($drawn) {
            return '';
        }

        $drawn = true;

        return '<datalist id="taxmod-stock-consumption-reasons">' . implode('', array_map(static fn (string $r): string => '<option value="' . esc_attr($r) . '">', self::consumptionReasons())) . '</datalist>';
    }

    private function bookOutButton(string $url): string
    {
        // D-1377: the page it was pressed on travels along.
        $here = self::here();
        $url  = $here === '' ? $url : add_query_arg('return', rawurlencode($here), $url);

        return self::icon('ICON_BOOK_OUT') === ''
            ? ListPage::button(__('Book out', 'taxmod-stock'), $url)
            : ListPage::iconLink(self::icon('ICON_BOOK_OUT'), __('Book out', 'taxmod-stock'), $url);
    }

    /**
     * D-1233: a lot moved by Umbuchung and then given another «Lagerort» by hand counts twice at the new place.
     *
     * @param list<int> $lots
     */
    private function misplacedNotice(array $lots): string
    {
        return $lots === [] ? '' : '<div class="notice notice-error inline"><p>' . esc_html(sprintf(
            /* translators: %s: lot numbers */
            __('Lot %s: the storage place was changed directly after a transfer, so one place is negative and another counted twice. Please reset the lot\'s storage place and move it only by «Transfer».', 'taxmod-stock'),
            implode(', ', array_map(static fn (int $lot): string => '#' . $lot, $lots))
        )) . '</p></div>';
    }

    /** D-1596: the material's Bestand with «Zerlegen» of this lot at this place opened — for the manufacturing module; lot 0 is the first there. */
    public static function splitUrl(int $thing, int $lot, int $place): string
    {
        // Stefan 2026-12-01: the page that links here is where «Zerlegen» returns to (D-1179 origin).
        return LogisticsShell::withOrigin(add_query_arg('zerlegen', $lot . '-' . $place, self::thingUrl($thing, 'bestand')), __('Manufacturing order', 'taxmod-stock')) . ($lot > 0 ? '#taxmod-stock-lot-' . $lot : '');
    }

    /** A lot's own line in its material's Bestand. */
    public static function lotUrl(int $thing, int $lot): string
    {
        return self::thingUrl($thing, 'bestand') . '#taxmod-stock-lot-' . $lot;
    }

    /**
     * Concept R3: a lot purchase («noch nicht näher bestimmt») told apart. The first row rewrites the purchase, every
     * further row becomes a purchase of the same order; nothing is in stock until the receipt books them.
     */
    private function splitForm(int $order, int $purchase, string $back): string
    {
        $labels = $this->stock->labels('purchase');
        $about  = $this->purchaseAbout([$purchase]);
        // Stefan 22.12.: «Abbrechen» goes to the goods receipt, never to the old «Wareneingang» tab of the Lager, which only links there.
        $cancel = InboundPage::url(['order' => $order]);
        $html   = $this->formStart('aufteilen')
            . '<input type="hidden" name="order" value="' . esc_attr((string) $order) . '"><input type="hidden" name="purchase" value="' . esc_attr((string) $purchase) . '">'
            . ($back === InboundPage::BACK ? '<input type="hidden" name="back" value="' . esc_attr($back) . '">' : '')
            // D-1308: the acts in the toolbar above the form.
            // Nacht-Review 12.12. (lager-stockpage Nr. 7, D-1683): a page's bar holds no filled button.
            . Bar::buttons([[ListPage::button(__('Split up', 'taxmod-stock'), '', false, 'submit', __('Split up', 'taxmod-stock'))], [ListPage::button(__('Cancel', 'taxmod-stock'), $cancel)]])
            . Screen::title(sprintf(
                /* translators: %s: the lot purchase */
                __('Split bundle: %s', 'taxmod-stock'),
                $labels[$purchase] ?? '#' . $purchase
            ))
            . (($about[$purchase] ?? '') === '' ? '' : '<p class="description">' . esc_html($about[$purchase]) . '</p>')
            . '<p>' . esc_html__('One row per part: find a material or create it new in a material group, quantity, optionally price per piece. The first row takes over the bundle order item (without prices the whole price stays there), each further one becomes its own order item of the order. Putting away only happens with goods in.', 'taxmod-stock') . '</p>';
        $rows = [];

        for ($i = 0; $i < self::ROWS; $i++) {
            $rows[] = [
                $this->thingField('rows[' . $i . '][thing]', null),
                $this->stock->groupChooser('rows[' . $i . '][group]', 0, '', '', true),
                ListPage::field(InputKind::Line, 'rows[' . $i . '][name]'),
                ListPage::field(InputKind::Number, 'rows[' . $i . '][quantity]', '', ['min' => 1]),
                ListPage::field(InputKind::Decimal, 'rows[' . $i . '][price]', '', ['size' => 6]),
            ];
        }

        // D-1665: the rows through the shared grid, as in «Als Set einlagern».
        return $html . \Taxmod\WordPress\Admin\Table::plain([[__('Material', 'taxmod-stock')], [__('or new: group', 'taxmod-stock')], [__('Designation', 'taxmod-stock')], [__('Count', 'taxmod-stock')], [__('Price per piece', 'taxmod-stock')]], $rows) . '</form>';
    }

    /** @return list<SplitRow> the filled rows; a row without a material and without a name is no row */
    private function splitRows(): array
    {
        $rows = [];

        foreach ((array) ($_POST['rows'] ?? []) as $index => $row) {
            $row   = is_array($row) ? wp_unslash($row) : [];
            $thing = absint($row['thing'] ?? 0) ?: null;
            $name  = sanitize_text_field((string) ($row['name'] ?? ''));
            $group = absint($row['group'] ?? 0);

            if ($thing === null && $name === '') {
                continue;
            }

            if ($name === '' && $thing !== null) {
                $name = $this->stock->recordLabels([$thing])[$thing] ?? '#' . $thing;
            }

            $rows[] = new SplitRow(
                $thing,
                // Stefan 20.12.: a set row's «Neues Material» asks the manufacturer as the receipt's does (D-1255); the split asks none.
                $thing === null ? new NewThing($group, $name, null, $this->stock->manufacturerTyped((array) wp_unslash($_POST[self::SET_FIELDS . absint($index)] ?? []), $group)) : null,
                $name,
                sanitize_text_field((string) ($row['quantity'] ?? '')) ?: '1',
                sanitize_text_field((string) ($row['price'] ?? '')) ?: null
            );
        }

        return $rows;
    }

    /**
     * The orders a bulk act of the receipt names: the one order of its page, or on «Angekommen» the orders of the ticked purchases.
     *
     * @return list<int>
     */
    private function ordersOfTicked(bool $multi): array
    {
        if (! $multi) {
            return array_filter([absint($_POST['order'] ?? 0)]) ?: throw StockError::nothingToBook();
        }

        $orderOf = array_map('absint', (array) ($_POST['order_of'] ?? []));
        $orders  = array_map(static fn (int $purchase): int => $orderOf[$purchase] ?? 0, array_map('absint', (array) ($_POST['purchases'] ?? [])));

        return array_values(array_unique(array_filter($orders))) ?: throw StockError::nothingToBook();
    }

    /** D-1681: the row's way into the set form — a square of the row's size, the word as tooltip (D-1451). */
    private function setLink(int $order, int $purchase, string $back): string
    {
        return ListPage::iconLink('screenoptions', __('Put away as set', 'taxmod-stock'), self::setUrl($order, $purchase, $back)) . ' ';
    }

    /** D-1681: the set form of a purchase. */
    private static function setUrl(int $order, int $purchase, string $back): string
    {
        return add_query_arg(array_filter(['page' => self::PAGE, 'tab' => 'wareneingang', 'order' => $order, 'set' => $purchase, 'back' => $back]), admin_url('admin.php'));
    }

    /**
     * D-1681 (D-1381): a purchase received as a set — the set material (the purchase's «Modell», another, or a new one in a
     * group), its place, and per row a material (or a new one) with its quantity. The rows come from the set material's
     * «Set-Inhalt», or from the set just taken back with «Set ändern». Every piece is worth the total over all pieces.
     */
    private function setForm(int $order, int $purchase, string $back): string
    {
        $s       = $this->stock->structure();
        $labels  = $this->stock->labels('purchase');
        $model   = (int) ($this->stock->table('purchase')->first($purchase, $s->field('purchase_model')) ?? 0);
        $count   = max(1.0, (float) ($this->stock->table('purchase')->first($purchase, $s->field('purchase_quantity')) ?? 1));
        $total   = $this->stock->purchaseTotal($purchase);
        $draft   = self::setDraft($purchase);
        // A kept form without a chosen set material keeps the purchase's «Modell» — unless a new one was typed there.
        $head    = $draft === null ? $model : ($draft['head'] > 0 ? $draft['head'] : ($draft['head_new']['name'] === '' ? $model : 0));
        $wanted  = $head > 0 ? $this->stock->setContentOf($head) : [];
        // Stefan 22.12. (55 sets booked for one): the purchase often counts pieces; with a set content that divides them, the sets
        // are pieces ÷ pieces per set, else the purchase's count — said and changeable in the form, and booked as said.
        $perSet  = array_sum($wanted);
        // Beta 1.0.1 (S08, Stefan 22.12. the same): without a set content the purchase's 55 pieces were proposed as 55 sets. Without
        // one it is 1 set, the pieces typed make the rest; with one, pieces ÷ pieces per set where they divide, the purchase's count
        // where it is below one set's pieces (it counts the sets, «1 St» = 1 set), else 1.
        // Design-Nachtcheck 23.12. (G21, D-1501): the number field holds a plain number (a German «1.000» would read as 1 there),
        // and what it holds is read by the shared reader — empty or not a number is 1 set.
        $sets    = $draft !== null && $draft['sets'] !== '' ? $draft['sets'] : QuantityParts::text(self::proposedSets($count, $perSet));
        $setsNum = self::setsTyped($sets);
        // A kept form comes back row by row as it was left; else the set material's «Set-Inhalt» times the sets bought.
        $prefill = $draft !== null
            ? $draft['rows']
            : array_map(static fn (int $thing, float $quantity): array => ['thing' => $thing, 'quantity' => ListPage::number($quantity * $setsNum), 'name' => '', 'group' => 0], array_keys($wanted), array_values($wanted));
        $names   = $this->stock->recordLabels(array_values(array_filter([$head, ...array_column($prefill, 'thing')])));
        // Stefan 22.12.: «Abbrechen» goes to the goods receipt, never to the old «Wareneingang» tab of the Lager, which only links there.
        $cancel  = InboundPage::url(['order' => $order]);
        $html    = $this->formStart('seteinlagern')
            . '<input type="hidden" name="order" value="' . esc_attr((string) $order) . '"><input type="hidden" name="purchase" value="' . esc_attr((string) $purchase) . '">'
            . ($back === '' ? '' : '<input type="hidden" name="back" value="' . esc_attr($back) . '">');
        // Nacht-Review 12.12. (lager-stockpage Nr. 7, D-1683): a page's bar holds no filled button.
        // Stefan 22.12.: «Speichern» keeps the form without booking; «Zeile hinzufügen» gives one row more, however many kinds the set has.
        $bar     = Bar::buttons([
            [ListPage::button(__('Put away set', 'taxmod-stock'), '', false, 'booking', 'seteinlagern'), \Taxmod\Core\Renderer\ControlMarkup::button(\Taxmod\Core\Renderer\Control::saving('booking', 'setentwurf', __('Save', 'taxmod-stock'), __('Save', 'taxmod-stock')))],
            // Stefan 02.01.2027: «+» is only «create»; a further row is «Zeile einfügen».
            [ListPage::button(__('Add row', 'taxmod-stock'), '', false, 'booking', 'setzeile', '', [], 'table-row-after')],
            [ListPage::button(__('Cancel', 'taxmod-stock'), $cancel)],
        ]);
        // Stage 1.1 P1: a kept form says since when it is kept, and can be discarded.
        $kept    = $draft === null ? '' : '<div class="notice notice-info inline"><p>' . esc_html($draft['saved'] > 0
                ? sprintf(/* translators: %s: date and time the set form was saved */ __('Saved set form from %s — nothing is put away yet.', 'taxmod-stock'), wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $draft['saved']))
                : __('Saved set form — nothing is put away yet.', 'taxmod-stock'))
            . ' ' . ListPage::button(__('Discard saved form', 'taxmod-stock'), '', false, 'booking', 'setentwurfweg', '', [], 'undo') . '</p></div>';
        $intro   = '<p>' . esc_html(sprintf(
            /* translators: 1: the purchase's count, 2: the purchase's total price */
            __('Order item: %1$s, together %2$s. The head lot holds the number of sets, value 0; each row becomes a sub-lot «from set», each piece with total price ÷ number of pieces.', 'taxmod-stock'),
            ListPage::number($count),
            ListPage::money($total)
        )) . '</p>';
        // Stefan 22.12.: the place the receipt row proposes (its saved place, the material's own, its group's) — not always the
        // goods-in place, which put an Amazon set at «ALI-IMP · AliExpress Import».
        $place   = $draft !== null && $draft['location'] > 0 ? $draft['location']
            : ((int) ($this->stock->receiptLocations([$purchase => ['model' => $model > 0 ? $model : null, 'lock' => null]])[$purchase] ?? 0) ?: $this->stock->receiptInbound());
        $fields  = self::actForm([
            // Stefan 19.12. «suchen von material oder anlegen wie in we maske»: the receipt's material field — search · tree · «+» · view.
            ['label' => __('Set material', 'taxmod-stock'), 'control' => $this->setThing('head', $head > 0 ? $head : null, $names, 'head', $draft['head_new'] ?? ['name' => '', 'group' => 0])],
            // Stefan 19.12. «kraut und rüben»: the place as in the receipt row, its tree in the one dialog instead of standing in the form.
            ['label' => __('Storage place', 'taxmod-stock'), 'control' => $this->stock->placeChooser('location', $place, '', [], [], false, true)],
            ['label' => __('Number of sets', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Number, 'sets', $sets, ['min' => 1])],
            ['label' => __('Set content (target)', 'taxmod-stock'), 'control' => '<label>' . ListPage::field(InputKind::Tick, 'write_wanted', '1', ['checked' => $draft !== null ? $draft['write_wanted'] : $wanted === []]) . ' '
                . esc_html__('Save rows per set as target content of the set material', 'taxmod-stock') . '</label>'],
        ]);
        $rows    = [];
        // Without a kept form: the target rows and room for three more; a kept form has exactly the rows it was left with.
        $many    = $draft !== null ? max(1, count($prefill)) : max(self::ROWS, count($prefill) + 3);

        for ($i = 0; $i < $many; $i++) {
            $row    = $prefill[$i] ?? null;
            $rows[] = [
                $this->setThing('rows[' . $i . '][thing]', $row === null || $row['thing'] <= 0 ? null : $row['thing'], $names, (string) $i, ['name' => $row['name'] ?? '', 'group' => $row['group'] ?? 0]),
                ListPage::field(InputKind::Number, 'rows[' . $i . '][quantity]', $row === null ? '' : $row['quantity'], ['min' => 1]),
                '<span class="taxmod-stock-set-each">—</span>',
                '<span class="taxmod-stock-row-actions taxmod-row-actions">' . ListPage::iconButton('minus', __('Remove row', 'taxmod-stock'), name: 'booking', value: 'setzeileweg-' . $i) . '</span>',
            ];
        }

        // D-1665: the rows through the shared grid; the wrapper carries the total the price per piece is divided from and, Stefan
        // 22.12., the pieces the set material's «Set-Inhalt» wants for the sets bought, so a sum that differs is named.
        $content = '<div id="taxmod-stock-set-rows" class="taxmod-stock-set-rows" data-total="' . esc_attr((string) $total) . '"'
            . ' data-per-set="' . esc_attr((string) $perSet) . '"'
            // Beta 1.0.1 (S08): the pieces the purchase counts, named when the rows differ — unless it counts the sets.
            . ' data-bought="' . esc_attr((string) $count) . '"'
            . ' data-bought-differs="' . esc_attr__('%1$s pieces — the order item counts %2$s pieces; check the number of sets and the rows before putting away', 'taxmod-stock') . '"'
            . ' data-pieces="' . esc_attr__('%s pieces', 'taxmod-stock') . '"'
            . ' data-differs="' . esc_attr__('%1$s pieces — the set content wants %2$s', 'taxmod-stock') . '">'
            . \Taxmod\WordPress\Admin\Table::plain([[__('Material', 'taxmod-stock')], [__('Quantity', 'taxmod-stock')], [__('€ per piece', 'taxmod-stock')], [__('Actions', 'taxmod-stock')]], $rows)
            . '<p class="taxmod-stock-set-pieces"></p></div>';

        self::setAssets();

        return $html . \Taxmod\WordPress\Admin\Screen::block(
            sprintf(/* translators: %s: the purchase */ __('Put away as set: %s', 'taxmod-stock'), $labels[$purchase] ?? '#' . $purchase),
            '',
            $bar,
            $kept . $intro . $fields . $content,
            []
        ) . '</form>';
    }

    /** Design-Nachtcheck 23.12. (G21, D-1501): the number of sets as typed, read by the shared reader; empty or not positive is 1. */
    public static function setsTyped(string $typed): float
    {
        $number = (float) (DecimalText::typed($typed) ?? 0);

        return $number > 0.0 ? $number : 1.0;
    }

    /**
     * Beta 1.0.1 (S08): the sets the form proposes for a purchase counting `$count`, a set holding `$perSet` pieces (0: no set
     * content yet) — 1 without a content, pieces ÷ pieces per set where they divide, the count where it is below one set's pieces
     * (the purchase counts the sets), else 1. The form says it and the number stays changeable.
     */
    public static function proposedSets(float $count, float $perSet): float
    {
        return match (true) {
            $perSet <= 0.0                                         => 1.0,
            $count >= $perSet && abs(fmod($count, $perSet)) < 1e-9 => $count / $perSet,
            $count < $perSet                                       => max(1.0, $count),
            default                                                => 1.0,
        };
    }

    /**
     * The kept set form of a purchase, or null.
     *
     * @return array{head: int, head_new: array{name: string, group: int}, location: int, write_wanted: bool, sets: string, saved: int, rows: list<array{thing: int, quantity: string, name: string, group: int}>}|null
     */
    private static function setDraft(int $purchase): ?array
    {
        $kept = $purchase > 0 ? get_transient(self::SET_DRAFT . $purchase) : false;

        // Stage 2.0 item B1 (provisional): the rows live in the model as the purchase's «Unterpositionen»; the transient keeps the
        // rest of the form. Without it (another browser, expired) the rows come from the model alone.
        if (! is_array($kept) || ! is_array($kept['rows'] ?? null)) {
            try {
                $lines = (new StockService())->subLinesOf($purchase);
            } catch (StockError) {
                $lines = [];
            }

            if ($lines === []) {
                return null;
            }

            $kept = ['write_wanted' => true, 'rows' => array_map(static fn (array $line): array => ['thing' => $line['thing'], 'quantity' => $line['quantity'] > 0.0 ? ListPage::number($line['quantity']) : ''], $lines)];
        }

        return [
            'head'         => (int) ($kept['head'] ?? 0),
            'head_new'     => ['name' => (string) ($kept['head_new']['name'] ?? ''), 'group' => (int) ($kept['head_new']['group'] ?? 0)],
            'location'     => (int) ($kept['location'] ?? 0),
            'write_wanted' => (bool) ($kept['write_wanted'] ?? false),
            'sets'         => (string) ($kept['sets'] ?? ''),
            'saved'        => (int) ($kept['saved'] ?? 0),
            'rows'         => array_values(array_map(static fn (mixed $row): array => [
                'thing'    => (int) ($row['thing'] ?? 0),
                'quantity' => (string) ($row['quantity'] ?? ''),
                'name'     => (string) ($row['name'] ?? ''),
                'group'    => (int) ($row['group'] ?? 0),
            ], array_filter((array) $kept['rows'], 'is_array'))),
        ];
    }

    /** Stefan 22.12.: the posted set form kept for its purchase — with one row more, or without the row removed. */
    private function keepSetDraft(int $purchase, bool $more, ?int $drop): void
    {
        if ($purchase <= 0) {
            throw StockError::nothingToBook();
        }

        $rows = [];

        foreach ((array) ($_POST['rows'] ?? []) as $index => $row) {
            $row = is_array($row) ? wp_unslash($row) : [];

            if ($drop !== null && (int) $index === $drop) {
                continue;
            }

            $rows[] = [
                'thing'    => absint($row['thing'] ?? 0),
                'quantity' => sanitize_text_field((string) ($row['quantity'] ?? '')),
                'name'     => sanitize_text_field((string) ($row['name'] ?? '')),
                'group'    => absint($row['group'] ?? 0),
            ];
        }

        if ($more) {
            $rows[] = ['thing' => 0, 'quantity' => '', 'name' => '', 'group' => 0];
        }

        // Stage 2.0 item B1: the rows with a material as the purchase's «Unterpositionen» — refused, the form is kept all the same
        // and the page says why (Zwischenlauf 5: a silent refusal left 0 sub-lines).
        try {
            if ($this->stock->keepsSubLines()) {
                $this->stock->setSubLines($purchase, array_map(static fn (array $row): array => ['thing' => $row['thing'], 'quantity' => (float) (DecimalText::typed($row['quantity']) ?? 0)], $rows));
            }
        } catch (StockError $refused) {
            $this->subLinesRefused = $refused->getMessage();
        }

        set_transient(self::SET_DRAFT . $purchase, [
            'head'         => absint($_POST['head'] ?? 0),
            'head_new'     => ['name' => sanitize_text_field(wp_unslash((string) ($_POST['head_name'] ?? ''))), 'group' => absint($_POST['head_group'] ?? 0)],
            'location'     => absint($_POST['location'] ?? 0),
            'write_wanted' => ($_POST['write_wanted'] ?? '') === '1',
            'sets'         => sanitize_text_field(wp_unslash((string) ($_POST['sets'] ?? ''))),
            'saved'        => time(),
            'rows'         => $rows,
        ], self::SET_DRAFT_DAYS * DAY_IN_SECONDS);
    }

    /**
     * Stefan 19.12. «neues set material anlegen sollte wie in we maske sein», 20.12. on the tablet «nur einen Button … oder den
     * Plus-Button, der gleich … die Maske zum Material erstellen bietet»: a material field of the set form as in the receipt row —
     * search and tree only find, the one «+» square beside them opens «Neues Material» (group, designation, manufacturer); the
     * material is made when the set is put away (D-1072, as in the count).
     *
     * @param array<int, string> $names
     */
    private function setThing(string $name, ?int $value, array $names, string $key, array $typed = ['name' => '', 'group' => 0]): string
    {
        $word  = $value === null ? '' : ($names[$value] ?? '#' . $value);
        $group = $key === 'head' ? 'head_group' : 'rows[' . $key . '][group]';
        $line  = $key === 'head' ? 'head_name' : 'rows[' . $key . '][name]';

        $switch = 'taxmod-stock-set-new-' . $key;

        return $this->referenceField(
            $this->recordPicker($name, $value, $word, null, '', true, true, ['mask' => $switch, 'mask-name' => $line]),
            $this->newThingFields($switch, $group, $line, self::SET_FIELDS . $key, __('Created with «Put away set».', 'taxmod-stock'), (int) $typed['group'], (string) $typed['name']),
            '',
            $name
        );
    }

    /**
     * Zwischenlauf 4: the posted part number or link — a link only when it starts with http(s)://, so a bare number
     * («C145837») stays a number (esc_url_raw made it «http://C145837»).
     */
    private static function postedPart(): string
    {
        $raw = trim(sanitize_text_field(wp_unslash((string) ($_POST['part'] ?? ''))));

        return preg_match('~^https?://~i', $raw) === 1 ? esc_url_raw($raw) : $raw;
    }

    /**
     * Stage 2.0 items 75/77: the material from a part number; what the shop could not give is kept for the notice.
     *
     * @param array<int, mixed> $values raw values for the new material (manufacturer, name parts)
     */
    private function materialFromPart(string $name, int $group, string $part, array $values = [], int $shop = 0): int
    {
        $made = $this->stock->createThingFromPart($name, $group, $part, $values, $shop);

        $this->partNote = match (true) {
            // Prüftor 01.01.: only what was really asked for — no alternative designation where the group has no such field.
            ($made['refused'] ?? '') !== '' && ! empty($made['aliased']) => sprintf(__('Alternative designation and source of supply were not written: %s', 'taxmod-stock'), $made['refused']),
            ($made['refused'] ?? '') !== '' => sprintf(__('Source of supply was not written: %s', 'taxmod-stock'), $made['refused']),
            $made['number'] !== '' && $made['offer'] === null => sprintf(__('No shop answered for %s: the number stands as the source number alone.', 'taxmod-stock'), $made['number']),
            $made['number'] === '' => __('No part number found in what was typed: the material was made as typed.', 'taxmod-stock'),
            ($made['unplaced'] ?? '') !== '' => sprintf(__('The group has no field «Alternative designations»: the maker number %s is not kept at the material.', 'taxmod-stock'), $made['unplaced']),
            default => '',
        };
        // Prüftor 01.01.2027 (CD-10): a refused shop price is said too.
        $this->partNote = trim($this->partNote . (($made['unpriced'] ?? '') !== '' ? ' ' . sprintf(__('The shop\'s price was not written: %s', 'taxmod-stock'), $made['unpriced']) : ''));
        // Prüftor r125: a rate not of today is named with its day.
        $this->partNote = trim($this->partNote . (($made['rate_day'] ?? '') !== '' ? ' ' . sprintf(/* translators: %s: date */ __('The shop\'s price was converted at the rate of %s.', 'taxmod-stock'),
            wp_date(get_option('date_format') ?: 'd.m.Y', (int) strtotime((string) $made['rate_day'] . ' 12:00'))) : ''));

        return $made['thing'];
    }

    /** The prefix of the manufacturer fields of a set form's «Neues Material» (D-1255), one per row and «head». */
    private const SET_FIELDS = 'setfields_';

    /** D-1681: the price per piece shown as the quantities are typed — the same division the booking makes (total ÷ all pieces). */
    private static function setAssets(): void
    {
        if (wp_script_is('taxmod-stock-set')) {
            return;
        }

        wp_register_script('taxmod-stock-set', false, [], (string) TAXMOD_STOCK_VERSION, true);
        wp_enqueue_script('taxmod-stock-set');
        // Stefan 22.12.: the sum of pieces against what the set content wants for the sets bought, named when it differs.
        wp_add_inline_script('taxmod-stock-set', '(function(){var t=document.querySelector(".taxmod-stock-set-rows");if(!t){return;}'
            . 'var total=parseFloat(t.dataset.total)||0,per=parseFloat(t.dataset.perSet)||0,form=t.closest("form"),sets=form?form.querySelector("input[name=\\"sets\\"]"):null;function n(v){return parseFloat(String(v).replace(/[\s  ]/g,"").replace(",","."))||0;}'
            . 'function w(v){return v.toLocaleString("de-DE",{maximumFractionDigits:3});}'
            . 'function f(){var q=[].slice.call(t.querySelectorAll("input[name$=\\"[quantity]\\"]"));var sum=q.reduce(function(a,i){return a+n(i.value);},0);'
            . 'var each=sum>0?(total/sum).toLocaleString("de-DE",{minimumFractionDigits:2,maximumFractionDigits:4}):"—";'
            . 'q.forEach(function(i){i.closest("tr").querySelector(".taxmod-stock-set-each").textContent=n(i.value)>0?each:"—";});'
            . 'var p=t.querySelector(".taxmod-stock-set-pieces"),k=sets?n(sets.value)||1:1,wanted=per*k,bought=n(t.dataset.bought),off=wanted>0&&Math.abs(sum-wanted)>1e-9;'
            // Beta 1.0.1 (S08): a purchase counting pieces (not the sets) wants that many pieces in the rows.
            . 'var away=!off&&sum>0&&bought>0&&Math.abs(bought-k)>1e-9&&Math.abs(sum-bought)>1e-9;off=off||away;'
            . 'p.textContent=away?t.dataset.boughtDiffers.replace("%1$s",w(sum)).replace("%2$s",w(bought)):(off?t.dataset.differs.replace("%1$s",w(sum)).replace("%2$s",w(wanted)):(sum>0?t.dataset.pieces.replace("%s",w(sum)):""));'
            . 'p.classList.toggle("taxmod-stock-set-differs",off);}(form||t).addEventListener("input",f);f();})();');
    }

    /** D-1681: the set form posted — the head and its rows as one receipt choice. */
    private function bookSet(int $order, int $purchase, string $today): array
    {
        $head  = absint($_POST['head'] ?? 0);
        $name  = sanitize_text_field(wp_unslash((string) ($_POST['head_name'] ?? '')));
        $group = absint($_POST['head_group'] ?? 0);
        $model = (int) ($this->stock->table('purchase')->first($purchase, $this->stock->structure()->field('purchase_model')) ?? 0);
        $place = absint($_POST['location'] ?? 0);
        $set   = new SetReceipt($this->splitRows(), ($_POST['write_wanted'] ?? '') === '1');
        $sets  = sanitize_text_field(wp_unslash((string) ($_POST['sets'] ?? '')));
        // Stefan 22.12.: the sets the form names, not the purchase's count of pieces.
        $set   = $sets === '' ? $set : $set->sets($sets);

        // Stefan 20.12.: a new set material comes from the field's «Neues Material», made as the set is put away.
        $choice = match (true) {
            $head === 0 && $name !== '' => ReceiptChoice::create(new NewThing($group, $name, null, $this->stock->manufacturerTyped((array) wp_unslash($_POST[self::SET_FIELDS . 'head'] ?? []), $group))),
            $head > 0 && $head !== $model => ReceiptChoice::existing($head),
            default                     => ReceiptChoice::keep(),
        };

        $result = $this->stock->bookReceipt($order, [$purchase => $choice->at($place > 0 ? $place : null)->asSet($set)], $today, $this->title(__('Goods in', 'taxmod-stock'), $today));
        delete_transient(self::SET_DRAFT . $purchase);

        return $result;
    }

    /** D-1681: «Set ändern» — the set back under «Angekommen», its rows kept for the set form that opens next. */
    private function reopenSet(int $head): array
    {
        $reopened = $this->stock->reopenSet($head);
        set_transient(self::SET_DRAFT . (int) $reopened['purchase'], [
            'head'         => 0,
            'location'     => 0,
            'write_wanted' => true,
            'saved'        => time(),
            'rows'         => array_map(static fn (array $row): array => ['thing' => (int) $row['thing'], 'quantity' => ListPage::number((float) $row['quantity']), 'name' => '', 'group' => 0], (array) $reopened['rows']),
        ], self::SET_DRAFT_DAYS * DAY_IN_SECONDS);

        return $reopened;
    }

    /** D-1681: on a set lot, «Set ändern» — refused by the service once anything of it was used. */
    private function setChangeForm(int $thing, int $head): string
    {
        return $this->formStart('setaendern') . '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">'
            . '<p>' . ListPage::button(__('Change set', 'taxmod-stock'), '', false, 'booking', 'setaendern-' . $head)
            . ' <span class="description">' . esc_html__('Takes the set with all sub-lots back into goods in, as long as nothing of it is booked out; change the content there and put away again.', 'taxmod-stock') . '</span></p></form>';
    }

    /**
     * His answer 2026-11-09 (Ja to the simpler form): per row the material in the tree chooser with search, quantity, value
     * and note; a new material through «+ Neues Material» in the row, created when the count is booked. The value is per
     * piece or, his word, «als Gesamtwert … Es wird dann umgerechnet».
     */
    /**
     * Stage 1.2 «Inventurseite»: choose a place, see what lies there per lot (Soll), type what is counted (Ist). An empty Ist
     * leaves the lot as it is; the differences are one correction Vorgang ({@see StockService::bookPlaceCount()}).
     */
    private function placeCountForm(int $place): string
    {
        $pick = '<form method="get" action="' . esc_url(admin_url('admin.php')) . '">'
            . '<input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '"><input type="hidden" name="tab" value="inventur">'
            . Bar::buttons([[$this->stock->placeChooser('platz', $place, '', [], [], true), ListPage::button(__('Count this place', 'taxmod-stock'), '', false, 'submit')]])
            . '</form>';

        if ($place <= 0) {
            return \Taxmod\WordPress\Admin\Screen::title(__('Count a place', 'taxmod-stock')) . $pick . $this->placesDueList();
        }

        $rows = '';

        foreach ($this->stock->placeCountSheet($place) as $row) {
            $rows .= '<tr><th scope="row" class="check-column"></th><td>' . \Taxmod\WordPress\Admin\Link::to(self::thingUrl($row['thing'], 'bestand'), $row['name']) . '</td>'
                . '<td class="' . esc_attr(GridMarkup::NUMBER) . '">' . esc_html(ListPage::number($row['quantity'])) . '</td>'
                . '<td>' . ListPage::field(InputKind::Number, 'counted[' . $row['lot'] . ']', '', ['min' => 0, 'step' => 'any']) . '</td><td></td></tr>';
        }

        $table = $rows === ''
            ? '<p>' . esc_html__('Nothing lies at this place.', 'taxmod-stock') . '</p>'
            : \Taxmod\WordPress\Admin\Table::list([[__('Stock lot', 'taxmod-stock'), ''], [__('Expected', 'taxmod-stock'), '7em'], [__('Counted', 'taxmod-stock'), '9em']], $rows);
        $form  = $rows === '' ? '' : $this->formStart('platzinventur') . '<input type="hidden" name="place" value="' . esc_attr((string) $place) . '">'
            . Bar::buttons([[ListPage::button(__('Book the differences', 'taxmod-stock'), '', false, 'submit')]])
            . '<p>' . esc_html__('Empty: the lot stays as it is. A different number books the difference as a correction.', 'taxmod-stock') . '</p>' . $table . '</form>';

        return \Taxmod\WordPress\Admin\Screen::title(__('Count a place', 'taxmod-stock')) . $pick . ($form === '' ? $table : $form);
    }

    /**
     * N5 (2.0, Idealbild): rolling stocktaking — the places due, never counted first; each opens its count sheet. Nothing while
     * the model lacks «Zuletzt gezählt».
     */
    private function placesDueList(): string
    {
        $due     = $this->stock->placesDue(current_time('Y-m-d'));
        $emptied = $this->stock->placesEmptied();

        if ($due === [] && $emptied === []) {
            return '';
        }

        $names = $this->stock->labels('location');
        $out   = '';

        if ($emptied !== []) {
            $rows = '';

            foreach ($emptied as $place => $since) {
                $url   = add_query_arg(['page' => self::PAGE, 'tab' => 'inventur', 'platz' => $place], admin_url('admin.php'));
                $rows .= '<tr><th scope="row" class="check-column"></th><td>' . \Taxmod\WordPress\Admin\Link::to($url, (string) ($names[$place] ?? '#' . $place)) . '</td>'
                    . '<td>' . ListPage::dateCell($since) . '</td><td></td></tr>';
            }

            $out .= \Taxmod\WordPress\Admin\Screen::title(__('Booked empty', 'taxmod-stock'))
                . '<p>' . esc_html__('Places whose stock was booked down to nothing. Count them once to confirm they are really empty; a count without differences is enough.', 'taxmod-stock') . '</p>'
                . \Taxmod\WordPress\Admin\Table::list([[__('Storage place', 'taxmod-stock'), ''], [__('Empty since', 'taxmod-stock'), '10em']], $rows);
        }

        if ($due === []) {
            return $out;
        }

        $rows = '';

        foreach ($due as $row) {
            $url   = add_query_arg(['page' => self::PAGE, 'tab' => 'inventur', 'platz' => $row['place']], admin_url('admin.php'));
            $rows .= '<tr><th scope="row" class="check-column"></th><td>' . \Taxmod\WordPress\Admin\Link::to($url, (string) ($names[$row['place']] ?? '#' . $row['place'])) . '</td>'
                . '<td>' . ($row['counted'] === null ? esc_html__('never', 'taxmod-stock') : ListPage::dateCell(substr($row['counted'], 0, 10))) . '</td><td></td></tr>';
        }

        /* translators: %d: days of the cycle */
        return $out . \Taxmod\WordPress\Admin\Screen::title(__('Due for counting', 'taxmod-stock'))
            . '<p>' . esc_html(sprintf(__('Places with stock not counted within %d days, never counted first. A count without differences counts too.', 'taxmod-stock'), $this->stock->countCycleDays())) . '</p>'
            . \Taxmod\WordPress\Admin\Table::list([[__('Storage place', 'taxmod-stock'), ''], [__('Last counted', 'taxmod-stock'), '10em']], $rows);
    }

    private function inventoryForm(): string
    {
        $rows   = '';
        // Stefan 2026-12-02 «felder nicht aus feldkatalog in inventur»: Menge, Wert, Gesamtwert and Hinweis are the modeller's own
        // controls (D-1250); CD-7: drawn once, each row only takes its index into the names.
        $controls = $this->stock->countControls('rows[' . self::ROW_TOKEN . ']');

        for ($i = 0; $i < self::ROWS; $i++) {
            $row   = array_map(static fn (string $control): string => str_replace(self::ROW_TOKEN, (string) $i, $control), $controls);
            $rows .= '<tr><th scope="row" class="check-column"></th><td>' . $this->referenceField($this->recordPicker('rows[' . $i . '][thing]', null, '', create: true, mask: ['mask' => 'taxmod-stock-count-new-' . $i, 'mask-name' => 'rows[' . $i . '][name]']), $this->inventoryNewThing($i), '', 'rows[' . $i . '][thing]') . '</td>'
                . '<td>' . $this->consumptionQuantity($row['quantity'], '') . '</td>'
                . '<td>' . $row['value'] . '</td>'
                . '<td>' . $row['total'] . '</td>'
                . '<td>' . $row['note'] . '</td>'
                . '<td></td></tr>';
        }

        $intro  = '<p>' . esc_html__('Counted stock without order item. Each row becomes a stock lot. Value per piece or total value; the total value is converted to the quantity.', 'taxmod-stock') . '</p>';
        // Nacht-Review 12.12. (lager-stockpage Nr. 7, D-1683): a page's bar holds no filled button.
        $submit = ListPage::button(__('Book stocktaking', 'taxmod-stock'), '', false, 'submit', __('Book stocktaking', 'taxmod-stock'));
        $table  = \Taxmod\WordPress\Admin\Table::list([[__('Material', 'taxmod-stock'), ''], [__('Quantity', 'taxmod-stock'), '7em'], [__('Value per piece', 'taxmod-stock'), '7em'],
            [__('or total value', 'taxmod-stock'), '7em'], [__('Note', 'taxmod-stock'), '']], $rows);

        // The architecture thread 2026-11-09: the repeated rows in the list table, the act's button through the shared form block (modeller 0.2.33).
        // D-1308: the act in the toolbar above the rows.
        // D-1500: the one bar over the rows, as over every list.
        return $this->formStart('inventur') . Bar::buttons([[$submit]]) . $intro
            . Bar::list(sprintf(/* translators: %d: rows */ _n('%d row', '%d rows', self::ROWS, 'taxmod-stock'), self::ROWS)) . $table . '</form>';
    }

    /**
     * D-1256: an empty place for the manufacturer; once a group is chosen in the same dialog, the page asks for that group's
     * own manufacturer control ({@see maker()}) and hides the row where the group has none.
     */
    private function manufacturerControl(string $prefix, string $groupField): string
    {
        return $this->stock->structure()->hasNode('manufacturer')
            ? '<span class="taxmod-stock-maker" data-group-field="' . esc_attr($groupField) . '" data-prefix="' . esc_attr($prefix) . '"></span>'
            : '';
    }

    /**
     * ajax (Stefan 01.01.2027): what the chosen shop says about a number — designation, maker, maker number and the values its
     * text names ({@see StockService::valuesInText()}). The mask fills its fields with it; nothing is written.
     */
    public function shopFill(): void
    {
        if (! current_user_can(StockRights::ofKind('materialanlegen'))) {
            wp_send_json_error(['note' => ''], 403);
        }

        Acts::ajaxNonce(self::SHOP_FILL);
        $number = self::typedLine((string) ($_GET['number'] ?? ''));
        $offer  = $number === '' ? null : $this->stock->partOffer($number, absint($_GET['shop'] ?? 0));

        if ($offer === null) {
            wp_send_json_success(['found' => false, 'note' => $number === '' ? __('Type the part number first.', 'taxmod-stock') : __('No shop answered for this number.', 'taxmod-stock')]);
        }

        $text = static fn (string $key): string => trim((string) ($offer[$key] ?? ''));
        wp_send_json_success(['found' => true, 'description' => $text('description'), 'maker' => $text('maker'), 'maker_number' => $text('maker_number'),
            'merchant' => $text('merchant'), 'values' => $this->stock->valuesInText($text('description') . ' ' . $text('maker_number')), 'inner' => $this->stock->unitValueInner(),
            // Prüftor r124: the manufacturer chooser is a server search — the page gets the register's record, matched without case.
            'maker_pick' => $this->stock->manufacturerPick($text('maker'), absint($_GET['group'] ?? 0)),
            'note' => __('Taken from the shop — please check and adjust.', 'taxmod-stock'),
            /* translators: %s: the name parts left empty */
            'missing' => __('Taken from the shop, but still empty: %s — please fill in.', 'taxmod-stock')]);
    }

    /**
     * Stefan 01.01.2027: «Aus Shop übernehmen» — the mask asks {@see self::shopFill()} and fills what fits: the designation where
     * it is asked, each unit value of the name parts with the first value of its units, each choice whose word the shop's text
     * names, the manufacturer by name. Every field stays editable.
     */
    private static function shopFillScript(): string
    {
        return PageAssets::script('taxmod-stock-shop-fill', '(function(){var u=' . wp_json_encode(add_query_arg(['action' => self::SHOP_FILL, '_ajax_nonce' => wp_create_nonce(self::SHOP_FILL)], admin_url('admin-post.php'))) . ';'
            . 'var need=' . wp_json_encode(__('Choose the group first.', 'taxmod-stock')) . ',busy=' . wp_json_encode(__('Asking the shop …', 'taxmod-stock')) . ';'
            . 'function ev(e){e.dispatchEvent(new Event("input",{bubbles:true}));e.dispatchEvent(new Event("change",{bubbles:true}));}'
            . 'function pick(els,v){var done=false;els.forEach(function(e){if(done){return;}if(e.tagName==="SELECT"){if([].some.call(e.options,function(o){return o.value===String(v);})){e.value=String(v);ev(e);done=true;}}'
            . 'else if(e.type==="radio"||e.type==="checkbox"){if(e.value===String(v)){e.checked=true;ev(e);done=true;}}});return done;}'
            . 'function opts(els){var o=[];els.forEach(function(e){if(e.tagName==="SELECT"){[].forEach.call(e.options,function(x){if(x.value!==""){o.push({v:x.value,t:x.text});}});}'
            . 'else if(e.type==="radio"||e.type==="checkbox"){o.push({v:e.value,t:((e.closest("label")||e.parentNode).textContent||"")});}});return o;}'
            . 'function word(t,w){w=w.trim().toLowerCase();if(w.length<2){return false;}var i=t.indexOf(w);while(i>=0){var a=i===0?" ":t.charAt(i-1),b=t.charAt(i+w.length)||" ";if(!/[\p{L}\p{N}]/u.test(a)&&!/[\p{L}\p{N}]/u.test(b)){return true;}i=t.indexOf(w,i+1);}return false;}'
            . 'function take(w,id,word){var h=w.querySelector(".taxmod-record-hits")||w,x=document.createElement("button");x.type="button";x.className="taxmod-record-hit";x.hidden=true;'
            . 'x.setAttribute("data-taxmod-value",String(id));x.setAttribute("data-taxmod-word",word);x.textContent=word;h.appendChild(x);x.click();if(x.parentNode){x.parentNode.removeChild(x);}}'
            . 'function own(l){return [].slice.call(l.querySelectorAll("input,select,textarea")).filter(function(e){return !e.closest(".taxmod-dialog-switch")&&!e.classList.contains("taxmod-dialog-switch")&&!e.classList.contains("taxmod-tree-filter")&&e.type!=="search"&&e.type!=="hidden";});}'
            . 'function full(l,iv){var c=own(l),am=c.filter(function(e){return iv.amount&&e.tagName==="INPUT"&&/\\[/.test(e.name)&&e.name.indexOf("["+iv.amount+"]")>=0;})[0];if(am){return am.value.trim()!=="";}'
            . 'if(l.querySelector(".taxmod-record-pick")){return [].some.call(l.querySelectorAll(".taxmod-record-pick input[type=radio]"),function(e){return e.checked&&e.value!=="";});}'
            . 'return c.some(function(e){return e.type==="radio"||e.type==="checkbox"?e.checked&&e.value!=="":e.value.trim()!=="";});}'
            . 'function head(l){var f=l.firstChild;return f&&f.nodeType===3?f.textContent.trim():"";}'
            . 'function byWord(els,t){var best=null;opts(els).forEach(function(o){var w=o.t.trim();if(w&&word(t,w)&&(!best||w.length>best.t.trim().length)){best=o;}});return best?pick(els,best.v):false;}'
            . 'document.addEventListener("click",function(e){var b=e.target.closest&&e.target.closest(".taxmod-stock-shop-fill");if(!b){return;}e.preventDefault();'
            . 'var d=b.closest(".taxmod-dialog-panel")||b.closest("form")||document,note=b.parentNode.querySelector(".taxmod-stock-shop-fill-note");'
            . 'var g=d.querySelector("input[name=\""+b.dataset.group+"\"]:checked")||d.querySelector("select[name=\""+b.dataset.group+"\"]"),p=d.querySelector("[name=\""+b.dataset.part+"\"]"),s=d.querySelector("[name=\""+b.dataset.shop+"\"]:checked")||d.querySelector("select[name=\""+b.dataset.shop+"\"]");'
            . 'if(!g||!g.value){note.textContent=need;return;}note.textContent=busy;'
            . 'fetch(u+"&number="+encodeURIComponent(p?p.value:"")+"&shop="+encodeURIComponent(s?s.value:"")+"&group="+encodeURIComponent(g.value),{credentials:"same-origin"}).then(function(x){return x.json();}).then(function(j){'
            . 'var a=j&&j.data||{};note.textContent=a.note||"";if(!a.found){return;}var t=((a.description||"")+" "+(a.maker_number||"")+" "+(a.maker||"")).toLowerCase(),used={};'
            . 'var n=d.querySelector("[name=\""+b.dataset.name+"\"]");if(n&&!(n.closest(".taxmod-form-row")||n.parentNode).hidden&&n.value.trim()===""&&a.description){n.value=a.description;ev(n);}'
            . 'var iv=a.inner||{},mp=a.maker_pick||null,miss=[],at=function(l,f){return f?[].slice.call(l.querySelectorAll("[name$=\"["+f+"]\"],[name$=\"["+f+"][]\"],[name$=\"["+f+"][values][]\"]")):[];};'
            . 'd.querySelectorAll(".taxmod-stock-maker").forEach(function(m){if(!m.dataset.parts){var sel=[].slice.call(m.querySelectorAll("select,input[type=radio]")),rp=m.querySelector(".taxmod-record-pick");'
            . 'if(rp&&mp){if(![].some.call(rp.querySelectorAll("input[type=radio]"),function(e){return e.checked&&e.value!=="";})){take(rp,mp.id,mp.word);}return;}'
            . 'if(a.maker){var hit=opts(sel).filter(function(o){return o.t.trim().toLowerCase()===a.maker.toLowerCase();})[0];if(hit){pick(sel,hit.v);}}return;}'
            . 'm.querySelectorAll(":scope > label").forEach(function(l){var rq=l.querySelector(".taxmod-record-pick");'
            . 'if(rq){if(mp&&!full(l,iv)&&(!mp.field||at(l,mp.field).length>0)){take(rq,mp.id,mp.word);}if(!full(l,iv)){miss.push(head(l));}return;}'
            . 'var amount=at(l,iv.amount).filter(function(e){return e.tagName==="INPUT";})[0];'
            . 'if(amount){var unitEls=at(l,iv.unit),ids=opts(unitEls).map(function(o){return String(o.v);});'
            . 'var v=(a.values||[]).filter(function(x,i){return !used[i]&&(ids.length===0||ids.indexOf(String(x.unit))>=0);})[0];if(!v){return;}used[(a.values||[]).indexOf(v)]=true;'
            . 'amount.value=v.amount;ev(amount);pick(unitEls,v.unit);var pre=at(l,iv.prefix);if(v.prefix){pick(pre,v.prefix);}return;}'
            . 'byWord([].slice.call(l.querySelectorAll("select,input[type=radio],input[type=checkbox]")),t);});'
            . 'm.querySelectorAll(":scope > label").forEach(function(l){if(!l.querySelector(".taxmod-record-pick")&&!full(l,iv)&&head(l)){miss.push(head(l));}});});'
            . 'miss=miss.filter(function(x,i){return x&&miss.indexOf(x)===i;});if(miss.length&&a.missing){note.textContent=a.missing.replace("%s",miss.join(", "));}'
            . '}).catch(function(){note.textContent="";});});})();');
    }

    /** ajax: the manufacturer control of one group (D-1256), or nothing. */
    public function maker(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error(['html' => ''], 403);
        }

        Acts::ajaxNonce(self::MAKER);
        $prefix = self::fieldPrefix((string) ($_GET['prefix'] ?? ''));
        $group  = absint($_GET['group'] ?? 0);

        // Earth r103 (F37): the name parts of a group with a naming rule, and whether it composes the designation.
        if (! empty($_GET['parts'])) {
            wp_send_json_success(['html' => $prefix === '' ? '' : $this->stock->namePartControls($group, $prefix), 'composed' => $group > 0 && $this->stock->labelComposedAt($group)]);
        }

        wp_send_json_success(['html' => $prefix === '' ? '' : $this->stock->manufacturerControl($group, $prefix)]);
    }

    /** D-1072 in the count: group and name asked in the row's dialog; the material is made when the count is booked. */
    private function inventoryNewThing(int $row): string
    {
        return $this->newThingFields('taxmod-stock-count-new-' . $row, 'rows[' . $row . '][group]', 'rows[' . $row . '][name]', 'countfields_' . $row, __('Created with «Book stocktaking».', 'taxmod-stock'));
    }

    /**
     * «Neues Material» that sends nothing: group, designation with the similar ones (D-1695) and the group's manufacturer (D-1255) stay
     * in the page's form and the material is made with its booking. Stefan 20.12. «dann brauchen wir aber nur einen Button»: it has
     * no opener of its own — the material chooser's «+» and the tree's «anlegen» open it (`mask`, {@see self::recordPicker()}).
     */
    private function newThingFields(string $switch, string $group, string $name, string $fields, string $hint, int $groupValue = 0, string $nameValue = '', bool $nameParts = false, string $part = ''): string
    {
        $chooser = $this->stock->groupChooser($group, $groupValue, '', '', true);
        $body    = self::actForm([
            ['label' => __('Group', 'taxmod-stock'), 'control' => $chooser],
            // e2e 20261204-072647-s3: the hint is escaped text, the similar list is markup — it goes with the control.
            ['label' => __('Designation', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Line, $name, $nameValue, ['size' => 40]) . SimilarHint::element('material', $name), 'hint' => $hint],
            // Earth r103 (F37): where the group composes the designation, its name parts are asked and the designation row hides.
            ...($nameParts ? [['label' => __('Name parts', 'taxmod-stock'), 'control' => '<span class="taxmod-stock-maker" data-parts="1" data-name-field="' . esc_attr($name) . '" data-group-field="' . esc_attr($group) . '" data-prefix="' . esc_attr($fields) . '"></span>',
                'hint' => __('The group composes the designation from these fields.', 'taxmod-stock')]] : []),
            ...(($maker = $this->manufacturerControl($fields, $group)) === '' ? [] : [['label' => __('Manufacturer', 'taxmod-stock'), 'control' => $maker]]),
            // Stage 2.0 items 75/77, as in «Neues Material» of the lists: the shops fill designation, maker number and source.
            // Stefan 01.01.2027 («nur den Shop auswählen … und dann gibst du die Artikelnummer dazu»): the shop first, then its number.
            ...($part === '' ? [] : [['label' => __('Shop', 'taxmod-stock'), 'control' => $this->supplierSelect($part . 'shop'),
                'hint' => __('Optional: only this shop is asked for the number; it becomes the source of supply. Empty: any shop.', 'taxmod-stock')]]),
            ...($part === '' ? [] : [['label' => __('Part number or shop link', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Line, $part, '', ['size' => 40])
                // Stefan 01.01.2027 («einfüllen einfach, und der Benutzer kann es nochmal anpassen»): the shop's data into the mask.
                // Nachtcheck 02.01. (G22): the renderer's button, not one of its own.
                . ' ' . ListPage::button(__('Take from shop', 'taxmod-stock'), attributes: ['type' => 'button', 'class' => 'taxmod-stock-shop-fill',
                    'data-part' => $part, 'data-shop' => $part . 'shop', 'data-group' => $group, 'data-name' => $name]) . ' <span class="taxmod-stock-shop-fill-note" role="status"></span>' . self::shopFillScript(),
                'hint' => __('Optional: the shops are asked for it; the found offer gives the maker number, the first source of supply and the designation where the number itself was typed as designation.', 'taxmod-stock')]]),
        ]);

        return \Taxmod\Core\Renderer\DialogMarkup::of(
            $switch,
            esc_html__('New material', 'taxmod-stock'),
            esc_html__('Create new material', 'taxmod-stock'),
            $body,
            '',
            'screen-reader-text',
            __('Apply', 'taxmod-stock'),
            __('Cancel', 'taxmod-stock')
        );
    }

    /**
     * D-1649, his word 2026-12-02 «inventur buchen button im kopf, eingabe stück, preis (mit vorschlag aus bestehenden),
     * beschreibung im dialog»: one counted row of this material in the shared dialog, booked as the count's own Vorgang — the
     * same booking, the same Storno (D-1213) — with the catalogue's controls (D-1648); the value offered is the lots' mean.
     */
    private function countDialog(int $thing): string
    {
        // Live 2026-12-02 «please match the requested format» on «0,141» and «0.141» alike: the browser's own check of the
        // catalogue's controls is left out; the booking reads every number itself (comma or point) and says what it refuses.

        if (! current_user_can(StockRights::ofHeadCount())) {
            return '';
        }

        $this->prefetchRowFacts([$thing]);
        $suggestion = $this->stock->priceSuggestion($thing);
        $controls   = $this->stock->countControls(self::COUNT_PREFIX, $suggestion?->stored(), $thing);
        $hint       = $suggestion === null ? __('No lot of this material has a value; leave empty if unknown.', 'taxmod-stock')
            /* translators: 1: number of lots, 2: the mean per piece */
            // Stefan 2026-12-02: the offer as precise as the field it fills (0,492, not 0,49 €); the currency stands beside the field.
            : sprintf(_n('Suggestion: value of the one lot with value (%2$s).', 'Suggestion: mean of %1$d lots with value (%2$s).', $suggestion->lots, 'taxmod-stock'), $suggestion->lots, ListPage::number($suggestion->stored()));
        $body       = '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">' . self::actForm([
            // His word 2026-12-02 «bei der menge fehlt die einheit … schon wieder»: the material's unit beside the quantity, as in Ausbuchen.
            ['label' => __('Quantity', 'taxmod-stock'), 'control' => $this->consumptionQuantity($controls['quantity'], $this->rowFacts['unit'][$thing])],
            ['label' => __('Value per piece', 'taxmod-stock'), 'control' => $controls['value'], 'hint' => $hint],
            ['label' => __('Note', 'taxmod-stock'), 'control' => $controls['note']],
        ]);

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline" novalidate>'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-stock-count-' . $thing, __('Book stocktaking', 'taxmod-stock'), sprintf('%s: %s', __('Book stocktaking', 'taxmod-stock'), (string) ($this->stock->recordLabels([$thing])[$thing] ?? '#' . $thing)), $body, 'booking', 'inventur', __('Book stocktaking', 'taxmod-stock'))
            . '</form>';
    }

    /** @var array<int, string> D-1649: per material, the value control with its offered mean, drawn once for all its lots (CD-7) */
    private array $offeredValue = [];

    /**
     * D-1649, his word 2026-12-02 «Icon mit Dollar- oder Eurozeichen … guckt, was sind da noch für Positionen und errechnet einen
     * Mittelwert»: a lot without a value per piece takes the mean of the others, changeable in the dialog; only where there is one.
     */
    private function valueDialog(int $thing, int $lot): string
    {
        $suggestion = $this->stock->priceSuggestion($thing);
        // Stefan 23.12.: a counted lot without an order item and no other lot of the material with a value — the value is typed.
        $control = $this->offeredValue[$thing] ??= $this->stock->countControls(self::VALUE_PREFIX, $suggestion?->stored())['value'];
        /* translators: 1: number of lots, 2: the mean per piece */
        $hint    = $suggestion === null
            ? __('No other lot of this material has a value; type the value per piece.', 'taxmod-stock')
            : sprintf(_n('Value of the one lot with value (%2$s).', 'Mean of %1$d lots with value (%2$s).', $suggestion->lots, 'taxmod-stock'), $suggestion->lots, ListPage::number($suggestion->stored()));
        $body    = '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '"><input type="hidden" name="lot" value="' . esc_attr((string) $lot) . '">'
            . self::actForm([['label' => __('Value per piece', 'taxmod-stock'), 'control' => $control, 'hint' => $hint . ' ' . __('Back via the list of recent changes.', 'taxmod-stock')]]);
        $icon    = self::icon('ICON_MONEY');

        return ' <form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline" novalidate>'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-stock-value-' . $lot, $suggestion === null ? __('Enter value', 'taxmod-stock') : ($icon === '' ? __('Take over € value', 'taxmod-stock') : __('Take value from mean', 'taxmod-stock')),
                $this->dialogTitle($suggestion === null ? __('Enter value', 'taxmod-stock') : __('Take over value', 'taxmod-stock'), $thing, $lot), $body, 'booking', 'wertuebernehmen', __('Apply', 'taxmod-stock'), '', $icon)
            . '</form>';
    }

    /** @var array<int, bool> 2.0 item B5: per material whether it asks a batch of each lot, read once. */
    private array $batchRequired = [];

    /**
     * 2.0 item B5 (provisional): where the material asks a batch of each lot, a lot without one — no order number behind it, so
     * its charge is only its own lot code ({@see charges()}) — says «Charge fehlt». The batch comes with the order item.
     */
    private function batchMissing(int $thing, int $lot, string $charge): string
    {
        $this->batchRequired[$thing] ??= $this->stock->batchRequired($thing);

        // Stage 2.0 item B5 (live act 895659): with batches as records the lot's batch is set in its own dialog.
        if ($this->stock->batchesKept()) {
            return $this->batchDialog($thing, $lot, $charge);
        }

        if (! $this->batchRequired[$thing] || ($charge !== '' && $charge !== LabelKind::Lot->code($lot))) {
            return '';
        }

        return ' <span class="description taxmod-stock-batch-missing">' . esc_html__('Batch missing', 'taxmod-stock') . '</span>';
    }

    /**
     * Stage 2.0 item B5 (provisional): the lot's batch as a record — number and expiry date; taking goes by the expiry date
     * first (FEFO). Shown where the material asks a batch or the lot has one; the number is offered from the order (its charge).
     */
    private function batchDialog(int $thing, int $lot, string $charge): string
    {
        $batch = $this->stock->batchOf($lot);

        if (($batch === null && ! $this->batchRequired[$thing]) || ! current_user_can(StockRights::BOOK)) {
            return '';
        }

        $offer = $batch['number'] ?? ($charge !== LabelKind::Lot->code($lot) ? $charge : '');
        $label = $batch === null ? __('Batch missing', 'taxmod-stock')
            : ($batch['expiry'] === '' ? sprintf(/* translators: %s: batch number */ __('Batch %s', 'taxmod-stock'), $batch['number'])
                : sprintf(/* translators: 1: batch number, 2: expiry date */ __('Batch %1$s, expires %2$s', 'taxmod-stock'), $batch['number'], date_i18n(get_option('date_format'), (int) strtotime($batch['expiry']))));
        $body  = '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '"><input type="hidden" name="lot" value="' . esc_attr((string) $lot) . '">'
            . self::actForm([
                ['label' => __('Batch number', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Line, 'batch', $offer, ['maxlength' => 64]),
                    'hint' => __('The material\'s batch of this number, or a new one. Empty takes it off the lot. Back via the list of recent changes.', 'taxmod-stock')],
                ['label' => __('Expiry date (optional)', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Moment, 'expiry', $batch['expiry'] ?? '', ['note' => 'date']),
                    'hint' => __('One date per batch: it applies to all its lots. Consumption takes the batch expiring first.', 'taxmod-stock')],
            ]);

        return ' <form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-stock-batch-' . $lot, $label, $this->dialogTitle(__('Batch', 'taxmod-stock'), $thing, $lot), $body, 'booking', 'charge', __('Apply', 'taxmod-stock'))
            . '</form>';
    }

    /** @var array<int, bool> 2.0 item B6: per material whether it asks a serial number of each piece, read once. */
    private array $serialRequired = [];

    /**
     * 2.0 item B6 (provisional): where the material asks a serial number of each piece, the lot's row shows it — and «Seriennummer
     * fehlt» opens the dialog that writes it. Only a lot of one piece takes one (the service says so).
     */
    private function serialDialog(int $thing, int $lot): string
    {
        $this->serialRequired[$thing] ??= $this->stock->serialRequired($thing);

        if (! $this->serialRequired[$thing] || ! current_user_can(StockRights::BOOK)) {
            return '';
        }

        $serial = $this->stock->serialOf($lot);
        $label  = $serial === '' ? __('Serial number missing', 'taxmod-stock') : sprintf(/* translators: %s: the serial number */ __('S/N %s', 'taxmod-stock'), $serial);
        $body   = '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '"><input type="hidden" name="lot" value="' . esc_attr((string) $lot) . '">'
            . self::actForm([['label' => __('Serial number', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Line, 'serial', $serial, ['maxlength' => 64]),
                'hint' => __('One piece, one number; never given twice. Empty takes it away. Back via the list of recent changes.', 'taxmod-stock')]]);

        return ' <form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-stock-serial-' . $lot, $label, $this->dialogTitle(__('Serial number', 'taxmod-stock'), $thing, $lot), $body, 'booking', 'seriennummer', __('Apply', 'taxmod-stock'))
            . '</form>';
    }

    /** @return array{amount: string, unit: ?string} D-1649: the value typed into {@see valueDialog()} */
    private function offeredTyped(): array
    {
        $value = $this->stock->countTyped(is_array($_POST[self::VALUE_PREFIX] ?? null) ? wp_unslash($_POST[self::VALUE_PREFIX]) : [])['value'] ?? throw StockError::nothingToBook();

        return ['amount' => sanitize_text_field($value['amount']), 'unit' => ($value['unit'] ?? null) === null ? null : sanitize_text_field((string) $value['unit'])];
    }

    /** D-1649: the one counted row of {@see countDialog()}, read back by the modeller's controls. */
    private function countRow(int $thing): InventoryRow
    {
        $typed = $this->stock->countTyped(is_array($_POST[self::COUNT_PREFIX] ?? null) ? wp_unslash($_POST[self::COUNT_PREFIX]) : []);

        $value = $typed['value'];

        return new InventoryRow($thing, null, '', sanitize_text_field($typed['quantity']), $value === null ? null : sanitize_text_field($value['amount']), sanitize_text_field($typed['note']), null,
            ($value['unit'] ?? null) === null ? null : sanitize_text_field((string) $value['unit']));
    }

    /** D-1130: «Kopieren» — the material beside itself, asked in the shared dialog because it says what does not come along. */
    private function copyDialog(int $thing): string
    {
        $body = '<p>' . esc_html__('The copy gets all data and the stock view of this material and opens for editing at once.', 'taxmod-stock') . '</p>'
            . '<p class="description">' . esc_html__('Not copied: stock, reservations and the order numbers of the sources.', 'taxmod-stock') . '</p>';

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-stock-copy-' . $thing, __('Copy', 'taxmod-stock'), __('Copy material', 'taxmod-stock'), $body, 'booking', 'kopieren', __('Copy', 'taxmod-stock'), '', $this->copyIcon())
            . '</form>';
    }

    /**
     * F42 (Stefan 18.12.): «Löschen» of a material — only while nothing needs it (no stock, no booking, order item, bill of
     * materials, sale); greyed with the reason otherwise, never refused without a word (F41). Back via the recent changes.
     */
    private function deleteThingDialog(int $thing): string
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA)) {
            return '';
        }

        $icon    = ListPage::ICON_DELETE;

        // F42 step 2: a material laid still comes back here (D-1611).
        if (isset($this->stock->retiredAmong([$thing])[$thing])) {
            return $this->retireForm($thing, 'materialaktivieren', __('Reactivate', 'taxmod-stock'), __('Reactivate material', 'taxmod-stock'),
                '<p>' . esc_html__('Show this material again in lists, search and choosers?', 'taxmod-stock') . '</p>', 'undo');
        }

        $refused = $this->stock->thingDeletionRefused($thing);

        // F42 step 2: nothing in stock, but records point at it — it is laid still instead of deleted, the records keep it.
        if ($refused !== '' && $this->stock->thingRetireRefused($thing) === '') {
            $body = '<p>' . esc_html(sprintf(/* translators: %s: what refers to it */ __('It cannot be deleted: %s. Retire it instead?', 'taxmod-stock'), $refused)) . '</p>'
                . '<p class="description">' . esc_html__('A retired material is left out of lists, search and choosers; bookings, orders and sales still show it. Back: «Reactivate» here or in the material list under «Retired».', 'taxmod-stock') . '</p>';

            return $this->retireForm($thing, 'materialstilllegen', __('Retire', 'taxmod-stock'), __('Retire material', 'taxmod-stock'), $body, $icon);
        }

        if ($refused !== '') {
            $why = sprintf(/* translators: %s: the reason */ __('Cannot be deleted: %s', 'taxmod-stock'), $refused);

            return ListPage::iconButton($icon, $why, disabled: $why);
        }

        $body = '<p>' . esc_html__('Delete this material with its stock view?', 'taxmod-stock') . '</p>'
            . '<p class="description">' . esc_html__('Nothing refers to it. Back via the list of recent changes.', 'taxmod-stock') . '</p>';

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-stock-delete-' . $thing, __('Delete', 'taxmod-stock'), __('Delete material', 'taxmod-stock'), $body, 'booking', 'materialloeschen', __('Delete', 'taxmod-stock'), '', $icon)
            . '</form>';
    }

    /** F42 step 2: the one form of «Stilllegen» and «Wieder aktivieren» at a material. */
    private function retireForm(int $thing, string $kind, string $button, string $title, string $body, string $icon): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-stock-' . $kind . '-' . $thing, $button, $title, $body, 'booking', $kind, $button, '', $icon)
            . '</form>';
    }

    /**
     * F42 step 2: «Stilllegen» and its way back «Wieder aktivieren» for the ticked materials (D-1611: row, bulk and list).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function bulkRetireAsk(bool $retired): array
    {
        if (! $this->stock->structure()->hasField('retired') || ! current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA)) {
            return [];
        }

        [$id, $kind, $label, $title, $text] = $retired
            ? ['taxmod-stock-bulk-reactivate', 'sammelaktivieren', __('Reactivate …', 'taxmod-stock'), __('Reactivate materials', 'taxmod-stock'), __('The ticked materials are shown again in lists, search and choosers.', 'taxmod-stock')]
            : ['taxmod-stock-bulk-retire', 'sammelstilllegen', __('Retire …', 'taxmod-stock'), __('Retire materials', 'taxmod-stock'), __('The ticked materials are left out of lists, search and choosers; their records still show them. A material with stock is not retired, and then none is. Back: «Reactivate» under «Retired».', 'taxmod-stock')];
        $body = '<p class="description taxmod-flush-top">' . esc_html($text) . '</p>'
            . '<input type="hidden" name="return_tab" value="' . esc_attr(self::BACK_TO_LIST) . '" form="' . esc_attr(self::BULK_FORM) . '">';

        return [$id => [$label, '<div class="alignleft actions">' . ListPage::dialogAction($id, $label, $title, $body, 'booking', $kind, $retired ? __('Reactivate', 'taxmod-stock') : __('Retire', 'taxmod-stock'), self::BULK_FORM) . '</div>']];
    }

    /** Abhakliste 37/N20 (2.0): the materials of a mass change, carried in the address. */
    private const MASS = 'mass';

    /** The field control of the mass change posts under this prefix. */
    private const MASS_PREFIX = 'taxmod_mass';

    private const MASS_FORM = 'taxmod-stock-mass';

    /** @return list<int> */
    private static function massThings(string $carried): array
    {
        return array_values(array_unique(array_filter(array_map('absint', explode(',', sanitize_text_field(wp_unslash($carried)))))));
    }

    /**
     * Abhakliste 37/N20 (2.0, provisional): «Feld setzen …» for the ticked materials — with the modeller's right to change many
     * records (D-1693 (2)) and to write data.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function bulkFieldAsk(): array
    {
        if (! current_user_can(StockRights::BULK) || ! current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA)) {
            return [];
        }

        $body = '<p class="description taxmod-flush-top">' . esc_html__('Next you choose the field and its value; the ticked materials are listed there. Only fields every one of them has are offered.', 'taxmod-stock') . '</p>';

        return ['taxmod-stock-bulk-field' => [__('Set field …', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction('taxmod-stock-bulk-field', __('Set field …', 'taxmod-stock'), __('Set a field in many materials', 'taxmod-stock'), $body, 'booking', 'sammelfeld', __('Next', 'taxmod-stock'), self::BULK_FORM) . '</div>']];
    }

    /** Abhakliste 37/N20: the page of a mass change — the materials, the field (a choice that reloads), its control, «Set». */
    private function massEditForm(): string
    {
        $things = self::massThings((string) ($_GET[self::MASS] ?? ''));
        $back   = '<p>' . \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => self::PAGE, 'tab' => 'material'], admin_url('admin.php')), __('Back to the materials', 'taxmod-stock')) . '</p>';

        if ($things === []) {
            return '<div class="notice notice-warning inline"><p>' . esc_html__('No material ticked.', 'taxmod-stock') . '</p></div>' . $back;
        }

        $fields = $this->stock->massFields($things);
        $field  = absint($_GET['mass_field'] ?? 0);
        $field  = isset($fields[$field]) ? $field : 0;
        $words  = $this->stock->things();
        $names  = array_map(static fn (int $thing): string => \Taxmod\WordPress\Admin\Link::to(self::thingUrl($thing, 'daten'), $words->word($thing)), array_slice($things, 0, 30));
        $html   = Screen::title(sprintf(/* translators: %d: materials */ _n('Set a field in %d material', 'Set a field in %d materials', count($things), 'taxmod-stock'), count($things)))
            . '<p>' . implode(', ', $names) . (count($things) > 30 ? ' …' : '') . '</p>'
            . '<form method="get" action="' . esc_url(admin_url('admin.php')) . '">'
            . '<input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '"><input type="hidden" name="tab" value="material">'
            . '<input type="hidden" name="' . self::MASS . '" value="' . esc_attr(implode(',', $things)) . '">'
            . '<label for="taxmod-stock-mass-field">' . esc_html__('Field', 'taxmod-stock') . '</label> '
            // D-1654/D-1658: the shared choice, alphabetical like every other.
            . \Taxmod\WordPress\Draw\SelectMarkup::of('mass_field', \Taxmod\WordPress\Draw\SelectMarkup::ordered($fields), $field > 0 ? (string) $field : null,
                attributes: ['id' => 'taxmod-stock-mass-field'], nothingWord: __('— choose —', 'taxmod-stock'));

        $html .= ' ' . ListPage::button(__('Choose field', 'taxmod-stock')) . '</form>';

        if ($field === 0) {
            return $html . $back;
        }

        return $html . '<form method="post" id="' . esc_attr(self::MASS_FORM) . '" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="' . self::MASS . '" value="' . esc_attr(implode(',', $things)) . '">'
            . '<input type="hidden" name="mass_field" value="' . esc_attr((string) $field) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . '<p>' . $this->stock->massControl($things, $field, self::MASS_PREFIX, self::MASS_FORM) . '</p>'
            . '<p class="description">' . esc_html__('The value replaces the field in every material listed; empty clears it. One change, which «Changes» takes back.', 'taxmod-stock') . '</p>'
            . ListPage::button(__('Set', 'taxmod-stock'), '', true, 'booking', 'sammelfeldsetzen')
            . '</form>' . $back;
    }

    /** D-1073: «Verschieben» — the material into another group of the tree, asked in the shared dialog. */
    private function moveDialog(int $thing, int $node): string
    {
        $chooser = $this->stock->groupChooser('group', $node);
        $field   = '<span class="taxmod-block">' . esc_html__('New group', 'taxmod-stock') . '<br>' . $chooser . '</span>'
            . '<p class="description">' . esc_html__('Fields the new group additionally has are added empty. If values would be lost, nothing is moved.', 'taxmod-stock') . '</p>';

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-stock-move-' . $thing, __('Move', 'taxmod-stock'), __('Move material', 'taxmod-stock'), $field, 'booking', 'verschieben', __('Move', 'taxmod-stock'))
            . '</form>';
    }

    /**
     * What tells a purchase apart beyond its short label: the seller's full title and the quantity.
     *
     * A label from a mail is often only the variant («DR15 Female»); the description holds the article's title.
     *
     * @param list<int> $purchases
     * @return array<int, string>
     */
    private function purchaseAbout(array $purchases): array
    {
        $s     = $this->stock->structure();
        $table = $this->stock->table('purchase');
        $out   = [];

        foreach ($purchases as $id) {
            $label       = (string) $table->first($id, $s->field('label'));
            $description = $s->hasField('description') ? trim((string) $table->first($id, $s->field('description'))) : '';
            $quantity    = (float) $table->first($id, $s->field('purchase_quantity'));
            $parts       = array_filter([
                $description === $label ? '' : $description,
                $quantity > 1 ? sprintf(/* translators: %s: quantity bought */ __('%s pcs', 'taxmod-stock'), QuantityParts::text($quantity)) : '',
            ]);
            $out[$id] = implode(' · ', $parts);
        }

        return $out;
    }

    /** admin-post handler for the material search of {@see self::recordPicker()}: capability → nonce → validate → act. */
    public function thingSearch(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error([], 403);
        }

        Acts::ajaxNonce(self::THING_SEARCH);

        try {
            $term = sanitize_text_field(wp_unslash((string) ($_GET['term'] ?? '')));
            // D-1590 (3): the chips the picker opens with, each a whole part of a hit's name (`mixed`: a query value, made a string here).
            $chips = array_values(array_filter(array_map(static fn (mixed $chip): string => sanitize_text_field(wp_unslash((string) $chip)), is_array($_GET['chips'] ?? null) ? $_GET['chips'] : []), static fn (string $chip): bool => $chip !== ''));
            // Stefan 30.11. «alles, was diese Filter enthalten, soll dann angezeigt werden»: the picker shows its hits as a tree, so more.
            $many  = empty($_GET['where']) ? 12 : 100;
            // D-1387: materials a module prefers (compatible replacements) stand first, as their own group.
            $preferred = array_values(array_filter(array_map('absint', explode(',', sanitize_text_field(wp_unslash((string) ($_GET['preferred'] ?? '')))))));
            // Stefan 30.11. «indem man dann einzelne Filter entfernt, kriegt man vielleicht mehr Materialien»: with every chip removed and
            // nothing typed, the picker shows the stock of the wanted material's own branch of the tree — the widest the chips narrow.
            $branch = ! empty($_GET['where']) && $chips === [] && $term === '' && $preferred !== [];
            // Scan-Engine (Stefan 2026-12-18): an EAN or a part number off a distributor's label names its materials directly.
            $scanned = $term === '' ? [] : \Taxmod\WordPress\Printing\ScanLookup::records(\Taxmod\WordPress\Printing\ScanLookup::read($term));
            $scanned = $scanned === [] ? [] : $this->stock->thingHits($scanned);
            $hits   = match (true) {
                $scanned !== []       => $scanned,
                empty($_GET['stock']) => $this->stock->searchThings($term, 30, ! empty($_GET['groups'])),
                $branch               => $this->stock->branchStock($preferred, $many),
                $chips === []         => $this->stock->stockHits($term, $many),
                default               => $this->stock->chipHits(array_slice($chips, 0, 8), $term, $many),
            };
            $first     = $preferred === [] ? [] : array_map(static fn (array $hit): array => $hit + ['preferred' => true], $this->stock->thingHits($preferred));
            $hits      = [...$first, ...array_values(array_filter($hits, static fn (array $hit): bool => ! in_array($hit['id'], $preferred, true)))];
            // F42 step 2: a retired material is no hit — not even scanned or preferred.
            $retired   = $this->stock->retiredAmong(array_map(static fn (array $hit): int => (int) $hit['id'], $hits));
            $hits      = array_values(array_filter($hits, static fn (array $hit): bool => ! isset($retired[(int) $hit['id']])));

            // D-1500: a hit with stock says its quantity in the material's own unit — shown only; bookings take the unit of the material.
            $units = $this->stock->unitWords(array_map(static fn (array $hit): int => (int) $hit['id'], $hits));

            if (empty($_GET['stock'])) {
                wp_send_json_success(array_map(static fn (array $hit): array => $hit + ['unit' => $units[(int) $hit['id']] ?? ''], $hits));
            }

            $hits  = [...$this->stock->withStock(array_values(array_filter($hits, static fn (array $hit): bool => ! isset($hit['quantity'])))), ...array_values(array_filter($hits, static fn (array $hit): bool => isset($hit['quantity'])))];
            // Stefan 30.11. «Dann steht der Lagerort nicht mit dabei», 19:34 «einen Bestand wählst du aus»: in «Aus Bestand wählen» every
            // hit carries its stocks — where it lies free, read once for all hits with the rules of the picker's places (D-1146, D-1582).
            $ids   = array_map(static fn (array $hit): int => (int) $hit['id'], $hits);
            $free  = [];
            $where = empty($_GET['where']) ? [] : $this->freeWhere($ids, absint($_GET['except'] ?? 0), absint($_GET['within'] ?? 0), $units, $free, absint($_GET['for'] ?? 0));
            // Stefan 19:36: stock reserved elsewhere does not show — the picker lists only what lies free, by the same source as the
            // places (freeStockByPlace), and a hit's quantity is what lies free.
            if (! empty($_GET['where'])) {
                $hits = array_values(array_filter($hits, static fn (array $hit): bool => ($where[(int) $hit['id']] ?? []) !== []));
                $hits = array_map(static fn (array $hit): array => ['quantity' => ListPage::number($free[(int) $hit['id']] ?? 0.0)] + $hit, $hits);
                $ids  = array_map(static fn (array $hit): int => (int) $hit['id'], $hits);
            }

            $group = empty($_GET['where']) ? [] : $this->stock->groupPaths($ids);
            // Stefan 19.12. «auch hier sehe ich die Bestandsnummer nicht»: hits of the same name differ by their number.
            $hits  = empty($_GET['where']) ? $hits : array_map(static fn (array $hit): array => ['word' => (string) $hit['word'] . ' · #' . (int) $hit['id']] + $hit, $hits);

            // Stefan 30.12. «du hast recht ist die falsche sicherung» (FS1 asks 1812, the dialog offered a radial one): a hit of another
            // Bauform than the wanted material says so — a hint only, it can still be chosen.
            $notes  = [];
            $wanted = '';

            if (! empty($_GET['where']) && $preferred !== []) {
                // CD-7: the wanted material and every hit in one read.
                $this->stock->rememberForms([...$ids, $preferred[0]]);
                $wanted = $this->stock->formNameOf($preferred[0]);
            }

            if ($wanted !== '') {
                foreach ($ids as $id) {
                    $form = $this->stock->formNameOf($id);

                    if ($form !== '' && $form !== $wanted) {
                        /* translators: 1: the hit's Bauform, 2: the wanted material's Bauform */
                        $notes[$id] = sprintf(__('Other package: %1$s instead of %2$s', 'taxmod-stock'), $form, $wanted);
                    }
                }
            }

            wp_send_json_success(array_map(static fn (array $hit): array => $hit + ['url' => self::thingUrl($hit['id'], 'bestand'), 'unit' => $units[(int) $hit['id']] ?? '']
                + (isset($notes[(int) $hit['id']]) ? ['note' => $notes[(int) $hit['id']]] : [])
                + (empty($_GET['where']) ? [] : ['places' => $where[(int) $hit['id']] ?? []])
                + (isset($group[(int) $hit['id']]) ? ['group' => $group[(int) $hit['id']]] : []), $hits));
        } catch (StockError $e) {
            wp_send_json_error(['message' => Messages::of($e)]);
        }
    }

    /**
     * The stocks of each thing: where it lies free, most first.
     *
     * @param list<int>          $things
     * @param array<int, string> $units thing → unit word
     * @param array<int, float>  $total filled: thing → all it has free
     * @return array<int, list<array{place: int, path: string, quantity: string, unit: string}>> thing → its stocks
     */
    private function freeWhere(array $things, int $except, int $within, array $units, array &$total, int $for = 0): array
    {
        $free   = $things === [] ? [] : $this->stock->freeStockByPlace($things, $except, $within, $for);
        $places = $free === [] ? [] : $this->stock->places();
        $out    = [];

        foreach ($free as $thing => $byPlace) {
            arsort($byPlace);
            $total[$thing] = array_sum($byPlace);
            $out[$thing]   = array_map(static fn (int $place, float $quantity): array => [
                'place'    => $place,
                'path'     => (string) ($places[$place] ?? '#' . $place),
                'quantity' => ListPage::number($quantity),
                'unit'     => $units[$thing] ?? '',
            ], array_keys($byPlace), array_values($byPlace));
        }

        return $out;
    }

    /** D-1504: admin-post handler for the unit word of one material: capability → nonce → validate → act. */
    public function thingUnit(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error([], 403);
        }

        Acts::ajaxNonce(self::THING_UNIT);
        $picked = absint($_GET['thing'] ?? 0);

        if ($picked <= 0) {
            wp_send_json_error([], 400);
        }

        // The Verbrauch chooser picks a lot (D-1299); its unit is its material's.
        $thing = $this->stock->ledger()->thingOf($picked) ?? $picked;

        wp_send_json_success(['unit' => $this->stock->unitWords([$thing])[$thing] ?? '']);
    }

    /** admin-post handler of {@see self::LABEL_RULE}: capability → nonce → validate → the answer; read only. */
    public function labelRule(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error([], 403);
        }

        Acts::ajaxNonce(self::LABEL_RULE);
        $group = absint($_GET['group'] ?? 0);

        if ($group <= 0) {
            wp_send_json_error([], 400);
        }

        wp_send_json_success(['composed' => $this->stock->labelComposedAt($group)]);
    }

    /** admin-post handler for the groups of the tree beside the material search (D-1011): capability → nonce → act. */
    public function thingNodes(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error([], 403);
        }

        Acts::ajaxNonce(self::THING_NODES);

        try {
            wp_send_json_success($this->stock->treeRows());
        } catch (StockError $e) {
            wp_send_json_error(['message' => Messages::of($e)]);
        }
    }

    /** admin-post handler for the things of one group in that tree: capability → nonce → validate → act. */
    public function thingBranch(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error([], 403);
        }

        Acts::ajaxNonce(self::THING_BRANCH);

        try {
            $things  = $this->stock->branchThings(absint($_GET['node'] ?? 0));
            $retired = $this->stock->retiredAmong(array_map(static fn (array $hit): int => (int) $hit['id'], $things));
            // F42 step 2: a group opened in the tree dialog leaves its retired materials out.
            $things  = array_values(array_filter($things, static fn (array $hit): bool => ! isset($retired[(int) $hit['id']])));
            // Live-Check 02.12.: the tree dialog shows «node» beside the material — the group's name, as the search gives it, not its id.
            $tree   = $this->stock->pickerTree();
            $things = array_map(static fn (array $hit): array => ['node' => (string) ($tree[$hit['node']]['name'] ?? '')] + $hit, $things);

            // D-1619: in the one tree dialog a group opened for «Aus Bestand wählen» shows the stocks like the search — only what lies
            // free, each with its places (the same source, freeWhere).
            if (! empty($_GET['where'])) {
                $ids    = array_values(array_filter(array_map(static fn (array $hit): int => (int) $hit['id'], $things)));
                $units  = $this->stock->unitWords($ids);
                $free   = [];
                $where  = $this->freeWhere($ids, absint($_GET['except'] ?? 0), absint($_GET['within'] ?? 0), $units, $free, absint($_GET['for'] ?? 0));
                $things = array_values(array_map(static fn (array $hit): array => $hit + ['quantity' => ListPage::number($free[(int) $hit['id']] ?? 0.0),
                    'unit' => $units[(int) $hit['id']] ?? '', 'places' => $where[(int) $hit['id']] ?? []],
                    array_filter($things, static fn (array $hit): bool => ($where[(int) $hit['id']] ?? []) !== [])));
            }

            wp_send_json_success($things);
        } catch (StockError $e) {
            wp_send_json_error(['message' => Messages::of($e)]);
        }
    }

    /** D-1299: admin-post handler for the lot search of the Ausbuchen chooser: capability → nonce → validate → act. */
    public function lotSearch(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error([], 403);
        }

        Acts::ajaxNonce(self::LOT_SEARCH);

        try {
            wp_send_json_success($this->stock->searchLots(sanitize_text_field(wp_unslash((string) ($_GET['term'] ?? '')))));
        } catch (StockError $e) {
            wp_send_json_error(['message' => Messages::of($e)]);
        }
    }

    /** D-1299: admin-post handler for the lots of one group in the Ausbuchen tree: capability → nonce → validate → act. */
    public function lotBranch(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error([], 403);
        }

        Acts::ajaxNonce(self::LOT_BRANCH);

        try {
            wp_send_json_success($this->stock->branchLots(absint($_GET['node'] ?? 0)));
        } catch (StockError $e) {
            wp_send_json_error(['message' => Messages::of($e)]);
        }
    }

    /** admin-post handler for one order's purchases, fetched when he opens the order: capability → nonce → validate → act. */
    public function positions(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error(['html' => esc_html__('No permission.', 'taxmod-stock')], 403);
        }

        Acts::ajaxNonce(self::POSITIONS);
        $order  = absint($_GET['order'] ?? 0);
        $back   = sanitize_key((string) ($_GET['back'] ?? ''));
        $assign = ! empty($_GET['assign']);
        // Stefan 16.11. «nicht möglich zu sagen dass einzelne teile angekommen sind»: only these purchases ticked.
        $pick   = array_values(array_filter(array_map('absint', explode(',', sanitize_text_field(wp_unslash((string) ($_GET['pick'] ?? '')))))));

        try {
            wp_send_json_success(['html' => $this->receiptPositions($order, $back === InboundPage::BACK ? $back : '', $assign, $pick, sanitize_key((string) ($_GET['stage'] ?? '')))]);
        } catch (StockError $e) {
            wp_send_json_error(['html' => '<div class="notice notice-error inline"><p>' . esc_html(Messages::of($e)) . '</p></div>']);
        }
    }

    /**
     * INF-116, his choice 2026-11-09 «Material schon am Kauf wählen»: the material and place of an order's purchases, kept before it
     * arrives — the receipt's «zuordnen», answered as the message and the form drawn again (D-1203: no reload).
     */
    public function assign(): void
    {
        if (! current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK)) {
            wp_send_json_error(['message' => __('No permission.', 'taxmod-stock')], 403);
        }

        Acts::ajaxNonce(self::ACTION);
        $order = absint($_POST['order'] ?? 0);

        try {
            $this->stock->assignPurchases($order, $this->assignedThings(), $this->assignedPlaces(), $this->newThings(), $this->receiptQuantities(false));
            wp_send_json_success([
                'message' => __('Assignment saved: material and storage place stay, nothing booked in yet.', 'taxmod-stock'),
                'html'    => $this->receiptPositions($order, InboundPage::BACK, true, [], sanitize_key((string) ($_POST['stage'] ?? ''))),
            ]);
        } catch (StockError $e) {
            wp_send_json_error(['message' => Messages::of($e)]);
        }
    }

    /**
     * D-1403: the one bar of a receipt — the bulk choice (place for all, the acts on ticked purchases, taking the receipt back),
     * then saving, booking and the order's own acts, all in one row. The bar stands before the form; its buttons join the form
     * through `form=`, its dialogs' fields too.
     *
     * @param array<int, string> $without open rows without a material, by label ({@see self::withoutMaterial()})
     */
    private function receiptBar(int $order, int $count, string $formId, bool $assign, bool $canClose, bool $canUnbook, string $back, bool $unbookOnly = false, string $search = '', string $pages = '', array $without = []): string
    {
        // F59 (Earth 22.12.): the rows still without a material are named in the dialog — ticked, they are left out.
        $skip = $without === [] ? '' : '<p class="description">' . esc_html(sprintf(
            /* translators: %s: order items as «#id name» */
            __('Not put away while without a material: %s.', 'taxmod-stock'),
            implode(', ', array_map(static fn (int $id, string $label): string => '#' . $id . ' ' . $label, array_keys($without), $without))
        )) . '</p>';
        $place = 'taxmod-stock-place-all-' . $order;
        $body  = self::actForm([['label' => __('Storage place', 'taxmod-stock'), 'control' => $this->stock->placeChooser('fill_location'),
            'hint' => __('Sets the storage place at all ticked order items; it is saved with «Book goods in» or «Save assignment».', 'taxmod-stock')]]);
        $asks  = [];
        $ask   = static fn (string $switch, string $label, string $title, string $text, string $booking, string $submit): array => [$label,
            '<div class="alignleft actions">' . ListPage::dialogAction($switch, $label, $title, $text, 'booking', $booking, $submit, $formId) . '</div>', true];

        if (! $assign && ! $unbookOnly) {
            // D-1411, his word 2026-11-16 «aber keine bulk aktion für we von angeharkten positionen?»: booking is a choice of the bulk bar.
            // D-1440: on «Angekommen» the purchases of all orders; one without a place goes to «Lagerort Wareneingang».
            $asks['taxmod-stock-book-' . $order] = $order > 0
                ? $ask('taxmod-stock-book-' . $order, __('Book goods in …', 'taxmod-stock'), __('Book in ticked', 'taxmod-stock'),
                    '<p>' . esc_html__('The ticked order items are booked in with material, quantity and storage place.', 'taxmod-stock') . '</p>' . $skip . self::allOrNothingTick($formId) . $this->printTick($formId), 'wareneingang', __('Book in', 'taxmod-stock'))
                : $ask('taxmod-stock-book-' . $order, __('Put away ticked …', 'taxmod-stock'), __('Put away ticked', 'taxmod-stock'),
                    '<p>' . esc_html__('The ticked order items are booked in with material, quantity and storage place; without a storage place to the «Goods-in storage place», from there on by transfer.', 'taxmod-stock') . '</p>' . $skip . self::allOrNothingTick($formId) . $this->printTick($formId), 'wareneingang', __('Put away', 'taxmod-stock'));
        }

        if (! $unbookOnly) {
            // Stefan 22.12. (card «Kopieren jetzt, KI nach 1.0»): a similar material copied for the ticked order items.
            if (current_user_can(StockRights::ofKind('kopiezuweisen'))) {
                $asks['taxmod-stock-copy-assign-' . $formId] = [__('Copy similar material …', 'taxmod-stock'), $this->copyThingAsk($formId), true];
            }

            $asks[$place] = [__('Storage place for all …', 'taxmod-stock'), '<div class="alignleft actions">'
                . ListPage::fillAction($place, __('Storage place for all ticked', 'taxmod-stock'), $body, 'location', 'fill_location', __('Apply', 'taxmod-stock')) . '</div>'];

            if ($assign) {
                // Stefan 16.11. «nicht möglich zu sagen dass einzelne teile angekommen sind».
                $asks['taxmod-stock-arrive-' . $order] = $ask('taxmod-stock-arrive-' . $order, __('Arrived …', 'taxmod-stock'), __('Ticked order items arrived', 'taxmod-stock'),
                    '<p>' . esc_html__('The assignment is saved, and exactly the ticked order items are then under «Arrived»; the others stay where they are.', 'taxmod-stock') . '</p>', 'angekommen', __('Arrived', 'taxmod-stock'));
            } else {
                // D-1411: a purchase ticked as arrived by mistake steps back; the others stay. His word 2026-11-18 17:13: the choice says where it goes.
                $asks['taxmod-stock-notarrived-' . $order] = $ask('taxmod-stock-notarrived-' . $order, __('Not arrived …', 'taxmod-stock'), __('Ticked order items: not arrived', 'taxmod-stock'),
                    '<p>' . esc_html__('The ticked order items go back under «Shipped» if the order has a tracking number, otherwise under «Ordered»; the others stay under «Arrived».', 'taxmod-stock') . '</p>', 'nichtangekommen', __('Not arrived', 'taxmod-stock'));
            }
        }

        if (! $unbookOnly) {
            // Earth 2026-12-03 (his word «privat nicht einlagern für den ganzen Kauf»): on «Angekommen» and on the order's own page —
            // every open purchase of this order, or of the orders of the ticked purchases, closed as «privat».
            $asks['taxmod-stock-private-' . $order] = $ask('taxmod-stock-private-' . $order, __('Whole order private …', 'taxmod-stock'), __('Whole order private (do not put away)', 'taxmod-stock'),
                '<p>' . esc_html($order > 0
                    ? __('All open order items of this order are closed as «private» without stock; booked-in ones stay. Back: «Undo do-not-put-away» at the order.', 'taxmod-stock')
                    : __('All open order items of the orders of the ticked order items are closed as «private» without stock; booked-in ones stay. Back: «Undo do-not-put-away» at the order.', 'taxmod-stock')) . '</p>', 'bestellungprivat', __('Private', 'taxmod-stock'));
        }

        if ($canClose) {
            $asks['taxmod-stock-close-all-' . $order] = $ask('taxmod-stock-close-all-' . $order, __('Do not put away …', 'taxmod-stock'), __('Close ticked without stock', 'taxmod-stock'),
                self::actForm([['label' => __('Reason', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Line, 'bulk_reason', self::presetReason(), ['form' => $formId, 'list' => 'taxmod-stock-reasons', 'size' => 40]),
                    'hint' => __('Applies to all ticked order items.', 'taxmod-stock')]]), 'sammelnichteinlagern', __('Do not put away', 'taxmod-stock'));
        }

        // Stefan 22.12. «mehrfach option umbuchen fehlt auch in eingebucht» / «druck bei eingebucht fehlt»: what each row of
        // «Eingebucht» does («Umbuchen», label), for the ticked order items too — the same booking and print way as the row.
        if ($unbookOnly && current_user_can(StockRights::ofKind('eingangsammelumbuchen'))) {
            $asks['taxmod-stock-relocate-all-' . $order] = [__('Transfer to …', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction(
                'taxmod-stock-relocate-all-' . $order,
                __('Transfer to …', 'taxmod-stock'),
                __('Transfer the ticked order items\' lots', 'taxmod-stock'),
                self::actForm([['label' => __('To', 'taxmod-stock'), 'control' => $this->stock->placeChooser('location', 0, $formId, [], [], false, true, __('Target storage place', 'taxmod-stock')),
                    'hint' => __('Transfers each lot of the ticked order items entirely from the place where it lies to the chosen place: one transaction «Transfer», «Cancel booking» at the material\'s transactions takes it back. Lots in a project box or reserved are not moved; transfer them at the lot.', 'taxmod-stock')]]),
                'booking',
                'eingangsammelumbuchen',
                __('Move stock', 'taxmod-stock'),
                $formId
            ) . '</div>', true];
        }

        if ($unbookOnly && current_user_can(StockRights::ofKind('eingangetiketten'))) {
            $asks['taxmod-stock-labels-all-' . $order] = $ask('taxmod-stock-labels-all-' . $order, __('Print labels …', 'taxmod-stock'), __('Print labels of the ticked order items', 'taxmod-stock'),
                '<p>' . esc_html__('Each stock lot of the ticked order items gets its label, as its print rule says (label, printer, copies) — as the print button at the lot. A lot no rule holds for is named.', 'taxmod-stock') . '</p>', 'eingangetiketten', __('Print', 'taxmod-stock'));
        }

        if ($canUnbook) {
            // D-1009 per purchase (D-1400): a purchase whose lot was moved on or used stays and is named.
            $asks['taxmod-stock-unbook-' . $order] = $ask('taxmod-stock-unbook-' . $order, __('Undo goods in …', 'taxmod-stock'), __('Undo goods in', 'taxmod-stock'),
                '<p>' . esc_html($order > 0
                    ? __('Takes the ticked booked order items of this order out of stock again (none ticked: all of the order); an order item whose lot is already transferred or consumed stays and is named.', 'taxmod-stock')
                    : ($unbookOnly
                        ? __('Takes exactly the ticked booked order items out of stock again; the other order items of their orders stay booked. An order item whose lot is already transferred or consumed stays and is named.', 'taxmod-stock')
                        : __('Takes the booked order items of the orders of the ticked order items out of stock again; an order item whose lot is already transferred or consumed stays and is named.', 'taxmod-stock'))) . '</p>', 'wareneingangzurueck', __('Revert', 'taxmod-stock'));
        }

        $buttons = '<div class="alignleft actions">' . Bar::buttons([
            [\Taxmod\Core\Renderer\ControlMarkup::button(\Taxmod\Core\Renderer\Control::saving('booking', 'zuordnen', __('Save assignment', 'taxmod-stock'), __('Save assignment', 'taxmod-stock'), true, $formId))],
            [$back === InboundPage::BACK && $order > 0 ? (new InboundPage(new \TaxmodStock\WordPress\InboundService($this->stock)))->orderActs($order) : ''],
        ]) . '</div>';

        return Bar::bulk(
            'taxmod-stock-receipt-bulk-' . $order,
            self::ACTION,
            [],
            /* translators: %d: number of purchases */
            sprintf(_n('%d order item', '%d order items', $count, 'taxmod-stock'), $count),
            $buttons,
            false,
            $asks,
            $search,
            $pages
        );
    }

    /**
     * D-1375 changed by his choice 2026-12-03 «der Benutzer muss bestätigen, dass das so korrekt ist»: the warning with its tick.
     *
     * @param array<string, mixed>|null $warning
     */
    private static function priceConfirm(int $purchase, ?array $compared, float $limit, bool $refused = false): string
    {
        return $compared === null ? '' : self::priceLive($purchase, $compared, $limit, InboundPage::priceWarning($compared, abs($compared['percent']) <= $limit)
            . '<span class="taxmod-stock-price-ok"' . (abs($compared['percent']) > $limit ? '' : ' hidden') . '><br><label class="taxmod-nowrap">' . ListPage::field(InputKind::Tick, 'price_ok[' . (string) $purchase . ']', '1') . ' ' . esc_html__('Price is right', 'taxmod-stock') . '</label>'
            // e2e 10.12.: a booking refused for this row says so beside the tick it waits for.
            . ($refused ? '<br><strong class="taxmod-error taxmod-stock-price-refused" role="alert">' . esc_html__('Not put away: check the price and tick «Price is right».', 'taxmod-stock') . '</strong>' : '') . '</span>');
    }

    /**
     * Stefan 10.12. «wenn ich die Menge ändere, dann wird 'n Event geschickt … mit 'n bisschen Verzögerung … dass entweder die
     * Nachricht verschwindet oder auftaucht»: what the page needs to weigh the price per piece again as the quantity is typed.
     *
     * @param array{previous_unit: float, unit: float, pack: int, was: float} $compared
     */
    private static function priceLive(int $purchase, array $compared, float $limit, string $inner): string
    {
        $before = ListPage::money($compared['previous_unit'], 'EUR');

        return '<span class="taxmod-stock-price-live" data-purchase="' . esc_attr((string) $purchase) . '"'
            . ' data-unit="' . esc_attr((string) ($compared['unit'] * $compared['pack'])) . '" data-pack="' . esc_attr((string) $compared['pack']) . '"'
            . ' data-was="' . esc_attr((string) $compared['was']) . '" data-before="' . esc_attr((string) $compared['previous_unit']) . '" data-limit="' . esc_attr((string) $limit) . '"'
            /* translators: 1: percent above, 2: the earlier unit price with its currency */
            . ' data-above="' . esc_attr(sprintf(__('%1$s %% above the last order item (%2$s)', 'taxmod-stock'), '{p}', $before)) . '"'
            /* translators: 1: percent below, 2: the earlier unit price with its currency */
            . ' data-below="' . esc_attr(sprintf(__('%1$s %% below the last order item (%2$s)', 'taxmod-stock'), '{p}', $before)) . '">' . $inner . '</span>';
    }

    /**
     * D-1375 changed by his choice 2026-12-03: a purchase whose price is warned of is booked only with «Preis stimmt» ticked.
     *
     * @param list<int> $purchases
     */
    private function requirePriceConfirmed(array $purchases): void
    {
        $open = $this->unconfirmedPrices($purchases);

        if ($open !== []) {
            throw StockError::priceUnconfirmed($open);
        }
    }

    /**
     * D-1375: the purchases whose price is warned of and not confirmed by «Price is right».
     *
     * @param list<int> $purchases
     * @return list<int>
     */
    private function unconfirmedPrices(array $purchases): array
    {
        $confirmed = array_map('absint', array_keys(array_filter((array) ($_POST['price_ok'] ?? []))));

        // Stefan 10.12.: a quantity corrected in the row counts — «10» for «x 10 Stück» brings the price per piece back in line.
        return array_values(array_diff(array_keys((new \TaxmodStock\WordPress\InboundService($this->stock))->priceWarnings($purchases, $this->receiptQuantities())), $confirmed));
    }

    /**
     * @param array<string, array<int, string>> $prices the modeller's words for the prices, per field and purchase
     * @param array<int, array<string, mixed>>  $warned D-1375 warnings per purchase
     */
    private function priceLine(int $purchase, array $prices, array $warned, float $limit): string
    {
        $parts = array_filter([
            ($prices['purchase_unit_price'][$purchase] ?? '') === '' ? '' : __('per piece', 'taxmod-stock') . ' ' . $prices['purchase_unit_price'][$purchase],
            ($prices['purchase_total_price'][$purchase] ?? '') === '' ? '' : __('total', 'taxmod-stock') . ' ' . $prices['purchase_total_price'][$purchase],
        ]);

        $compared = $warned[$purchase] ?? null;

        return ($parts === [] ? '' : '<br><span class="description">' . esc_html(implode(' · ', $parts)) . '</span>')
            . ($compared === null ? '' : self::priceLive($purchase, $compared, $limit, InboundPage::priceWarning($compared, abs($compared['percent']) <= $limit)));
    }

    /**
     * D-1264: the purchases whose picture their material does not hold yet, in one read.
     *
     * @param list<int> $purchases
     * @param array<int, array{model: ?int}> $plan
     * @return array<int, true>
     */
    private function takablePictures(array $purchases, array $plan): array
    {
        $models = array_filter(array_map(static fn (array $row): int => (int) ($row['model'] ?? 0), $plan));
        $held   = $this->stock->picturesOf([...$purchases, ...array_values($models)]);
        $out    = [];

        foreach ($purchases as $purchase) {
            $picture = \TaxmodStock\Core\PurchasePictures::titleOf($held[$purchase] ?? null);

            if ($picture > 0 && isset($models[$purchase]) && ! \TaxmodStock\Core\PurchasePictures::holds($held[$models[$purchase]] ?? ['title' => null, 'pictures' => []], $picture)) {
                $out[$purchase] = true;
            }
        }

        return $out;
    }

    /**
     * The purchases of one order with their thing and place, as one booking form (D-995).
     *
     * @param string $back where the booking returns to: '' the Lager page, {@see InboundPage::BACK} the cockpit (D-1001)
     * @param bool   $assign an order not yet arrived (INF-116): the choice is kept, nothing can be booked
     * @param list<int> $pick the purchases that arrived, ticked alone; empty ticks every purchase with a material
     * @param string    $stage D-1411: the cockpit tab the form stands in — only its purchases; '' every purchase
     */
    private function receiptPositions(int $order, string $back = '', bool $assign = false, array $pick = [], string $stage = ''): string
    {
        $orders = $this->stock->labels('order');

        if (! isset($orders[$order])) {
            throw StockError::nothingToBook();
        }

        $plan   = $this->stock->receiptPlan($order);
        $tab    = \TaxmodStock\Core\InboundStage::tryFrom($stage);
        $one    = $tab === null ? null : ((new \TaxmodStock\WordPress\InboundService($this->stock))->ordersOf([$order])[$order] ?? null);
        $plan   = $one === null ? $plan : array_intersect_key($plan, array_flip($one->purchasesIn($tab, array_keys($plan))));
        $look   = $this->receiptLookups($plan, $assign);
        $first  = $assign ? 'zuordnen' : 'wareneingang';
        $open   = count(array_filter($plan, static fn (array $row): bool => $row['lock'] === null));
        $booked = count(array_filter($plan, static fn (array $row): bool => $row['lock'] === 'received'));
        // His wish 2026-11-09: «bulk funktion platz für alle wählen» — the bar stands before the form, a form holds no form.
        // D-1403, his words 2026-11-16 «wir haben bulk funktionen und du machst zwei buttons dahin», «alles in eine zeile»: every
        // act on ticked purchases is a choice of the bulk bar, and saving, booking and the order's own acts stand beside it.
        $formId = self::receiptFormId($order);
        $html   = $this->receiptBar($order, count($plan), $formId, $assign, $look['closing'] && $open > 0, ! $assign && $booked > 0, $back, without: $this->withoutMaterial($plan, $look))
            . $this->receiptFormStart($formId, $first, $assign)
            . ($assign ? '' : $this->storeAsk($formId))
            . '<input type="hidden" name="order" value="' . esc_attr((string) $order) . '">'
            . ($back === '' ? '' : '<input type="hidden" name="back" value="' . esc_attr($back) . '">')
            . ($tab === null ? '' : '<input type="hidden" name="stage" value="' . esc_attr($tab->value) . '">')
            . $this->receiptHelp($assign, $look['closing'])
            ;
        $rows = $plan === [] ? $this->noItems(5) : '';

        foreach ($plan as $purchase => $row) {
            $rows .= $this->receiptRow($order, (int) $purchase, $row, $look, $assign, $pick, $back, false);
        }

        // G24 (Stefan 21.12.): the modeller's list under the receipt's bar (receiptBar).
        return $html . $this->receiptList($this->receiptColumns(), $rows) . '</form>' . $this->stock->sharedTrees();
    }

    /**
     * D-1440, his word 2026-11-18 11:33: «entweder würde ich alle Positionen unter eine Bestellung erwarten … oder ich zeige gleich
     * die Position … und dann habe ich aber auch oben einmal Mehrfachaktionen über alle Positionen»: the purchases of every order
     * shown, under a line naming their order, in one form with one bar — no second level to open.
     *
     * @param array<int, string> $heads order id → its line, drawn by the caller (escaped)
     * @param string             $stage the cockpit tab: only the purchases standing in it
     * @param \Closure|null      $went  D-1452, on «Eingebucht»: purchase → its escaped cells material, place, date
     * @param string             $search D-1500: the page's search box, on the right of the list's one bar
     * @param list<int>          $only   Stefan 30.12.: just these purchases, without the bar — the order item's own page shows its
     *                                    row as the overview does ({@see InboundPage::purchaseRow()}); a booking goes back there
     * @param string             $return  the page a booking from such a row goes back to
     */
    public function receiptTable(array $heads, string $back, string $stage, ?\Closure $went = null, string $search = '', string $pages = '', array $only = [], string $return = ''): string
    {
        $tab    = \TaxmodStock\Core\InboundStage::tryFrom($stage);
        $orders = $tab === null ? [] : (new \TaxmodStock\WordPress\InboundService($this->stock))->ordersOf(array_keys($heads));
        $plans  = [];

        foreach (array_keys($heads) as $order) {
            $plan           = $this->stock->receiptPlan($order);
            $plans[$order]  = isset($orders[$order]) ? array_intersect_key($plan, array_flip($orders[$order]->purchasesIn($tab, array_keys($plan)))) : $plan;

            // D-1461, his word 2026-11-18 19:00 «bei eingebucht möchte ich diese Position eigentlich nicht mehr sehen»: what was decided
            // on «Angekommen» (privat, nicht eingelagert) is done and stays off «Eingebucht».
            if ($tab === \TaxmodStock\Core\InboundStage::Booked) {
                $plans[$order] = array_filter($plans[$order], static fn (array $row): bool => $row['lock'] === 'received');
            }

            if ($only !== []) {
                $plans[$order] = array_intersect_key($plans[$order], array_flip($only));
            }
        }

        $all    = array_replace([], ...array_values($plans));
        $look   = $this->receiptLookups($all, false);
        $open   = count(array_filter($all, static fn (array $row): bool => $row['lock'] === null));
        $booked = count(array_filter($all, static fn (array $row): bool => $row['lock'] === 'received'));
        $formId = self::receiptFormId(0);
        // D-1452: on «Eingebucht» the booked purchases are ticked for «Wareneingang rückgängig …», the only act there.
        $look['booked_stage'] = $tab === \TaxmodStock\Core\InboundStage::Booked;
        $look['went']         = $went;
        // Stefan 12.12. «am Anfang der Zeile … das Materialbild, und wenn das nicht da ist, das Bestellbild»: on «Eingebucht» the
        // picture is a column of its own in front, the material's (booking gave it the purchase's where it had none, D-1264).
        $look['leading']      = $look['booked_stage'] && ListPage::showsImages() ? $this->leadingPictures($all, $look['thumbs']) : null;
        $html   = ($only !== [] ? '' : ($look['booked_stage'] ? $this->receiptBar(0, count($all), $formId, false, false, $booked > 0, $back, true, $search, $pages)
                : $this->receiptBar(0, count($all), $formId, false, $look['closing'] && $open > 0, $booked > 0, $back, false, $search, $pages, $this->withoutMaterial($all, $look))))
            . $this->receiptFormStart($formId, 'wareneingang', false)
            . ($look['booked_stage'] ? '' : $this->storeAsk($formId))
            . '<input type="hidden" name="multi" value="1">'
            . (($return = self::returnUrl(rawurlencode($return))) === '' ? '' : '<input type="hidden" name="' . self::PURCHASE_RETURN . '" value="' . esc_attr(rawurlencode($return)) . '">')
            . ($back === '' ? '' : '<input type="hidden" name="back" value="' . esc_attr($back) . '">')
            . ($tab === null ? '' : '<input type="hidden" name="stage" value="' . esc_attr($tab->value) . '">')
            . ($look['booked_stage'] || $only !== [] ? '' : $this->receiptHelp(false, $look['closing']))
            // Stefan 07.12. «Rückgängig … öffnet PDF»: on «Eingebucht» each row carries a label button with its own form; inside this
            // form the browser drops that inner <form>, its fields (action = label print) join this one and «Rückgängig» printed.
            // Here the form ends before the table, and the rows' controls name it.
            . ($look['booked_stage'] ? '</form>' : '')
            ;
        $rows = $all === [] ? $this->noItems($look['leading'] !== null ? 7 : 6) : '';

        // D-1448, his word 2026-11-18 17:29: no line per order — every purchase a row, its order in its own column, in the order of the orders.
        $look['heads'] = $heads;

        foreach (array_keys($heads) as $order) {
            foreach ($plans[$order] as $purchase => $row) {
                $rows .= $this->receiptRow($order, (int) $purchase, $row, $look, false, [], $back, true);
            }
        }

        // G24 (Stefan 21.12.): the modeller's list under the receipt's bar (receiptBar).
        $html .= $this->receiptList($this->receiptColumns(true, $look['booked_stage'], $look['leading'] !== null), $rows);

        if ($look['booked_stage']) {
            return $html . $this->stock->sharedTrees();
        }

        return $html . '</form>' . $this->stock->sharedTrees();
    }

    /**
     * Stefan 12.12.: each purchase's leading picture — its material's, else its own.
     *
     * @param array<int, array{model: ?int, lock: ?string}> $plan
     * @param array<int, string>                            $own  purchase → its own thumbnail ({@see receiptLookups()})
     * @return array<int, string> purchase → `<img>` or ''
     */
    private function leadingPictures(array $plan, array $own): array
    {
        $modelOf = array_filter(array_map(static fn (array $row): int => (int) ($row['model'] ?? 0), $plan));
        $thumbs  = ListPage::thumbnails($this->stock->titleImages(array_values(array_unique($modelOf))));
        $out     = [];
        foreach (array_keys($plan) as $purchase) {
            $thing = $modelOf[$purchase] ?? 0;
            // The material's picture opens the material (D-1204, as before beside the material's name).
            $out[$purchase] = ($thumbs[$thing] ?? '') !== ''
                ? '<a class="taxmod-stock-material-pictures" href="' . esc_url(self::thingUrl($thing, 'daten')) . '" title="' . esc_attr(sprintf(__('Open material #%d', 'taxmod-stock'), $thing)) . '">' . $thumbs[$thing] . '</a>'
                : (string) ($own[$purchase] ?? '');
        }

        return $out;
    }

    /** The id of a receipt form: one order's, or with 0 the one of «Angekommen» over all orders (D-1440). */
    private static function receiptFormId(int $order): string
    {
        return $order > 0 ? 'taxmod-stock-receipt-' . $order : 'taxmod-stock-receipt-all';
    }

    /** The receipt form's opening: its id, the booking a plain Enter sends, and the shared reasons for «Nicht einlagern». */
    private function receiptFormStart(string $formId, string $first, bool $assign): string
    {
        // The bar's buttons stand before the form, so a hidden «booking» after them would win: the form takes it from its submitter.
        return str_replace(['<form ', '<input type="hidden" name="booking" value="' . esc_attr($first) . '">'], ['<form id="' . esc_attr($formId) . '"' . ($assign ? ' class="taxmod-stock-assign"' : '') . ' ', ''], $this->formStart($first))
            // ⚠️ *Enter in a reason field must book, not close the first row: the browser presses the first submit button.*
            . '<button type="submit" name="booking" value="' . esc_attr($first) . '" tabindex="-1" aria-hidden="true" class="taxmod-default-submit"></button>'; // G20: unsichtbarer Standardknopf für Enter, Lager
    }

    /** The receipt's explanation, once per page (his finding 2026-11-18: it stood again under every order). */
    private function receiptHelp(bool $assign, bool $closing): string
    {
        return ($closing ? '<datalist id="taxmod-stock-reasons">' . implode('', array_map(static fn (string $r): string => '<option value="' . esc_attr($r) . '">', self::notStockedReasons())) . '</datalist>' : '')
            . ($assign ? '<p>' . esc_html__('Even before arrival, choose the material per order item or create it as «New material» in its group; the fields come from the group. Only the assignment is saved, booking in happens at goods in. What has arrived: tick, then «Arrived …» in the bulk selection.', 'taxmod-stock') . '</p>' : '')
            . ($assign ? '' : '<p>' . esc_html__('The material per order item: suggested is the order item\'s «Model»; «Reset» (arrow) frees the search; «New material» (or a group in the search) creates a new material in the group. The storage place is suggested: the material\'s default storage place, otherwise its group\'s place; used goods from a branch with test after goods in go to the «Storage place for test» if one is set. The material text opens the material like the button «Material». The quantity is the bought count (for goods in packs: packs); when changed, it is written into the order item on booking or saving.', 'taxmod-stock') . '</p>');
    }

    /** With `$withOrder` (D-1448, «Angekommen» over all orders) the first column names each row's order. */
    /** With `$booked` (D-1452, «Eingebucht») the last column is the day it was booked, linked to its lot, instead of the acts. */
    /**
     * The columns of a receipt list for Table::list (G24, Stefan 21.12.: the modeller's table, not a hand-written head).
     *
     * @return list<array{0: string, 1?: string}>
     */
    private function receiptColumns(bool $withOrder = false, bool $booked = false, bool $picture = false): array
    {
        // D-1448, his word 2026-11-18 17:57: «Material ist ja jetzt relativ breit … könnte ja auch ruhig umbrechen» — the purchase gets the room.
        // Sichtprüfung 04.12.: in a card of 816 px the fixed columns must leave «Lagerort» room for its field and tree; the purchase text wraps instead.
        // Earth-e2e 12.12.: the picture column of «Eingebucht» squeezed «Lagerort» to 33 px (its path one letter a line) —
        // there the purchase and material give way and the place keeps a width of its own.
        $buy  = $picture ? '14%' : ($withOrder ? '17%' : '24%');
        $wide = $picture ? '12%' : ($withOrder ? '14%' : '18%');

        return [
            ...($picture ? [[__('Image', 'taxmod-stock'), '52px']] : []),
            ...($withOrder ? [[__('Order', 'taxmod-stock'), '10%']] : []),
            [__('Order item', 'taxmod-stock'), $buy],
            [__('Material', 'taxmod-stock'), $wide],
            [__('Quantity', 'taxmod-stock'), '6em'],
            [__('Storage place', 'taxmod-stock'), $picture ? '16%' : ''],
            // His word 2026-11-01: «buttons immer nach rechts».
            ...($booked ? [[__('Booked in on', 'taxmod-stock'), '8em']] : []),
        ];
    }

    /**
     * A receipt's list: the rows under the one bar drawn by {@see self::receiptBar()}.
     *
     * D-1751 (Stefan 12.12. «mindestens 4 Knöpfe»; Earth-e2e 12.12.: «Eingebucht» 104 px, three squares on two rows): the acts get
     * the room of four squares side by side (4 × 32 px + gaps), as in every list; a fifth goes to a second row.
     *
     * @param list<array{0: string, 1?: string}> $columns
     */
    private function receiptList(array $columns, string $rows): string
    {
        return \Taxmod\WordPress\Admin\Table::list($columns, $rows, '', false, '144px');
    }

    /**
     * What every row of a receipt reads, for all its purchases at once (CD-7) — also across orders on «Wareneingang».
     *
     * @param array<int, array{model: ?int, lock: ?string}> $plan
     * @return array<string, mixed>
     */
    private function receiptLookups(array $plan, bool $assign): array
    {
        $inbound = new \TaxmodStock\WordPress\InboundService($this->stock);

        // Grundlast 30.12. (Earth, «Eingebucht»): each booked row's «Ausbuchen» dialog read its material's name and form alone
        // (prefetchRowFacts with one id, two statements a row). The materials of every booked row are read here, once for the list.
        $this->prefetchRowFacts(array_values(array_filter(array_column(array_filter($plan, static fn (array $row): bool => $row['lock'] === 'received'), 'model'))));

        return [
            'labels'    => $this->stock->labels('purchase'),
            'about'     => $this->purchaseAbout(array_keys($plan)),
            'models'    => $this->stock->recordLabels(array_values(array_filter(array_column($plan, 'model')))),
            'where'     => $this->stock->receiptLocations($plan),
            // D-1360: each row's chooser shows its material's Standard-Lagerorte on top.
            'preferred' => $this->stock->standardPlaces(array_values(array_filter(array_column($plan, 'model')))),
            // His wish 2026-11-14: «wenn es ein Bild zu der Position gibt, dann würde ich das gerne sehen. Vielleicht ganz vorne» —
            // the purchase's picture in front of its name, all of them in one read (CD-7).
            'thumbs'    => ListPage::thumbnails($this->stock->titleImages(array_keys($plan))),
            'closing'   => $this->stock->canCloseWithoutStock(),
            // Stefan 16.11. «keine einstellmöglichkeiten?»: a booked purchase says where its lots lie.
            'lying'     => $this->stock->placesOfPurchases(array_keys(array_filter($plan, static fn (array $row): bool => $row['lock'] === 'received'))),
            'bought'    => $this->stock->table('purchase'),
            'amount'    => $this->stock->structure()->field('purchase_quantity'),
            // Stefan 16.11. «bei versendet sind wieder zwei tabellen … eine bitte nur mit beiden funktionen»: before arrival this
            // one table also carries what the purchase list showed — the prices with their warning (D-1375) and «Bild übernehmen» (D-1264).
            'prices'    => $assign ? $this->stock->fieldWords(array_keys($plan), ['purchase_unit_price', 'purchase_total_price']) : [],
            'inbound'   => $inbound,
            // D-1375 changed by his choice 2026-12-03: the warning also stands where a purchase is booked, and booking waits for «Preis stimmt».
            'warned'    => $inbound->priceComparisons(array_keys($plan)),
            'limit'     => (float) $this->stock->priceWarnPercent(),
            // Stage 2.0 item B2 (provisional): hints only, the booking never waits for them.
            'hints'     => $inbound->plausibilityHints(array_keys($plan)),
            // e2e 10.12.: the purchases whose booking just waited for «Preis stimmt».
            'refused'   => array_flip((array) (get_transient(self::PRICE_REFUSED . get_current_user_id()) ?: [])),
            'takable'   => $assign ? $this->takablePictures(array_keys($plan), $plan) : [],
            // D-1440: where «Einlagern» of a row without a place puts it.
            'arrival'   => $this->stock->receiptInbound(),
            // N25 (2.0, assumption): a board line without material proposes the bare board of the revision it names.
            'boards'    => $this->stock->boardProposals(array_intersect_key($this->stock->labels('purchase'), array_filter($plan, static fn (array $row): bool => $row['model'] === null && $row['lock'] === null))),
        ];
    }

    /**
     * One purchase of a receipt as a row. On «Wareneingang» ($multi, D-1440) the row names its order for the handler and
     * has its own «Einlagern».
     *
     * @param array{model: ?int, lock: ?string} $row
     * @param array<string, mixed>               $look {@see receiptLookups()}
     * @param list<int>                          $pick
     */
    private function receiptRow(int $order, int $purchase, array $row, array $look, bool $assign, array $pick, string $back, bool $multi): string
    {
        $lock     = $row['lock'];
        $model    = $row['model'];
        $models   = $look['models'];
        $quantity = (string) $look['bought']->first($purchase, $look['amount']);
        $pack     = $this->stock->receiptPack($purchase, $order, $model);
        // His finding 2026-11-18 17:35 «machen wir jetzt button gößen bingo»: one size, one per line, right-aligned.
        // D-1451, his word 17:57 «Icons … für Einlagern, Material, nicht einlagern … 3 Quadrate»: equal squares in one line, the word as tooltip.
        // His finding 18:24 «wieder unterschiedliche Größen»: framed squares of one size, the modeller's row-act container (D-1451).
        // Stefan 22.12. («Knöpfe verteilt»): the receipt's acts in one line (taxmod-stock-receipt-acts, logistics-shell.css).
        $actions  = static fn (string $buttons): string => '<td class="taxmod-stock-receipt-acts"><span class="taxmod-stock-row-actions taxmod-row-actions">' . $buttons . '</span></td>';
        // The row's choosers name their form, so they can share their tree with the other rows ({@see StockService::sharedTrees()}).
        $formId   = self::receiptFormId($multi ? 0 : $order);
        // On «Eingebucht» the rows stand outside the form ({@see self::receiptTable()}); their controls name it.
        $outside  = $multi && ($look['booked_stage'] ?? false);
        $html     = '<tr id="taxmod-stock-purchase-' . esc_attr((string) $purchase) . '"' . ($multi ? ' data-order="' . esc_attr((string) $order) . '"' : '') . '><th scope="row" class="check-column"><input type="checkbox" name="purchases[]" value="' . esc_attr((string) $purchase) . '"' . ($outside ? ' form="' . esc_attr($formId) . '"' : '')
            . ($lock === null && $model !== null && ! $assign && ! $multi && ($pick === [] || in_array($purchase, $pick, true)) ? ' checked' : '') . ($lock === null || ($lock === 'received' && ($look['booked_stage'] ?? false)) ? '' : ' disabled') . '>'
            . ($multi ? '<input type="hidden" name="order_of[' . esc_attr((string) $purchase) . ']" value="' . esc_attr((string) $order) . '"' . ($outside ? ' form="' . esc_attr($formId) . '"' : '') . '>' : '') . '</th>'
            . (($look['leading'] ?? null) === null ? '' : '<td>' . ($look['leading'][$purchase] ?? '') . '</td>')
            . ($multi ? '<td>' . ($look['heads'][$order] ?? esc_html('#' . $order)) . '</td>' : '')
            . '<td>' . (($look['leading'] ?? null) !== null || ($look['thumbs'][$purchase] ?? '') === '' ? '' : '<span class="taxmod-pictures-beside">' . $look['thumbs'][$purchase] . '</span>')
            // Stefan 30.12.: «intern» the order item's page, «Lieferant» its article at the platform ({@see TwoWayCell}).
            . TwoWayCell::purchase($look['inbound'], $purchase, $order, (string) ($look['labels'][$purchase] ?? ''), $this->stock->structure()->hasField('purchase_number') ? trim((string) ($look['bought']->first($purchase, $this->stock->structure()->field('purchase_number')) ?? '')) : '')
            . ($lock === null ? '' : ' <em>(' . esc_html(Messages::lockReason($lock)) . ')</em>')
            . ($assign ? InboundPage::purchaseFacts($look['inbound'], $look['bought'], $order, $purchase, false) . $this->priceLine($purchase, $look['prices'], $look['warned'], $look['limit'])
                : (($look['about'][$purchase] ?? '') === '' ? '' : '<br><span class="description">' . esc_html($look['about'][$purchase]) . '</span>')
                    . ($lock === null ? self::priceConfirm($purchase, $look['warned'][$purchase] ?? null, $look['limit'], isset($look['refused'][$purchase])) : ''))
            . ($lock === null ? InboundPage::plausibilityHints($look['hints'][$purchase] ?? []) : '') . '</td>';

        if ($lock !== null) {
            // Concept R3: a lot purchase is told apart first; its parts are then received like any purchase.
            $split = $lock === 'purchase_undetermined'
                // His finding 2026-11-19 20:51 «buttons aufteilen braucht ein button»: a square of the row's size, the word as tooltip (D-1451).
                ? ListPage::iconLink('screenoptions', __('Split up', 'taxmod-stock'), add_query_arg(array_filter(['page' => self::PAGE, 'tab' => 'wareneingang', 'order' => $order, 'split' => $purchase, 'back' => $back]), admin_url('admin.php')))
                : '';
            // D-1058: a purchase closed without stock shows its reason and can be taken back.
            $again = match (true) {
                // His word 2026-11-18 18:41 «der Button zurücknehmen und dafür lässt sich bestimmt ein Icon finden» (D-1451 squares).
                $lock === 'not_stocked' => $this->iconOrWordButton('ICON_UNDO', __('Undo', 'taxmod-stock'), 'einlagern-' . $purchase),
                // A lot purchase that never goes into stock needs no splitting first.
                $lock === 'purchase_undetermined' && $look['closing'] => $this->closeControls($purchase),
                default => '',
            };

            // D-1452, his wish 2026-11-09: once booked, where it went — material, place and day, each linked (as in the order view before).
            if ($lock === 'received' && ($look['went'] ?? null) instanceof \Closure) {
                $cells = ($look['went'])($purchase);
                // His word 2026-11-29 «konsistenz des ganzen we»: «Rückgängig» per position as in the bulk bar.
                $undo  = $this->iconOrWordButton('ICON_UNDO', __('Revert', 'taxmod-stock'), 'wareneingangzurueck-' . $purchase, form: $formId);

                // Stefan 03.12.: the day alone in its column, the icons side by side in the action column (D-1668, tabelle-entwurf).
                return $html . '<td>' . $cells['material'] . '</td><td>' . esc_html($quantity) . '</td><td>' . $cells['place'] . '</td><td>' . $cells['date'] . '</td>'
                    . $actions(trim(($cells['actions'] ?? '') . ' ' . $this->relocateDialog($purchase, $formId) . $this->receivedBookOut($purchase) . $undo)) . '</tr>';
            }

            return $html . '<td>' . ($model === null ? esc_html('—') : $this->materialLink($purchase, $model, '#' . $model . ' · ' . ($models[$model] ?? ''))) . '</td>'
                . '<td>' . esc_html($quantity) . '</td>'
                . '<td>' . ($lock === 'not_stocked' ? esc_html($this->stock->notStockedReason($purchase)) : esc_html(implode(', ', $look['lying'][$purchase] ?? []))) . '</td>'
                // Live-Check 43: a lot or a purchase without material steps forward and back like the bookable ones.
                . $actions(($model === null ? '' : $this->materialDialog($purchase, $model, (string) ($models[$model] ?? ''))) . $split . ' ' . $again
                    . (in_array($lock, ['purchase_undetermined', 'purchase_without_thing'], true) ? $this->arrivedButton($assign, $purchase) . $this->notArrivedButton($assign, $purchase) : '')) . '</tr>';
        }

        // D-1440, his word 2026-11-18 11:33: «Und hier müsst ihr dann einen Einlagern geben. Und wenn kein Lagerort angegeben ist,
        // dann wird es in den Wareneingang gelegt.» Without that place set and none proposed, the button says what is missing.
        $proposed = (int) ($look['where'][$purchase] ?? 0);
        // His finding 2026-11-18 17:19: «Einlagern» per row in the order's own view too, not only in the overview; never while assigning («Versendet»).
        // F59 (Earth 22.12.): without a material «Put away» stays grey and says what is missing, until one is chosen in the row.
        $store    = $assign ? '' : ($look['arrival'] > 0 || $proposed > 0
            ? $this->storeRowButton($purchase, $model === null, $formId) . ' '
            : $this->iconOrWordButton('ICON_STORE', __('Put away', 'taxmod-stock'), '', true, __('Without a storage place «Put away» needs the «Goods-in storage place» in the settings.', 'taxmod-stock')) . ' ');

        // The modeller's own record chooser on the purchase's «Modell» (his word 2026-10-28: «eigentlich haben wir doch den tax chooser»).
        // Stefan 22.12. («Knöpfe verteilt»): field and its squares in one line; the chooser's own «+» opens «Neues Material», the
        // dialog's second opener is hidden (taxmod-stock-receipt-material, logistics-shell.css).
        return $html . '<td class="taxmod-stock-receipt-material"><input type="hidden" name="model[' . esc_attr((string) $purchase) . ']" value="' . esc_attr((string) ($model ?? '')) . '">'
            // His word 2026-12-03 «das plus für neues material sollte auch beim material stehen»: the «+» beside the chooser it fills.
            // D-1684 (his word 03.12. «funktionsfeld für material … mit anlegen und ansehen»): field · create · view in one line.
            . $this->referenceField(
                // Stefan 20.12.: the tree's «anlegen» opens the same «Neues Material» as the square beside it, group chosen there.
                $this->recordPicker('thing[' . $purchase . ']', $model, $model === null ? '' : ($models[$model] ?? '#' . $model), $purchase, '', true, true, ['mask' => 'taxmod-stock-new-' . $purchase, 'mask-name' => 'newname[' . $purchase . ']']),
                // Prüftor 03.12. (Earth): «Neues Material» on a row with a material too — V1 field · tree · create · view.
                $this->newThingDialog($purchase, $formId, $outside),
                // Sichtprüfung 03.12.: the page's one «view» shows on a chosen material too, so no row draws a second (D-1684 V3).
                '',
                'thing[' . $purchase . ']'
            ) . $this->boardHint($look['boards'][$purchase] ?? []) . '</td>'
            // His wish 2026-11-05: «Menge 1, geliefert wurden 40» — the quantity is corrected here, not in the purchase.
            // Stefan 22.12. «schöner wäre, wenn die richtige Menge da erscheinen würde»: the field shows the pieces that go in, the
            // line below what they are counted from; no tick. A number typed over it is pieces ({@see StockService::typedPieces()}).
            . '<td>' . ListPage::field(InputKind::Number, 'quantity[' . (string) $purchase . ']', $pack->converts() ? DecimalText::stored($pack->drawn((float) $quantity)) : $quantity, ['min' => '0', 'step' => 'any'])
                . $this->packHint($pack, (float) $quantity) . '</td>'
            // The place the server proposed, so the page can tell it from one he chose in the row (D-1361).
            . '<td class="taxmod-stock-receipt-place" data-drawn="' . esc_attr((string) $proposed) . '">' . $this->stock->placeChooser('location[' . $purchase . ']', $proposed, $formId, [], $model === null ? [] : ($look['preferred'][$model] ?? []), false, true) . '</td>'
            . $actions($store . ($assign ? '' : $this->setLink($order, $purchase, $back)) . $this->arrivedButton($assign, $purchase) . $this->notArrivedButton($assign, $purchase) . ($model === null ? '' : $this->materialDialog($purchase, $model, (string) ($models[$model] ?? ''))) . ($look['closing'] ? $this->closeControls($purchase) : '')
                // His word 2026-11-29 «bilder übernehmen hat kein icon»: a square like the others, the word as tooltip (D-1451).
                . (isset($look['takable'][$purchase]) ? ListPage::iconButton('format-image', __('Take over image', 'taxmod-stock'), name: 'booking', value: 'bilduebernehmen-' . $purchase) : '')) . '</tr>';
    }

    /**
     * Stefan 30.12. («beim Einlagern … nicht die Frage nach dem Druck»): the row's «Put away» asks as «Put away ticked …» does.
     * Prüftor 30.12. (Earth r65, 8236 bytes a row): not a dialog per row — assets/store-ask.js opens the form's one question
     * ({@see self::storeAsk()}, id «taxmod-stock-store-ask-<form id>») for the row's button; without the script, or without a print
     * service, the button books straight away as before.
     */
    private function storeRowButton(int $purchase, bool $withoutMaterial, string $formId): string
    {
        $word = $withoutMaterial ? __('Put away — choose a material first', 'taxmod-stock') : __('Put away', 'taxmod-stock');

        // Inside the receipt form already: no `form=`, and nothing extra per row — store-ask.js finds the question by the form's id
        // (bytes per row, inbound-check ceiling).
        return $this->iconOrWordButton('ICON_STORE', $word, 'positioneinlagern-' . $purchase, true, needs: $withoutMaterial ? 'thing[' . $purchase . ']' : '');
    }

    /** The tick of the shared «Put away» question: read only for the row's booking, never for «Put away ticked …». */
    private const STORE_PRINT = 'print_store';

    private static function storeAskId(string $formId): string
    {
        return 'taxmod-stock-store-ask-' . $formId;
    }

    /**
     * The one «Put away» question of a receipt form, with the print tick; its opener is hidden — the rows open it
     * (assets/store-ask.js), which sets the confirm button to the row's booking and clears the tick. '' without a print service.
     */
    private function storeAsk(string $formId): string
    {
        $tick = $this->printTick($formId, self::STORE_PRINT);

        if ($tick === '') {
            return '';
        }

        self::enqueueStoreAsk();

        return '<span class="taxmod-stock-store-ask">' . ListPage::dialogAction(self::storeAskId($formId), __('Put away', 'taxmod-stock'), __('Put away', 'taxmod-stock'),
            '<p>' . esc_html__('The order item is booked in with material, quantity and storage place; without a storage place to the «Goods-in storage place», from there on by transfer.', 'taxmod-stock') . '</p>' . $tick,
            'booking', 'positioneinlagern', __('Put away', 'taxmod-stock'), $formId) . '</span>';
    }

    /**
     * assets/store-ask.js on the page. Earth r68 (30.12.): the receipt of an order's details under «Angekommen» is loaded
     * afterwards (admin-post), where an enqueue reaches no page — so {@see script()} with a receipt enqueues it as well.
     */
    private static function enqueueStoreAsk(): void
    {
        wp_enqueue_script('taxmod-stock-store-ask', plugins_url('assets/store-ask.js', dirname(__DIR__, 3) . '/wp_tax_stock.php'), [], (string) TAXMOD_STOCK_VERSION, true);
    }

    /**
     * N25 (2.0, assumption): the bare boards a board line's name points to, each linked — a proposal under the chooser, never set
     * by itself; with several revisions all of them.
     *
     * @param list<array{thing: int, revision: int, label: string}> $boards
     */
    private function boardHint(array $boards): string
    {
        if ($boards === []) {
            return '';
        }

        $links = array_map(static fn (array $b): string => \Taxmod\WordPress\Admin\Link::to(self::thingUrl($b['thing'], 'daten'), '#' . $b['thing'] . ' · ' . $b['label']), $boards);

        /* translators: %s: the proposed bare board materials, linked */
        return '<br><span class="description">' . sprintf(esc_html__('Proposal (board revision): %s', 'taxmod-stock'), implode(', ', $links)) . '</span>';
    }

    /**
     * D-1646: what the receipt does with the row's packs — converted by its source, or why not («nie still geraten»). Stefan 22.12.:
     * the field shows the pieces; this line says what they are counted from («1 × 10 Stück je Packung»), without a tick.
     */
    private function packHint(SourcePack $pack, float $bought = 0.0): string
    {
        $packs = ListPage::number($bought);
        $text  = match ($pack->missing) {
            '' => $pack->converts()
                ? ($pack->fromText
                    /* translators: 1: packs the order item holds, 2: pieces in one pack, read from the purchase's own words */
                    ? sprintf(__('%1$s × %2$d pcs per pack (from item text)', 'taxmod-stock'), $packs, $pack->factor)
                    /* translators: 1: packs the order item holds, 2: pieces in one pack, from the purchase's source */
                    : sprintf(__('%1$s × %2$d pcs per pack (source)', 'taxmod-stock'), $packs, $pack->factor)) : '',
            SourcePack::SEVERAL_SOURCES => __('Several matching sources: not converted to pieces', 'taxmod-stock'),
            SourcePack::NO_CONTENT      => __('Source without pack content: not converted to pieces', 'taxmod-stock'),
            SourcePack::NOT_WHOLE       => __('Pack content not a whole number: not converted to pieces', 'taxmod-stock'),
            SourcePack::FROM_DEMAND, SourcePack::TYPED_PIECES => '',
            SourcePack::IN_PIECES       => __('Already counted in pieces', 'taxmod-stock'),
            /* translators: %d: pieces in one bought unit of the material, e.g. 40 pins of a strip */
            SourcePack::NOT_WHOLE_UNITS => sprintf(__('Pack content not a multiple of %d: counted as whole strips', 'taxmod-stock'), $pack->unit),
            default                     => __('No source for supplier and item number: not converted to pieces', 'taxmod-stock'),
        };

        return $text === '' ? '' : '<br><span class="description taxmod-stock-pack-hint">' . esc_html($text) . '</span>';
    }

    /**
     * Design 2 and D-1030: every place in its tree with what lies there; with `$edit` the structure page, where places
     * are created and hung elsewhere — a box moves with its content.
     */
    private function locationList(bool $edit): string
    {
        $s      = $this->stock->structure();
        $tree   = $this->stock->locationTree();
        $things = $this->stock->things()->all();
        $rows   = LocationStock::of($s, $this->stock->table('lot'), $this->stock->ledger(), $this->stock->places());
        $flags  = $this->stock->reservedPlaces();
        $body   = '';

        foreach ($tree->ordered() as [$place, $depth]) {
            $row   = $rows[$place] ?? ['lots' => 0, 'things' => []];
            $all   = array_sum(array_map(static fn (int $p): int => $rows[$p]['lots'] ?? 0, $tree->withAllBelow($place)));
            $links = array_map(fn (int $thing): string => \Taxmod\WordPress\Admin\Link::to($this->thingUrl($thing, 'bestand'), $things[$thing] ?? '#' . $thing), $row['things']);
            $name  = str_repeat('— ', $depth) . '<strong>' . esc_html((string) (array_reverse(explode(' › ', $tree->pathOf($place)))[0])) . '</strong>'
                . ($tree->isMovable($place) ? ' <span class="description">(' . esc_html__('movable', 'taxmod-stock') . ')</span>' : '')
                . $this->reservedMark($place, $flags);
            $project = $tree->projectOf($place);
            $extra   = $edit
                ? $this->stock->placeChooser('parent[' . $place . ']', $tree->parentOf($place), '', [$place]) . ' '
                    . ListPage::iconButton('randomize', __('Re-hang', 'taxmod-stock'), '', 'booking', 'umhaengen-' . $place) . ' '
                    // His wish 2026-11-11: no way out of the Logistik into the modeller — the place's own view has the record editor.
                    . ListPage::iconButton(ListPage::ICON_EDIT, __('Edit', 'taxmod-stock'), add_query_arg(['page' => self::PAGE, 'tab' => 'lagerstruktur', 'ort' => $place], admin_url('admin.php'))) . ' '
                    . $this->reserveDialog($place, $flags->isMarkedForProduction($place), $all)
                : implode(', ', $links);
            $body .= '<tr><th scope="row" class="check-column"></th><td>' . $name . '</td><td>' . esc_html($project ?? '') . '</td>'
                . '<td>' . esc_html((string) $row['lots']) . ($all > $row['lots'] ? ' <span class="description">(' . esc_html(sprintf(
                    /* translators: %d: lots in this place and everything inside it */
                    __('with content %d', 'taxmod-stock'),
                    $all
                )) . ')</span>' : '') . '</td><td>' . $extra . '</td><td></td></tr>';
        }

        if (isset($rows[0])) {
            $body .= '<tr><th scope="row" class="check-column"></th><td><em>' . esc_html__('without storage place', 'taxmod-stock') . '</em></td><td></td><td>' . esc_html((string) $rows[0]['lots']) . '</td><td>'
                . implode(', ', array_map(fn (int $thing): string => \Taxmod\WordPress\Admin\Link::to($this->thingUrl($thing, 'bestand'), $things[$thing] ?? '#' . $thing), $rows[0]['things'])) . '</td><td></td></tr>';
        }

        $table = \Taxmod\WordPress\Admin\Table::list([[__('Storage place', 'taxmod-stock'), '22em'], [__('Project', 'taxmod-stock'), '9em'], [__('Lot', 'taxmod-stock'), '8em'],
            [$edit ? __('Lies in', 'taxmod-stock') : __('What lies there', 'taxmod-stock'), '']], $body === '' ? $this->noItems(5) : $body);

        if (! $edit) {
            $structure = add_query_arg(['page' => self::PAGE, 'tab' => 'lagerstruktur'], admin_url('admin.php'));

            // His word 2026-11-14: the bar above the list as on every other list (count, filter, group by).
            $count = sprintf(/* translators: %d: number of places */ _n('%d storage place', '%d storage places', count($rows), 'taxmod-stock'), count($rows));

            return '<p>' . esc_html__('Each storage place with the lots that have stock there; a box belongs with everything in it to its project.', 'taxmod-stock')
                . ' ' . \Taxmod\WordPress\Admin\Link::to($structure, __('Edit stock structure', 'taxmod-stock')) . '</p>'
                . Bar::bulk(self::PLACE_FORM, self::ACTION, [], $count, '', false) . $table;
        }

        if (! $s->hasField('location_parent')) {
            return '<div class="notice notice-warning inline"><p>' . esc_html__('The place tree needs the field «Parent place» at the storage places (fields.location_parent in the stock structure).', 'taxmod-stock') . '</p></div>' . $table;
        }

        $projects = $this->stock->projects();

        return $this->formStart('lagerstruktur')
            // Enter in the name field creates the place: the first submit button of a form is its default, and the rows'
            // buttons (Umhängen, the flag's dialog) come before the one of «Neuer Lagerort».
            . '<button type="submit" name="booking" value="ort" tabindex="-1" aria-hidden="true" class="taxmod-default-submit"></button>' // G20: unsichtbarer Standardknopf für Enter, Lager
            . '<p>' . esc_html__('Places are a tree: stock → area → place. Boxes and cartons are movable places; «Re-hang» moves them with their content.', 'taxmod-stock') . '</p>'
            . $table
            . Screen::title(__('New storage place', 'taxmod-stock')) . '<div class="taxmod-space-y-1em">'
            . '<label>' . esc_html__('Name', 'taxmod-stock') . ' ' . ListPage::field(InputKind::Line, 'name', '', ['size' => 20]) . '</label> '
            . '<span>' . esc_html__('lies in', 'taxmod-stock') . ' ' . $this->stock->placeChooser('new_parent') . ' <span class="description">' . esc_html__('empty: top level', 'taxmod-stock') . '</span></span> '
            . '<label>' . ListPage::field(InputKind::Tick, 'movable', '1') . ' ' . esc_html__('movable (box, carton)', 'taxmod-stock') . '</label> '
            . ($s->hasField('location_reserved') ? '<label>' . ListPage::field(InputKind::Tick, 'reserved', '1') . ' ' . esc_html__('reserved for production', 'taxmod-stock') . '</label> ' : '')
            . ($projects === [] ? '' : '<label>' . esc_html__('Project', 'taxmod-stock') . ' ' . SelectMarkup::of('project', $projects, nothingWord: '—') . '</label> ')
            . self::placePrintTick()
            . ListPage::button(__('Create', 'taxmod-stock'), '', true, 'booking', 'ort') . '</div></form>';
    }

    /**
     * D-1090: the places as the modeller's tree, the chosen place on its own — in the structure its data and actions, in
     * «Lagerorte» what lies there and below. A modeller without the tree on the page keeps the table.
     *
     * F21 (BAU-1), Stefan 17.12.2026: «Baumübersicht statt Liste» as on Stammdaten › Materialgruppen (D-1610, D-1704) — without a
     * place the tree takes the whole width, a click opens the place over the whole width, «Zurück zum Baum» leads back; no tree
     * in the left column any more. The tree keeps its open branches per user (`ListPage::sideTree()`).
     */
    private function locationSplit(bool $edit): string
    {
        $tab   = $edit ? 'lagerstruktur' : 'lagerorte';
        $tree  = $this->stock->locationTree();
        $rows  = LocationStock::of($this->stock->structure(), $this->stock->table('lot'), $this->stock->ledger(), $this->stock->places());
        $place = absint($_GET['ort'] ?? 0);
        $place = $this->stock->table('location')->has($place) ? $place : 0;

        if ($place > 0) {
            // F52 (Stefan 19.12.): «Zurück zum Baum» lands on the place it came from — chosen and in view in the tree.
            // Stefan 21.12. «gleiche Darstellung = gleicher Baustein»: an opened place is the modeller's record page (D-1665).
            return $edit ? $this->placeDetails($place, $tree, $rows) : $this->placeStock($place, $tree);
        }

        $last = absint($_GET['zuletzt'] ?? 0);
        $left = $this->placeTree($tab, $this->stock->table('location')->has($last) ? $last : 0, $tree, $rows);

        if ($left === '') {
            return $this->locationList($edit);
        }

        // Stefan 21.12. «gleiche Darstellung = gleicher Baustein»: the dialog's second opener is the modeller's, not a hand-made label.
        $newPlace = $edit ? ListPage::dialogOpener('taxmod-stock-new-place-0', __('New storage place', 'taxmod-stock'), ListPage::ICON_NEW) : '';
        $top      = $edit ? '<div class="taxmod-stock-places-top" data-taxmod-drop-record="0">' . esc_html__('— top level —', 'taxmod-stock') . '</div>' : '';

        return $this->treeOverview(self::PLACE_TREE, __('Storage places', 'taxmod-stock'), $top . $left, $newPlace,
                $edit ? __('Click a place to open it. Places and lots can be dragged onto a place in the tree.', 'taxmod-stock') : __('Click a place to see what lies there and below.', 'taxmod-stock'))
            // Stefan 07.12.2026: «Platzbestand» without a place opens on what is still to be counted — under the tree.
            . ($edit ? '<div class="taxmod-stock-drop-dialogs">' . $this->newPlaceDialog(0, $tab) . '</div>' : $this->inventoryOpenSection() . $this->unplacedStock($rows))
            . $this->dropDialogs($tab, 0, $tree);
    }

    /**
     * F21 (BAU-1): the one tree of a page over the whole width (D-1610 «Baumübersicht»), drawn by the modeller's side-tree block —
     * title, the page's buttons, «Expand all», «Collapse all», the open branches kept per user.
     */
    public static function treeOverview(string $name, string $title, string $chooser, string $buttons = '', string $hint = ''): string
    {
        return ($hint === '' ? '' : '<p class="description">' . esc_html($hint) . '</p>')
            . '<div class="taxmod-card taxmod-stock-tree-overview">' . ListPage::sideTree($name, $title, $chooser, $buttons, 'taxmod-stock-places') . '</div>';
    }

    /** The script that leaves a question dialog alone on the page (G3, D-1068: no script in the page). */
    private static function enqueueDialogAlone(): void
    {
        wp_enqueue_script('taxmod-stock-dialog-alone', plugins_url('assets/dialog-alone.js', dirname(__DIR__, 3) . '/wp_tax_stock.php'), [], (string) TAXMOD_STOCK_VERSION, true);
    }

    /** F21 (BAU-1): «Zurück zum Baum» above an opened entry, as on Stammdaten › Materialgruppen (D-1704). */
    public static function backToTree(string $url): string
    {
        return '<div class="taxmod-record-bar taxmod-tree-back">' . ListPage::button(__('Back to the tree', 'taxmod-stock'), $url, icon: 'arrow-left-alt2') . '</div>';
    }

    /**
     * D-1090: the tree itself — the modeller's record tree on the page; a click opens a place, places and lots drop on it.
     *
     * @param array<int, array{name: string, lots: int, things: list<int>}> $rows
     */
    private function placeTree(string $tab, int $chosen, LocationTree $tree, array $rows): string
    {
        $s = $this->stock->structure();

        if (! $s->hasField('location_parent')) {
            return '';
        }

        $suffix = [];

        foreach (array_keys($this->stock->places()) as $place) {
            $all = array_sum(array_map(static fn (int $p): int => $rows[$p]['lots'] ?? 0, $tree->withAllBelow($place)));

            if ($all > 0) {
                $suffix[$place] = '(' . $all . ')';
            }
        }

        // F42 rest (2.0): archived places leave the stock tree; the structure shows them, marked.
        $retired = $this->stock->retiredPlaces();

        foreach ($tab === 'lagerstruktur' ? array_keys($retired) : [] as $place) {
            $suffix[$place] = trim(($suffix[$place] ?? '') . ' ' . __('(archived)', 'taxmod-stock'));
        }

        return (string) apply_filters('taxmod_record_chooser', '', [
            'name'         => 'taxmod_stock_place',
            'node'         => $s->node('location'),
            'parent_field' => $s->field('location_parent'),
            'label_field'  => $this->stock->placeWords(),
            'preselected'  => $chosen > 0 ? $chosen : null,
            'inline'       => true,
            // His report 2026-11-16 «er scrollt nur ganz nach unten»: the modeller puts a page back at the offset of the page
            // before; an anchor goes first (D-788), so a chosen place opens at the top.
            'pick_url'     => add_query_arg(['page' => self::PAGE, 'tab' => $tab, 'ort' => '{id}'], admin_url('admin.php')) . '#wpbody',
            'drag'         => true,
            'suffix'       => $suffix,
            'exclude'      => $tab === 'lagerstruktur' ? [] : array_keys($retired),
            // D-1095: the places' own order among their siblings; with the field a drop above or below a row reorders.
            'rank'         => array_filter(array_map(static fn (int $id): ?int => $tree->orderOf($id), array_combine(array_keys($this->stock->places()), array_keys($this->stock->places()))), static fn (?int $rank): bool => $rank !== null),
            'rank_drop'    => $s->hasField('location_order'),
            'row_actions'  => $tab === 'lagerstruktur' ? $this->placeRowActions() : [],
        ]);
    }

    /**
     * F50 (Stefan 19.12. «Unterort anlegen und so weiter als Button hinter jedem Knoten»): behind every place of the tree its acts,
     * each opening the place's own dialog on its layout page; only what the user may do.
     *
     * @return list<array{icon: string, label: string, url: string}>
     */
    private function placeRowActions(): array
    {
        $at = static fn (string $dialog): string => add_query_arg(['page' => self::PAGE, 'tab' => 'lagerstruktur', 'ort' => '{id}', 'taxmod_dialog' => $dialog . '{id}'], admin_url('admin.php'));

        return array_values(array_filter([
            current_user_can(StockRights::ofKind('ort')) ? ['icon' => 'plus-alt2', 'label' => __('New sub-place', 'taxmod-stock'), 'url' => $at('taxmod-stock-new-place-')] : null,
            current_user_can(StockRights::ofKind('lagerstruktur')) ? ['icon' => 'move', 'label' => __('Move', 'taxmod-stock'), 'url' => $at('taxmod-stock-move-place-')] : null,
            current_user_can(StockRights::ofKind('lagerstruktur')) ? ['icon' => 'trash', 'label' => __('Delete', 'taxmod-stock'), 'url' => $at('taxmod-stock-delete-place-')] : null,
        ]));
    }

    /**
     * An opened storage place as the modeller's record page (D-1665; Stefan 21.12. «gleiche Darstellung = gleicher Baustein»):
     * «Lagerort – <Name>», the way back to the tree on the place it came from (F52), and the head every record page has — number
     * (D-1150), where it lies, its project and marks, the fields `head_fields` names and the place's photo (Stefan 2026-12-18).
     */
    private function placeRecord(int $place, LocationTree $tree, string $tab, string $details): string
    {
        $parent  = $tree->parentOf($place);
        $project = $tree->projectOf($place);
        $marks   = ($tree->isMovable($place) ? ' <span class="description">(' . esc_html__('movable', 'taxmod-stock') . ')</span>' : '')
            . $this->reservedMark($place, $this->stock->reservedPlaces())
            . $this->inventoryOpenMark($place);

        $this->openedScreen = __('Warehouse', 'taxmod-stock');
        $this->opened       = [
            'kind'      => __('Storage place', 'taxmod-stock'),
            'name'      => (string) (array_reverse(explode(' › ', $tree->pathOf($place)))[0]),
            'back'      => add_query_arg(['page' => self::PAGE, 'tab' => $tab, 'zuletzt' => $place], admin_url('admin.php')),
            'backLabel' => __('Back to the tree', 'taxmod-stock'),
            'hint'      => $tab === 'lagerstruktur' ? __('The storage place\'s data and structure: edit, create sub-places, move, reserve, label.', 'taxmod-stock')
                : __('What lies at this storage place and below, per lot: transfer, book out, label.', 'taxmod-stock'),
            'head'      => [
                'record' => $place,
                'line'   => esc_html(sprintf(/* translators: %d: record id */ __('No. %d', 'taxmod-stock'), $place)) . ' · ' . esc_html__('Lies in', 'taxmod-stock') . ': '
                    . esc_html($parent > 0 ? $tree->pathOf($parent) : __('— top level —', 'taxmod-stock')),
                'facts'  => $project === null ? [] : [[__('Project', 'taxmod-stock'), esc_html($project)]],
                'text'   => $marks === '' ? '' : '<p>' . ltrim($marks) . '</p>',
            ],
            'details'   => '<div class="taxmod-stock-split">' . $details . '</div>',
        ];

        return '';
    }

    /**
     * D-1090, structure: the place's data and actions — Verschieben, Neuer Unterort, Reservieren, Bearbeiten — each in the
     * shared dialog; a box shows where it moved (D-1091).
     *
     * @param array<int, array{name: string, lots: int, things: list<int>}> $rows
     */
    private function placeDetails(int $place, LocationTree $tree, array $rows): string
    {
        $back = add_query_arg(['page' => self::PAGE, 'tab' => 'lagerstruktur', 'ort' => $place], admin_url('admin.php'));

        $below = $tree->withAllBelow($place);
        $all   = array_sum(array_map(static fn (int $p): int => $rows[$p]['lots'] ?? 0, $below));
        $flags = $this->stock->reservedPlaces();
        // His word 2026-11-03 (D-1122): «lager struktur unter einstellung gleich die einstellungen/details des platzes zeigt nicht
        // den bestand» — the place's own fields open at once; what lies there belongs to «Lagerorte».
        // «projekt steht aber nicht auf dem etikett» (2026-11-03): the second line names the project before the path.
        // D-1141, his word 2026-11-04: «den übergeordneten ort sollten wir bei beweglichen pläzen nicht andrucken und wenn ein Projekt
        // zugeordnet ist sollten wir Projekt: dann Projekt name» — a box moves, so its parent would be wrong tomorrow.
        $label   = (string) apply_filters('taxmod_label_button', '', ...$this->placeLabel($place, $tree));
        $facts = [
            [__('Movable (box, carton)', 'taxmod-stock'), $tree->isMovable($place) ? __('yes', 'taxmod-stock') : __('no', 'taxmod-stock')],
            [__('Sub-places', 'taxmod-stock'), (string) (count($below) - 1)],
        ];
        // D-1338: the place's own colour, else its kind's — said which.
        $colours = $this->stock->coloursOf($place);

        if ($colours['colours'] !== []) {
            $facts[] = [__('Colour', 'taxmod-stock'), implode(', ', $colours['colours']) . ($colours['inherited'] ? ' ' . __('(from the place type)', 'taxmod-stock') : '')];
        }

        // D-1337: what «Kurzzeichen erzeugen» would write here and below; a typed short mark stays.
        $proposals = $this->stock->shortProposals($place);

        if (isset($proposals[$place])) {
            $facts[] = [__('Short code suggestion', 'taxmod-stock'), $proposals[$place]];
        }
        // G24 (Stefan 21.12.): the facts as the modeller's plain table, name and value, no head.
        $table = \Taxmod\WordPress\Admin\Table::plain([], array_map(static fn (array $fact): array => [esc_html($fact[0]), esc_html($fact[1])], $facts), '', 'taxmod-max-40em');

        // D-1308: the place's acts are the editor's toolbar after «Speichern», grouped by what they do.
        $groups = [
            // D-1224, his word 2026-11-07: «zur bestandsansicht wechseln» — what lies here and below, in «Platzbestand».
            [ListPage::button(__('To the stock view', 'taxmod-stock'), add_query_arg(['page' => self::PAGE, 'tab' => 'lagerorte', 'ort' => $place], admin_url('admin.php'))), $this->inventoryOpenButton($place, 'lagerstruktur')],
            [$this->newPlaceDialog($place, 'lagerstruktur'), ...($this->stock->canCreateSubPlaces($place) ? [$this->subPlacesButton($place)] : []), $this->kindChangeDialog($place, $tree),
                ...($proposals === [] ? [] : [$this->formStart('kurzzeichen-' . $place) . $this->returnFields('lagerstruktur', $place) . ListPage::button(__('Create short codes', 'taxmod-stock'), attributes: ['title'
                    => sprintf(/* translators: %d: number of places */ _n('%d place without short code gets its own', '%d places without short code get theirs', count($proposals), 'taxmod-stock'), count($proposals))]) . '</form>']), $this->copyPlaceDialog($place, $tree, count($below) - 1), $this->movePlaceDialog($place, $tree), $this->archivePlaceDialog($place), $this->deletePlaceDialog($place, $tree)],
            [$this->formStart('lagerstruktur') . $this->returnFields('lagerstruktur', $place) . $this->reserveDialog($place, $flags->isMarkedForProduction($place), $all) . '</form>',
                ...($tree->isMovable($place) ? [$this->formStart('lagerstruktur') . $this->returnFields('lagerstruktur', $place) . $this->reserveBoxDialog($place) . '</form>'] : [])],
            [$label],
        ];
        $form = (string) apply_filters('taxmod_record_editor', '', $place, $back, $groups);
        $html = ($form === '' ? Bar::buttons([[self::editorMissing()], ...$groups])
                . $table : $form)
            . $this->childList($place, $tree, $rows);

        if ($tree->isMovable($place) && $this->stock->relocates()) {
            $moves = $this->stock->relocationsOf($place);
            $where = static fn (int $p): string => $p > 0 ? $tree->pathOf($p) : __('— top level —', 'taxmod-stock');
            $html .= '<h3>' . esc_html__('Relocations', 'taxmod-stock') . '</h3>' . ($moves === []
                ? '<p class="description">' . esc_html__('None yet.', 'taxmod-stock') . '</p>'
                : '<ul>' . implode('', array_map(static fn (array $m): string => '<li>' . esc_html(ListPage::date(substr($m['date'], 0, 10)) . ': ' . $where($m['from']) . ' → ' . $where($m['to'])) . '</li>', $moves)) . '</ul>');
        }

        return $this->placeRecord($place, $tree, 'lagerstruktur', $html);
    }

    /**
     * What a place's label says (D-1032): kind (O fixed, K box), id, its own name, and a second line — «Projekt: …» and, for
     * a fixed place only, where it sits (D-1141: a box moves, so its parent would be wrong tomorrow). The layout's field «ort»
     * names where it sits for a box too (D-1685).
     *
     * @return array{0: string, 1: int, 2: string, 3: string, 4: int, 5: array<string, mixed>}
     */
    /**
     * D-1199: what lies on these places, read once for all of them and kept for the request.
     *
     * @param list<int> $places
     * @return array<int, array{categories: list<string>, materials: list<string>}>
     */
    private function contentsOf(array $places): array
    {
        $missing = array_values(array_diff($places, array_keys($this->contents)));

        if ($missing !== []) {
            $this->contents += $this->stock->placeContents($missing);
        }

        return $this->contents;
    }

    private function placeLabel(int $place, LocationTree $tree, int $instead = 0): array
    {
        $movable = $tree->isMovable($place);
        $project = (string) $tree->projectOf($place);

        // D-1150, his word 2026-11-04: «nee bezeichnung oben» — the Bezeichnung is the title across the top, the short mark leads the
        // lines beside the QR code.
        // D-1152, his word 2026-11-04: «bei beweglichen plätzen 2 sonst 1 vorbelegen» — the fifth item is how many to print.
        // D-1153: the place type's template brings size and layout; its fields beyond code, title and subtitle are named here.
        $s      = $this->stock->structure();
        $type   = $s->hasField('location_place_type') ? (int) $this->stock->table('location')->first($place, $s->field('location_place_type')) : 0;
        // D-1685, his box label 62×62 on 2026-12-03 («das EG-Regal … ganz oben einfach zentriert»): the field «ort» carries where a box
        // sits now too; the second line keeps D-1141 and names it for a fixed place only.
        $where  = $tree->parentOf($place) > 0 ? $tree->pathOf($tree->parentOf($place)) : '';
        $parent = $movable ? '' : $where;
        $labels   = $this->stock->labelTemplates();
        $chosen   = $instead;
        $template = $instead > 0 ? $labels->get($instead) : null;
        $copies   = (int) ($template['copies'] ?? ($movable ? 2 : 1));
        $origin   = [];
        // D-1519: the print rule for the place type chooses; the type's own label is no preselection any more (INF-137).
        $rule = $instead > 0 ? null : $this->stock->labelRule('location', $place, $type);
        if ($rule !== null && $labels->get($rule['label']) !== null) {
            $labels   = $labels->preferring($rule['printer']);
            $chosen   = $rule['label'];
            $template = $labels->get($chosen);
            $copies   = $rule['copies'] ?? (int) ($template['copies'] ?? ($movable ? 2 : 1));
            $origin   = self::ruleOrigin($rule);
        }

        return [$movable ? LabelKind::Box->value : LabelKind::Place->value, $place, $tree->titleOf($place), implode(' · ', array_filter([
            $tree->shortOf($place),
            $project === '' ? '' : __('Project', 'taxmod-stock') . ': ' . $project,
            $parent,
        ])), $copies, $template === null && $instead === 0 ? ['no_rule' => true] : $labels->dialog($chosen, $origin + [
            // D-1160: the modeller reads the fields the layout names from the place itself; these fill what it has no field for.
            'record' => $place,
            'values' => ['bezeichnung' => $tree->titleOf($place), 'kurzzeichen' => $tree->shortOf($place), 'projekt' => $project, 'ort' => $where],
        ], $this->contentsOf([$place])[$place] + ['words' => [
            'label' => __('Print content', 'taxmod-stock'), '' => __('Nothing', 'taxmod-stock'), 'categories' => __('Categories', 'taxmod-stock'),
            'materials' => __('Materials', 'taxmod-stock'), /* translators: %d: names left out */ 'more' => __('+%d more', 'taxmod-stock'),
        ]])];
    }

    /**
     * His wish 2026-11-04: «unter der detail ansicht liste mit kindern und massen funktion bsp alle etiketten drucken /
     * verschieben» — the places right inside this one in the shared table template, ticked rows reach «Etiketten drucken …»
     * and «Verschieben nach …», each in the shared dialog joining the list's bulk form.
     *
     * @param array<int, array{name: string, lots: int, things: list<int>}> $rows
     */
    private function childList(int $place, LocationTree $tree, array $rows): string
    {
        $children = $tree->childrenOf($place);

        if ($children === []) {
            return '';
        }

        $s     = $this->stock->structure();
        $types = $s->hasField('location_place_type') ? $this->stock->placeTypes() : null;
        $table = $this->stock->table('location');
        $flags = $this->stock->reservedPlaces();
        $body  = '';

        $this->contentsOf($children);

        foreach ($children as $child) {
            $below = $tree->withAllBelow($child);
            $type  = $types === null ? 0 : (int) $table->first($child, $s->field('location_place_type'));
            $link  = esc_url(add_query_arg(['page' => self::PAGE, 'tab' => 'lagerstruktur', 'ort' => $child], admin_url('admin.php')));
            $body .= ListPage::row(self::CHILD_FORM, (string) $child, [
                '<strong>' . \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => self::PAGE, 'tab' => 'lagerstruktur', 'ort' => $child], admin_url('admin.php')), (string) (array_reverse(explode(' › ', $tree->pathOf($child)))[0])) . '</strong>'
                    . $this->reservedMark($child, $flags),
                esc_html($type > 0 && $types !== null && $types->has($type) ? $types->nameOf($type) : '—'),
                esc_html($tree->isMovable($child) ? __('yes', 'taxmod-stock') : __('no', 'taxmod-stock')),
                esc_html((string) (count($below) - 1)),
                esc_html((string) array_sum(array_map(static fn (int $p): int => $rows[$p]['lots'] ?? 0, $below))),
            ], ListPage::iconButton('visibility', __('Open', 'taxmod-stock'), html_entity_decode($link)), $this->childDetails($child, $tree));
        }

        $count = sprintf(/* translators: %d: number of places */ _n('%d sub-place', '%d sub-places', count($children), 'taxmod-stock'), count($children));
        $bar   = str_replace(
            ['name="action" id="' . self::CHILD_FORM . '-action"', '</form>'],
            ['name="bulk" id="' . self::CHILD_FORM . '-action"', '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
                . '<input type="hidden" name="return_tab" value="lagerstruktur"><input type="hidden" name="return_ort" value="' . esc_attr((string) $place) . '"></form>'],
            self::bulkBar(self::CHILD_FORM, $count, '', $this->childLabelDialog($children, $tree) + $this->childMoveDialog($place))
        );

        return '<h3 class="taxmod-space-above-1-5em">' . esc_html__('Sub-places', 'taxmod-stock') . '</h3>' . $bar
            . \Taxmod\WordPress\Admin\Table::list([[__('Designation', 'taxmod-stock')], [__('Place type', 'taxmod-stock'), '12em'], [__('Movable', 'taxmod-stock'), '7em'],
                [__('Sub-places', 'taxmod-stock'), '7em'], [__('Lot', 'taxmod-stock'), '6em']], $body);
    }

    /**
     * D-1224, his word 2026-11-07: «wo sind denn die massen aktionen und das drucken» — the ticked lots of «Platzbestand»
     * reach «Etiketten drucken …» (their materials' labels) and «Umbuchen nach …» (each lot whole), in the shared bulk bar.
     */
    /**
     * Plan 1.1 P1: the place's rows with each set part that lies under the same place right after its set head — and which
     * row is whose part. A part whose head lies elsewhere stays an ordinary row («aus Set» on its lot says where it came from).
     *
     * @param list<array{0: int, 1: int, 2: float}> $rows [place, lot, quantity]
     * @return array{0: list<array{0: int, 1: int, 2: float}>, 1: array<int, int>}
     */
    private function setPartsFolded(array $rows): array
    {
        $here   = array_flip(array_column($rows, 1));
        $partOf = [];

        foreach (array_unique(array_column($rows, 1)) as $lot) {
            $head = $this->stock->setHeadOf((int) $lot);

            if ($head > 0 && isset($here[$head])) {
                $partOf[(int) $lot] = $head;
            }
        }

        if ($partOf === []) {
            return [$rows, []];
        }

        $parts = [];
        $out   = [];

        foreach ($rows as $row) {
            isset($partOf[$row[1]]) ? $parts[$partOf[$row[1]]][] = $row : null;
        }

        foreach ($rows as $row) {
            if (isset($partOf[$row[1]])) {
                continue;
            }

            $out[] = $row;
            array_push($out, ...($parts[$row[1]] ?? []));
            unset($parts[$row[1]]);
        }

        return [$out, $partOf];
    }

    /** Plan 1.1 P1: the head's «n Sorten im Set» opens and closes its folded parts. */
    private static function setFoldAssets(): void
    {
        if (wp_script_is('taxmod-stock-set-fold')) {
            return;
        }

        wp_register_script('taxmod-stock-set-fold', false, [], (string) TAXMOD_STOCK_VERSION, true);
        wp_enqueue_script('taxmod-stock-set-fold');
        wp_add_inline_script('taxmod-stock-set-fold', '(function(){document.addEventListener("click",function(e){var b=e.target.closest("[data-taxmod-stock-set-fold]");if(!b){return;}'
            . 'var open=b.getAttribute("aria-expanded")!=="true";b.setAttribute("aria-expanded",open?"true":"false");'
            . 'document.querySelectorAll("tr[data-taxmod-stock-set-of=\""+b.dataset.taxmodStockSetFold+"\"]").forEach(function(r){r.hidden=!open;});});})();');
    }

    private function placeLotsBar(int $place, int $count, string $beside = ''): string
    {
        $text = sprintf(/* translators: %d: number of lots */ _n('%d lot', '%d lot', $count, 'taxmod-stock'), $count);

        // Live-Check 88 (02.12.), as on «Bestand»: a required field in a closed dialog must not stop the bar's other choices.
        return str_replace(
            ['<form method="post" id="' . self::PLACE_FORM . '"', 'name="action" id="' . self::PLACE_FORM . '-action"', '</form>'],
            ['<form novalidate method="post" id="' . self::PLACE_FORM . '"', 'name="bulk" id="' . self::PLACE_FORM . '-action"', '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
                . '<input type="hidden" name="return_tab" value="lagerorte"><input type="hidden" name="return_ort" value="' . esc_attr((string) $place) . '"></form>'],
            // Plan 1.1 P2 (Aktionen-Matrix Nr. 5): «Ausbuchen …» and «Reservieren …» as on a material's «Bestand», same acts, back to this place.
            self::bulkBar(self::PLACE_FORM, $text, $beside, $this->lotActions(self::PLACE_FORM) + $this->materialChangeAsk(self::PLACE_FORM) + $this->lotsBookOutAsk(self::PLACE_FORM) + $this->lotsReserveAsk(self::PLACE_FORM))
        );
    }

    /**
     * D-1637: the bulk bar over a material's lots on «Bestand» — «Falsches Material …» for the ticked ones; back to this page.
     * Stefan 2026-12-02 «Lagermaterialbestand fehlt die Massenfunktion, also umbuchen, ausbuchen, drucken … reservieren»: the
     * acts of «Platzbestand» (D-1224) and «Ausbuchen …», «Reservieren …» join it — each one Vorgang, taken back by its «Stornieren».
     */
    private function lotsBar(int $thing, string $beside, int $count = 0): string
    {
        $text = $count > 0 ? sprintf(/* translators: %d: number of lots */ _n('%d lot', '%d lot', $count, 'taxmod-stock'), $count) : '';
        $bar  = str_replace('name="action" id="' . self::LOT_FORM . '-action"', 'name="bulk" id="' . self::LOT_FORM . '-action"', self::bulkBar(self::LOT_FORM, $text, $beside,
            $this->lotActions(self::LOT_FORM) + $this->lotsBookOutAsk() + $this->lotsReserveAsk() + $this->materialChangeAsk(self::LOT_FORM) + $this->stornosAsk()));
        // Live-Check 88 (02.12.): the dialogs' fields belong to this form; a required one in a closed dialog stopped every choice
        // of the bar in the browser — the handler checks what is missing and names it.
        $bar = str_replace('<form method="post" id="' . self::LOT_FORM . '"', '<form novalidate method="post" id="' . self::LOT_FORM . '"', $bar);
        // Only the bulk form's own end: the filter beside it is a form of its own.
        $end = strpos($bar, '</form>');

        return $end === false ? $bar : substr_replace($bar, '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '"><input type="hidden" name="return_tab" value="bestand"></form>', $end, strlen('</form>'));
    }

    /**
     * W1-01 «Vorgänge stornieren …»: the Vorgänge ticked under «Vorgänge» of the lots, each by its own Storno, latest first.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function stornosAsk(): array
    {
        $form = self::LOT_FORM;
        $body = '<p>' . esc_html__('Cancels each ticked transaction with a counter-booking, the most recently booked first; both stay in the log. If a follow-up booking that is not ticked still builds on a stock, nothing is booked and it is named.', 'taxmod-stock') . '</p>';

        return [$form . '-storno' => [__('Cancel transactions …', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction($form . '-storno', __('Cancel transactions …', 'taxmod-stock'), __('Cancel selected transactions', 'taxmod-stock'),
            $body, 'booking', 'sammelstorno', __('Cancel booking', 'taxmod-stock'), $form) . '</div>']];
    }

    /**
     * The acts on ticked lots, `lot:place:thing`: their labels, «Umbuchen nach …» and «An Standard-Lagerort», each lot whole.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function lotActions(string $form): array
    {
        $body  = self::actForm([['label' => __('To', 'taxmod-stock'), 'control' => $this->stock->placeChooser('location', 0, $form, title: __('Target storage place', 'taxmod-stock')),
            'hint' => __('Transfers each ticked lot entirely from the place where it lies to the chosen place: one transaction «Transfer», «Cancel booking» at the transactions takes it back.', 'taxmod-stock')]]);
        $move  = [$form . '-move' => [__('Transfer to …', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction($form . '-move', __('Transfer to …', 'taxmod-stock'), __('Transfer selected', 'taxmod-stock'),
            $body, 'booking', 'postenumbuchen', __('Move stock', 'taxmod-stock'), $form) . '</div>']];
        // Stefan 30.11. 20:27: «Gebinde leer räumen» ends here — each lot to its material's Standard-Lagerort, never the goods receipt.
        $home  = [$form . '-home' => [__('To default storage place', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction($form . '-home', __('To default storage place', 'taxmod-stock'), __('Transfer selected to their default storage place', 'taxmod-stock'),
            '<p>' . esc_html__('Transfers each ticked lot entirely to its material\'s default storage place, never into goods in: one transaction «Transfer». If a material has none, nothing is booked and the lots are named; choose the target for them with «Transfer to …».', 'taxmod-stock') . '</p>',
            'booking', 'postenheim', __('Move stock', 'taxmod-stock'), $form) . '</div>']];
        $label = $this->materialLabelsAsk($form, __('One label per ticked lot: with the fields of its material, its batch and the code P-…', 'taxmod-stock'));

        return $label + $move + $home;
    }

    /**
     * «Ausbuchen …» of the ticked lots: each whole from its place, Art, Bezug and Grund as in a row's «Ausbuchen».
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function lotsBookOutAsk(string $form = self::LOT_FORM): array
    {
        $controls = $this->stock->consumptionControls($form);
        $rows     = [$this->purposeRow(0, $form, false, $form)];

        if ($controls['kind'] !== '') {
            $rows[] = ['label' => __('Kind', 'taxmod-stock'), 'control' => $controls['kind'], 'hint' => __('Required: what the goods leave the stock for.', 'taxmod-stock')];
        }

        // Earth r83: the bar's form is `novalidate` (Live-Check 88), so «required» does not hold «Art» — the confirm button stays off
        // until it is chosen (the modeller's data-taxmod-needs).
        $rows[] = ['label' => __('Reason (optional)', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Line, 'reason', '', ['form' => $form, 'list' => 'taxmod-stock-consumption-reasons', 'size' => 32])];
        $body   = self::actForm($rows) . self::consumptionReasonList()
            . '<p class="description">' . esc_html__('Books each ticked lot entirely out from the place where it lies: one transaction «Consumption», «Cancel booking» at the transactions takes it back.', 'taxmod-stock') . '</p>';

        return [$form . '-bookout' => [__('Book out …', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction($form . '-bookout', __('Book out …', 'taxmod-stock'), __('Book out selected', 'taxmod-stock'),
            $body, 'booking', 'postenausbuchen', __('Book out', 'taxmod-stock'), $form, needs: $this->stock->consumptionKindName(), needsTitle: __('Choose the kind first.', 'taxmod-stock')) . '</div>']];
    }

    /**
     * D-1083 «Reservieren …» of the ticked lots: for which Bezug — a project or a sale — and until when; each lot with what
     * lies at its place, less what another reservation already holds.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function lotsReserveAsk(string $form = self::LOT_FORM): array
    {
        if (! $this->stock->structure()->hasValue('kind_reservation')) {
            return [];
        }

        // D-1488: a choice of records is the modeller's RecordPick — the subjects by their group, projects and sales.
        $tree = [];

        foreach ($this->stock->subjects() as $group => $records) {
            $tree[] = ['depth' => 0, 'name' => $group, 'records' => $records];
        }

        $rows = [['label' => __('Reference', 'taxmod-stock'), 'control' => \Taxmod\WordPress\Admin\RecordPick::field('subject', $tree, null, $form, true, __('Reference', 'taxmod-stock')),
            'hint' => __('What is reserved for: a project or a sale. If it already has an open reservation, the lots go there.', 'taxmod-stock')]];

        if ($this->stock->structure()->hasField('transaction_deadline')) {
            $rows[] = ['label' => __('Deadline (optional)', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Moment, 'deadline', '', ['note' => 'date', 'form' => $form])];
        }

        $body = self::actForm($rows) . '<p class="description">' . esc_html__('Reserves of each ticked lot what lies at its place: the available stock drops, the stock stays. «Cancel booking» under «Reservations» releases it again.', 'taxmod-stock') . '</p>';

        return [$form . '-reserve' => [__('Reserve …', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction($form . '-reserve', __('Reserve …', 'taxmod-stock'), __('Reserve selected', 'taxmod-stock'),
            $body, 'booking', 'postenreservieren', __('Reserve', 'taxmod-stock'), $form) . '</div>']];
    }

    /**
     * The ticked rows of «Platzbestand» as lot and place, from `lot:place:thing`.
     *
     * @return list<array{0: int, 1: int}>
     */
    /**
     * The lots a purchase brought in, each with every place it lies at — what «Umbuchen» on «Eingebucht» moves whole.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function lotsOfPurchaseAt(int $purchase): array
    {
        $ledger = $this->stock->ledger();
        $out    = [];

        foreach ((new \TaxmodStock\WordPress\InboundService($this->stock))->lotsOf($purchase) as $lot) {
            foreach (array_keys($ledger->placesOf((int) $lot)) as $place) {
                if ($place > 0) {
                    $out[] = [(int) $lot, (int) $place];
                }
            }
        }

        return $out ?: throw StockError::purchaseLiesNowhere($purchase);
    }

    /**
     * Stefan 22.12.: the order items ticked on «Eingebucht» (their boxes name the receipt form).
     *
     * @return list<int>
     */
    private function tickedPurchases(): array
    {
        return array_values(array_unique(array_filter(array_map('absint', (array) ($_POST['purchases'] ?? []))))) ?: throw StockError::nothingToBook();
    }

    /**
     * Stefan 22.12.: every lot of the ticked order items with the place it lies at, as {@see lotsOfPurchaseAt()} per row; an order
     * item lying nowhere any more is left out and named after the booking.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function lotsOfTickedPurchases(): array
    {
        $out = [];

        foreach ($this->tickedPurchases() as $purchase) {
            try {
                $out = [...$out, ...$this->lotsOfPurchaseAt($purchase)];
            } catch (StockError) {
                $this->leftOut[] = $purchase;
            }
        }

        return $out ?: throw StockError::purchaseLiesNowhere($this->leftOut[0] ?? 0);
    }

    private static function lotsAt(): array
    {
        return array_values(array_filter(array_map(static function (string $one): ?array {
            $parts = array_map('absint', explode(':', $one));

            return count($parts) === 3 && $parts[0] > 0 && $parts[1] > 0 ? [$parts[0], $parts[1]] : null;
        }, array_map('strval', (array) ($_POST['selected'] ?? [])))));
    }

    /** A child's row details: what its label would say, so the bulk print holds no surprise. */
    private function childDetails(int $child, LocationTree $tree): string
    {
        [$prefix, $id, $title, $subtitle] = $this->placeLabel($child, $tree);

        return '<p class="description taxmod-detail-line">' . esc_html__('Label', 'taxmod-stock') . ': '
            . esc_html($prefix . '-' . $id . ' · ' . $title . ($subtitle === '' ? '' : ' · ' . $subtitle)) . '</p>';
    }

    /**
     * «Etiketten drucken …» for the ticked Unterorte: the label, then the print service or one PDF with a page per label.
     * D-1380, his report 2026-11-15 «62x20 wird nicht angeboten … das sollte hier auch angezeigt werden»: the label templates
     * come first and the one the print rules choose for the places' kinds is chosen; the count shows the rules' number (INF-137).
     *
     * @param list<int> $children
     * @return array<string, array{0: string, 1: string, 2: bool, 3: string}>
     */
    private function childLabelDialog(array $children, LocationTree $tree): array
    {
        $s         = $this->stock->structure();
        $templates = $s->hasNode('label_template') ? $this->stock->labelTemplates() : null;
        $types     = $s->hasField('location_place_type') ? $this->stock->placeTypes() : null;
        $table     = $this->stock->table('location');
        $used      = [];
        $copies    = [];
        $rules     = [];

        foreach ($children as $child) {
            $type = $types === null ? 0 : (int) $table->first($child, $s->field('location_place_type'));
            if ($templates !== null && ! array_key_exists($type, $rules)) {
                $rules[$type] = $this->stock->labelRule('location', $child, $type);
            }
            $rule  = $rules[$type] ?? null;
            $id    = $rule !== null && $templates?->get($rule['label']) !== null ? $rule['label'] : 0;
            $count = $id > 0 && $rule['copies'] !== null ? $rule['copies'] : (int) ($id > 0 ? ($templates->get($id)['copies'] ?? 0) : 0);
            $used[$id] = ($used[$id] ?? 0) + 1;
            $copies[$count > 0 ? $count : ($tree->isMovable($child) ? 2 : 1)] = true;
        }

        arsort($used);
        $chosen  = (int) array_key_first($used);
        $options = [];

        foreach ($templates === null ? [] : $templates->all() as $id => $template) {
            $options['vorlage-' . $id] = $template['name'] . ' · ' . $template['format']['w'] . ' × ' . $template['format']['h'] . ' mm';
        }

        // D-1439: the fixed formats live in the labels module only; it names them.
        foreach ((array) apply_filters('taxmod_label_formats', []) as $key => $name) {
            $options[(string) $key] = (string) $name;
        }

        // One number for all when the kinds agree; otherwise empty, and each place prints what its kind holds.
        $same = count($copies) === 1 ? (int) array_key_first($copies) : null;

        $service = PrintService::isSetUp();
        $body    = '<label class="taxmod-stacked"><span class="taxmod-stacked-name">' . esc_html__('Format', 'taxmod-stock') . '</span>'
            . SelectMarkup::of('format', $options, $chosen > 0 ? 'vorlage-' . $chosen : (isset($options['holder62']) ? 'holder62' : null), false, self::CHILD_FORM) . '</label>'
            // D-1152: empty means each place's own number — 2 for a box, 1 otherwise; a number holds for every ticked place.
            . '<label class="taxmod-stacked"><span class="taxmod-stacked-name">' . esc_html__('Copies per place', 'taxmod-stock') . '</span>'
            . self::copiesInput(self::CHILD_FORM, $same === null ? __('empty: per place the copies of its print rule', 'taxmod-stock') : __('as in the print rule', 'taxmod-stock'), $same) . '</label>'
            . '<span class="description taxmod-block">' . esc_html__('One label per ticked place, printed like its own.', 'taxmod-stock')
            . ($service ? '' : ' ' . esc_html__('No print service set up: the labels open as PDF.', 'taxmod-stock')) . '</span>';
        $foot    = ($service ? ListPage::button(__('Print', 'taxmod-stock'), '', true, 'booking', 'etiketten-service', self::CHILD_FORM) : '')
            . ListPage::button(__('Open as PDF', 'taxmod-stock'), '', ! $service, 'booking', 'etiketten-pdf', self::CHILD_FORM, ['formtarget' => '_blank']);

        return ['taxmod-stock-children-labels' => [__('Print labels …', 'taxmod-stock'), '<div class="alignleft actions">' . DialogMarkup::of(
            'taxmod-stock-children-labels',
            esc_html__('Print labels …', 'taxmod-stock'),
            esc_html__('Print labels', 'taxmod-stock'),
            '<span class="taxmod-dialog-body taxmod-dialog-body-text">' . $body . '</span>',
            $foot,
            'button taxmod-dialog-open',
            '',
            __('Cancel', 'taxmod-stock')
        ) . '</div>', false, \Taxmod\WordPress\Rights::VIEW]];
    }

    /** «Verschieben nach …» for the ticked Unterorte: the target in a list of every place outside this one's branch. */
    /** @return array<string, array{0: string, 1: string}> */
    private function childMoveDialog(int $place): array
    {
        $tree   = $this->stock->locationTree();
        $below  = array_values(array_filter(array_diff($tree->withAllBelow($place), [$place]), static fn (int $p): bool => $tree->parentOf($p) === $place));
        $body   = '<div>' . esc_html__('To', 'taxmod-stock') . '<br>' . $this->stock->placeChooser('children_parent', $place, self::CHILD_FORM, $below, title: __('Target storage place', 'taxmod-stock'))
            . ' <span class="description">' . esc_html__('empty: top level', 'taxmod-stock') . '</span></div>'
            . '<p class="description">' . esc_html($this->stock->relocates()
                ? __('Each chosen place moves with everything that lies in it; a movable box as transaction «Relocation».', 'taxmod-stock')
                : __('Each chosen place moves with everything that lies in it.', 'taxmod-stock')) . '</p>';

        return ['taxmod-stock-children-move' => [__('Move to …', 'taxmod-stock'), '<div class="alignleft actions">' . ListPage::dialogAction('taxmod-stock-children-move', __('Move to …', 'taxmod-stock'), __('Move selected', 'taxmod-stock'),
            $body, 'booking', 'orteverschieben', __('Move', 'taxmod-stock'), self::CHILD_FORM) . '</div>']];
    }

    /**
     * The labels of the ticked places: queued for the print service, or one PDF with a page each. Ends the request.
     *
     * @param list<int> $places
     */
    private function printPlaceLabels(array $places, int $back, bool $toService): void
    {
        $url    = add_query_arg(['page' => self::PAGE, 'tab' => 'lagerstruktur'] + ($back > 0 ? ['ort' => $back] : []), admin_url('admin.php'));
        $picked = sanitize_key((string) ($_POST['format'] ?? ''));
        // D-1380: what is chosen in the dialog holds for every ticked place — a template or a shipped format.
        $use    = str_starts_with($picked, 'vorlage-') && $this->stock->labelTemplates()->has((int) substr($picked, 8)) ? (int) substr($picked, 8) : 0;
        $format = array_key_exists($picked, (array) apply_filters('taxmod_label_formats', [])) ? $picked : '';
        $tree   = $this->stock->locationTree();
        $table  = $this->stock->table('location');
        $labels = [];
        $asked  = absint($_POST['copies'] ?? 0);
        // D-1153, INF-137: a place whose print rule names a label prints from it; the chosen format holds for the rest.
        $this->contentsOf(array_values(array_filter($places, [$table, 'has'])));

        foreach ($places as $place) {
            if ($table->has($place)) {
                [$prefix, $id, $title, $subtitle, $copies, $template] = $this->placeLabel($place, $tree, $use);
                $label = ['code' => LabelKind::from($prefix)->code($id), 'title' => $title, 'subtitle' => $subtitle,
                    // D-1162: the copies travel together, as one job with that many pages.
                    'copies' => min(50, $asked > 0 ? $asked : $copies)];
                // D-1380, his report 2026-11-15 «trotz andre wahl 62x20»: a shipped format chosen in the dialog wins over the kind's template.
                $labels[] = ($use > 0 || $format === '') && $template !== [] ? $label + ['template' => $template] : $label + ['format' => $format];
            }
        }

        $this->printLabels($labels, $toService, $url, 'etiketten');
    }

    /**
     * D-1123, Einstellungen › Lagerstruktur › Platzarten: the kinds of place in a list, one opened in the modeller's record
     * editor; «+ Neue Platzart» asks only for the name.
     */
    private function placeTypesPage(int $chosen): string
    {
        $s     = $this->stock->structure();
        $types = $this->stock->placeTypes();
        $html  = Screen::title(__('Place types', 'taxmod-stock'));

        if (! $s->hasNode('location_type')) {
            return $html . '<p class="description">' . esc_html__('The model knows no place types yet.', 'taxmod-stock') . '</p>';
        }

        $list = add_query_arg(['page' => self::PAGE, 'tab' => 'platzarten'], admin_url('admin.php'));

        if ($chosen > 0 && $types->has($chosen)) {
            $back = add_query_arg('typ', $chosen, $list);
            // D-1308: «Kopieren» in the toolbar; D-1521: the way back stands before the title in the one head.
            $copy = [[$this->copyTypeDialog($chosen, $types->nameOf($chosen)), $this->deleteTypeDialog($chosen, $types->nameOf($chosen)), $this->archiveTypeDialog($chosen)]];
            $form = (string) apply_filters('taxmod_record_editor', '', $chosen, $back, $copy);

            // D7, his word «Kopf in einer Zeile»: «Platzart – Name», drawn as the modeller's record page (D-1665, D-1675).
            $this->openedScreen = __('Warehouse', 'taxmod-stock');
            $this->opened = [
                'kind'      => __('Place type', 'taxmod-stock'),
                'name'      => $types->nameOf($chosen),
                'back'      => $list,
                'backLabel' => __('All place types', 'taxmod-stock'),
                // Stefan 2026-12-18: the head every record page has — number, path, the fields `head_fields` names, its picture.
                'head'      => ['record' => $chosen],
                'bar'       => $form === '' ? Bar::buttons($copy) : '',
                'details'   => ($form === '' ? self::editorMissing() : $form) . $this->placesOfType($chosen),
            ];

            return '';
        }

        $places = $this->stock->table('location');
        $used   = [];

        if ($s->hasField('location_place_type')) {
            foreach ($places->ids() as $place) {
                $type = (int) $places->first($place, $s->field('location_place_type'));
                $used[$type] = ($used[$type] ?? 0) + 1;
            }
        }

        $body   = '';
        // D6: the place types' pictures as on every list, read in one go (CD-7).
        $images = ListPage::showsImages();
        $thumbs = $images ? ListPage::thumbnails($this->stock->titleImages(array_keys($types->names()))) : [];

        // B20 (2.0, provisional): with a category on the place types the tree stands grouped by it, uncategorised last; a type's
        // parts stay below it whatever their own category.
        $tree       = $types->asTree();
        $categoryOf = $s->hasField('location_type_category') ? ($this->stock->fieldWords(array_keys($types->names()), ['location_type_category'])['location_type_category'] ?? []) : [];

        if (array_filter($categoryOf, static fn (string $word): bool => trim($word) !== '') !== []) {
            $groups = [];
            $root   = 0;

            foreach ($tree as $row) {
                $root = $row['depth'] === 0 ? $row['type'] : $root;
                $groups[trim((string) ($categoryOf[$root] ?? ''))][] = $row;
            }

            uksort($groups, static fn (string $a, string $b): int => [$a === '', $a] <=> [$b === '', $b]);
            $tree = [];

            foreach ($groups as $category => $rows) {
                $tree[] = ['category' => $category === '' ? __('Without category', 'taxmod-stock') : $category];
                array_push($tree, ...$rows);
            }
        }

        $columns = $images ? 6 : 5;
        $retiredTypes = $this->stock->retiredPlaceTypes();

        // D1: a type's parts stand indented below it, as the tree they make.
        foreach ($tree as $row) {
            if (isset($row['category'])) {
                $body .= '<tr><th scope="row" class="check-column"></th><td colspan="' . esc_attr((string) $columns) . '"><strong>' . esc_html($row['category']) . '</strong></td></tr>';
                continue;
            }

            ['type' => $type, 'depth' => $depth] = $row;
            $name  = $types->nameOf($type);
            $shown = isset($retiredTypes[$type]) ? sprintf(/* translators: %s: the place type */ __('%s (archived)', 'taxmod-stock'), $name) : $name;
            $parts = implode(', ', array_map(static fn (array $part): string => $part[1] . ' × ' . $types->nameOf($part[0]), $types->partsOf($type)));
            $link  = esc_url(add_query_arg('typ', $type, $list));
            $body .= '<tr><th scope="row" class="check-column"></th>'
                . ($images ? '<td>' . (($thumbs[$type] ?? '') === '' ? '' : '<a href="' . $link . '" title="' . esc_attr($name) . '" aria-label="' . esc_attr($name) . '">' . $thumbs[$type] . '</a>') . '</td>' : '')
                . '<td' . ($depth > 0 ? ' class="taxmod-depth-indent" style="--taxmod-depth:' . esc_attr((string) $depth) . '"' : '') . '>' . ($depth > 0 ? '└ ' : '') . '<a href="' . $link . '"><strong>' . esc_html($shown) . '</strong></a></td>'
                . '<td>' . esc_html($types->isMovable($type) ? __('yes', 'taxmod-stock') : __('no', 'taxmod-stock')) . '</td>'
                . '<td>' . esc_html($parts === '' ? '—' : $parts) . '</td>'
                // F22 (BAU-1), Stefan 17.12.2026: the count leads to the list of the places of this type.
                . '<td>' . (($used[$type] ?? 0) > 0 ? \Taxmod\WordPress\Admin\Link::to(add_query_arg('typ', $type, $list) . '#taxmod-stock-type-places', (string) $used[$type]) : '0') . '</td>'
                . '<td class="taxmod-right taxmod-nowrap">' . $this->copyTypeDialog($type, $name) . ' ' . ListPage::button(__('Edit', 'taxmod-stock'), add_query_arg('typ', $type, $list)) . '</td></tr>';
        }

        $dialog = $this->formStart('platzart') . ListPage::dialogAction(
                'taxmod-stock-new-place-type',
                __('+ New place type', 'taxmod-stock'),
                __('New place type', 'taxmod-stock'),
                '<label class="taxmod-block">' . esc_html__('Name', 'taxmod-stock') . '<br>' . ListPage::field(InputKind::Line, 'name', '', ['required' => true, 'size' => 40]) . '</label>',
                'booking',
                'platzart',
                __('Create', 'taxmod-stock')
            ) . '</form>';

        // G17 (Stefan 21.12.): the list under its one bar, «New place type» first in it (D-1526).
        return $html . Bar::list('', buttons: $dialog)
            . \Taxmod\WordPress\Admin\Table::list([...($images ? [[__('Image', 'taxmod-stock'), '52px']] : []), [__('Place type', 'taxmod-stock'), ''], [__('Movable', 'taxmod-stock'), '7em'], [__('Parts', 'taxmod-stock'), ''], [__('Places', 'taxmod-stock'), '5em']], $body === '' ? $this->noItems($images ? 6 : 5) : $body);
    }

    /**
     * F22 (BAU-1), Stefan 17.12.2026 «wie viele Plätze nutzen das» — the places of one type, each leading to its layout and its stock.
     */
    private function placesOfType(int $type): string
    {
        $s = $this->stock->structure();

        if (! $s->hasField('location_place_type')) {
            return '';
        }

        $places = $this->stock->table('location');
        $tree   = $this->stock->locationTree();
        $found  = [];

        foreach ($places->ids() as $place) {
            if ((int) $places->first($place, $s->field('location_place_type')) === $type) {
                $found[$place] = $tree->pathOf($place);
            }
        }

        natcasesort($found);
        $body = '';

        foreach ($found as $place => $path) {
            $project = $tree->projectOf($place);
            $body   .= '<tr><th scope="row" class="check-column"></th>'
                . '<td>' . \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => self::PAGE, 'tab' => 'lagerstruktur', 'ort' => $place], admin_url('admin.php')), $path) . '</td>'
                . '<td>' . esc_html($project ?? '') . '</td>'
                . '<td class="taxmod-right taxmod-nowrap">' . ListPage::iconButton('location', __('To the stock view', 'taxmod-stock'), add_query_arg(['page' => self::PAGE, 'tab' => 'lagerorte', 'ort' => $place], admin_url('admin.php'))) . '</td></tr>';
        }

        return '<div id="taxmod-stock-type-places" class="taxmod-space-above-half">'
            . Bar::list(sprintf(/* translators: %d: number of places */ _n('%d place of this type', '%d places of this type', count($found), 'taxmod-stock'), count($found)))
            . \Taxmod\WordPress\Admin\Table::list([[__('Storage place', 'taxmod-stock'), ''], [__('Project', 'taxmod-stock'), '12em']], $body === '' ? $this->noItems(2) : $body) . '</div>';
    }

    /** F42: «Löschen» of a place type — only while no place uses it; greyed with the reason otherwise. */
    private function deleteTypeDialog(int $type, string $name): string
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            return '';
        }

        $icon    = ListPage::ICON_DELETE;
        $refused = $this->stock->placeTypeDeletionRefused($type);

        if ($refused !== '') {
            $why = sprintf(/* translators: %s: the reason */ __('Cannot be deleted: %s', 'taxmod-stock'), $refused);

            return ListPage::iconButton($icon, $why, disabled: $why);
        }

        $body = '<p>' . esc_html(sprintf(/* translators: %s: the place type */ __('Delete place type «%s»?', 'taxmod-stock'), $name)) . '</p>'
            . '<p class="description">' . esc_html__('No place uses it. Back via the list of recent changes.', 'taxmod-stock') . '</p>';

        return $this->formStart('platzarten')
            . ListPage::dialogAction('taxmod-stock-delete-type-' . $type, __('Delete', 'taxmod-stock'), __('Delete place type', 'taxmod-stock'), $body, 'booking', 'artloeschen-' . $type, __('Delete', 'taxmod-stock'), '', $icon)
            . '</form>';
    }

    /**
     * F42 rest (2.0 item 35): «Archivieren» of a place type in use — its places keep it, new places choose it no more; an unused
     * type offers «Löschen» instead. «Reaktivieren» brings an archived one back.
     */
    private function archiveTypeDialog(int $type): string
    {
        if (! $this->stock->structure()->hasField('retired') || ! current_user_can(StockRights::ofKind('artarchivieren'))) {
            return '';
        }

        $back = isset($this->stock->retiredPlaceTypes()[$type]);

        if (! $back && $this->stock->placeTypeDeletionRefused($type) === '') {
            return '';
        }

        $body = $back
            ? '<p>' . esc_html__('Make this place type choosable again?', 'taxmod-stock') . '</p>'
            : '<p>' . esc_html__('Archive this place type?', 'taxmod-stock') . '</p><p class="description">'
                . esc_html__('Places of this type keep it; a new or changed place can no longer choose it. Back: «Reactivate» here.', 'taxmod-stock') . '</p>';

        return $this->formStart('platzarten')
            . ListPage::dialogAction('taxmod-stock-archive-type-' . $type, $back ? __('Reactivate', 'taxmod-stock') : __('Archive', 'taxmod-stock'),
                $back ? __('Reactivate place type', 'taxmod-stock') : __('Archive place type', 'taxmod-stock'), $body, 'booking', ($back ? 'artaktivieren-' : 'artarchivieren-') . $type,
                $back ? __('Reactivate', 'taxmod-stock') : __('Archive', 'taxmod-stock'), '', $back ? 'undo' : 'archive')
            . '</form>';
    }

    /** D-1130: «Kopieren» of a kind of place — its name proposed with «(Kopie)», in the shared dialog. */
    private function copyTypeDialog(int $type, string $name): string
    {
        $body = '<label class="taxmod-block">' . esc_html__('Name', 'taxmod-stock') . '<br>'
            . ListPage::field(InputKind::Line, 'name', sprintf(/* translators: %s: the name of the original kind of place */ __('%s (copy)', 'taxmod-stock'), $name), ['required' => true, 'size' => 40]) . '</label>'
            . '<p class="description">' . esc_html__('The copy carries all fields and parts of this place type. Places of this type stay with the old one.', 'taxmod-stock') . '</p>';

        return $this->formStart('platzarten')
            . ListPage::dialogAction('taxmod-stock-copy-type-' . $type, __('Copy', 'taxmod-stock'), __('Copy place type', 'taxmod-stock'), $body, 'booking', 'artkopieren-' . $type, __('Copy', 'taxmod-stock'), '', $this->copyIcon())
            . '</form>';
    }

    /**
     * D-1090, «Lagerorte»: what lies at the place and below it, one row per lot and place; a row can be dragged onto a place
     * in the tree (an Umbuchung, D-1039).
     */
    private function placeStock(int $place, LocationTree $tree): string
    {
        $s      = $this->stock->structure();
        $ledger = $this->stock->ledger();
        $lots   = $this->stock->table('lot');
        $things = $this->stock->things()->all();
        $places = $this->stock->places();
        $flags  = $this->stock->reservedPlaces();
        $byPlace = [];

        foreach ($ledger->stockByPlace() as $lot => $at) {
            foreach ($at as $where => $quantity) {
                if ($quantity > 0.0) {
                    $byPlace[$where][$lot] = $quantity;
                }
            }
        }

        $body  = '';
        $depth = count($tree->lineOf($place));
        // Stefan 21.11.2026: «Wareneingang › AMZ-IMP» holds 1056 lots — drawn at once, three dialogs each, the page died. One page
        // of rows at a time (D-1545), and only that page is read and drawn (CD-7).
        $rows  = [];

        foreach ($tree->withAllBelow($place) as $where) {
            foreach ($byPlace[$where] ?? [] as $lot => $quantity) {
                $rows[] = [$where, $lot, $quantity];
            }
        }

        // Plan 1.1 P1 (Stefan 22.12. «Set bleibt zusammen … Unterpositionen eingeklappt»): a set's parts lying here follow their head, folded.
        [$rows, $partOf] = $this->setPartsFolded($rows);
        $count = count($rows);
        $paged = absint($_GET['paged'] ?? 1);
        // Earth 23.12. (set on page 3 of 132 lots): pages count the visible rows; a set's folded parts stay on its head's page.
        $blocks = SetFold::blocks($rows, $partOf);
        $rows   = array_merge([], ...ListView::page($blocks, $paged, self::PER_PAGE));
        $charges = $this->charges(array_values(array_unique(array_column($rows, 1))));
        $partsOf = array_count_values($partOf);
        $partsOf === [] || self::setFoldAssets();

        $rowThings = array_map(static fn (int $lot): int => (int) $lots->first($lot, $s->field('lot_thing')), array_column($rows, 1));
        $this->prefetchRowFacts($rowThings);
        // D-1504: the unit each row's quantity is in, for the Umbuchen dialog a drop opens — shown only, never read back.
        $rowUnits = $this->stock->unitWords(array_values(array_unique($rowThings)));
        // Stefan 30.11. 20:27: «Umbuchen» proposes the material's Standard-Lagerort, never the goods receipt; without one he chooses.
        $homes    = $this->stock->homePlaces(array_values(array_unique($rowThings)));

        foreach ($rows as [$where, $lot, $quantity]) {
            $thing = (int) $lots->first($lot, $s->field('lot_thing'));
            $inner = $where === $place ? '' : implode(' › ', array_slice(explode(' › ', $tree->pathOf($where)), $depth));
            $head  = $partOf[$lot] ?? 0;
            $fold  = isset($partsOf[$lot]) ? ' ' . ListPage::button(
                sprintf(/* translators: %d: kinds of material in the set */ _n('%d kind in the set', '%d kinds in the set', $partsOf[$lot], 'taxmod-stock'), $partsOf[$lot]),
                attributes: ['type' => 'button', 'aria-expanded' => 'false', 'data-taxmod-stock-set-fold' => (string) $lot]
            ) : '';
            $body .= '<tr draggable="true" data-taxmod-stock-lot="' . esc_attr(implode(':', [$lot, $where, $this->plain($quantity), $thing])) . '" data-taxmod-stock-unit="' . esc_attr($rowUnits[$thing] ?? '') . '" class="taxmod-grab' . ($head > 0 ? ' taxmod-list-more taxmod-stock-set-part' : '') . '"'
                . ($head > 0 ? ' data-taxmod-stock-set-of="' . esc_attr((string) $head) . '" hidden' : '') . '>'
                . '<th scope="row" class="check-column">' . ListPage::field(InputKind::Tick, 'selected[]', $lot . ':' . $where . ':' . $thing, ['form' => self::PLACE_FORM, 'label' => __('Select', 'taxmod-stock')]) . '</th>'
                // His question 2026-11-08: «müsste dann nicht eigentlich der Bestand angezeigt werden, anstatt das Material?» —
                // the row is a lot, so the lot stands first and leads to its own line in the material's Bestand.
                . '<td>' . \Taxmod\WordPress\Admin\Link::to($this->lotUrl($thing, $lot), '#' . $lot) . '</td>'
                . '<td>' . \Taxmod\WordPress\Admin\Link::to($this->lotUrl($thing, $lot), $things[$thing] ?? '#' . $thing) . $fold . '</td>'
                . '<td>' . esc_html($inner) . $this->reservedMark($where, $flags) . '</td>'
                . '<td>' . esc_html(ListPage::number($quantity)) . '</td>'
                . '<td>' . ListPage::dateCell(substr((string) $lots->first($lot, $s->field('lot_date')), 0, 10)) . '</td>'
                . '<td class="taxmod-right taxmod-nowrap">' . $this->transferDialog($thing, $lot, $where, $quantity, $places, $place, preset: $homes[$thing] ?? 0)
                . ' ' . $this->bookOutDialog($thing, $lot, $where, $quantity)
                . $this->splitDialog($thing, $lot, $where, $quantity)
                . ' ' . $this->materialChangeDialog($thing, $lot, $place)
                // His word 2026-11-08: «Massenfunktion ist da, aber das Drucken pro Posten».
                . ' ' . $this->lotLabel($thing, $lot, (string) ($things[$thing] ?? ''), $charges[$lot] ?? '') . '</td></tr>';
        }

        $structure = add_query_arg(['page' => self::PAGE, 'tab' => 'lagerstruktur', 'ort' => $place], admin_url('admin.php'));

        // His wish 2026-11-11: «vom Platzbestand … nicht wieder zurück zur Layout-Sicht» — the counterpart of
        // «Zur Bestandsansicht» (D-1224), first in the toolbar (D-1308).
        // D-1526: «Zur Layout-Sicht» stands in the one bar, not in a row of its own.
        return $this->placeRecord($place, $tree, 'lagerorte', ''
            // His word 2026-11-14: «in Lagerplatzbestand … sieht irgendwie die Leiste oben noch anders aus als in anderen» — the
            // count stands in the list's bar like everywhere, and the bar stands also when nothing lies here.
            . $this->placeLotsBar($place, $count, ListPage::button(__('To the layout view', 'taxmod-stock'), $structure) . ' ' . $this->inventoryOpenButton($place, 'lagerorte') . $this->inventoryOpenLink())
            . \Taxmod\WordPress\Admin\Table::list([[__('Lot', 'taxmod-stock'), '6em'], [__('Material', 'taxmod-stock'), ''], [__('Sub-place', 'taxmod-stock'), '12em'], [__('Quantity', 'taxmod-stock'), '6em'], [__('Booking date', 'taxmod-stock'), '8em']], $body === '' ? $this->noItems(5) : $body)
            . ListPage::pagination(count($blocks), $paged, self::PER_PAGE, static fn (array $args): string => add_query_arg($args + ['page' => self::PAGE, 'tab' => 'lagerorte', 'ort' => $place], admin_url('admin.php'))));
    }

    /**
     * What lies at no known place, so nothing in stock goes missing from the overview.
     *
     * @param array<int, array{name: string, lots: int, things: list<int>}> $rows
     */
    private function unplacedStock(array $rows): string
    {
        if (! isset($rows[0])) {
            return '';
        }

        $things = $this->stock->things()->all();

        return '<h3>' . esc_html__('without storage place', 'taxmod-stock') . '</h3><p>'
            . implode(', ', array_map(fn (int $thing): string => \Taxmod\WordPress\Admin\Link::to($this->thingUrl($thing, 'bestand'), $things[$thing] ?? '#' . $thing), $rows[0]['things'])) . '</p>';
    }

    /** Where a form of the split page goes back to: the same tab with the same place open. */
    private function returnFields(string $tab, int $place): string
    {
        return '<input type="hidden" name="return_tab" value="' . esc_attr($tab) . '"><input type="hidden" name="return_ort" value="' . esc_attr((string) $place) . '">';
    }

    /** D-1090: «Neuer Lagerort» (on top) or «Neuer Unterort» of a place, in the shared dialog. */
    private function newPlaceDialog(int $parent, string $tab): string
    {
        $s        = $this->stock->structure();
        $projects = $this->stock->projects();
        $types    = $this->stock->placeTypes()->names();
        $body     = '<input type="hidden" name="new_parent" value="' . esc_attr((string) $parent) . '">'
            . '<label class="taxmod-block">' . esc_html__('Name', 'taxmod-stock') . '<br>' . ListPage::field(InputKind::Line, 'name', '', ['required' => true, 'size' => 40]) . '</label>'
            // D-1123: a kind decides whether the place moves and brings its parts along (Alex: nine drawers).
            . ($types === [] ? '' : '<div class="taxmod-space-above-half">' . esc_html__('Place type', 'taxmod-stock') . '<br>' . $this->recordChoice('place_type', 'location_type') . '</div>')
            . '<label class="taxmod-block taxmod-space-above-half">' . ListPage::field(InputKind::Tick, 'movable', '1') . ' ' . esc_html($types === [] ? __('movable (box, carton)', 'taxmod-stock') : __('movable (box, carton) — without place type', 'taxmod-stock')) . '</label>'
            . ($s->hasField('location_reserved') ? '<label class="taxmod-block">' . ListPage::field(InputKind::Tick, 'reserved', '1') . ' ' . esc_html__('reserved for production', 'taxmod-stock') . '</label>' : '')
            // Stefan 07.12.2026: a new box whose content is not counted yet.
            . ($s->hasField('location_inventory_open') ? '<label class="taxmod-block">' . ListPage::field(InputKind::Tick, 'inventory_open', '1') . ' ' . esc_html__('Stocktaking open (content not counted yet)', 'taxmod-stock') . '</label>' : '')
            . self::placePrintTick()
            // Stefan 22.12.2026: a chosen project fills an empty name with its own (assets/place-name.js).
            . ($projects === [] ? '' : '<div class="taxmod-space-above-half" data-taxmod-stock-name-from-project="1">' . esc_html__('Project', 'taxmod-stock') . '<br>' . $this->recordChoice('project', 'project') . '</div>');

        if ($projects !== []) {
            wp_enqueue_script('taxmod-stock-place-name', plugins_url('assets/place-name.js', dirname(__DIR__, 3) . '/wp_tax_stock.php'), [], (string) TAXMOD_STOCK_VERSION, true);
        }

        return $this->formStart('ort') . $this->returnFields($tab, $parent)
            . ListPage::dialogAction(
                'taxmod-stock-new-place-' . $parent,
                $parent > 0 ? __('New sub-place', 'taxmod-stock') : __('+ New storage place', 'taxmod-stock'),
                $parent > 0 ? sprintf(/* translators: %s: the place, by its path */ __('New sub-place in %s', 'taxmod-stock'), $this->stock->locationTree()->pathOf($parent)) : __('New storage place', 'taxmod-stock'),
                $body,
                'booking',
                'ort',
                __('Create', 'taxmod-stock')
            ) . '</form>';
    }

    /**
     * F49 (Stefan 19.12. «bei Projekten … Button neue Projektbox anlegen»): «Neue Projektbox» on a project's page — a place bound
     * to the project, where it stands chosen in the place tree, its place type and the open stocktaking; it goes back to
     * `$origin`. Empty without the right to set up places or without places bound to projects.
     */
    public function projectBoxDialog(int $project, string $name, string $origin, string $context = ''): string
    {
        $s = $this->stock->structure();

        if ($project <= 0 || ! $s->hasField('location_project') || ! current_user_can(StockRights::ofKind('ort'))) {
            return '';
        }

        $types  = $this->stock->placeTypes()->names();
        $choice = (string) apply_filters('taxmod_record_chooser', '', [
            'name'         => 'new_parent',
            'node'         => $s->node('location'),
            'parent_field' => $s->field('location_parent'),
            'label_field'  => $this->stock->placeWords(),
            'inline'       => true,
        ]);
        $body   = '<input type="hidden" name="project" value="' . esc_attr((string) $project) . '">'
            . '<input type="hidden" name="origin" value="' . esc_attr($origin) . '">'
            . ($context === '' ? '' : '<input type="hidden" name="box_context" value="' . esc_attr($context) . '">')
            . self::actForm(array_values(array_filter([
                ['label' => __('Name', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Line, 'name', $name, ['required' => true, 'size' => 40])],
                ['label' => __('Stands in', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Choice, 'new_parent', '0', ['choices' => ['0' => __('— top level —', 'taxmod-stock')], 'lines' => true])
                    . '<div class="taxmod-scroll-50vh">' . $choice . '</div>'],
                $types === [] ? null : ['label' => __('Place type', 'taxmod-stock'), 'control' => $this->recordChoice('place_type', 'location_type'),
                    'hint' => __('The type of the real box, e.g. «Smartbox klein».', 'taxmod-stock')],
                $types === [] ? ['label' => __('Movable', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Tick, 'movable', '1', ['checked' => true]) . ' ' . esc_html__('movable (box, carton)', 'taxmod-stock')] : null,
                $s->hasField('location_inventory_open') ? ['label' => __('Stocktaking', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Tick, 'inventory_open', '1') . ' ' . esc_html__('Stocktaking open (content not counted yet)', 'taxmod-stock')] : null,
                ($tick = self::placePrintTick()) === '' ? null : ['label' => __('Labels', 'taxmod-stock'), 'control' => $tick,
                    'hint' => __('After creating, the box\'s label (K-…) goes to the print service, as its print button prints it.', 'taxmod-stock')],
            ])));

        return $this->formStart('ort') . ListPage::dialogAction('taxmod-stock-project-box-' . $project, __('+ New project box', 'taxmod-stock'),
            __('New project box', 'taxmod-stock'), $body, 'booking', 'ort', __('Create', 'taxmod-stock'), '', self::icon('ICON_NEW')) . '</form>';
    }

    /**
     * Stefan 02.01.2027 («Anlage neuer Fertigungsauftrag … sollte es möglich sein, das Gebinde anzulegen»): the fields of «Neue
     * Projektbox» for another module's form, never a dialog of their own (no dialog in a dialog) — name (the project's), where it
     * stands (where the project's boxes stand, on top), place type, open stocktaking and «Etikett drucken», ticked. Each field is
     * named `<prefix>_<field>`. Empty without the right to set up places or without places bound to projects.
     */
    public function newBoxFields(int $project, string $name, string $prefix, string $form = ''): string
    {
        $s = $this->stock->structure();

        if ($project <= 0 || $prefix === '' || ! $s->hasField('location_project') || ! current_user_can(StockRights::ofKind('ort'))) {
            return '';
        }

        $tree    = $this->stock->locationTree();
        $parents = array_count_values(array_map(static fn (int $box): int => $tree->parentOf($box), array_keys(array_filter($this->stock->projectBoxes(), static fn (int $p): bool => $p === $project))));
        arsort($parents);
        $parents = array_values(array_filter(array_keys($parents)));
        $field   = static fn (string $label, string $control, string $hint = ''): string => '<div class="taxmod-dialog-field taxmod-mf-field">' . esc_html($label) . '<br>' . $control
            . ($hint === '' ? '' : '<br><span class="description">' . esc_html($hint) . '</span>') . '</div>';
        $print   = class_exists(PrintService::class) && PrintService::isSetUp();

        return $field(__('Name of the new box', 'taxmod-stock'), ListPage::field(InputKind::Line, $prefix . '_name', $name, ['required' => true, 'size' => 40]))
            . $field(__('Stands in', 'taxmod-stock'), $this->stock->placeChooser($prefix . '_parent', $parents[0] ?? 0, $form, preferred: $parents, shared: true, title: __('Stands in', 'taxmod-stock')))
            . ($this->stock->placeTypes()->names() === [] ? '' : $field(__('Place type', 'taxmod-stock'), $this->recordChoice($prefix . '_type', 'location_type', $form), __('The type of the real box, e.g. «Smartbox klein».', 'taxmod-stock')))
            . ($s->hasField('location_inventory_open') ? '<label class="taxmod-dialog-field taxmod-mf-field">' . ListPage::field(InputKind::Tick, $prefix . '_inventory_open', '1') . ' ' . esc_html__('Stocktaking open (content not counted yet)', 'taxmod-stock') . '</label>' : '')
            . ($print ? '<label class="taxmod-dialog-field taxmod-mf-field">' . ListPage::field(InputKind::Tick, $prefix . '_print', '1', ['checked' => true]) . ' ' . esc_html__('Print label', 'taxmod-stock') . '</label>' : '');
    }

    /**
     * Stefan 02.01.2027: the unwritten changes of the box posted through {@see self::newBoxFields()} (ref «ort») and whether its
     * label is to be printed once written.
     *
     * @return array{changes: list<array<string, mixed>>, print: bool}
     */
    public static function newBoxChanges(StockService $stock, int $project, string $prefix): array
    {
        $changes = $stock->projectBoxChanges(
            sanitize_text_field(wp_unslash((string) ($_POST[$prefix . '_name'] ?? ''))),
            absint($_POST[$prefix . '_parent'] ?? 0),
            $project,
            absint($_POST[$prefix . '_type'] ?? 0),
            ! empty($_POST[$prefix . '_inventory_open'])
        );

        return ['changes' => $changes, 'print' => ! empty($_POST[$prefix . '_print'])];
    }

    /**
     * D-1093, his word «löschen mit vorsicht dann muss bestand im ast hochwandern» (again 2026-11-09: «wenn wir den löschen muss
     * der gesamte bestand in den vater wechseln»): the bin of a place, its dialog saying what goes where first; refused ones
     * show it greyed with the reason.
     */
    private function archivePlaceDialog(int $place): string
    {
        // F42 rest (2.0): a place laid still keeps the bookings that name it; it is chosen no more and leaves the stock tree.
        if (! $this->stock->structure()->hasField('retired') || ! current_user_can(StockRights::ofKind('ortarchivieren'))) {
            return '';
        }

        $back = isset($this->stock->retiredPlaces()[$place]);

        if (! $back && ($why = $this->stock->placeRetireRefused($place)) !== '') {
            $why = sprintf(/* translators: %s: the reason */ __('Cannot be archived: %s', 'taxmod-stock'), $why);

            return ListPage::iconButton('archive', $why, disabled: $why);
        }

        $body = $back
            ? '<p>' . esc_html__('Make this place and those below it choosable again?', 'taxmod-stock') . '</p>'
            : '<p>' . esc_html__('Archive this place and every place below it?', 'taxmod-stock') . '</p><p class="description">'
                . esc_html__('Nothing lies there. It is left out of the choosers and the stock tree; bookings and records still name it. Back: «Reactivate» here.', 'taxmod-stock') . '</p>';
        $kind = ($back ? 'ortaktivieren-' : 'ortarchivieren-') . $place;

        return $this->formStart('lagerstruktur') . $this->returnFields('lagerstruktur', $place)
            . ListPage::dialogAction('taxmod-stock-archive-place-' . $place, $back ? __('Reactivate', 'taxmod-stock') : __('Archive', 'taxmod-stock'),
                $back ? __('Reactivate storage place', 'taxmod-stock') : __('Archive storage place', 'taxmod-stock'), $body, 'booking', $kind,
                $back ? __('Reactivate', 'taxmod-stock') : __('Archive', 'taxmod-stock'), '', $back ? 'undo' : 'archive')
            . '</form>';
    }

    private function deletePlaceDialog(int $place, LocationTree $tree): string
    {
        $plan = $this->stock->placeDeletion($place);
        $icon = defined(ListPage::class . '::ICON_DELETE') ? ListPage::ICON_DELETE : 'trash';

        if ($plan['refused'] !== '') {
            $why = sprintf(/* translators: %s: the reason */ __('Cannot be deleted: %s', 'taxmod-stock'), $plan['refused']);

            return ListPage::iconButton($icon, $why, disabled: $why);
        }

        $to   = $plan['parent'] > 0 ? $tree->pathOf($plan['parent']) : __('— top level —', 'taxmod-stock');
        $body = '<p>' . esc_html(sprintf(/* translators: %s: the place, by its path */ __('Delete «%s»?', 'taxmod-stock'), $tree->pathOf($place))) . '</p>';

        if ($plan['children'] === []) {
            $body .= $this->deletionMoves($plan, $to);
        } else {
            // His word 2026-11-09 «unterort in den vater verschieben der andere ist unterot mit löschen»: both ways, each saying first what it does.
            $all   = $this->stock->placeDeletion($place, true);
            $body .= ListPage::field(InputKind::Choice, 'below', '0', ['choices' => ['0' => __('Hang sub-places into the parent place', 'taxmod-stock')], 'lines' => true])
                . $this->deletionMoves($plan, $to)
                . ListPage::field(InputKind::Choice, 'below', '', ['choices' => ['1' => __('Also delete sub-places', 'taxmod-stock')], 'locked' => $all['refused'] === '' ? [] : ['1'], 'lines' => true])
                . ($all['refused'] === ''
                    ? $this->deletionMoves($all, $to)
                    : '<p class="description">' . esc_html(sprintf(/* translators: %s: the reason */ __('Cannot be deleted: %s', 'taxmod-stock'), $all['refused'])) . '</p>');
        }

        // Nacht-Review 12.12. (lager-stockpage Nr. 3, D-1701): an act that books an Umbuchung is refused by the Undo — said before, not after.
        $body .= '<p class="description">' . esc_html($plan['lots'] === [] && ($plan['children'] === [] || $all['lots'] === [])
            ? __('Everything in one step; back via the list of recent changes.', 'taxmod-stock')
            : __('Everything in one step. If goods lie there, they are transferred: then the step is a booking and cannot be undone via the recent changes.', 'taxmod-stock')) . '</p>';

        return $this->formStart('lagerstruktur') . $this->returnFields('lagerstruktur', $place)
            . ListPage::dialogAction('taxmod-stock-delete-place-' . $place, __('Delete', 'taxmod-stock'), __('Delete storage place', 'taxmod-stock'), $body, 'booking', 'ortloeschen-' . $place, __('Delete', 'taxmod-stock'), '', $icon)
            . '</form>';
    }

    /**
     * D-1093: what one way of deleting a place does, as a list.
     *
     * @param array{parent: int, gone: list<int>, lots: list<\TaxmodStock\Core\TransferRow>, children: list<int>, lager: list<int>, groups: list<int>, refused: string} $plan
     */
    private function deletionMoves(array $plan, string $to): string
    {
        $below = count($plan['gone']) - 1;
        $moves = array_filter([
            /* translators: 1: count, 2: the parent place */
            count($plan['lots']) > 0 ? sprintf(_n('%1$d lot is transferred to %2$s.', '%1$d lots are transferred to %2$s.', count($plan['lots']), 'taxmod-stock'), count($plan['lots']), $to) : '',
            /* translators: 1: count, 2: the parent place */
            count($plan['children']) > 0 ? sprintf(_n('%1$d sub-place then hangs at %2$s.', '%1$d sub-places then hang at %2$s.', count($plan['children']), 'taxmod-stock'), count($plan['children']), $to) : '',
            /* translators: %d: count */
            $below > 0 ? sprintf(_n('%d sub-place is deleted too.', '%d sub-places are deleted too.', $below, 'taxmod-stock'), $below) : '',
            /* translators: 1: count, 2: the parent place */
            count($plan['lager']) + count($plan['groups']) > 0 ? sprintf(__('%1$d materials and groups then name %2$s as default storage place.', 'taxmod-stock'), count($plan['lager']) + count($plan['groups']), $to) : '',
        ]);

        return $moves === [] ? '<p>' . esc_html__('The place is empty.', 'taxmod-stock') . '</p>' : '<ul class="taxmod-bullets">' . implode('', array_map(static fn (string $m): string => '<li>' . esc_html($m) . '</li>', $moves)) . '</ul>';
    }

    /** D-1342: the red ⊘ of a blocked lot, its reason as tooltip. */
    public static function blockedMark(string $reason = ''): string
    {
        /* translators: %s: why the lot is blocked */
        $why = $reason === '' ? __('Blocked: still has to be tested', 'taxmod-stock') : sprintf(__('Blocked: %s', 'taxmod-stock'), $reason);

        return ' <span class="taxmod-stock-blocked taxmod-alert taxmod-bold" title="' . esc_attr($why) . '" aria-label="' . esc_attr($why) . '">⊘</span>';
    }

    /** His report 2026-11-09 «speichern knopf … immer noch text nicht icon»: the modeller's one save button, the diskette, the word its tooltip. */
    public static function saveButton(string $word = ''): string
    {
        $word = $word === '' ? __('Save', 'taxmod-stock') : $word;

        return \Taxmod\Core\Renderer\ControlMarkup::button(\Taxmod\Core\Renderer\Control::saving('submit', '1', $word, $word));
    }

    /** D-1273, his wish «icon für kopieren»: every «Kopieren» is the modeller's copy icon, the word its tooltip (modeller 0.2.49). */
    private function copyIcon(): string
    {
        return defined(ListPage::class . '::ICON_COPY') ? ListPage::ICON_COPY : '';
    }

    /** D-1130: «Kopieren» of a place — its name proposed with «(Kopie)», the places inside it on request. */
    /** D2 (D-1320): a place of a type with parts, still empty, gets the places its type brings along. */
    private function subPlacesButton(int $place): string
    {
        return $this->formStart('unterplaetze-' . $place) . $this->returnFields('lagerstruktur', $place)
            . ListPage::button(__('Create sub-places', 'taxmod-stock')) . '</form>';
    }

    /** D-1315: where the claimed field «Platzart» leads — the place's page with «Platzart ändern …» open. */
    public static function kindChangeUrl(int $place): string
    {
        return add_query_arg(['page' => self::PAGE, 'tab' => 'lagerstruktur', 'ort' => $place, 'artwechsel' => 1], admin_url('admin.php'));
    }

    /**
     * D-1315 (Gesamtkonzept D3): «Platzart ändern …» — the new kind, and for a place with places inside where their stock goes;
     * no way is preselected. Moves only as an «Umbuchung» (D-1233).
     */
    private function kindChangeDialog(int $place, LocationTree $tree): string
    {
        $types = $this->stock->placeTypes();
        $now   = $this->stock->kindOf($place);
        $plan  = $this->stock->placeKindChange($place, $now);

        if ($types->names() === []) {
            return '';
        }

        if ($plan['refused'] !== '') {
            return ListPage::button(__('Change place type …', 'taxmod-stock'), attributes: ['type' => 'button', 'disabled' => '', 'title' => $plan['refused']]);
        }

        $options = [];

        foreach ($types->names() as $type => $name) {
            $count    = count($types->brought($type));
            /* translators: 1: kind of place, 2: number of places it brings along */
            $options[$type] = sprintf(_n('%1$s (%2$d sub-place)', '%1$s (%2$d sub-places)', $count, 'taxmod-stock'), $name, $count);
        }

        $body = '<label class="taxmod-block">' . esc_html__('New place type', 'taxmod-stock') . '<br>' . SelectMarkup::of('place_type', $options, null, true, '', ['required' => 'required', 'class' => 'taxmod-full-width'], true, __('— choose —', 'taxmod-stock'), [$now]) . '</label>';

        if ($plan['ways'] === []) {
            $body .= '<p class="description">' . esc_html__('The place has no sub-places; the new type brings its own.', 'taxmod-stock') . '</p>';
        } else {
            /* translators: %d: number of places inside so far */
            $body .= '<p>' . esc_html(sprintf(_n('So far %d sub-place. Where does what lies in it go?', 'So far %d sub-places. Where does what lies in them go?', $plan['old'], 'taxmod-stock'), $plan['old'])) . '</p>';
            $ways  = [
                \TaxmodStock\Core\PlaceKindChange::WAY_PARENT => __('Everything onto the place itself', 'taxmod-stock'),
                \TaxmodStock\Core\PlaceKindChange::WAY_FIT    => __('In order: same number 1:1, otherwise as much as fits, the rest onto the place itself', 'taxmod-stock'),
                \TaxmodStock\Core\PlaceKindChange::WAY_SPREAD => __('Spread over the new sub-places (round robin)', 'taxmod-stock'),
            ];

            $body .= ListPage::field(InputKind::Choice, 'way', '', ['choices' => array_combine($plan['ways'], array_map(static fn (string $way): string => $ways[$way], $plan['ways'])), 'required' => true, 'lines' => true]);

            $body .= '<p class="description">' . esc_html__('Booked as a transfer; boxes in it move along. The old sub-places are removed.', 'taxmod-stock') . '</p>';
        }

        $switch = 'taxmod-stock-kind-' . $place;
        $html   = $this->formStart('lagerstruktur') . $this->returnFields('lagerstruktur', $place)
            . ListPage::dialogAction($switch, __('Change place type …', 'taxmod-stock'), sprintf(/* translators: %s: the place, by its path */ __('Change place type: %s', 'taxmod-stock'), $tree->pathOf($place)), $body, 'booking', 'artwechsel-' . $place, __('Change', 'taxmod-stock'))
            . '</form>';

        // The claimed field's button (D-1334) lands here with the dialog open.
        return absint($_GET['artwechsel'] ?? 0) === 1 ? (string) preg_replace('/(id="' . preg_quote($switch, '/') . '")/', '$1 checked', $html, 1) : $html;
    }

    private function copyPlaceDialog(int $place, LocationTree $tree, int $inside): string
    {
        $name = sprintf(/* translators: %s: the name of the original place */ __('%s (copy)', 'taxmod-stock'), $tree->titleOf($place));
        $body = '<label class="taxmod-block">' . esc_html__('Name', 'taxmod-stock') . '<br>' . ListPage::field(InputKind::Line, 'name', $name, ['required' => true, 'size' => 40]) . '</label>'
            . ($inside > 0 ? '<label class="taxmod-block taxmod-space-above-half">' . ListPage::field(InputKind::Tick, 'below', '1') . ' '
                . esc_html(sprintf(/* translators: %d: number of places inside */ _n('Also copy sub-place (%d)', 'Also copy sub-places (%d)', $inside, 'taxmod-stock'), $inside)) . '</label>' : '')
            . '<p class="description">' . esc_html__('The copy stands next to the original, with the same fields without short code. What lies there is not copied.', 'taxmod-stock') . '</p>';

        return $this->formStart('lagerstruktur') . $this->returnFields('lagerstruktur', $place)
            . ListPage::dialogAction('taxmod-stock-copy-place-' . $place, __('Copy', 'taxmod-stock'), __('Copy storage place', 'taxmod-stock'), $body, 'booking', 'ortkopieren-' . $place, __('Copy', 'taxmod-stock'), '', $this->copyIcon())
            . '</form>';
    }

    /**
     * The modeller's record chooser for one value — the same everywhere (his rule 2026-11-03: «tree chooser bzw wenn es nicht
     * hierarchich ist selct feld … beides mit suchfield genormt über das ganze projekt»); 
     *
     */
    /** B14: a record named in a text opens on its own page, where a module keeps it (filter taxmod_record_home); else plain text. */
    private function recordLink(int $record, string $text): string
    {
        $url = apply_filters('taxmod_record_home', null, $record, 0, 0);

        return is_string($url) && $url !== '' ? \Taxmod\WordPress\Admin\Link::to($url, $text) : esc_html($text);
    }

    /**
     * Stefan 02.01.2027 «den Bezug von Platine zu den Fertigmaterialien herstellen» (1:n, one per assembly): at a bare board
     * every finished and kit material of its revision, at a finished material its bare board — each a link, with the revision.
     */
    private function boardKinLine(int $thing, int $node, \TaxmodStock\Core\Table $table): string
    {
        $s    = $this->stock->structure();
        $own  = $s->hasField('thing_revision') && isset($this->stock->fieldsOf($node)[$s->field('thing_revision')])
            ? (int) ($table->first($thing, $s->field('thing_revision')) ?? 0) : 0;
        $kin  = $this->stock->boardKin($thing, $own);

        if ($kin['revision'] <= 0) {
            return '';
        }

        $boards = array_values(array_diff($kin['boards'], [$thing]));
        $made   = array_values(array_diff($kin['made'], [$thing]));
        $names  = $this->stock->recordLabels([...$kin['projects'], $kin['revision'], ...$boards, ...$made]);
        $links  = fn (array $ids): string => implode(' · ', array_map(fn (int $id): string => \Taxmod\WordPress\Admin\Link::to($this->thingUrl($id, 'bestand'), (string) ($names[$id] ?? '') === '' ? '#' . $id : (string) $names[$id]), $ids));
        $rows   = $kin['projects'] === [] ? [] : [esc_html__('Project', 'taxmod-stock') . ': ' . implode(' · ', array_map(fn (int $id): string => $this->recordLink($id, (string) ($names[$id] ?? '#' . $id)), $kin['projects']))];
        $rows[] = esc_html__('Revision', 'taxmod-stock') . ': ' . $this->recordLink($kin['revision'], (string) ($names[$kin['revision']] ?? '#' . $kin['revision']));

        if ($own > 0) {
            $rows[] = esc_html__('Bare board', 'taxmod-stock') . ': ' . ($boards === [] ? esc_html__('none yet', 'taxmod-stock') : $links($boards));
        }

        $rows[] = esc_html__('Finished materials', 'taxmod-stock') . ': ' . ($made === [] ? esc_html__('none yet', 'taxmod-stock') : $links($made));

        return '<p class="taxmod-board-kin">' . implode('<br>', $rows) . '</p>';
    }

    /** B14: a place named in a list opens its stock view. */
    private function placeLink(int $place, string $text): string
    {
        return $place > 0 ? \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => self::PAGE, 'tab' => 'lagerorte', 'ort' => $place], admin_url('admin.php')), $text) : esc_html($text);
    }

    private function recordChoice(string $name, string $node, string $form = ''): string
    {
        $s      = $this->stock->structure();
        $choice = (string) apply_filters('taxmod_record_chooser', '', array_filter([
            'name'        => $name,
            'form'        => $form,
            'node'        => $s->node($node),
            'label_field' => $s->field('label'),
            // F42 rest (2.0 item 35): an archived place type is chosen no more.
            'exclude'     => $node === 'location_type' ? array_keys($this->stock->retiredPlaceTypes()) : [],
        ]));

        return $choice;
    }

    /** D-1090: «Verschieben» — the new place chosen in the same tree, the place itself and what lies in it left out. */
    private function movePlaceDialog(int $place, LocationTree $tree): string
    {
        $s      = $this->stock->structure();
        $name   = 'parent[' . $place . ']';
        $parent = $tree->parentOf($place);
        $choice = (string) apply_filters('taxmod_record_chooser', '', [
            'name'         => $name,
            'node'         => $s->node('location'),
            'parent_field' => $s->field('location_parent'),
            'label_field'  => $this->stock->placeWords(),
            'exclude'      => [$place],
            'preselected'  => $parent > 0 ? $parent : null,
            'inline'       => true,
        ]);
        $body = ListPage::field(InputKind::Choice, $name, (string) $parent, ['choices' => ['0' => __('— top level —', 'taxmod-stock')], 'lines' => true])
            . '<div class="taxmod-scroll-50vh">' . $choice . '</div>'
            . '<p class="description">' . esc_html($tree->isMovable($place) && $this->stock->relocates()
                ? __('Everything that lies in it moves along; the move is recorded as transaction «Relocation».', 'taxmod-stock')
                : __('Everything that lies in it moves along.', 'taxmod-stock')) . '</p>';

        return $this->formStart('lagerstruktur') . $this->returnFields('lagerstruktur', $place)
            . ListPage::dialogAction('taxmod-stock-move-place-' . $place, __('Move', 'taxmod-stock'), __('Move to', 'taxmod-stock'), $body, 'booking', 'umhaengen-' . $place, __('Move', 'taxmod-stock'))
            . '</form>';
    }

    /**
     * D-1090: what a drop on the tree asks before it acts — a place onto a place (Verschieben), a lot onto a place
     * (Umbuchung). The modeller only reports the drop; this script fills the dialog and opens it.
     */
    private function dropDialogs(string $tab, int $place, LocationTree $tree): string
    {
        $paths   = [0 => __('— top level —', 'taxmod-stock')];
        $movable = [];

        foreach (array_keys($this->stock->places()) as $id) {
            $paths[$id] = $tree->pathOf($id);

            if ($tree->isMovable($id)) {
                $movable[] = $id;
            }
        }

        $hangBody = '<input type="hidden" class="taxmod-stock-drop-parent" value="0">'
            . '<p class="taxmod-stock-drop-text taxmod-flush"></p>'
            . '<p class="description taxmod-stock-drop-box" hidden>' . esc_html__('The move is recorded as transaction «Relocation».', 'taxmod-stock') . '</p>';
        $lotBody  = '<input type="hidden" name="thing" value=""><input type="hidden" name="lot" value=""><input type="hidden" name="from" value=""><input type="hidden" name="location" value="">'
            . '<p class="taxmod-stock-drop-text taxmod-flush-top"></p>'
            . self::actForm([['label' => __('Quantity', 'taxmod-stock'), 'control' => ListPage::quantity('quantity', ''),
                'hint' => __('Books the quantity off the previous place and onto the new one, as transaction «Transfer».', 'taxmod-stock')]]);

        $texts = [
            'hang' => __('Move «%1$s» to «%2$s»? Everything that lies in it moves along.', 'taxmod-stock'),
            'lot'  => __('Transfer lot #%1$s from «%2$s» to «%3$s».', 'taxmod-stock'),
        ];

        return PageAssets::style('taxmod-stock-stockpage-style-1', '.taxmod-stock-drop-dialogs .taxmod-dialog-open{display:none}.taxmod-stock-place-actions form{display:inline}') . '<div class="taxmod-stock-drop-dialogs">'
            . $this->formStart('lagerstruktur') . $this->returnFields($tab, $place)
            . ListPage::dialogAction('taxmod-stock-drop-place', __('Move', 'taxmod-stock'), __('Move storage place', 'taxmod-stock'), $hangBody, 'booking', 'umhaengen-0', __('Move', 'taxmod-stock'))
            . '</form>'
            . $this->formStart('umbuchen') . $this->returnFields($tab, $place)
            . ListPage::dialogAction('taxmod-stock-drop-lot', __('Move stock', 'taxmod-stock'), __('Transfer stock lot', 'taxmod-stock'), $lotBody, 'booking', 'umbuchen', __('Move stock', 'taxmod-stock'))
            . '</form>'
            // D-1095: «davor»/«danach» reorders at once — it moves nothing and is undone by dragging back.
            . str_replace('<form ', '<form class="taxmod-stock-rank-form" ', $this->formStart('reihenfolge')) . $this->returnFields($tab, $place)
            . '<input type="hidden" name="place" value=""><input type="hidden" name="target" value=""><input type="hidden" name="where" value="">'
            . '</form></div>'
            . PageAssets::script('taxmod-stock-stockpage-script-2', '(function(){'
            . 'document.addEventListener("taxmod-record-drop",function(e){var d=e.detail,g;if(d.record===null||(d.where!=="before"&&d.where!=="after")){return;}'
            . 'e.stopImmediatePropagation();g=document.querySelector(".taxmod-stock-rank-form");g.elements.place.value=d.record;g.elements.target.value=d.target;g.elements.where.value=d.where;g.requestSubmit();},true);'
            . 'var paths=' . wp_json_encode((object) $paths) . ',movable=' . wp_json_encode($movable) . ',texts=' . wp_json_encode($texts) . ';'
            . 'function fill(t,a){return t.replace(/%(\\d)\\$s/g,function(m,n){return a[parseInt(n,10)-1];});}'
            . 'function open(id){var sw=document.getElementById(id);sw.checked=true;sw.dispatchEvent(new Event("change",{bubbles:true}));return sw.closest("form");}'
            . 'document.addEventListener("dragstart",function(e){var r=e.target.closest&&e.target.closest("[data-taxmod-stock-lot]");if(!r){return;}e.dataTransfer.effectAllowed="move";e.dataTransfer.setData("application/x-taxmod-item","lot:"+r.getAttribute("data-taxmod-stock-lot")+":"+encodeURIComponent(r.getAttribute("data-taxmod-stock-unit")||""));});'
            . 'document.addEventListener("taxmod-record-drop",function(e){var d=e.detail,f;'
            . 'if(d.record!==null){f=open("taxmod-stock-drop-place");var p=f.querySelector(".taxmod-stock-drop-parent");p.name="parent["+d.record+"]";p.value=d.target;'
            . 'f.querySelector("button[name=booking]").value="umhaengen-"+d.record;f.querySelector(".taxmod-stock-drop-text").textContent=fill(texts.hang,[paths[d.record]||"#"+d.record,paths[d.target]||"#"+d.target]);'
            . 'f.querySelector(".taxmod-stock-drop-box").hidden=movable.indexOf(d.record)<0;return;}'
            . 'if(!d.item||d.item.indexOf("lot:")!==0||d.target===0){return;}var x=d.item.split(":");if(parseInt(x[2],10)===d.target){return;}f=open("taxmod-stock-drop-lot");'
            . 'f.elements.lot.value=x[1];f.elements.from.value=x[2];f.elements.quantity.value=x[3];f.elements.thing.value=x[4];f.elements.location.value=d.target;var u=f.querySelector(".taxmod-quantity-unit");if(u){u.textContent=decodeURIComponent(x[5]||"");}'
            . 'f.querySelector(".taxmod-stock-drop-text").textContent=fill(texts.lot,[x[1],paths[x[2]]||"#"+x[2],paths[d.target]||"#"+d.target]);});'
            . '})();');
    }

    /** A quantity as the forms take it: a dot, no trailing zeros. */
    private function plain(float $quantity): string
    {
        return DecimalText::stored($quantity, 3);
    }

    /** D-1082: «reserviert für Produktion» at the place that carries the flag, «reserviert» at what lies below it. */
    /**
     * Stefan 07.12.2026 «Inventur-Flag an Platz»: the places whose content is not counted yet, the marked ones with everything
     * inside them; ticked or one by one «Inventur abgeschlossen». Its way back is «Inventur wieder öffnen» at the place (D-1611).
     */
    private function inventoryOpenList(): string
    {
        if (! $this->stock->structure()->hasField('location_inventory_open')) {
            return '<div class="notice notice-warning inline"><p>' . esc_html__('The list needs the field «Stocktaking open» at the storage places (fields.location_inventory_open in the stock structure).', 'taxmod-stock') . '</p></div>';
        }

        $tree  = $this->stock->locationTree();
        $open  = $this->stock->inventoryOpen();
        $rows  = LocationStock::of($this->stock->structure(), $this->stock->table('lot'), $this->stock->ledger(), $this->stock->places());
        $list  = $open->places();
        $body  = '';

        foreach ($list as ['place' => $place, 'holder' => $holder, 'depth' => $depth]) {
            $own   = $holder === $place;
            $at    = add_query_arg(['page' => self::PAGE, 'tab' => 'lagerorte', 'ort' => $place], admin_url('admin.php'));
            $name  = str_repeat('— ', $depth) . \Taxmod\WordPress\Admin\Link::to($at, (string) (array_reverse(explode(' › ', $tree->pathOf($place)))[0]));
            $body .= '<tr><th scope="row" class="check-column">'
                . ($own ? ListPage::field(InputKind::Tick, 'selected[]', (string) $place, ['form' => self::BULK_FORM, 'label' => __('Select', 'taxmod-stock')]) : '') . '</th>'
                . '<td>' . ($own ? '<strong>' . $name . '</strong>' : $name) . '</td>'
                . '<td>' . esc_html($tree->pathOf($tree->parentOf($place))) . '</td>'
                . '<td>' . esc_html((string) ($rows[$place]['lots'] ?? 0)) . '</td>'
                . '<td class="taxmod-right taxmod-nowrap">' . ($own ? $this->inventoryOpenButton($place, 'inventuroffen') : '') . '</td></tr>';
        }

        $count = sprintf(/* translators: %d: number of places */ _n('%d storage place', '%d storage places', count($list), 'taxmod-stock'), count($list));
        // The ticked marks closed in one act; «Inventur wieder öffnen» at each place is the way back (D-1611).
        $close = ['taxmod-stock-inventory-close' => [__('Stocktaking closed …', 'taxmod-stock'), '<div class="alignleft actions">'
            . ListPage::dialogAction('taxmod-stock-inventory-close', __('Stocktaking closed …', 'taxmod-stock'), __('Close the stocktaking of the selected storage places', 'taxmod-stock'),
                '<p class="description taxmod-flush-top">' . esc_html__('The flag «Stocktaking open» is removed at each ticked storage place, with all places in it. Back: «Reopen stocktaking» at the storage place.', 'taxmod-stock') . '</p>',
                'booking', 'inventurensammelzu', __('Close', 'taxmod-stock'), self::BULK_FORM) . '</div>']];
        $bar   = str_replace(
            ['name="action" id="' . self::BULK_FORM . '-action"', '</form>'],
            ['name="bulk" id="' . self::BULK_FORM . '-action"', '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"></form>'],
            Bar::bulk(self::BULK_FORM, self::ACTION, [], $count, '', false, $close)
        );

        return '<p>' . esc_html__('Storage places whose content is not counted yet, with all places in them. Counting happens by stocktaking at the material; then «Stocktaking closed» here. Back: «Reopen stocktaking» at the storage place.', 'taxmod-stock') . '</p>'
            . $bar
            . \Taxmod\WordPress\Admin\Table::list([[__('Storage place', 'taxmod-stock'), '22em'], [__('Lies in', 'taxmod-stock'), ''], [__('Lot', 'taxmod-stock'), '6em']], $body === '' ? $this->noItems(2) : $body);
    }

    /**
     * The way into the list from «Platzbestand» while any place is open: the list hangs at Platzbestand, no menu item of its
     * own (Bestand keeps its four tiles, D-1472/D-1650).
     */
    private function inventoryOpenLink(): string
    {
        $has    = $this->stock->structure()->hasField('location_inventory_open');
        $count  = $has ? count($this->stock->inventoryOpen()->places()) : 0;
        // D-1611: with nothing open the list still holds the closed counts and their way back.
        $closed = $has && $count === 0 ? count($this->stock->inventoryOpen()->closed()) : 0;
        $url    = add_query_arg(['page' => self::PAGE, 'tab' => 'inventuroffen'], admin_url('admin.php'));

        return match (true) {
            $count > 0  => ' ' . ListPage::button(sprintf(/* translators: %d: places whose count is open */ __('Stocktaking open (%d)', 'taxmod-stock'), $count), $url),
            $closed > 0 => ' ' . ListPage::button(sprintf(/* translators: %d: places whose count was closed */ __('Stocktaking closed (%d)', 'taxmod-stock'), $closed), $url),
            default     => '',
        };
    }

    /**
     * D-1611 (Stefan 08.12. «Architekt hat versagt»): the overview of the way back — every place whose count was closed, each
     * with «Inventur wieder öffnen», and the ticked ones reopened together.
     */
    private function inventoryClosedList(): string
    {
        if (! $this->stock->structure()->hasField('location_inventory_open')) {
            return '';
        }

        $tree  = $this->stock->locationTree();
        $list  = $this->stock->inventoryOpen()->closed();
        $rows  = LocationStock::of($this->stock->structure(), $this->stock->table('lot'), $this->stock->ledger(), $this->stock->places());
        $body  = '';

        foreach ($list as $place) {
            $at    = add_query_arg(['page' => self::PAGE, 'tab' => 'lagerorte', 'ort' => $place], admin_url('admin.php'));
            $body .= '<tr><th scope="row" class="check-column">' . ListPage::field(InputKind::Tick, 'selected[]', (string) $place, ['form' => self::CLOSED_FORM, 'label' => __('Select', 'taxmod-stock')]) . '</th>'
                . '<td>' . \Taxmod\WordPress\Admin\Link::to($at, (string) (array_reverse(explode(' › ', $tree->pathOf($place)))[0])) . '</td>'
                . '<td>' . esc_html($tree->pathOf($tree->parentOf($place))) . '</td>'
                . '<td>' . esc_html((string) ($rows[$place]['lots'] ?? 0)) . '</td>'
                . '<td class="taxmod-right taxmod-nowrap">' . $this->inventoryOpenButton($place, 'inventuroffen') . '</td></tr>';
        }

        $count  = sprintf(/* translators: %d: number of places */ _n('%d storage place', '%d storage places', count($list), 'taxmod-stock'), count($list));
        $reopen = ['taxmod-stock-inventory-reopen' => [__('Reopen stocktaking …', 'taxmod-stock'), '<div class="alignleft actions">'
            . ListPage::dialogAction('taxmod-stock-inventory-reopen', __('Reopen stocktaking …', 'taxmod-stock'), __('Reopen the stocktaking of the selected storage places', 'taxmod-stock'),
                '<p class="description taxmod-flush-top">' . esc_html__('Each ticked storage place gets the flag «Stocktaking open» again, with all places in it.', 'taxmod-stock') . '</p>',
                'booking', 'inventurensammelauf', __('Reopen', 'taxmod-stock'), self::CLOSED_FORM) . '</div>']];
        $bar    = str_replace(
            ['name="action" id="' . self::CLOSED_FORM . '-action"', '</form>'],
            ['name="bulk" id="' . self::CLOSED_FORM . '-action"', '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"></form>'],
            Bar::bulk(self::CLOSED_FORM, self::ACTION, [], $count, '', false, $reopen)
        );

        return '<h3 class="taxmod-space-above-1-5em">' . esc_html__('Stocktaking closed', 'taxmod-stock') . '</h3>'
            . '<p>' . esc_html__('Storage places whose stocktaking was closed. «Reopen stocktaking» sets the flag back.', 'taxmod-stock') . '</p>'
            . $bar
            . \Taxmod\WordPress\Admin\Table::list([[__('Storage place', 'taxmod-stock'), '22em'], [__('Lies in', 'taxmod-stock'), ''], [__('Lot', 'taxmod-stock'), '6em']], $body === '' ? $this->noItems(2) : $body);
    }

    /** The list «Inventur offen» on the start of «Platzbestand», only while a place carries the mark. */
    private function inventoryOpenSection(): string
    {
        if (! $this->stock->structure()->hasField('location_inventory_open') || $this->stock->inventoryOpen()->places() === []) {
            return '';
        }

        return '<h3 class="taxmod-space-above-1-5em">' . esc_html__('Stocktaking open', 'taxmod-stock') . '</h3>' . $this->inventoryOpenList();
    }

    /** The mark beside a place's name: «Inventur offen», also when it comes from a place around it. */
    private function inventoryOpenMark(int $place): string
    {
        $holder = $this->stock->inventoryOpen()->holderOf($place);

        if ($holder === null) {
            return '';
        }

        return ' <a class="taxmod-reserved-badge taxmod-stock-inventory-open" href="' . esc_url(add_query_arg(['page' => self::PAGE, 'tab' => 'inventuroffen'], admin_url('admin.php'))) . '">'
            . esc_html($holder === $place ? __('Stocktaking open', 'taxmod-stock') : sprintf(/* translators: %s: the place carrying the mark */ __('Stocktaking open (via %s)', 'taxmod-stock'), $this->stock->locationTree()->pathOf($holder))) . '</a>';
    }

    /**
     * «Inventur abgeschlossen» on a marked place, «Inventur wieder öffnen» on any other (D-1611) — the place's own mark only;
     * a place inside a marked one is closed with it.
     */
    private function inventoryOpenButton(int $place, string $tab): string
    {
        if (! $this->stock->structure()->hasField('location_inventory_open')) {
            return '';
        }

        $open   = $this->stock->inventoryOpen();
        $marked = $open->isFlagged($place);

        if (! $marked && $open->holderOf($place) !== null) {
            return '';
        }

        $button = ListPage::button($marked ? __('Stocktaking closed', 'taxmod-stock') : __('Reopen stocktaking', 'taxmod-stock'), '', false, 'booking', ($marked ? 'inventurzu-' : 'inventurauf-') . $place);

        return $this->formStart('inventur-' . $place) . ($tab === 'inventuroffen' ? '' : $this->returnFields($tab, $place)) . $button . '</form>';
    }

    private function reservedMark(int $place, \TaxmodStock\Core\ReservedPlaces $flags): string
    {
        $holder = $flags->reservingPlaceOf($place);

        if ($holder === null) {
            return '';
        }

        // Stefan 02.01.2027: a sales box reserves for a sale, not for production.
        $own = $flags->isSaleArea($holder) ? __('reserved for sale', 'taxmod-stock') : __('reserved for production', 'taxmod-stock');

        return ' <span class="taxmod-stock-reserved taxmod-reserved-badge">'
            . esc_html($holder === $place ? $own : __('reserved', 'taxmod-stock')) . '</span>';
    }

    /**
     * B8 (2.0, provisional): a box reserved for a Bezug with a deadline — the dialog says how many lots it takes; greyed with the
     * reason when nothing free lies there.
     */
    private function reserveBoxDialog(int $box): string
    {
        $rows = $this->stock->boxReservationRows($box);

        if ($rows === []) {
            $why = __('Nothing free lies in the box, or it is reserved as a whole already.', 'taxmod-stock');

            return ListPage::button(__('Reserve box for …', 'taxmod-stock'), attributes: ['type' => 'button', 'disabled' => '', 'title' => $why]);
        }

        $choices = [];

        foreach ($this->stock->subjects() as $group => $records) {
            foreach ($records as $id => $word) {
                $choices[$id] = $group . ' · ' . $word;
            }
        }

        $body = '<label class="taxmod-block">' . esc_html__('Reference', 'taxmod-stock') . '<br>' . SelectMarkup::of('subject', $choices, attributes: ['class' => 'taxmod-full-width', 'required' => 'required'], nothingWord: '—') . '</label>'
            . ($this->stock->structure()->hasField('transaction_deadline') ? '<label class="taxmod-block taxmod-space-above-half">' . esc_html__('Deadline (optional)', 'taxmod-stock') . '<br>' . ListPage::field(InputKind::Moment, 'deadline', '', ['note' => 'date']) . '</label>' : '')
            . '<p class="description">' . esc_html(sprintf(
                /* translators: %d: number of stock lots */
                _n('%d stock lot in the box and below is reserved for the reference, each where it lies. Lots reserved already stay as they are; what comes in later is not included.', '%d stock lots in the box and below are reserved for the reference, each where they lie. Lots reserved already stay as they are; what comes in later is not included.', count($rows), 'taxmod-stock'),
                count($rows)
            )) . '</p>';

        return ListPage::dialogAction('taxmod-stock-reserve-box-' . $box, __('Reserve box for …', 'taxmod-stock'), __('Reserve box for a reference', 'taxmod-stock'), $body, 'booking', 'gebindereservieren-' . $box, __('Reserve', 'taxmod-stock'));
    }

    /**
     * D-1082: setting or taking off the flag, asked in the shared dialog — taking it off frees what lies there, so the
     * dialog says how many lots that are.
     */
    private function reserveDialog(int $place, bool $flagged, int $lots): string
    {
        if (! $this->stock->structure()->hasField('location_reserved')) {
            return '';
        }

        $text = $flagged
            ? sprintf(
                /* translators: %d: lots in the place and below it */
                __('The mark is removed; the %d lots there and below are then no longer reserved.', 'taxmod-stock'),
                $lots
            )
            : __('Everything that lies here and at the places below is then reserved: consumption only after transferring out, and already reserved goods do not come in.', 'taxmod-stock');

        return ListPage::dialogAction(
            'taxmod-stock-reserve-' . $place,
            $flagged ? __('Remove mark', 'taxmod-stock') : __('Reserve for production', 'taxmod-stock'),
            $flagged ? __('Lift the place\'s reservation', 'taxmod-stock') : __('Reserved for production', 'taxmod-stock'),
            '<p class="taxmod-flush">' . esc_html($text) . '</p>',
            'booking',
            ($flagged ? 'freigeben-' : 'reservieren-') . $place,
            $flagged ? __('Remove', 'taxmod-stock') : __('Reserve', 'taxmod-stock')
        );
    }

    /**
     * D-1298 keeps the modeller's own control for «Menge»; D-1504 and his finding 21.11.2026 «Die Menge ist wieder nicht
     * einheitswert»: it stands in the one quantity frame with the unit beside it, which the chooser's pick fills ({@see self::unitScript()}).
     */
    private function consumptionQuantity(string $control, string $unit): string
    {
        if ($control === '') {
            return ListPage::quantity('quantity', $unit, '', ['required' => 'required']);
        }

        // D-1656: a unit-value control carries its own unit; the word beside it would name it twice.
        if ($this->stock->quantityParts()->isAmount($this->stock->structure()->field('line_quantity'))) {
            return $control;
        }

        // The frame sizes the modeller's input as its first input (admin.css), so the markup stays as the record form drew it.
        return '<span class="taxmod-quantity">' . $control . '<span class="taxmod-quantity-unit taxmod-stock-unit">' . esc_html($unit) . '</span></span>';
    }

    private function consumptionForm(int $preset, int $presetLot, int $presetPlace = 0): string
    {
        $ledger = $this->stock->ledger();
        // D-1299, his question 2026-11-10 «baum in dem ich bestand wähle»: one chooser picks the lot, the material follows from it;
        // a material alone (from its list) proposes its oldest lot with a rest, as the booking always did.
        $lot    = $presetLot > 0 && $ledger->thingOf($presetLot) !== null ? $presetLot : ($preset > 0 && $ledger->lotsOf($preset) !== [] ? $ledger->proposedLot($preset) : 0);
        $thing  = $lot > 0 ? (int) $ledger->thingOf($lot) : 0;
        $word   = '';
        foreach ($lot > 0 ? $this->stock->lotHits([$thing]) : [] as $hit) {
            $word = $hit['id'] === $lot ? $hit['word'] : $word;
        }
        $controls = $this->stock->consumptionControls('taxmod-stock-consumption');
        // A material named without a lot still says its unit; the chooser's pick says it after.
        $counted  = $thing > 0 ? $thing : $preset;
        $unit     = $counted > 0 ? ($this->stock->unitWords([$counted])[$counted] ?? '') : '';
        $pack     = $thing > 0 ? ($this->stock->packsOf([$thing])[$thing] ?? null) : null;

        // D-1039: «Ausbuchen» on a row of the Bestand tab takes from that row's place.
        $at   = $presetPlace > 0 ? sprintf(/* translators: %s: the place, by its path */ __('Booked out at place %s.', 'taxmod-stock'), $this->stock->places()[$presetPlace] ?? '#' . $presetPlace) : '';
        $rows = [
            ['label' => __('Stock lot', 'taxmod-stock'), 'control' => $this->lotWords()
                . $this->recordPicker('lot', $lot > 0 ? $lot : null, $word === '' ? '#' . $lot : $word, null, __('Find material or lot …', 'taxmod-stock'))
                . ($presetPlace > 0 ? '<input type="hidden" name="place" value="' . esc_attr((string) $presetPlace) . '">' : ''), 'hint' => $at],
            // D-1298: the modeller's own number control; the unit is the material's, shown beside it by name.
            // D-1398: a material counted in pins goes out in whole pieces, each cut from one strip; no «Menge» then.
            ...($pack !== null ? [
                ['label' => __('Number of pieces', 'taxmod-stock'), 'for' => 'taxmod-stock-pieces', 'control' => ListPage::field(InputKind::Number, 'pieces', '', ['id' => 'taxmod-stock-pieces', 'min' => 1, 'step' => 1, 'required' => true])],
                ['label' => __('Pins per piece', 'taxmod-stock'), 'for' => 'taxmod-stock-piece-pins', 'control' => ListPage::field(InputKind::Number, 'piece_pins', (string) $pack->content, ['id' => 'taxmod-stock-piece-pins', 'min' => 1, 'max' => $pack->content, 'step' => 1, 'required' => true]),
                    'hint' => __('Each piece entirely from one strip; whatever remains comes back as its own lot.', 'taxmod-stock')],
            ] : [
                ['label' => __('Quantity', 'taxmod-stock'), 'control' => $this->consumptionQuantity($controls['quantity'], $unit)],
            ]),
            $this->purposeRow($presetPlace, '', true),
        ];
        // D-1297, D-1298: the kind, from the modeller's chooser narrowed to the leaves under «Verbrauch»; required there.
        if ($controls['kind'] !== '') {
            $rows[] = ['label' => __('Kind', 'taxmod-stock'), 'control' => $controls['kind'], 'hint' => __('Required: what the goods leave the stock for.', 'taxmod-stock')];
        }
        $rows = [...$rows,
            ['label' => __('Reason (optional)', 'taxmod-stock'), 'for' => 'taxmod-stock-consumption-reason', 'control' => ListPage::field(InputKind::Line, 'reason', '', ['id' => 'taxmod-stock-consumption-reason', 'list' => 'taxmod-stock-consumption-reasons', 'size' => 32])
                . self::consumptionReasonList()],
        ];
        $submit = ListPage::button(__('Book consumption', 'taxmod-stock'), '', true, 'submit', __('Book consumption', 'taxmod-stock'));

        // D-1436: the page says what it does, like a dialog.
        return Screen::title(__('Book consumption (book out)', 'taxmod-stock'))
            . str_replace('<form ', '<form id="taxmod-stock-consumption" ', $this->formStart('verbrauch')) . self::actForm($rows, $submit) . '</form>';
    }

    /** The page being drawn; details drawn later come by admin-ajax, so there it is the page that asked for them. '' unknown. */
    public static function here(): string
    {
        return esc_url_raw(wp_doing_ajax() ? (string) wp_get_referer()
            : (is_ssl() ? 'https://' : 'http://') . sanitize_text_field(wp_unslash((string) ($_SERVER['HTTP_HOST'] ?? ''))) . wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '')));
    }

    /** D-1377: a page of this admin to go back to, '' for anything else. */
    /**
     * D-1574: the materials of one group as the tab «Materialien» on Stammdaten › Materialgruppen — the «Gruppenbestand» list with
     * its search, filters, paging and bulk «In Gruppe verschieben» (D-1073), every address on the host page.
     *
     * @param array<string, string> $host the host page's query: page, taxmod_node, taxmod_scope, taxmod_scoped_tab
     */
    public function groupMaterials(int $group, array $host): string
    {
        $page       = clone $this;
        $page->host = array_filter($host, static fn (string $value): bool => $value !== '');
        $parent     = $this->stock->groupParents()[$group] ?? 0;

        // D-1579: only an empty group with a group above it takes materials over from there.
        if (! $this->stock->takeOverOffered($group)) {
            return $page->materialList($page->listRequest(), true, $group);
        }

        if (($_GET[self::TAKE_OVER] ?? '') === '1') {
            return $page->takeOverView($group, $parent);
        }

        $name = (string) ($this->stock->tree()[$parent]['name'] ?? '');

        /* translators: %s: name of the group above */
        return '<p>' . ListPage::button(sprintf(__('Take over from «%s» …', 'taxmod-stock'), $name), add_query_arg($page->host + [self::TAKE_OVER => '1'], admin_url('admin.php'))) . '</p>'
            . $page->materialList($page->listRequest(), true, $group);
    }

    /**
     * D-1579: «Aus <Elterngruppe> übernehmen» — filter rows «Feld · Operator · Wert» over the parent's plain fields, the
     * preview of what the rule book lets through with a tick each, paged (D-1545), and one act that moves the ticked.
     */
    private function takeOverView(int $group, int $parent): string
    {
        $offered = $this->technicalColumns($parent);
        $take    = $this->takeOverRequest($parent);
        $words   = array_intersect_key(\Taxmod\WordPress\Plugin::operatorWords(), array_flip(TakeOver::OPERATORS));
        $back    = add_query_arg($this->host, admin_url('admin.php'));
        $hidden  = '';

        foreach ($this->host + [self::TAKE_OVER => '1'] as $key => $value) {
            $hidden .= '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
        }

        $lines = [];
        $given = array_values($take->filters);

        for ($i = 0; $i < TakeOver::ROWS; $i++) {
            $row     = $given[$i] ?? ['field' => 0, 'operator' => TakeOver::OPERATORS[0], 'value' => ''];
            $lines[] = [SelectMarkup::of('tf[' . $i . '][field]', $offered, $row['field'] > 0 ? (string) $row['field'] : null, nothingWord: __('— field —', 'taxmod-stock'), attributes: ['aria-label' => __('Field', 'taxmod-stock')]),
                SelectMarkup::of('tf[' . $i . '][op]', $words, $row['operator'], false, attributes: ['aria-label' => __('Operator', 'taxmod-stock')]),
                ListPage::field(InputKind::Line, 'tf[' . $i . '][value]', $row['value'], ['label' => __('Value', 'taxmod-stock')])];
        }

        $name = (string) ($this->stock->tree()[$parent]['name'] ?? '');
        $html = Screen::title(sprintf(
            /* translators: %s: name of the group above */
            __('Take over from «%s»', 'taxmod-stock'),
            $name
        )) . '<p>' . esc_html__('Set filters, press «Preview», untick everything that should stay. Every filter set must fit; without filters everything from the group above counts.', 'taxmod-stock') . '</p>'
            . '<form method="get" action="' . esc_url(admin_url('admin.php')) . '">' . $hidden
            . \Taxmod\WordPress\Admin\Table::plain([[__('Field', 'taxmod-stock')], [__('Operator', 'taxmod-stock')], [__('Value', 'taxmod-stock')]], $lines, '', 'taxmod-stock-takeover-filters')
            . '<p>' . ListPage::button(__('Preview', 'taxmod-stock'), '', false, 'vorschau', '1') . ' <a class="button-link" href="' . esc_url($back) . '">' . esc_html__('Cancel', 'taxmod-stock') . '</a></p></form>';

        if (($_GET['vorschau'] ?? '') !== '1') {
            return $html;
        }

        try {
            $matched = $this->stock->takeOverMatches($take);
        } catch (StockError $e) {
            return $html . '<div class="notice notice-error inline"><p>' . esc_html(Messages::of($e)) . '</p></div>';
        }

        if ($matched === []) {
            return $html . '<p>' . esc_html__('No material fits these filters.', 'taxmod-stock') . '</p>';
        }

        $skipped = TakeOver::skipped(self::queryIds('skip'), self::queryIds('shown'), self::queryIds('selected'));
        $pages   = (int) ceil(count($matched) / self::PER_PAGE);
        $paged   = min(max(1, absint($_GET['paged'] ?? 1)), $pages);
        $shown   = array_slice($matched, ($paged - 1) * self::PER_PAGE, self::PER_PAGE);
        $names   = $this->stock->recordLabels($shown);
        $carry   = $hidden . '<input type="hidden" name="vorschau" value="1"><input type="hidden" name="group" value="' . esc_attr((string) $group) . '"><input type="hidden" name="parent" value="' . esc_attr((string) $parent) . '">'
            . '<input type="hidden" name="' . self::HOST_RETURN . '" value="' . esc_attr(rawurlencode($back)) . '">';

        foreach ($take->filters as $i => $filter) {
            $carry .= '<input type="hidden" name="tf[' . $i . '][field]" value="' . esc_attr((string) $filter['field']) . '"><input type="hidden" name="tf[' . $i . '][op]" value="' . esc_attr($filter['operator']) . '"><input type="hidden" name="tf[' . $i . '][value]" value="' . esc_attr($filter['value']) . '">';
        }

        foreach ($skipped as $thing) {
            $carry .= '<input type="hidden" name="skip[]" value="' . esc_attr((string) $thing) . '">';
        }

        $body = [];

        foreach ($shown as $thing) {
            $carry .= '<input type="hidden" name="shown[]" value="' . esc_attr((string) $thing) . '">';
            $body[] = [ListPage::field(InputKind::Tick, 'selected[]', (string) $thing, ['checked' => ! in_array($thing, $skipped, true), 'label' => $names[$thing] ?? (string) $thing]), esc_html((string) $thing), esc_html($names[$thing] ?? '—')];
        }

        $turn = static fn (int $to, string $word): string => ListPage::button($word, '', false, 'paged', (string) $to) . ' ';
        $nav  = $pages < 2 ? '' : '<p>' . ($paged > 1 ? $turn($paged - 1, __('‹ Back', 'taxmod-stock')) : '')
            /* translators: 1: page, 2: pages */
            . esc_html(sprintf(__('Page %1$d of %2$d', 'taxmod-stock'), $paged, $pages)) . ' ' . ($paged < $pages ? $turn($paged + 1, __('Next ›', 'taxmod-stock')) : '') . '</p>';
        $act  = wp_nonce_url(add_query_arg('action', self::ACTION, admin_url('admin-post.php')), self::ACTION);

        return $html . '<form method="get" action="' . esc_url(admin_url('admin.php')) . '">' . $carry
            . '<p>' . esc_html(sprintf(
                /* translators: %d: number of materials */
                _n('%d material fits; whatever stays ticked goes into this group — also on the pages that were not viewed.', '%d materials fit; whatever stays ticked goes into this group — also on the pages that were not viewed.', count($matched), 'taxmod-stock'),
                count($matched)
            )) . '</p>'
            // G24 (Stefan 21.12.): the modeller's plain table, the tick first.
            . \Taxmod\WordPress\Admin\Table::plain([[''], [__('No.', 'taxmod-stock')], [__('Material', 'taxmod-stock')]], $body)
            // Nacht-Review 12.12. (lager-stockpage Nr. 21, D-1683): no filled button at page level.
            . $nav . '<p>' . ListPage::button(__('Apply', 'taxmod-stock'), '', false, 'booking', 'uebernehmen', attributes: ['formmethod' => 'post', 'formaction' => $act]) . '</p></form>';
    }

    /** D-1579: the take-over's filter rows from the request, sanitized; the parent's plain fields are the only ones offered. */
    private function takeOverRequest(int $parent): TakeOver
    {
        $rows = [];

        foreach (array_slice(is_array($_REQUEST['tf'] ?? null) ? $_REQUEST['tf'] : [], 0, TakeOver::ROWS) as $row) {
            if (is_array($row)) {
                $rows[] = ['field' => absint($row['field'] ?? 0), 'op' => sanitize_key((string) ($row['op'] ?? '')), 'value' => sanitize_text_field(wp_unslash((string) ($row['value'] ?? '')))];
            }
        }

        return TakeOver::fromRows($parent, $rows, array_keys($this->technicalColumns($parent)));
    }

    /** @return list<int> ids posted under this name */
    private static function ids(string $name): array
    {
        return array_values(array_filter(array_map('absint', (array) ($_POST[$name] ?? []))));
    }

    /** @return list<int> ids in the query under this name */
    private static function queryIds(string $name): array
    {
        return array_values(array_filter(array_map('absint', (array) ($_GET[$name] ?? []))));
    }

    /** @return array<string, string> page and tab of a list's addresses: this page's tab, or the host page's own query (D-1574) */
    private function hostQuery(string $tab): array
    {
        return $this->host === [] ? ['page' => self::PAGE, 'tab' => $tab] : $this->host;
    }

    /** D-1574: only an address on the Materialgruppen page is taken as the way back of a hosted list. */
    private static function hostReturn(string $raw): string
    {
        $url = self::returnUrl($raw);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $url !== '' && ($query['page'] ?? '') === Pages::MATERIAL_GROUPS ? $url : '';
    }

    public static function returnUrl(string $raw): string
    {
        $url = esc_url_raw(rawurldecode(wp_unslash($raw)));

        return $url !== '' && str_starts_with($url, admin_url()) ? (string) wp_validate_redirect($url, '') : '';
    }

    /**
     * The architecture thread 2026-11-09: a form for an act, not a record, through the modeller's shared form block
     * (`ListPage::form`, modeller 0.2.33) — label left, the hint as «?», the buttons below; plain labels on an older one.
     *
     * @param list<array{label: string, control: string, hint?: string, for?: string}> $rows
     */
    public static function actForm(array $rows, string $actions = ''): string
    {
        return ListPage::form($rows, $actions);
    }

    /**
     * D-1088: the purpose of a consumption — a subject, «für Produktion», or none. Taken from a reserved place, its Bezug
     * is preselected: reserved goods go only for exactly that purpose. One row of the shared form block.
     *
     * D-1567: with `$lots` the group «Bestand» names a Bestandsposten as the Bezug, picked with the record chooser (D-1488)
     * in lot mode — the Ausbuchen form and the row dialog alike (D-1511); Fertigung and Reparatur stay no Bezug.
     *
     * @return array{label: string, control: string, hint: string, for: string}
     */
    private function purposeRow(int $place, string $idSuffix = '', bool $lots = false, string $formId = ''): array
    {
        $field    = 'taxmod-stock-consumption-purpose' . ($idSuffix === '' ? '' : '-' . $idSuffix);
        $preset   = $this->stock->purposeAt($place);
        $selected = $preset === null ? '' : ($preset->production ? 'produktion' : (string) $preset->subject);
        $choices  = ['produktion' => __('for production (without project)', 'taxmod-stock')];

        foreach ($this->purposes ??= $this->stock->purposes() as $group => $records) {
            foreach ($records as $id => $label) {
                $choices[$id] = $group . ' · ' . $label;
            }
        }
        if ($lots) {
            $choices[self::PURPOSE_LOT] = __('Stock', 'taxmod-stock') . ' · ' . __('Choose stock lot …', 'taxmod-stock');
        }
        $control = SelectMarkup::of('purpose', $choices, $selected, formId: $formId, attributes: ['id' => $field], nothingWord: __('— no reference —', 'taxmod-stock'));
        if ($lots) {
            $box      = $field . '-lot';
            $control .= $this->lotWords() . '<span id="' . esc_attr($box) . '" hidden> ' . $this->recordPicker('purpose_lot', null, '', null, __('Find stock lot …', 'taxmod-stock')) . '</span>'
                . PageAssets::script('taxmod-stock-stockpage-script-3', '(function(){var s=document.getElementById(' . wp_json_encode($field) . '),b=document.getElementById(' . wp_json_encode($box) . ');'
                . 'if(!s||!b){return;}function f(){b.hidden=s.value!==' . wp_json_encode(self::PURPOSE_LOT) . ';}s.addEventListener("change",f);f();})();');
        }

        return ['label' => __('Reference', 'taxmod-stock'), 'for' => $field, 'control' => $control,
            'hint' => __('Reserved goods may only be consumed for exactly their reference; the consumption then reduces the open reservation. For any other purpose first transfer out of the reserved area.', 'taxmod-stock')];
    }

    /** D-1088: «produktion», a record id, or nothing — as the form sends it; D-1567: «bestand» with the lot picked. */
    private function purpose(string $value, int $lot = 0): Purpose
    {
        return match (true) {
            $value === 'produktion'       => Purpose::production(),
            $value === self::PURPOSE_LOT  => $lot > 0 ? Purpose::subject($lot) : throw StockError::noSubject(),
            default                       => Purpose::subject(absint($value)),
        };
    }

    /**
     * D-1088: the reasons offered for a consumption; any other text is accepted too. A repair is a reason, not a Bezug.
     *
     * @return list<string>
     */
    private static function consumptionReasons(): array
    {
        // D-1297: a loss is a kind of its own now («Verlust/Schwund»), not a reason.
        return [__('Repair', 'taxmod-stock')];
    }

    /**
     * The ticked purchases with their thing — «keep» when the chooser still holds the Modell, else the record chosen — and their place.
     *
     * @return array<int, ReceiptChoice>
     */
    private function receiptChoices(): array
    {
        $things = (array) ($_POST['thing'] ?? []);
        $models = (array) ($_POST['model'] ?? []);
        $places = (array) ($_POST['location'] ?? []);
        $out    = [];

        $ticked = array_filter(array_map('absint', (array) ($_POST['purchases'] ?? [])));

        // A purchase whose thing was changed by hand is meant to go in, ticked or not (his report 2026-10-28: «nix passiert»).
        $new = $this->newThings();

        foreach ($things as $purchase => $thing) {
            if ((absint($thing) > 0 && absint($thing) !== absint($models[$purchase] ?? 0)) || isset($new[absint($purchase)])) {
                $ticked[] = absint($purchase);
            }
        }

        foreach (array_unique(array_filter($ticked)) as $purchase) {
            $thing = absint($things[$purchase] ?? 0);
            $model = absint($models[$purchase] ?? 0);

            $out[$purchase] = (match (true) {
                // D-1062: a group chosen in the search — a new material there, named like the purchase.
                isset($new[$purchase])              => ReceiptChoice::create($new[$purchase]),
                $thing === 0                        => throw StockError::purchaseWithoutThing($purchase),
                $model !== 0 && $thing === $model   => ReceiptChoice::keep(),
                default                             => ReceiptChoice::existing($thing),
            })->at(absint($places[$purchase] ?? 0) ?: null);
        }

        return $out;
    }

    /**
     * D-1440: an act of the one table of «Angekommen», once per order its purchases belong to — each order its own write.
     *
     * @param list<int>                               $purchases
     * @param callable(int, list<int>): array<mixed>  $act
     * @return array<int, array<mixed>> order → the act's answer
     */
    private function receiptPerOrder(array $purchases, callable $act): array
    {
        $orderOf = array_map('absint', (array) ($_POST['order_of'] ?? []));
        $by      = [];

        foreach ($purchases as $purchase) {
            if (($orderOf[$purchase] ?? 0) > 0) {
                $by[$orderOf[$purchase]][] = (int) $purchase;
            }
        }

        if ($by === []) {
            throw StockError::nothingToBook();
        }

        $out = [];

        foreach ($by as $order => $only) {
            $out[$order] = $act($order, $only);
        }

        return $out;
    }

    /**
     * D-1440, his word 2026-11-18 11:33: «wenn kein Lagerort angegeben ist, dann wird es in den Wareneingang gelegt» — a choice
     * without a place takes «Lagerort Wareneingang»; while that is not set, the choice stays as it was.
     *
     * @param array<int, ReceiptChoice> $choices
     * @return array<int, ReceiptChoice>
     */
    private function toArrival(array $choices): array
    {
        $arrival = $this->stock->receiptInbound();

        return $arrival === 0 ? $choices : array_map(static fn (ReceiptChoice $c): ReceiptChoice => $c->location === null ? $c->at($arrival) : $c, $choices);
    }

    /**
     * «Einbuchen» of the ticked purchases — across orders on «Wareneingang» ($multi, D-1440) — once their prices are confirmed.
     *
     * @return array<string, mixed>
     */
    private function bookReceiptConfirmed(bool $multi, string $today): array
    {
        $this->leftOut = $this->tickedWithoutThing();

        // F59: the rest is booked, the ones left out are named afterwards; with nothing else ticked the refusal names them.
        if ($this->leftOut !== []) {
            $rest = array_values(array_diff(array_map('absint', (array) ($_POST['purchases'] ?? [])), $this->leftOut));

            if ($rest === []) {
                throw StockError::purchaseWithoutThing((int) $this->leftOut[0]);
            }

            $_POST['purchases'] = array_map('strval', $rest);
        }

        // Stefan 22.12. «popup mit fehlerprotokoll»: like F59, a row whose price waits for «Price is right» is left out and named in
        // the error log; the rest is booked. With nothing else ticked the refusal stands as before.
        $choices            = $this->receiptChoices();
        $this->priceLeftOut = $this->unconfirmedPrices(array_keys($choices));
        // «n of m» counts every ticked row, also the ones an all-or-nothing stop keeps back.
        $this->receiptTicked = count($choices) + count($this->leftOut);
        $choices            = array_diff_key($choices, array_flip($this->priceLeftOut));

        if ($choices === [] && $this->priceLeftOut !== []) {
            throw StockError::priceUnconfirmed($this->priceLeftOut);
        }

        // Stefan 24.12. «abbruch möglichkeit alles nicht buchen»: ticked in the dialog, one row that cannot go in stops the whole
        // put-away — nothing booked, the error log names every row left behind.
        if (! empty($_POST['all_or_nothing']) && ($this->leftOut !== [] || $this->priceLeftOut !== [])) {
            throw $this->priceLeftOut !== [] ? StockError::priceUnconfirmed($this->priceLeftOut) : StockError::purchaseWithoutThing((int) $this->leftOut[0]);
        }

        $quantities          = array_intersect_key($this->receiptQuantities(), $choices);
        $this->receiptBooked = count($choices);

        return $multi ? $this->receiptPerOrder(array_keys($choices), fn (int $order, array $only): array => $this->stock->bookReceipt(
            $order,
            $this->toArrival(array_intersect_key($choices, array_flip($only))),
            $today,
            $this->title(__('Goods in', 'taxmod-stock'), $today),
            array_intersect_key($quantities, array_flip($only))
        )) : $this->stock->bookReceipt(
            absint($_POST['order'] ?? 0),
            $choices,
            $today,
            $this->title(__('Goods in', 'taxmod-stock'), $today),
            $quantities
        );
    }

    /**
     * Stefan 22.12.2026 «popup mit fehlerprotokoll bei massenaktion»: the order items «Put away ticked» left behind, each linked to its
     * row with the reason, and how many went in — the modeller's error log, open until he closes it.
     */
    private function reportReceipt(int $booked): void
    {
        $reasons = array_fill_keys($this->leftOut, __('No material chosen: choose one in the row, then put away.', 'taxmod-stock'))
            + array_fill_keys($this->priceLeftOut, __('Price differs strongly from the last order item: check it and tick «Price is right».', 'taxmod-stock'));

        if ($reasons === []) {
            return;
        }

        $labels  = $this->stock->recordLabels(array_keys($reasons));
        $orderOf = array_map('absint', (array) ($_POST['order_of'] ?? []));
        $rows    = [];

        foreach ($reasons as $purchase => $reason) {
            $order  = $orderOf[$purchase] ?? absint($_POST['order'] ?? 0);
            $rows[] = [
                'label'  => '#' . $purchase . (($labels[$purchase] ?? '') === '' ? '' : ' · ' . $labels[$purchase]),
                'url'    => InboundPage::url(array_filter(['order' => $order])) . '#taxmod-stock-purchase-' . $purchase,
                'reason' => $reason,
            ];
        }

        Notice::report(
            __('Put away ticked: not everything went in', 'taxmod-stock'),
            /* translators: 1: order items put away, 2: order items ticked */
            sprintf(__('%1$d of %2$d order items put away. Not put away:', 'taxmod-stock'), $booked, max($this->receiptTicked, $booked + count($rows))),
            $rows
        );
    }

    /**
     * F59: the open rows of a receipt without a material, by their label — {@see self::receiptBar()} names them in its dialog.
     *
     * @param array<int, array{model: ?int, lock: ?string}> $plan
     * @param array<string, mixed>                         $look {@see receiptLookups()}
     * @return array<int, string>
     */
    private function withoutMaterial(array $plan, array $look): array
    {
        $out = [];

        foreach ($plan as $purchase => $row) {
            if ($row['lock'] === null && $row['model'] === null) {
                $out[(int) $purchase] = (string) ($look['labels'][$purchase] ?? '');
            }
        }

        return $out;
    }

    /**
     * The order items as «#id name», read from their own rows only.
     *
     * @param list<int> $purchases
     */
    private function namedPurchases(array $purchases): string
    {
        $table = $this->stock->table('purchase');
        $label = $this->stock->structure()->field('label');

        return implode(', ', array_map(static fn (int $id): string => trim('#' . $id . ' ' . (string) ($table->first($id, $label) ?? '')), $purchases));
    }

    /**
     * F59: the ticked order items with neither a material in their row nor «Neues Material» — «Put away ticked» leaves them out.
     *
     * @return list<int>
     */
    private function tickedWithoutThing(): array
    {
        $things = (array) ($_POST['thing'] ?? []);
        $new    = $this->newThings();

        return array_values(array_filter(array_unique(array_map('absint', (array) ($_POST['purchases'] ?? []))),
            static fn (int $purchase): bool => $purchase > 0 && absint($things[$purchase] ?? 0) === 0 && ! isset($new[$purchase])));
    }

    /** D-1440: «Einlagern» of one row — its material, quantity and place, without a place «Lagerort Wareneingang». */
    private function storePosition(int $order, int $purchase, string $today): array
    {
        $_POST['purchases'] = [(string) $purchase];
        $choice = $this->receiptChoices()[$purchase] ?? throw StockError::purchaseWithoutThing($purchase);
        $choice = $this->toArrival([$purchase => $choice])[$purchase];
        $this->requirePriceConfirmed([$purchase]);

        if ($choice->location === null) {
            throw StockError::notConfigured(__('Goods-in storage place', 'taxmod-stock'));
        }

        return $this->stock->bookReceipt($order, [$purchase => $choice], $today, $this->title(__('Goods in', 'taxmod-stock'), $today), array_intersect_key($this->receiptQuantities(), [$purchase => true]));
    }

    /**
     * D-1440: «Wareneingang rückgängig …» on «Angekommen» — the orders ticked, and those of the purchases ticked.
     *
     * @return array{done: list<int>, skipped: array<int, int>}
     */
    private function unbookOrders(): array
    {
        $orderOf = array_map('absint', (array) ($_POST['order_of'] ?? []));
        $orders  = array_map('absint', (array) ($_POST['orders'] ?? []));

        foreach (array_map('absint', (array) ($_POST['purchases'] ?? [])) as $purchase) {
            $orders[] = $orderOf[$purchase] ?? 0;
        }

        $orders = array_values(array_unique(array_filter($orders)));

        if ($orders === []) {
            throw StockError::nothingToBook();
        }

        // Stefan 22.12. (Aktionen-Matrix 3): on «Eingebucht» only the ticked order items, as the row does — the order's others stay
        // booked. On «Angekommen» the booked rows cannot be ticked; there the ticked rows name their orders, as before.
        $ticked = [];
        $booked = sanitize_key((string) ($_POST['stage'] ?? '')) === \TaxmodStock\Core\InboundStage::Booked->value;

        foreach ($booked ? array_filter(array_map('absint', (array) ($_POST['purchases'] ?? []))) : [] as $purchase) {
            $ticked[$orderOf[$purchase] ?? 0][] = $purchase;
        }

        $out     = ['done' => [], 'skipped' => []];
        $inbound = new \TaxmodStock\WordPress\InboundService($this->stock);

        foreach ($orders as $order) {
            $one = $inbound->unbookFree($order, $ticked[$order] ?? []);
            $out = ['done' => [...$out['done'], ...$one['done']], 'skipped' => $out['skipped'] + $one['skipped']];
        }

        return $out;
    }

    /**
     * Stefan 22.12.: the row shows pieces; the service reads them back as the purchase counts them ({@see StockService::typedPieces()}).
     *
     * @return array<int, string> purchase id → the quantity typed in its row; the service checks it
     */
    private function receiptQuantities(bool $booking = true): array
    {
        $out = [];

        foreach ((array) ($_POST['quantity'] ?? []) as $purchase => $typed) {
            if (absint($purchase) > 0 && is_scalar($typed)) {
                $out[absint($purchase)] = sanitize_text_field(wp_unslash((string) $typed));
            }
        }

        return $this->stock->typedPieces($out, $this->assignedThings(), $booking);
    }

    /**
     * The material chosen per purchase in the goods receipt form, whatever is ticked — the interim state he keeps without a receipt.
     *
     * @return array<int, int> purchase id → thing
     */
    private function assignedThings(): array
    {
        $out = [];

        $drawn = (array) ($_POST['model'] ?? []);

        foreach ((array) ($_POST['thing'] ?? []) as $purchase => $thing) {
            // An empty choice is a material taken away; 0 tells the booking to clear the purchase's «Modell».
            // His report 2026-11-16 «materialien … sind nicht mehr gesetzt»: only where the form was drawn with one — an empty
            // row of an older form never clears a material chosen since.
            if (absint($purchase) > 0 && (absint($thing) > 0 || ((string) $thing === '' && absint($drawn[$purchase] ?? 0) > 0))) {
                $out[absint($purchase)] = absint($thing);
            }
        }

        return $out;
    }

    /** @return array<int, int> purchase id → the group of a new material chosen in its row («new-<node>», D-1062) */
    private function assignedGroups(): array
    {
        $out = [];

        foreach ((array) ($_POST['thing'] ?? []) as $purchase => $thing) {
            if (absint($purchase) > 0 && preg_match('/^new-(\d+)$/', (string) $thing, $m) === 1) {
                $out[absint($purchase)] = (int) $m[1];
            }
        }

        // The button «Neues Material» asks the group in a dialog of its own.
        foreach ((array) ($_POST['newgroup'] ?? []) as $purchase => $node) {
            if (absint($purchase) > 0 && absint($node) > 0) {
                $out[absint($purchase)] = absint($node);
            }
        }

        return $out;
    }

    /**
     * D-1062, D-1069: the new materials chosen in the rows — named like their purchase, filled later in the material view.
     *
     * @return array<int, NewThing> purchase id → new material
     */
    private function newThings(): array
    {
        $out    = [];
        $places = $this->assignedPlaces();

        foreach ($this->assignedGroups() as $purchase => $node) {
            $out[$purchase] = $this->stock->newThingFor($purchase, $node, absint($_POST['order'] ?? 0), ($places[$purchase] ?? 0) ?: null,
                $this->stock->manufacturerTyped((array) wp_unslash($_POST['newfields_' . $purchase] ?? []), $node),
                sanitize_text_field(wp_unslash((string) (((array) ($_POST['newname'] ?? []))[$purchase] ?? ''))));
        }

        return $out;
    }

    /** @return array<int, int> purchase id → the place chosen in its row */
    private function assignedPlaces(): array
    {
        $out = [];

        foreach ((array) ($_POST['location'] ?? []) as $purchase => $place) {
            if (absint($purchase) > 0) {
                $out[absint($purchase)] = absint($place);
            }
        }

        // His report 2026-11-09 «wenn ich ein material neu anlege wird der lagerort aus dem neuen material nicht übernommen»: the row
        // showed the place proposed before the new material existed; left as it was, the new material's own (its group's) is taken.
        $new   = array_intersect_key($this->assignedGroups(), $out);
        $order = absint($_POST['order'] ?? 0);

        if ($new !== [] && $order > 0) {
            $shown = $this->stock->receiptLocations(array_intersect_key($this->stock->receiptPlan($order), $new));

            foreach (array_keys($new) as $purchase) {
                if (($shown[$purchase] ?? -1) === $out[$purchase]) {
                    $out[$purchase] = 0;
                }
            }
        }

        return $out;
    }

    /**
     * The versions the tab «Lager» sent back — none when «Meine Eingabe trotzdem speichern» brings the kept input: the person
     * has seen the conflict.
     */
    /** @return array<string, mixed> the modeller's answer */
    private function saveLagerTab(int $thing): array
    {
        // *The stamp first: «trotzdem speichern» puts the kept input in place before it is read.*
        $stamp = $this->lagerStamp();

        return $this->stock->saveLager($thing, $this->lagerInput(), $stamp);
    }

    private function lagerStamp(): string
    {
        if ($this->takeKeptLagerInput()) {
            return '';
        }

        return sanitize_text_field(wp_unslash((string) ($_POST[self::VERSIONS] ?? '')));
    }

    /** A22: the refused input of the tab «Lager», kept per person for an hour; the key goes into the address. */
    private function keepLagerInput(): string
    {
        $key  = strtolower(wp_generate_password(12, false));
        $kept = array_intersect_key(wp_unslash($_POST), array_flip(self::LAGER_FIELDS));

        set_transient(self::CONFLICT . '_' . get_current_user_id() . '_' . $key, $kept, HOUR_IN_SECONDS);

        return $key;
    }

    /** «Meine Eingabe trotzdem speichern»: the kept input takes the place of the posted one, once. False: none was asked for. */
    private function takeKeptLagerInput(): bool
    {
        $key = sanitize_key(wp_unslash((string) ($_POST[self::CONFLICT] ?? '')));

        if ($key === '') {
            return false;
        }

        $name = self::CONFLICT . '_' . get_current_user_id() . '_' . $key;
        $kept = get_transient($name);

        if (! is_array($kept)) {
            throw StockError::fromModel(__('The remembered input is gone — please enter it again.', 'taxmod-stock'));
        }

        delete_transient($name);

        foreach (self::LAGER_FIELDS as $field) {
            unset($_POST[$field]);

            if (array_key_exists($field, $kept)) {
                $_POST[$field] = wp_slash($kept[$field]);
            }
        }

        return true;
    }

    /** The modeller's one conflict dialog over the tab «Lager», with the way to save the kept input anyway (D-1148, A22). */
    private function lagerConflict(int $thing): string
    {
        $key = sanitize_key(wp_unslash((string) ($_GET[self::CONFLICT] ?? '')));

        if ($key === '' || ! method_exists(\Taxmod\WordPress\ModelDoor::class, 'conflictDialog') || ! is_array(get_transient(self::CONFLICT . '_' . get_current_user_id() . '_' . $key))) {
            return '';
        }

        $anyway = $this->formStart('lager') . '<input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">'
            . '<input type="hidden" name="' . esc_attr(self::CONFLICT) . '" value="' . esc_attr($key) . '">'
            . self::saveButton(__('Save my input anyway', 'taxmod-stock')) . '</form>';

        return \Taxmod\WordPress\ModelDoor::conflictDialog($anyway);
    }

    private function lagerInput(): LagerInput
    {
        $minimum = sanitize_text_field(wp_unslash((string) ($_POST['minimum'] ?? '')));

        // D-1360: the Standard-Lagerorte in their order, empty and repeated ones left out; a single «location» as before.
        $places = array_values(array_unique(array_filter(array_map('absint', is_array($_POST['locations'] ?? null) ? array_values($_POST['locations']) : [absint($_POST['location'] ?? 0)]))));

        return new LagerInput(
            ! empty($_POST['single']),
            absint($_POST['use'] ?? 0) ?: null,
            $places[0] ?? null,
            $minimum === '' ? null : absint($minimum),
            null,
            absint($_POST['unit'] ?? 0) ?: null,
            absint($_POST['prefix'] ?? 0) ?: null,
            array_slice($places, 1)
        );
    }

    /**
     * The modeller's chooser for «every record under Model» (D-958 F3a, D-1011): the chosen word with a bin, or a search field and
     * a tree button. Hits and tree come from the material endpoints, kept to the groups of things. D-1488: the modeller draws it —
     * one chooser, no copy here.
     *
     * @param int|null $purchase D-1111: the receipt row whose «Material» dialog the chosen word opens; null: a plain word
     */
    /**
     * @param array{mask?: string, 'mask-name'?: string} $mask Stefan 20.12.: the page's «Neues Material» dialog (its switch, its name
     *                                                         field) the chooser's «+» and the tree's «anlegen» open instead of
     *                                                         creating in the tree — one way, the group chosen in the mask
     */
    private function recordPicker(string $name, ?int $value, string $word, ?int $purchase = null, string $placeholder = '', bool $wrap = false, bool $create = false, array $mask = []): string
    {
        // Stefan 18.12. «Material anlegen geht auch nicht»: a chooser that may create offers the modeller's «+» (F26b) — the tree dialog
        // with the typed name, the group chosen on its left; the new material is chosen at once.
        $create = $create && current_user_can(StockRights::ofKind('materialanlegen'));

        // Stefan 2026-12-28: a scanned material label or EAN lands in the material a process waits for (head scan field).
        return StockService::scanTarget(\Taxmod\WordPress\Admin\RecordPick::remote($name, $value, $word, [
            'search' => $placeholder === '' ? __('Find material …', 'taxmod-stock') : $placeholder,
            'tree'   => __('Choose in the tree', 'taxmod-stock'),
            'clear'  => __('Reset', 'taxmod-stock'),
        ], $wrap, $value === null || $purchase === null ? '' : 'taxmod-stock-material-' . $purchase, '', [],
            /* translators: %s: the name typed in the search */
            $create ? ['create' => __('Create «%s»', 'taxmod-stock'), 'new' => __('Create new material', 'taxmod-stock')] + $mask : []), ['M', 'gtin'])
            . ($create ? \Taxmod\WordPress\Admin\RecordPick::words() : '');
    }

    /**
     * D-1684: a material field with its functions — the modeller's reference field when it has one, else the old line (an older
     * modeller): field, then create. «View» opens the material's data in its menu area (D-1682).
     */
    private function referenceField(string $field, string $create, string $viewUrl, string $input): string
    {
        if (! method_exists(ListPage::class, 'referenceField')) {
            return $field . ($create === '' ? '' : ' ' . $create);
        }

        return ListPage::referenceField($field, '', $create, $viewUrl, '', $input, __('View material', 'taxmod-stock'));
    }

    /**
     * D-1684 V3: «view» once per page for the material fields of the receipt (`thing[…]`) and the inventory (`rows[…]`); the
     * modeller's script copies it into a field once a material is chosen there, so no row carries it (receipt ceiling D-1310).
     */
    private function referenceViews(): string
    {
        if (! method_exists(ListPage::class, 'referenceView')) {
            return '';
        }

        $template = str_replace('987654321', '%d', self::thingUrl(987654321, 'daten'));
        $label    = __('View material', 'taxmod-stock');

        return ListPage::referenceView($template, 'thing[', $label) . ListPage::referenceView($template, 'rows[', $label);
    }

    /** Stefan 2026-11-14 «einfach ein Material wählen»: the material chooser of the stock with what it needs, for another page. */
    public function materialPicker(string $name, bool $required = false): string
    {
        $picker = $this->recordPicker($name, null, '', create: true);

        // Stefan 18.12. «kann hinzufügen auswählen obwohl das material nicht gefunden wird»: required, its form's button stays off
        // until a material is chosen ({@see self::unitScript()}).
        return ($required ? '<span class="' . self::NEEDS_MATERIAL . '">' . $picker . '</span>' : $picker) . $this->modellerAssets(false);
    }

    /**
     * Stefan 01.01.2027 («anlegen von mat geht nicht», Einkauf › Position hinzufügen): a required material chooser whose «+» and tree
     * «anlegen» open the page's «Neues Material» (group, designation, part number or shop link) as in the receipt, the set and the
     * count — the modeller's own create in the tree refuses every group that composes its designation. The material is made when
     * the form is sent ({@see self::postedNewThing()}); the form's button is on once a material or a group is chosen.
     */
    public function materialPickerWithMask(string $name, string $key): string
    {
        $switch = 'taxmod-stock-new-' . $key;
        $picker = $this->recordPicker($name, null, '', create: true, mask: ['mask' => $switch, 'mask-name' => 'newname']);

        return '<span class="' . self::NEEDS_MATERIAL . '" data-new-group="newgroup">' . $picker . '</span>' . $this->modellerAssets(false) . self::maskGroupScript();
    }

    /**
     * Earth r103: «anlegen» in the tree after choosing a group opens the mask with that group chosen — the group marked on the
     * tree's left is taken into the mask's group chooser (`newgroup`) when the mask opens with none. Once per page.
     */
    private static function maskGroupScript(): string
    {
        static $printed = false;

        if ($printed) {
            return '';
        }

        $printed = true;

        return PageAssets::script('taxmod-stock-mask-group', '(function(){var last="";'
            . 'document.addEventListener("click",function(e){var b=e.target instanceof Element?e.target.closest(".taxmod-browse-create"):null;if(!b){return;}'
            . 'var d=b.parentElement;while(d&&!d.querySelector(".taxmod-browse-node")){d=d.parentElement;}var n=d?d.querySelector(".taxmod-browse-node.is-active"):null;last=n?String(n.getAttribute("data-node")||""):"";},true);'
            . 'document.addEventListener("change",function(e){var t=e.target;if(!last||!t||!t.checked||!t.id||t.id.indexOf("taxmod-stock-new-")!==0){return;}'
            . 'var f=t.form||t.closest("form")||document;if(f.querySelector(\'input[name="newgroup"]:checked\')){last="";return;}'
            . 'var r=f.querySelector(\'input[name="newgroup"][value="\'+last+\'"]\');last="";if(r){r.checked=true;r.dispatchEvent(new Event("change",{bubbles:true}));}});})();');
    }

    /**
     * The «Neues Material» of {@see self::materialPickerWithMask()} — drawn in the same form, but beside the dialog that holds the
     * chooser, not inside it (one dialog over the other, never nested).
     */
    public function newThingMask(string $key): string
    {
        return current_user_can(StockRights::ofKind('materialanlegen'))
            ? $this->newThingFields('taxmod-stock-new-' . $key, 'newgroup', 'newname', self::maskFields($key), __('Created with «Add».', 'taxmod-stock'), nameParts: true, part: 'newpart') . self::makerScript() : '';
    }

    /**
     * Earth r105: the one name the mask's modeller fields post under — drawn, asked for by {@see self::maker()} and read by
     * {@see self::postedNewThing()} alike. Only letters, digits and «_»: the maker's answer drops anything else («add-68480» came back
     * as «add68480», and the mask read nothing).
     */
    public static function maskFields(string $key): string
    {
        return self::fieldPrefix('newfields_' . $key);
    }

    /** What a modeller field prefix may hold (the maker's answer keeps only this). */
    public static function fieldPrefix(string $raw): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_]/', '', $raw);
    }

    /**
     * The material a form with {@see self::materialPickerWithMask()} sends: the chosen one, else the one made from the mask's group,
     * designation and part number (Stage 2.0 items 75/77: the shops fill what they know). 0 when neither is given.
     */
    public function postedNewThing(string $name, string $key): int
    {
        $thing = absint($_POST[$name] ?? 0);
        $group = absint($_POST['newgroup'] ?? 0);

        if ($thing > 0 || $group < 1 || ! current_user_can(StockRights::ofKind('materialanlegen'))) {
            return $thing;
        }

        $label = self::typedLine((string) ($_POST['newname'] ?? ''));
        $part  = self::postedNewPart();
        // D-1255: the manufacturer asked in the mask goes into the new material; Earth r103 (F37): the name parts as well.
        $typed = (array) wp_unslash($_POST[self::maskFields($key)] ?? []);
        $parts = $this->stock->namePartsTyped($typed, $group);

        // A group with a naming rule and no part filled would make a material without a name («#97978», Earth r103).
        if ($parts === [] && $this->stock->namePartFields($group) !== []) {
            throw StockError::thingWithoutName();
        }

        $values = $this->stock->manufacturerTyped($typed, $group) + $parts;

        // Earth r110 (CD-10): what the shop could not give is said, not swallowed — {@see self::partNote()}.
        $this->madeThing = $part === '' ? $this->stock->createThing($label, $group, $values) : $this->materialFromPart($label, $group, $part, $values, self::postedNewShop());

        return $this->madeThing;
    }

    /** The material {@see self::postedNewThing()} made (0: none) — a later step that fails names it, so it is not made twice. */
    public function madeThing(): int
    {
        return $this->madeThing;
    }

    private int $madeThing = 0;

    /** What {@see self::postedNewThing()} could not write from the part number (alias, number, source of supply); '' when all stood. */
    public function partNote(): string
    {
        return $this->partNote;
    }

    /**
     * Earth r103: a designation as typed — one line, invalid UTF-8 and tags out, but «->», «<->» or «↔» kept (sanitize_text_field
     * cut «<-> 5V» as a tag). The modeller escapes every word it shows.
     */
    private static function typedLine(string $posted): string
    {
        $line = wp_check_invalid_utf8(wp_unslash($posted));
        $line = (string) preg_replace('/<\/?[a-z][^>]*>/i', '', $line);

        return trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $line));
    }

    /**
     * The part number or shop link typed in the mask of {@see self::newThingMask()} — one reading for the material made from it
     * and for the quotes opened after it (a link stays a link, a bare number a number, as {@see self::postedPart()}).
     */
    /** Stefan 01.01.2027: the shop chosen in the mask beside the part number; 0 for «any shop». */
    public static function postedNewShop(): int
    {
        return absint($_POST['newpartshop'] ?? 0);
    }

    /**
     * Stefan 01.01.2027 («Shop Selector ist nicht mit Suche, ist nicht diese Baumansicht»): the shop is chosen in the one record
     * chooser of the register's firms (field, tree, search — D-1182, D-1684), as on the purchase pages; empty is «any shop».
     */
    private function supplierSelect(string $name): string
    {
        return FirmChoice::field($name, $this->stock->firmTree(), null);
    }

    /**
     * Stefan 01.01.2027 («langes Erstellen blockiert andere»): before a booking's lock, the shops are asked and the picture is
     * loaded for a material the form makes from a part number ({@see StockService::prepareFromPart()}) — only for a sent form of
     * `$action` by someone who may make materials. Anything that fails here is left to the save, which says it.
     */
    public static function prepareNewThing(string $action): void
    {
        $nonce = sanitize_text_field(wp_unslash((string) ($_REQUEST['_wpnonce'] ?? '')));

        if (wp_verify_nonce($nonce, $action) === false || ! current_user_can(StockRights::ofKind('materialanlegen'))) {
            return;
        }

        $new  = absint($_POST['newgroup'] ?? 0) > 0 && absint($_POST['thing'] ?? 0) === 0 ? self::postedNewPart() : '';
        $part = $new !== '' ? $new : (sanitize_key((string) ($_POST['booking'] ?? '')) === 'materialanlegen' ? self::postedPart() : '');

        if ($part === '') {
            return;
        }

        try {
            (new StockService())->prepareFromPart($part, $new !== '' ? self::postedNewShop() : 0);
        } catch (StockError | \RuntimeException) {
            // Prüftor 01.01.2027 (CD-10): only a refusal of the shops or the picture — the save asks again and names it; a bug is
            // not swallowed here.
        }
    }

    public static function postedNewPart(): string
    {
        $raw = trim(self::typedLine((string) ($_POST['newpart'] ?? '')));

        return preg_match('~^https?://~i', $raw) === 1 ? esc_url_raw($raw) : $raw;
    }

    /** The wrapper of a required material chooser: its form cannot be sent without a material. */
    private const NEEDS_MATERIAL = 'taxmod-stock-needs-material';

    /** The material chooser alone, for a page that already drew {@see self::materialPicker()} once. */
    public function materialChooser(string $name): string
    {
        return $this->recordPicker($name, null, '', create: true);
    }

    /** D-1619: the words and endpoints the modeller's one tree dialog reads for materials, for a picker on another module's page. */
    public function browseWords(): string
    {
        return $this->modellerAssets(false);
    }

    /**
     * The modeller's stylesheet and script for {@see self::recordPicker()}, and the one element its script reads the material
     * endpoints from: search, the tree's groups and a group's things.
     */
    /** The lot-mode words of {@see self::modellerAssets()}, drawn once per page however many choosers ask (D-1567). */
    private function lotWords(): string
    {
        if ($this->lotWordsDrawn) {
            return '';
        }
        $this->lotWordsDrawn = true;

        return $this->modellerAssets(false, true);
    }

    private function modellerAssets(bool $groups, bool $lots = false): string
    {
        if (class_exists(\Taxmod\WordPress\Plugin::class)) {
            // D-1269: the modeller's own stylesheet with the icon size he chose, and its script.
            do_action(\Taxmod\WordPress\Plugin::STYLE_ACTION);
        }

        $address = static fn (string $action): string => esc_url(add_query_arg(['action' => $action, '_ajax_nonce' => wp_create_nonce($action)], admin_url('admin-post.php')));

        $search  = $lots ? $address(self::LOT_SEARCH) : $address(self::THING_SEARCH) . ($groups ? '&amp;groups=1' : '');

        // D-1299: for Ausbuchen the same tree of groups, its records are the lots of the group's materials.
        return '<span hidden id="taxmod-words" data-record-search="' . $search . '"'
            . ' data-record-nodes="' . $address(self::THING_NODES) . '" data-record-branch="' . $address($lots ? self::LOT_BRANCH : self::THING_BRANCH) . '"'
            . ' data-browse-title="' . ($lots ? esc_attr__('Choose stock lot in the tree', 'taxmod-stock') : esc_attr__('Choose material in the tree', 'taxmod-stock')) . '"'
            . ' data-browse-filter="' . ($lots ? esc_attr__('Find material, lot or group …', 'taxmod-stock') : esc_attr__('Find material or group …', 'taxmod-stock')) . '"'
            // D-1619 F1: the choice of a node in the same tree dialog searches only the tree.
            . ' data-node-filter="' . esc_attr__('Search in the tree …', 'taxmod-stock') . '"'
            // Read by the modeller's script when a tree fetched for a chooser is gone (D-898).
            . ' data-reload-list="' . esc_attr__('This list is no longer available. Please reload the page.', 'taxmod-stock') . '"'
            . ' data-no-hits="' . esc_attr__('Nothing found.', 'taxmod-stock') . '"'
            . ' data-searching="' . esc_attr__('Looking …', 'taxmod-stock') . '"'
            . ' data-take="' . esc_attr__('Apply', 'taxmod-stock') . '"'
            . ' data-failed="' . esc_attr__('Search failed — the server did not answer. Please try again.', 'taxmod-stock') . '"'
            . ' data-no-place="' . esc_attr__('Lies free nowhere in stock', 'taxmod-stock') . '"></span>'
            . ($lots ? '' : $this->referenceViews())
            . self::unitScript($address(self::THING_UNIT));
    }


    /**
     * D-1256: the manufacturer row of «Neues Material» asks for the chosen group's own field; a group without one hides the row.
     * Earth r103: its own script, once per page — the Einkauf mask draws it without the rest of {@see self::script()}.
     */
    public static function makerScript(): string
    {
        static $printed = false;

        if ($printed) {
            return '';
        }

        $printed = true;

        return PageAssets::script('taxmod-stock-maker', '(function(){'
            // D-1256: the manufacturer row asks for the chosen group's own field; a group without one hides the row.
            . 'var mk=' . wp_json_encode(add_query_arg(['action' => self::MAKER, '_ajax_nonce' => wp_create_nonce(self::MAKER)], admin_url('admin-post.php'))) . ';'
            . 'function maker(m){var d=m.closest(".taxmod-dialog-panel")||document,n=m.dataset.groupField,'
            . 'f=d.querySelector("input[name=\\""+n+"\\"]:checked")||d.querySelector("select[name=\\""+n+"\\"]"),g=f?String(f.value):"",r=m.closest(".taxmod-form-row")||m;'
            . 'if(m.dataset.group===g){return;}m.dataset.group=g;if(!g||g==="0"){m.innerHTML="";r.hidden=true;if(m.dataset.nameField){var l0=d.querySelector("[name=\""+m.dataset.nameField+"\"]");if(l0){(l0.closest(".taxmod-form-row")||l0.parentNode).hidden=false;}}return;}'
            . 'fetch(mk+"&group="+encodeURIComponent(g)+"&prefix="+encodeURIComponent(m.dataset.prefix)+(m.dataset.parts?"&parts=1":""),{credentials:"same-origin"}).then(function(x){return x.json();})'
            . '.then(function(j){if(m.dataset.group!==g){return;}m.innerHTML=(j.data&&j.data.html)||"";r.hidden=m.innerHTML==="";'
            // Earth r103 (F37): a group that composes the designation asks its name parts; the designation row hides and empties.
            . 'if(m.dataset.nameField){var l=d.querySelector("[name=\""+m.dataset.nameField+"\"]"),lr=l&&(l.closest(".taxmod-form-row")||l.parentNode);var c=!!(j.data&&j.data.composed);if(l){if(c){l.value="";}lr.hidden=c;}}});}'
            . 'function makers(){document.querySelectorAll(".taxmod-stock-maker").forEach(maker);}window.taxmodStockMakers=makers;'
            // Stefan 01.01.2027 («47 nF 1206 … nicht in den Positionsdialog übernommen»): in a group with a naming rule the hidden
            // designation carries what the parts say — the chooser shows «+ 47 nF · 1206» after «Übernehmen». The server forms the name
            // itself and never writes the typed one there (F37).
            // Earth r113: a unit value's choices read «n - nano», «F - Farad» — the symbol is the part before the dash; the value
            // reads «47 nF» (number, space, prefix and unit together).
            . 'function sym(t){return String(t||"").split(/\\s[-–]\\s/)[0].trim();}'
            . 'function preview(m){if(!m.dataset.parts||!m.dataset.nameField){return;}var d=m.closest(".taxmod-dialog-panel")||document,l=d.querySelector("[name=\""+m.dataset.nameField+"\"]");'
            . 'if(!l||!(l.closest(".taxmod-form-row")||l.parentNode).hidden){return;}var out=[];m.querySelectorAll(":scope > label").forEach(function(p){var w=[],n="",u=[],unitValue=!!p.querySelector("input[pattern]")&&!!p.querySelector("select,.taxmod-unit-fixed");'
            // Earth r121: a tree dialog's own controls are no words — its switch (labelled «—Bauform» while open) and its filter.
            . 'p.querySelectorAll("select,input").forEach(function(e){if(e.classList.contains("taxmod-dialog-switch")||e.classList.contains("taxmod-tree-filter")||e.type==="search"){return;}if(e.tagName==="SELECT"){var o=e.options[e.selectedIndex];if(o&&o.value!==""){(unitValue?u:w).push(unitValue?sym(o.text):o.text.trim());}}'
            // Earth r114: a choice in a tree dialog — its own name (the dialog's current choice, else the radio's own label), never
            // the part's label around the whole tree.
            . 'else if(e.type==="radio"||e.type==="checkbox"){if(e.checked&&e.value!==""){var cur=e.closest(".taxmod-chooser"),c=cur&&cur.querySelector(".taxmod-chooser-current"),'
            . 'own=[].slice.call(e.labels||[]).filter(function(x){return x!==p&&!x.contains(p)&&!x.querySelector(".taxmod-dialog")&&x.querySelectorAll("input[type=radio],input[type=checkbox]").length<2;})[0],'
            . 't=own&&own.textContent.trim()!==""?own.textContent.trim():(c?c.textContent.trim():"");if(t&&w.indexOf(t)<0){w.push(t);}}}'
            . 'else if(e.closest(".taxmod-dialog")&&p.contains(e.closest(".taxmod-dialog"))){}'
            . 'else if(e.type!=="hidden"&&e.value.trim()!==""){if(unitValue&&e.hasAttribute("pattern")){n=e.value.trim();}else{w.push(e.value.trim());}}});'
            // D-1909: a unit offered alone is not chosen but shown fixed («F» beside the prefix choice).
            . 'if(unitValue){p.querySelectorAll(".taxmod-unit-fixed").forEach(function(f){var t=f.textContent.trim();if(t){u.push(t);}});}'
            . 'if(unitValue&&n!==""){w.unshift(n+(u.length?" "+u.join(""):""));}if(w.length){out.push(w.join(" "));}});l.value=out.join(" · ");}'
            // Earth r113: «47n», «47 nF» or «47nF» typed in a unit value's number field is read as number, prefix and unit — the
            // field's pattern takes numbers only, and the browser then blocked «Hinzufügen» without a word.
            . 'function amount(e){var p=e.closest("label"),v=e.value.trim(),m=/^(-?[0-9]+(?:[.,][0-9]+)?)\\s*(\\S.*)?$/.exec(v);if(!p||!m||!m[2]||e.checkValidity()&&!/[^0-9.,\\-]/.test(v)){return;}'
            . 'var rest=m[2].replace(/\\s+/g,""),sels=[].slice.call(p.querySelectorAll("select")),best=null;'
            . 'function opts(s){return [].slice.call(s.options).filter(function(o){return o.value!=="";}).map(function(o){return {s:s,v:o.value,y:sym(o.text)};});}'
            . 'var all=[];sels.forEach(function(s){all.push(opts(s));});'
            . 'p.querySelectorAll(".taxmod-unit-fixed").forEach(function(f){var t=f.textContent.trim();if(t){all.push([{s:null,v:"",y:t}]);}});'
            . 'all.forEach(function(us,i){us.forEach(function(un){if(un.y===""||rest.slice(-un.y.length)!==un.y){return;}var pre=rest.slice(0,rest.length-un.y.length),hit=null;'
            . 'if(pre!==""){all.forEach(function(ps,j){if(j!==i){ps.forEach(function(po){if(po.y===pre){hit=po;}});}});if(!hit){return;}}'
            . 'if(!best||un.y.length>best.u.y.length){best={u:un,p:hit};}});});'
            . 'if(!best){all.forEach(function(ps){ps.forEach(function(po){if(po.y===rest&&!best){best={u:null,p:po};}});});}'
            . 'if(!best){return;}e.value=m[1];[best.u,best.p].forEach(function(o){if(o&&o.s){o.s.value=o.v;o.s.dispatchEvent(new Event("change",{bubbles:true}));}});'
            // «47n» names no unit: where the other choice offers one unit only, it is that one.
            . 'sels.forEach(function(s,i){var o=all[i];if(s.value===""&&o.length===1){s.value=o[0].v;s.dispatchEvent(new Event("change",{bubbles:true}));}});'
            . 'e.dispatchEvent(new Event("input",{bubbles:true}));}'
            . 'document.addEventListener("change",function(e){var t=e.target;if(t&&t.tagName==="INPUT"&&t.hasAttribute("pattern")&&t.closest(".taxmod-stock-maker[data-parts]")){amount(t);}},true);'
            . 'document.addEventListener("input",function(e){var m=e.target.closest&&e.target.closest(".taxmod-stock-maker");if(m){preview(m);}});'
            . 'document.addEventListener("change",function(e){var m=e.target.closest&&e.target.closest(".taxmod-stock-maker");if(m){preview(m);}},true);'
            . 'document.addEventListener("taxmod-record-picked",function(e){var m=e.target.closest&&e.target.closest(".taxmod-stock-maker");if(m){preview(m);}});'
            // Earth r121: once a part's dialog closes, the preview is formed again from what is chosen.
            . 'document.addEventListener("change",function(e){var t=e.target,m=t&&t.classList&&t.classList.contains("taxmod-dialog-switch")&&t.closest(".taxmod-stock-maker");if(m&&!t.checked){setTimeout(function(){preview(m);},0);}});'
            . 'document.addEventListener("change",function(e){if(!e.target.closest||!e.target.closest(".taxmod-stock-maker")){makers();}});makers();'
            . '})();');
    }

    /**
     * D-1504: a material taken in a chooser puts its unit beside the quantity in the same dialog or row ({@see ListPage::quantity()});
     * only shown — the server books in the material's own unit. Printed once per page.
     */
    private static function unitScript(string $address): string
    {
        static $printed = false;

        if ($printed) {
            return '';
        }

        $printed = true;

        return PageAssets::script('taxmod-stock-stockpage-script-4', '(function(){var url=' . wp_json_encode(html_entity_decode($address)) . ';'
            . 'function put(r){var t=r.target;if(!t||t.type!=="radio"||!t.closest(".taxmod-record-choice")||!t.value){return;}'
            . 'var box=t.closest("tr,.taxmod-dialog-panel,form");var u=box&&box.querySelector(".taxmod-quantity-unit");if(!u){return;}'
            . 'fetch(url+"&thing="+encodeURIComponent(t.value),{credentials:"same-origin"}).then(function(a){return a.json();}).then(function(a){if(a&&a.success){u.textContent=a.data.unit||"";}}).catch(function(){});}'
            // A required chooser ({@see self::materialPicker()}): the submit buttons of its form stay off until a material is chosen.
            . 'function need(){document.querySelectorAll(' . wp_json_encode('.' . self::NEEDS_MATERIAL) . ').forEach(function(w){var f=w.closest("form");'
            . 'var r=w.querySelector(\'input[type="radio"]:checked\');var n=w.getAttribute("data-new-group");'
            // Stefan 01.01.2027: with «Neues Material» filled (its group chosen) the form may go as well — the material is made then.
            . 'var g=f&&n?[].some.call(f.querySelectorAll(\'[name="\'+n+\'"]\'),function(e){return (e.type==="radio"||e.type==="checkbox")?e.checked&&e.value!=="":e.value!==""&&e.value!=="0";}):false;'
            . 'var ok=(r&&r.value)||g;if(f){f.querySelectorAll(\'button[type="submit"]\').forEach(function(b){b.disabled=!ok;});}});}'
            . 'document.addEventListener("change",function(r){put(r);need();});document.addEventListener("taxmod-record-picked",function(r){put(r);need();});'
            . 'document.addEventListener("click",function(){setTimeout(need,0);});'
            . 'if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",need);}else{need();}})();');
    }

    /**
     * A material field in a reservation or split form. Stefan 21.12. «gleiche Darstellung = gleicher Baustein»: the modeller's one
     * material chooser ({@see self::recordPicker()}, D-1488) instead of a search line of its own with a word list; its id travels
     * under `$name` as before.
     */
    private function thingField(string $name, ?int $value): string
    {
        $word = $value === null ? '' : ($this->stock->recordLabels([$value])[$value] ?? '#' . $value);

        return $this->recordPicker($name, $value, $word);
    }

    /**
     * Filters a choice list as one types, and asks the material search for a thing; loads an order's purchases
     * once its details show. Public because the goods receipt cockpit shows the same booking form (D-1001).
     */
    public function script(bool $receipt = false): string
    {
        $search    = add_query_arg(['action' => self::THING_SEARCH, '_ajax_nonce' => wp_create_nonce(self::THING_SEARCH)], admin_url('admin-post.php'));
        $positions = add_query_arg(['action' => self::POSITIONS, '_ajax_nonce' => wp_create_nonce(self::POSITIONS)], admin_url('admin-post.php'));
        $failed    = __('Saving failed.', 'taxmod-stock');

        if ($receipt) {
            self::enqueueStoreAsk();

            // D-1422: the second button comes with modeller 1.9.33 (D-1910); before it the script would wait for an event never sent.
            if (version_compare((string) \Taxmod\WordPress\Plugin::VERSION, \TaxmodStock\WordPress\Plugin::BROWSE_ALSO_MODELLER, '>=')) {
                self::duplicateScript();
            }
        }

        // Stefan 01.12. «Kauf #39855 führt ins Leere»: a link to one row (a purchase, a lot) lands on it once the page has settled
        // — pictures loading above it shift the list after the browser jumped — and the row stands out.
        return $this->modellerAssets($receipt)
            . PageAssets::style('taxmod-stock-stockpage-style-5', 'tr[id^="taxmod-stock-"]:target>*{background:#fcf0c3}')
            . PageAssets::script('taxmod-stock-stockpage-script-6', 'addEventListener("load",function(){var h=location.hash&&document.getElementById(location.hash.slice(1));if(h){h.scrollIntoView({block:"center"});}});')
            . self::makerScript()
            . PageAssets::script('taxmod-stock-stockpage-script-7', '(function(){'
            . 'var url=' . wp_json_encode($search) . ',pos=' . wp_json_encode($positions) . ',post=' . wp_json_encode(admin_url('admin-post.php')) . ';'
            // D-1203: a message in the field beside the heading; a page without it keeps the browser's own.
            . 'function say(t,ok){if(window.taxmodMessage){window.taxmodMessage(t,ok?"ok":"bad");}else{window.alert(t);}}'
            // D-1408: the modeller swaps what an act changed (taxmod:replaced); an element kept across the swap is bound once.
            . 'var done=new WeakSet();function once(el){if(done.has(el)){return false;}done.add(el);return true;}'
            . 'function bind(root){if(root!==document&&window.taxmodStockMakers){window.taxmodStockMakers();}'
            . 'root.querySelectorAll(".taxmod-stock-filter").forEach(function(f){if(!once(f)){return;}var s=document.getElementById(f.dataset.for);if(!s){return;}var o=Array.prototype.slice.call(s.options);'
            . 'f.addEventListener("input",function(){var q=f.value.toLowerCase(),first=null;o.forEach(function(x){var fix=x.value===""||x.value==="new"||x.value==="keep"||x.value==="search";x.hidden=q!==""&&!fix&&x.text.toLowerCase().indexOf(q)<0;if(!fix&&!x.hidden&&!first){first=x;}});if(q!==""&&first){s.value=first.value;}});});'
            . 'root.querySelectorAll(".taxmod-stock-thing-search").forEach(function(f){if(!once(f)){return;}var t=document.getElementById(f.dataset.for),l=document.getElementById(f.getAttribute("list")),w;'
            . 'var un={},q=function(v){var p=f.closest(".taxmod-dialog-panel,form"),u=p&&p.querySelector(".taxmod-quantity-unit");if(u){u.textContent=v;}};'
            . 'f.addEventListener("input",function(){var m=f.value.match(/^#(\\d+)/);if(m){t.value=m[1];q(un[m[1]]||"");return;}t.value="";q("");clearTimeout(w);if(f.value.trim().length<2){return;}'
            . 'w=setTimeout(function(){fetch(url+"&term="+encodeURIComponent(f.value),{credentials:"same-origin"}).then(function(r){return r.json();}).then(function(j){l.innerHTML="";(j.data||[]).forEach(function(h){un[h.id]=h.unit||"";var x=document.createElement("option");x.value="#"+h.id+" · "+h.word+(h.node?" ("+h.node+")":"");l.appendChild(x);});});},250);});});'
            // INF-116: an order not yet arrived keeps its choice without a reload; the form comes back drawn anew.
            . 'root.querySelectorAll("form.taxmod-stock-assign").forEach(function(f){if(!once(f)){return;}f.addEventListener("submit",function(e){var b=e.submitter;if(b&&b.name==="booking"&&b.value!=="zuordnen"){return;}e.preventDefault();if(f.getAttribute("aria-busy")==="true"){return;}f.setAttribute("aria-busy","true");if(b){b.disabled=true;}var fd=new FormData(f);fd.set("action",' . wp_json_encode(self::ASSIGN) . ');fd.set("booking","zuordnen");'
            . 'var box=f.closest(".taxmod-stock-positions")||f.parentNode;fetch(post,{method:"POST",body:fd,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(j){var d=j.data||{};if(j.success&&d.html){box.innerHTML=d.html;bind(box);}say(d.message||' . wp_json_encode($failed) . ',!!j.success);})'
            . '.catch(function(){say(' . wp_json_encode($failed) . ',false);}).finally(function(){f.removeAttribute("aria-busy");if(b){b.disabled=false;}});});});'
            . 'root.querySelectorAll("tr").forEach(function(tr){if(!once(tr)){return;}var cb=tr.querySelector("input[name=\\"purchases[]\\"]");if(!cb||cb.disabled||tr.closest("form.taxmod-stock-assign")){return;}tr.querySelectorAll("select,input[type=text],input[type=search]").forEach(function(f){f.addEventListener("change",function(){cb.checked=true;});});});'
            . '}bind(document);'
            // e2e 10.12.: a booking refused for «Preis stimmt» lands on the row that says so — without relying on the address's anchor.
            . 'function refused(r){var x=r.querySelector(".taxmod-stock-price-refused");if(x&&!window.taxmodRefusedShown){window.taxmodRefusedShown=1;x.scrollIntoView({block:"center"});}}'
            . 'addEventListener("load",function(){refused(document);});'
            // Stefan 30.12. «so ein Warten-Logo …, solange die noch nicht geladen sind»: the spinner and a word while the rows load.
            . 'function load(box){if(box.dataset.loaded){return;}box.dataset.loaded="1";var cell=box;cell.setAttribute("aria-busy","true");cell.innerHTML=' . wp_json_encode('<span class="spinner is-active"></span>' . esc_html__('Loading order items …', 'taxmod-stock')) . ';'
            . 'fetch(pos+"&order="+encodeURIComponent(box.dataset.order)+(box.dataset.back?"&back="+encodeURIComponent(box.dataset.back):"")+(box.dataset.assign?"&assign=1":"")+(box.dataset.pick?"&pick="+encodeURIComponent(box.dataset.pick):"")+(box.dataset.stage?"&stage="+encodeURIComponent(box.dataset.stage):""),{credentials:"same-origin"}).then(function(r){return r.json();}).then(function(j){cell.innerHTML=(j.data&&j.data.html)||"";cell.removeAttribute("aria-busy");cell.setAttribute("data-taxmod-keep","");bind(cell);var h=location.hash&&document.getElementById(location.hash.slice(1));if(h&&cell.contains(h)){h.scrollIntoView({block:"center"});}refused(cell);})'
            . '.catch(function(){delete box.dataset.loaded;cell.removeAttribute("aria-busy");cell.textContent=' . wp_json_encode(__('Positions could not be loaded.', 'taxmod-stock')) . ';});}'
            // An order's purchases load once its details row shows: opened by hand, by «Expand all», or open from the start.
            . 'var seen="IntersectionObserver" in window?new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting){seen.unobserve(e.target);load(e.target);}});},{rootMargin:"200px"}):null;'
            . 'function boxes(r){r.querySelectorAll(".taxmod-stock-positions:not([data-loaded])").forEach(function(box){if(seen){seen.observe(box);}else{load(box);}});}boxes(document);'
            // Stefan 30.12. «lädt immer noch alle Positionen neu»: the page drawn again after a save keeps the rows already loaded
            // (data-taxmod-keep, live.js); only the order a save came from loads its rows again.
            . 'function dirty(e){var b=e.target&&e.target.closest?e.target.closest(".taxmod-stock-positions[data-loaded]"):null;if(b){b.dataset.dirty="1";}}'
            . 'document.addEventListener("submit",dirty,true);document.addEventListener("taxmod:saved",dirty);'
            . 'document.addEventListener("taxmod:replaced",function(e){var r=e.target&&e.target.querySelectorAll?e.target:document;'
            . 'document.querySelectorAll(".taxmod-stock-positions[data-dirty]").forEach(function(b){delete b.dataset.dirty;delete b.dataset.loaded;b.removeAttribute("data-taxmod-keep");});bind(r);boxes(document);});'
            // D-1087: the branch he opened in the tree beside the material search is the group «Neues Material» proposes.
            . 'var browsed={};document.addEventListener("taxmod-browse-node",function(e){var pick=e.target.closest?e.target.closest("tr"):null,f=pick&&pick.querySelector("[name^=\\"thing[\\"]"),m=f&&/^thing\\[(\\d+)\\]/.exec(f.name);if(m){browsed[m[1]]=String(e.detail.node);}});'
            // D-1309: a view dialog's frame is loaded by the modeller's view-dialog.js, which STYLE_ACTION brings (modeller 0.2.69).
            . 'document.addEventListener("change",function(e){var sw=e.target;if(!sw.classList||!sw.classList.contains("taxmod-dialog-switch")||!sw.checked){return;}'
            // A group already chosen in the row's search is the group «Neues Material» proposes (his report 2026-11-01).
            . 'var nm=/^taxmod-stock-new-(\\d+)$/.exec(sw.id||"");if(nm){var r=document.querySelector("input[name=\\"thing["+nm[1]+"]\\"]:checked"),g=r&&/^new-(\\d+)$/.exec(r.value),gid=g?g[1]:(browsed[nm[1]]||""),sel=document.querySelector("select[name=\\"newgroup["+nm[1]+"]\\"]");if(gid&&sel&&sel.querySelector("option[value=\\""+gid+"\\"]")){sel.value=gid;}'
            // The group tree stands once per page and only a placeholder in the row ({@see StockService::sharedTrees()}): it is put in
            // first — fetched where it is large — and the group is chosen once it stands there.
            . 'var pre=function(){var rb=gid&&document.querySelector("input[name=\\"newgroup["+nm[1]+"]\\"][value=\\""+gid+"\\"]");if(rb){rb.checked=true;var ch=rb.closest(".taxmod-chooser"),tx=rb.parentNode.textContent.trim();if(ch){ch.querySelectorAll(":scope > .taxmod-dialog-open, .taxmod-chooser-current").forEach(function(e){e.textContent=tx;});}}};'
            . 'var st=gid&&document.querySelector(".taxmod-record-stub[data-taxmod-name=\\"newgroup["+nm[1]+"]\\"]");if(st&&window.taxmodPutBodies){window.taxmodPutBodies(st.parentNode,pre);}pre();}});'
            // D-1361, his report 2026-11-14 «übernimmt er immer noch nicht den Lagerort, den ich eingestellt habe im Material … wenn
            // ich den Dialog schließe»: the server draws the order's rows again and only this row's place is swapped — when he
            // has not chosen another one in the row meanwhile. Nothing is saved until «Zuordnung speichern» or the booking.
            . 'document.addEventListener("change",function(e){var sw=e.target,m=sw&&sw.id&&/^taxmod-stock-material-(\\d+)$/.exec(sw.id);if(!m||sw.checked){return;}'
            . 'var row=document.getElementById("taxmod-stock-purchase-"+m[1]),cell=row&&row.querySelector("td.taxmod-stock-receipt-place"),box=row&&(row.closest(".taxmod-stock-positions")||row);if(!cell||!box||!box.dataset.order){return;}'
            . 'var now=function(c){var f=c.querySelector("input[name=\\"location["+m[1]+"]\\"]:checked")||c.querySelector("input[type=hidden][name=\\"location["+m[1]+"]\\"],select[name=\\"location["+m[1]+"]\\"]");return f?String(f.value||"0"):"0";};'
            . 'if(now(cell)!==cell.dataset.drawn){return;}'
            . 'fetch(pos+"&order="+encodeURIComponent(box.dataset.order)+(box.dataset.back?"&back="+encodeURIComponent(box.dataset.back):"")+(box.dataset.assign?"&assign=1":"")+(box.dataset.pick?"&pick="+encodeURIComponent(box.dataset.pick):""),{credentials:"same-origin"}).then(function(r){return r.json();}).then(function(j){'
            . 'var doc=new DOMParser().parseFromString((j.data&&j.data.html)||"","text/html"),fr=doc.getElementById("taxmod-stock-purchase-"+m[1]),fc=fr&&fr.querySelector("td.taxmod-stock-receipt-place");'
            . 'if(!fc||fc.dataset.drawn===cell.dataset.drawn||now(cell)!==cell.dataset.drawn){return;}fc=document.importNode(fc,true);'
            // The cell's chooser may name a tree this page has not drawn yet (the material's Standard-Lagerorte on top): its template comes along.
            . 'doc.querySelectorAll("template.taxmod-shared-body").forEach(function(t){if(!document.querySelector("template.taxmod-shared-body[data-taxmod-body=\\""+t.getAttribute("data-taxmod-body")+"\\"]")){row.closest("table").after(document.importNode(t,true));}});'
            . 'cell.replaceWith(fc);var cb=row.querySelector("input[name=\\"purchases[]\\"]");if(cb&&!cb.disabled){cb.checked=true;}});});'
            . '(function(){var mo=(new URLSearchParams(location.search).get("material")||"").replace(/\\D/g,""),n=0;if(!mo){return;}'
            // The rows of an order arrive after the page (lazy details), so the switch is looked for until it is there.
            . 'var t=setInterval(function(){var ms=document.getElementById("taxmod-stock-material-"+mo);if(ms){clearInterval(t);ms.checked=true;ms.dispatchEvent(new Event("change",{bubbles:true}));}else if(++n>40){clearInterval(t);}},250);})();'
            // Stefan 10.12.: typing the row's quantity weighs the price per piece again, a moment after the last key — the warning
            // and «Preis stimmt» come or go; a quantity left as drawn counts by the pack, as the booking will.
            // E42, D-1750: fewer than bought is a partial delivery — the price per piece stays, only more than bought shares the total.
            . 'var wait={};var weigh=function(e){var q=e.target,m=q&&q.name&&/^quantity\\[(\\d+)\\]$/.exec(q.name);if(!m){return;}'
            . 'clearTimeout(wait[m[1]]);wait[m[1]]=setTimeout(function(){document.querySelectorAll(".taxmod-stock-price-live[data-purchase=\\""+m[1]+"\\"]").forEach(function(w){'
            . 'var d=w.dataset,n=parseFloat(String(q.value).replace(/\\s/g,"").replace(",",".")),was=parseFloat(d.was),u=parseFloat(d.unit),b=parseFloat(d.before);if(!(b>0)||!(u>0)){return;}'
            // Stefan 22.12.: the field shows pieces (packs × content); left so, the pack counts — any other number is pieces, as on the server.
            . 'var pk=parseFloat(d.pack)||1,drawn=(was||0)*pk,each=isNaN(n)||Math.abs(n-drawn)<1e-7?u/pk:(n>was&&was>0?u*was/n:u),r=(each/b-1)*100,on=Math.abs(r)>parseFloat(d.limit);'
            . 'var line=w.querySelector(".taxmod-stock-price-warning-line"),ok=w.querySelector(".taxmod-stock-price-ok"),tx=w.querySelector(".taxmod-stock-price-warning a,.taxmod-stock-price-text");'
            . 'if(line){line.hidden=!on;}if(ok){ok.hidden=!on;}if(tx){tx.textContent=(r<0?d.below:d.above).replace("{p}",Math.round(Math.abs(r)).toLocaleString("de-DE"));}});},400);};document.addEventListener("input",weigh);document.addEventListener("change",weigh);'
            . '})();');
    }

    /** @return list<InventoryRow> */
    private function inventoryRows(): array
    {
        $rows = [];

        foreach ((array) ($_POST['rows'] ?? []) as $index => $row) {
            $row      = is_array($row) ? wp_unslash($row) : [];
            $thing    = absint($row['thing'] ?? 0) ?: null;
            $group    = absint($row['group'] ?? 0);
            $name     = sanitize_text_field((string) ($row['name'] ?? ''));
            $typed    = $this->stock->countTyped($row);
            $quantity = sanitize_text_field($typed['quantity']);
            $money    = $typed['value'] ?? $typed['total'];

            // An empty row is no row; a row with neither a thing nor a name for a new one is left out the same way.
            if ($quantity === '' || ($thing === null && $name === '')) {
                continue;
            }

            $rows[] = new InventoryRow(
                $thing,
                $thing === null ? new NewThing($group, $name, null, $this->stock->manufacturerTyped((array) wp_unslash($_POST['countfields_' . absint($index)] ?? []), $group)) : null,
                $name,
                $quantity,
                $typed['value'] === null ? null : sanitize_text_field($typed['value']['amount']),
                sanitize_text_field($typed['note']),
                $typed['total'] === null ? null : sanitize_text_field($typed['total']['amount']),
                ($money['unit'] ?? null) === null ? null : sanitize_text_field((string) $money['unit'])
            );
        }

        return $rows;
    }

    /**
     * D-1058: the reasons offered for «Nicht einlagern»; any other text is accepted too.
     *
     * ⚠️ *INFERRED from the card's context; he has not named his list yet.*
     *
     * @return list<string>
     */
    private static function notStockedReasons(): array
    {
        return [__('private', 'taxmod-stock'), __('built in at once', 'taxmod-stock'), __('given away', 'taxmod-stock'), __('sent back', 'taxmod-stock'), __('disposed of as defective', 'taxmod-stock')];
    }

    /** His word 2026-11-29 «mal private vorbelegen»: the reason «Nicht einlagern» opens with — the first of the offered ones, changeable. */
    private static function presetReason(): string
    {
        return self::notStockedReasons()[0];
    }

    /**
     * D-1111: the material's text as a link with the effect of the row's «Material» button — it toggles the same dialog
     * switch, so the same frame loads; without the modeller's dialog it opens the same page the button opens.
     */
    private function materialLink(int $purchase, int $thing, string $text, string $class = ''): string
    {
        return '<label class="' . esc_attr(trim($class . ' taxmod-stock-material-link taxmod-label-link')) . '" for="' . esc_attr('taxmod-stock-material-' . $purchase) . '">' . esc_html(trim($text) === '' ? '#' . $thing : $text) . '</label>';
    }

    /** D-1058: the reason field and the «Nicht einlagern» button of one purchase. */
    /**
     * The order each purchase is a position of, read once (order_lines backwards).
     *
     * @return array<int, int> purchase → order
     */
    private function ordersOfPurchases(): array
    {
        $orders = $this->stock->table('order');
        $field  = $this->stock->structure()->field('order_lines');
        $out    = [];

        foreach ($orders->ids() as $order) {
            foreach ($orders->all($order, $field) as $line) {
                $out[(int) $line] = $order;
            }
        }

        return $out;
    }

    /**
     * Stefan 07.12.: «Umbuchen» of a booked purchase on «Eingebucht» — its lots, each whole, to the place chosen here (one Vorgang
     * «Umbuchung», taken back by its Storno). Only for whoever may book stock.
     */
    private function relocateDialog(int $purchase, string $formId): string
    {
        if (! current_user_can(StockRights::ofKind('postenumbuchen'))) {
            return '';
        }

        $body = self::actForm([['label' => __('To', 'taxmod-stock'),
            'control' => $this->stock->placeChooser('relocate[' . $purchase . ']', 0, $formId, [], [], false, true, __('Target storage place', 'taxmod-stock')),
            'hint' => __('Transfers each lot of the order item entirely from the place where it lies to the chosen place: one transaction «Transfer», «Cancel booking» at the material\'s transactions takes it back.', 'taxmod-stock')]]);

        return ListPage::dialogAction('taxmod-stock-relocate-' . $purchase, __('Move stock', 'taxmod-stock'), __('Transfer the order item\'s lots', 'taxmod-stock'),
            $body, 'booking', 'eingangumbuchen-' . $purchase, __('Move stock', 'taxmod-stock'), $formId, self::icon('ICON_TRANSFER')) . ' ';
    }

    /**
     * Beta 1.0.1 (S13): «Ausbuchen» at the booked order item, as at the material's lots. One lot at one place opens the row's
     * dialog; more of them open the material's stock, where each lot has its own.
     */
    private function receivedBookOut(int $purchase): string
    {
        $ledger = $this->stock->ledger();
        $lotOf  = $this->stock->table('lot');
        $where  = $this->stock->structure()->field('lot_location');
        $at     = [];
        $thing  = null;
        // One reader of the purchases' lots for all rows of the page (it reads the lot table once).
        $this->bookOutInbound ??= new \TaxmodStock\WordPress\InboundService($this->stock);

        foreach ($this->bookOutInbound->lotsOf($purchase) as $lot) {
            foreach ($ledger->placesOf((int) $lot) as $place => $quantity) {
                if ($quantity <= 0.0) {
                    continue;
                }

                $thing ??= $ledger->thingOf((int) $lot);
                // As «Eingebucht» names the place (InboundPage::whereItWent): a line without one lies at the lot's «Lagerort».
                $at[] = [(int) $lot, (int) $place > 0 ? (int) $place : (int) $lotOf->first((int) $lot, $where), (float) $quantity];
            }
        }

        if ($thing === null) {
            return '';
        }

        return (count($at) === 1 && $at[0][1] > 0 ? $this->bookOutDialog($thing, $at[0][0], $at[0][1], $at[0][2]) : $this->bookOutButton(self::thingUrl($thing, 'bestand'))) . ' ';
    }

    /**
     * D-1069: the material of a purchase in a dialog — its own page with every view, so a placeholder from the goods receipt is
     * filled where materials are filled (his word 2026-11-01: «im grunde müssten wir doch im dialog einfach nur die material
     * ansicht zeigen»). The frame loads when the dialog opens.
     */
    private function materialDialog(int $purchase, int $thing, string $name): string
    {
        // His answer 2026-11-01 (screenshot of the stock material page): the stock's own material view, not the modeller's.
        // D-1309: in the modeller's one view dialog (S14) — the frame loads when it opens, «Open fully» in a new tab.
        // D-1451: drawn as the icon square; on a modeller without the icon a button with the word (his finding 2026-11-18).
        return ListPage::viewDialog('taxmod-stock-material-' . $purchase, __('Material', 'taxmod-stock'), sprintf(__('Edit material: %s', 'taxmod-stock'), $name === '' ? '#' . $thing : $name),
            self::thingUrl($thing, 'daten'), self::icon('ICON_EDIT'), true);
    }

    /**
     * D-1072, his word 2026-11-01: «wir brauc hen einen button für neues material erst suchen ist doof» — the group asked in a dialog,
     * the material created at once (D-1062, D-1071) and then filled through «Material».
     */
    private function newThingDialog(int $purchase, string $formId, bool $outside = true): string
    {
        // D-1075: the modeller's node chooser — search and tree, the one view he set for choosing in the tree.
        $chooser = $this->stock->groupChooser('newgroup[' . $purchase . ']', 0, $formId, '', true, true);
        $maker   = $this->manufacturerControl('newfields_' . $purchase, 'newgroup[' . $purchase . ']');
        $purchases = $this->stock->table('purchase');
        $s         = $this->stock->structure();
        $label     = (string) ($purchases->first($purchase, $s->field('label')) ?? '');
        // Earth-e2e 20.12. (WE 85063): the word typed in the chooser reaches the mask (data-browse-mask-name); without one the order
        // item's name stands, as before.
        // Inside the receipt form the name needs no `form=`; only a row standing outside it names the form (bytes per row).
        // Prüftor 30.12. (bytes per goods-in row): where place and source come from is the dialog's lead line, not a «?» of its own.
        $field   = '<p class="description">' . esc_html__('Storage place and source come from the order.', 'taxmod-stock') . '</p>'
            . self::actForm(array_merge([['label' => __('Group', 'taxmod-stock'),
            'control' => $chooser],
            ['label' => __('Designation', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Line, 'newname[' . $purchase . ']', $label, ['size' => 40] + ($outside ? ['form' => $formId] : []))]],
            // D-1255: the manufacturer goes into the new material, through the modeller's own control.
            $maker === '' ? [] : [['label' => __('Manufacturer', 'taxmod-stock'), 'control' => $maker]]));
        // D-1695: the materials that look like the one the purchase would make, asked when the dialog opens and as the name is typed.
        $field    .= SimilarHint::element('material', 'newname[' . $purchase . ']', $label, $s->hasField('purchase_number') ? (string) ($purchases->first($purchase, $s->field('purchase_number')) ?? '') : '');

        // Earth-e2e 20.12.: without a group «Anlegen» only saved the row and made nothing, silently — it stays grey until a group is
        // chosen, its reason as tooltip. Design-Nachtcheck 21.12.: through the modeller's dialogAction(needs:), not rewritten HTML.
        // Its own opener stays hidden — the chooser's «+» opens it (taxmod-stock-receipt-material, logistics-shell.css) — so it is
        // drawn as its word, not as an icon square: the dialog stands in every goods-in row (inbound-check ceiling, bytes per row).
        return ListPage::dialogAction('taxmod-stock-new-' . $purchase, __('New material', 'taxmod-stock'), __('Create new material', 'taxmod-stock'), $field, 'booking', 'zuordnen', __('Create', 'taxmod-stock'), '', '',
            needs: 'newgroup[' . $purchase . ']', needsTitle: __('Choose a group first.', 'taxmod-stock')) . ' ';
    }

    /**
     * Stefan 22.12.2026 (card «Kopieren jetzt, KI nach 1.0», buzzer 5 V bought as 3 V): «Kopieren» of a similar material from the
     * receipt — the one chosen here as the model, for each ticked order item; created and assigned without leaving the goods
     * receipt. A choice of the one bulk bar, drawn once a page (receipt ceilings D-1447). Grey until a material is chosen.
     */
    private function copyThingAsk(string $formId): string
    {
        $address = static fn (string $action): string => add_query_arg(['action' => $action, '_ajax_nonce' => wp_create_nonce($action)], admin_url('admin-post.php'));
        $field   = self::actForm([
            ['label' => __('Similar material', 'taxmod-stock'),
                'control' => \Taxmod\WordPress\Admin\RecordPick::remote('copyfrom', null, '', [
                    'search' => __('Find material …', 'taxmod-stock'),
                    'tree'   => __('Choose in the tree', 'taxmod-stock'),
                    'clear'  => __('Reset', 'taxmod-stock'),
                ], false, '', $formId, [], ['search' => $address(self::THING_SEARCH), 'branch' => $address(self::THING_BRANCH), 'title' => __('Choose the material to copy', 'taxmod-stock')]),
                'hint' => __('Each ticked order item gets its own copy with all data and the stock view of this material, but no stock; its source is the order item\'s shop and number.', 'taxmod-stock')],
            ['label' => __('Designation', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Line, 'copyname', '', ['size' => 40, 'form' => $formId]),
                'hint' => __('Only with one ticked order item; empty, each copy is named like its order item. Where the group composes the designation, it is composed from the fields.', 'taxmod-stock')],
        ]);

        return '<div class="alignleft actions">' . ListPage::dialogAction('taxmod-stock-copy-assign-' . $formId, __('Copy similar material …', 'taxmod-stock'), __('Copy similar material and assign to ticked', 'taxmod-stock'), $field, 'booking', 'kopiezuweisen', __('Copy and assign', 'taxmod-stock'), $formId,
            needs: 'copyfrom', needsTitle: __('Choose a material first.', 'taxmod-stock')) . '</div>';
    }

    /**
     * Stefan 30.12.2026 («hier wäre es jetzt schön, wenn man sagen könnte, duplizieren und anpassen»): in the tree dialog of a
     * receipt row's material, «Duplicate and adapt» beside «Apply». It sends the row alone as «Copy similar material» with the
     * marked material ({@see self::copyAndAssign()}): the copy is made, assigned and its dialog opens. Once per page, no bytes per row:
     * the word goes onto a row's chooser when its tree opens. Queued with the page ({@see self::script()}): the rows of an order's
     * details are loaded afterwards, where a queued script reaches no page.
     */
    private static function duplicateScript(): string
    {
        static $printed = false;

        if ($printed) {
            return '';
        }

        $printed = true;

        return PageAssets::script('taxmod-stock-stockpage-script-8', '(function(){var word=' . wp_json_encode(__('Duplicate and adapt', 'taxmod-stock')) . ';'
            . 'var cell=".taxmod-stock-receipt-material .taxmod-record-pick";'
            . 'document.addEventListener("click",function(e){var b=e.target instanceof Element?e.target.closest(".taxmod-record-browse"):null;'
            . 'var p=b?b.closest(cell):null;if(p&&!b.classList.contains("taxmod-record-browse-create")){p.setAttribute("data-browse-also",word);}else if(p){p.removeAttribute("data-browse-also");}},true);'
            . 'document.addEventListener("taxmod-browse-also",function(e){var p=e.target instanceof Element?e.target.closest(cell):null;var id=e.detail&&e.detail.id;'
            . 'var row=p?p.closest("tr"):null;var tick=row?row.querySelector(\'input[name="purchases[]"]\'):null;var f=tick?tick.form:null;if(!f||!id){return;}'
            . 'Array.prototype.forEach.call(f.elements,function(t){if(t.name==="purchases[]"){t.checked=false;}});tick.checked=true;'
            . 'var i=document.createElement("input");i.type="hidden";i.name="duplicate";i.value=String(id);f.appendChild(i);'
            . 'var go=document.createElement("button");go.type="submit";go.name="booking";go.value="kopiezuweisen";go.hidden=true;f.appendChild(go);go.click();});})();');
    }

    /**
     * The copies made and assigned to the ticked rows; on one order's page the other rows' choices saved as with «Zuordnen».
     *
     * @param list<int> $ticked
     * @return array<string, mixed>
     */
    private function copyAndAssign(array $ticked, bool $multi): array
    {
        // Stefan 30.12. «duplizieren und anpassen»: the second button of a row's tree dialog sends the marked material as `duplicate`.
        $from = absint($_POST['duplicate'] ?? 0) ?: absint($_POST['copyfrom'] ?? 0);

        if ($ticked === [] || $from < 1) {
            throw StockError::nothingToBook();
        }

        $name    = count($ticked) === 1 ? sanitize_text_field(wp_unslash((string) ($_POST['copyname'] ?? ''))) : '';
        $orders  = array_map('absint', (array) ($_POST['order_of'] ?? []));
        $single  = absint($_POST['order'] ?? 0);
        $orderOf = [];

        foreach ($ticked as $purchase) {
            $orderOf[$purchase] = $multi ? (int) ($orders[$purchase] ?? 0) : $single;
        }

        // Prüftor 22.12.: the copies and their assignments are one act; the other rows' choices follow as «Zuordnen» saves them.
        $made = $this->stock->copyForPurchases($from, $orderOf, $name);

        if (! $multi) {
            $rest = array_flip($ticked);
            $this->stock->assignPurchases($single, array_diff_key($this->assignedThings(), $rest), $this->assignedPlaces(), array_diff_key($this->newThings(), $rest), $this->receiptQuantities(false));
        }

        return $made['answer'];
    }

    /**
     * «Angehakte angekommen»: the material choice is saved first, then the order arrives.
     *
     * @param list<int> $ticked
     * @return array<string, mixed>
     */
    private function arriveTicked(int $order, array $ticked, string $today): array
    {
        if ($ticked === []) {
            throw StockError::nothingToBook();
        }

        $this->stock->assignPurchases($order, $this->assignedThings(), $this->assignedPlaces(), $this->newThings(), $this->receiptQuantities(false));

        // D-1411: only the ticked purchases arrive; the others stay where they are.
        return (new \TaxmodStock\WordPress\InboundService($this->stock))->markPurchasesArrived($order, $ticked, $today);
    }

    /**
     * The count of purchases taken back, and each one left with the lot that holds it (architecture 16.11., D-1254).
     *
     * @param array{done: list<int>, skipped: array<int, int>} $undone
     */
    private function unbookedText(array $undone): string
    {
        /* translators: %d: number of purchases */
        $text = sprintf(_n('Undone: %d order item is out of stock again.', 'Undone: %d order items are out of stock again.', count($undone['done']), 'taxmod-stock'), count($undone['done']));

        $rows = [];

        foreach ($undone['skipped'] as $purchase => $lot) {
            /* translators: 1: purchase id, 2: lot id */
            $text .= ' ' . sprintf(__('Order item #%1$d stays: its lot #%2$d was transferred, consumed or counted.', 'taxmod-stock'), $purchase, $lot);
            // 2.0 item 6: each order item left booked in, in the error log with its lot (Stefan 22.12. «popup mit fehlerprotokoll»).
            $rows[] = [
                'label'  => '#' . $purchase,
                'url'    => self::lotUrl($this->stock->thingOfLot((int) $lot), (int) $lot),
                /* translators: %d: lot id */
                'reason' => sprintf(__('Its lot #%d was transferred, consumed or counted: take that back first.', 'taxmod-stock'), $lot),
            ];
        }

        Notice::report(
            __('Undo goods in: not everything went back', 'taxmod-stock'),
            /* translators: 1: order items taken back, 2: order items ticked */
            sprintf(__('%1$d of %2$d order items taken back. Still booked in:', 'taxmod-stock'), count($undone['done']), count($undone['done']) + count($rows)),
            $rows
        );

        return $text;
    }

    /**
     * His word 2026-11-29 «der Angekommen-Button ist ja pro Position … da oben … ist es aber eigentlich die Mehrfachaktion»: before
     * arrival each purchase has its own «Angekommen»; the bulk choice stays for the ticked ones. Its material choice is saved first.
     */
    private function arrivedButton(bool $assign, int $purchase): string
    {
        return $assign ? ListPage::iconButton('yes-alt', __('Arrived', 'taxmod-stock'), name: 'booking', value: 'angekommen-' . $purchase) . ' ' : '';
    }

    /** His word 2026-11-29 «zurück zu versendet gibts nicht nur als massen operation»: once arrived, each purchase steps back on its own. */
    private function notArrivedButton(bool $assign, int $purchase): string
    {
        // The icon carries the word as its tooltip; the rows of «Angekommen» are held to a byte ceiling (D-1447).
        return $assign ? '' : ListPage::iconButton('controls-back', __('Not arrived (back to Shipped or Ordered)', 'taxmod-stock'), name: 'booking', value: 'nichtangekommen-' . $purchase) . ' ';
    }

    private function closeControls(int $purchase): string
    {
        $id     = (string) $purchase;
        $field  = self::actForm([['label' => __('Reason', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Line, 'reason[' . $id . ']', self::presetReason(), ['list' => 'taxmod-stock-reasons', 'size' => 40]),
            // Ablauf-Test 23.12. (S06): the goods receipt deletes nothing — a wrong or doubled order item is closed here too.
            'hint' => __('Also for a wrong or doubled order item. Back: «Undo» at the order item.', 'taxmod-stock')]]);
        $action = 'nichteinlagern-' . $id;

        // D-1063: the reason is asked in the one dialog every list uses.
        return ListPage::dialogAction('taxmod-stock-close-' . $id, __('Do not put away', 'taxmod-stock'), __('Close without stock', 'taxmod-stock'), $field, 'booking', $action, __('Do not put away', 'taxmod-stock'), '', self::icon('ICON_NOT_STORED'));
    }

    private function formStart(string $booking): string
    {
        // D-1377: where a booking returns to — the page that opened its form (`return`), else the page the form stands on.
        // Einbuchen only with an explicit `return`: without it, it goes to the lot as ever.
        $return = in_array($booking, self::RETURNING, true)
            ? (self::returnUrl((string) ($_GET['return'] ?? '')) ?: (in_array($booking, ['wareneingang', 'einlagern', 'verbrauch', 'inventur'], true) ? '' : self::returnUrl(rawurlencode(self::here()))))
            : '';

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="booking" value="' . esc_attr($booking) . '">'
            . ($return === '' ? '' : '<input type="hidden" name="return" value="' . esc_attr(rawurlencode($return)) . '">')
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false);
    }

    /**
     * His word 2026-11-20 20:23: «Wenn ich im Bestand suche, springt er in die Materialübersicht … ich möchte den Bestand wissen» —
     * a search started on the page «Bestand» keeps to what is in stock and a single hit opens its stock; the rows stay closed
     * (his word 2026-11-22).
     */
    public static function asksStock(): bool
    {
        return ($_GET[self::ASKS_STOCK] ?? '') === '1';
    }

    private function listRequest(): StockList
    {
        $orderBy = sanitize_key((string) ($_GET['orderby'] ?? ''));

        return new StockList(
            sanitize_text_field(wp_unslash((string) ($_GET['s'] ?? ''))),
            sanitize_key((string) ($_GET['filter'] ?? '')),
            in_array($orderBy, StockList::ORDER_BY, true) ? $orderBy : 'name',
            sanitize_key((string) ($_GET['order'] ?? '')) === 'desc',
            Wildcard::matches(...)
        );
    }

    /**
     * The page address of a tab with the current search, filter and order, changed by `$change`.
     *
     * @param array<string, string> $change
     */
    private function listUrl(string $tab, StockList $list, array $change): string
    {
        $query = array_filter([
            ...$this->hostQuery($tab),
            's'       => trim($list->search),
            'filter'  => $list->filter,
            'orderby' => $list->orderBy === 'name' ? '' : $list->orderBy,
            'order'   => $list->descending ? 'desc' : '',
            'group'   => in_array($tab, ['material', 'gruppenbestand'], true) ? sanitize_key((string) ($_GET['group'] ?? '')) : '',
            self::ASKS_STOCK => $tab === 'material' && self::asksStock() ? '1' : '',
        ]);

        return admin_url('admin.php?' . http_build_query(array_filter(array_merge($query, $change)), '', '&'));
    }

    /**
     * Search box, the filters, bulk bar with «Expand all» and the count, all from the shared list page (D-989).
     *
     * @param list<array{0: string, 1: array<string, string>, 2: string, 3: string}> $filters
     * @param array<string, string>                                                $keep    query values the search keeps
     */
    private function tools(string $tab, StockList $list, array $filters, array $keep, string $placeholder, string $count, string $more = '', array $asking = []): string
    {
        $hidden = array_filter(array_merge([
            ...$this->hostQuery($tab),
            'orderby' => $list->orderBy === 'name' ? '' : $list->orderBy,
            'order'   => $list->descending ? 'desc' : '',
        ], $keep));

        // The shared bar posts its choice as «action», which admin-post routes on: the handler's name goes in its place, so
        // a dialog joining the bulk form (form=) reaches the handler with the rows ticked.
        $bar = str_replace(
            ['name="action" id="' . self::BULK_FORM . '-action"', '</form>'],
            ['name="bulk" id="' . self::BULK_FORM . '-action"', '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
                . ($this->host === [] ? '' : '<input type="hidden" name="' . self::HOST_RETURN . '" value="' . esc_attr(rawurlencode($this->listUrl($tab, $list, []))) . '">') . '</form>'],
            // D-1462: the search stands in the bar's row, on the right — put in after, so its GET form keeps no «action».
            Bar::bulk(self::BULK_FORM, self::ACTION, [], $count, ListPage::filters(self::FILTER_FORM, $filters) . $more, true, $asking, self::SEARCH_SPOT)
        );

        return str_replace(self::SEARCH_SPOT, ListPage::searchBox(self::FILTER_FORM, $list->search, $placeholder, $hidden, __('Search', 'taxmod-stock')), $bar);
    }

    /**
     * The shared bulk bar with every action of the list in its choice (D-1202); a modeller before 0.1.190 draws the dialogs'
     * own buttons beside it instead.
     *
     * @param array<string, array{0: string, 1: string}> $asking
     */
    private static function bulkBar(string $form, string $count, string $beside, array $asking): string
    {
        if ((new \ReflectionMethod(ListPage::class, 'bulkBar'))->getNumberOfParameters() >= 7) {
            return Bar::bulk($form, self::ACTION, [], $count, $beside, true, $asking);
        }

        return Bar::bulk($form, self::ACTION, [], $count, implode('', array_column($asking, 1)) . $beside);
    }

    /** @return array<string, string> */
    private function materialFilters(): array
    {
        return [
            ''                  => __('All materials', 'taxmod-stock'),
            StockList::IN_STOCK => __('Only with stock', 'taxmod-stock'),
            StockList::LOW      => __('Under minimum stock', 'taxmod-stock'),
        ] + ($this->stock->structure()->hasField('retired') ? [StockList::RETIRED => __('Retired', 'taxmod-stock')] : []);
    }

    /** @return array{0: string, 1: string, 2: string, 3: ''|'asc'|'desc'} a sortable column for the shared list page */
    private function sortColumn(string $tab, StockList $list, string $key, string $label, string $width): array
    {
        $current = $list->orderBy === $key;
        $next    = $current && ! $list->descending ? 'desc' : 'asc';

        return [$label, $width, $this->listUrl($tab, $list, ['orderby' => $key === 'name' ? '' : $key, 'order' => $next === 'desc' ? 'desc' : '']),
            $current ? ($list->descending ? 'desc' : 'asc') : ''];
    }

    /** @param int $columns the module's columns; the list page adds the checkbox and the actions column */
    private function noItems(int $columns): string
    {
        return '<tr class="no-items"><td class="colspanchange" colspan="' . esc_attr((string) ($columns + 2)) . '">' . esc_html__('Nothing found.', 'taxmod-stock') . '</td></tr>';
    }

    private function title(string $kind, string $today): string
    {
        $given = sanitize_text_field(wp_unslash((string) ($_POST['title'] ?? '')));

        return $given !== '' ? $given : $kind . ' ' . $today;
    }

    /** D-1178, his word «3 Leisten + 12 Pins»: the stock in whole packs and the rest. */
    private function inPacks(Pack $pack, float $pieces): string
    {
        [$packs, $rest] = $pack->split($pieces);

        /* translators: 1: whole packs, 2: name of the pack, 3: pieces left over */
        return sprintf(__('(%1$d × %2$s + %3$s)', 'taxmod-stock'), $packs, $pack->name === '' ? __('Pack', 'taxmod-stock') : $pack->name, ListPage::number($rest));
    }


}
