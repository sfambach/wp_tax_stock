<?php declare(strict_types=1);

namespace TaxmodStock\WordPress;

use Taxmod\Core\Renderer\DecimalText;
use Taxmod\Core\Exception\ModelDoorRefused;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Draw\SelectMarkup;
use Taxmod\WordPress\ModelDoor;
use TaxmodStock\Core\LabelQuestion;
use TaxmodStock\Core\Conformity;
use TaxmodStock\Core\Contacts;
use TaxmodStock\Core\CutPlan;
use TaxmodStock\Core\CartFile;
use TaxmodStock\Core\SupplierNumber;
use TaxmodStock\Core\Quantity;
use TaxmodStock\Core\QuantityParts;
use TaxmodStock\Core\CutSources;
use TaxmodStock\Core\RoundContact;
use TaxmodStock\Core\StripCut;
use TaxmodStock\Core\StripSplit;
use TaxmodStock\Core\BoardLabor;
use TaxmodStock\Core\Bookings;
use TaxmodStock\Core\BuildPlan;
use TaxmodStock\Core\BuildPrices;
use TaxmodStock\Core\Calculation;
use TaxmodStock\Core\CostRecalculation;
use TaxmodStock\Core\TestTime;
use TaxmodStock\Core\InboundArchive;
use TaxmodStock\Core\InventoryRow;
use TaxmodStock\Core\LagerChanges;
use TaxmodStock\Core\LagerInput;
use TaxmodStock\Core\Ledger;
use TaxmodStock\Core\LocationRules;
use TaxmodStock\Core\LocationSettings;
use TaxmodStock\Core\NewThing;
use TaxmodStock\Core\Purchasing;
use TaxmodStock\Core\LocationChanges;
use TaxmodStock\Core\PlaceKindChange;
use TaxmodStock\Core\MaterialCopy;
use TaxmodStock\Core\NamedCopy;
use TaxmodStock\Core\LocationTree;
use TaxmodStock\Core\OutputPlan;
use TaxmodStock\Core\Pack;
use TaxmodStock\Core\PriceSuggestion;
use TaxmodStock\Core\TakeOver;
use TaxmodStock\Core\GroupStock;
use TaxmodStock\Core\TitlePicture;
use TaxmodStock\Core\FitLevel;
use TaxmodStock\Core\PlaceFit;
use TaxmodStock\Core\BlockedStock;
use TaxmodStock\Core\PlaceFunctions;
use TaxmodStock\Core\PlaceTypes;
use TaxmodStock\Core\ProjectBill;
use TaxmodStock\Core\NotStocked;
use TaxmodStock\Core\OrderStatusEvent;
use TaxmodStock\Core\ReceiptChoice;
use TaxmodStock\Core\ReceiptPlan;
use TaxmodStock\Core\SourcePack;
use TaxmodStock\Core\Purpose;
use TaxmodStock\Core\ReservationRow;
use TaxmodStock\Core\Reservations;
use TaxmodStock\Core\ReservedPlaces;
use TaxmodStock\Core\ShortMarks;
use TaxmodStock\Core\SourceRow;
use TaxmodStock\Core\SplitRow;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\PurchasePictures;
use TaxmodStock\Core\Storno;
use TaxmodStock\Core\TransferRequest;
use TaxmodStock\Core\TransferRow;
use TaxmodStock\Core\Structure;
use TaxmodStock\Core\Table;
use TaxmodStock\Core\TestQueue;
use TaxmodStock\Core\TestResult;
use TaxmodStock\Core\TestRules;
use TaxmodStock\Core\TestSettings;
use TaxmodStock\Core\Things;
use TaxmodStock\Core\ViewSettings;

/**
 * Reads the Stock tables once per request and hands bookings to the gateway — the seam between page and core.
 */
final class StockService
{
    /** `apply_filters(TEST_STEPS_FILTER, $steps, ['lots' => …, 'things' => …])`: more test steps per lot, from the module «Entwicklung». */
    public const TEST_STEPS_FILTER = 'taxmod_stock_test_steps';

    public const OPTION = 'taxmod_stock_structure';
    /** D-1298: the prefix «Art» of Ausbuchen is posted under ({@see consumptionControls()}, {@see consumptionKindName()}). */
    public const CONSUMPTION_KIND = 'vorgang';


    public const PLANNED_PLACES = 'taxmod_stock_planned_places';

    /** D-972: the place for a purchase without material; the place per group is a group property since D-1259. */
    public const LOCATIONS = 'taxmod_stock_locations';

    /** D-1259: the group properties the stock declares — tested after the goods receipt, and the group's usual place. */
    public const TEST_PROPERTY  = 'stock_test_after_inbound';
    public const BRANCH_MOVE_FAILURES = 'taxmod_stock_branch_move_failures';
    /** D-1535 (P2): a rest of fewer pins is scrap — «Einser braucht keiner mehr». */
    private const MIN_REST_PINS = 2;
    public const PLACE_PROPERTY = 'stock_default_place';

    /** D-1266: the label a group's materials are printed on by default. */
    public const MATERIAL_LABEL_PROPERTY = 'stock_material_label';

    /** D-1266: the label a group's lots are printed on by default. */
    public const LOT_LABEL_PROPERTY = 'stock_lot_label';

    /**
     * The branches under `Model` that hold no material — sources, page templates, price records — and so are no group of
     * things (his report 2026-10-28: «LD1111V33 wird zweimal angezeigt einmal als spannungsregler und einmal als quellen
     * verzeichnis»). A list of node ids; registered for REST so it can be set without the screen.
     */
    public const NOT_MATERIAL = 'taxmod_stock_not_material';

    /**
     * D-1522, his word 2026-11-20 17:52: the setting the other way round — «Material steht in», the branches under `Model` that
     * hold material (3 of 11 live), every other branch is none. Unset, the older {@see self::NOT_MATERIAL} still holds, so
     * deleting this option undoes the switch.
     */
    public const MATERIAL_IN = 'taxmod_stock_material_in';

    /** `apply_filters(MATERIAL_ROOTS, [])`: the nodes material lies under (D-1522), for a rule's node choice (D-1546, D-1548). */
    public const MATERIAL_ROOTS = 'taxmod_material_roots';

    /** D-1303: «Lagerort Wareneingang Produktion», where finished boards come in (like D-1111). */
    public const PRODUCTION_INBOUND = 'taxmod_stock_production_inbound';

    /** D-1440: «Lagerort Wareneingang», where «Einlagern» puts a purchase without a place; from there it is moved on. */
    public const RECEIPT_INBOUND = 'taxmod_stock_receipt_inbound';

    /** D-1111: «Lagerort für Test»; which groups are tested is the group property {@see TEST_PROPERTY} (D-1259). */
    public const TESTS = 'taxmod_stock_tests';

    /** The goods receipt cockpit's start day (Y-m-d): older orders are history and stand only under «Alle». */
    public const INBOUND_SINCE = 'taxmod_stock_inbound_since';

    /** INFERRED default, until he sets his own: the month the cockpit came. */
    public const INBOUND_SINCE_DEFAULT = '2026-10-01';

    /** Days after its receipt a booked order moves to «Archiviert» (D-1008). */
    public const INBOUND_ARCHIVE_DAYS = 'taxmod_stock_inbound_archive_days';

    /** D-1320 ergänzt: days after the newest order of a finished demand until it counts as archived. */
    public const DEMAND_ARCHIVE_DAYS = 'taxmod_stock_demand_archive_days';
    /** Stefan 28.12.: how many days a price stored at a «Bezugsquelle» counts as fresh — no new question to the shop before. */
    public const PRICE_DAYS = 'taxmod_stock_price_days';
    /** Koordinator 28.12. (rule: cost price with tax): the VAT in percent put on the prices of a shop that quotes net. */
    public const VAT = 'taxmod_stock_vat';
    public const VAT_DEFAULT = 19.0;
    public const PRICE_DAYS_DEFAULT = \TaxmodStock\Core\CartOffers::DAYS;

    /** D-1375, his wish 2026-11-15: the price warning's share, in percent. */
    public const PRICE_WARN_PERCENT = 'taxmod_stock_price_warn_percent';
    /** Stefan 16.12. (Karte «Jetzt bauen»): the firms a new demand is asked at from the start. */
    public const STANDARD_SHOPS = 'taxmod_stock_standard_shops';
    /** Stefan 01.01.2027 («bei Platinen … eher die Platinenhersteller»): the firms a demand of bare boards is asked at instead. */
    public const BOARD_SHOPS = 'taxmod_stock_board_shops';
    /** N14 (2.0): the shipping of each default shop as he enters it — firm → cost, free from a goods value (Settings › Purchasing). */
    public const SHOP_SHIPPING = 'taxmod_stock_shop_shipping_rules';
    /** N5 (2.0): the days within which every place with stock is counted once (rolling stocktaking). */
    public const COUNT_CYCLE_DAYS = 'taxmod_stock_count_cycle_days';
    /** N5b: the places with stock at the last look and the places seen booked empty since (place → day), bookkeeping only. */
    public const ZERO_WATCH = 'taxmod_stock_zero_watch';
    /** Stage 1.3, Frage 3: the shipping per shop name the offer comparison weighs (`apply_filters(…, [])`, shop modules may answer). */
    public const SHOP_SHIPPING_FILTER = 'taxmod_stock_shop_shipping';
    /** Stefan 2026-11-22: whether goods may not go straight from one reserved area (a project box) into another; default no. */
    public const AREA_LOCK = 'taxmod_stock_area_lock';

    /** His word: «nach einem Monat oder so». */
    public const INBOUND_ARCHIVE_DAYS_DEFAULT = 30;

    /** Per tab whether its rows open by themselves (see {@see ViewSettings}). */
    public const VIEWS = 'taxmod_stock_views';

    /** @var array<int, Table> node id → its records, read once */
    private array $tables = [];

    private ?Structure $structure = null;

    /** @var array<string, Structure> hash of the stored option ⇒ the structure, once per request */
    private static array $structures = [];

    /** @var array<int, array{name: string, parent: int, class: string}>|null the tree under the things' root, read once */
    private ?array $tree = null;

    private ?Things $things = null;

    /** @var array{0: Ledger, 1: array<int, array{project: int, label: string, pieces: float}>}|null {@see self::projectBoxSummary()} for the book it was read from */
    private ?array $boxSummary = null;

    /** @var array<string, array{order: string, product: string, cart_head: string, cart_line: string, cart_link: string}>|null firm name (lower case) → its link templates (D-1249), read once per request */
    private ?array $linkTemplates = null;

    /** @var array<int, string>|null D-1487: the firms «Plattform» points at, id → own word; `[]` while the field is text */
    private ?array $platformFirms = null;

    private ?LocationTree $locationTree = null;

    /** @var array{0: string, 1: Ledger}|null the book with the tables it was built from; see {@see self::ledger()} */
    private ?array $ledger = null;

    /** @var array{0: Table, 1: array<int, true>, 2: Table}|null the lots table, the purchases its lots name, the lines table ({@see self::receivedPurchases()}) */
    private ?array $received = null;

    /** @var array{0: Table, 1: array<int, true>}|null the lot table read and the purchases its lots name */
    private ?array $bookedPurchases = null;

    private ?ReservedPlaces $reservedPlaces = null;
    private ?\TaxmodStock\Core\InventoryOpen $inventoryOpen = null;

    /** D-1656: the reader and writer of the quantities, asked once per request. */
    private ?QuantityParts $quantityParts = null;

    /** @var array<int, int>|null D-1656: material → its Lager view record */
    private ?array $lagerByThing = null;

    private ?PlaceFunctions $placeFunctions = null;

    private ?TestRules $testRules = null;

    /** @var array{0: Ledger, 1: Reservations}|null the reservations with the book they were read against */
    private ?array $reservations = null;

    private ?PlaceTypes $placeTypes = null;

    private \TaxmodLabel\Core\LabelCatalog|NoLabels|null $labelTemplates = null;

    /** @var list<string>|null D-1097: the position lists the model holds as compositions, read once */
    private ?array $composed = null;

    /** @var array<string, array<int, bool|int|null>> D-1259: group properties, read once per key */
    private array $groupProperties = [];

    /** @var array<int, array{name: string, parent: int, class: string, hidden: bool}>|null D-1297 */
    private ?array $consumptionKinds = null;

    private ?int $formRoot = null;

    /** @var array<int, array{name: string, parent: int, class: string, hidden: bool}>|null */
    private ?array $formTree = null;


    /**
     * D-1555: the modeller's Feldkatalog, shown on Logistik › Einstellungen › Feldkatalog.
     *
     * @return list<array{id: int, name: string, parent: int, depth: int, role: string, uses: int}>
     */
    public function fieldCatalogue(): array
    {
        return $this->modelCatalogue();
    }

    public function structure(): Structure
    {
        // Once per service: it was parsed from the option and the bundled file on every call, dozens of times a page (D-1195).
        if ($this->structure !== null) {
            return $this->structure;
        }

        // And once per request for every service (review 2026-11-17, V3): a page builds several, each read and decoded the bundled
        // file. Keyed by the stored option, so a setting saved in this request gives its own.
        $raw    = get_option(self::OPTION, []);
        $raw    = is_array($raw) ? $raw : [];
        $shared = self::sharedRoles();
        $key    = md5(serialize([$raw, $shared]));

        if (! isset(self::$structures[$key])) {
            $file    = dirname(__DIR__, 2) . '/structure-live.json';
            $bundled = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;

            // D-1394: a role set only in the modeller's one table (a data job writes there, e.g. «Platzfunktion», D-1544)
            // is read too, by the same rule as the bundled file — only where every shared id is the same.
            $completed = Structure::completed(Structure::completed($raw, $shared), is_array($bundled) ? $bundled : []);
            self::shareRoles($completed);

            self::$structures[$key] = Structure::fromArray($completed);
        }

        return $this->structure = self::$structures[$key];
    }

    /**
     * D-1394: the modeller's one role table; empty with a modeller that has none.
     *
     * @return array<string, array<string, int>>
     */
    private static function sharedRoles(): array
    {
        return method_exists(\Taxmod\WordPress\ModelDoor::class, 'roles') ? \Taxmod\WordPress\ModelDoor::roles()->toArray() : [];
    }

    /** The option that remembers for which release this site's roles went into the modeller's role table. */
    private const ROLES_SHARED = 'taxmod_stock_roles_shared';

    /**
     * D-1394: hand this site's structure to the modeller's one role table, once per release; the modeller keeps what it has
     * and never overwrites. Step one of the move — the module still reads its own structure until it reads the roles.
     *
     * @param array<string, mixed> $structure
     */
    private static function shareRoles(array $structure): void
    {
        if (get_option(self::ROLES_SHARED) === TAXMOD_STOCK_VERSION) {
            return;
        }

        $conflicts = \Taxmod\WordPress\ModelDoor::adoptRoles($structure);

        if ($conflicts !== []) {
            error_log('Taxmod Stock: roles set differently in the modeller: ' . wp_json_encode($conflicts));
        }

        update_option(self::ROLES_SHARED, TAXMOD_STOCK_VERSION, true);
    }

    /**
     * The same service, reading only what belongs to one thing (D-1195): its purchases, lots, lot lines and their transactions,
     * its Lager record, the orders and amounts of those purchases, and its own record — instead of every record of those
     * nodes. For the material view; a modeller without the narrow read gets the service unchanged.
     */
    public function scopedTo(int $thing): self
    {
        return $this->scopedToThings([$thing]);
    }

    /**
     * {@see scopedTo()} for several things in the same few reads — a resend's goods (D-1168) name the materials of one sale.
     *
     * @param list<int> $things
     */
    public function scopedToThings(array $things): self
    {
        $s       = $this->structure();
        $refs    = fn (array $records, string $field): ?array => $s->hasField($field) ? $this->modelReferrers($records, $s->field($field)) : [];
        $lots    = $refs($things, 'lot_thing');
        $bought  = $refs($things, 'purchase_model');
        $lager   = $refs($things, 'lager_thing');

        if ($lots === null || $bought === null || $lager === null) {
            return $this;
        }

        $lines   = $refs($lots, 'line_lot') ?? [];
        $deals   = $refs($lines, 'transaction_lines') ?? [];
        $orders  = $refs($bought, 'order_lines') ?? [];
        $scoped  = new self();
        $read    = fn (array $ids): Table => $ids === [] ? new Table([]) : ($this->modelRecords($ids) ?? new Table([]));
        $nodes   = $this->modelNodesOf($things);

        $scoped->structure = $s;
        $scoped->tables    = [
            $s->node('purchase')    => $purchases = $read($bought),
            $s->node('lot')         => $lotTable = $read($lots),
            $s->node('line')        => $read($lines),
            $s->node('transaction') => $read($deals),
            $s->node('lager')       => $read($lager),
            $s->node('order')       => $read($orders),
        ] + $this->tables;

        // The amounts its purchases and lots name, read by id.
        $money = [];

        foreach (['purchase_unit_price', 'purchase_landed_price', 'purchase_total_price'] as $field) {
            if ($s->hasField($field)) {
                foreach ($purchases->ids() as $id) {
                    $money[] = (int) $purchases->first($id, $s->field($field));
                }
            }
        }

        if ($s->hasField('lot_value')) {
            foreach ($lotTable->ids() as $id) {
                $money[] = (int) $lotTable->first($id, $s->field('lot_value'));
            }
        }

        if ($s->hasNode('money')) {
            $scoped->tables[$s->node('money')] = $read(array_values(array_unique(array_filter($money))));
        }

        $byNode = [];

        foreach ($things as $thing) {
            if (isset($nodes[$thing]) && ! isset($scoped->tables[$nodes[$thing]])) {
                $byNode[$nodes[$thing]][] = $thing;
            }
        }

        // One read for all things of the scope; a node read per node they live in would be one per material (CD-7).
        $own = $read(array_merge(...array_values($byNode ?: [[]])));

        foreach ($byNode as $node => $members) {
            $members = array_values(array_filter($members, $own->has(...)));
            $scoped->tables[$node] = new Table($members === [] ? [] : array_combine($members, array_map($own->valuesOf(...), $members)));
        }

        return $scoped;
    }

    /**
     * The same service, reading only the book of `$from` to `$to` (both included) — Live-Check 53: the cockpit's period view read
     * the whole book (214 MB) to show one day. The Vorgänge and orders dated in the window, their lines and the lines that
     * cancel them later (a Storno outside the window still hides its pair), their lots, and the Lager records of their
     * materials. A modeller without the dated read gets the service unchanged.
     */
    public function scopedToPeriod(string $from, string $to): self
    {
        $s     = $this->structure();
        $deals = $this->modelRecordsDated($s->node('transaction'), $s->field('transaction_date'), $from, $to);

        if ($deals === null) {
            return $this;
        }

        $read     = fn (array $ids): Table => $ids === [] ? new Table([]) : ($this->modelRecords($ids) ?? new Table([]));
        $refs     = fn (array $records, string $field): array => $records !== [] && $s->hasField($field) ? ($this->modelReferrers($records, $s->field($field)) ?? []) : [];
        $dealRows = $read($deals);
        $own      = [];

        foreach ($dealRows->ids() as $deal) {
            foreach ($dealRows->all($deal, $s->field('transaction_lines')) as $line) {
                $own[] = (int) $line;
            }
        }

        $own      = array_values(array_unique(array_filter($own)));
        $lineRows = $read(array_values(array_unique([...$own, ...$refs($own, 'line_reverses')])));
        $lots     = [];

        foreach ($lineRows->ids() as $line) {
            $lots[] = (int) $lineRows->first($line, $s->field('line_lot'));
        }

        $lotRows = $read(array_values(array_unique(array_filter($lots))));
        $things  = [];

        foreach ($lotRows->ids() as $lot) {
            $things[] = (int) $lotRows->first($lot, $s->field('lot_thing'));
        }

        $orders = $s->hasField('order_date') ? ($this->modelRecordsDated($s->node('order'), $s->field('order_date'), $from, $to) ?? []) : [];
        $scoped = new self();

        $scoped->structure = $s;
        $scoped->tables    = [
            $s->node('transaction') => $dealRows,
            $s->node('line')        => $lineRows,
            $s->node('lot')         => $lotRows,
            $s->node('order')       => $read($orders),
            $s->node('lager')       => $read($refs(array_values(array_unique(array_filter($things))), 'lager_thing')),
        ] + $this->tables;

        return $scoped;
    }

    /**
     * The structure, told which position lists the model holds as compositions (D-1097) — read from the fields of their
     * nodes, once per request, so the module writes positions right before and after the switch. Anything that writes
     * positions builds on this one.
     *
     * ⚠️ *A model that cannot be read (the modeller inactive, ids of another site) counts as aggregation: that is how every
     * list stood before D-1097, and the write itself then says what is wrong.*
     */
    public function structureWithKinds(): Structure
    {
        $s = $this->structure();

        if ($this->composed === null) {
            $this->composed = [];

            foreach (Structure::positionLists() as $key => $head) {
                try {
                    if (($this->modelFields($s->node($head))[$s->field($key)]['kind'] ?? '') === 'composition') {
                        $this->composed[] = $key;
                    }
                } catch (StockError) {
                    continue;
                }
            }
        }

        return $s->withComposed($this->composed)->withConsumptionTree(array_keys($this->consumptionKindTree()));
    }

    /**
     * D-1297: the kinds below «Verbrauch» (Betriebsbedarf, Verlust/Schwund …) as the model holds them, read once per request;
     * none where «Verbrauch» has no kinds below it.
     *
     * @return array<int, array{name: string, parent: int, class: string, hidden: bool}>
     */
    public function consumptionKindTree(): array
    {
        if ($this->consumptionKinds !== null) {
            return $this->consumptionKinds;
        }
        $s = $this->structure();
        try {
            $tree = $s->hasValue('kind_consumption') ? $this->modelTree($s->value('kind_consumption')) : [];
        } catch (StockError) {
            $tree = [];
        }
        unset($tree[$s->hasValue('kind_consumption') ? $s->value('kind_consumption') : 0]);

        return $this->consumptionKinds = $tree;
    }

    /**
     * D-1297: the kinds a consumption may be booked as — the leaves below «Verbrauch»; none while it has no kinds below.
     *
     * @return list<int>
     */
    public function consumptionLeaves(): array
    {
        $tree    = $this->consumptionKindTree();
        $parents = array_flip(array_map(static fn (array $node): int => $node['parent'], $tree));

        return array_values(array_filter(array_keys($tree), static fn (int $id): bool => ! isset($parents[$id])));
    }

    /**
     * D-1480: the stock's say in a record merge, added to what other modules answered before.
     *
     * @param array{veto?: string, trash?: list<int>} $answer
     * @return array{veto?: string, trash?: list<int>}
     */
    public function mergeAnswer(array $answer, int $from, int $into): array
    {
        if (($answer['veto'] ?? '') !== '') {
            return $answer;
        }

        $mine = (new \TaxmodStock\Core\LagerMerge($this->structure()))->answer($from, $into, $this->table('lager'));

        return isset($mine['veto']) ? $mine : ['trash' => [...($answer['trash'] ?? []), ...($mine['trash'] ?? [])]];
    }

    /**
     * D-1701: the reason an undo removing these records is refused, or null when none of them is a booking.
     *
     * @param list<int> $removed
     */
    public function undoVeto(array $removed): ?string
    {
        if ($removed === []) {
            return null;
        }

        try {
            $refusal = (new \TaxmodStock\Core\BookingUndo($this->structure(), $this->table('transaction'), $this->table('line')))->refusal($removed);
        } catch (\TaxmodStock\Core\StockError $error) {
            // A Lager not set up yet has no bookings to protect; the modeller's own reference guard still holds.
            if ($error->reason === 'not_configured') {
                return null;
            }

            throw $error;
        }

        return $refusal === null ? null : Admin\Messages::of($refusal);
    }

    public function table(string $node): Table
    {
        return $this->tableOf($this->structure()->node($node));
    }

    public function tableOf(int $node): Table
    {
        return $this->tables[$node] ??= $this->modelTable($node);
    }

    /** D-995: the things the stock knows, named by their own label — one read per node they live in (CD-7). */
    /** A thing's Lager record (the oldest) — without reading the book and every name, as {@see self::things()} does. */
    public function lagerRecordOf(int $thing): ?int
    {
        if ($this->things !== null) {
            return $this->things->lagerOf($thing);
        }

        $this->lagerByThing ??= Things::lagerRecords($this->structure(), $this->table('lager'));

        return $this->lagerByThing[$thing] ?? null;
    }

    public function things(): Things
    {
        if ($this->things !== null) {
            return $this->things;
        }

        $s     = $this->structure();
        $lager = $this->table('lager');
        $known = Things::known($s, $lager, $this->table('lot'));
        $nodes = $this->modelNodesOf($known);

        return $this->things = new Things($s, $lager, $this->recordLabels($known, $nodes), $nodes);
    }

    /**
     * Load time 22.12. (Slot 4: {@see self::things()} named ~2700 materials on every list page, 80–122 ms): just the name fields,
     * as the modeller shows them (a naming rule's name computed), kept by it between requests from modeller 0.2.444 on.
     * `taxmod_stock_kept_names` = 0 reads every value as before.
     *
     * @param list<int> $records
     * @param list<int> $fields
     */
    private function labelTable(array $records, array $fields): Table
    {
        if (get_option(self::KEPT_NAMES, '1') === '0' || version_compare((string) \Taxmod\WordPress\Plugin::VERSION, \TaxmodStock\WordPress\Plugin::KEPT_NAMES_MODELLER, '<')) {
            return $this->modelRecords($records) ?? new Table([]);
        }

        return new Table(array_map(static fn (array $values): array => array_map(static fn (string $v): array => [$v], $values), ModelDoor::shared()->firstValuesOf($records, $fields)));
    }

    /** Switch of {@see self::labelTable()}: `0` reads every value of the named records, as before 22.12. */
    public const KEPT_NAMES = 'taxmod_stock_kept_names';

    /**
     * The labels of records anywhere in the model, grouped by node so that each node is read once. A record whose «Bezeichnung» is
     * empty is named by the start of its «Beschreibung» — his report 2026-11-09 «bestand ohne material ?»: imported resistors
     * had only a description, and the list showed «—».
     *
     * @param list<int>            $records
     * @param array<int, int>|null $nodes record → node, when already known
     * @return array<int, string>
     */
    public function recordLabels(array $records, ?array $nodes = null): array
    {
        $s      = $this->structure();
        $field  = $s->field('label');
        $about  = $s->hasField('description') ? $s->field('description') : 0;
        $byNode = [];
        $out    = [];
        $name   = static function (Table $table, int $id) use ($field, $about): string {
            $label = trim((string) $table->first($id, $field));
            $text  = $label === '' && $about > 0 ? trim((string) $table->first($id, $about)) : '';

            return $label !== '' || $text === '' ? $label : (mb_strlen($text) > 60 ? rtrim(mb_substr($text, 0, 59)) . '…' : $text);
        };

        $nodes ??= $this->modelNodesOf($records);

        foreach ($nodes as $record => $node) {
            $byNode[$node][] = $record;
        }

        // Nodes already read answer from memory; the rest in one read of just these records, not of their whole nodes (D-1195).
        $rest = [];

        foreach ($byNode as $node => $ids) {
            if (! isset($this->tables[$node])) {
                array_push($rest, ...$ids);

                continue;
            }

            // A material's scoped view holds only that material's row in its node; the others are read like the rest (D-1381).
            foreach ($ids as $id) {
                if ($this->tables[$node]->has($id)) {
                    $out[$id] = $name($this->tables[$node], $id);
                } else {
                    $rest[] = $id;
                }
            }
        }

        if ($rest !== []) {
            $table = $this->labelTable(array_values(array_unique($rest)), array_values(array_filter([$field, $about])));

            foreach ($rest as $id) {
                $out[$id] = $name($table, $id);
            }
        }

        return $this->ownNames($out, $nodes);
    }

    /**
     * Records with neither «Bezeichnung» nor «Beschreibung» are named by their first filled text field, as the modeller's search
     * shows them — a «Projektart» keeps its name in a field «Name» of its own, and the edit form showed «#145004» (A12, 28.12.).
     * The fields come from the node read the page already holds, the values from the same kept first values as the names.
     *
     * @param array<int, string> $labels record → label
     * @param array<int, int>    $nodes  record → node
     * @return array<int, string>
     */
    private function ownNames(array $labels, array $nodes): array
    {
        $byNode = [];

        foreach ($labels as $id => $label) {
            if ($label === '' && isset($nodes[$id])) {
                $byNode[$nodes[$id]][] = $id;
            }
        }

        $door = ModelDoor::shared();

        foreach ($byNode as $node => $ids) {
            $texts = array_keys(array_filter($door->fields($node), static fn (array $f): bool => $f['type'] === 'text' && ! $f['records'] && $f['kind'] !== 'setting'));
            $table = $texts === [] ? null : $this->labelTable($ids, $texts);

            foreach ($table === null ? [] : $ids as $id) {
                foreach ($texts as $relation) {
                    $word = trim((string) $table->first($id, $relation));

                    if ($word !== '') {
                        $labels[$id] = mb_strlen($word) > 60 ? rtrim(mb_substr($word, 0, 59)) . '…' : $word;

                        break;
                    }
                }
            }
        }

        return $labels;
    }

    /**
     * The one place that knows a record's picture (D-1204): the first of the ordered list «Bilder» (D-1205); the old field
     * «Titelbild» while it is still filled. One read for all records asked.
     *
     * @param list<int> $records
     * @return array<int, int> record → attachment id, 0 where there is none
     */
    public function titleImages(array $records): array
    {
        $s      = $this->structure();
        $title  = $s->hasField('title_image') ? $s->field('title_image') : 0;
        $images = $s->hasField('images') ? $s->field('images') : 0;

        if ($records === [] || ($title === 0 && $images === 0)) {
            return array_fill_keys($records, 0);
        }

        $table = $this->modelRecords(array_values(array_unique($records))) ?? new Table([]);
        $out   = [];

        foreach ($records as $id) {
            $out[$id] = TitlePicture::of($title === 0 ? null : $table->first($id, $title), $images === 0 ? [] : $table->all($id, $images));
        }

        return $out;
    }

    /**
     * Stefan 28.12. (D-1854): each firm's logo — the first picture of its own «Bilder» (role `contact_images`), in one read; 0 for a
     * firm without one, all 0 without the role.
     *
     * @param list<int> $firms
     * @return array<int, int> firm → media id
     */
    public function firmLogos(array $firms): array
    {
        $s = $this->structure();

        if ($firms === [] || ! $s->hasField('contact_images')) {
            return array_fill_keys($firms, 0);
        }

        $field = $s->field('contact_images');
        $table = $this->modelRecords(array_values(array_unique($firms))) ?? new Table([]);
        $out   = [];

        foreach ($firms as $id) {
            $out[$id] = TitlePicture::of(null, $table->all($id, $field));
        }

        return $out;
    }

    /**
     * D-1264: the picture fields of some records, in one read.
     *
     * @param list<int> $records
     * @return array<int, array{title: string|null, pictures: list<string>}>
     */
    public function picturesOf(array $records): array
    {
        $s      = $this->structure();
        $title  = $s->hasField('title_image') ? $s->field('title_image') : 0;
        $images = $s->hasField('images') ? $s->field('images') : 0;
        $table  = $records === [] ? new Table([]) : ($this->modelRecords(array_values(array_unique($records))) ?? new Table([]));
        $out    = [];

        foreach ($records as $id) {
            $out[$id] = [
                'title'    => $title === 0 ? null : $table->first($id, $title),
                'pictures' => $images === 0 ? [] : array_map('strval', $table->all($id, $images)),
            ];
        }

        return $out;
    }

    /**
     * D-1264: the changes that give each chosen material without a picture its purchase's title picture.
     *
     * @param array<int, string> $chosen purchase → thing id or ref
     * @return list<array<string, mixed>>
     */
    private function firstPictures(array $chosen): array
    {
        $known = array_values(array_map('intval', array_filter($chosen, 'ctype_digit')));

        return $chosen === [] ? [] : (new PurchasePictures($this->structure()))->firstPictures($chosen, $this->picturesOf(array_keys($chosen)), $this->picturesOf($known));
    }

    /**
     * D-1317: a material without a picture takes the picture of its newest purchase that has one — the same media
     * reference into its own picture field, no file copied; once done it is the material's picture. Runs on an order's
     * event only (never on a timer: a picture he took off must not come back). Two reads (CD-7).
     *
     * @param list<int>|null $only these purchases; null: all (the one-time fill, as an apply list)
     * @return list<array<string, mixed>> the changes
     */
    public function purchasePictureChanges(?array $only = null): array
    {
        $s = $this->structure();

        if (! $s->hasField('images') || ! $s->hasField('purchase_model')) {
            return [];
        }

        $purchases = $this->table('purchase');
        $ids       = $only ?? $purchases->ids();
        rsort($ids);
        $chosen    = [];

        foreach ($ids as $purchase) {
            $thing = (int) $purchases->first($purchase, $s->field('purchase_model'));

            if ($thing > 0) {
                $chosen[$purchase] = (string) $thing;
            }
        }

        $things  = array_values(array_unique(array_map('intval', $chosen)));
        $known   = $this->picturesOf($things);
        $without = array_filter($known, static fn (array $p): bool => PurchasePictures::titleOf($p) === 0);
        $chosen  = array_filter($chosen, static fn (string $thing): bool => isset($without[(int) $thing]));

        // Newest purchase first: the first one with a picture gives it (PurchasePictures::firstPictures fills each once).
        return $chosen === [] ? [] : (new PurchasePictures($s))->firstPictures($chosen, $this->picturesOf(array_keys($chosen)), $known);
    }

    /** D-1264, «Bild übernehmen»: the purchase's picture behind its material's pictures, in one act; nothing when it is there. */
    public function takePurchasePicture(int $purchase): array
    {
        $s     = $this->structure();
        $thing = (int) $this->table('purchase')->first($purchase, $s->field('purchase_model'));

        if ($thing <= 0) {
            throw StockError::purchaseWithoutThing($purchase);
        }

        $pictures = $this->picturesOf([$purchase, $thing]);
        $changes  = (new PurchasePictures($s))->append($thing, $pictures[$purchase], $pictures[$thing]);

        return $changes === [] ? ['applied' => []] : $this->modelWrite($changes);
    }

    /** @return array<int, int> record → the node it lives in */
    /**
     * Abhakliste 37/N20 (2.0, provisional): the fields every one of these materials has, to set at once — a composed field
     * (the name rule writes it, F37) is left out. One field read per group.
     *
     * @param list<int> $things
     * @return array<int, string> relation id → field name
     */
    public function massFields(array $things): array
    {
        $things = array_values(array_unique(array_filter($things)));
        $this->checkThings($things);
        $common = null;

        foreach (array_unique(array_values($this->nodesOf($things))) as $node) {
            $names = [];

            foreach ($this->modelFields((int) $node) as $relation => $field) {
                if (empty($field['composed'])) {
                    $names[(int) $relation] = (string) $field['name'];
                }
            }

            $common = $common === null ? $names : array_intersect_key($common, $names);
        }

        $common ??= [];
        asort($common);

        return $common;
    }

    /**
     * The control of one of {@see massFields()} — drawn by the modeller at the first material's group, so a choice, a quantity or a
     * record chooser is the one the material view has.
     *
     * @param list<int> $things
     */
    public function massControl(array $things, int $relation, string $prefix, string $formId): string
    {
        $node = (int) (array_values($this->nodesOf([(int) ($things[0] ?? 0)]))[0] ?? 0);

        return $node > 0 ? ($this->modelControls($node, [$relation], $prefix, $formId)[$relation] ?? '') : '';
    }

    /**
     * Abhakliste 37/N20: one field set to the same value in every ticked material, one act (undo in «Änderungen»); empty clears it.
     *
     * @param list<int>                $things
     * @param array<int|string, mixed> $submitted `$_POST[$prefix]`; `mixed`: as posted
     * @return array<string, mixed> the modeller's answer
     */
    public function massSet(array $things, int $relation, array $submitted): array
    {
        $things = array_values(array_unique(array_filter($things)));

        if ($things === [] || ! isset($this->massFields($things)[$relation])) {
            throw StockError::nothingToBook();
        }

        $node  = (int) (array_values($this->nodesOf([$things[0]]))[0] ?? 0);
        $value = $this->modelTyped($node, $submitted)[$relation] ?? '';

        return $this->modelWrite(array_map(static fn (int $thing): array => ['op' => 'set_values', 'record' => (string) $thing, 'values' => [(string) $relation => $value]], $things));
    }

    public function nodesOf(array $records): array
    {
        return $this->modelNodesOf($records);
    }

    /**
     * D-1062, D-1069: the new material a purchase gets in `$node`, named like the purchase — a placeholder he fills in the
     * material view («das material nicht nur als dummy anlegen und dann einfach über die material sicht füllen»).
     */
    /** @param array<int, string> $values D-1255: further fields asked in the dialog, relation id → raw value */
    public function newThingFor(int $purchase, int $node, int $order = 0, ?int $place = null, array $values = [], string $name = ''): NewThing
    {
        // Earth-e2e 20.12.: the name typed in the receipt's «Neues Material»; empty, the order item's name as before.
        $name  = trim($name) !== '' ? $name : (string) ($this->table('purchase')->first($purchase, $this->structure()->field('label')) ?? '#' . $purchase);
        $thing = new NewThing($node, $name, $this->lagerFromPurchase($purchase, $order, $place), $values);
        $this->checkGroups([$thing]);

        return $thing;
    }

    /**
     * D-1071, his wish «wäre irgendwie nett wenn die felder die gefüllt werden können schon gefüllt wären»: the Lager view of a
     * new material, as far as the purchase knows it — the place chosen in its row, and the shop as a source with its number.
     */
    private function lagerFromPurchase(int $purchase, int $order, ?int $place): ?LagerInput
    {
        [$firm, $number] = $this->sourceKeyOf($purchase, $order);
        $sources         = $firm === null && $number === '' ? null : [new SourceRow(null, $firm, $number)];

        return $place === null && $sources === null ? null : new LagerInput(false, null, $place, null, $sources);
    }

    /** @var array<int, string>|null firm id → name, read once a request */
    private ?array $firmNames = null;

    /**
     * D-1071: the firm and number a purchase names as a source — the order's shop and the purchase's article number. D-1646: the
     * same pairing finds the source a purchase follows at the goods receipt.
     *
     * @return array{0: int|null, 1: string}
     */
    private function sourceKeyOf(int $purchase, int $order): array
    {
        $s        = $this->structure();
        $orders   = $this->table('order');
        $value    = static fn (string $key): string => $order > 0 && $s->hasField($key) ? trim((string) $orders->first($order, $s->field($key))) : '';
        $merchant = $value('order_merchant');
        $firm     = null;
        $shops    = [mb_strtolower($this->platformWord($value('order_platform'))), mb_strtolower($merchant)];

        // The firm is found by its name only: the order carries the shop as text.
        foreach ($this->firmNames ??= array_replace([], ...array_values($this->firms())) as $id => $name) {
            foreach ($shops as $shop) {
                if ($shop !== '' && mb_strtolower(trim($name)) === $shop) {
                    $firm ??= $id;
                }
            }
        }

        $number = $s->hasField('purchase_number') ? trim((string) $this->table('purchase')->first($purchase, $s->field('purchase_number'))) : '';

        // His convention for a shop without article numbers (2026-10-30): «Bestellung <nr> (Verkäufer)».
        if ($number === '' && ($nr = $value('order_number')) !== '') {
            $number = 'Bestellung ' . $nr . ($merchant !== '' && $firm !== null && mb_strtolower($merchant) !== mb_strtolower($this->firmName($firm)) ? ' (' . $merchant . ')' : '');
        }

        return [$firm, $number];
    }

    /**
     * D-1646: the source a purchase follows at the goods receipt, on the material it goes in as; a new material (null) has none yet.
     * The tables are read once a request, so a call per row reads nothing again (CD-7).
     */
    public function sourcePack(int $purchase, int $order, ?int $thing): SourcePack
    {
        if (! $this->structure()->hasField('source_content')) {
            return SourcePack::none();
        }

        // Schlusslauf 1.0 (3a): a receipt save wrote this purchase in pieces and marked it — no pack converts it again.
        if ($this->structure()->hasField('description')
            && SourcePack::markedInPieces((string) ($this->table('purchase')->first($purchase, $this->structure()->field('description')) ?? ''))) {
            return SourcePack::inPieces();
        }

        [$firm, $number] = $this->sourceKeyOf($purchase, $order);

        // Stefan 22.12. (replaces the tick of review 10.12., H1): the purchase's words count, unless they show it holds pieces already.
        $text   = $this->purchaseText($purchase);
        $bought = (float) ($this->table('purchase')->first($purchase, $this->structure()->field('purchase_quantity')) ?? 0);

        if ($thing === null || $thing <= 0) {
            return SourcePack::find([], $firm, $number)->orFromText($text, 1, $bought);
        }

        $unit = ($this->boughtUnits([$thing])[$thing] ?? null)?->content ?? 1;

        return SourcePack::find($this->sourcesOf($this->lagerRecordOf($thing)), $firm, $number)->inWholes($unit)->orFromText($text, $unit, $bought);
    }

    /**
     * Stefan 11.12. (E8): the pack the goods receipt converts a purchase by — none for a position from a demand, which is typed
     * in pieces. The consistency check still reads {@see self::sourcePack()}: older receipts counted such positions in packs.
     */
    public function receiptPack(int $purchase, int $order, ?int $thing): SourcePack
    {
        $s = $this->structure();

        if ($s->hasField('purchase_demand') && (int) ($this->table('purchase')->first($purchase, $s->field('purchase_demand')) ?? 0) > 0) {
            return SourcePack::fromDemand();
        }

        if (isset($this->typedOverPack[$purchase])) {
            return SourcePack::typedPieces();
        }

        return $this->sourcePack($purchase, $order, $thing);
    }

    /** @var array<int, true> purchases whose row was typed with pieces other than the ones it showed: no pack this request */
    private array $typedOverPack = [];

    /** @var array<int, true> purchases a save writes in pieces that are no whole packs: their «Beschreibung» gets the mark */
    private array $savedInPieces = [];

    /**
     * Stefan 22.12. («schöner wäre, wenn die richtige Menge da erscheinen würde», the tick of review 10.12. H1 goes): the receipt
     * row shows pieces ({@see SourcePack::drawn()}); this reads the typed numbers back as the purchase counts them. A row left as
     * drawn is no correction — the receipt converts it by its pack and marks the lot (D-1646, D-1611). Any other number is pieces:
     * booked, it replaces the pack; saved without booking (also the row's own save as it is typed), it is written as packs where it
     * is whole packs, and as pieces with the purchase marked where not, so the next drawing shows them as they are.
     *
     * @param array<int, string> $typed   purchase → the quantity typed in its row
     * @param array<int, int>    $things  purchase → the material chosen in its row; missing or 0 for none
     * @return array<int, string> purchase → the quantity as the booking or the save reads it
     */
    public function typedPieces(array $typed, array $things, bool $booking): array
    {
        $s         = $this->structure();
        $purchases = $this->table('purchase');
        $orderOf   = [];

        foreach ($this->table('order')->ids() as $order) {
            foreach ($this->table('order')->all($order, $s->field('order_lines')) as $line) {
                $orderOf[(int) $line] = $order;
            }
        }

        foreach ($typed as $purchase => $text) {
            $thing  = (int) ($things[$purchase] ?? 0) ?: (int) ($purchases->first($purchase, $s->field('purchase_model')) ?? 0);
            $pack   = $this->receiptPack($purchase, $orderOf[$purchase] ?? 0, $thing > 0 ? $thing : null);
            $bought = (float) ($purchases->first($purchase, $s->field('purchase_quantity')) ?? 0);
            $number = DecimalText::typed(trim($text));

            if (! $pack->converts() || $number === null) {
                continue;
            }

            if ($pack->isDrawn($text, $bought)) {
                unset($typed[$purchase]);
                continue;
            }

            if ($booking) {
                $this->typedOverPack[$purchase] = true;
                continue;
            }

            // Schlusslauf 1.0 (3a, «4» at «1 × 3 Stück» jumped back to 3 and went in as 3): pieces that are no whole packs are
            // written as pieces and the purchase is marked so ({@see SourcePack::PIECES_MARK}) — the row shows them after the
            // save and «Einlagern» books exactly them.
            $packs = (float) $number / $pack->factor;
            if (abs($packs - round($packs)) > 0.0000001 || round($packs) < 1) {
                $this->savedInPieces[$purchase] = true;
                continue;
            }

            $typed[$purchase] = (string) (int) round($packs);
        }

        return $typed;
    }

    /** Stefan 10.12.: the words a purchase was bought under — its name and description — where a pack content may stand. */
    public function purchaseText(int $purchase): string
    {
        $s     = $this->structure();
        $table = $this->table('purchase');

        return implode(' ', array_map(static fn (string $key): string => $s->hasField($key) ? (string) ($table->first($purchase, $s->field($key)) ?? '') : '', ['label', 'description']));
    }

    private function firmName(int $firm): string
    {
        return $firm > 0 ? (string) (array_replace([], ...array_values($this->firms() ?: [[]]))[$firm] ?? '') : '';
    }

    /**
     * D-1073, his word 2026-11-01: «wo es abgelegt ist im tax baum das müsste ich ja auch ändern können daraufhin müssen sich die
     * felder ändern» — the material goes into another group in one step; the group's further fields come empty. A move that
     * would drop values is refused and names them (his doubt the same day: «das verschieben ist problematisch … wegen der daten»).
     *
     * @return array<string, mixed> the modeller's answer
     */
    public function moveThing(int $thing, int $group): array
    {
        $this->checkThings([$thing]);

        if (! isset($this->tree()[$group])) {
            throw StockError::notAGroup($group);
        }

        try {
            return $this->modelWrite([['op' => 'move_record', 'record' => $thing, 'node' => $group, 'anywhere' => true]]);
        } catch (StockError $e) {
            if ($e->reason === 'model_refused' && preg_match('/would drop values of: (.+?)\.?$/', $e->detail, $m) === 1) {
                throw StockError::wouldDrop($m[1]);
            }

            throw $e;
        }
    }

    /** @var array<int, int>|null variant → parent among the things, read once a request */
    private ?array $variantParents = null;

    /** D-1479: whether the modeller knows variants — the lists sum a parent's stock, the bulk choice offers «Als Varianten zusammenfassen». */
    public function knowsVariants(): bool
    {
        return $this->modelKnowsVariants();
    }

    /**
     * D-1479: which of the things the stock knows are variants, and of which parent; one read for all.
     *
     * @return array<int, int> variant → parent
     */
    public function variantParents(): array
    {
        return $this->variantParents ??= array_intersect_key($this->modelVariantParents($this->things()->nodes()), $this->things()->all());
    }

    /**
     * D-1479: a material with variants is not received — only a variant is stored; the refusal names the variants to choose
     * from. One read for the nodes, one for their variant links (CD-7).
     *
     * @param list<int> $things
     */
    private function refuseParents(array $things): void
    {
        if ($things === [] || ! $this->knowsVariants()) {
            return;
        }

        $links    = $this->modelVariantParents(array_values(array_unique($this->modelNodesOf($things))));
        $variants = [];

        foreach ($links as $variant => $parent) {
            $variants[$parent][] = $variant;
        }

        foreach ($things as $thing) {
            if (isset($variants[$thing])) {
                $names = $this->recordLabels($variants[$thing]);

                throw StockError::chooseVariant($thing, implode(', ', array_map(static fn (int $id): string => '#' . $id . ' ' . ($names[$id] ?? ''), $variants[$thing])));
            }
        }
    }

    /**
     * D-1478: the ticked materials become the variants of a new parent in one act; the modeller refuses, naming field and
     * materials, where they differ outside «Je Variante».
     *
     * @param list<int> $things
     * @return array<string, mixed> the modeller's answer
     */
    public function makeVariants(array $things): array
    {
        if (count($things) < 2) {
            throw StockError::variantsNeedTwo();
        }

        $this->checkThings($things);

        // D-1765: one ticked material already in a group — the others join it, no new parent.
        $parentOf = $this->knowsJoinVariants() ? $this->modelVariantParents(array_values(array_unique($this->modelNodesOf($things)))) : [];
        $groups   = [];

        foreach ($things as $thing) {
            $parent = $parentOf[$thing] ?? (in_array($thing, $parentOf, true) ? $thing : 0);

            if ($parent > 0) {
                $groups[$parent] = $thing;
            }
        }

        if (count($groups) > 1) {
            throw StockError::variantsTwoGroups();
        }

        if ($groups !== []) {
            return $this->joinVariants((int) reset($groups), $things);
        }

        return $this->modelWrite([['op' => 'make_variants', 'records' => $things]]);
    }

    /** The group property (D-1259) of the modeller that turns a node's presets live (D-1794). */
    public const LIVE_PRESETS = 'live_presets';

    /**
     * D-1794, Stefan 19.12. «bau die Einstellung auch im Lager»: the group's preset record (D-654), for the modeller's record
     * editor on the group page; 0 when the group has none. With `$create` an empty one is made first.
     */
    public function presetRecord(int $group, bool $create = false): int
    {
        return $this->knowsGroupPresets() ? ModelDoor::shared()->presetRecordOf($group, $create) : 0;
    }

    /** D-1794: whether the modeller opens a group's preset record (D-1422: by its version). */
    public function knowsGroupPresets(): bool
    {
        return version_compare((string) \Taxmod\WordPress\Plugin::VERSION, \TaxmodStock\WordPress\Plugin::PRESET_MODELLER, '>=');
    }

    /** D-1794: whether the modeller reads a node's presets live — then variant groups are nodes of the tree. */
    public function knowsLiveGroups(): bool
    {
        // D-1422: gated by the modeller's version, not by its methods.
        return version_compare((string) \Taxmod\WordPress\Plugin::VERSION, \TaxmodStock\WordPress\Plugin::MIN_MODELLER, '>=');
    }

    /**
     * D-1794: which of these nodes are variant groups — their own «Vorbelegung lebend» is on (an inherited one is not a group).
     *
     * @param list<int> $nodes
     * @return array<int, true> node id → true
     */
    public function liveGroups(array $nodes): array
    {
        $nodes = array_values(array_unique(array_filter(array_map('intval', $nodes))));

        if ($nodes === [] || ! $this->knowsLiveGroups()) {
            return [];
        }

        return array_fill_keys(array_keys(array_filter(ModelDoor::shared()->ownPropertiesOf($nodes, self::LIVE_PRESETS), static fn ($on): bool => $on === true)), true);
    }

    /** D-1794: the variant group this material stands in, 0 if none. */
    public function liveGroupOf(int $thing): int
    {
        $node = (int) ($this->modelNodesOf([$thing])[$thing] ?? 0);

        return isset($this->liveGroups([$node])[$node]) ? $node : 0;
    }

    /**
     * D-1794 «Zu Variantengruppe zusammenfassen»: a new node named `$name` in the node the materials share, with «Vorbelegung
     * lebend» on; what every material holds alike becomes the group's preset and leaves the materials, what differs stays at each.
     * The materials move into the group — numbers, stock and labels stay. One act, undo_act takes it back.
     *
     * ```mermaid
     * flowchart LR
     *   M["ticked materials"] --> C["shared node"] --> G["new node + switch on"]
     *   M --> E{"same value at all?"}
     *   E -->|yes| P["preset of the group, cleared at the materials"]
     *   E -->|no| O["stays at each material"]
     * ```
     *
     * @param list<int> $things
     * @return array<string, mixed> the modeller's answer; `refs.group` is the new node
     */
    public function groupAsVariants(string $name, array $things): array
    {
        $name   = trim($name);
        $things = array_values(array_unique(array_filter($things)));

        if (count($things) < 2) {
            throw StockError::variantsNeedTwo();
        }

        if ($name === '') {
            throw StockError::groupWithoutName();
        }

        $this->checkThings($things);

        $door   = ModelDoor::shared();
        $nodeOf = $this->modelNodesOf($things);
        $paths  = $door->pathsOf(array_values(array_unique($nodeOf)));
        $shared = $this->sharedNode(array_values(array_intersect_key($paths, array_flip($nodeOf))));
        $equal  = $this->equalPlainValues($shared, $things, $door->storedValuesOf($things));

        $changes = [['op' => 'make_group', 'parent' => $shared, 'name' => $name, 'ref' => 'group']
            + ($equal === [] ? [] : ['presets' => array_map(static fn (array $values): array => count($values) === 1 ? [$values[0]] : $values, $equal)])];

        foreach ($things as $thing) {
            $changes[] = ['op' => 'move_record', 'record' => $thing, 'node' => '@group', 'anywhere' => true];

            if ($equal !== []) {
                $changes[] = ['op' => 'set_values', 'record' => $thing, 'values' => array_fill_keys(array_keys($equal), '')];
            }
        }

        return $this->modelWrite($changes);
    }

    /**
     * D-1794 «Gruppe auflösen», the way back: every material of the groups these materials stand in gets the group's presets
     * written back where it holds none, moves to the node above, and the emptied group goes to the trash (its preset record with
     * it, restorable). One act, undo_act takes it back.
     *
     * @param list<int> $things
     * @return array<string, mixed> the modeller's answer
     */
    public function dissolveGroups(array $things): array
    {
        $things = array_values(array_unique(array_filter($things)));

        if ($things === []) {
            throw StockError::nothingToBook();
        }

        $this->checkThings($things);

        $door   = ModelDoor::shared();
        $nodeOf = $this->modelNodesOf($things);
        $groups = array_values(array_unique($nodeOf));
        $own    = $door->ownPropertiesOf($groups, self::LIVE_PRESETS);
        $loose  = array_values(array_filter($things, static fn (int $thing): bool => ($own[$nodeOf[$thing] ?? 0] ?? false) !== true));

        if ($loose !== []) {
            throw StockError::notInALiveGroup($loose);
        }

        $paths   = $door->pathsOf($groups);
        $members = [];

        foreach ($groups as $group) {
            foreach ($door->userRecordsOf($group) as $record) {
                $members[$record] = $group;
            }
        }

        $presets = $door->livePresetsOf(array_keys($members));
        $stored  = $door->storedValuesOf(array_keys($members));
        $changes = [];

        foreach ($members as $record => $group) {
            $path   = $paths[$group] ?? [];
            $parent = count($path) > 1 ? $path[count($path) - 2] : 0;
            $back   = [];

            foreach ($presets[$record] ?? [] as $field => $preset) {
                // Only what this group presets goes back; a preset from above keeps living there.
                if ($preset['node'] === $group && ($stored[$record][$field] ?? []) === $preset['values']) {
                    $back[$field] = $preset['values'];
                }
            }

            $changes[] = ['op' => 'move_record', 'record' => $record, 'node' => $parent, 'anywhere' => true];

            if ($back !== []) {
                $changes[] = ['op' => 'set_values', 'record' => $record, 'values' => $back];
            }
        }

        foreach ($groups as $group) {
            $changes[] = ['op' => 'dissolve_group', 'node' => $group];
        }

        return $this->modelWrite($changes);
    }

    /**
     * The deepest node in every one of these paths.
     *
     * @param list<list<int>> $paths
     */
    private function sharedNode(array $paths): int
    {
        $shared = array_shift($paths) ?? [];

        foreach ($paths as $path) {
            $same = [];

            foreach ($shared as $i => $node) {
                if (($path[$i] ?? null) !== $node) {
                    break;
                }

                $same[] = $node;
            }

            $shared = $same;
        }

        return (int) (end($shared) ?: 0);
    }

    /**
     * The plain fields of the shared node (a value, a choice — no parts, no record, nothing calculated or composed) on which every
     * material holds the same values.
     *
     * @param list<int>                         $things
     * @param array<int, array<int, list<string>>> $values record → field → stored values
     * @return array<int, list<string>> field → the shared values
     */
    private function equalPlainValues(int $node, array $things, array $values): array
    {
        $out = [];

        foreach (ModelDoor::shared()->fields($node) as $field => $facts) {
            $plain = ($facts['type'] !== null || $facts['kind'] === 'aggregation') && ! $facts['records'] && ! $facts['composed']
                && ! in_array('calculate', $facts['addons'], true) && $facts['kind'] !== 'setting';

            if (! $plain) {
                continue;
            }

            $first = $values[$things[0]][$field] ?? [];

            if ($first === []) {
                continue;
            }

            foreach ($things as $thing) {
                if (($values[$thing][$field] ?? []) !== $first) {
                    continue 2;
                }
            }

            $out[$field] = $first;
        }

        return $out;
    }

    /** D-1765: whether the modeller can add a material to an existing variant group and take it out again. */
    public function knowsJoinVariants(): bool
    {
        return $this->knowsVariants() && method_exists(\Taxmod\WordPress\Admin\NodesScreen::class, 'joinVariants');
    }

    /**
     * D-1765 «Neue Variante»: a new material beside this one in its variant group; a free material becomes the first variant
     * of a new parent. Answers the new variant, to be filled in its «Je Variante» fields.
     */
    public function addVariant(int $thing): int
    {
        $this->checkThings([$thing]);
        $answer = $this->modelWrite([['op' => 'add_variant', 'record' => $thing]]);

        return (int) ($answer['applied'][0]['id'] ?? 0);
    }

    /**
     * D-1765 «Zu Variantengruppe»: the materials join the group of $into (its parent, or the parent of the variant chosen);
     * refused, naming the field, where they differ outside «Je Variante». A free $into makes a new group of all.
     *
     * @param list<int> $things
     * @return array<string, mixed> the modeller's answer
     */
    public function joinVariants(int $into, array $things): array
    {
        $things = array_values(array_diff($things, [$into]));

        if ($into <= 0 || $things === []) {
            throw StockError::variantsNeedTwo();
        }

        $this->checkThings([$into, ...$things]);

        return $this->modelWrite([['op' => 'join_variants', 'into' => $into, 'records' => $things]]);
    }

    /**
     * D-1765 «Aus Variantengruppe lösen», the way back of both: each variant stands free again with its parent's values;
     * number, stock and labels stay. The parent stays, also without variants (never delete).
     *
     * @param list<int> $things
     * @return array<string, mixed> the modeller's answer
     */
    public function releaseVariants(array $things): array
    {
        if ($things === []) {
            throw StockError::nothingToBook();
        }

        $this->checkThings($things);
        $parentOf = $this->modelVariantParents(array_values(array_unique($this->modelNodesOf($things))));
        $free     = array_values(array_filter($things, static fn (int $thing): bool => ! isset($parentOf[$thing])));

        if ($free !== []) {
            throw StockError::notAVariant($free);
        }

        return $this->modelWrite([['op' => 'release_variants', 'records' => $things]]);
    }

    /**
     * D-1765: where this material stands among the variants — its parent (0 when free or a parent), and whether it has variants.
     *
     * @return array{parent: int, hasVariants: bool}
     */
    public function variantRoleOf(int $thing): array
    {
        $links = $this->knowsVariants() ? $this->modelVariantParents(array_values(array_unique($this->modelNodesOf([$thing])))) : [];

        return ['parent' => $links[$thing] ?? 0, 'hasVariants' => in_array($thing, $links, true)];
    }

    /**
     * D8 (D-1320): several materials into another group in one act; refused whole when values would fall (D-1073).
     *
     * @param list<int> $things
     * @return array<string, mixed>
     */
    public function moveThingsToGroup(array $things, int $group): array
    {
        if ($things === []) {
            throw StockError::nothingToBook();
        }

        $this->checkThings($things);

        if (! isset($this->tree()[$group])) {
            throw StockError::notAGroup($group);
        }

        try {
            return $this->modelWrite(array_map(static fn (int $thing): array => ['op' => 'move_record', 'record' => $thing, 'node' => $group, 'anywhere' => true], $things));
        } catch (StockError $e) {
            if ($e->reason === 'model_refused' && preg_match('/would drop values of: (.+?)\.?$/', $e->detail, $m) === 1) {
                throw StockError::wouldDrop($m[1]);
            }

            throw $e;
        }
    }

    /**
     * D-1579: the materials right in the parent group the take-over's rule holds for — their values read in one go (CD-7), the
     * rule book of the modeller deciding (D-1552); no filter holds for every material there.
     *
     * @return list<int>
     */
    public function takeOverMatches(TakeOver $take): array
    {
        if (! isset($this->tree()[$take->parent])) {
            throw StockError::notAGroup($take->parent);
        }

        // Every record of the group, not only those the stock knows: a material without stock or Lager record belongs there too.
        $inside = array_keys($this->modelRecordsOf([$take->parent], PHP_INT_MAX));

        if ($inside === [] || $take->filters === []) {
            return $inside;
        }

        $values  = $this->modelRecords($inside);
        $context = TestRules::context($take->parent, []);
        $book    = $take->book();
        $out     = [];

        foreach ($inside as $thing) {
            $own = [];

            foreach ($take->fields() as $field) {
                $own[$field] = array_map('strval', $values?->all($thing, $field) ?? []);
            }

            if ($this->modelFirstRule($book, $context, $own) !== null) {
                $out[] = $thing;
            }
        }

        return $out;
    }

    /**
     * D-1579: the take-over in one act — only into an empty group right below the parent, through {@see moveThingsToGroup()}
     * with its check that no value falls (D-1073).
     *
     * @param list<int> $skipped left out in the preview ({@see TakeOver::skipped()})
     * @return array<string, mixed>
     */
    public function takeOver(int $group, TakeOver $take, array $skipped): array
    {
        if (! $this->takeOverOffered($group) || ($this->groupParents()[$group] ?? 0) !== $take->parent) {
            throw StockError::notAGroup($group);
        }

        return $this->moveThingsToGroup(TakeOver::chosen($this->takeOverMatches($take), $skipped), $group);
    }

    /** D-1579: whether the group may take materials over — no record in it or below it, asked in one read (CD-7). */
    public function takeOverOffered(int $group): bool
    {
        $branch = array_keys(GroupStock::branch($this->groupParents(), $group));
        $filled = $branch === [] ? [] : array_fill_keys(array_values($this->modelRecordsOf($branch, 1)), true);

        return TakeOver::offered($group, $this->groupParents(), $this->tree(), $filled);
    }

    /** D8, D-1331: whether «+ Neue Untergruppe» can be offered. */
    public function canCreateGroup(): bool
    {
        return $this->modelCanCreateChild();
    }

    /**
     * D8 (D-1320), D-1331: a new material group below a group of the tree, by the name he typed.
     *
     * @return int the new group
     */
    public function createGroup(int $parent, string $name): int
    {
        $name = trim($name);

        if (! isset($this->tree()[$parent])) {
            throw StockError::notAGroup($parent);
        }

        if ($name === '') {
            throw StockError::placeWithoutName();
        }

        return $this->modelCreateChild($parent, $name);
    }

    /**
     * Plan 2.0 N7: the material's conformity documents (CE, RoHS, FCC) from its sources, by the category values the structure names;
     * empty without them. A file wins over the web address as the document's link.
     *
     * @return list<array{id: int, kind: string, label: string, url: string, version: string, issued: string}>
     */
    public function conformityOf(int $thing, int $node): array
    {
        $s      = $this->structure();
        $kindOf = [];

        foreach (array_keys(Conformity::KINDS) as $key) {
            if ($s->hasValue($key)) {
                $kindOf[$s->value($key)] = $key;
            }
        }

        if ($kindOf === [] || ! $s->hasField('thing_documents') || ! $s->hasField('document_category') || ! isset($this->fieldsOf($node)[$s->field('thing_documents')])) {
            return [];
        }

        $ids = array_values(array_filter(array_map('intval', $this->tableOf($node)->all($thing, $s->field('thing_documents')))));

        if ($ids === []) {
            return [];
        }

        $byNode  = $this->modelNodesOf($ids);
        $labels  = $this->recordLabels($ids);
        $text    = static fn (Table $table, int $id, string $key): string => $s->hasField($key) ? trim((string) ($table->first($id, $s->field($key)) ?? '')) : '';
        $sources = [];
        $fileOf  = [];

        foreach ($ids as $id) {
            if (isset($byNode[$id])) {
                $fileOf[$id] = \TaxmodStock\Core\TitlePicture::of($text($this->tableOf($byNode[$id]), $id, 'document_file'), []);
            }
        }

        // CD-7: the attachments of every file in one read, not one post read per document.
        if (array_filter($fileOf) !== []) {
            _prime_post_caches(array_values(array_unique(array_filter($fileOf))), false, true);
        }

        foreach ($ids as $id) {
            if (! isset($byNode[$id])) {
                continue;
            }

            $table = $this->tableOf($byNode[$id]);
            $file  = $fileOf[$id] ?? 0;
            $url   = $file > 0 ? (string) wp_get_attachment_url($file) : '';
            $web   = $text($table, $id, 'document_web');

            $sources[] = [
                'id'       => $id,
                'category' => (int) $text($table, $id, 'document_category'),
                'label'    => (string) ($labels[$id] ?? ''),
                'url'      => $url !== '' ? $url : (self::webAddress($web) ? $web : ''),
                'version'  => $text($table, $id, 'document_version'),
                'issued'   => $text($table, $id, 'document_issued'),
            ];
        }

        return Conformity::rows($sources, $kindOf);
    }

    /**
     * The fields of a node with their names, for the tab «Technische Daten».
     *
     * @return array<int, array{name: string, target: int, type: string|null}>
     */
    public function fieldsOf(int $node): array
    {
        return $this->modelFields($node);
    }

    /**
     * The groups a thing can live in: every node under the node «Ding» of the Lager view points at (D-995), except the
     * branch the Lager view lives in.
     *
     * @return array<int, array{name: string, parent: int, class: string}>
     */
    public function tree(): array
    {
        if ($this->tree !== null) {
            return $this->tree;
        }

        $s    = $this->structure();
        $root = $this->modelFields($s->node('lager'))[$s->field('lager_thing')]['target'] ?? 0;

        $tree = $root > 0 ? $this->modelTree($root) : [];

        // The branch that holds the Lager view itself (Stock with its orders, purchases and lots) is no group of things,
        // nor is a branch he names as holding no material.
        $own  = $tree[$s->node('lager')]['parent'] ?? 0;
        $drop = $own > 0 && $own !== $root ? [$own => true] : [];

        foreach ($this->notMaterial() as $branch) {
            if ($branch !== $root && isset($tree[$branch])) {
                $drop[$branch] = true;
            }
        }

        do {
            $before = count($drop);

            foreach ($tree as $id => $node) {
                if (isset($drop[$node['parent']])) {
                    $drop[$id] = true;
                }
            }
        } while (count($drop) > $before);

        return $this->tree = array_diff_key($tree, $drop);
    }

    /**
     * His word 2026-11-10 «eingeschränkt auf den material zweig»: the material chooser (search, tree, branch) offers only the
     * branch under «Material» (D-1257) where the structure names it; the views keep the whole tree, older material lies there.
     *
     * @return array<int, array{name: string, parent: int, class: string}>
     */
    public function pickerTree(): array
    {
        $tree = $this->tree();
        $s    = $this->structure();
        $root = $s->hasNode('material_root') ? $s->node('material_root') : 0;
        if (! isset($tree[$root])) {
            return $tree;
        }
        $keep = [$root => true];
        do {
            $before = count($keep);
            foreach ($tree as $id => $node) {
                if (isset($keep[$node['parent']])) {
                    $keep[$id] = true;
                }
            }
        } while (count($keep) > $before);

        return array_intersect_key($tree, $keep);
    }

    /**
     * A group of the chooser's tree and every group below it.
     *
     * @return list<int>
     */
    private function branchOf(int $group): array
    {
        $tree = $this->pickerTree();

        if (! isset($tree[$group])) {
            throw StockError::notAGroup($group);
        }

        $branch = [$group => true];

        do {
            $before = count($branch);

            foreach ($tree as $id => $node) {
                if (isset($branch[$node['parent']])) {
                    $branch[$id] = true;
                }
            }
        } while (count($branch) > $before);

        return array_keys($branch);
    }

    /**
     * D-1299, his question 2026-11-10 «baum in dem ich bestand wähle»: the lots with a rest of the materials in a group and
     * below it, for the tree of the Ausbuchen chooser — one read of the group's records, the rests from the ledger in one pass.
     *
     * @return list<array{id: int, word: string, node: string}>
     */
    public function branchLots(int $group, int $limit = 300): array
    {
        return $this->lotHits(array_keys($this->modelRecordsOf($this->branchOf($group), $limit)));
    }

    /**
     * D-1299: the lots of the materials the search finds; a lot's own number («68143», «P-68143») finds that lot first.
     *
     * @return list<array{id: int, word: string, node: string}>
     */
    public function searchLots(string $term, int $limit = 30): array
    {
        $number = preg_match('/^(?:#|P-)?([1-9][0-9]{0,18})$/i', trim($term), $m) === 1 ? (int) $m[1] : 0;
        $own    = $number > 0 ? $this->ledger()->thingOf($number) : null;
        $things = array_values(array_filter(array_column($this->searchThings($term, $limit), 'id'), 'is_int'));
        $hits   = $this->lotHits($own === null ? $things : [$own, ...$things]);

        if ($own !== null) {
            usort($hits, static fn (array $a, array $b): int => ($b['id'] === $number) <=> ($a['id'] === $number));
        }

        return $hits;
    }

    /**
     * The lots with a rest of these materials as the chooser lists them: «Material · Ort · Datum · Rest 10 Stück».
     *
     * @param list<int> $things
     * @return list<array{id: int, word: string, node: string}>
     */
    public function lotHits(array $things): array
    {
        $rests  = $this->lotsWithRest($things);
        $ledger = $this->ledger();
        $lots   = $this->table('lot');
        $date   = $this->structure()->field('lot_date');
        $places = $this->places();
        $labels = $this->recordLabels(array_keys($rests));
        $units  = $this->unitWords(array_keys($rests));
        $out    = [];

        foreach ($rests as $thing => $each) {
            foreach ($each as $lot => $rest) {
                $at    = array_map(static fn (int $place): string => $places[$place] ?? '#' . $place, array_keys(array_filter($ledger->placesOf($lot), static fn (float $q): bool => $q > 1e-9)));
                $out[] = ['id' => $lot, 'word' => implode(' · ', array_filter([
                    ($labels[$thing] ?? '') === '' ? '#' . $thing : $labels[$thing],
                    implode('; ', $at),
                    // Nacht-Review 12.12. (Datum): the day as the site writes it, not the stored ISO text.
                    ListPage::date(substr((string) $lots->first($lot, $date), 0, 10)),
                    /* translators: 1: the rest of a lot, 2: its unit */
                    sprintf(__('Rest %1$s %2$s', 'taxmod-stock'), ListPage::number($rest), $units[$thing]),
                ], static fn (string $part): bool => $part !== '')), 'node' => ''];
            }
        }

        return $out;
    }

    /**
     * D-1298: the name of the unit the Lager counts each material in (lager_unit with lager_prefix), from the model; none set
     * is «Stück», as the Lager form says.
     *
     * @param list<int> $things
     * @return array<int, string> thing → unit word
     */
    public function unitWords(array $things): array
    {
        $s      = $this->structure();
        $named  = $s->hasField('lager_unit') ? $this->baseUnits() : ['units' => [], 'prefixes' => []];
        $lager  = $this->table('lager');
        $out    = [];

        foreach ($things as $thing) {
            $record = $this->lagerRecordOf($thing);
            $unit   = $record === null || $named['units'] === [] ? 0 : (int) $lager->first($record, $s->field('lager_unit'));
            $prefix = $record === null || ! $s->hasField('lager_prefix') ? 0 : (int) $lager->first($record, $s->field('lager_prefix'));
            $out[$thing] = isset($named['units'][$unit])
                ? ($named['prefixes'][$prefix] ?? '') . (isset($named['prefixes'][$prefix]) ? mb_strtolower($named['units'][$unit]) : $named['units'][$unit])
                : __('pcs', 'taxmod-stock');
        }

        return $out;
    }

    /**
     * D-1298: the modeller's own controls for the Ausbuchen form — «Menge» of the Vorgang position, and «Art» narrowed to the
     * leaves under «Verbrauch» where it has kinds; empty strings on a modeller without them.
     *
     * @return array{quantity: string, kind: string}
     */
    public function consumptionControls(string $formId = ''): array
    {
        $s        = $this->structure();
        $quantity = $s->field('line_quantity');
        $kind     = $s->field('transaction_kind');

        return [
            'quantity' => $this->modelControls($s->node('line'), [$quantity], 'menge', $formId)[$quantity] ?? '',
            'kind'     => $this->consumptionLeaves() === [] ? '' : $this->requiredKind($this->modelControls($s->node('transaction'), [$kind], self::CONSUMPTION_KIND, $formId, 0, [], [$kind => $s->value('kind_consumption')], [$kind])[$kind] ?? ''),
        ];
    }

    /**
     * Earth r80 (1.9.21): «Art» of Ausbuchen is required — without it the form is not sent. From Modeller 1.9.38 on the modeller
     * marks it (D-1921, `$required` above); an older one has no such option, so its `<select>` gets it here. Goes once
     * MIN_MODELLER reaches REQUIRED_CHOICE_MODELLER.
     */
    private function requiredKind(string $control): string
    {
        // D-1422: gated by the modeller's version, not by its methods.
        if ($control === '' || version_compare((string) \Taxmod\WordPress\Plugin::VERSION, \TaxmodStock\WordPress\Plugin::REQUIRED_CHOICE_MODELLER, '>=')) {
            return $control;
        }

        return preg_replace('/<select(?![^>]*\brequired\b)/', '<select required', $control, 1) ?? $control;
    }

    /** Earth r83: the posted name of «Art» in {@see consumptionControls()} — '' on a modeller without kinds below «Verbrauch». */
    public function consumptionKindName(): string
    {
        return $this->consumptionLeaves() === [] ? '' : self::CONSUMPTION_KIND . '[' . $this->structure()->field('transaction_kind') . ']';
    }

    /**
     * D-1298: what was typed into {@see consumptionControls()}, read back by the modeller.
     *
     * @param array<int|string, mixed> $quantity `$_POST['menge']`; `mixed`: as posted
     * @param array<int|string, mixed> $kind `$_POST['vorgang']`; `mixed`: as posted
     * @return array{quantity: string, kind: int}
     */
    public function consumptionTyped(array $quantity, array $kind): array
    {
        $s = $this->structure();

        return [
            'quantity' => $this->quantityParts()->typedNumber($this->modelTyped($s->node('line'), $quantity)[$s->field('line_quantity')] ?? ''),
            'kind'     => (int) ($this->modelTyped($s->node('transaction'), $kind)[$s->field('transaction_kind')] ?? 0),
        ];
    }

    /**
     * Stefan 2026-12-02 «felder nicht aus feldkatalog in inventur»: the modeller's own controls for one counted row (D-1250) —
     * «Menge» of the Vorgang position, «Wert je Stück» as the lot's value with its currency, «Hinweis» as its description, and
     * «Gesamtwert» in the same money control, only to be divided by the quantity (his choice 2026-12-02: kept, not stored).
     * Drawn once under `$prefix`; the caller puts the row's index in. Empty strings on a modeller without them.
     *
     * @return array{quantity: string, value: string, total: string, note: string}
     */
    public function countControls(string $prefix, ?string $valueAmount = null, ?int $thing = null): array
    {
        $s        = $this->structure();
        $quantity = $s->field('line_quantity');
        $value    = $s->lotValueInput();
        $note     = $s->hasField('description') ? $s->field('description') : 0;
        // D-1649: a value offered stands in the money control as a part typed in the site's currency (the form typed() gives back).
        // Live-Check 03.12.: without an amount the currency was offered nowhere, and the sorted list (D-1658) opened on «Australian
        // Dollar» — the site's currency is offered in every money control, with or without an amount.
        $money    = static fn (?string $amount): array => [$value => ['neu' => array_filter([
            $s->field('money_amount') => $amount ?? '',
            $s->field('money_unit')   => $s->hasValue('currency_default') ? (string) $s->value('currency_default') : '',
        ], static fn (string $part): bool => $part !== '')]];
        $lot      = $this->modelControls($s->node('lot'), array_values(array_filter([$value, $note])), $prefix . '[posten]', '', 0, $money($valueAmount));

        return [
            'quantity' => $this->modelControls($s->node('line'), [$quantity], $prefix . '[menge]', '', 0, $this->quantityOffered($thing))[$quantity] ?? '',
            'value'    => $lot[$value] ?? '',
            'total'    => $this->modelControls($s->node('lot'), [$value], $prefix . '[gesamt]', '', 0, $money(null))[$value] ?? '',
            'note'     => $note === 0 ? '' : ($lot[$note] ?? ''),
        ];
    }

    /**
     * D-1656: the material's unit (and prefix) preselected in an empty quantity control — Stefan 02.12. «bei der menge fehlt die
     * einheit»; «Stück» without a material (Stefan 03.12. «stück sollte vorbelegter standard sein» — live the sorted list opened on
     * «Gramm»); nothing on a plain field.
     *
     * @return array<int, array<string, array<string, string>>>
     */
    private function quantityOffered(?int $thing): array
    {
        $s     = $this->structure();
        $field = $s->field('line_quantity');
        $part  = $this->quantityParts()->written($field, '', $thing);

        return is_array($part) ? [$field => ['neu' => array_filter((array) reset($part), static fn (string $value): bool => $value !== '')]] : [];
    }

    /**
     * What was typed into one row's {@see countControls()}, read back by the modeller; a money field yields its amount and
     * currency, nothing when no amount was typed.
     *
     * @param array<int|string, mixed> $row `$_POST['rows'][<i>]`; `mixed`: as posted
     * @return array{quantity: string, value: array{amount: string, unit: ?string}|null, total: array{amount: string, unit: ?string}|null, note: string}
     */
    public function countTyped(array $row): array
    {
        $s     = $this->structure();
        $value = $s->lotValueInput();
        $lot   = $this->modelTyped($s->node('lot'), is_array($row['posten'] ?? null) ? $row['posten'] : []);
        $total = $this->modelTyped($s->node('lot'), is_array($row['gesamt'] ?? null) ? $row['gesamt'] : []);
        $note  = $s->hasField('description') ? ($lot[$s->field('description')] ?? '') : '';

        return [
            'quantity' => $this->quantityParts()->typedNumber($this->modelTyped($s->node('line'), is_array($row['menge'] ?? null) ? $row['menge'] : [])[$s->field('line_quantity')] ?? ''),
            'value'    => $this->typedMoney($lot[$value] ?? null),
            'total'    => $this->typedMoney($total[$value] ?? null),
            'note'     => is_string($note) ? $note : '',
        ];
    }

    /**
     * @param mixed $typed a money part as {@see modelTyped()} gives it back: part key → inner relation → characters; `mixed`: as typed
     * @return array{amount: string, unit: ?string}|null
     */
    private function typedMoney(mixed $typed): ?array
    {
        $s     = $this->structure();
        $inner = is_array($typed) ? reset($typed) : null;
        $amount = is_array($inner) ? trim((string) ($inner[$s->field('money_amount')] ?? '')) : '';

        if ($amount === '') {
            return null;
        }

        $unit = is_array($inner) ? trim((string) ($inner[$s->field('money_unit')] ?? '')) : '';

        return ['amount' => $amount, 'unit' => $unit === '' ? null : $unit];
    }

    /** @return array<int, int> node → parent, the tree of the groups as the test rule (D-1002) walks it */
    public function groupParents(): array
    {
        return array_map(static fn (array $node): int => $node['parent'], $this->tree());
    }

    /**
     * D-1075: the modeller's node chooser over the groups of things — its root, and the branches that hold no material
     * (the Lager's own branch, and those he names) left out with everything under them. With `$pickUrl` it is the tree
     * fixed on the page (D-1174).
     */
    public function groupChooser(string $name, int $preselected = 0, string $form = '', string $pickUrl = '', bool $new = false, bool $shared = false): string
    {
        $s    = $this->structure();
        // D-1257: a new material is made under «Material»; the views keep the whole root, where older material still lies.
        $root = $new && $s->hasNode('material_root') ? $s->node('material_root') : ($this->modelFields($s->node('lager'))[$s->field('lager_thing')]['target'] ?? 0);

        if ($root === 0) {
            return '';
        }

        // Once per request: the receipt asks for every row without a material.
        $all     = $this->groupTrees[$root] ??= $this->modelTree($root);
        $own     = $all[$s->node('lager')]['parent'] ?? 0;
        $exclude = array_values(array_unique(array_filter(
            array_merge($own !== $root ? [$own] : [], $this->notMaterial()),
            static fn (int $branch): bool => $branch !== $root && isset($all[$branch])
        )));

        return (string) apply_filters('taxmod_node_chooser', '', array_filter([
            'name'        => $name,
            'root'        => $root,
            'exclude'     => $exclude,
            'unpickable'  => [$root],
            'preselected' => $preselected,
            'form'        => $form,
            // D-1174: with a pick address the tree stands on the page and a click opens it, «{id}» for the group.
            'inline'      => $pickUrl !== '',
            'pick_url'    => $pickUrl,
            // The tree once per page, however many rows open it ({@see self::sharedTrees()}); an older modeller ignores it.
            'shared'      => $shared && $form !== '',
        ], static fn (mixed $v): bool => $v !== '' && $v !== 0 && $v !== [] && $v !== false) + ['name' => $name, 'root' => $root]);
    }

    /**
     * Things whose text or group name holds every word of the search — only in the groups of things, never in the Lager's own
     * branch, so a purchase or a lot is no hit.
     *
     * @return list<array{id: int, word: string, node: string}>
     */
    public function searchThings(string $term, int $limit = 30, bool $groups = false): array
    {
        $tree  = $this->pickerTree();
        // D-1287, his wish 2026-11-09 «material nummern eingabe sollte auch möglich sein»: a number («45704», «#45704», «M-45704»
        // as on the label) finds the material with that id first; the text is searched as well, and «0603» stays text. The
        // number is shown with the hit as the label writes it, never written into the name.
        $number = preg_match('/^(?:#|M-)?([1-9][0-9]{0,18})$/i', trim($term), $m) === 1 ? (int) $m[1] : 0;
        $byId   = [];
        if ($number > 0 && $tree !== []) {
            $node = $this->modelNodesOf([$number])[$number] ?? 0;
            if (isset($tree[$node])) {
                $word   = $this->recordLabels([$number], [$number => $node])[$number] ?? '';
                $byId[] = ['id' => $number, 'word' => $word === '' ? '#' . $number : $word, 'node' => $tree[$node]['name'] . ' · ' . \TaxmodStock\Core\LabelKind::Material->code($number)];
            }
        }
        $words = array_slice(array_values(array_filter(
            preg_split('/\s+/u', mb_strtolower(trim($term))) ?: [],
            static fn (string $word): bool => mb_strlen($word) >= 2
        )), 0, 5);

        if ($words === [] || $tree === []) {
            return $byId;
        }

        $conditions = [];

        foreach ($words as $word) {
            $conditions[] = ['text' => $word, 'nodes' => array_keys(array_filter($tree, static fn (array $node): bool => str_contains(mb_strtolower($node['name']), $word)))];
        }

        // Live-Check 66 (Prüftor 30.11.): «16 elektrolyt» showed 30 capacitors of any voltage in the order the database found them —
        // the search reads wider and orders by the modeller's rule (D-1587: the whole word first), then cuts.
        $ids    = $this->modelRecordsMatching(array_keys($tree), $conditions, max($limit * 4, 120));
        $nodes  = $this->modelNodesOf($ids);
        $labels = $this->recordLabels($ids, $nodes);
        $ids    = array_slice(\Taxmod\Core\Listing\SearchRank::ordered($ids, $labels, $words,
            array_map(static fn (int $node): string => (string) ($tree[$node]['name'] ?? ''), $nodes)), 0, $limit);
        $out    = [];

        $out    = $byId;

        foreach ($ids as $id) {
            if ($id !== $number) {
                $out[] = ['id' => $id, 'word' => ($labels[$id] ?? '') === '' ? '#' . $id : $labels[$id], 'node' => $tree[$nodes[$id] ?? 0]['name'] ?? ''];
            }
        }

        // D-1062: in the goods receipt a group is a hit too — a new material there, named like the purchase.
        if ($groups) {
            foreach ($tree as $node => $row) {
                $name = mb_strtolower($row['name']);

                if (array_filter($words, static fn (string $word): bool => ! str_contains($name, $word)) === []) {
                    /* translators: %s: name of a group in the material tree */
                    $out[] = ['id' => 'new-' . $node, 'word' => sprintf(__('New material in «%s»', 'taxmod-stock'), $row['name']), 'node' => ''];
                }
            }
        }

        return $out;
    }

    /**
     * D-1387: these materials as hits of the material search — name, group — in the order given, unknown ids left out.
     *
     * @param list<int> $things
     * @return list<array{id: int, word: string, node: string}>
     */
    public function thingHits(array $things): array
    {
        $tree   = $this->pickerTree();
        $nodes  = $things === [] ? [] : $this->modelNodesOf($things);
        $labels = $this->recordLabels(array_keys($nodes), $nodes);
        $out    = [];

        foreach ($things as $thing) {
            if (isset($nodes[$thing], $tree[$nodes[$thing]])) {
                $out[] = ['id' => $thing, 'word' => ($labels[$thing] ?? '') === '' ? '#' . $thing : $labels[$thing], 'node' => $tree[$nodes[$thing]]['name']];
            }
        }

        return $out;
    }

    /**
     * D-1387, Stefan 16.11. «es sollte 10uf elektrolyt aus den sets geben aber die zuweisung … findet die nicht»: the hits of
     * the picker, materials with stock first. The search reads wide and cuts after sorting, so a material in stock is not
     * crowded out by namesakes without stock; where the whole term finds nothing in stock, its last words are dropped one by
     * one (down to the first) — a part's full name names details («±20 %», «RM 2,5 mm») a material from a set does not have.
     *
     * ⚠️ *INFERRED: dropping trailing words, and the wide read of 100; the matching itself stays the modeller's (D-1378).*
     *
     * @return list<array{id: int, word: string, node: string, quantity: string}>
     */
    public function stockHits(string $term, int $limit = 8): array
    {
        $words = array_values(array_filter(preg_split('/\s+/u', trim($term)) ?: [], static fn (string $w): bool => mb_strlen($w) >= 2));
        $hits  = [];

        do {
            $hits    = $this->withStock($this->searchThings(implode(' ', $words), 100));
            $stocked = array_values(array_filter($hits, static fn (array $hit): bool => (float) DecimalText::typed($hit['quantity']) > 0));
            array_pop($words);
        } while ($stocked === [] && $words !== []);

        $rest = array_values(array_filter($hits, static fn (array $hit): bool => (float) DecimalText::typed($hit['quantity']) <= 0));

        return array_slice([...$stocked, ...$rest], 0, $limit);
    }

    /** D-1590 (3): the chips of the material chooser, split and compared as the modeller writes computed names. */
    public static function searchChips(): \TaxmodStock\Core\SearchChips
    {
        return new \TaxmodStock\Core\SearchChips(\Taxmod\Core\Renderer\SummaryRenderer::SEPARATOR, \Closure::fromCallable([\Taxmod\Core\Listing\Wildcard::class, 'canonical']));
    }

    /**
     * D-1590 (3): the picker's hits under chips — every chip a whole part of the hit's name, the typed words found too; stocked
     * first. Nothing is dropped when nothing fits: the person takes a chip away (his sketch «nichts gefunden → Chip × löschen»).
     *
     * @param list<string> $chips
     * @return list<array{id: int, word: string, node: string, quantity: string}>
     */
    public function chipHits(array $chips, string $term, int $limit = 12): array
    {
        $rule = self::searchChips();
        $hits = array_values(array_filter(
            $this->withStock($this->searchThings(trim(\TaxmodStock\Core\SearchChips::words($chips, 4) . ' ' . $term), 200)),
            // Stefan 30.11.: a chip may name the group too («Sicherung»), not only a part of the name.
            static fn (array $hit): bool => $rule->keeps($hit['word'] . \Taxmod\Core\Renderer\SummaryRenderer::SEPARATOR . $hit['node'], $chips)
        ));
        $stocked = array_values(array_filter($hits, static fn (array $hit): bool => (float) DecimalText::typed($hit['quantity']) > 0));
        $rest    = array_values(array_filter($hits, static fn (array $hit): bool => (float) DecimalText::typed($hit['quantity']) <= 0));

        return array_slice([...$stocked, ...$rest], 0, $limit);
    }

    /**
     * D-1385: the material hits of the search with what is in stock of each — one ledger for all hits (CD-7).
     *
     * @param list<array{id: int|string, word: string, node: string}> $hits
     * @return list<array{id: int, word: string, node: string, quantity: string}>
     */
    public function withStock(array $hits): array
    {
        $ledger = $this->ledger();

        return array_map(static fn (array $hit): array => $hit + [
            'quantity' => ListPage::number($ledger->stockOf((int) $hit['id'])),
        ], array_values(array_filter($hits, static fn (array $hit): bool => is_int($hit['id']))));
    }

    /**
     * Stefan 30.11. «hier brauchen wir den Baum in der Bestandsübersicht»: the groups above each thing, top first, from the
     * groups of things only — one read of the nodes for all things (CD-7).
     *
     * @param list<int> $things
     * @return array<int, list<string>> thing → names of its groups, top first
     */
    public function groupPaths(array $things): array
    {
        $tree  = $this->pickerTree();
        $nodes = $things === [] ? [] : $this->nodesOf($things);
        $out   = [];

        foreach ($nodes as $thing => $node) {
            $path = [];

            for ($at = $node; isset($tree[$at]) && count($path) < 12; $at = $tree[$at]['parent']) {
                array_unshift($path, $tree[$at]['name']);
            }

            $out[$thing] = $path;
        }

        return $out;
    }

    /**
     * The groups of things as rows of a tree, depth first, for the tree beside the material search (D-1011).
     *
     * @return list<array{id: int, name: string, depth: int}>
     */
    public function treeRows(): array
    {
        $tree     = $this->pickerTree();
        $children = [];
        $roots    = [];

        foreach ($tree as $id => $node) {
            if (isset($tree[$node['parent']])) {
                $children[$node['parent']][] = $id;
            } else {
                $roots[] = $id;
            }
        }

        $rows = [];
        $walk = function (int $id, int $depth) use (&$walk, &$rows, $tree, $children): void {
            $rows[] = ['id' => $id, 'name' => $tree[$id]['name'], 'depth' => $depth];

            foreach ($children[$id] ?? [] as $child) {
                $walk($child, $depth + 1);
            }
        };

        // The root is «Model» for every thing and says nothing; its children are the top of the tree.
        foreach ($roots as $root) {
            foreach ($children[$root] ?? [] as $top) {
                $walk($top, 0);
            }
        }

        return $rows;
    }

    /**
     * The things in a group and the groups below it, with their name — at most `$limit`.
     *
     * @return list<array{id: int, word: string, node: int}>
     */
    public function branchThings(int $group, int $limit = 300): array
    {
        $nodes  = $this->modelRecordsOf($this->branchOf($group), $limit);
        $labels = $this->recordLabels(array_keys($nodes), $nodes);
        $out    = [];

        foreach ($nodes as $id => $node) {
            $out[] = ['id' => $id, 'word' => ($labels[$id] ?? '') === '' ? '#' . $id : $labels[$id], 'node' => $node];
        }

        return $out;
    }

    /**
     * The materials of the branches the given ones live in, with what is in stock of each — the picker's view with no chip and
     * no word (Stefan 30.11.).
     *
     * @param list<int> $things
     * @return list<array{id: int, word: string, node: string, quantity: string}>
     */
    public function branchStock(array $things, int $limit): array
    {
        $tree = $this->pickerTree();
        $hits = [];

        foreach (array_unique(array_values($this->nodesOf($things))) as $node) {
            foreach ($this->branchThings((int) $node, $limit) as $hit) {
                $hits[$hit['id']] = ['id' => (int) $hit['id'], 'word' => $hit['word'], 'node' => (string) ($tree[$hit['node']]['name'] ?? '')];
            }
        }

        return $this->withStock(array_slice(array_values($hits), 0, $limit));
    }

    /** Stock questions: what the manufacturing answers for «where do the projects' parts lists use these materials». */
    public const USAGE_FILTER = 'taxmod_manufacturing_usage_of';

    /**
     * Stock questions (Stefan 19.12.2026): the materials in `$group` and the groups below it that meet every condition, asked
     * of the modeller's own query (D-1477 for choices), page by page.
     *
     * @param list<array{field: int, op: string, value: int|string}> $where
     * @return array<int, string> material → its name
     */
    public function queryThings(int $group, array $where): array
    {
        if (! ModelGateway::offers('query') || $group <= 0) {
            return [];
        }

        $out    = [];
        $offset = 0;

        do {
            $answer = ModelGateway::ask('query', ['node' => $group, 'where' => $where, 'limit' => 500, 'offset' => $offset]);

            if (! is_array($answer)) {
                throw StockError::fromModel($answer instanceof \WP_Error ? $answer->get_error_message() : __('The modeller did not answer the query.', 'taxmod-stock'));
            }

            foreach ((array) ($answer['records'] ?? []) as $record) {
                $out[(int) $record['id']] = (string) ($record['word'] ?? '#' . $record['id']);
            }

            $offset += 500;
        } while ($offset < (int) ($answer['total'] ?? 0));

        return $out;
    }

    /**
     * Stock questions: per material what is in stock, what is reserved or blocked of it and what is wanted or ordered — one
     * ledger, one read of the orders (CD-7).
     *
     * @param list<int> $things
     * @return array{stock: array<int, float>, held: array<int, float>, ordered: array<int, float>}
     */
    public function queryFigures(array $things): array
    {
        $ledger = $this->ledger();
        $held   = $this->unavailableByThing();
        $open   = $this->purchasing()->openQuantities($this->table('order'), $this->table('purchase'), $this->receivedPurchases());
        $out    = ['stock' => [], 'held' => [], 'ordered' => []];

        foreach ($things as $thing) {
            $out['stock'][$thing]   = $ledger->stockOf($thing);
            $out['held'][$thing]    = (float) ($held[$thing] ?? 0.0);
            $out['ordered'][$thing] = (float) ($open[$thing] ?? 0.0);
        }

        return $out;
    }

    /**
     * Stock questions: where the projects' parts lists use these materials, as the manufacturing answers; nothing without it.
     *
     * @param list<int> $things
     * @return array<int, list<array{project: int, project_label: string, revision: int, revision_label: string, count: float, url: string}>>
     */
    public function usageOf(array $things): array
    {
        $answer = $things === [] ? [] : apply_filters(self::USAGE_FILTER, null, ['things' => array_values($things)]);
        $out    = [];

        foreach (is_array($answer) ? $answer : [] as $thing => $uses) {
            foreach (is_array($uses) ? $uses : [] as $use) {
                if (is_array($use) && (int) ($use['revision'] ?? 0) > 0) {
                    $out[(int) $thing][] = [
                        'project'        => (int) ($use['project'] ?? 0),
                        'project_label'  => (string) ($use['project_label'] ?? ''),
                        'revision'       => (int) $use['revision'],
                        'revision_label' => (string) ($use['revision_label'] ?? ''),
                        'count'          => (float) ($use['count'] ?? 0),
                        'url'            => (string) ($use['url'] ?? ''),
                    ];
                }
            }
        }

        return $out;
    }

    /** Whether the manufacturing answers {@see usageOf()}. */
    public function knowsUsage(): bool
    {
        return has_filter(self::USAGE_FILTER);
    }

    /**
     * Stock questions: the fields of a group a condition can be set on ({@see StockQuery::conditionFields()}), and for each
     * choice the nodes it offers, by path.
     *
     * @return array<int, array{name: string, target: int, op: string, options: array<int, string>}>
     */
    public function queryFields(int $group): array
    {
        $out = [];

        foreach (\TaxmodStock\Core\StockQuery::conditionFields($this->modelFields($group)) as $relation => $field) {
            $options = [];

            if ($field['op'] === 'fits' && $field['target'] > 0) {
                $tree = $this->modelTree($field['target']);

                foreach ($tree as $node => $row) {
                    if ($node !== $field['target'] && ! $row['hidden']) {
                        $options[$node] = self::pathIn($tree, $node, $field['target']);
                    }
                }

                asort($options, SORT_NATURAL | SORT_FLAG_CASE);
            }

            $out[$relation] = $field + ['options' => $options];
        }

        return $out;
    }

    /** @param array<int, array{name: string, parent: int}> $tree */
    private static function pathIn(array $tree, int $node, int $root): string
    {
        $names = [];

        for ($at = $node, $guard = 0; $at !== $root && isset($tree[$at]) && $guard < 20; $at = (int) $tree[$at]['parent'], $guard++) {
            array_unshift($names, $tree[$at]['name']);
        }

        return implode(' › ', $names);
    }

    /** @return array<int, string> every node under the root of things, with its name — whether it holds material or not */
    public function modelNames(): array
    {
        $s    = $this->structure();
        $root = $this->modelFields($s->node('lager'))[$s->field('lager_thing')]['target'] ?? 0;

        return $root > 0 ? array_map(static fn (array $node): string => (string) $node['name'], $this->modelTree($root)) : [];
    }

    /**
     * D-1522: the branches that hold no material — with «Material steht in» set, every branch right under the root that is not
     * named and holds no named branch; an empty list leaves nothing out; without it the older list.
     *
     * @return list<int>
     */
    public function notMaterial(): array
    {
        $in = $this->materialIn();

        if ($in === null) {
            $raw = get_option(self::NOT_MATERIAL, []);

            return array_values(array_filter(array_map('absint', is_array($raw) ? $raw : [])));
        }

        $s    = $this->structure();
        $root = $this->modelFields($s->node('lager'))[$s->field('lager_thing')]['target'] ?? 0;

        if ($root === 0 || $in === []) {
            return [];
        }

        $all  = $this->groupTrees[$root] ??= $this->modelTree($root);
        $keep = [];

        foreach ($in as $node) {
            for ($n = $node, $guard = 0; isset($all[$n]) && $guard < 64; $n = $all[$n]['parent'], $guard++) {
                if ($all[$n]['parent'] === $root) {
                    $keep[$n] = true;
                    break;
                }
            }
        }

        return array_values(array_filter(array_keys($all), static fn (int $id): bool => $all[$id]['parent'] === $root && ! isset($keep[$id])));
    }

    /** @return list<int>|null the branches named as holding material (D-1522), null while the setting was never made */
    public function materialIn(): ?array
    {
        $raw = get_option(self::MATERIAL_IN, null);

        return is_array($raw) ? array_values(array_unique(array_filter(array_map('absint', $raw)))) : null;
    }

    /** @return list<int> «Material steht in», or the material root while the setting was never made */
    public function materialRoots(): array
    {
        $s = $this->structure();

        return $this->materialIn() ?? ($s->hasNode('material_root') ? [$s->node('material_root')] : []);
    }

    /**
     * D-1522: the modeller's node chooser over everything under the root, for «Material steht in» — the Lager's own branch left
     * out, the root not pickable.
     */
    public function branchChooser(string $name, int $preselected = 0): string
    {
        $s    = $this->structure();
        $root = $this->modelFields($s->node('lager'))[$s->field('lager_thing')]['target'] ?? 0;

        if ($root === 0) {
            return '';
        }

        $all = $this->groupTrees[$root] ??= $this->modelTree($root);
        $own = $all[$s->node('lager')]['parent'] ?? 0;

        return (string) apply_filters('taxmod_node_chooser', '', array_filter([
            'name'        => $name,
            'root'        => $root,
            'exclude'     => $own > 0 && $own !== $root ? [$own] : [],
            'unpickable'  => [$root],
            'preselected' => $preselected,
        ], static fn (mixed $v): bool => $v !== '' && $v !== 0 && $v !== []) + ['name' => $name, 'root' => $root]);
    }

    /** The names from the root down to a node, «Bauteile ▸ Aktiv ▸ Transistor». */
    public function path(int $node): string
    {
        return implode(' ▸ ', $this->pathNodes($node));
    }

    /** @return array<int, string> node → name from the root down to a node, the root itself left out */
    public function pathNodes(int $node): array
    {
        $tree  = $this->tree();
        $names = [];

        for ($at = $node, $seen = []; isset($tree[$at]) && ! isset($seen[$at]); $at = $tree[$at]['parent']) {
            $seen[$at] = true;
            $names     = [$at => $tree[$at]['name']] + $names;
        }

        // The root itself is «Model» for every thing and says nothing.
        return array_slice($names, 1, null, true);
    }

    /** @return array<int, string> the choices of «Verwendung», empty if it is not configured */
    public function uses(): array
    {
        $s = $this->structure();

        return $s->hasNode('lager_use') ? $this->modelChildren($s->node('lager_use')) : [];
    }

    /**
     * D-1656: «Menge», «Set-Inhalt» and «Kalkulationsausschuss» become one unit-value data element «Menge» and keep every number —
     * each with its material's Lager unit and prefix, «Stück» where the material names none (Stefan 02.12. 21:07). One act in the
     * modeller; `dry_run` writes nothing. After a real run the stock of every material and the findings of {@see consistency()}
     * are compared with before; a difference is thrown, and the act it runs in is rolled back whole.
     *
     * D-1667: a second run, once «Menge» holds unit values, takes the Käufe-«Anzahl» and the Stücklisten-«Anzahl» into the same element,
     * every number as «Stück» (Stefan 03.12.: «Bestandswerte = Stück»). It compares in addition each converted quantity as read, and
     * the computed «Einstandspreis je Stück» of every purchase, before and after.
     *
     * @return array<string, mixed> `mixed`: counts, the act and the comparison
     */
    public function convertQuantities(bool $dryRun, bool $backup = true): array
    {
        $s    = $this->structure();
        $door = ModelDoor::shared();

        if (! method_exists($door, 'convertToUnitValues') || ! $s->hasValue('unit_piece')) {
            throw StockError::fromModel('The modeller cannot convert quantities yet, or the structure names no «Stück» (unit_piece).');
        }

        $piece   = $s->value('unit_piece');
        $parts   = $this->quantityParts();
        $second  = $parts->isAmount($s->field('line_quantity'));
        $owners  = $second
            ? ['purchase_quantity' => 'purchase', 'position_count' => 'bom_position']
            : ['line_quantity' => 'line', 'set_content_quantity' => 'set_content', 'calc_scrap_quantity' => 'calculation_scrap'];
        $allowed = [$piece => true];
        $fields  = [];
        $counts  = [];

        if ($second && ! method_exists($door, 'convertIntoUnitValue')) {
            throw StockError::fromModel('The modeller cannot convert into an existing unit value yet (D-1667).');
        }

        foreach ($owners as $key => $owner) {
            if (! $s->hasField($key) || ! $s->hasNode($owner) || $parts->isAmount($s->field($key))) {
                continue;
            }

            $table    = $this->table($owner);
            $units    = [];
            $prefixes = [];
            $held     = 0;

            foreach ($table->ids() as $record) {
                if ($table->all($record, $s->field($key)) === []) {
                    continue;
                }

                $held++;

                // D-1667: the second run writes «Stück» throughout; only the first followed the material's Lager unit.
                if ($second) {
                    continue;
                }

                $thing = $this->thingOfQuantity($table, $record, $key);
                $unit  = $thing === null ? ['unit' => 0, 'prefix' => 0] : $this->lagerUnitOf($thing);

                if ($unit['unit'] > 0) {
                    $units[$record]          = $unit['unit'];
                    $allowed[$unit['unit']] = true;

                    if ($unit['prefix'] > 0) {
                        $prefixes[$record] = $unit['prefix'];
                    }
                }
            }

            $fields[]     = ['node' => $s->node($owner), 'field' => $s->field($key), 'unit' => $piece, 'units' => $units, 'prefixes' => $prefixes];
            $counts[$key] = ['values' => $held, 'own_unit' => count($units), 'prefix' => count($prefixes)];
        }

        if ($fields === []) {
            throw StockError::fromModel('Every quantity holds unit values already.');
        }

        // A dry run compares nothing: it writes nothing (measured 03.12.: the comparison read the whole book twice).
        $stockBefore = $dryRun ? [] : $this->stockSums();
        $foundBefore = $dryRun ? [] : array_map('count', $this->consistency('2000-01-01'));
        $readBefore  = $dryRun || ! $second ? [] : $this->quantitiesAsRead($owners) + ['landed' => $this->landedPrices()];
        $element     = $second ? (int) ($this->modelFields($s->node('line'))[$s->field('line_quantity')]['target'] ?? 0) : 0;

        if ($second && $element === 0) {
            throw StockError::fromModel('«Menge» names no unit-value element.');
        }

        $answer = $second
            ? $this->modelAsk(fn (): array => $door->convertIntoUnitValue($element, $fields, $dryRun, $backup))
            : $this->modelAsk(fn (): array => $door->convertToUnitValues('Menge', array_keys($allowed), $fields, $dryRun, $backup));
        $report = ['dry_run' => $dryRun, 'fields' => $counts, 'units' => array_keys($allowed)] + ($second ? ['element' => $element] : []) + $answer;

        if ($dryRun || $answer['act'] === 0) {
            return $report;
        }

        $after      = new self();
        $stockAfter = $after->stockSums();
        $foundAfter = array_map('count', $after->consistency('2000-01-01'));
        $readAfter  = $second ? $after->quantitiesAsRead($owners) + ['landed' => $after->landedPrices()] : [];

        // Thrown inside the Verbucher's act (QuantityConversionAbility): the whole conversion is rolled back, nothing stays.
        if ($stockAfter !== $stockBefore || $foundAfter !== $foundBefore) {
            throw StockError::fromModel(sprintf('The stock read after the conversion differs (%d materials, findings %s → %s); nothing was written.',
                count(array_diff_assoc($stockAfter, $stockBefore) + array_diff_assoc($stockBefore, $stockAfter)), json_encode($foundBefore), json_encode($foundAfter)));
        }

        foreach ($readBefore as $what => $values) {
            $differs = array_diff_assoc($values, $readAfter[$what] ?? []) + array_diff_assoc($readAfter[$what] ?? [], $values);

            if ($differs !== []) {
                throw StockError::fromModel(sprintf('«%s» reads differently after the conversion (%d records, e.g. %s); nothing was written.', $what, count($differs), (string) array_key_first($differs)));
            }
        }

        return $report + ['materials' => count($stockAfter), 'stock_equal' => true, 'findings' => $foundAfter]
            + ($second ? ['read_equal' => array_map('count', $readAfter)] : []);
    }

    /**
     * D-1667: each of these quantities as the Lager reads it — record → number — for the comparison before and after a conversion.
     *
     * @param array<string, string> $owners field key → node key
     * @return array<string, array<int, string>>
     */
    private function quantitiesAsRead(array $owners): array
    {
        $s   = $this->structure();
        $out = [];

        foreach ($owners as $key => $owner) {
            if (! $s->hasField($key) || ! $s->hasNode($owner)) {
                continue;
            }

            $table = $this->table($owner);

            foreach ($table->ids() as $record) {
                $value = $table->first($record, $s->field($key));

                if ($value !== null) {
                    $out[$key][$record] = QuantityParts::text((float) $value);
                }
            }
        }

        return $out;
    }

    /**
     * D-1667: the computed «Einstandspreis je Stück» of every purchase — record → amount — which reckons with «Anzahl» (D-1022).
     *
     * @return array<int, string>
     */
    private function landedPrices(): array
    {
        $s = $this->structure();

        if (! $s->hasField('purchase_landed_price')) {
            return [];
        }

        $purchases = $this->table('purchase');
        $money     = $this->purchaseMoney();
        $out       = [];

        foreach ($purchases->ids() as $purchase) {
            $part = $purchases->first($purchase, $s->field('purchase_landed_price'));

            if ($part !== null) {
                $out[$purchase] = (string) ($money->first((int) $part, $s->field('money_amount')) ?? '');
            }
        }

        return $out;
    }

    /**
     * D-1656: the stock of every material, as text rounded to the millionth — what must not change when a quantity changes form.
     *
     * @return array<int, string>
     */
    private function stockSums(): array
    {
        $ledger = $this->ledger();
        $out    = [];

        foreach ($ledger->things() as $thing) {
            $out[$thing] = number_format($ledger->stockOf($thing), 6, '.', '');
        }

        ksort($out);

        return $out;
    }

    /**
     * What in the bookings does not add up, read only (his word 2026-11-30 19:16).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function consistency(string $since): array
    {
        $found = (new \TaxmodStock\Core\Consistency($this->structure(), $this->table('lot'), $this->table('line'), $this->table('transaction'), $this->table('purchase'),
            $this->table('order'), $this->placeFunctions()->with(\TaxmodStock\Core\PlaceFunctions::INBOUND)))->findings($since);
        $found['overbooked'] = $this->withoutPacksInPieces($found['overbooked']);
        // Plan 2.0 B3: taken onto a resource and not put down for a week.
        $old = gmdate('Y-m-d', time() - self::UNDERWAY_DAYS * DAY_IN_SECONDS);
        $found['underway'] = array_values(array_filter($this->underway(), static fn (array $row): bool => $row['since'] !== '' && strcmp($row['since'], $old) < 0));

        // Stage 1.2 step 1: the stored place stock against the book — a finding, never corrected silently.
        if ($this->structure()->hasNode('place_stock') && $this->structure()->hasField('place_stock_lot') && self::nodeAlive($this->structure()->node('place_stock'))) {
            $found['place_stock'] = $this->placeStockDifferences();
        }

        // Lauf 8: a role on a node the model no longer has (e.g. after the way back of a model act) is named, it breaks nothing.
        $found['stale_roles'] = $this->staleRoles();

        // Stefan 29.12.2026: one bare board material per revision, whichever fab it came from.
        $found['board_twice'] = $this->boardsTwice();

        return $found;
    }

    /**
     * Stefan 29.12.2026: the revisions with more than one bare board material — read only; merging stays his call per case.
     *
     * @return list<array{revision: int, boards: list<int>, variant: bool}> variant: bought under other names — an own variant?
     */
    public function boardsTwice(): array
    {
        $s = $this->structure();

        if (! $s->hasNode('bare_board') || ! $s->hasField('bare_board_revision') || ! self::nodeAlive($s->node('bare_board'))) {
            return [];
        }

        $boards = $this->table('bare_board');
        $of     = [];

        foreach ($boards->ids() as $board) {
            $of[(int) $board] = (int) ($boards->first($board, $s->field('bare_board_revision')) ?? 0);
        }

        // The names a board was bought under: its stock records' labels («Leiterplatte <Gerber file>»).
        $names = [];
        $lager = $this->table('lager');

        foreach ($lager->ids() as $record) {
            $thing = (int) ($lager->first($record, $s->field('lager_thing')) ?? 0);

            if (isset($of[$thing])) {
                $names[$thing][] = (string) ($lager->first($record, $s->field('label')) ?? '');
            }
        }

        return \TaxmodStock\Core\BoardsPerRevision::twice($of, $names);
    }

    /** Plan 2.0 B3: what lies on a resource longer than this is a finding — it was taken and not put down. */
    public const UNDERWAY_DAYS = 7;

    /**
     * Plan 2.0 B3 «Zweistufig umbuchen» (provisional): what lies on the resources (place function «Ressource») — per lot and
     * resource the quantity and the day it came there, oldest first. Taking is an «Umbuchen» onto the resource; putting down
     * is {@see putDown()}.
     *
     * @return list<array{lot: int, thing: int, place: int, quantity: float, since: string}>
     */
    public function underway(): array
    {
        $resources = $this->placeFunctions()->with(\TaxmodStock\Core\PlaceFunctions::RESOURCE);

        if ($resources === []) {
            return [];
        }

        $s      = $this->structure();
        $ledger = $this->ledger();
        $held   = array_flip($resources);
        $lines  = $this->table('line');
        $deals  = $this->table('transaction');
        $dayOf  = [];

        foreach ($deals->ids() as $deal) {
            $day = substr((string) ($deals->first($deal, $s->field('transaction_date')) ?? ''), 0, 10);

            foreach (array_map('intval', $deals->all($deal, $s->field('transaction_lines'))) as $line) {
                $at  = (int) $lines->first($line, $s->field('line_location'));
                $lot = (int) $lines->first($line, $s->field('line_lot'));

                if (isset($held[$at]) && (float) $lines->first($line, $s->field('line_quantity')) > 0.0 && strcmp($day, $dayOf[$lot . ':' . $at] ?? '') > 0) {
                    $dayOf[$lot . ':' . $at] = $day;
                }
            }
        }

        $out = [];

        foreach ($ledger->stockByPlace() as $lot => $at) {
            foreach ($at as $place => $quantity) {
                if (isset($held[$place]) && $quantity > 1e-9) {
                    $out[] = ['lot' => (int) $lot, 'thing' => (int) $ledger->thingOf((int) $lot), 'place' => (int) $place, 'quantity' => (float) $quantity, 'since' => $dayOf[$lot . ':' . $place] ?? ''];
                }
            }
        }

        usort($out, static fn (array $a, array $b): int => [$a['since'], $a['lot']] <=> [$b['since'], $b['lot']]);

        return $out;
    }

    /**
     * Plan 2.0 B3: the second step — what a resource carries of a lot put down at its target place, one Vorgang «Umbuchung»;
     * a reservation at the lot goes with it as with every «Umbuchen».
     *
     * @return array<string, mixed>
     */
    public function putDown(int $lot, int $resource, int $target, string $quantity, string $today, string $title): array
    {
        if (! $this->placeFunctions()->is($resource, \TaxmodStock\Core\PlaceFunctions::RESOURCE) || $target <= 0 || $target === $resource) {
            throw StockError::nothingToBook();
        }

        return $this->moveLots([$lot], $resource, $target, $quantity, $today, $title);
    }

    /**
     * The book, built once for the tables it is built from.
     *
     * Review 2026-11-17 (Befund 2): 65 callers built it anew, each over every lot and line. The tables are read once per service
     * and never change, and neither does the book, so the same three tables give the same book.
     */
    public function ledger(): Ledger
    {
        $lots         = $this->table('lot');
        $lines        = $this->table('line');
        $transactions = $this->table('transaction');
        $key          = spl_object_id($lots) . '/' . spl_object_id($lines) . '/' . spl_object_id($transactions);

        if ($this->ledger === null || $this->ledger[0] !== $key) {
            // 2.0 item B5: taking goes by the batches' expiry dates first (FEFO) where lots have them.
            $this->ledger = [$key, (new Ledger($this->structure(), $lots, $lines, $transactions))->expiring($this->expiriesOf($lots))];
        }

        return $this->ledger[1];
    }

    /**
     * D-1644 S3: the ledger of these lots only — their lines and the Vorgänge of those lines, read along the references — for a
     * page that shows a handful of lots. Profiled 02.12. on an order page: its test lots read the whole book (23 620 value
     * rows). The whole {@see ledger()} where the books were read whole already, or the modeller cannot follow references.
     *
     * @param list<int> $lots
     */
    public function ledgerOf(array $lots): Ledger
    {
        $s = $this->structure();

        if ($lots === []) {
            return new Ledger($s, new Table([]), new Table([]), new Table([]));
        }

        if (isset($this->tables[$s->node('lot')], $this->tables[$s->node('line')])) {
            return $this->ledger();
        }

        $lines = $this->modelReferrers($lots, $s->field('line_lot'));

        if ($lines === null) {
            return $this->ledger();
        }

        $deals = $lines === [] ? [] : ($this->modelReferrers($lines, $s->field('transaction_lines')) ?? []);

        $table = $this->recordsOf('lot', $lots);

        return (new Ledger($s, $table, $this->recordsOf('line', $lines), $this->recordsOf('transaction', $deals)))->expiring($this->expiriesOf($table));
    }

    /**
     * The ledger of these lots read along the references — also where the book was read whole for another answer: building the
     * whole ledger costs more than a few reads. Null where the modeller cannot read single records or follow references.
     *
     * @param list<int> $lots
     * @return array{0: Table, 1: Ledger}|null the lots (ascending, as in the whole node) and their ledger
     */
    private function ledgerOnlyOf(array $lots): ?array
    {
        $s    = $this->structure();
        $at   = $s->node('lot');
        $lots = array_values(array_unique(array_filter(array_map('intval', $lots))));
        $lots = $lots === [] ? [] : array_keys(array_filter($this->modelNodesOf($lots), static fn (int|string $of): bool => (int) $of === $at));
        sort($lots);

        if ($lots === []) {
            return [new Table([]), new Ledger($s, new Table([]), new Table([]), new Table([]))];
        }

        $lines = $this->modelReferrers($lots, $s->field('line_lot'));
        $deals = $lines === null || $lines === [] ? [] : $this->modelReferrers($lines, $s->field('transaction_lines'));
        $table = $this->modelRecords($lots);
        $lined = $lines === null ? null : ($lines === [] ? new Table([]) : $this->modelRecords($lines));
        $dealt = $deals === null ? null : ($deals === [] ? new Table([]) : $this->modelRecords($deals));

        if ($table === null || $lined === null || $dealt === null) {
            return null;
        }

        return [$table, (new Ledger($s, $table, $lined, $dealt))->expiring($this->expiriesOf($table))];
    }

    /**
     * D-1644 S3: the material of these lots only — one read of their records, not the whole book. Profiled 02.12. on an order
     * page: pricing a handful of lots built the whole ledger for {@see Ledger::thingOf()}.
     *
     * @param list<int> $lots
     * @return array<int, int> lot → material; a lot that does not exist is left out
     */
    public function thingsOfLots(array $lots): array
    {
        $field = $this->structure()->field('lot_thing');
        $lots  = array_values(array_unique(array_filter(array_map('intval', $lots))));
        $table = $this->recordsOf('lot', $lots);
        $out   = [];

        foreach ($lots as $lot) {
            if ($table->has($lot)) {
                $out[$lot] = (int) $table->first($lot, $field);
            }
        }

        return $out;
    }

    /**
     * D-1644 S3: these lines and the Storno lines that cancel one of them, wherever those are booked — so that
     * {@see Storno::pairedLines()} pairs as over the whole book. The lines as they are where the book was read whole.
     */
    private function withStornoLines(Table $lines): Table
    {
        $s = $this->structure();

        if (! $s->hasField('line_reverses') || isset($this->tables[$s->node('line')])) {
            return $lines;
        }

        $stornos = $this->referringTo($lines->ids(), 'line_reverses', 'line');

        return $stornos === null ? $this->table('line') : $this->recordsOf('line', array_values(array_unique([...$lines->ids(), ...$stornos])));
    }

    /**
     * The goods receipt of these orders only — their records, their purchases, the lots of those, the lines of the lots (with
     * their Storno lines) and the receipt Vorgänge naming the orders — read along the references. Measured 10.12. on
     * «Wareneingang › Bestellt»: one order shown, six whole nodes read (≈ 138 000 value rows, 262 MB, 9,3 s). Null where the
     * modeller cannot follow references, or a node was read whole already: the caller reads whole.
     *
     * @param list<int> $orders
     * @return array{order: Table, purchase: Table, lot: Table, line: Table, transaction: Table}|null
     */
    public function inboundTablesOf(array $orders): ?array
    {
        $s      = $this->structure();
        $orders = $this->ordersAmong($orders);
        // Earth 30.12. (Runde 5): with the orders read whole already (labels('order') on «Angekommen») recordsOf() answered all
        // 2 033 orders for one, and their purchases, lots and lines were read along — only the orders asked for.
        $order  = $this->recordsOf('order', $orders)->only($orders);
        $bought = [];

        foreach ($order->ids() as $id) {
            array_push($bought, ...array_map('intval', $order->all($id, $s->field('order_lines'))));
        }

        $bought = array_values(array_unique(array_filter($bought)));
        $lots   = $this->referringTo($bought, 'lot_purchase', 'lot');
        $lines  = $lots === null ? null : $this->referringTo($lots, 'line_lot', 'line');
        $deals  = ! $s->hasField('transaction_order') ? [] : $this->referringTo($orders, 'transaction_order', 'transaction');

        if ($lots === null || $lines === null || $deals === null) {
            return null;
        }

        $dealTable = $this->recordsOf('transaction', $deals)->only($deals);
        $ofDeals   = [];

        foreach ($dealTable->ids() as $deal) {
            array_push($ofDeals, ...array_map('intval', $dealTable->all($deal, $s->field('transaction_lines'))));
        }

        return [
            'order'       => $order,
            'purchase'    => $this->recordsOf('purchase', $bought),
            'lot'         => $this->recordsOf('lot', $lots),
            'line'        => $this->withStornoLines($this->recordsOf('line', array_values(array_unique(array_filter([...$lines, ...$ofDeals]))))),
            'transaction' => $dealTable,
        ];
    }

    /**
     * Only records of the order node: an id that names nothing, or a record elsewhere, is no order.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public function ordersAmong(array $ids): array
    {
        $ids  = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $node = $this->structure()->node('order');

        return isset($this->tables[$node]) ? array_values(array_filter($ids, fn (int $id): bool => $this->tables[$node]->has($id)))
            : array_keys(array_filter($this->modelNodesOf($ids), static fn (int|string $at): bool => (int) $at === $node));
    }

    /**
     * D-1644 S3: the records whose field `$field` points at one of these — read along the reference, not the whole node. Null
     * where the modeller cannot follow references, or the node holding `$field` was read whole already: the caller reads whole.
     *
     * @param list<int> $records
     * @return list<int>|null
     */
    public function referringTo(array $records, string $field, string $node): ?array
    {
        $s = $this->structure();

        if (isset($this->tables[$s->node($node)])) {
            return null;
        }

        $records = array_values(array_unique(array_filter(array_map('intval', $records))));

        return $records === [] ? [] : $this->modelReferrers($records, $s->field($field));
    }

    /** Stage 1.2 step 3: «0» counts only what lies here (way back without a release). */
    public const AVAILABLE_ORDERED_OPTION = 'taxmod_stock_available_ordered';

    /**
     * Stage 1.2 step 3 (question 4, provisional after the recommendation): available = free + ordered − reserved, without a
     * virtual place. $free is stock − reserved − blocked; what is ordered counts unless the option is «0».
     */
    public function availableOf(float $free, float $ordered): float
    {
        return $free + ((string) get_option(self::AVAILABLE_ORDERED_OPTION, '1') === '0' ? 0.0 : $ordered);
    }

    /**
     * Stage 1.1 «Kachel Bestellt am Material»: what of this material is ordered and not received yet — purchases of an order that
     * is ordered, shipped or delivered, without a lot. Read along the references (purchase, lot, order), not the whole books.
     */
    public function orderedOf(int $thing): float
    {
        $s = $this->structure();

        if ($thing <= 0 || ! $s->hasField('purchase_model') || ! $s->hasField('order_lines')) {
            return 0.0;
        }

        $purchases = $this->referringTo([$thing], 'purchase_model', 'purchase')
            ?? array_values(array_filter($this->table('purchase')->ids(), fn (int $id): bool => (int) $this->table('purchase')->first($id, $s->field('purchase_model')) === $thing));

        if ($purchases === []) {
            return 0.0;
        }

        $lots     = $this->referringTo($purchases, 'lot_purchase', 'lot');
        $lotTable = $lots === null ? $this->table('lot') : $this->recordsOf('lot', $lots);
        $received = [];

        foreach ($lotTable->ids() as $lot) {
            $received[(int) $lotTable->first($lot, $s->field('lot_purchase'))] = true;
        }

        $orderIds = $this->referringTo($purchases, 'order_lines', 'order');
        $orders   = $orderIds === null ? $this->table('order') : $this->recordsOf('order', $orderIds);
        $rows     = $this->recordsOf('purchase', $purchases);
        $mine     = array_flip($purchases);
        $p        = $this->purchasing();
        $sum      = 0.0;

        foreach ($orders->ids() as $order) {
            if (! $p->isOrdered($order, $orders)) {
                continue;
            }

            foreach ($orders->all($order, $s->field('order_lines')) as $purchase) {
                $purchase = (int) $purchase;

                if (isset($mine[$purchase]) && ! isset($received[$purchase])) {
                    $sum += max(0.0, (float) ($rows->first($purchase, $s->field('purchase_quantity')) ?? 0));
                }
            }
        }

        return $sum;
    }

    /**
     * Stage 1.3 «Wo verwendet» (Stefan 22.12., 74ACT00: «wofür habe ich den?»): the parts lists that name this material — each
     * position with its revision, board and project, read along the references (position → revision → board → project).
     *
     * @return list<array{project: int, board: int, revision: int, position: int, count: float}>
     */
    public function whereUsed(int $thing): array
    {
        $s = $this->structure();

        foreach (['bom_position', 'board_revision', 'board', 'project'] as $node) {
            if (! $s->hasNode($node)) {
                return [];
            }
        }

        foreach (\TaxmodStock\Core\ProjectBill::KEYS as $key) {
            if (! $s->hasField($key)) {
                return [];
            }
        }

        $up = function (array $ids, string $field, string $node): array {
            $found = $this->referringTo($ids, $field, $node);

            if ($found !== null) {
                return $found;
            }

            $table = $this->table($node);

            return array_values(array_filter($table->ids(), fn (int $id): bool => array_intersect(array_map('intval', $table->all($id, $this->structure()->field($field))), $ids) !== []));
        };

        $positions = $thing > 0 ? $up([$thing], 'position_part', 'bom_position') : [];

        if ($positions === []) {
            return [];
        }

        $revisions = $up($positions, 'revision_positions', 'board_revision');
        $boards    = $revisions === [] ? [] : $up($revisions, 'board_revisions', 'board');
        $projects  = $boards === [] ? [] : $up($boards, 'project_boards', 'project');
        $children  = function (array $ids, string $node, string $field): array {
            $table = $this->recordsOf($node, $ids);
            $out   = [];

            foreach ($table->ids() as $id) {
                $out[$id] = array_map('intval', $table->all($id, $this->structure()->field($field)));
            }

            return $out;
        };
        $rows   = $this->recordsOf('bom_position', $positions);
        $counts = [];

        foreach ($positions as $position) {
            $count              = $rows->first($position, $s->field('position_count'));
            $counts[$position] = is_numeric($count) ? (float) $count : 0.0;
        }

        return \TaxmodStock\Core\WhereUsed::rows($positions, $children($revisions, 'board_revision', 'revision_positions'), $children($boards, 'board', 'board_revisions'),
            $children($projects, 'project', 'project_boards'), $counts);
    }

    /**
     * D-1644 S3: the ledger of the lots that lie or lay on these places — booked there by a line, or at home there — read along
     * the references. Profiled 03.12. on an order page: the boxes of its orders built the whole book (≈ 58 000 rows). The whole
     * {@see ledger()} where the book was read whole already, or the modeller cannot follow references.
     *
     * @param list<int> $places
     */
    public function ledgerAt(array $places): Ledger
    {
        $s = $this->structure();

        if ($places === [] || isset($this->tables[$s->node('lot')], $this->tables[$s->node('line')]) || ! $s->hasField('line_location')) {
            return $this->ledger();
        }

        // Stage 1.2 step 1: with the switch on «read», the lots at these places and their quantities come from the stored rows.
        if (self::placeStockKept($s) && get_option(self::PLACE_STOCK_OPTION, 'on') === 'read') {
            $rows = $this->referringTo($places, 'place_stock_location', 'place_stock');

            if ($rows !== null) {
                $stored = \TaxmodStock\Core\PlaceStock::stored($s, $this->recordsOf('place_stock', $rows));
                $lots   = array_values(array_unique(array_column($stored, 'lot')));
                // A lot lying here and elsewhere: all its places, so its rest is whole.
                $all    = $this->storedPlaceStock($lots);

                return Ledger::fromStored($s, $this->recordsOf('lot', $lots), $all);
            }
        }

        $lines = $this->referringTo($places, 'line_location', 'line');
        $homes = $this->referringTo($places, 'lot_location', 'lot');

        if ($lines === null || $homes === null) {
            return $this->ledger();
        }

        $book = $this->recordsOf('line', $lines);
        $lots = array_map(static fn (int $line): int => (int) $book->first($line, $s->field('line_lot')), $book->ids());

        return $this->ledgerOf(array_values(array_unique(array_filter([...$lots, ...$homes]))));
    }

    /**
     * D-1644 S3: the Vorgänge whose «Bezug» names one of these, and their lines — read along the references, not both books.
     * Both books where they were read whole already, or the modeller cannot follow references.
     *
     * @param list<int> $references
     * @return array{0: Table, 1: Table} the Vorgänge, their lines
     */
    private function dealsNaming(array $references): array
    {
        $s = $this->structure();

        if (isset($this->tables[$s->node('transaction')], $this->tables[$s->node('line')])) {
            return [$this->table('transaction'), $this->table('line')];
        }

        $deals = $this->modelReferrers(array_values(array_unique(array_map('intval', $references))), $s->field('transaction_reference'));

        if ($deals === null) {
            return [$this->table('transaction'), $this->table('line')];
        }

        $dealTable = $this->recordsOf('transaction', $deals);
        $lineIds   = [];

        foreach ($dealTable->ids() as $deal) {
            foreach ($dealTable->all($deal, $s->field('transaction_lines')) as $line) {
                $lineIds[(int) $line] = true;
            }
        }

        return [$dealTable, $this->recordsOf('line', array_keys($lineIds))];
    }

    /**
     * Only these records of a node — one query, not the whole node (CD-7). Falls back to the whole node if the
     * modeller cannot read single records.
     *
     * @param list<int> $records
     */
    public function recordsOf(string $node, array $records): Table
    {
        if ($records === []) {
            return new Table([]);
        }

        // Stefan 18.12. «preise leer obwohl vorher vorhanden»: a node's table read whole lacks the parts kept at a data element
        // (a calculation's «Stückpreis», «Stundenlohn» … are money records of their element) — use it only when it holds them all.
        $cached = $this->tables[$this->structure()->node($node)] ?? null;

        if ($cached !== null && array_filter($records, static fn ($id): bool => (int) $id > 0 && ! $cached->has((int) $id)) === []) {
            return $cached;
        }

        return $this->modelRecords($records) ?? $cached ?? $this->table($node);
    }

    /** @return array<int, string> record id → its label */
    public function labels(string $node): array
    {
        $table = $this->table($node);
        $field = $this->structure()->field('label');
        $out   = [];

        foreach ($table->ids() as $id) {
            $out[$id] = (string) ($table->first($id, $field) ?? '#' . $id);
        }

        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    /**
     * Stefan 16.11. «keine einstellmöglichkeiten?»: where the lots of these purchases lie now, by place path — one pass over
     * the lots (CD-7).
     *
     * @param list<int> $purchases
     * @return array<int, list<string>> purchase → paths
     */
    public function placesOfPurchases(array $purchases): array
    {
        $s      = $this->structure();
        // R8 load time (G7, Slot 4 26.12.: «Eingebucht» ≈ 0,9 s): the lots of these purchases and their book only, read along the
        // references — not every lot and the whole ledger, also where the book was read whole for another answer of the page:
        // building the whole ledger costs more. Whole where the modeller cannot follow references.
        $named  = $purchases === [] ? [] : $this->modelReferrers(array_values(array_unique(array_map('intval', $purchases))), $s->field('lot_purchase'));
        $scoped = $named === null ? null : $this->ledgerOnlyOf($named);

        if ($scoped !== null) {
            [$lots, $ledger] = $scoped;
        } else {
            $lots   = $this->table('lot');
            $ledger = $this->ledger();
        }

        $paths  = $this->places();
        $wanted = array_flip($purchases);
        $out    = [];

        foreach ($lots->ids() as $lot) {
            $purchase = (int) $lots->first($lot, $s->field('lot_purchase'));

            if (isset($wanted[$purchase])) {
                foreach (array_keys($ledger->placesOf($lot)) as $place) {
                    $out[$purchase][] = (string) ($paths[$place] ?? '#' . $place);
                }
            }
        }

        return array_map(static fn (array $p): array => array_values(array_unique($p)), $out);
    }

    /**
     * The goods receipt's proposal per purchase of the order, and why a purchase is locked.
     *
     * @return array<int, array{lock: string|null, model: int|null, proposal: ReceiptChoice|null}>
     */
    public function receiptPlan(int $order): array
    {
        $s = $this->structure();

        $orders = $this->table('order');

        return (new ReceiptPlan($s))->of($order, $orders, $this->table('purchase'), $this->receivedAmong(array_map('intval', $orders->all($order, $s->field('order_lines')))), NotStocked::purchases($s, $this->table('purchase')));
    }

    /**
     * W1-01 (D-1036 instead of D-1009): the Stornos of goods receipts as {@see \TaxmodStock\Core\ReceiptReversal::reverseFree()}
     * planned them — per order one Vorgang «Wareneingang» cancelling its receipt lines, then the order's new status. One
     * {@see Bookings} for all, so the references of several orders stay apart.
     *
     * @param array<int, array{rows: list<array{lot: int, place: int|null, quantity: string, reverses: int}>, status: array<string, mixed>}> $plans order → plan
     * @return list<array<string, mixed>>
     */
    public function receiptStornos(array $plans, string $now, string $who): array
    {
        $bookings = $this->bookings($now);
        $changes  = [];

        foreach ($plans as $order => $plan) {
            if ($plan['rows'] !== []) {
                // Who stands in the name, when in the Vorgang's date: «Beschreibung» need not be a field of the Vorgänge
                // (source-pack-check keeps it on the lots, where the pack mark of D-1646 is read).
                /* translators: 1: record id of the order, 2: who took it back */
                $title   = sprintf(__('Cancellation goods in #%1$s (%2$s)', 'taxmod-stock'), $order, $who);
                $changes = [...$changes, ...$bookings->cancelReceipt($plan['rows'], (int) $order, $title, '')];
            }

            $changes[] = $plan['status'];
        }

        return $changes;
    }

    /** @return array<int, true> purchases some lot already names (D-956) and no Storno took back (W1-01) */
    public function receivedPurchases(): array
    {
        $lots  = $this->table('lot');
        $lines = $this->table('line');

        // Measured 2026-11-18 on «Eingebucht»: asked once per order row, and each time every lot was walked — 38 % of the page.
        // Held for the tables it was read from; a write brings new tables and with them a new answer.
        if ($this->received === null || $this->received[0] !== $lots || $this->received[2] !== $lines) {
            $this->received = [$lots, Ledger::receivedPurchases($this->structure(), $lots, $lines), $lines];
        }

        return $this->received[1];
    }

    /**
     * Load time 11.12. (WE-Bestellung 7,7 s live; profile: receivedPurchases read every lot and line, ≈ 140 000 values, 27 %):
     * which of these purchases a lot names, read along the references — their lots, the lines of those lots and the Stornos of
     * those lines. The whole answer of {@see self::receivedPurchases()} where the book was read whole already.
     *
     * @param list<int> $purchases
     * @return array<int, true>
     */
    public function receivedAmong(array $purchases): array
    {
        $purchases = array_values(array_unique(array_filter(array_map('intval', $purchases))));
        $s         = $this->structure();
        $whole     = fn (): array => array_intersect_key($this->receivedPurchases(), array_flip($purchases));

        if ($purchases === [] || ! $s->hasField('line_lot')) {
            return $purchases === [] ? [] : $whole();
        }

        $lots = $this->referringTo($purchases, 'lot_purchase', 'lot');
        if ($lots === null) {
            return $whole();
        }
        if ($lots === []) {
            return [];
        }

        $lines = $this->referringTo($lots, 'line_lot', 'line');
        if ($lines === null) {
            return $whole();
        }

        $back = $lines !== [] && $s->hasField('line_reverses') ? $this->referringTo($lines, 'line_reverses', 'line') : [];
        if ($back === null) {
            return $whole();
        }

        $lotTable  = $this->modelRecords($lots);
        $all       = array_values(array_unique([...$lines, ...$back]));
        $lineTable = $all === [] ? new Table([]) : $this->modelRecords($all);

        if ($lotTable === null || $lineTable === null) {
            return $whole();
        }

        return array_intersect_key(Ledger::receivedPurchases($s, $lotTable, $lineTable), array_flip($purchases));
    }

    /**
     * Writes a change list built by the core in one call, all or nothing.
     *
     * @param list<array<string, mixed>> $changes
     * @return array<string, mixed> the modeller's answer
     */
    public function write(array $changes): array
    {
        return $this->modelWrite($changes);
    }

    public function viewSettings(): ViewSettings
    {
        $raw = get_option(self::VIEWS, []);

        return ViewSettings::fromArray(is_array($raw) ? $raw : []);
    }

    public function inboundSince(): string
    {
        $since = (string) get_option(self::INBOUND_SINCE, self::INBOUND_SINCE_DEFAULT);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) === 1 ? $since : self::INBOUND_SINCE_DEFAULT;
    }

    public function inboundArchiveDays(): int
    {
        $days = (int) get_option(self::INBOUND_ARCHIVE_DAYS, self::INBOUND_ARCHIVE_DAYS_DEFAULT);

        return $days > 0 ? $days : self::INBOUND_ARCHIVE_DAYS_DEFAULT;
    }

    /** Koordinator 28.12.: the VAT rate in percent (setting, 19 unless changed). */
    public function vatRate(): float
    {
        $rate = get_option(self::VAT, self::VAT_DEFAULT);

        return is_numeric($rate) && (float) $rate >= 0.0 ? (float) $rate : self::VAT_DEFAULT;
    }

    /**
     * Prüftor 28.12. (no rule by a shop's name): whether a price comes without VAT — as the offer says itself (`net` of the
     * shop module), else as ticked at the firm («Nettopreise»); without either it is a final price.
     */
    public function quotesNet(int $firm, mixed $said): bool
    {
        return is_bool($said) ? $said : ($this->shopShipping()[$firm]['net'] ?? false) === true;
    }

    /** The factor turning a price into a cost price with tax: 1 for a final price, 1 + VAT for a net one. */
    public function grossFactor(int $firm, mixed $said): float
    {
        return $this->quotesNet($firm, $said) ? 1.0 + $this->vatRate() / 100 : 1.0;
    }

    /** Stefan 28.12.: the days a stored price stays fresh (setting, default as the read carts' 14). */
    public function priceDays(): int
    {
        $days = (int) get_option(self::PRICE_DAYS, self::PRICE_DAYS_DEFAULT);

        return $days > 0 ? $days : self::PRICE_DAYS_DEFAULT;
    }

    /** D-1320 ergänzt, his words 2026-11-15 «nach nem monat geht er nach archiviert»: a setting, 30 days unless changed. */
    public function demandArchiveDays(): int
    {
        $days = (int) get_option(self::DEMAND_ARCHIVE_DAYS, self::INBOUND_ARCHIVE_DAYS_DEFAULT);

        return $days > 0 ? $days : self::INBOUND_ARCHIVE_DAYS_DEFAULT;
    }

    /** D-1375: the share above the last purchase from which the Wareneingang warns, a Lager setting. */
    public function priceWarnPercent(): int
    {
        $percent = (int) get_option(self::PRICE_WARN_PERCENT, \TaxmodStock\Core\PriceCheck::DEFAULT_PERCENT);

        return $percent > 0 ? $percent : \TaxmodStock\Core\PriceCheck::DEFAULT_PERCENT;
    }

    public function inboundArchive(string $today): InboundArchive
    {
        return new InboundArchive($this->inboundSince(), $this->inboundArchiveDays(), $today);
    }

    /** D-1303: the place finished boards come in; 0 while none is set or it is gone. */
    /** D-1440: «Lagerort Wareneingang», 0 while none is set — a place is never guessed. */
    public function receiptInbound(): int
    {
        // D-1528 (W6): a place with the function «Wareneingang» (D-1544: the place's own) comes first; the setting stays as the fallback until it is emptied.
        $inbound = $this->placesFor(PlaceFunctions::INBOUND);

        if ($inbound !== []) {
            return $inbound[0];
        }

        $place = absint(get_option(self::RECEIPT_INBOUND, 0));

        return $place > 0 && $this->table('location')->has($place) ? $place : 0;
    }

    public function productionInbound(): int
    {
        $place = absint(get_option(self::PRODUCTION_INBOUND, 0));

        return $place > 0 && $this->table('location')->has($place) ? $place : 0;
    }

    /**
     * D-1303: the stage of each lot, as the value id; 0 where it has none.
     *
     * @param list<int> $lots
     * @return array<int, int>
     */
    public function lotStages(array $lots): array
    {
        $s = $this->structure();

        if (! $s->hasField('lot_stage')) {
            throw StockError::notConfigured('fields.lot_stage');
        }

        $table = $this->table('lot');
        $out   = [];

        foreach ($lots as $lot) {
            $out[$lot] = $table->has($lot) ? (int) $table->first($lot, $s->field('lot_stage')) : 0;
        }

        return $out;
    }

    /**
     * D-1303: every lot lying at the place and the places in it, with its stage, material and quantity there — the
     * production's receipt line per stage. One ledger.
     *
     * @return array<int, array{stage: int, thing: int, quantity: float}>
     */
    public function lotStagesAt(int $place): array
    {
        if (! $this->table('location')->has($place)) {
            throw StockError::notALocation($place);
        }

        $ledger = $this->ledger();
        $inside = array_flip($this->locationTree()->withAllBelow($place));
        $here   = [];

        foreach ($ledger->stockByPlace() as $lot => $at) {
            $quantity = array_sum(array_intersect_key($at, $inside));

            if ($quantity > 0.0) {
                $here[$lot] = $quantity;
            }
        }

        $stages = $here === [] ? [] : $this->lotStages(array_keys($here));
        $out    = [];

        foreach ($here as $lot => $quantity) {
            $out[$lot] = ['stage' => $stages[$lot] ?? 0, 'thing' => (int) $ledger->thingOf($lot), 'quantity' => $quantity];
        }

        return $out;
    }

    /**
     * D-1303: sets the stage of these lots, one act; a stage outside the configured ones is refused.
     *
     * @param list<int> $lots
     * @return array<string, mixed> the modeller's answer
     */
    public function setLotStage(array $lots, int $stage): array
    {
        $s      = $this->structure();
        $stages = array_map($s->value(...), array_values(array_filter(Structure::STAGES, $s->hasValue(...))));

        if (! $s->hasField('lot_stage')) {
            throw StockError::notConfigured('fields.lot_stage');
        }

        if (! in_array($stage, $stages, true)) {
            throw StockError::notAStage($stage);
        }

        $table   = $this->table('lot');
        $changes = [];

        foreach ($lots as $lot) {
            if (! $table->has($lot)) {
                throw StockError::unknownLot($lot);
            }

            $changes[] = ['op' => 'set_values', 'record' => $lot, 'values' => [(string) $s->field('lot_stage') => (string) $stage]];
        }

        return $changes === [] ? [] : $this->modelWrite($changes);
    }

    /**
     * D-1111 place from the option; D-1259 the tested groups, each with the property own or inherited.
     *
     * @param list<int>|null $nodes the groups asked about; null for every group of the material tree
     */
    public function testSettings(?array $nodes = null): TestSettings
    {
        $raw    = get_option(self::TESTS, []);
        $tested = array_keys(array_filter($this->groupProperty(self::TEST_PROPERTY, $nodes), static fn (bool|int|null $on): bool => $on === true));

        return TestSettings::fromArray(['branches' => $tested, 'place' => is_array($raw) ? ($raw['place'] ?? null) : null]);
    }

    /**
     * D-1541: the test rules, read once per request (CD-7); none while the model has no node «Testregeln» or the modeller
     * no rule book.
     */
    public function testRules(): TestRules
    {
        if ($this->testRules !== null) {
            return $this->testRules;
        }

        $s = $this->structure();

        if (! TestRules::isConfigured($s) || ! $this->modelKnowsRules()) {
            return $this->testRules = TestRules::none();
        }

        return $this->testRules = TestRules::fromTables($s, $this->table('test_rule'), $s->hasNode('test_rule_filter') ? $this->table('test_rule_filter') : null);
    }

    /**
     * Whether each material needs a test after the goods receipt. D-1541: a test rule holds — the default is «kein Test».
     * Until the first rule exists D-1259's group property «Test nach Wareneingang» still decides, so nothing tested today stops
     * being tested between the new node and the carry-over of the groups.
     *
     * ```mermaid
     * flowchart LR
     *   M["material"] --> R{"test rules exist?"}
     *   R -->|yes| B["ModelDoor::firstRule: a rule holds → Test nötig"]
     *   R -->|no| G["group property D-1259"]
     * ```
     *
     * @param list<int> $things
     * @return array<int, bool> material → Test nötig
     */
    public function testRequired(array $things): array
    {
        $things = array_values(array_unique(array_filter(array_map('intval', $things))));

        if ($things === []) {
            return [];
        }

        $nodes   = $this->modelNodesOf($things);
        $rules   = $this->testRules();
        $parents = $this->groupParents();
        $out     = [];

        if ($rules->isEmpty()) {
            $settings = $this->testSettings(array_values($nodes));

            foreach ($things as $thing) {
                $out[$thing] = isset($nodes[$thing]) && $settings->covers((int) $nodes[$thing], $parents);
            }

            return $out;
        }

        return $this->rulesHold(array_combine($things, array_map(static fn (int $thing): array => [$thing], $things)), $nodes, $rules, $parents);
    }

    /**
     * D-1552: per lot — a filter reads the values of the material, the lot, the lot's purchase and the process that made the lot,
     * each field by its own relation id, so «Art» only says where the person chose the field. Before the first rule the
     * group property decides as in {@see self::testRequired()}.
     *
     * @param list<int> $lots
     * @return array<int, bool> lot → Test nötig
     */
    public function testRequiredForLots(array $lots): array
    {
        $lots   = array_values(array_unique(array_filter(array_map('intval', $lots))));
        $ledger = $this->ledger();
        $thingOf = [];

        foreach ($lots as $lot) {
            $thingOf[$lot] = (int) $ledger->thingOf($lot);
        }

        $rules = $this->testRules();

        if ($rules->isEmpty() || $rules->fields() === []) {
            $byThing = $this->testRequired(array_values(array_filter($thingOf)));

            return array_map(static fn (int $thing): bool => $byThing[$thing] ?? false, $thingOf);
        }

        $s        = $this->structure();
        $lotTable = $this->table('lot');
        $made     = $this->processesOf($lots);
        $subjects = [];

        foreach ($thingOf as $lot => $thing) {
            $purchase        = $s->hasField('lot_purchase') ? (int) $lotTable->first($lot, $s->field('lot_purchase')) : 0;
            $subjects[$lot]  = array_values(array_filter([$thing, $lot, $purchase, $made[$lot] ?? 0]));
        }

        return $this->rulesHold($subjects, $this->modelNodesOf(array_values(array_filter($thingOf))), $rules, $this->groupParents());
    }

    /**
     * The process that made each lot: the first transaction with a line on it (D-1552 «Woher komme ich?»).
     *
     * @param list<int> $lots
     * @return array<int, int> lot → transaction
     */
    private function processesOf(array $lots): array
    {
        $s = $this->structure();

        if ($lots === [] || ! $s->hasField('transaction_lines') || ! $s->hasField('line_lot')) {
            return [];
        }

        $wanted = array_flip($lots);
        $lines  = $this->table('line');
        $deals  = $this->table('transaction');
        $out    = [];
        $ids    = $deals->ids();
        sort($ids);

        foreach ($ids as $deal) {
            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $lot = (int) $lines->first((int) $line, $s->field('line_lot'));

                if (isset($wanted[$lot]) && ! isset($out[$lot])) {
                    $out[$lot] = (int) $deal;
                }
            }

            // Ids rise with time, so the first transaction found is a lot's first: once every lot has one, the rest is not read.
            if (count($out) === count($wanted)) {
                break;
            }
        }

        return $out;
    }

    /**
     * Whether a rule holds for each subject: its first record is the material (the node that counts), every record's values
     * count for the filters — read in one go (CD-7).
     *
     * @param array<int, list<int>> $subjects key → records, the material first
     * @param array<int, int>       $nodes    material → node
     * @param array<int, int>       $parents
     * @return array<int, bool>
     */
    private function rulesHold(array $subjects, array $nodes, TestRules $rules, array $parents): array
    {
        $fields = $rules->fields();
        $all    = array_values(array_unique(array_merge([], ...array_values($subjects))));
        $values = $fields === [] || $all === [] ? null : $this->modelRecords($all);
        $out    = [];

        foreach ($subjects as $key => $records) {
            $own = [];

            foreach ($fields as $field) {
                $own[$field] = [];

                foreach ($records as $record) {
                    array_push($own[$field], ...array_map('strval', $values?->all($record, $field) ?? []));
                }
            }

            $thing     = (int) ($records[0] ?? 0);
            $out[$key] = $thing > 0 && $this->modelFirstRule($rules->holding(), TestRules::context($nodes[$thing] ?? null, $parents), $own) !== null;
        }

        return $out;
    }

    /**
     * D-972 the place for purchases without material from the option; D-1259 the place of each group, own or inherited.
     *
     * @param list<int>|null $nodes the groups asked about; null for every group of the material tree
     */
    public function locationSettings(?array $nodes = null): LocationSettings
    {
        $raw    = get_option(self::LOCATIONS, []);
        $places = array_filter($this->groupProperty(self::PLACE_PROPERTY, $nodes), static fn (bool|int|null $place): bool => is_int($place) && $place > 0);

        return LocationSettings::fromArray(['branches' => $places, 'unreferenced' => is_array($raw) ? ($raw['unreferenced'] ?? null) : null]);
    }

    /**
     * D-1259: a group property for every group of material, resolved by the modeller in one read.
     *
     * @param list<int>|null $nodes the groups asked about; null for every group of the material tree
     * @return array<int, bool|int|null> node → value, own or inherited
     */
    public function groupProperty(string $key, ?array $nodes = null): array
    {
        if ($nodes !== null) {
            return $this->modelProperties(array_values(array_unique(array_filter($nodes))), $key);
        }

        return $this->groupProperties[$key] ??= $this->modelProperties(array_keys($this->tree()), $key);
    }

    /** @var array<int, int> material → its Bauform, 0 for none; filled by {@see rememberForms()} */
    private array $forms = [];

    /** The name of a material's Bauform («DIP-14»), empty without one. */
    public function formNameOf(int $thing): string
    {
        if ($thing <= 0) {
            return '';
        }

        $this->rememberForms([$thing]);
        $form = $this->forms[$thing] ?? 0;

        return $form > 0 ? (string) ($this->formTree()[$form]['name'] ?? '') : '';
    }

    /**
     * The Bauform of these materials, for {@see labelRule()}: groups already read answer from memory, the rest in one read
     * of just these records. A list of lots from many groups asked each group whole for it — one read and the whole group in
     * memory per group on the page (CD-7; as {@see recordLabels()} names them, D-1195).
     *
     * @param list<int>            $things
     * @param array<int, int>|null $nodes D-1644 S3: material → its group where the caller knows it, so the whole materials are not built
     */
    public function rememberForms(array $things, ?array $nodes = null): void
    {
        $s       = $this->structure();
        $missing = array_values(array_diff(array_unique(array_map('intval', $things)), array_keys($this->forms)));
        if ($missing === []) {
            return;
        }
        $field = $s->hasField('thing_form') ? $s->field('thing_form') : 0;
        $rest  = [];
        foreach ($missing as $thing) {
            $node = $field <= 0 ? null : ($nodes === null ? $this->things()->nodeOf($thing) : ($nodes[$thing] ?? null));
            // As in {@see recordLabels()}: a scoped view holds only its own material's row of a node (D-1381).
            if ($node !== null && isset($this->tables[$node]) && $this->tables[$node]->has($thing)) {
                $this->forms[$thing] = (int) $this->tables[$node]->first($thing, $field);
            } elseif ($node !== null) {
                $rest[] = $thing;
            } else {
                $this->forms[$thing] = 0;
            }
        }
        $read = $rest === [] ? null : $this->modelRecords($rest);
        foreach ($rest as $thing) {
            $this->forms[$thing] = (int) $read?->first($thing, $field);
        }
    }

    /**
     * D-1291: the modeller's words for these fields of these records — a price with its unit — in one run.
     *
     * @param list<int>    $records
     * @param list<string> $fields structure keys
     * @return array<string, array<int, string>> structure key → record id → word
     */
    public function fieldWords(array $records, array $fields): array
    {
        $s   = $this->structure();
        $ids = [];
        foreach ($fields as $key) {
            if ($s->hasField($key)) {
                $ids[$key] = $s->field($key);
            }
        }
        $words = $this->modelFieldWords($records, array_values($ids));
        $out   = [];
        foreach ($ids as $key => $relation) {
            $out[$key] = array_map('strval', array_filter($words[$relation] ?? [], static fn (mixed $w): bool => trim((string) $w) !== ''));
        }

        return $out;
    }

    /** D-1284: the root of the Bauformen — the node the structure's Bauform field points to; 0 where none is named. */
    public function formRoot(): int
    {
        $s = $this->structure();

        return $this->formRoot ??= $s->hasField('thing_form') ? $this->modelTargetOf($s->field('thing_form')) : 0;
    }

    /**
     * D-1284: the Bauformen as a tree, for the form that sets their labels.
     *
     * @return array<int, array{name: string, parent: int, class: string, hidden: bool}>
     */
    public function formTree(): array
    {
        $root = $this->formRoot();

        return $this->formTree ??= $root > 0 ? $this->modelTree($root) : [];
    }

    /** D-1259: the value set at this group itself, null when it inherits — what its form shows, so saving keeps it. */
    public function ownGroupProperty(int $group, string $key): bool|int|null
    {
        return $this->modelOwnProperties([$group], $key)[$group] ?? null;
    }

    /**
     * D-1259, once: the branch rows the Grundeinstellungen held (branch → place, tested branches) become the groups' own
     * properties. Each row leaves the option as soon as it is written, an emptied option is deleted, so a second run finds
     * nothing. A row that cannot be written stays and is tried again; its failure is logged once, not on every page.
     */
    public function moveBranchSettingsToGroups(): void
    {
        $moves = [
            self::LOCATIONS => [self::PLACE_PROPERTY, static fn (int|string $node, mixed $place): array => [(int) $node, (int) $place]],
            self::TESTS     => [self::TEST_PROPERTY, static fn (int|string $key, mixed $node): array => [(int) $node, true]],
        ];

        foreach ($moves as $option => [$key, $row]) {
            $raw = get_option($option, []);

            if (! is_array($raw) || ! is_array($raw['branches'] ?? null)) {
                continue;
            }

            foreach ($raw['branches'] as $at => $value) {
                [$node, $set] = $row($at, $value);

                try {
                    $node > 0 && $set !== 0 ? $this->setGroupProperty($node, $key, $set) : null;
                } catch (StockError $error) {
                    $this->logMoveFailureOnce($option . ':' . $at, $error);
                    continue;
                }

                unset($raw['branches'][$at]);
                $this->storeOrDelete($option, $raw);
            }

            $raw['branches'] === [] ? $this->storeOrDelete($option, $raw) : null;
        }
    }

    /** @param array<string, mixed> $raw */
    private function storeOrDelete(string $option, array $raw): void
    {
        if ($raw['branches'] === []) {
            unset($raw['branches']);
        }

        $raw === [] ? delete_option($option) : update_option($option, $raw, false);
    }

    private function logMoveFailureOnce(string $row, StockError $error): void
    {
        $logged = (array) get_option(self::BRANCH_MOVE_FAILURES, []);

        if (in_array($row, $logged, true)) {
            return;
        }

        error_log('taxmod-stock D-1259: branch row ' . $row . ' not moved to its group: ' . $error->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a once-only operator note.
        update_option(self::BRANCH_MOVE_FAILURES, [...$logged, $row], false);
    }

    /** D-1259: set a group's own value; null lets it inherit again. */
    public function setGroupProperty(int $node, string $key, bool|int|null $value): void
    {
        $this->modelSetProperty($node, $key, $value);
        unset($this->groupProperties[$key]);
    }

    /**
     * D-1360: the Standard-Lagerorte of some materials, in their order, in one read.
     *
     * @param list<int> $things
     * @return array<int, list<int>> material → places; a material without any is left out
     */
    public function standardPlaces(array $things): array
    {
        $s = $this->structure();

        if ($things === [] || ! $s->hasField('lager_location')) {
            return [];
        }

        $lager = $this->table('lager');
        $all   = $this->things();
        $out   = [];

        foreach (array_unique($things) as $thing) {
            $record = $all->lagerOf($thing);
            $places = $record === null ? [] : array_values(array_filter(array_map('intval', $lager->all($record, $s->field('lager_location')))));

            if ($places !== []) {
                $out[$thing] = $places;
            }
        }

        return $out;
    }

    /**
     * D-972: the place proposed for each purchase of the plan — the thing's own Standard-Lagerort, else its group's (D-1259).
     * D-1111: «Lagerort für Test» instead, where the lot will wait for its test (D-1002); a place saved with «Zuordnung
     * speichern» is his own choice and stays — unless it is the group's proposal and the material got a place since (D-1361).
     *
     * @param array<int, array{lock: string|null, model: int|null, proposal: ReceiptChoice|null}> $plan
     * @return array<int, int> purchase → location record
     */
    public function receiptLocations(array $plan): array
    {
        $s        = $this->structure();
        $models   = array_values(array_unique(array_filter(array_column($plan, 'model'))));
        $nodes    = $this->modelNodesOf($models);
        $settings = $this->locationSettings(array_values($nodes));
        // D-1259: every group carries its place already resolved, so the nearest one is its own.
        $rules    = new LocationRules($settings->branches, array_map(static fn (int $place): array => [], $settings->branches), $settings->unreferenced, $s->value('location_default'));
        $lager    = $this->table('lager');
        $out      = [];
        $planned  = $this->plannedPlaces();
        // D-1503: the test place inside the goods receipt, else D-1111's «Lagerort für Test» (none when it is no place any
        // more); D-1541: what a test rule asks for, read only when there is a test place.
        $testAt   = $this->receiptTestPlace($this->testSettings([]));
        $required = $testAt !== null ? $this->testRequired($models) : [];
        $queue    = new TestQueue($s);

        foreach ($plan as $purchase => $row) {
            $thing  = $row['model'];
            $record = $thing === null ? null : $this->lagerRecordOf($thing);
            $own    = $record !== null && $s->hasField('lager_location') ? (int) $lager->first($record, $s->field('lager_location')) : 0;
            $node   = $thing === null ? null : ($nodes[$thing] ?? 0);
            $usual  = $rules->propose($own > 0 ? $own : null, $node);

            // The lot is made by this receipt, so it has no condition yet: '' — new goods would carry «neu» (D-1002).
            $proposed = $queue->receiptPlace($usual, $thing !== null && ($required[$thing] ?? false), '', $testAt);
            // D-1361: a saved place is his choice and stays — unless it is only what the group proposed before the material
            // had a place of its own (his report 2026-11-14: «übernimmt er immer noch nicht den Lagerort … im Material»).
            $before   = $own > 0 ? $rules->propose(null, $node) : null;
            $out[$purchase] = isset($planned[$purchase]) && ! ($own > 0 && $planned[$purchase] === $before) ? $planned[$purchase] : $proposed;
        }

        // Stefan 07.12. «beim Wareneingang … direkt in die Projektbox umleiten»: a purchase wanted for a Bezug that has a box
        // (the module of the Bezug names it) is proposed into that box — unless he saved a place for it, or it waits for a test.
        foreach ($this->wantedFor(array_keys($plan)) as $purchase => $reference) {
            $box = (int) apply_filters('taxmod_stock_reference_box', 0, $reference);

            if ($box > 0 && ! isset($planned[$purchase]) && ($testAt === null || $out[$purchase] !== $testAt) && $this->table('location')->has($box)) {
                $out[$purchase] = $box;
            }
        }

        return $out;
    }

    /**
     * The places chosen with «Zuordnung speichern» before anything is booked (his report 2026-11-01: «er speichert nicht den
     * lagerort»). Working state of the receipt form, not a fact of the model: it goes once the purchase is booked.
     *
     * @return array<int, int> purchase id → place id
     */
    public function plannedPlaces(): array
    {
        $raw = get_option(self::PLANNED_PLACES, []);

        return is_array($raw) ? array_filter(array_map('intval', $raw), static fn (int $place): bool => $place > 0) : [];
    }

    /** @param array<int, int> $places purchase id → place id; 0 forgets the purchase's place */
    public function planPlaces(array $places): void
    {
        $known = $this->table('location');
        $all   = $this->plannedPlaces();

        foreach ($places as $purchase => $place) {
            if ($place > 0 && $known->has($place)) {
                $all[$purchase] = $place;
            } else {
                unset($all[$purchase]);
            }
        }

        update_option(self::PLANNED_PLACES, $all, false);
    }

    /**
     * @param list<InventoryRow> $rows
     * @return array<string, mixed>
     */
    public function bookInventory(array $rows, string $today, string $title): array
    {
        if ($rows === []) {
            throw StockError::nothingToBook();
        }

        $this->checkThings(array_values(array_filter(array_map(static fn (InventoryRow $r): ?int => $r->thing, $rows))));
        $this->checkGroups(array_values(array_filter(array_map(static fn (InventoryRow $r): ?NewThing => $r->new, $rows))));

        // The name of a row only labels its lot and line: an existing thing lends its own, a new one is named as typed.
        $labels = $this->recordLabels(array_values(array_filter(array_map(static fn (InventoryRow $r): ?int => $r->thing, $rows))));
        $named  = array_map(
            static fn (InventoryRow $r): InventoryRow => new InventoryRow(
                $r->thing,
                $r->new,
                $r->new?->name ?? ($labels[(int) $r->thing] ?? ''),
                $r->quantity,
                $r->value,
                $r->note,
                $r->total,
                $r->unit
            ),
            $rows
        );

        $result = $this->modelWrite(($this->bookings($today))->inventory($named, $title));
        $this->bookedIn(array_map(static fn (InventoryRow $r): ?int => (float) $r->quantity > 0 ? $r->thing : null, $rows));

        return $result;
    }

    /**
     * D-1649: the value per piece offered for this material — the mean over its lots that have one, in the reference currency.
     */
    public function priceSuggestion(int $thing): ?PriceSuggestion
    {
        $s     = $this->structure();
        $lots  = $this->table('lot');
        $parts = [];

        foreach ($this->ledger()->lotsOf($thing) as $lot) {
            $parts[$lot] = (int) ($lots->first($lot, $s->field('lot_value')) ?? 0);
        }

        $inEuro = (new InboundService($this))->inEuro(array_values(array_filter($parts)));

        return PriceSuggestion::of(array_map(static fn (int $part): ?float => $inEuro[$part] ?? null, $parts));
    }

    /**
     * Etappe 1.2 Weg A, data step: the set lots get the values D-1381 meant — head 0, each piece the purchase's total over all pieces
     * of the set — in «Wert eingegeben», as one act (undo_act takes it back). dry_run writes nothing and lists what would change.
     * Found 22.12.: the purchase's price of «1 St» (one set) reached every piece. Mind the order: it only shows in «Wert je Stück»
     * once the model reads «Wert eingegeben» first (Weg A step 1, Stefan's card).
     *
     * @return array{fits: bool, written: bool, changes: list<array{lot: int, head: int, role: string, old: ?float, new: float}>, act?: mixed}
     */
    public function repairSetValues(bool $dryRun = true): array
    {
        $s = $this->structure();

        if (! $s->hasField('lot_from_set') || ! $s->hasField('lot_value_entered')) {
            throw StockError::fromModel('The model names no «aus Set» or no «Wert eingegeben» on the lot.');
        }

        $lots      = $this->table('lot');
        $lines     = $this->table('line');
        $purchases = $this->table('purchase');
        $entered   = $s->lotValueInput();
        $parts     = [];
        $heads     = [];

        foreach ($lots->ids() as $lot) {
            $head = (int) ($lots->first($lot, $s->field('lot_from_set')) ?? 0);

            if ($head > 0 && $head !== $lot) {
                $parts[$lot] = ['head' => $head, 'pieces' => 0.0, 'entered' => null];
                $heads[$head] = ['purchase' => (int) ($lots->first($head, $s->field('lot_purchase')) ?? 0), 'entered' => null];
            }
        }

        $first = [];

        foreach ($lines->ids() as $line) {
            $lot = (int) $lines->first($line, $s->field('line_lot'));

            if (isset($parts[$lot]) && (! isset($first[$lot]) || $line < $first[$lot])) {
                $first[$lot]           = $line;
                $parts[$lot]['pieces'] = max(0.0, (float) $lines->first($line, $s->field('line_quantity')));
            }
        }

        $moneyIds = [];

        foreach (array_keys($parts + $heads) as $lot) {
            $moneyIds[$lot] = (int) ($lots->first($lot, $entered) ?? 0);
        }

        $totals = [];
        $price  = [];

        foreach ($heads as $row) {
            $part = $purchases->first($row['purchase'], $s->field('purchase_landed_price')) ?? $purchases->first($row['purchase'], $s->field('purchase_unit_price'));
            $price[$row['purchase']] = (int) ($part ?? 0);
        }

        $money = $this->moneyParts(array_values(array_filter([...$moneyIds, ...$price])));
        $read  = static function (int $part) use ($money, $s): ?float {
            $amount = $part > 0 ? $money->first($part, $s->field('money_amount')) : null;

            return is_numeric($amount) ? (float) $amount : null;
        };

        foreach ($heads as $head => $row) {
            $heads[$head]['entered'] = $read($moneyIds[$head] ?? 0);
            $amount                  = $read($price[$row['purchase']] ?? 0);
            $count                   = (float) ($purchases->first($row['purchase'], $s->field('purchase_quantity')) ?? 0);

            if ($amount !== null) {
                $totals[$row['purchase']] = $amount * ($count > 0 ? $count : 1.0);
            }
        }

        foreach ($parts as $lot => $row) {
            $parts[$lot]['entered'] = $read($moneyIds[$lot] ?? 0);
        }

        $changes = \TaxmodStock\Core\SetValueRepair::changes($heads, $parts, $totals);

        if ($dryRun || $changes === []) {
            return ['fits' => true, 'written' => false, 'changes' => $changes];
        }

        $write = [];

        foreach ($changes as $change) {
            $text = rtrim(rtrim(number_format($change['new'], 6, '.', ''), '0'), '.');
            $held = ($moneyIds[$change['lot']] ?? 0) > 0;
            $unit = $held ? null : (string) ($money->first($price[$heads[$change['head']]['purchase']] ?? 0, $s->field('money_unit')) ?? '');
            $part = [(string) $s->field('money_amount') => $text === '' ? '0' : $text] + ($unit === null || $unit === '' ? [] : [(string) $s->field('money_unit') => $unit]);

            $write[] = ['op' => 'set_values', 'record' => (string) $change['lot'], 'values' => [(string) $entered => [$held ? '0' : 'neu' => $part]]];
        }

        $answer = $this->modelWrite($write);

        return ['fits' => true, 'written' => true, 'changes' => $changes, 'act' => $answer['act'] ?? null];
    }

    /**
     * D-1649, his word 2026-12-02 «Icon mit Dollar- oder Eurozeichen … errechnet einen Mittelwert»: a lot without a value per
     * piece gets one, as a new money part of the field the count writes; one write, taken back by Undo (D-1410).
     *
     * @param array{amount: string, unit: ?string} $value
     * @return array<string, mixed>
     */
    public function giveLotValue(int $lot, array $value): array
    {
        $s    = $this->structure();
        $lots = $this->table('lot');

        if (! $lots->has($lot)) {
            throw StockError::unknownLot($lot);
        }

        if ($lots->first($lot, $s->field('lot_value')) !== null || $lots->first($lot, $s->lotValueInput()) !== null) {
            throw StockError::lotHasValue($lot);
        }

        // Stefan 23.12.: typed without a suggestion, an empty field is no value.
        if (trim((string) ($value['amount'] ?? '')) === '') {
            throw StockError::notAQuantity('');
        }

        $unit = $value['unit'] ?? ($s->hasValue('currency_default') ? (string) $s->value('currency_default') : null);
        $part = [(string) $s->field('money_amount') => \TaxmodStock\Core\Quantity::amount($value['amount'])] + ($unit === null ? [] : [(string) $s->field('money_unit') => $unit]);

        return $this->modelWrite([['op' => 'set_values', 'record' => (string) $lot, 'values' => [(string) $s->lotValueInput() => ['neu' => $part]]]]);
    }

    /**
     * 2.0 item B6 (provisional; Stefan 23.12. Q5: the switch per material, off by default): whether the material's Lager
     * record asks a serial number of each piece («Seriennummernpflicht», act 894660).
     */
    public function serialRequired(int $thing): bool
    {
        $s = $this->structure();

        if (! $s->hasField('lager_serial_required') || ! $s->hasField('lot_serial')) {
            return false;
        }

        $lager = $this->lagerRecordOf($thing);

        return $lager !== null && in_array((string) ($this->table('lager')->first($lager, $s->field('lager_serial_required')) ?? ''), ['1', 'true', 'yes'], true);
    }

    /**
     * 2.0 item B5 (provisional; the switch per material, off by default): whether the material's Lager record asks a batch of
     * each lot («Chargenpflicht», act 894660). The batch is the order number of the lot's order item (own boards: the
     * JLCPCB order number, Stefan 23.12. Q5) — a lot without one has none.
     */
    public function batchRequired(int $thing): bool
    {
        $s = $this->structure();

        if (! $s->hasField('lager_batch_required')) {
            return false;
        }

        $lager = $this->lagerRecordOf($thing);

        return $lager !== null && in_array((string) ($this->table('lager')->first($lager, $s->field('lager_batch_required')) ?? ''), ['1', 'true', 'yes'], true);
    }

    /** 2.0 item B6: the serial number of a lot, '' without one. */
    public function serialOf(int $lot): string
    {
        $s = $this->structure();

        return $s->hasField('lot_serial') ? trim((string) ($this->table('lot')->first($lot, $s->field('lot_serial')) ?? '')) : '';
    }

    /**
     * 2.0 item B6 (provisional): the serial number of one piece, written on its lot — the lot holds exactly one piece, and
     * no other lot has the same number (Q4: never given twice). An empty number takes it away. One write, Undo brings it back.
     *
     * @return array<string, mixed>
     */
    public function setLotSerial(int $lot, string $serial): array
    {
        $s      = $this->structure();
        $lots   = $this->table('lot');
        $serial = trim($serial);

        if (! $s->hasField('lot_serial')) {
            throw StockError::notConfigured('fields.lot_serial');
        }

        if (! $lots->has($lot)) {
            throw StockError::unknownLot($lot);
        }

        if ($serial !== '') {
            if (abs(array_sum($this->ledger()->placesOf($lot)) - 1.0) > 1e-9) {
                throw StockError::serialNeedsOnePiece($lot);
            }

            foreach ($lots->ids() as $other) {
                if ((int) $other !== $lot && strcasecmp(trim((string) ($lots->first($other, $s->field('lot_serial')) ?? '')), $serial) === 0) {
                    throw StockError::serialTaken($serial);
                }
            }
        }

        return $this->modelWrite([['op' => 'set_values', 'record' => (string) $lot, 'values' => [(string) $s->field('lot_serial') => $serial === '' ? null : $serial]]]);
    }

    /** 2.0 item B5 (provisional): whether the model has batches as records of their own («Chargen», act 895659). */
    public function batchesKept(): bool
    {
        $s = $this->structure();

        return $s->hasNode('batch') && $s->hasField('lot_batch') && $s->hasField('batch_thing');
    }

    /**
     * 2.0 item B5: a lot's batch record — its number (the record's Bezeichnung) and expiry date; null where the lot has none.
     *
     * @return array{id: int, number: string, expiry: string}|null
     */
    public function batchOf(int $lot): ?array
    {
        if (! $this->batchesKept()) {
            return null;
        }

        $s     = $this->structure();
        $batch = (int) ($this->recordsOf('lot', [$lot])->first($lot, $s->field('lot_batch')) ?? 0);

        if ($batch <= 0) {
            return null;
        }

        $table = $this->recordsOf('batch', [$batch]);

        return [
            'id'     => $batch,
            'number' => trim((string) ($table->first($batch, $s->field('label')) ?? '')),
            'expiry' => $s->hasField('batch_expiry') ? substr(trim((string) ($table->first($batch, $s->field('batch_expiry')) ?? '')), 0, 10) : '',
        ];
    }

    /**
     * 2.0 item B5 (provisional): the lot's batch by its number — the material's batch of that number where there is one, else a
     * new one — with its expiry date where given (one date per batch: a new date changes the batch for all its lots). An empty
     * number takes the batch off the lot; the batch record stays for its other lots. One write, Undo brings it back.
     *
     * @return array<string, mixed>
     */
    public function setLotBatch(int $lot, string $number, string $expiry = ''): array
    {
        $s      = $this->structure();
        $number = trim($number);
        $expiry = trim($expiry);

        if (! $this->batchesKept()) {
            throw StockError::notConfigured('nodes.batch');
        }

        $lots = $this->recordsOf('lot', [$lot]);

        if (! $lots->has($lot)) {
            throw StockError::unknownLot($lot);
        }

        if ($number === '') {
            return $this->modelWrite([['op' => 'set_values', 'record' => (string) $lot, 'values' => [(string) $s->field('lot_batch') => null]]]);
        }

        if ($expiry !== '' && (preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiry) !== 1 || ! checkdate((int) substr($expiry, 5, 2), (int) substr($expiry, 8, 2), (int) substr($expiry, 0, 4)))) {
            throw StockError::notADate($expiry);
        }

        $thing   = (int) ($lots->first($lot, $s->field('lot_thing')) ?? 0);
        $batches = $this->table('batch');
        $found   = 0;

        foreach ($batches->ids() as $batch) {
            if ((int) ($batches->first($batch, $s->field('batch_thing')) ?? 0) === $thing
                && strcasecmp(trim((string) ($batches->first($batch, $s->field('label')) ?? '')), $number) === 0) {
                $found = (int) $batch;
                break;
            }
        }

        $date = $expiry !== '' && $s->hasField('batch_expiry') ? [(string) $s->field('batch_expiry') => $expiry] : [];

        if ($found > 0) {
            return $this->modelWrite([
                ...($date === [] ? [] : [['op' => 'set_values', 'record' => (string) $found, 'values' => $date]]),
                ['op' => 'set_values', 'record' => (string) $lot, 'values' => [(string) $s->field('lot_batch') => (string) $found]],
            ]);
        }

        return $this->modelWrite([
            ['op' => 'create_record', 'ref' => 'b', 'node' => (string) $s->node('batch')],
            ['op' => 'set_values', 'record' => '@b', 'values' => [(string) $s->field('label') => $number, (string) $s->field('batch_thing') => (string) $thing] + $date],
            ['op' => 'set_values', 'record' => (string) $lot, 'values' => [(string) $s->field('lot_batch') => '@b']],
        ]);
    }

    /**
     * 2.0 item B5: the expiry dates of the lots that have a batch with one — read from the lot table at hand, and the batch
     * records only where a lot names one (usually none, then no read).
     *
     * @return array<int, string> lot → Y-m-d
     */
    private function expiriesOf(Table $lots): array
    {
        $s = $this->structure();

        if (! $this->batchesKept() || ! $s->hasField('batch_expiry')) {
            return [];
        }

        $batchOf = [];

        foreach ($lots->ids() as $lot) {
            $batch = (int) ($lots->first($lot, $s->field('lot_batch')) ?? 0);

            if ($batch > 0) {
                $batchOf[(int) $lot] = $batch;
            }
        }

        if ($batchOf === []) {
            return [];
        }

        $batches = $this->recordsOf('batch', array_values(array_unique($batchOf)));
        $out     = [];

        foreach ($batchOf as $lot => $batch) {
            $day = substr(trim((string) ($batches->first($batch, $s->field('batch_expiry')) ?? '')), 0, 10);

            if ($day !== '') {
                $out[$lot] = $day;
            }
        }

        return $out;
    }

    /** Stage 2.0 item N4 (provisional): the complaint at the supplier an order item carries, '' without one. */
    public function complaintOf(int $purchase): string
    {
        $s = $this->structure();

        return $s->hasField('purchase_complaint') ? trim((string) ($this->recordsOf('purchase', [$purchase])->first($purchase, $s->field('purchase_complaint')) ?? '')) : '';
    }

    /** Stage 2.0 item B1: whether the model keeps a purchase's «Unterpositionen» (live act 895659). */
    public function keepsSubLines(): bool
    {
        $s = $this->structure();

        return $s->hasNode('sub_line') && $s->hasField('purchase_sub_lines') && $s->hasField('sub_line_thing') && $s->hasField('sub_line_count');
    }

    /**
     * Stage 2.0 item B1 (provisional): a purchase's «Unterpositionen» in their order — a set's rows kept in the model instead of
     * a transient while the set is not put away; empty without them.
     *
     * @return list<array{part: int, thing: int, quantity: float}>
     */
    public function subLinesOf(int $purchase): array
    {
        if (! $this->keepsSubLines() || $purchase <= 0) {
            return [];
        }

        $s     = $this->structure();
        $parts = $this->table('sub_line');
        $out   = [];

        foreach ($this->recordsOf('purchase', [$purchase])->all($purchase, $s->field('purchase_sub_lines')) as $part) {
            $count = $parts->first((int) $part, $s->field('sub_line_count'));
            $out[] = ['part' => (int) $part, 'thing' => (int) ($parts->first((int) $part, $s->field('sub_line_thing')) ?? 0), 'quantity' => is_numeric($count) ? (float) $count : 0.0];
        }

        return $out;
    }

    /**
     * Stage 2.0 item B1 (provisional): the purchase's «Unterpositionen» replaced by these lines, one act; lines without a
     * material are not kept. An empty list removes them all.
     *
     * @param list<array{thing: int, quantity: float}> $lines
     * @return array<string, mixed>
     */
    public function setSubLines(int $purchase, array $lines): array
    {
        if (! $this->keepsSubLines()) {
            throw StockError::notConfigured('fields.purchase_sub_lines');
        }

        $s       = $this->structure();
        $changes = array_map(static fn (array $old): array => ['op' => 'remove_record', 'record' => $old['part']], $this->subLinesOf($purchase));
        $new     = [];

        $count   = $s->field('sub_line_count');

        foreach (array_values(array_filter($lines, static fn (array $line): bool => (int) $line['thing'] > 0)) as $i => $line) {
            $part = [(string) $s->field('sub_line_thing') => (string) (int) $line['thing']];

            // Zwischenlauf 5: «Anzahl» is a unit value live — written with the material's unit, «Stück» where it names none.
            if ((float) $line['quantity'] > 0.0) {
                $part[(string) $count] = $this->quantityParts()->written($count, DecimalText::stored((float) $line['quantity']), (int) $line['thing']);
            }

            $new['new' . $i] = $part;
        }

        if ($new !== []) {
            $changes[] = ['op' => 'set_values', 'record' => (string) $purchase, 'values' => [(string) $s->field('purchase_sub_lines') => $new]];
        }

        if ($changes === []) {
            return [];
        }

        $result = $this->modelWrite($changes);

        // Zwischenlauf 6: the same service reads the new lines right after, not the tables it held before the write.
        unset($this->tables[$s->node('purchase')], $this->tables[$s->node('sub_line')]);

        return $result;
    }

    /**
     * Stage 2.0 item N4 (provisional): what went wrong and how the supplier answers, at the order item; empty closes it.
     *
     * @return array<string, mixed>
     */
    public function setComplaint(int $purchase, string $text): array
    {
        $s    = $this->structure();
        $text = trim($text);

        if (! $s->hasField('purchase_complaint')) {
            throw StockError::notConfigured('fields.purchase_complaint');
        }

        if (! $this->recordsOf('purchase', [$purchase])->has($purchase)) {
            throw StockError::nothingToBook();
        }

        return $this->modelWrite([['op' => 'set_values', 'record' => (string) $purchase, 'values' => [(string) $s->field('purchase_complaint') => $text === '' ? null : $text]]]);
    }

    /**
     * Stage 1.2 «Inventurseite: Platz wählen, Soll sehen, Ist eintragen»: what lies at one place, per lot — the Soll of the count.
     *
     * @return list<array{lot: int, thing: int, name: string, quantity: float}>
     */
    public function placeCountSheet(int $place): array
    {
        $ledger = $this->ledgerAt([$place]);
        $s      = $this->structure();
        $lots   = $this->table('lot');
        $out    = [];

        foreach ($ledger->stockByPlace() as $lot => $places) {
            if (isset($places[$place])) {
                $out[] = ['lot' => (int) $lot, 'thing' => (int) $ledger->thingOf($lot), 'name' => (string) ($lots->first($lot, $s->field('label')) ?? '#' . $lot), 'quantity' => (float) $places[$place]];
            }
        }

        usort($out, static fn (array $a, array $b): int => [$a['name'], $a['lot']] <=> [$b['name'], $b['lot']]);

        return $out;
    }

    /**
     * Stage 1.2: the count of one place booked — per lot whose Ist differs from its Soll one correction row (Ist − Soll), all in
     * one Vorgang; a lot left empty stays as it is. Nothing differs: refused (nothing_to_book), nothing is booked.
     *
     * @param array<int, string> $counted lot → Ist
     * @return array<string, mixed>
     */
    public function bookPlaceCount(int $place, array $counted, string $today, string $who): array
    {
        $soll = array_column($this->placeCountSheet($place), 'quantity', 'lot');
        $rows = [];

        foreach ($counted as $lot => $ist) {
            $ist = \Taxmod\Core\Renderer\DecimalText::typed((string) $ist) ?? '';

            if ($ist === '' || ! isset($soll[(int) $lot])) {
                continue;
            }

            if (! is_numeric($ist) || (float) $ist < 0.0) {
                throw new \InvalidArgumentException('lot ' . (int) $lot . ': the counted quantity is no number of 0 or more.');
            }

            $delta = (float) $ist - $soll[(int) $lot];

            if (abs($delta) > 0.0000001) {
                $rows[] = ['lot' => (int) $lot, 'place' => $place, 'quantity' => \TaxmodStock\Core\QuantityParts::text($delta)];
            }
        }

        // N5 (2.0): a count is a count even without differences — the place's day is set, so rolling stocktaking moves on.
        $stamp = $this->countedOnWrite($place, $today);

        if ($rows === []) {
            if ($stamp === []) {
                throw StockError::nothingToBook();
            }

            return $this->modelWrite($stamp);
        }

        $name = (string) ($this->table('location')->first($place, $this->structure()->field('label')) ?? '#' . $place);

        /* translators: 1: the place counted, 2: who counted */
        $answer = $this->bookCorrection($rows, sprintf(__('Stocktaking %1$s (%2$s)', 'taxmod-stock'), $name, $who), $today);

        if ($stamp !== []) {
            $this->modelWrite($stamp);
        }

        return $answer;
    }

    /** N5: the write that sets «Zuletzt gezählt» of a place; none while the model lacks the field. */
    private function countedOnWrite(int $place, string $today): array
    {
        $s = $this->structure();

        return $s->hasField('location_counted_on') && $place > 0
            ? [['op' => 'set_values', 'record' => (string) $place, 'values' => [(string) $s->field('location_counted_on') => substr($today, 0, 10)]]]
            : [];
    }

    /** N5: the days of the rolling stocktaking's cycle (option, default a year). */
    public function countCycleDays(): int
    {
        $days = absint(get_option(self::COUNT_CYCLE_DAYS, \TaxmodStock\Core\RollingCount::DAYS_DEFAULT));

        return $days > 0 ? $days : \TaxmodStock\Core\RollingCount::DAYS_DEFAULT;
    }

    /**
     * N5 (2.0, Idealbild): the places due for counting — each place with stock of its own (not counting what lies below it), never
     * counted first, then the oldest count. Empty while the model lacks «Zuletzt gezählt» (model act pending). One ledger read.
     *
     * @return list<array{place: int, counted: ?string}>
     */
    public function placesDue(string $today, int $limit = 20): array
    {
        $s = $this->structure();

        if (! $s->hasField('location_counted_on')) {
            return [];
        }

        $ledger  = $this->ledger();
        $places  = $this->table('location');
        $counted = [];
        $all     = [];

        foreach ($places->ids() as $place) {
            $day         = trim((string) ($places->first($place, $s->field('location_counted_on')) ?? ''));
            $all[$place] = $day === '' ? null : $day;

            if (array_filter(\TaxmodStock\Core\ProjectBill::present($ledger, [$place]), static fn (float $pieces): bool => $pieces > 0) !== []) {
                $counted[$place] = $all[$place];
            }
        }

        $this->watchEmptied(array_keys($counted), $all, $today);

        return array_map(static fn (int $place): array => ['place' => $place, 'counted' => $counted[$place]],
            array_slice(\TaxmodStock\Core\RollingCount::due($counted, $today, $this->countCycleDays()), 0, $limit));
    }

    /**
     * N5b: the places booked empty since they were last seen with stock and not counted since, place → day. Filled by
     * {@see placesDue()}, which compares with the last look; empty while the model lacks «Zuletzt gezählt».
     *
     * @return array<int, string>
     */
    public function placesEmptied(): array
    {
        return $this->emptied;
    }

    /** @var array<int, string> */
    private array $emptied = [];

    /**
     * @param list<int>           $stocked places with stock now
     * @param array<int, ?string> $counted every place → its last count
     */
    private function watchEmptied(array $stocked, array $counted, string $today): void
    {
        $raw     = get_option(self::ZERO_WATCH, []);
        $raw     = is_array($raw) ? $raw : [];
        $before  = array_map('intval', (array) ($raw['stocked'] ?? $stocked));
        $pending = array_map('strval', (array) ($raw['emptied'] ?? []));

        $this->emptied = \TaxmodStock\Core\RollingCount::emptied($before, $stocked, $pending, $counted, $today);
        sort($stocked);
        $next = ['stocked' => $stocked, 'emptied' => $this->emptied];

        if ($next !== $raw) {
            update_option(self::ZERO_WATCH, $next, false);
        }
    }

    /**
     * D-1382: a correction booked for a reader over MCP — the inventory's own Vorgang, every lot and place checked first,
     * all or nothing. The note is required: it titles the Vorgang and stands on every new lot, so the book shows why.
     *
     * @param list<array{lot?: int, thing?: int, purchase?: int, place: int, quantity: string, value?: ?string}> $rows
     * @return array<string, mixed>
     */
    public function bookCorrection(array $rows, string $note, string $today): array
    {
        $note = trim($note);

        if ($note === '') {
            throw new \InvalidArgumentException('A correction needs a note saying why.');
        }

        $s      = $this->structure();
        $lots   = $this->table('lot');
        $places = $this->table('location');
        $plain  = [];

        foreach (array_values($rows) as $i => $row) {
            $step  = sprintf('row %d', $i + 1);
            $lot   = (int) ($row['lot'] ?? 0);
            $thing = (int) ($row['thing'] ?? 0);
            $place = (int) ($row['place'] ?? 0);

            if (! $places->has($place)) {
                throw new \InvalidArgumentException($step . ': place ' . $place . ' is no storage place.');
            }

            if ($lot > 0 && ! $lots->has($lot)) {
                throw new \InvalidArgumentException($step . ': lot ' . $lot . ' does not exist.');
            }

            if ($lot === 0 && $thing <= 0) {
                throw new \InvalidArgumentException($step . ': name a lot to correct, or a material for a new lot.');
            }

            if ($lot === 0) {
                $this->checkThings([$thing]);
            }

            $name    = $lot > 0 ? (string) ($lots->first($lot, $s->field('label')) ?? '') : (string) ($this->recordLabels([$thing])[$thing] ?? '');
            $plain[] = ['lot' => $lot, 'thing' => $thing, 'purchase' => (int) ($row['purchase'] ?? 0), 'place' => $place,
                'quantity' => (string) ($row['quantity'] ?? ''), 'value' => isset($row['value']) && $row['value'] !== '' ? (string) $row['value'] : null, 'name' => $name];
        }

        return $this->modelWrite(($this->bookings($today))->correction($plain, 'Korrektur: ' . $note, $note));
    }

    /**
     * @param array<int, ReceiptChoice> $choices purchase id → its thing
     * @return array<string, mixed>
     */
    public function bookReceipt(int $order, array $choices, string $today, string $title, array $quantities = []): array
    {
        $wanted = $this->wantedFor(array_keys($choices));

        // Stefan 07.12. «wenn die Bestellung reinkommt … können wir es gleich zuweisen»: a purchase wanted for a Bezug is
        // reserved for it as it comes in — one act with the receipt, so «Rückgängig» and the Storno chain see them together.
        // Stefan 10.12. «wenn … das WE gebucht wird, kann doch auch die Bezugsquelle … übernommen werden»: in the same act each
        // material received keeps the order's firm and the purchase's number as its «Bezugsquelle»; the price is read from the
        // purchase anyway (D-1314).
        $booked = $this->modelWhole(function () use ($order, $choices, $today, $title, $quantities, $wanted): array {
            $result = $this->bookReceiptOnly($order, $choices, $today, $title, $quantities);
            $fresh  = new self();
            $fresh->sourcesFromReceipt($order, array_keys($choices));
            $missed = $wanted === [] ? [] : $fresh->reserveReceived($wanted, $today, $title);

            return $missed === [] ? $result : $result + ['unreserved' => $missed];
        });

        // Stage 1.7: parts ordered for a Bezug have come in — Home Assistant hears it when that event is ticked.
        if ($wanted !== []) {
            do_action(Notify\HomeAssistant::ACTION, 'wanted_arrived', __('Missing parts arrived', 'taxmod-stock'),
                sprintf(/* translators: 1: order items, 2: Bezüge */ __('%1$d ordered item(s) for %2$d purpose(s) booked in.', 'taxmod-stock'), count($wanted), count(array_unique($wanted))),
                Admin\InboundPage::orderUrl($order, ''));
        }

        return $booked;
    }

    /**
     * Stefan 10.12., Prüftor: the received purchases' materials keep the order's firm and the purchase's number as «Bezugsquelle».
     * The firm is the order's «Händler» reference (D-1739), its name in the register only where that is empty. A source the
     * material had before stays as it is; one created here is created in the receipt's act, so the Storno of the receipt takes
     * it back ({@see self::receiptBack()}, D-1611) — no mark, no key of its own. Stefan 16.12. (changes D-1314): the purchase's
     * price each is stored at its source as the latest price; the purchase holds no pack content to take over.
     *
     * @param list<int> $purchases
     */
    public function sourcesFromReceipt(int $order, array $purchases): void
    {
        $s = $this->structure();

        if (! $s->hasNode('source') || ! $s->hasField('lager_sources') || ! $s->hasField('purchase_number')) {
            return;
        }

        $firm = $this->firmOfOrder($order);

        if ($firm === null) {
            return;
        }

        $rows  = $this->table('purchase');
        $added = [];

        foreach ($purchases as $purchase) {
            $thing  = (int) ($rows->first((int) $purchase, $s->field('purchase_model')) ?? 0);
            $number = trim((string) ($rows->first((int) $purchase, $s->field('purchase_number')) ?? ''));

            if ($thing < 1 || $number === '' || $this->sourcePartOf($thing, $firm, $number) !== null || isset($added[$thing . '|' . SourcePack::key($number)])) {
                continue;
            }

            $this->addSource($thing, $firm, $number);
            $added[$thing . '|' . SourcePack::key($number)] = true;
        }

        // Stefan 16.12. «bei Käufen können wir sie updaten»: the purchase's price each stays at its source too.
        $this->forgetTables('lager', 'source');
        $this->rememberSourcePrices($this->receiptPrices($order, $firm, $purchases));
    }

    /**
     * The prices each of received purchases for {@see self::rememberSourcePrices()}: only in the site's own currency (a price in
     * another stays at the purchase, converted there), of the order's day.
     *
     * @param list<int> $purchases
     * @return list<array{thing: int, firm: int, number: string, price: float, quantity: float, date: string}>
     */
    private function receiptPrices(int $order, int $firm, array $purchases): array
    {
        $s = $this->structure();

        if (! $s->hasField('source_price')) {
            return [];
        }

        $rows     = $this->table('purchase');
        // Earth-e2e 16.12. (D-1777 red): a price part is a record of the price's own data element («Preis je Stück»), not of the
        // money node — read by its id, as the parts are.
        $money    = $this->moneyParts(array_map(static fn ($purchase): int => (int) ($rows->first((int) $purchase, $s->field('purchase_unit_price')) ?? 0), $purchases));
        $currency = $s->hasValue('currency_default') ? (string) $s->value('currency_default') : '';
        $date     = $s->hasField('order_date') ? substr((string) ($this->table('order')->first($order, $s->field('order_date')) ?? ''), 0, 10) : '';
        $out      = [];

        foreach ($purchases as $purchase) {
            $thing  = (int) ($rows->first((int) $purchase, $s->field('purchase_model')) ?? 0);
            $number = trim((string) ($rows->first((int) $purchase, $s->field('purchase_number')) ?? ''));
            $part   = (int) ($rows->first((int) $purchase, $s->field('purchase_unit_price')) ?? 0);
            $amount = $part > 0 ? $money->first($part, $s->field('money_amount')) : null;
            $unit   = $part > 0 ? (string) ($money->first($part, $s->field('money_unit')) ?? '') : '';

            if ($thing < 1 || $number === '' || ! is_numeric($amount) || (float) $amount <= 0.0 || ($unit !== '' && $currency !== '' && $unit !== $currency)) {
                continue;
            }

            $out[] = ['thing' => $thing, 'firm' => $firm, 'number' => $number, 'price' => (float) $amount,
                'quantity' => max(1.0, (float) ($rows->first((int) $purchase, $s->field('purchase_quantity')) ?? 1)),
                'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : current_time('Y-m-d')];
        }

        return $out;
    }

    /** D-1739: the order's «Händler» as a firm of the register — the reference first, the old text field only as fallback. */
    public function firmOfOrder(int $order): ?int
    {
        $s      = $this->structure();
        $orders = $this->table('order');
        // e2e 10.12.: asked once per purchase row of the material page — the register read once per service.
        $names  = $this->firmNames ??= array_replace([], ...array_values($this->firms() ?: [[]]));
        $ref    = $s->hasField('order_platform') ? (int) ($orders->first($order, $s->field('order_platform')) ?? 0) : 0;

        if ($ref > 0 && isset($names[$ref])) {
            return $ref;
        }

        $merchant = $s->hasField('order_merchant') ? trim((string) ($orders->first($order, $s->field('order_merchant')) ?? '')) : '';
        $found    = $merchant === '' ? false : array_search($merchant, $names, true);

        return $found === false ? null : (int) $found;
    }

    /** The source part of a material with this firm and number, null where it has none. */
    private function sourcePartOf(int $thing, int $firm, string $number): ?int
    {
        foreach ($this->sourcesOf($this->lagerRecordOf($thing)) as $row) {
            if ($row->firm === $firm && $row->part !== null && SourcePack::key($row->number) === SourcePack::key($number)) {
                return $row->part;
            }
        }

        return null;
    }

    /**
     * Stefan 16.12. (changes D-1314): the latest price stored at the sources of these materials — only sources with a firm of
     * the register and a price. One read of the sources, one of their money parts.
     *
     * @param list<int> $things
     * @return array<int, list<array{part: int, firm: int, merchant: string, number: string, price: float, quantity: ?float, date: string}>>
     */
    public function storedPrices(array $things): array
    {
        $s = $this->structure();

        if ($things === [] || ! $s->hasNode('source') || ! $s->hasField('source_price')) {
            return [];
        }

        $sources = $this->sourcesOfThings($things);
        $ids     = array_values(array_filter(array_map(static fn (SourceRow $row): int => (int) $row->part, array_merge([], ...array_values($sources)))));
        $parts   = $this->recordsOf('source', $ids);
        $held    = array_values(array_filter(array_map(static fn (int $part): int => (int) ($parts->first($part, $s->field('source_price')) ?? 0), $ids)));

        if ($held === []) {
            return [];
        }

        $money = $this->moneyParts($held);
        $names = $this->firmNames ??= array_replace([], ...array_values($this->firms() ?: [[]]));
        $out   = [];

        foreach ($sources as $thing => $rows) {
            foreach ($rows as $row) {
                $at     = (int) ($parts->first((int) $row->part, $s->field('source_price')) ?? 0);
                $amount = $at > 0 ? $money->first($at, $s->field('money_amount')) : null;

                if (! is_numeric($amount) || $row->firm === null || ! isset($names[$row->firm])) {
                    continue;
                }

                $quantity      = $s->hasField('source_price_quantity') ? $parts->first((int) $row->part, $s->field('source_price_quantity')) : null;
                $out[$thing][] = [
                    'part'     => (int) $row->part,
                    'firm'     => $row->firm,
                    'merchant' => (string) $names[$row->firm],
                    'number'   => $row->number,
                    'price'    => (float) $amount,
                    'quantity' => is_numeric($quantity) ? (float) $quantity : null,
                    'date'     => $s->hasField('source_price_date') ? substr((string) ($parts->first((int) $row->part, $s->field('source_price_date')) ?? ''), 0, 10) : '',
                ];
            }
        }

        return $out;
    }

    /**
     * Stefan 16.12.: a shop's prices written at the material's matching «Bezugsquelle» (same firm, same number) — one act for
     * all; a material without that source gets none (sources come from «Zuordnen» and the goods receipt). An unchanged price of
     * the same day is not written again.
     *
     * @param list<array{thing: int, firm: int, number: string, price: float, quantity: float, date: string}> $prices
     * @return int how many sources got a price
     * @param array<int, list<SourceRow>>|null $sources the sources by material, read already (Earth r125: a material just made); null reads them
     */
    public function rememberSourcePrices(array $prices, ?array $sources = null): int
    {
        $s = $this->structure();

        if ($prices === [] || ! $s->hasNode('source') || ! $s->hasField('source_price')) {
            return 0;
        }

        $things  = array_values(array_unique(array_map(static fn (array $p): int => $p['thing'], $prices)));
        $stored  = $this->storedPrices($things);
        $sources ??= $this->sourcesOfThings($things);
        $changes = [];
        $done    = [];

        foreach ($prices as $price) {
            foreach ($sources[$price['thing']] ?? [] as $row) {
                if ($row->part === null || $row->firm !== $price['firm'] || SourcePack::key($row->number) !== SourcePack::key($price['number']) || isset($done[$row->part])) {
                    continue;
                }

                $held = array_values(array_filter($stored[$price['thing']] ?? [], static fn (array $p): bool => $p['part'] === $row->part))[0] ?? null;

                if (! \TaxmodStock\Core\StoredSourcePrice::changes($held, $price['price'], $price['quantity'], $price['date'])) {
                    continue;
                }

                $field             = $s->hasField('source_price_quantity') ? $s->field('source_price_quantity') : 0;
                $number            = QuantityParts::text($price['quantity']);
                $quantity          = $field === 0 ? '' : ($held !== null && $held['quantity'] !== null
                    ? $this->quantityParts()->rewritten($field, $number)
                    : $this->quantityParts()->written($field, $number, $price['thing']));
                $changes[]         = \TaxmodStock\Core\StoredSourcePrice::change($s, $row->part, Quantity::amount(QuantityParts::text($price['price'])), $held !== null, $quantity, $price['date']);
                $done[$row->part]  = true;
            }
        }

        if ($changes !== []) {
            $this->modelWrite($changes);
            $this->forgetTables('source', 'money');
        }

        return count($changes);
    }

    /**
     * Stefan 10.12., Prüftor (D-1611): the Storno of a receipt — its packs counted again (D-1646) and the sources it created
     * removed ({@see self::sourcesBack()}), known by the act that created them.
     *
     * @param list<int> $purchases
     * @return list<array<string, mixed>>
     */
    public function receiptBack(array $purchases): array
    {
        return [...$this->packsBack($purchases), ...$this->sourcesBack($purchases)];
    }

    /**
     * Prüftor 10.12. (D-1611, D-1701): the «Bezugsquellen» the receipt of these purchases created — firm + number of the purchase
     * at its material, created in the same act as the purchase's lot. One that stood before, or came later, stays.
     *
     * @param list<int> $purchases
     * @return list<array<string, mixed>>
     */
    private function sourcesBack(array $purchases): array
    {
        $s = $this->structure();

        if ($purchases === [] || ! method_exists(ModelDoor::class, 'createdInAct') || ! $s->hasNode('source') || ! $s->hasField('purchase_number')) {
            return [];
        }

        $orders  = $this->table('order');
        $orderOf = [];

        foreach ($orders->ids() as $order) {
            foreach ($orders->all($order, $s->field('order_lines')) as $line) {
                $orderOf[(int) $line] = $order;
            }
        }

        $lots   = $this->table('lot');
        $lotsOf = [];

        foreach ($lots->ids() as $lot) {
            $purchase = (int) $lots->first($lot, $s->field('lot_purchase'));

            if (in_array($purchase, $purchases, true)) {
                $lotsOf[$purchase][] = $lot;
            }
        }

        $rows      = $this->table('purchase');
        $candidate = [];

        foreach ($purchases as $purchase) {
            $firm   = isset($orderOf[$purchase]) ? $this->firmOfOrder($orderOf[$purchase]) : null;
            $thing  = (int) ($rows->first($purchase, $s->field('purchase_model')) ?? 0);
            $number = trim((string) ($rows->first($purchase, $s->field('purchase_number')) ?? ''));
            $part   = $firm === null || $thing < 1 || $number === '' ? null : $this->sourcePartOf($thing, $firm, $number);

            if ($part !== null && isset($lotsOf[$purchase])) {
                $candidate[$part] = $lotsOf[$purchase];
            }
        }

        $acts = $candidate === [] ? [] : ModelDoor::createdInAct([...array_keys($candidate), ...array_merge(...array_values($candidate))]);
        $gone = [];

        foreach ($candidate as $part => $lotIds) {
            foreach ($lotIds as $lot) {
                if (isset($acts[$part], $acts[$lot]) && $acts[$part] === $acts[$lot]) {
                    $gone[] = ['op' => 'remove_record', 'record' => $part];
                    break;
                }
            }
        }

        return $gone;
    }

    /**
     * Stefan 07.12.: the purchases of a receipt that are wanted for a Bezug (production order, project, sale).
     *
     * @param list<int> $purchases
     * @return array<int, int> purchase → Bezug
     */
    private function wantedFor(array $purchases): array
    {
        $p    = $this->purchasing();
        $rows = $this->table('purchase');
        $out  = [];

        foreach ($purchases as $purchase) {
            $reference = $p->referenceOf((int) $purchase, $rows);

            if ($reference > 0) {
                $out[(int) $purchase] = $reference;
            }
        }

        return $out;
    }

    /**
     * Stefan 07.12.: what these purchases brought in is reserved for their Bezug, each lot with what is left of it. Read after
     * the receipt was written (a fresh service), so the new lots are there. A lot that came into a reserved area (the box of
     * the order's project) is reserved within that area (D-1582). A Bezug the stock cannot reserve for leaves its lots free —
     * the receipt stands — and is returned, so the page says it (e2e 07.12.: it used to fail unseen).
     *
     * @param array<int, int> $wanted purchase → Bezug
     * @return list<array{reference: int, error: StockError}> the Bezüge left without their reservation
     */
    public function reserveReceived(array $wanted, string $today, string $title): array
    {
        $s      = $this->structure();
        $lots   = $this->table('lot');
        $ledger = $this->ledger();
        $areas  = $this->reservedPlaces();
        $rows   = [];

        foreach ($lots->ids() as $lot) {
            $purchase  = (int) ($lots->first($lot, $s->field('lot_purchase')) ?? 0);
            $reference = $wanted[$purchase] ?? 0;
            $thing     = (int) ($lots->first($lot, $s->field('lot_thing')) ?? 0);
            $rest      = $ledger->restOf($lot);

            if ($reference > 0 && $thing > 0 && $rest > 1e-9) {
                $area   = $areas->reservingPlaceOf((int) array_key_first($ledger->placesOf($lot)));
                $within = $area === null ? 0 : $areas->subjectAt($area);

                // In the Bezug's own box the goods are held for it already (D-1082).
                if ($within === $reference) {
                    continue;
                }

                $rows[$reference][$within][] = new ReservationRow($thing, QuantityParts::text($rest), $lot);
            }
        }

        $missed = [];

        foreach ($rows as $reference => $byArea) {
            foreach ($byArea as $within => $list) {
                try {
                    (new self())->reserveRows($reference, '', $list, $today, $title, [], $within);
                } catch (StockError $e) {
                    $missed[] = ['reference' => $reference, 'error' => $e];
                }
            }
        }

        return $missed;
    }

    /**
     * @param array<int, ReceiptChoice> $choices purchase id → its thing
     * @return array<string, mixed>
     */
    private function bookReceiptOnly(int $order, array $choices, string $today, string $title, array $quantities = []): array
    {
        $s      = $this->structure();
        $places = $this->table('location');

        foreach ($choices as $choice) {
            if ($choice->location !== null && ! $places->has($choice->location)) {
                throw StockError::notALocation($choice->location);
            }
        }

        $this->checkThings(array_values(array_filter(array_map(static fn (ReceiptChoice $c): ?int => $c->thing, $choices))));
        $this->refuseParents(array_values(array_filter(array_map(static fn (ReceiptChoice $c): ?int => $c->thing, $choices))));
        $this->checkGroups(array_values(array_filter(array_map(static fn (ReceiptChoice $c): ?NewThing => $c->new, $choices))));
        $choices = $this->withSetContent($choices);

        // His wish 2026-11-05: «Menge 1, geliefert wurden 40» — a quantity corrected in the receipt is written to the purchase
        // in the same step, and the receipt counts it.
        $inOrder  = array_map('intval', $this->table('order')->all($order, $s->field('order_lines')));
        // E42, D-1750 (e2e 12.12.): fewer came than were bought — the rest stays open as a purchase of its own, the price per piece kept.
        $rests    = $this->partialRests($order, $quantities, $choices, $inOrder);
        [$fix, $purchases, $money] = $this->quantityChanges($quantities, $inOrder, array_keys($rests));
        $bookings = $this->bookings($today);
        $orders   = $this->table('order');
        foreach ($rests as $rest) {
            $orders = $orders->withAdded($order, $s->field('order_lines'), '0');
        }
        $things = [];
        foreach ($choices as $purchase => $c) {
            $thing             = $c->keep ? (int) $this->table('purchase')->first($purchase, $s->field('purchase_model')) : $c->thing;
            // D-1681: a set is counted in sets, its rows in pieces — no pack converts it.
            $things[$purchase] = $thing !== null && $thing > 0 && $c->set === null ? $thing : null;
        }
        // D-1646: packs bought, pieces received — the purchase is counted in pieces before the receipt reads it.
        [$packFix, $purchases, $money, $converted] = $this->packChanges($order, $things, $purchases, $money, $this->correctedQuantities($quantities));
        // Stefan 22.12. (JST-XH 8.932 €): a purchase that counts the sets is counted in pieces before the receipt reads it.
        [$setFix, $purchases, $money, $choices, $converted] = $this->setPieceChanges($choices, $purchases, $money, $converted);
        $packFix = [...$packFix, ...$setFix];

        // Stefan 02.01.2027 (card): the first receipt of bare boards of an order adds the work of ordering them to their purchases.
        $labor    = $this->boardLaborChanges($inOrder, $choices, $things, $purchases, $money);
        $changes  = [...$fix, ...$packFix, ...$labor, ...$bookings->receipt(
            $order,
            $choices,
            $orders,
            $purchases,
            $money,
            // D-1058: a purchase closed without stock counts as done for the order's status.
            $this->receivedPurchases() + NotStocked::purchases($s, $this->table('purchase')),
            $title,
            $this->boughtUnits(array_values(array_filter($things))),
            $converted
        )];

        // D-1264: a material without a picture takes its purchase's, in the same act.
        $chosen  = $bookings->chosenThings();
        $pictures = $this->firstPictures($chosen);
        // E42: the rests after the receipt, so a rest takes the material just chosen or created for its purchase.
        $rest    = $bookings->rests($order, $rests, $chosen, $this->table('order'), $this->table('purchase'), $this->purchaseMoney($inOrder));
        $result  = $this->modelWrite([...$changes, ...$pictures, ...$rest]);
        // Booked: the lot holds the place now, the plan has done its work.
        $this->planPlaces(array_fill_keys(array_keys($choices), 0));
        $this->bookedIn([...array_values($things), ...array_values(array_filter($chosen, 'is_int'))]);

        return $result;
    }

    /**
     * Stefan 02.01.2027 (card «0,5 h je Bestellung»): hours × wage of the manufacturing settings, once per purchase order, spread
     * over its bare-board purchases by quantity into «Arbeit anteilig». Only when this receipt books a bare board and no bare board
     * of the order is in stock yet and none of its purchases holds a share — so a share he deleted or changed stays as he left it,
     * and orders received before stay untouched. Without the field, the manufacturing module or a wage, nothing.
     *
     * @param list<int>                 $inOrder
     * @param array<int, ReceiptChoice> $choices
     * @param array<int, ?int>          $things  purchase → material chosen in this receipt
     * @return list<array<string, mixed>>
     */
    private function boardLaborChanges(array $inOrder, array $choices, array $things, Table $purchases, Table $money): array
    {
        $s     = $this->structure();
        $given = apply_filters(BoardLabor::FILTER, null);

        if (! $s->hasField('purchase_labor_share') || ! is_array($given) || ! is_numeric($given['wage'] ?? null) || ! is_numeric($given['hours'] ?? null)) {
            return [];
        }

        $boards   = $this->bareBoards();
        $received = $this->receivedPurchases();
        $field    = $s->field('purchase_labor_share');
        $found    = [];
        $booked   = false;

        foreach ($inOrder as $purchase) {
            if ($purchases->first($purchase, $field) !== null) {
                return [];
            }

            $thing = $things[$purchase] ?? (int) ($purchases->first($purchase, $s->field('purchase_model')) ?? 0);

            if (! isset($boards[(int) $thing])) {
                continue;
            }

            if (isset($received[$purchase])) {
                return [];
            }

            $booked = $booked || isset($choices[$purchase]);
            $count  = $purchases->first($purchase, $s->field('purchase_quantity'));
            $found[$purchase] = $count === null || (float) $count <= 0.0 ? 1.0 : (float) $count;
        }

        if (! $booked) {
            return [];
        }

        $euro    = $s->hasValue('currency_default') ? (string) $s->value('currency_default') : '';
        $rate    = class_exists(\Taxmod\WordPress\Persistence\UnitScaffold::class) ? \Taxmod\WordPress\Persistence\UnitScaffold::rateFieldId() : null;
        $changes = [];

        foreach (BoardLabor::shares($found, (float) $given['wage'], (float) $given['hours']) as $purchase => $cents) {
            $part   = $purchases->first($purchase, $s->field('purchase_total_price')) ?? $purchases->first($purchase, $s->field('purchase_unit_price'));
            $unit   = $part === null ? null : $money->first((int) $part, $s->field('money_unit'));
            $quote  = $part === null || $rate === null ? null : $money->first((int) $part, $rate);
            $amount = BoardLabor::inCurrency($cents, $unit === null || $unit === '' || $unit === $euro, $quote);

            if ($amount === null) {
                continue;
            }

            $value = [(string) $s->field('money_amount') => $amount];

            if ($unit !== null && $unit !== '') {
                $value[(string) $s->field('money_unit')] = $unit;
            } elseif ($euro !== '') {
                $value[(string) $s->field('money_unit')] = $euro;
            }

            if ($rate !== null && is_numeric($quote) && $unit !== $euro) {
                $value[(string) $rate] = $quote;
            }

            $changes[] = ['op' => 'set_values', 'record' => (string) $purchase, 'values' => [(string) $field => ['neu' => $value]]];
        }

        return $changes;
    }

    /**
     * D-1681: the rows of each set checked like any chosen material, and the set told where its head keeps its «Set-Inhalt» —
     * the head's Lager record and the parts it holds, one read per head.
     *
     * @param array<int, ReceiptChoice> $choices
     * @return array<int, ReceiptChoice>
     */
    private function withSetContent(array $choices): array
    {
        $s = $this->structure();

        foreach ($choices as $purchase => $choice) {
            if ($choice->set === null) {
                continue;
            }

            $this->checkThings(array_values(array_filter(array_map(static fn (SplitRow $r): ?int => $r->thing, $choice->set->rows))));
            $this->refuseParents(array_values(array_filter(array_map(static fn (SplitRow $r): ?int => $r->thing, $choice->set->rows))));
            $this->checkGroups(array_values(array_filter(array_map(static fn (SplitRow $r): ?NewThing => $r->new, $choice->set->rows))));

            $head   = $choice->keep ? (int) $this->table('purchase')->first($purchase, $s->field('purchase_model')) : (int) ($choice->thing ?? 0);
            $record = $head > 0 ? $this->lagerRecordOf($head) : null;
            $old    = $record !== null && $s->hasField('lager_set_content') ? array_map('intval', $this->table('lager')->all($record, $s->field('lager_set_content'))) : [];

            $choices[$purchase] = $choice->asSet($choice->set->on($record, $old));
        }

        return $choices;
    }

    /**
     * Earth-e2e 16.12.: money parts by their ids — whichever node holds them (the money node or a price's data element such as
     * «Preis je Stück»), never a whole node read before, which may not hold parts of another node or written since.
     *
     * @param list<int> $parts
     */
    private function moneyParts(array $parts): Table
    {
        $parts = array_values(array_unique(array_filter(array_map('intval', $parts))));

        return $parts === [] ? new Table([]) : ($this->modelRecords($parts) ?? new Table([]));
    }

    /**
     * Earth-e2e 16.12. (D-1646 red): the money node's table with these parts added — a price part of a data element such as
     * «Preis je Stück» is a record of that element, not of the money node, and `table('money')` alone misses it.
     *
     * @param list<int> $parts
     */
    public function moneyWith(array $parts): Table
    {
        $base    = $this->table('money');
        $missing = array_values(array_filter(array_unique(array_map('intval', $parts)), static fn (int $part): bool => $part > 0 && ! $base->has($part)));

        if ($missing === []) {
            return $base;
        }

        $extra = $this->moneyParts($missing);
        $rows  = [];

        foreach ([$base, $extra] as $table) {
            foreach ($table->ids() as $id) {
                $rows[$id] = $table->valuesOf($id);
            }
        }

        return new Table($rows);
    }

    /**
     * The money table for these purchases (all where null): every price part they hold — price each, landed, total, shipping and
     * fees — whatever node holds it.
     *
     * @param list<int>|null $purchases
     */
    public function purchaseMoney(?array $purchases = null): Table
    {
        $s      = $this->structure();
        $rows   = $this->table('purchase');
        $fields = array_map(static fn (string $key): int => $s->field($key), array_values(array_filter(
            ['purchase_unit_price', 'purchase_landed_price', 'purchase_total_price', 'purchase_shipping_share', 'purchase_fees_share', 'purchase_labor_share'],
            static fn (string $key): bool => $s->hasField($key)
        )));
        $parts  = [];

        foreach ($purchases ?? $rows->ids() as $purchase) {
            foreach ($fields as $field) {
                foreach ($rows->all((int) $purchase, $field) as $part) {
                    $parts[] = (int) $part;
                }
            }
        }

        return $this->moneyWith($parts);
    }

    /**
     * The money table for the value parts of these lots, whatever node holds them.
     *
     * @param list<int> $lots
     */
    public function lotMoney(array $lots): Table
    {
        $s     = $this->structure();
        $table = $this->table('lot');

        return $this->moneyWith($s->hasField('lot_value') ? array_map(static fn (int $lot): int => (int) ($table->first($lot, $s->field('lot_value')) ?? 0), $lots) : []);
    }

    /** D-1681: what a purchase cost in all — its price per bought unit (landed where known) times the units; 0 without a price. */
    public function purchaseTotal(int $purchase): float
    {
        $s     = $this->structure();
        $rows  = $this->table('purchase');
        $part  = $rows->first($purchase, $s->field('purchase_landed_price')) ?? $rows->first($purchase, $s->field('purchase_unit_price'));
        $price = $part === null ? null : $this->moneyParts([(int) $part])->first((int) $part, $s->field('money_amount'));
        $count = (float) ($rows->first($purchase, $s->field('purchase_quantity')) ?? 1);

        return is_numeric($price) ? (float) $price * ($count > 0.0 ? $count : 1.0) : 0.0;
    }

    /**
     * D-1681, Stefan 03.12. «dann muss es zurück in den Wareneingang … nur möglich, solange da nichts rausgebucht ist»: a set
     * received goes back to the goods receipt as a whole — head and sub-lots — and what it held is handed back as the rows to
     * enter again. Refused, with nothing changed, once any of its lots was used.
     *
     * @return array{order: int, purchase: int, rows: list<array{thing: int, quantity: float}>}
     */
    public function reopenSet(int $head): array
    {
        $s        = $this->structure();
        $purchase = (int) ((($this->modelRecords([$head]) ?? new Table([]))->first($head, $s->field('lot_purchase'))) ?? 0);
        $order    = 0;

        foreach ($this->table('order')->ids() as $id) {
            if (in_array((string) $purchase, $this->table('order')->all($id, $s->field('order_lines')), true)) {
                $order = $id;
                break;
            }
        }

        if ($purchase <= 0 || $order <= 0) {
            throw StockError::setAlreadyUsed($head);
        }

        $rows = array_map(static fn (array $held): array => ['thing' => $held['thing'], 'quantity' => $held['quantity']], $this->setHoldings([$head])[$head] ?? []);
        $done = (new InboundService($this))->unbookFree($order, [$purchase]);

        if (! in_array($purchase, $done['done'], true)) {
            throw StockError::setAlreadyUsed((int) ($done['skipped'][$purchase] ?? $head));
        }

        return ['order' => $order, 'purchase' => $purchase, 'rows' => $rows];
    }

    /**
     * D-1058: closes one purchase of an order without stock, with its reason — or opens it again.
     *
     * @return array<string, mixed> the modeller's answer
     */
    public function closeWithoutStock(int $order, int $purchase, string $reason): array
    {
        $s = $this->structure();

        if (! $s->hasField('purchase_not_stocked')) {
            throw StockError::notConfigured('fields.purchase_not_stocked');
        }

        return $this->modelWrite((new NotStocked($s))->close($order, $purchase, $reason, $this->table('order'), $this->table('purchase'), $this->receivedPurchases()));
    }

    /**
     * His word 2026-12-03: every open purchase of these orders closed without stock with one reason — one write for all.
     *
     * @param list<int> $orders
     * @return array<string, mixed> the modeller's answer
     */
    public function closeOrdersWithoutStock(array $orders, string $reason): array
    {
        $s = $this->structure();

        if (! $s->hasField('purchase_not_stocked')) {
            throw StockError::notConfigured('fields.purchase_not_stocked');
        }

        $rule    = new NotStocked($s);
        $changes = [];

        foreach ($orders as $order) {
            array_push($changes, ...$rule->closeAll($order, $reason, $this->table('order'), $this->table('purchase'), $this->receivedPurchases()));
        }

        return $this->modelWrite($changes);
    }

    /** How many purchases of an order are closed without stock — whether its way back is offered. */
    public function closedPurchasesOf(int $order): int
    {
        $s      = $this->structure();
        $closed = NotStocked::purchases($s, $this->table('purchase'));

        return count(array_filter($this->table('order')->all($order, $s->field('order_lines')), static fn (string $p): bool => isset($closed[(int) $p])));
    }

    /** How many purchases of an order are still open — neither booked nor closed without stock. */
    public function openPurchasesOf(int $order): int
    {
        $s      = $this->structure();
        $closed = NotStocked::purchases($s, $this->table('purchase'));
        $open   = array_filter(array_map('intval', $this->table('order')->all($order, $s->field('order_lines'))), static fn (int $p): bool => ! isset($closed[$p]));
        // D-1692 (Stefan 09.12. «2 zeilen brauche fast 3 sekunden»): asked for every row of «Bestellen» and on a draft's page; a
        // purchase no lot names is not received, so the book is read only when one of these purchases has a lot at all — asked
        // of the modeller for these purchases alone, or from the lots when they are read already.
        $named = $this->referringTo(array_values($open), 'lot_purchase', 'lot');

        if ($named === null) {
            $lots  = $this->table('lot');
            $field = $s->field('lot_purchase');

            if ($this->bookedPurchases === null || $this->bookedPurchases[0] !== $lots) {
                $this->bookedPurchases = [$lots, array_fill_keys(array_map(static fn (int $lot): int => (int) $lots->first($lot, $field), $lots->ids()), true)];
            }

            $named = array_intersect_key(array_flip($open), $this->bookedPurchases[1]);
        }

        if ($named === []) {
            return count($open);
        }

        $done = $this->receivedPurchases();

        return count(array_filter($open, static fn (int $p): bool => ! isset($done[$p])));
    }

    /**
     * D-1611: the way back — every purchase of these orders closed without stock is open again, one write.
     *
     * @param list<int> $orders
     * @return array<string, mixed> the modeller's answer
     */
    public function reopenOrdersForStock(array $orders): array
    {
        $s       = $this->structure();
        $rule    = new NotStocked($s);
        $changes = [];

        foreach ($orders as $order) {
            array_push($changes, ...$rule->reopenAll($order, $this->table('order'), $this->table('purchase'), $this->receivedPurchases()));
        }

        return $this->modelWrite($changes);
    }

    /** @return array<string, mixed> the modeller's answer */
    public function reopenForStock(int $order, int $purchase): array
    {
        $s = $this->structure();

        return $this->modelWrite((new NotStocked($s))->reopen($order, $purchase, $this->table('order'), $this->table('purchase'), $this->receivedPurchases()));
    }

    /** D-1030: the storage places as a tree, read once per request. */
    public function locationTree(): LocationTree
    {
        if ($this->locationTree !== null) {
            return $this->locationTree;
        }

        $s      = $this->structure();
        $places = $this->table('location');

        return $this->locationTree = LocationTree::from($s, $places, $this->recordLabels(LocationTree::projectIds($s, $places)), $this->placeTypes())
            // D-1267: a place deleted while old bookings still name it.
            ->withUnknownName(static fn (int $id): string => sprintf(/* translators: %d: record id of the deleted place */ __('deleted place #%d', 'taxmod-stock'), $id));
    }

    /** @var array<int, int> D-1644 S3: lot → the group of its material, filled by {@see rememberLots()} */
    private array $groupOfLot = [];

    /** D-1644 S3: the ledger of the lots named to {@see rememberLots()} */
    private ?Ledger $lotsLedger = null;

    /**
     * D-1644 S3: what {@see labelRule()} asks about these lots — their materials' groups and Bauform, where they lie — read for
     * just these lots in one go. Profiled 02.12. on an order page: the label buttons of its lots built all materials (8 690
     * rows) and the whole book.
     *
     * @param list<int> $lots
     */
    public function rememberLots(array $lots): void
    {
        $thingOf          = $this->thingsOfLots($lots);
        $things           = array_values(array_unique(array_filter($thingOf)));
        $nodes            = $things === [] ? [] : ($this->things !== null ? array_filter(array_combine($things, array_map(fn (int $t): ?int => $this->things()->nodeOf($t), $things))) : $this->modelNodesOf($things));
        $this->lotsLedger = $this->ledgerOf(array_keys($thingOf));
        $this->rememberForms($things, $nodes);

        foreach ($thingOf as $lot => $thing) {
            $this->groupOfLot[$lot] = (int) ($nodes[$thing] ?? 0);
        }
    }

    /**
     * D-1519: the print rule that holds for this label — of a material (`material`), of a lot of it (`lot`), of a place (`location`,
     * `$record` the place, `$placeType` its type, D-1563) — or null: no rule holds, or the labels module asks none (an older one answers no rules at all).
     * `$lot`: the lot a lot label is for (D-1576: where it lies).
     *
     * @return array{id: int, name: string, label: int, copies: int|null, printer: int}|null
     */
    public function labelRule(string $kind, int $record, int $placeType = 0, int $lot = 0): ?array
    {
        $labels = $this->labelTemplates();
        if (! method_exists($labels, 'ruleFor')) {
            return null;
        }
        $s = $this->structure();
        if ($kind === 'location') {
            $tree  = $this->locationTree();
            $above = [];
            for ($at = $tree->parentOf($record); $at > 0 && ! in_array($at, $above, true) && $at !== $record; $at = $tree->parentOf($at)) {
                $above[] = $at;
            }

            $from  = [];
            if ($placeType > 0) {
                $types = $this->placeTypes();
                foreach (['type_label_template' => $types->labelTemplateOf($placeType), 'type_label_copies' => $types->labelCopiesOf($placeType)] as $field => $value) {
                    if ($s->hasField($field)) {
                        $from[$s->field($field)] = $value;
                    }
                }
            }

            return $labels->ruleFor(LabelQuestion::forPlace($s->node('location'), $placeType, $record, $above, $from));
        }
        // D-1644 S3: a lot named to rememberLots() answers from what was read for it; else the whole materials and book.
        $known = $kind === 'lot' && $lot > 0 && isset($this->groupOfLot[$lot]);
        $known || $this->rememberForms([$record]);
        $group = $known ? $this->groupOfLot[$lot] : (int) ($this->things()->nodeOf($record) ?? 0);
        $form  = $this->forms[$record] ?? 0;

        // D-1576: where it lies rides along too, for a filter on the lot's «Lagerort» — from the book, built once (CD-7).
        $ledger = $known && $this->lotsLedger !== null ? $this->lotsLedger : $this->ledger();
        $places = [];
        foreach ($kind === 'lot' && $lot > 0 ? [$lot] : $ledger->lotsOf($record) as $one) {
            $places = [...$places, ...array_keys(array_filter($ledger->placesOf($one), static fn (float $q): bool => $q > 0.0))];
        }
        $lying = $s->hasField('lot_location') ? LabelQuestion::lyingAt($s->field('lot_location'), $places, $this->locationTree()) : [];

        // D-1548: the material itself rides along, so the filters of a print rule read its values.
        return $labels->ruleFor(['record' => $record] + $lying + ($kind === 'lot'
            ? LabelQuestion::forLot($s->node('lot'), $this->tree(), $group, $this->formTree(), $form)
            : LabelQuestion::forMaterial($this->tree(), $group, $this->formTree(), $form)));
    }

    /**
     * D-1558 (INF-137): the groups marked «Nach Wareneingang testen» themselves (D-1259) that are no test rule's node yet — taken
     * over once by a data job, then the group property no longer counts. Inherited marks need no rule of their own.
     *
     * @return list<int> the groups, in the order of the tree
     */
    public function testRuleProposals(): array
    {
        $groups = array_map('intval', array_keys($this->groupParents()));
        $own    = array_keys(array_filter($this->modelOwnProperties($groups, self::TEST_PROPERTY), static fn (bool|int $on): bool => $on === true));
        $taken  = array_map(static fn (array $rule): int => $rule['conditions'][TestRules::NODE] ?? 0, $this->testRules()->book);

        return array_values(array_filter($groups, static fn (int $g): bool => in_array($g, $own, true) && ! in_array($g, $taken, true)));
    }

    /**
     * D-1519 R2, D-1558 (INF-137): today's preselections as print rules, for the one-time takeover — Bauform before group, as the
     * way of today decides, the deeper node before the one above it, then the place types. Read once each (CD-7).
     *
     * @return list<array{name: string, for: int, form?: int, group?: int, place_type?: int, label: int, copies?: int|null}>
     */
    public function labelRuleProposals(): array
    {
        $s      = $this->structure();
        $out    = [];
        $kinds  = [];
        if ($s->hasNode('material_root')) {
            $kinds[] = [self::MATERIAL_LABEL_PROPERTY, $s->node('material_root'), __('Material', 'taxmod-stock')];
        }
        $kinds[] = [self::LOT_LABEL_PROPERTY, $s->node('lot'), __('Lot', 'taxmod-stock')];
        foreach ([['form', $this->formTree(), __('Package', 'taxmod-stock')], ['group', $this->tree(), __('Group', 'taxmod-stock')]] as [$condition, $tree, $word]) {
            $deepFirst = array_keys($tree);
            usort($deepFirst, static fn (int $a, int $b): int => count(LabelQuestion::path($tree, $b)) <=> count(LabelQuestion::path($tree, $a)) ?: $a <=> $b);
            foreach ($kinds as [$key, $for, $kind]) {
                $own = $deepFirst === [] ? [] : $this->modelOwnProperties($deepFirst, $key);
                foreach ($deepFirst as $node) {
                    $label = $own[$node] ?? null;
                    if (is_int($label) && $label > 0) {
                        $out[] = ['name' => sprintf('%s · %s %s', $kind, $word, (string) ($tree[$node]['name'] ?? '#' . $node)), 'for' => $for, $condition => $node, 'label' => $label];
                    }
                }
            }
        }
        if ($s->hasField('location_place_type')) {
            $types = $this->placeTypes();
            foreach ($types->names() as $type => $name) {
                $label = $types->labelTemplateOf($type);
                if ($label > 0) {
                    $copies = $types->labelCopiesOf($type);
                    $out[]  = ['name' => sprintf('%s · %s', __('Place type', 'taxmod-stock'), $name), 'for' => $s->node('location'), 'place_type' => $type, 'label' => $label, 'copies' => $copies > 0 ? $copies : null];
                }
            }
        }

        return $out;
    }

    /**
     * D-1153, D-1159: the labels with their printers, as the labels module answers them (D-1296: the stock keeps no copy).
     * Without the module, or while the model has no labels, there are none.
     */
    public function labelTemplates(): \TaxmodLabel\Core\LabelCatalog|NoLabels
    {
        if ($this->labelTemplates !== null) {
            return $this->labelTemplates;
        }
        $answer = apply_filters('taxmod_label_catalog', null);

        return $this->labelTemplates = $answer instanceof \TaxmodLabel\Core\LabelCatalog ? $answer : new NoLabels();
    }

    /**
     * D-1178: the packs of the things handled in packs; the others are left out.
     *
     * @param list<int> $things
     * @return array<int, Pack>
     */
    public function packsOf(array $things): array
    {
        $s   = $this->structure();
        $alt = $s->hasField('lager_alt_unit') && $s->hasField('lager_unit_factor');

        if (! $s->hasField('lager_pack_content') && ! $alt) {
            return [];
        }

        $known = $this->things();
        $lager = $this->table('lager');
        $out   = [];
        $other = [];

        foreach (array_unique($things) as $thing) {
            $record = $known->lagerOf($thing);
            $pack   = $s->hasField('lager_pack_content') ? Pack::of($s, $lager, $record) : null;

            if ($pack !== null) {
                $out[$thing] = $pack;
            } elseif ($alt && $record !== null) {
                $other[$thing] = $record;
            }
        }

        return $out + ($other === [] ? [] : $this->otherUnitPacks($other));
    }

    /**
     * 2.0 item 15 (provisional): «Alternative Einheit» with «Umrechnungsfaktor» (act 894660) where the Lager has no pack of its
     * own — a roll of 5000 or a box of 100 is handled like a pack (D-1178): the goods receipt counts these units, the stock stays
     * in pieces and shows «3 × Rolle + 0». Only a whole factor of 2 or more: a pack holds whole pieces; others stay as they are.
     *
     * @param array<int, int> $records thing → its Lager record
     * @return array<int, Pack>
     */
    private function otherUnitPacks(array $records): array
    {
        $s       = $this->structure();
        $lager   = $this->table('lager');
        $factors = [];

        // Zwischenlauf 4 («Eingebucht» +300 ms with the act's fields): the factor comes from the Lager table already read; only
        // the few records with a whole factor ask the model for their unit's name — not every material of the page.
        foreach ($records as $thing => $record) {
            $factor = (float) ($lager->first($record, $s->field('lager_unit_factor')) ?? 0);

            if ($factor >= 2.0 && abs($factor - round($factor)) < 1e-9) {
                $factors[$thing] = (int) round($factor);
            }
        }

        if ($factors === []) {
            return [];
        }

        $words = $this->fieldWords(array_values(array_unique(array_intersect_key($records, $factors))), ['lager_alt_unit'])['lager_alt_unit'] ?? [];
        $out   = [];

        foreach ($factors as $thing => $factor) {
            $out[$thing] = new Pack(trim((string) ($words[$records[$thing]] ?? '')), $factor);
        }

        return $out;
    }

    /** @var array<int, ?Pack> thing → its bought unit, read once a request (CD-7) */
    private array $boughtUnits = [];

    /**
     * The pieces one bought unit of a material holds, where it is more than one: the Lager's own pack (D-1178). The goods
     * receipt books a unit as these pieces, and «Nachbestellen» orders whole units (Prüftor-Befunde #14, #15).
     *
     * D-1724 (Stefan 06.12.): a strip is kept as a strip — «Teilbar nach» (D-1596) no longer makes a bought 1×40 into 40
     * pins; pins count only when cutting it («Zerlegen», «Ablängen»).
     *
     * @param list<int> $things
     * @return array<int, Pack> only the materials bought in units of more than one piece
     */
    public function boughtUnits(array $things): array
    {
        $missing = array_values(array_diff(array_unique($things), array_keys($this->boughtUnits)));

        if ($missing !== []) {
            $packs = $this->packsOf($missing);

            foreach ($missing as $thing) {
                $this->boughtUnits[$thing] = $packs[$thing] ?? null;
            }
        }

        return array_filter(array_intersect_key($this->boughtUnits, array_flip($things)));
    }

    /** D-1123: the kinds of place; none while the model has no node for them. */
    public function placeTypes(): PlaceTypes
    {
        $s = $this->structure();

        if (! $s->hasNode('location_type')) {
            return new PlaceTypes();
        }

        if ($this->placeTypes !== null) {
            return $this->placeTypes;
        }

        $parts   = $s->hasNode('location_type_part') ? $this->table('location_type_part') : new Table([]);
        // D-1339: only the unit values the parts point at, one read (CD-7), not every amount of the model.
        $amounts = $s->hasField('part_quantity') && $s->hasNode('money')
            ? $this->recordsOf('money', array_values(array_filter(array_map(static fn (int $part): int => (int) $parts->first($part, $s->field('part_quantity')), $parts->ids()))))
            : new Table([]);

        return $this->placeTypes = PlaceTypes::from($s, $this->table('location_type'), $parts, $amounts);
    }

    /**
     * D-1158, D-1169: the places of $places whose kind does not fit into the kind of $parent, by the calculation that kind
     * chooses. A place without sizes, or one in other units, is left out.
     *
     * @param list<int> $places
     * @return list<int>
     */
    public function misfits(array $places, int $parent): array
    {
        $into = $this->typeOfPlace($parent);

        if ($into <= 0) {
            return [];
        }

        $fit = $this->placeFit();

        return array_values(array_filter($places, fn (int $place): bool => $fit->fits($this->typeOfPlace($place), $into) === false));
    }

    /** D-1158, D-1169: whether a new place of $type fits into $parent; null where nothing can be said. */
    public function fitsNew(int $type, int $parent): ?bool
    {
        $into = $this->typeOfPlace($parent);

        return $type <= 0 || $into <= 0 ? null : $this->placeFit()->fits($type, $into);
    }

    /** D-1169: how loudly the kind of $parent says that something does not fit. */
    public function fitLevelOf(int $parent): FitLevel
    {
        $into = $this->typeOfPlace($parent);

        return $into > 0 ? $this->placeFit()->levelOf($into) : FitLevel::Warning;
    }

    /** D-1169: refuses before anything is written when the kind of $parent says «Fehler» and something does not fit. */
    private function guardFit(array $places, int $type, int $parent): void
    {
        if ($this->typeOfPlace($parent) <= 0 || $this->fitLevelOf($parent) !== FitLevel::Error) {
            return;
        }

        if ($type > 0 ? $this->fitsNew($type, $parent) === false : $this->misfits($places, $parent) !== []) {
            throw StockError::doesNotFit($parent);
        }
    }

    private function typeOfPlace(int $place): int
    {
        $s = $this->structure();

        if ($place <= 0 || ! $s->hasNode('location_type') || ! $s->hasNode('dimension') || ! $s->hasField('location_place_type')) {
            return 0;
        }

        return (int) $this->table('location')->first($place, $s->field('location_place_type'));
    }

    private function placeFit(): PlaceFit
    {
        $s = $this->structure();

        return PlaceFit::from($s, $this->table('location_type'), $this->table('dimension'), $this->table('money'));
    }

    /**
     * D-1123: a new kind of place, by its name; its other fields are filled in the record editor.
     *
     * @return array<string, mixed> the modeller's answer
     */
    public function createPlaceType(string $name): array
    {
        $s    = $this->structure();
        $name = trim($name);

        if ($name === '' || ! $s->hasNode('location_type')) {
            throw StockError::placeWithoutName();
        }

        $values = [(string) $s->field('label') => $name] + ($s->hasField('type_movable') ? [(string) $s->field('type_movable') => '0'] : []);

        return $this->modelWrite([
            ['op' => 'create_record', 'ref' => 'art', 'node' => (string) $s->node('location_type')],
            ['op' => 'set_values', 'record' => '@art', 'values' => $values],
        ]);
    }

    /**
     * D-1130: «Kopieren» of a kind of place, under its new name.
     *
     * @return int the copy
     */
    public function copyPlaceType(int $type, string $name): int
    {
        $answer = $this->modelWrite((new LocationChanges($this->structure()))->copyType($type, $name, $this->placeTypes()));

        return (int) ($answer['refs']['kopie'] ?? 0);
    }

    /** @var array<int, array<int, array{name: string, parent: int, class: string, hidden: bool}>> root → its tree, {@see self::groupChooser()} */
    private array $groupTrees = [];

    /**
     * The trees of the choosers drawn with `$shared` since the last call, as the modeller's templates — for the end of a
     * piece with a chooser per row, outside every form. Measured 2026-11-18 on «Angekommen»: each purchase row drew every
     * place again and each row without a material every group — 7 MB for 30 purchases, 880 statements.
     */
    public function sharedTrees(): string
    {
        return (string) apply_filters('taxmod_shared_templates', '');
    }

    /**
     * D-1186, A4: the one way to choose a place — the modeller's record chooser over the place tree, with its search; a plain
     * select only while the model has no tree of places or the modeller offers no chooser. Empty means «none» (or the top level).
     *
     * @param list<int> $exclude places left out with everything under them
     * @param string    $title   what the dialog chooses, «Wählen: …»; empty: «Lagerort»
     */
    public function placeChooser(string $name, int $chosen = 0, string $form = '', array $exclude = [], array $preferred = [], bool $inline = false, bool $shared = false, string $title = ''): string
    {
        try {
            $s = $this->structure();
            $this->places();
        } catch (StockError) {
            return SelectMarkup::of($name, [], editable: false, nothingWord: '—');
        }

        if ($s->hasField('location_parent')) {
            $choice = (string) apply_filters('taxmod_record_chooser', '', array_filter([
                'name'         => $name,
                'node'         => $s->node('location'),
                'parent_field' => $s->field('location_parent'),
                'label_field'  => $this->placeWords(),
                // F42 rest: a place laid still is chosen no more, unless it is the one chosen already.
                'exclude'      => array_values(array_unique([...$exclude, ...array_diff(array_keys($this->retiredPlaces()), [$chosen])])),
                'preselected'  => $chosen,
                'form'         => $form,
                // D-1360: the material's Standard-Lagerorte on top as «Bevorzugt» (modeller 0.2.95; an older one ignores it).
                'preferred'    => $preferred,
                // The tree inline when a caller asks; in a dialog the modeller draws it standing anyway (D-1467).
                'inline'       => $inline,
                // The tree once per page, however many rows open it ({@see self::sharedTrees()}); an older modeller ignores it.
                'shared'       => $shared && $form !== '' && ! $inline,
                // Stefan 03.12. «Wählen: Bauteile»: the dialog names what is chosen, not the first place of the tree (D-1436).
                'title'        => $title !== '' ? $title : __('Storage place', 'taxmod-stock'),
                // Stefan 02.01.2027 («WA Platinen», «Warenausgang»): the tree's search also finds a place by its Beschreibung (modeller 1.9.50+).
                'search_fields' => $s->hasField('description') ? [$s->field('description')] : [],
            ], static fn (mixed $v): bool => $v !== '' && $v !== 0 && $v !== [] && $v !== false));

            if ($choice !== '') {
                // Stefan 2026-12-28: a scanned place or box label lands in the place a process waits for, not on the box's page.
                return self::scanTarget($choice, ['O', 'K']);
            }
        }

        $hidden = [];

        foreach ($exclude as $place) {
            $hidden = [...$hidden, ...$this->locationTree()->withAllBelow($place)];
        }

        return SelectMarkup::of($name, array_diff_key($this->places(), array_flip($hidden)), $chosen > 0 ? (string) $chosen : null, formId: $form, nothingWord: '—');
    }

    /**
     * Stefan 2026-12-28 «Scan-Modul zentral in den Kopf»: a process field marked for the head's scan — a code of these kinds goes into it
     * instead of opening its record. An older modeller without the head field draws the field as it is.
     *
     * @param list<string> $takes label letters, `gtin` for an EAN
     */
    public static function scanTarget(string $field, array $takes): string
    {
        return class_exists(\Taxmod\WordPress\Admin\HeadScan::class) ? \Taxmod\WordPress\Admin\HeadScan::target($field, $takes) : $field;
    }

    /**
     * D-1150: the fields that name a place in the modeller's tree — its short mark, then its Bezeichnung.
     *
     * @return int|list<int>
     */
    public function placeWords(): int|array
    {
        $s = $this->structure();

        return $s->hasField('location_short') ? [$s->field('location_short'), $s->field('label')] : $s->field('label');
    }

    /** @return array<int, string> every place by its path and project, in tree order — what a place chooser offers */
    public function places(): array
    {
        return $this->locationTree()->labels();
    }

    /**
     * D-1139: every place that names a project itself, with that project.
     *
     * @return array<int, int> place → project record
     */
    public function projectBoxes(): array
    {
        $s = $this->structure();

        if (! $s->hasField('location_project')) {
            return [];
        }

        $places = $this->table('location');
        $out    = [];

        foreach ($places->ids() as $id) {
            $project = (int) $places->first($id, $s->field('location_project'));

            if ($project > 0) {
                $out[$id] = $project;
            }
        }

        return $out;
    }

    /**
     * D-1301: every project box with its project, its path and the pieces lying in it and in every place below it, for the
     * manufacturing module. One ledger and one tree for all boxes (CD-7).
     *
     * Without pieces (D-1582 reserve asks only whose box it is) the book is not read: profiled 26.12. live, a reserve read the
     * whole book (≈ 100 000 rows, 22 MB) for the one project number it passes on.
     *
     * @return array<int, array{project: int, label: string, pieces?: float}> place → its box
     */
    public function projectBoxSummary(bool $pieces = true): array
    {
        $boxes = $this->projectBoxes();

        if ($boxes === []) {
            return [];
        }

        if (! $pieces) {
            $tree = $this->locationTree();
            $out  = [];

            foreach ($boxes as $place => $project) {
                $out[$place] = ['project' => $project, 'label' => $tree->pathOf($place)];
            }

            return $out;
        }

        $ledger = $this->ledger();

        // Profiled 11.12. (order page «Bereitstellung», 4 s, 69 %): asked once per material row, each time walking the whole book
        // per box. Now the pieces per place in one pass, summed per box, and held for the book it was read from.
        if ($this->boxSummary !== null && $this->boxSummary[0] === $ledger) {
            return $this->boxSummary[1];
        }

        $tree    = $this->locationTree();
        $byPlace = [];

        foreach ($ledger->stockByPlace() as $lot => $at) {
            if ($ledger->thingOf($lot) === null) {
                continue;
            }

            foreach ($at as $place => $quantity) {
                $byPlace[$place] = ($byPlace[$place] ?? 0.0) + $quantity;
            }
        }

        $out = [];

        foreach ($boxes as $place => $project) {
            $out[$place] = ['project' => $project, 'label' => $tree->pathOf($place), 'pieces' => array_sum(array_intersect_key($byPlace, array_flip($tree->withAllBelow($place))))];
        }

        $this->boxSummary = [$ledger, $out];

        return $out;
    }

    /** D-1139: a project's parts list; null while the model holds no way from a project to one. */
    public function projectBill(int $project): ?ProjectBill
    {
        $s = $this->structure();

        if (! ProjectBill::isModelled($s) || ! $s->hasNode('project') || ! $s->hasNode('board') || ! $s->hasNode('board_revision') || ! $s->hasNode('bom_position')) {
            return null;
        }

        return ProjectBill::of($s, $this->table('project'), $this->table('board'), $this->table('board_revision'), $this->table('bom_position'), $project);
    }

    /** @return array<int, float> D-1139: thing → pieces lying on the place and on every place in it */
    public function presentIn(int $place): array
    {
        return $this->presentInEach([$place])[$place] ?? [];
    }

    /**
     * D-1139 for many boxes at once: one ledger and one place tree for all of them (CD-7), as the manufacturing asks.
     *
     * @param list<int> $boxes
     * @return array<int, array<int, float>> box → thing → pieces lying on it and on every place in it
     */
    public function presentInEach(array $boxes): array
    {
        if ($boxes === []) {
            return [];
        }

        $tree   = $this->locationTree();
        $ledger = $this->ledgerAt(array_merge(...array_map(static fn (int $box): array => $tree->withAllBelow($box), $boxes)));
        $out    = [];

        foreach ($boxes as $box) {
            $out[$box] = ProjectBill::present($ledger, $tree->withAllBelow($box));
        }

        return $out;
    }

    /**
     * D-1199: the names of what lies on each place and on every place in it, for its label — the materials and the categories
     * they stand in. One ledger, one read for the nodes and one per node for the names, however many places (CD-7).
     *
     * @param list<int> $places
     * @return array<int, array{categories: list<string>, materials: list<string>}>
     */
    public function placeContents(array $places): array
    {
        $ledger = $this->ledger();
        $tree   = $this->locationTree();
        $byPlace = [];

        foreach ($places as $place) {
            $byPlace[$place] = array_keys(array_filter(ProjectBill::present($ledger, $tree->withAllBelow($place)), static fn (float $pieces): bool => $pieces > 0));
        }

        $things = array_values(array_unique(array_merge([], ...array_values($byPlace))));
        $nodes  = $things === [] ? [] : $this->nodesOf($things);
        $names  = $things === [] ? [] : $this->recordLabels($things, $nodes);
        $model  = $things === [] ? [] : $this->tree();
        $out    = [];

        foreach ($byPlace as $place => $ids) {
            $out[$place] = [
                'categories' => array_values(array_unique(array_map(static fn (int $thing): string => (string) ($model[$nodes[$thing] ?? 0]['name'] ?? ''), $ids))),
                'materials'  => array_values(array_map(static fn (int $thing): string => $names[$thing] ?? '', $ids)),
            ];
        }

        return $out;
    }

    /** @return array<int, string> the projects a box can belong to; empty while the structure names no project node */
    public function projects(): array
    {
        return $this->structure()->hasNode('project') ? $this->labels('project') : [];
    }

    /** @return array<string, mixed> the modeller's answer */
    public function createPlace(string $name, int $parent, bool $movable, int $project, bool $reserved = false, int $type = 0, bool $inventoryOpen = false): array
    {
        $this->guardFit([], $type, $parent);

        return $this->modelWrite((new LocationChanges($this->structure()))->create($name, $parent, $movable, $project, $this->locationTree(), $this->table('location'), $reserved, $type, $this->placeTypes(), $inventoryOpen));
    }

    /** Stefan 07.12.2026 «Inventur-Flag an Platz»: the places whose count is open, read once per request. */
    public function inventoryOpen(): \TaxmodStock\Core\InventoryOpen
    {
        return $this->inventoryOpen ??= \TaxmodStock\Core\InventoryOpen::from($this->structure(), $this->table('location'), $this->locationTree());
    }

    /**
     * «Inventur abgeschlossen» (`$open` false) or «Inventur wieder öffnen» (true, D-1611) on the places named, in one act.
     *
     * @param list<int> $places
     * @return array<string, mixed> the modeller's answer
     */
    public function setInventoryOpen(array $places, bool $open): array
    {
        if ($places === []) {
            throw StockError::notALocation(0);
        }

        return $this->modelWrite((new LocationChanges($this->structure()))->inventoryOpen($places, $open, $this->table('location')));
    }

    /** D2 (D-1320): «Unterplätze anlegen» — what the place's type brings along, for a place without places inside. */
    public function createSubPlaces(int $place): array
    {
        $s    = $this->structure();
        $type = $s->hasField('location_place_type') ? (int) $this->table('location')->first($place, $s->field('location_place_type')) : 0;

        return $this->modelWrite((new LocationChanges($s))->bringInto($place, $type, $this->placeTypes(), $this->locationTree(), $this->table('location')));
    }

    /** The kind a place is of, 0 for none. */
    public function kindOf(int $place): int
    {
        $s = $this->structure();

        return $s->hasField('location_place_type') ? (int) $this->table('location')->first($place, $s->field('location_place_type')) : 0;
    }

    /**
     * D-1337: the short marks proposed for the place and every place inside it whose own is still empty — never one typed.
     *
     * @return array<int, string> place → proposal; none without the field «Kürzel» or without a proposal
     */
    public function shortProposals(int $place): array
    {
        $s = $this->structure();

        if (! $s->hasField('type_short') || ! $s->hasField('location_short') || ! $s->hasField('location_place_type') || ! $s->hasNode('location_type')) {
            return [];
        }

        $tree   = $this->locationTree();
        $places = $this->table('location');
        $types  = $this->table('location_type');
        $kinds  = [];
        $shorts = [];

        foreach ($places->ids() as $id) {
            $kinds[$id] = (int) $places->first($id, $s->field('location_place_type'));
        }

        foreach ($types->ids() as $id) {
            $shorts[$id] = (string) $types->first($id, $s->field('type_short'));
        }

        $out = [];

        foreach ($tree->withAllBelow($place) as $id) {
            $proposal = $tree->shortOf($id) === '' ? ShortMarks::proposed($id, $tree, $kinds, $shorts) : '';

            if ($proposal !== '') {
                $out[$id] = $proposal;
            }
        }

        return $out;
    }

    /** D-1337: «Kurzzeichen erzeugen» — the proposals written in one act; what was typed stays. */
    public function fillShortMarks(int $place): array
    {
        $proposals = $this->shortProposals($place);

        if ($proposals === []) {
            throw StockError::nothingToBook();
        }

        $field = (string) $this->structure()->field('location_short');

        return $this->modelWrite(array_map(static fn (int $id, string $short): array => ['op' => 'set_values', 'record' => (string) $id, 'values' => [$field => $short]], array_keys($proposals), $proposals));
    }

    /**
     * D-1095: a place dragged before or after a sibling — the siblings get their ranks 1…n in the new order, in one write.
     *
     * @return array<string, mixed>
     */
    public function rankPlace(int $place, int $target, bool $after): array
    {
        $s = $this->structure();

        if (! $s->hasField('location_order')) {
            throw StockError::nothingToBook();
        }

        $tree   = $this->locationTree();
        $parent = $tree->parentOf($target);

        if ($place === $target || ! isset($this->places()[$place]) || $tree->parentOf($place) !== $parent) {
            throw StockError::notSameLevel($place);
        }

        $siblings = array_values(array_filter($tree->childrenOf($parent), static fn (int $id): bool => $id !== $place));
        $at       = (int) array_search($target, $siblings, true) + ($after ? 1 : 0);
        array_splice($siblings, $at, 0, [$place]);
        $field = (string) $s->field('location_order');

        return $this->modelWrite(array_map(static fn (int $id, int $rank): array => ['op' => 'set_values', 'record' => (string) $id, 'values' => [$field => (string) ($rank + 1)]], $siblings, array_keys($siblings)));
    }

    /**
     * D-1338: the colours a place shows — its own, else its kind's; `inherited` says which.
     *
     * @return array{colours: list<string>, inherited: bool}
     */
    public function coloursOf(int $place): array
    {
        $s    = $this->structure();
        $own  = $s->hasField('location_colour') ? array_map('intval', $this->table('location')->all($place, $s->field('location_colour'))) : [];
        $kind = $own === [] && $s->hasField('type_colour') && $s->hasNode('location_type') && ($type = $this->kindOf($place)) > 0
            ? array_map('intval', $this->table('location_type')->all($type, $s->field('type_colour'))) : [];
        $ids  = array_values(array_filter($own === [] ? $kind : $own));
        $names = $ids === [] ? [] : $this->recordLabels($ids);

        return ['colours' => array_values(array_map(static fn (int $id): string => (string) ($names[$id] ?? '#' . $id), $ids)), 'inherited' => $own === [] && $ids !== []];
    }

    /** D2: whether «Unterplätze anlegen» has something to do — a type with parts, no place inside yet. */
    public function canCreateSubPlaces(int $place): bool
    {
        $s    = $this->structure();
        $type = $s->hasField('location_place_type') ? (int) $this->table('location')->first($place, $s->field('location_place_type')) : 0;

        return $type > 0 && $this->placeTypes()->partsOf($type) !== [] && count($this->locationTree()->withAllBelow($place)) === 1;
    }

    /**
     * D-1130: «Kopieren» of a place, with its places inside or without; nothing that lies there comes along.
     *
     * @return int the copy of the place
     */
    /**
     * D-1093, his word «löschen mit vorsicht dann muss bestand im ast hochwandern»: what deleting a place does — what lies
     * there goes to its parent, the materials and groups that name it as their usual place name the parent. The places
     * inside hang at the parent, or — his word 2026-11-09 «unterort mit löschen» — go too, and what lies in them goes to
     * the parent as well. Read from what this request holds already; the groups in one read.
     *
     * @return array{parent: int, gone: list<int>, lots: list<TransferRow>, children: list<int>, lager: list<int>, groups: list<int>, refused: string}
     */
    public function placeDeletion(int $place, bool $withBelow = false): array
    {
        $s      = $this->structure();
        $tree   = $this->locationTree();
        $parent = $tree->parentOf($place);
        $gone   = $withBelow ? $tree->withAllBelow($place) : [$place];
        $lots   = [];

        foreach ($this->ledger()->stockByPlace() as $lot => $at) {
            foreach ($gone as $where) {
                if (($at[$where] ?? 0.0) > 0.0) {
                    $lots[] = new TransferRow($lot, $where, $parent, DecimalText::stored($at[$where]));
                }
            }
        }

        $lagerTable = $this->table('lager');
        // D-1360: a material whose Standard-Lagerorte name a place that goes, any of them.
        $lager      = $s->hasField('lager_location') ? array_values(array_filter($lagerTable->ids(), static fn (int $id): bool => array_intersect(array_map('intval', $lagerTable->all($id, $s->field('lager_location'))), $gone) !== [])) : [];
        $groups     = array_keys(array_filter($this->modelOwnProperties(array_keys($this->tree()), self::PLACE_PROPERTY), static fn (bool|int $at): bool => is_int($at) && in_array($at, $gone, true)));
        $settings   = [(int) ($this->locationSettings([])->unreferenced ?? 0), (int) ($this->testSettings([])->place ?? 0)];

        $refused = match (true) {
            $parent <= 0 && ($lots !== [] || $lager !== [] || $groups !== []) => __('a top-level place where something lies or that is a default storage place has no parent place for it to move to', 'taxmod-stock'),
            array_intersect($gone, $settings) !== [] => __('it is chosen in the basic settings (order items without material or test); choose another one there first', 'taxmod-stock'),
            default => '',
        };

        return ['parent' => $parent, 'gone' => $gone, 'lots' => $lots, 'children' => $withBelow ? [] : $tree->childrenOf($place), 'lager' => $lager, 'groups' => $groups, 'refused' => $refused];
    }

    /**
     * D-1093: deletes a place in one act, undoable — its stock goes to the parent as an «Umbuchung» (a box inside as an
     * «Umlagerung», D-1091), the places inside hang at the parent or go along, the materials and groups naming one of them
     * name the parent; a field of another module still pointing at one refuses (D-1268). Answers the parent, where the page
     * goes back to.
     */
    public function deletePlace(int $place, string $today, string $title, bool $withBelow = false): int
    {
        if (! $this->table('location')->has($place)) {
            throw StockError::notALocation($place);
        }

        $plan = $this->placeDeletion($place, $withBelow);

        if ($plan['refused'] !== '') {
            throw StockError::placeInUse($plan['refused']);
        }

        $s        = $this->structure();
        $parent   = $plan['parent'];
        $gone     = $plan['gone'];
        $tree     = $this->locationTree();
        $ledger   = $this->ledger();
        $bookings = $this->bookings($today);
        $rules    = new LocationChanges($s);
        $changes  = $plan['lots'] === [] ? [] : $bookings->transfer($plan['lots'], $title, $ledger, '', $this->reservedPlaces(), $this->boundLots(), 0, $this->reservations());

        $this->guardFit($plan['children'], 0, $parent);

        foreach ($plan['children'] as $child) {
            $changes = [...$changes, ...$rules->move($child, $parent, $tree, $this->table('location'))];

            if ($this->relocates() && $tree->isMovable($child)) {
                $changes = [...$changes, ...$bookings->relocate($child, $place, $parent, $title)];
            }
        }

        $lagerTable = $plan['lager'] === [] ? null : $this->table('lager');

        foreach ($plan['lager'] as $record) {
            // D-1360: only the entry naming the place that goes moves to its parent; the others stay, in their order.
            $changes[] = ['op' => 'set_values', 'record' => (string) $record, 'values' => [(string) $s->field('lager_location') => self::placesReplaced(
                array_map('intval', $lagerTable->all($record, $s->field('lager_location'))),
                static fn (int $at): int => in_array($at, $gone, true) ? $parent : $at
            )]];
        }

        foreach ($plan['groups'] as $node) {
            $changes[] = ['op' => 'set_setting', 'node' => $node, 'attribute' => self::PLACE_PROPERTY, 'value' => $parent > 0 ? (string) $parent : ''];
        }

        // D-1268: what still points at them once this act is done — history aside — is a field this module does not move.
        $left = [];

        foreach ($this->modelReferrersOf($gone) as $referrers) {
            foreach ($referrers as $id) {
                if (! in_array($id, [...$gone, ...$plan['children'], ...$plan['lager']], true)
                    && ! $this->table('lot')->has($id) && ! $this->table('line')->has($id) && ! $this->table('transaction')->has($id)) {
                    $left[$id] = $id;
                }
            }
        }

        if ($left !== []) {
            throw StockError::placeInUse(sprintf(/* translators: %s: record ids */ __('records %s still refer to it', 'taxmod-stock'), implode(', ', array_map(static fn (int $id): string => '#' . $id, array_values($left)))));
        }

        foreach ($gone as $record) {
            $changes[] = ['op' => 'remove_record', 'record' => (string) $record];
        }

        $this->modelWrite($changes);
        $this->planPlaces(array_map(static fn (int $at): int => $parent, array_filter($this->plannedPlaces(), static fn (int $at): bool => in_array($at, $gone, true))));

        return $parent;
    }

    /**
     * D-1315: what changing the kind of a place asks — the places inside it and how many the new kind brings along, the
     * ways to choose from (none preselected) and whatever already refuses it.
     *
     * @return array{old: int, new: int, ways: list<string>, refused: string}
     */
    public function placeKindChange(int $place, int $type): array
    {
        $tree  = $this->locationTree();
        $old   = count($tree->nestedBelow($place));
        $new   = $this->placeTypes()->has($type) ? count($this->placeTypes()->brought($type)) : 0;
        $gone  = array_keys(PlaceKindChange::targets($tree->nestedBelow($place), [], $old === 0 ? '' : PlaceKindChange::WAY_PARENT));
        $taken = array_intersect($gone, [(int) ($this->locationSettings([])->unreferenced ?? 0), (int) ($this->testSettings([])->place ?? 0)]);

        return [
            'old'     => $old,
            'new'     => $new,
            'ways'    => PlaceKindChange::ways($old),
            'refused' => $taken === [] ? '' : __('a sub-place is chosen in the basic settings (order items without material or test); choose another one there first', 'taxmod-stock'),
        ];
    }

    /**
     * D-1315 (Gesamtkonzept D3): the kind of a place changes; the new kind brings its places along, what lay in the old ones
     * goes there by the way chosen — only as an «Umbuchung» (D-1233) — and the old places go. Materials and groups naming an
     * old place name its new one. Checked before anything is written; two writes, as the second needs the new ids.
     */
    public function changePlaceKind(int $place, int $type, string $way, string $today, string $title): void
    {
        // Several writes, one booking: whole or not at all (Verbucher, his word 2026-11-30 19:18).
        $this->modelWhole(function () use ($place, $type, $way, $today, $title): void {
            $s      = $this->structure();
            $tree   = $this->locationTree();
            $places = $this->table('location');
            if (! $places->has($place)) {
                throw StockError::notALocation($place);
            }

            $plan   = $this->placeKindChange($place, $type);

            if ($plan['refused'] !== '') {
                throw StockError::placeInUse($plan['refused']);
            }

            $targets = PlaceKindChange::targets($tree->nestedBelow($place), $this->placeTypes()->has($type) ? $this->placeTypes()->brought($type) : [], $way);
            $gone    = array_keys($targets);
            $lagerOf = $s->hasField('lager_location') ? $this->table('lager') : new Table([]);
            $lager   = $s->hasField('lager_location') ? array_values(array_filter($lagerOf->ids(), static fn (int $id): bool => array_intersect(array_map('intval', $lagerOf->all($id, $s->field('lager_location'))), $gone) !== [])) : [];
            $left    = [];

            foreach ($gone === [] ? [] : $this->modelReferrersOf($gone) as $referrers) {
                foreach ($referrers as $id) {
                    if (! in_array($id, [...$gone, ...$lager], true) && ! $this->table('lot')->has($id) && ! $this->table('line')->has($id) && ! $this->table('transaction')->has($id)) {
                        $left[$id] = $id;
                    }
                }
            }

            if ($left !== []) {
                throw StockError::placeInUse(sprintf(/* translators: %s: record ids */ __('records %s still refer to a sub-place', 'taxmod-stock'), implode(', ', array_map(static fn (int $id): string => '#' . $id, array_values($left)))));
            }

            $refs   = (array) ($this->modelWrite((new LocationChanges($s))->changeKind($place, $type, $this->placeTypes(), $places))['refs'] ?? []);
            $to     = static fn (int $old): int => $targets[$old] === '' ? $place : (int) ($refs[$targets[$old]] ?? $place);
            $rows   = [];
            $ledger = $this->ledger();

            foreach ($ledger->stockByPlace() as $lot => $at) {
                foreach ($gone as $where) {
                    if (($at[$where] ?? 0.0) > 0.0) {
                        $rows[] = new TransferRow($lot, $where, $to($where), DecimalText::stored($at[$where]));
                    }
                }
            }

            $bookings = $this->bookings($today);
            $changes  = $rows === [] ? [] : $bookings->transfer($rows, $title, $ledger, '', $this->reservedPlaces(), $this->boundLots(), 0, $this->reservations());

            // A box put into an old place moves on to its new one, with what is in it (D-1091).
            foreach ($gone as $old) {
                foreach (array_filter($tree->childrenOf($old), static fn (int $child): bool => $tree->isMovable($child)) as $box) {
                    $changes[] = ['op' => 'set_values', 'record' => (string) $box, 'values' => [(string) $s->field('location_parent') => (string) $to($old)]];

                    if ($this->relocates()) {
                        $changes = [...$changes, ...$bookings->relocate($box, $old, $to($old), $title)];
                    }
                }
            }

            foreach ($lager as $record) {
                // D-1360: each Standard-Lagerort that goes follows its place; the others stay.
                $changes[] = ['op' => 'set_values', 'record' => (string) $record, 'values' => [(string) $s->field('lager_location') => self::placesReplaced(
                    array_map('intval', $lagerOf->all($record, $s->field('lager_location'))),
                    static fn (int $at): int => in_array($at, $gone, true) ? (int) $to($at) : $at
                )]];
            }

            foreach (array_filter($this->modelOwnProperties(array_keys($this->tree()), self::PLACE_PROPERTY), static fn (bool|int $at): bool => is_int($at) && in_array($at, $gone, true)) as $node => $at) {
                $changes[] = ['op' => 'set_setting', 'node' => $node, 'attribute' => self::PLACE_PROPERTY, 'value' => (string) $to($at)];
            }

            foreach ($gone as $record) {
                $changes[] = ['op' => 'remove_record', 'record' => (string) $record];
            }

            if ($changes !== []) {
                $this->modelWrite($changes);
            }

            $planned = array_filter($this->plannedPlaces(), static fn (int $at): bool => in_array($at, $gone, true));

            if ($planned !== []) {
                (new self())->planPlaces(array_map($to, $planned));
            }
        });
    }

    public function copyPlace(int $place, string $name, bool $withBelow): int
    {
        $answer = $this->modelWrite((new LocationChanges($this->structure()))->copy($place, $name, $withBelow, $this->locationTree(), $this->table('location')));

        return (int) ($answer['refs']['kopie0'] ?? 0);
    }

    /**
     * F42 (Stefan 18.12. «Platz erst löschen, wenn leer; Material, wenn kein Bestand»): why a material cannot go — empty when
     * it can. Anything but its own stock view still pointing at it (a lot, a purchase, a bill of materials, a sale …) keeps it:
     * retiring such a material comes with the field «Stillgelegt» (konzept-f42-loeschen).
     */
    public function thingDeletionRefused(int $thing): string
    {
        $lager = $this->lagerRecordOf($thing);
        $uses  = array_values(array_diff($this->modelReferrersOf([$thing])[$thing] ?? [], [$thing, ...($lager === null ? [] : [$lager])]));
        $stock = $this->ledger()->stockOf($thing);

        return match (true) {
            $stock > 0.0 => __('it has stock', 'taxmod-stock'),
            $uses !== [] => sprintf(/* translators: %d: number of records */ _n('%d record (booking, order item, bill of materials, sale …) refers to it', '%d records (bookings, order items, bills of materials, sales …) refer to it', count($uses), 'taxmod-stock'), count($uses)),
            default      => '',
        };
    }

    /**
     * F42: deletes a material nothing needs, with its stock view, in one act — undoable via the recent changes.
     *
     * @return array<string, mixed> the modeller's answer (its `act` takes it back)
     */
    public function deleteThing(int $thing): array
    {
        $this->checkThings([$thing]);
        $refused = $this->thingDeletionRefused($thing);

        if ($refused !== '') {
            throw StockError::recordInUse($refused);
        }

        $lager = $this->lagerRecordOf($thing);

        return $this->modelWrite([
            ...($lager === null ? [] : [['op' => 'remove_record', 'record' => (string) $lager]]),
            ['op' => 'remove_record', 'record' => (string) $thing],
        ]);
    }

    /**
     * F42 step 2 (Stefan 18.12.): the materials laid still — kept for the records that point at them, left out of lists, search
     * and choosers. One read of the field «Stillgelegt» for all materials (CD-7); empty while the model has no such field.
     *
     * @return array<int, true> material → laid still
     */
    public function retiredThings(): array
    {
        if ($this->retired !== null) {
            return $this->retired;
        }

        if (! $this->structure()->hasField('retired')) {
            return $this->retired = [];
        }

        $words = $this->fieldWords(array_keys($this->things()->all()), ['retired'])['retired'] ?? [];

        return $this->retired = array_fill_keys(array_keys(array_filter($words, static fn (string $word): bool => $word === '1')), true);
    }

    private ?array $retired = null;

    /**
     * Earth 01.01. (Runde 6): which of these materials are laid still — the field «Stillgelegt» of just these, not {@see retiredThings()}
     * over every material (things() read the stock and lot tables and the names of all 2 770 materials for 30 hits).
     *
     * @param list<int> $things
     * @return array<int, true> material → laid still
     */
    public function retiredAmong(array $things): array
    {
        $things = array_values(array_unique(array_filter(array_map('intval', $things))));

        if ($this->retired !== null) {
            return array_intersect_key($this->retired, array_flip($things));
        }

        if ($things === [] || ! $this->structure()->hasField('retired')) {
            return [];
        }

        $words = $this->fieldWords($things, ['retired'])['retired'] ?? [];

        return array_fill_keys(array_keys(array_filter($words, static fn (string $word): bool => $word === '1')), true);
    }

    /** F42 step 2: whether a material can be laid still — the model has the field and nothing of it is in stock. */
    public function thingRetireRefused(int $thing): string
    {
        return match (true) {
            ! $this->structure()->hasField('retired') => __('the model has no field «Retired»', 'taxmod-stock'),
            $this->ledger()->stockOf($thing) > 0.0     => __('it has stock', 'taxmod-stock'),
            default                                    => '',
        };
    }

    /**
     * F42 step 2: lays materials still or brings them back (D-1611), all in one act; a material with stock is not laid still.
     *
     * @param list<int> $things
     * @return array<string, mixed> the modeller's answer (its `act` takes it back)
     */
    public function retireThings(array $things, bool $retire): array
    {
        $things = array_values(array_unique(array_filter($things)));

        if ($things === []) {
            throw StockError::nothingToBook();
        }

        $this->checkThings($things);

        foreach ($retire ? $things : [] as $thing) {
            $refused = $this->thingRetireRefused($thing);

            if ($refused !== '') {
                throw StockError::cannotRetire('#' . $thing . ': ' . $refused);
            }
        }

        $relation      = (string) $this->structure()->field('retired');
        $answer        = $this->modelWrite(array_map(static fn (int $thing): array => ['op' => 'set_values', 'record' => (string) $thing, 'values' => [$relation => $retire ? '1' : '0']], $things));
        $this->retired = null;

        return $answer;
    }

    /**
     * F42 rest (2.0): the places laid still — kept for the bookings that name them, left out of the choosers and the stock
     * tree. The same field «Archiviert» as a material's (D-1611, it lies at the model's base node); one read for all places.
     *
     * @return array<int, true> place → laid still
     */
    public function retiredPlaces(): array
    {
        if ($this->retiredPlaces !== null) {
            return $this->retiredPlaces;
        }

        if (! $this->structure()->hasField('retired')) {
            return $this->retiredPlaces = [];
        }

        $words = $this->fieldWords($this->table('location')->ids(), ['retired'])['retired'] ?? [];

        return $this->retiredPlaces = array_fill_keys(array_keys(array_filter($words, static fn (string $word): bool => $word === '1')), true);
    }

    private ?array $retiredPlaces = null;

    /** F42 rest: why a place cannot be laid still — empty when it can: the model has the field and nothing lies there or below. */
    public function placeRetireRefused(int $place): string
    {
        return match (true) {
            ! $this->structure()->hasField('retired')            => __('the model has no field «Retired»', 'taxmod-stock'),
            $this->placeDeletion($place, true)['lots'] !== []    => __('goods lie there or below', 'taxmod-stock'),
            default                                              => '',
        };
    }

    /**
     * F42 rest: lays a place still with every place below it, or brings them back, in one act (its change number takes it back).
     *
     * @return array<string, mixed> the modeller's answer
     */
    public function retirePlace(int $place, bool $retire): array
    {
        if (! $this->table('location')->has($place)) {
            throw StockError::notALocation($place);
        }

        $refused = $retire ? $this->placeRetireRefused($place) : '';

        if ($refused !== '') {
            throw StockError::cannotRetire('#' . $place . ': ' . $refused);
        }

        $relation            = (string) $this->structure()->field('retired');
        $answer              = $this->modelWrite(array_map(static fn (int $one): array => ['op' => 'set_values', 'record' => (string) $one, 'values' => [$relation => $retire ? '1' : '0']], $this->locationTree()->withAllBelow($place)));
        $this->retiredPlaces = null;

        return $answer;
    }

    /**
     * F42 rest (2.0 item 35): the place types laid still — places of that type keep it, a new or changed place can choose it no
     * more. The same field «Archiviert» as a place's; one read for all types.
     *
     * @return array<int, true> place type → laid still
     */
    public function retiredPlaceTypes(): array
    {
        if ($this->retiredPlaceTypes !== null) {
            return $this->retiredPlaceTypes;
        }

        if (! $this->structure()->hasField('retired') || ! $this->structure()->hasNode('location_type')) {
            return $this->retiredPlaceTypes = [];
        }

        $words = $this->fieldWords(array_keys($this->placeTypes()->names()), ['retired'])['retired'] ?? [];

        return $this->retiredPlaceTypes = array_fill_keys(array_keys(array_filter($words, static fn (string $word): bool => $word === '1')), true);
    }

    private ?array $retiredPlaceTypes = null;

    /**
     * F42 rest (2.0 item 35): lays a place type still, or brings it back, in one act (its change number takes it back). An unused
     * type is deleted instead (F42, Stefan 18.12.), so only a type in use is laid still.
     *
     * @return array<string, mixed> the modeller's answer
     */
    public function retirePlaceType(int $type, bool $retire): array
    {
        if (! $this->placeTypes()->has($type)) {
            throw StockError::notALocation($type);
        }

        if (! $this->structure()->hasField('retired')) {
            throw StockError::cannotRetire('#' . $type . ': ' . __('the model has no field «Retired»', 'taxmod-stock'));
        }

        if ($retire && $this->placeTypeDeletionRefused($type) === '') {
            throw StockError::cannotRetire('#' . $type . ': ' . __('no place uses it — delete it instead', 'taxmod-stock'));
        }

        $answer                  = $this->modelWrite([['op' => 'set_values', 'record' => (string) $type, 'values' => [(string) $this->structure()->field('retired') => $retire ? '1' : '0']]]);
        $this->retiredPlaceTypes = null;

        return $answer;
    }

    /** F42: why a place type cannot go — empty when it can: no place may use it, and nothing else point at it. */
    public function placeTypeDeletionRefused(int $type): string
    {
        $s      = $this->structure();
        $places = $this->table('location');
        $used   = $s->hasField('location_place_type') ? count(array_filter($places->ids(), static fn (int $place): bool => (int) $places->first($place, $s->field('location_place_type')) === $type)) : 0;
        $uses   = array_values(array_diff($this->modelReferrersOf([$type])[$type] ?? [], [$type, ...$places->ids()]));

        return match (true) {
            $used > 0    => sprintf(/* translators: %d: number of places */ _n('%d place is of this type', '%d places are of this type', $used, 'taxmod-stock'), $used),
            $uses !== [] => sprintf(/* translators: %d: number of records */ _n('%d record refers to it', '%d records refer to it', count($uses), 'taxmod-stock'), count($uses)),
            default      => '',
        };
    }

    /**
     * F42: deletes a place type no place uses, with its own parts (`type_parts`), in one act — undoable via the recent changes.
     *
     * @return array<string, mixed> the modeller's answer
     */
    public function deletePlaceType(int $type): array
    {
        if (! $this->placeTypes()->has($type)) {
            throw StockError::notALocation($type);
        }

        $refused = $this->placeTypeDeletionRefused($type);

        if ($refused !== '') {
            throw StockError::recordInUse($refused);
        }

        $s     = $this->structure();
        $parts = $s->hasField('type_parts') ? array_map('intval', $this->table('location_type')->all($type, $s->field('type_parts'))) : [];

        return $this->modelWrite([
            ['op' => 'remove_record', 'record' => (string) $type],
            ...array_map(static fn (int $part): array => ['op' => 'remove_record', 'record' => (string) $part], array_values(array_filter($parts))),
        ]);
    }

    /**
     * D-1130: «Kopieren» of a material — its data and its Lager record, no stock; the sources without their numbers.
     *
     * @return int the copy of the thing
     */
    public function copyThing(int $thing): int
    {
        $this->checkThings([$thing]);

        $s      = $this->structure();
        $lager  = $this->lagerRecordOf($thing);
        $node   = (int) ($this->nodesOf([$thing])[$thing] ?? 0);
        $own    = $node > 0 ? $this->tableOf($node)->first($thing, $s->field('label')) : null;
        $label  = $own === null || trim($own) === '' ? null : sprintf(/* translators: %s: the name of the original */ __('%s (copy)', 'taxmod-stock'), $own);
        $answer = $this->modelWrite((new MaterialCopy($s))->copy($thing, $lager, $this->table('lager'), $this->sourcesOf($lager), $label));

        return (int) ($answer['refs']['kopie'] ?? 0);
    }

    /**
     * Stefan 22.12.2026 (card «Kopieren jetzt, KI nach 1.0», buzzer 5 V bought as 3 V): «Kopieren» of a similar material from the
     * goods receipt — for each order item its own copy as {@see self::copyThing()} makes it, named as typed (or as the order item),
     * with the item's shop and number as source instead of the original's numberless ones, and the item pointing at it. Prüftor
     * 22.12.: all copies and their assignments in ONE write (one act, one undo); the original read once before the loop.
     *
     * @param array<int, int> $orderOf purchase → its order
     * @return array{answer: array<string, mixed>, copies: array<int, int>} the modeller's answer and purchase → its copy
     */
    public function copyForPurchases(int $thing, array $orderOf, string $name = ''): array
    {
        if ($orderOf === []) {
            throw StockError::nothingToBook();
        }

        $this->checkThings([$thing]);

        $s         = $this->structure();
        $lager     = $this->lagerRecordOf($thing);
        $sources   = $this->sourcesOf($lager);
        $node      = (int) ($this->nodesOf([$thing])[$thing] ?? 0);
        // F37: where the group composes the «Bezeichnung», the model writes it; a typed one is not written.
        $composed  = $this->labelComposedAt($node);
        $purchases = $this->table('purchase');
        $orders    = $this->table('order');
        $copy      = new MaterialCopy($s);
        $changes   = [];
        $refs      = [];
        // Stefan 30.12. «duplizieren und anpassen»: a maker number names one part — the copy is another one and starts without.
        $makers    = array_values(array_filter($this->makerNumberFields([$thing], true)));

        foreach ($orderOf as $purchase => $order) {
            if (! in_array((int) $purchase, array_map('intval', $orders->all((int) $order, $s->field('order_lines'))), true)) {
                throw StockError::notInOrder((int) $purchase);
            }

            $label = trim($name) !== '' ? trim($name) : trim((string) ($purchases->first((int) $purchase, $s->field('label')) ?? ''));
            [$firm, $number] = $this->sourceKeyOf((int) $purchase, (int) $order);
            $ref   = 'kopie' . (int) $purchase;
            $refs[(int) $purchase] = $ref;
            $changes = [...$changes,
                ...$copy->copy($thing, $lager, $this->table('lager'), $sources, $composed || $label === '' ? null : $label, $firm === null && $number === '' ? null : [new SourceRow(null, $firm, $number)], $ref),
                ...array_map(static fn (int $field): array => ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [(string) $field => ['values' => []]]], $makers),
                ['op' => 'set_values', 'record' => (string) $purchase, 'values' => [(string) $s->field('purchase_model') => '@' . $ref]],
            ];
        }

        $answer = $this->modelWrite($changes);
        $made   = array_map(static fn (string $ref): int => (int) (((array) ($answer['refs'] ?? []))[$ref] ?? 0), $refs);

        return ['answer' => $answer, 'copies' => array_filter($made) === $made ? $made : throw StockError::nothingToBook()];
    }

    /**
     * «Umhängen»: the place with all it holds; into a reserved area only what is not reserved yet (D-1082).
     *
     * @return array<string, mixed> the modeller's answer
     */
    public function movePlace(int $place, int $parent, string $today = '', string $title = ''): array
    {
        $this->guardFit([$place], 0, $parent);
        $tree    = $this->locationTree();
        $changes = (new LocationChanges($this->structure()))->move($place, $parent, $tree, $this->table('location'));
        $this->reservedPlaces()->checkHang($place, $parent, $this->ledger(), $this->boundLots());

        $bookings = $this->bookings($today === '' ? current_time('Y-m-d') : $today);

        // D-1091: a box that moves is a Vorgang «Umlagerung» in the same step; a fixed place is a change of the structure only.
        if ($this->relocates() && $tree->isMovable($place) && $tree->parentOf($place) !== $parent) {
            $changes = [...$changes, ...$bookings->relocate($place, $tree->parentOf($place), $parent, $title === '' ? 'Umlagerung' : $title)];
        }

        return $this->modelWrite([...$changes, ...$this->endedByHang([$place], $parent, $bookings, $title === '' ? 'Umlagerung' : $title)]);
    }

    /**
     * «Verschieben» for the places ticked in a place's list of Unterorte: each is hung under $parent with all it holds, in
     * one write; a box among them is a Vorgang «Umlagerung» of its own (D-1091). Places already there are left alone.
     *
     * @param list<int> $places
     * @return array<string, mixed>
     */
    public function movePlaces(array $places, int $parent, string $today, string $title): array
    {
        $this->guardFit($places, 0, $parent);
        $tree     = $this->locationTree();
        $table    = $this->table('location');
        $rules    = new LocationChanges($this->structure());
        $flags    = $this->reservedPlaces();
        $ledger   = $this->ledger();
        $bound    = $this->boundLots();
        $relocate = $this->relocates();
        $bookings = $relocate ? $this->bookings($today === '' ? current_time('Y-m-d') : $today) : null;
        $changes  = [];
        $moved    = [];

        foreach (array_values(array_unique($places)) as $place) {
            if ($tree->parentOf($place) === $parent && $table->has($place)) {
                continue;
            }

            $changes = [...$changes, ...$rules->move($place, $parent, $tree, $table)];
            $flags->checkHang($place, $parent, $ledger, $bound);

            if ($bookings !== null && $tree->isMovable($place)) {
                $changes = [...$changes, ...$bookings->relocate($place, $tree->parentOf($place), $parent, $title === '' ? 'Umlagerung' : $title)];
            }

            $moved[] = $place;
        }

        if ($changes === []) {
            throw StockError::nothingToBook();
        }

        $bookings ??= $this->bookings($today === '' ? current_time('Y-m-d') : $today);

        return $this->modelWrite([...$changes, ...$this->endedByHang($moved, $parent, $bookings, $title === '' ? 'Umlagerung' : $title)]);
    }

    /**
     * D-1582 (Prüftor 22.11. «ganze Kiste umhängen»): a box hung out of its reserved area ends what its orders were given
     * there — a Storno each, written with the move; the same Bookings keeps the references apart.
     *
     * @param list<int> $places the places hung under `$parent`
     * @return list<array<string, mixed>>
     */
    private function endedByHang(array $places, int $parent, Bookings $bookings, string $title): array
    {
        $tree    = $this->locationTree();
        $inside  = array_merge([], ...array_map($tree->withAllBelow(...), $places));
        $list    = $this->reservations();
        $changes = [];

        foreach ($inside === [] ? [] : $list->endedByHang($inside, $parent, $this->ledger(), $this->reservedPlaces()) as $deal => $positions) {
            $changes = [...$changes, ...$bookings->cancelReservation($list->subjectOf($deal), $positions, $title, '')];
        }

        return $changes;
    }

    /** D-1091: whether the model knows the Vorgang «Umlagerung» (its kind and the field for the box). */
    public function relocates(): bool
    {
        $s = $this->structure();

        return $s->hasValue('kind_relocation') && $s->hasField('transaction_carrier') && $s->hasField('line_location');
    }

    /**
     * D-1091: the moves of one box, newest first — date, from and to (0: top level).
     *
     * @return list<array{date: string, from: int, to: int}>
     */
    public function relocationsOf(int $box): array
    {
        if (! $this->relocates()) {
            return [];
        }

        $s     = $this->structure();
        $deals = $this->table('transaction');
        $lines = $this->table('line');
        $out   = [];

        foreach ($deals->ids() as $deal) {
            if ((int) $deals->first($deal, $s->field('transaction_kind')) !== $s->value('kind_relocation') || (int) $deals->first($deal, $s->field('transaction_carrier')) !== $box) {
                continue;
            }

            $move = ['date' => (string) $deals->first($deal, $s->field('transaction_date')), 'from' => 0, 'to' => 0];

            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $move[(float) $lines->first((int) $line, $s->field('line_quantity')) < 0 ? 'from' : 'to'] = (int) $lines->first((int) $line, $s->field('line_location'));
            }

            $out[] = $move;
        }

        usort($out, static fn (array $a, array $b): int => strcmp($b['date'], $a['date']));

        return $out;
    }

    /** D-1082: the places reserved for production, computed from the tree read once. */
    /** Built once per service, like the place tree it rests on (review 2026-11-17, Befund 2: 24 callers). */
    /** Whether an Umbuchung from one reserved area straight into another is refused ({@see self::AREA_LOCK}). */
    public function locksBetweenAreas(): bool
    {
        return (string) get_option(self::AREA_LOCK, '0') === '1';
    }

    public function reservedPlaces(): ReservedPlaces
    {
        return $this->reservedPlaces ??= ReservedPlaces::from($this->structure(), $this->table('location'), $this->locationTree(), $this->locksBetweenAreas(), $this->salesBoxes());
    }

    /**
     * D-1721: the places carrying the function «Verkauf» themselves (not those below, which they hold) — Stefan 06.12.
     * «Eingang in die Verkaufsbox reserviert automatisch für den Verkauf».
     *
     * @return array<int, true>
     */
    private function salesBoxes(): array
    {
        $s = $this->structure();

        if (! $s->hasField('place_function') || ! $s->hasValue(PlaceFunctions::SALE)) {
            return [];
        }

        $sale   = (int) $s->value(PlaceFunctions::SALE);
        $places = $this->table('location');
        $out    = [];

        foreach ($places->ids() as $place) {
            if (in_array($sale, array_map('intval', $places->all($place, $s->field('place_function'))), true)) {
                $out[$place] = true;
            }
        }

        return $out;
    }

    /** D-1721: a purpose naming a sale or an offer is a purpose «Verkauf», which a sales box gives to. */
    private function saleAware(Purpose $purpose): Purpose
    {
        if ($purpose->sale || $purpose->subject <= 0) {
            return $purpose;
        }

        if ($this->structure()->hasNode('sale') && $this->table('sale')->has($purpose->subject)) {
            return Purpose::forSale($purpose->subject);
        }

        return isset($this->offerIds()[$purpose->subject]) ? Purpose::forSale($purpose->subject) : $purpose;
    }

    /**
     * D-1720: the offer records (Verkauf «Angebote»), empty where the site has no such node — the stock works without the
     * sales module (e2e Earth 06.12.: a missing node must not stop any sale).
     *
     * @return array<int, true>
     */
    private function offerIds(): array
    {
        if (! $this->structure()->hasNode('offer')) {
            return [];
        }

        try {
            return array_fill_keys($this->table('offer')->ids(), true);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * D-1082: sets or takes off «reserviert für Produktion». Setting it over goods a reservation names is refused.
     *
     * @return array<string, mixed> the modeller's answer
     */
    public function reservePlace(int $place, bool $reserved): array
    {
        if (! $this->structure()->hasField('location_reserved')) {
            throw StockError::notConfigured('fields.location_reserved');
        }

        if ($reserved) {
            $this->reservedPlaces()->checkFlag($place, $this->ledger(), $this->boundLots());
        }

        return $this->modelWrite((new LocationChanges($this->structure()))->reserve($place, $reserved, $this->table('location')));
    }

    /**
     * The lots a reservation names (D-1083); they go into no reserved area.
     *
     * @return array<int, true>
     */
    public function boundLots(): array
    {
        return array_fill_keys(array_keys($this->reservations()->boundLots()), true);
    }

    /** D-1083: the reservations of subjects, read from the Vorgänge once per request. */
    public function reservations(): Reservations
    {
        // Review 2026-11-17 (E2): 11 callers built it anew; it rests on the book and tables, which do not change per service.
        $ledger = $this->ledger();

        if ($this->reservations === null || $this->reservations[0] !== $ledger) {
            $this->reservations = [$ledger, Reservations::from($this->structureWithKinds(), $this->table('transaction'), $this->table('line'), $ledger)];
        }

        return $this->reservations[1];
    }

    /**
     * D-1083: what is reserved of each thing — by a subject's reservation and by lying in a reserved area (D-1082).
     *
     * @return array<int, float> thing → quantity
     */
    public function reservedByThing(): array
    {
        $out    = $this->reservations()->reservedByThing();
        $ledger = $this->ledger();

        foreach ($this->reservedPlaces()->reservedByThing($ledger, $this->reservations()->boundLots()) as $thing => $quantity) {
            $out[$thing] = ($out[$thing] ?? 0.0) + $quantity;
        }

        // D-1528 (W6): what is provided on a Warenausgang place belongs to a sale — not available any more.
        foreach ($this->placeFunctions()->providedByThing($ledger->stockByPlace(), $ledger->thingOf(...)) as $thing => $quantity) {
            $out[$thing] = ($out[$thing] ?? 0.0) + $quantity;
        }

        return $out;
    }

    /**
     * D-1342 (W1-07): what of each thing lies in blocked lots and is not already reserved or provided — «Verfügbar» takes it
     * off as well. Without things, every thing; the lots are read in one run either way (CD-7).
     *
     * @param list<int>|null $things
     * @return array<int, float> thing → quantity
     */
    public function blockedByThing(?array $things = null): array
    {
        $ledger   = $this->ledger();
        $byPlace  = $ledger->stockByPlace();
        $lots     = $things === null ? array_keys($byPlace) : array_values(array_filter(array_merge([], ...array_map($ledger->lotsOf(...), $things)), static fn (int $lot): bool => isset($byPlace[$lot])));
        $outbound = array_flip($this->placeFunctions()->with(PlaceFunctions::OUTBOUND));
        $reserved = $this->reservedPlaces();

        return BlockedStock::byThing($byPlace, $this->lockedLots(array_map('intval', $lots)), $this->reservations()->boundLots(), static fn (int $place): bool => isset($outbound[$place]) || $reserved->reservingPlaceOf($place) !== null, $ledger->thingOf(...));
    }

    /**
     * What of each thing is not available (W1-07: «Verfügbar = physisch − reserviert − gesperrt»): reserved, provided and blocked.
     *
     * @return array<int, float> thing → quantity
     */
    public function unavailableByThing(): array
    {
        $out = $this->reservedByThing();

        foreach ($this->blockedByThing() as $thing => $quantity) {
            $out[$thing] = ($out[$thing] ?? 0.0) + $quantity;
        }

        return $out;
    }

    /**
     * D-1720 (for the sales channels): per thing its stock, what is reserved of it — reservations and reserved areas,
     * one reservation per piece (D-1582) — the part of that lying in sales boxes without an offer of its own, and what is
     * free (stock − reserved − provided − blocked; below zero when more is reserved than there is).
     *
     * @param list<int> $things
     * @return array<int, array{stock: float, reserved: float, for_sale: float, free: float}>
     */
    public function reservedOf(array $things): array
    {
        $ledger      = $this->ledger();
        $reserved    = $this->reservedByThing();
        $unavailable = $this->unavailableByThing();
        $forSale     = $this->reservedPlaces()->reservedByThing($ledger, $this->reservations()->boundLots(), true);
        $out         = [];

        foreach (array_values(array_unique(array_filter($things, static fn (int $thing): bool => $thing > 0))) as $thing) {
            $stock       = $ledger->stockOf($thing);
            $out[$thing] = ['stock' => $stock, 'reserved' => $reserved[$thing] ?? 0.0, 'for_sale' => $forSale[$thing] ?? 0.0, 'free' => $stock - ($unavailable[$thing] ?? 0.0)];
        }

        return $out;
    }

    /**
     * D-1723 «verkaufsbereit», computed and never stored: what lies in a sales box, and what a reservation for an offer
     * names — a lot not blocked by its test (D-1342) and not «defekt». A position of an offer without a lot counts as
     * it stands. Freigabe = moving into a sales box or reserving for an offer; the way back is moving out or the Storno.
     *
     * @return array<int, float> thing → quantity
     */
    public function readyForSale(): array
    {
        $s       = $this->structure();
        $ledger  = $this->ledger();
        $places  = $this->reservedPlaces();
        $offers  = $this->offerIds();
        $inBox   = [];
        $named   = [];
        $loose   = [];

        foreach ($places->holdings($ledger) as $area => $held) {
            if ($places->isSaleArea($area)) {
                foreach ($held as $lot => $at) {
                    $inBox[$lot] = ($inBox[$lot] ?? 0.0) + array_sum($at);
                }
            }
        }

        foreach ($this->reservations()->open() as $head) {
            if (! isset($offers[$head['subject']])) {
                continue;
            }

            foreach ($head['positions'] as $position) {
                if ($position['lot'] === null) {
                    $loose[$position['thing']] = ($loose[$position['thing']] ?? 0.0) + $position['quantity'];
                } else {
                    $named[$position['lot']] = ($named[$position['lot']] ?? 0.0) + $position['quantity'];
                }
            }
        }

        // e2e Earth 06.12. (8 instead of 5): a lot counts once — what lies in a sales box, or what offers name of it if
        // that is more (pieces reserved outside the boxes), never both; it cannot be more than the lot holds.
        $lots = [];

        foreach ($inBox + $named as $lot => $_) {
            $lots[$lot] = min(max($inBox[$lot] ?? 0.0, $named[$lot] ?? 0.0), $ledger->restOf($lot));
        }

        $blocked = array_flip($this->blockedLots(array_keys($lots))) + $this->blockReasons(array_keys($lots));
        $defect  = $s->hasField('lot_condition') && $s->hasValue('test_defect') && $lots !== [] ? $this->recordsOf('lot', array_keys($lots)) : null;
        $out     = [];
        $free    = [];

        foreach ($lots as $lot => $quantity) {
            if (isset($blocked[$lot]) || ($defect !== null && (string) $defect->first($lot, $s->field('lot_condition')) === (string) $s->value('test_defect'))) {
                continue;
            }

            $thing        = (int) $ledger->thingOf($lot);
            $out[$thing]  = ($out[$thing] ?? 0.0) + $quantity;
            $free[$thing] = ($free[$thing] ?? 0.0) + max(0.0, ($inBox[$lot] ?? 0.0) - ($named[$lot] ?? 0.0));
        }

        // A position of an offer without a lot is first taken as backed by what lies unnamed in a sales box.
        foreach ($loose as $thing => $quantity) {
            $out[$thing] = ($out[$thing] ?? 0.0) + max(0.0, $quantity - ($free[$thing] ?? 0.0));
        }

        return array_filter($out, static fn (float $quantity): bool => $quantity > 0.000001);
    }

    /**
     * D-1528 (W6): what each place is for, from the place's own field (D-1544), flags — the places read once per service (CD-7).
     */
    public function placeFunctions(): PlaceFunctions
    {
        if ($this->placeFunctions !== null) {
            return $this->placeFunctions;
        }

        $s = $this->structure();

        if (! $s->hasField('place_function')) {
            return $this->placeFunctions = PlaceFunctions::none();
        }

        $keyOf      = $this->functionKeys();
        $places     = $this->table('location');
        $functionOf = [];

        foreach ($places->ids() as $place) {
            $functionOf[$place] = array_map('intval', $places->all($place, $s->field('place_function')));
        }

        return $this->placeFunctions = PlaceFunctions::from($functionOf, $keyOf, $this->locationTree()->withAllBelow(...));
    }

    /** @return array<int, string> D-1544: the constant of each place function → its key, as far as the structure names them */
    private function functionKeys(): array
    {
        $s     = $this->structure();
        $keyOf = [];

        foreach (PlaceFunctions::KEYS as $key) {
            if ($s->hasValue($key)) {
                $keyOf[$s->value($key)] = $key;
            }
        }

        return $keyOf;
    }

    /** Label module's answer (D-1613): the rows «Platz · Funktion» of the current person's workplace. */
    public const WORKPLACE_PLACES = 'taxmod_label_workplace_places';

    /**
     * D-1613: the places to offer or propose for a function — those the person's workplace names for it, else every place with
     * it, as before. Only for choosing a place; what a place *is* (stock on a Warenausgang place is provided) stays global.
     *
     * @return list<int>
     */
    public function placesFor(string $key): array
    {
        $functions = $this->placeFunctions();
        $keyOf     = $this->functionKeys();
        $answer    = apply_filters(self::WORKPLACE_PLACES, null);
        $rows      = [];

        foreach (is_array($answer) ? $answer : [] as $row) {
            $function = (int) ($row['function'] ?? 0);
            $rows[]   = ['place' => (int) ($row['place'] ?? 0), 'key' => $function > 0 ? ($keyOf[$function] ?? '') : null];
        }

        $here = $rows === [] ? [] : $functions->atWorkplace($key, $rows, $this->locationTree()->withAllBelow(...));

        return $here !== [] ? $here : $functions->with($key);
    }

    /**
     * D-1613: each place's first function as its constant id, for the workplace's rows without a function of their own and
     * for the form that preselects it; null: every place that has a function.
     *
     * @param list<int>|null $places
     * @return array<int, int> place → constant id; a place without a function is left out
     */
    public function firstFunctionOf(?array $places = null): array
    {
        $functions = $this->placeFunctions();
        $idOf      = array_flip($this->functionKeys());
        $out       = [];

        foreach ($places ?? array_values(array_unique(array_merge([], ...array_map($functions->with(...), PlaceFunctions::KEYS)))) as $place) {
            $key = $functions->firstKeyOf((int) $place);

            if ($key !== null && isset($idOf[$key])) {
                $out[(int) $place] = (int) $idOf[$key];
            }
        }

        return $out;
    }

    /**
     * The records a reservation or a consumption can be for: projects and sales, as far as the structure names their
     * nodes. Build runs and repairs are no Bezug (D-1088): a repair is a reason for a consumption.
     *
     * @return array<string, array<int, string>> group name → record id → label
     */
    public function subjects(): array
    {
        $s   = $this->structure();
        $out = [];

        if ($s->hasNode('project')) {
            $out[__('Projects', 'taxmod-stock')] = $this->labels('project');
        }

        if ($s->hasNode('sale')) {
            $out[__('Sales', 'taxmod-stock')] = $this->labels('sale');
        }

        return array_filter($out);
    }

    /**
     * D-1088: what a consumption can name as its purpose — the subjects; before the model has the Bezug field only the
     * projects, which the Vorgang's «Projekt» holds.
     *
     * @return array<string, array<int, string>> group name → record id → label
     */
    public function purposes(): array
    {
        $subjects = $this->subjects();

        return $this->structure()->hasField('transaction_reference') ? $subjects : array_intersect_key($subjects, [__('Projects', 'taxmod-stock') => true]);
    }

    /**
     * D-1083: a position for a subject's reservation — into its open reservation, or a new one with date and deadline.
     *
     * @return array<string, mixed> the modeller's answer
     */
    public function reserve(int $subject, string $deadline, int $thing, string $quantity, ?int $lot, string $today, string $title): array
    {
        return $this->reserveRows($subject, $deadline, [new ReservationRow($thing, $quantity, $lot)], $today, $title);
    }

    /**
     * B8 (2.0, provisional): a box reserved for a Bezug — everything that lies in it and in the places inside it, each lot where
     * it lies, as one reservation of the subject (one act). Lots already bound to a reservation stay as they are; what comes into
     * the box later is not reserved by this. Refused when nothing free lies there.
     *
     * @return array<string, mixed> the modeller's answer
     */
    public function reserveBox(int $box, int $subject, string $deadline, string $today, string $title): array
    {
        $rows = $this->boxReservationRows($box);

        if ($rows === []) {
            throw StockError::nothingToBook();
        }

        return $this->reserveRows($subject, $deadline, $rows, $today, $title);
    }

    /**
     * B8: what {@see reserveBox()} would reserve — per lot and place inside the box, the free rest; lots bound already and places
     * reserved as a whole are left out.
     *
     * @return list<ReservationRow>
     */
    public function boxReservationRows(int $box): array
    {
        $inside = array_flip($this->locationTree()->withAllBelow($box));
        $bound  = $this->boundLots();
        $ledger = $this->ledger();
        $areas  = $this->reservedPlaces();
        $rows   = [];

        foreach ($ledger->stockByPlace() as $lot => $at) {
            $thing = $ledger->thingOf($lot);

            if ($thing === null || isset($bound[$lot])) {
                continue;
            }

            foreach (array_intersect_key($at, $inside) as $place => $quantity) {
                // A place reserved as a whole (production, a project's or the sales box, D-1082/D-1720) keeps its own Bezug.
                if ($areas->reservingPlaceOf((int) $place) !== null) {
                    continue;
                }

                $rows[] = new ReservationRow($thing, DecimalText::stored($quantity), $lot, null, (int) $place);
            }
        }

        return $rows;
    }

    /**
     * D-1301: several positions for one subject's reservation in one act — a project, a sale or a production order alike,
     * by the Bezug that may name any record.
     *
     * A row without a lot that names a place (`$places`, row index → place) takes the free lots lying there, oldest first,
     * so the goods stay where they are and the reservation names them.
     *
     * D-1582: `$within` is the project the subject belongs to (an order of it): its boxes give what lies in them.
     *
     * @param list<ReservationRow> $rows
     * @param array<int, int>      $places
     * @return array<string, mixed> the modeller's answer
     */
    public function reserveRows(int $subject, string $deadline, array $rows, string $today, string $title, array $places = [], int $within = 0): array
    {
        // D-1721 (e2e Earth 06.12.): from a sales box only a sale or an offer reserves.
        foreach ($places as $place) {
            if ($this->reservedPlaces()->isForSale($place) && ! $this->saleAware(Purpose::subject($subject))->sale) {
                throw StockError::reservedForSale($place);
            }
        }

        $rows = $places === [] ? $rows : $this->lotsAtPlaces($rows, $places, $within);
        $s = $this->structure();

        if (! $s->hasValue('kind_reservation')) {
            throw StockError::notConfigured('values.kind_reservation');
        }

        if ($subject <= 0 || $this->modelNodesOf([$subject]) === []) {
            throw StockError::noSubject();
        }

        if ($within > 0) {
            $member = fn (string $node): array => $s->hasNode($node) ? array_fill_keys(array_intersect([$subject, $within], $this->table($node)->ids()), true) : [];
            Reservations::checkRefinement($subject, $within, $member('project'), $member('sale'), array_intersect_key($this->offerIds(), [$subject => true]));
        }

        $forSale = $this->saleAware(Purpose::subject($subject))->sale;

        $this->checkThings(array_values(array_unique(array_map(static fn (ReservationRow $row): int => $row->thing, $rows))));
        $this->guardUnblocked(array_values(array_filter(array_map(static fn (ReservationRow $row): int => (int) $row->lot, $rows))));
        // Profiled 26.12. live: each reserve built the whole book and every reservation (≈ 100 000 rows); the check needs only
        // the lots it reserves, the booking only the subject's own reservation. Rows without a lot still check against all.
        $named = array_map(static fn (ReservationRow $row): int => (int) $row->lot, $rows);
        [$reservations, $ledger] = in_array(0, $named, true) ? [$this->reservations(), $this->ledger()] : $this->reservationsOfLots($named);
        $reservations->check($rows, $ledger, $this->reservedPlaces(), $within, $forSale);
        $own  = in_array(0, $named, true) ? $reservations : $this->reservationsAbout([$subject])[0];
        $open = $own->forSubject($subject);

        return $this->modelWrite(($this->bookings($today))->reserve($subject, $deadline, $rows, $open, $this->recordsOf('transaction', $open === null ? [] : [$open]), $title));
    }

    /**
     * @param list<ReservationRow> $rows
     * @param array<int, int>      $places row index → place
     * @return list<ReservationRow>
     */
    private function lotsAtPlaces(array $rows, array $places, int $within = 0): array
    {
        // Profiled 26.12. live: the lots lying at the places asked and their reservations, not the whole book.
        $ledger = $this->ledgerAt(array_values(array_unique(array_filter(array_map('intval', $places)))));
        $named  = $this->reservationsOfLots(array_merge(array_map(static fn (ReservationRow $row): int => (int) $row->lot, $rows), ...array_map(static fn (ReservationRow $row): array => $ledger->lotsOf($row->thing), $rows)))[0]->boundLots();
        $bound  = array_fill_keys(array_keys($named), true);
        $out    = [];
        // Stefan 23.12. (order 141164): reserving at a place takes only unblocked lots there (D-1342) — decided once for all rows (CD-7).
        $locked = array_flip($this->lockedLots(array_values(array_unique(array_map('intval', array_merge([], ...array_map(static fn (ReservationRow $row): array => $ledger->lotsOf($row->thing), $rows)))))));

        foreach ($rows as $index => $row) {
            $place = $places[$index] ?? 0;

            if ($row->lot !== null || $place <= 0) {
                // F58: a lot named at a place is reserved there too.
                $out[] = $row->lot !== null && $place > 0 && $row->place === null ? new ReservationRow($row->thing, $row->quantity, $row->lot, $row->position, $place) : $row;
                continue;
            }

            $left   = (float) $row->quantity;
            $lots   = $ledger->lotsOf($row->thing);
            $passed = 0;

            foreach ($lots as $lot) {
                if (isset($locked[$lot])) {
                    $passed = $ledger->restAt($lot, $place) > 0.000001 ? $lot : $passed;
                    continue;
                }

                // D-1582: in a box of its project an order takes what no other order was given of a lot.
                $there = $within > 0 ? max(0.0, $ledger->restAt($lot, $place) - ($named[$lot] ?? 0.0)) : (isset($bound[$lot]) ? 0.0 : $ledger->restAt($lot, $place));

                if ($left > 0.000001 && $there > 0.000001) {
                    $part  = min($there, $left);
                    $out[] = new ReservationRow($row->thing, DecimalText::stored($part), $lot, $row->position, $place);
                    $left -= $part;
                }
            }

            if ($left > 0.000001) {
                throw $passed > 0 ? StockError::lotBlocked($passed) : StockError::notEnoughToPick($row->thing, $place);
            }
        }

        return $out;
    }

    /**
     * D-1301: the open reservation positions of each subject, with where their lot lies. One ledger for all (CD-7).
     *
     * @param list<int> $subjects
     * @return array<int, list<array{deal: int, line: int, thing: int, lot: int|null, quantity: float, places: array<int, float>}>> subject → positions
     */
    public function reservationsOf(array $subjects): array
    {
        $wanted = array_flip($subjects);
        $out    = array_fill_keys($subjects, []);
        $s      = $this->structure();
        [$reservations, $book, $ledger] = $this->reservationsAbout($subjects);
        $lines  = $s->hasField('line_position') ? $book : null;

        foreach ($reservations->open() as $deal => $head) {
            if (! isset($wanted[$head['subject']])) {
                continue;
            }

            foreach ($head['positions'] as $line => $position) {
                $out[$head['subject']][] = ['deal' => $deal, 'line' => $line, 'thing' => $position['thing'], 'lot' => $position['lot'], 'quantity' => $position['quantity'], 'places' => $position['lot'] === null ? [] : $ledger->placesOf($position['lot']),
                    'position' => $lines === null ? 0 : (int) $lines->first($line, $s->field('line_position')),
                    // F58: where it was reserved, when it was taken at a place (0: the lot as a whole).
                    'place' => $s->hasField('line_location') ? (int) $book->first($line, $s->field('line_location')) : 0];
            }
        }

        return $out;
    }

    /**
     * D-1644 S3: the reservations of these subjects only — the Vorgänge naming them, their lines and the ledger of their lots,
     * read along the references. Profiled 02.12. on an order page: its reservations built the whole book (≈ 58 000 rows).
     * The whole {@see reservations()} where the books were read whole already, or the modeller cannot follow references.
     *
     * @param list<int> $subjects
     * @return array{0: Reservations, 1: Table, 2: Ledger} the reservations, the lines they were read from, the ledger
     */
    private function reservationsAbout(array $subjects): array
    {
        $s     = $this->structure();
        $whole = fn (): array => [$this->reservations(), $this->table('line'), $this->ledger()];

        if ($subjects === [] || isset($this->tables[$s->node('line')])) {
            return $whole();
        }

        $deals = $this->referringTo($subjects, 'transaction_reference', 'transaction');
        $more  = $s->hasField('transaction_project') ? $this->referringTo($subjects, 'transaction_project', 'transaction') : [];

        if ($deals === null || $more === null) {
            return $whole();
        }

        $dealTable = $this->recordsOf('transaction', array_values(array_unique([...$deals, ...$more])));
        $lineIds   = [];

        foreach ($dealTable->ids() as $deal) {
            foreach ($dealTable->all($deal, $s->field('transaction_lines')) as $line) {
                $lineIds[(int) $line] = true;
            }
        }

        // D-1720: the Stornos of their lines, and the Stornos of those (a sale from a quota taken back).
        $lines = $this->withStornoLines($this->withStornoLines($this->recordsOf('line', array_keys($lineIds))));
        $lots  = array_map(static fn (int $line): int => (int) $lines->first($line, $s->field('line_lot')), $lines->ids());
        $ledger = $this->ledgerOf(array_values(array_unique(array_filter($lots))));

        return [Reservations::from($this->structureWithKinds(), $dealTable, $lines, $ledger), $lines, $ledger];
    }

    /**
     * The reservations as far as they touch these lots, and the ledger of the lots — the lines naming them (with their
     * Stornos) and the Vorgänge of those lines, read along the references. A position on another lot is not read, so what
     * a reservation binds of these lots is as over the whole book. Profiled 26.12. live: each reserve built the whole book and
     * every reservation (≈ 100 000 rows, 22 MB) to learn what of a handful of lots is free.
     *
     * @param list<int> $lots
     * @return array{0: Reservations, 1: Ledger}
     */
    private function reservationsOfLots(array $lots): array
    {
        $s     = $this->structure();
        $lots  = array_values(array_unique(array_filter(array_map('intval', $lots))));
        $whole = fn (): array => [$this->reservations(), $this->ledger()];

        if (isset($this->tables[$s->node('lot')]) || isset($this->tables[$s->node('line')])) {
            return $whole();
        }

        if ($lots === []) {
            $ledger = new Ledger($s, new Table([]), new Table([]), new Table([]));

            return [Reservations::from($this->structureWithKinds(), new Table([]), new Table([]), $ledger), $ledger];
        }

        $lineIds = $this->referringTo($lots, 'line_lot', 'line');

        if ($lineIds === null) {
            return $whole();
        }

        $lines = $this->withStornoLines($this->withStornoLines($this->recordsOf('line', $lineIds)));
        $deals = $this->referringTo($lines->ids(), 'transaction_lines', 'transaction');

        if ($deals === null) {
            return $whole();
        }

        $dealTable = $this->recordsOf('transaction', $deals);
        $lotTable  = $this->recordsOf('lot', $lots);
        $ledger    = (new Ledger($s, $lotTable, $lines, $dealTable))->expiring($this->expiriesOf($lotTable));

        return [Reservations::from($this->structureWithKinds(), $dealTable, $lines, $ledger), $ledger];
    }

    /**
     * D-1301: gives a subject's reservation free — all of it, or only the positions `$lines` — in one Storno.
     *
     * @param list<int>|null $lines
     * @return array<string, mixed> the modeller's answer
     */
    public function releaseReservations(int $subject, ?array $lines, string $now, string $who): array
    {
        // Profiled 26.12. live (release ≈ 3 s): the subject's own reservations, read along the references, not every one.
        $reservations = $this->reservationsAbout([$subject])[0];
        $deal         = $reservations->forSubject($subject) ?? throw StockError::noSubject();
        $positions    = $reservations->toCancel($deal);

        if ($lines !== null) {
            $positions = array_intersect_key($positions, array_flip($lines));
        }

        if ($positions === []) {
            throw StockError::alreadyCancelled($deal);
        }

        /* translators: %s: the name of the reservation taken back */
        $title = sprintf(__('Cancellation: %s', 'taxmod-stock'), (string) ($this->recordsOf('transaction', [$deal])->first($deal, $this->structure()->field('label')) ?? '#' . $deal));

        return $this->modelWrite(($this->bookings($now))->cancelReservation($subject, $positions, $title, $who . ', ' . $now));
    }

    /**
     * D-1036 for a reservation: whole, or one position (`$line`); who and when stand in the Storno.
     *
     * @return array<string, mixed> the modeller's answer
     */
    public function cancelReservation(int $deal, ?int $line, string $now, string $who): array
    {
        $s            = $this->structure();
        $head         = $this->recordsOf('transaction', [$deal]);
        $subject      = $s->hasField('transaction_reference') ? (int) $head->first($deal, $s->field('transaction_reference')) : 0;
        // Profiled 26.12. live: the reservations of the deal's subject, not every one; a deal without a subject reads all.
        $reservations = $subject > 0 ? $this->reservationsAbout([$subject])[0] : $this->reservations();
        $positions    = $reservations->toCancel($deal, $line);
        /* translators: %s: the name of the reservation taken back */
        $title        = sprintf(__('Cancellation: %s', 'taxmod-stock'), (string) ($head->first($deal, $s->field('label')) ?? '#' . $deal));

        return $this->modelWrite(($this->bookings($now))->cancelReservation($reservations->subjectOf($deal), $positions, $title, $who . ', ' . $now));
    }

    public function notStockedReason(int $purchase): string
    {
        $s = $this->structure();

        return $s->hasField('purchase_not_stocked') ? (string) $this->table('purchase')->first($purchase, $s->field('purchase_not_stocked')) : '';
    }

    public function canCloseWithoutStock(): bool
    {
        return $this->structure()->hasField('purchase_not_stocked');
    }

    /**
     * The material of some purchases kept without a receipt (the interim state of a goods receipt).
     *
     * @param array<int, int> $things purchase id → thing, 0 to take it away
     * @param array<int, int> $places purchase id → the place chosen for it, kept until it is booked
     * @param array<int, NewThing> $new purchase id → a new material in a group, from its dialog (D-1062, D-1069)
     * @return array<string, mixed> the modeller's answer; nothing written when nothing changed
     */
    public function assignPurchases(int $order, array $things, array $places = [], array $new = [], array $quantities = []): array
    {
        $this->checkThings(array_values(array_filter($things)));
        $things = $new + $things;

        $this->checkGroups(array_values(array_filter($things, static fn (int|NewThing $t): bool => $t instanceof NewThing)));
        $inOrder = array_map('intval', $this->table('order')->all($order, $this->structure()->field('order_lines')));
        $bookings = $this->bookings(current_time('Y-m-d'));
        $changes  = [...$this->quantityChanges($quantities, $inOrder)[0], ...$bookings->assign($order, $things, $this->table('order'), $this->table('purchase'))];
        // D-1264: a material without a picture takes its purchase's, in the same act.
        $changes  = $changes === [] ? [] : [...$changes, ...$this->firstPictures($bookings->chosenThings())];
        $this->planPlaces($places);

        return $changes === [] ? ['applied' => []] : $this->modelWrite($changes);
    }

    /**
     * E42 (e2e 12.12., 8 bought, 4 stored): the purchases booked now with fewer typed than bought — purchase → the rest. Not a lot
     * purchase, a set or one counted in packs (there the typed count is pieces, D-1646).
     *
     * @param array<int, string>        $quantities purchase → typed quantity
     * @param array<int, ReceiptChoice> $choices
     * @param list<int>                 $inOrder
     * @return array<int, float>
     */
    private function partialRests(int $order, array $quantities, array $choices, array $inOrder): array
    {
        $s         = $this->structure();
        $purchases = $this->table('purchase');
        $out       = [];

        foreach ($choices as $purchase => $choice) {
            $typed = DecimalText::typed(trim((string) ($quantities[$purchase] ?? '')));
            $was   = (float) ($purchases->first($purchase, $s->field('purchase_quantity')) ?? 0);

            if ($typed === null || (float) $typed <= 0.0 || (float) $typed >= $was - 0.0000001 || ! in_array($purchase, $inOrder, true)
                || $choice->set !== null || $purchases->first($purchase, $s->field('purchase_undetermined')) === '1') {
                continue;
            }

            $thing = (int) ($purchases->first($purchase, $s->field('purchase_model')) ?? 0);
            if ($this->receiptPack($purchase, $order, $thing > 0 ? $thing : null)->converts()) {
                continue;
            }

            $out[$purchase] = $was - (float) $typed;
        }

        return $out;
    }

    /**
     * The purchase quantities typed in the receipt that differ from the stored ones: their writes, and the purchases and
     * amounts as the booking should read them. Only purchases of $within count; a quantity below 1 is refused.
     *
     * D-1290, his report 2026-11-09 «preis pro stück wurde nicht umgerechnet auf 50 stück»: where the purchase has a total
     * and a quantity before, the total stays and «Preis je Stück» follows it (old ÷ new) in the same act. «Einstandspreis je
     * Stück» is a computed field (D-1022) and is not written; the booking reads it scaled alike, so the lot's value fits.
     *
     * @param array<int, string> $quantities purchase → typed quantity
     * @param list<int>          $within
     * @return array{0: list<array<string, mixed>>, 1: Table, 2: Table}
     */
    /**
     * Stefan 10.12.: the purchases whose quantity the receipt row changed — typed and not what the purchase holds.
     *
     * @param array<int, string> $quantities purchase → the quantity typed in its row
     * @return array<int, true>
     */
    public function correctedQuantities(array $quantities): array
    {
        $s         = $this->structure();
        $purchases = $this->table('purchase');
        $out       = [];

        foreach ($quantities as $purchase => $typed) {
            $typed = DecimalText::typed(trim((string) $typed));

            if ($typed !== null && abs((float) $typed - (float) ($purchases->first((int) $purchase, $s->field('purchase_quantity')) ?? 0)) >= 0.0000001) {
                $out[(int) $purchase] = true;
            }
        }

        return $out;
    }

    private function quantityChanges(array $quantities, array $within, array $keepPrice = []): array
    {
        $s         = $this->structure();
        $purchases = $this->table('purchase');
        $money     = $this->purchaseMoney(array_map('intval', $within));
        $changes   = [];
        $allowed   = array_flip($within);

        foreach ($quantities as $purchase => $typed) {
            $typed = trim($typed);

            if ($typed === '' || ! isset($allowed[$purchase])) {
                continue;
            }

            // D-1667: a quantity in its unit — «2,5» (m) is a quantity, not a refusal.
            $to  = (float) Quantity::positive($typed);
            $was = (float) ($purchases->first($purchase, $s->field('purchase_quantity')) ?? 0);
            if (abs($was - $to) < 0.0000001) {
                continue;
            }

            $total = $s->hasField('purchase_total_price') ? $purchases->first($purchase, $s->field('purchase_total_price')) : null;
            // E42: a partial delivery keeps the price per piece; the rest is a purchase of its own.
            $keep  = in_array($purchase, $keepPrice, true);
            // Schlusslauf 1.0 (3a): pieces typed over a pack keep what the pack cost, as the row's price shows (old ÷ new).
            $scale = $was > 0 && ! $keep && ($total !== null || isset($this->savedInPieces[$purchase]));
            [$change, $purchases, $money] = $this->rescaled($purchase, $was, $to, $purchases, $money, $scale);
            // E42 (e2e 12.12.): the part that came keeps its share of «Preis gesamt»; the rest takes the other ({@see Bookings::rests()}).
            $sum = $keep && $total !== null ? $money->first((int) $total, $s->field('money_amount')) : null;
            if (is_numeric($sum) && $was > 0) {
                $share = DecimalText::stored((float) $sum * $to / $was);
                $change['values'][(string) $s->field('purchase_total_price')] = ['0' => [(string) $s->field('money_amount') => $share]];
                $money = $money->with((int) $total, $s->field('money_amount'), $share);
            }
            // Schlusslauf 1.0 (3a): pieces saved over a pack are marked in the same act, so no drawing converts them again.
            if (isset($this->savedInPieces[$purchase]) && $s->hasField('description')) {
                $words = trim((string) ($purchases->first($purchase, $s->field('description')) ?? ''));
                if (! SourcePack::markedInPieces($words)) {
                    $change['values'][(string) $s->field('description')] = trim($words . "\n" . SourcePack::PIECES_MARK);
                }
            }
            $changes[] = $change;
        }

        return [$changes, $purchases, $money];
    }

    /**
     * A purchase counted anew, its total kept: «Anzahl» becomes $to and, with $scalePrice, «Preis je Stück» is scaled by
     * $from ÷ $to; the landed price is scaled in the tables only, the model calculates its own (D-1022).
     *
     * @return array{0: array<string, mixed>, 1: Table, 2: Table} the change, and the purchases and amounts as they are after it
     */
    private function rescaled(int $purchase, float $from, float $to, Table $purchases, Table $money, bool $scalePrice): array
    {
        $s      = $this->structure();
        $field  = $s->field('purchase_quantity');
        $text   = QuantityParts::text($to);
        // D-1667: the part the purchase holds keeps its unit and prefix; a purchase without one gets the material's.
        $values = [(string) $field => $purchases->first($purchase, $field) !== null
            ? $this->quantityParts()->rewritten($field, $text)
            : $this->quantityParts()->written($field, $text, ((int) $purchases->first($purchase, $s->field('purchase_model'))) ?: null)];
        $unit   = $purchases->first($purchase, $s->field('purchase_unit_price'));

        if ($scalePrice && $from > 0 && $unit !== null) {
            $factor  = $from / $to;
            $scaled  = static fn (?string $part): ?string => $part === null || $money->first((int) $part, $s->field('money_amount')) === null
                ? null : DecimalText::stored((float) $money->first((int) $part, $s->field('money_amount')) * $factor);
            $newUnit = $scaled($unit);
            // Stefan 22.12. (Set back from 55 St à 0,272727 €: 14,999985 €): where «Preis gesamt» is what the purchase cost at its
            // count, the price each is that total over the new count, so there and back gives the price it had.
            $all  = $s->hasField('purchase_total_price') ? $purchases->first($purchase, $s->field('purchase_total_price')) : null;
            $sum  = $all === null ? null : $money->first((int) $all, $s->field('money_amount'));
            $was  = $money->first((int) $unit, $s->field('money_amount'));
            if ($newUnit !== null && is_numeric($sum) && is_numeric($was) && $to > 0 && abs((float) $was * $from - (float) $sum) < 0.005) {
                $newUnit = DecimalText::stored((float) $sum / $to);
            }
            if ($newUnit !== null) {
                // Key «0»: the money part the purchase already holds is filled, its unit stays.
                $values[(string) $s->field('purchase_unit_price')] = ['0' => [(string) $s->field('money_amount') => $newUnit]];
                $money = $money->with((int) $unit, $s->field('money_amount'), $newUnit);
            }
            $landed = $purchases->first($purchase, $s->field('purchase_landed_price'));
            if ($landed !== null && $landed !== $unit && ($newLanded = $scaled($landed)) !== null) {
                $money = $money->with((int) $landed, $s->field('money_amount'), $newLanded);
            }
        }

        return [['op' => 'set_values', 'record' => (string) $purchase, 'values' => $values], $purchases->with($purchase, $field, $text), $money];
    }

    /**
     * D-1646: the purchases of a receipt that follow a source with a pack content are counted in pieces — «Anzahl» × content,
     * «Preis je Stück» ÷ content, written to the purchase in the same act, so the model calculates the landed price and the lot's
     * «Wert je Stück» per piece (D-1022, D-1627) as for the purchases corrected by hand on 2026-12-02. Without «Bemerkung» at the
     * lot the receipt could not mark what it did, so it converts nothing (D-1611: no step without its way back).
     *
     * Stefan 10.12.: a quantity he corrected in the row is counted in pieces already — no pack on top («10» stays 10, not 100).
     *
     * @param array<int, ?int> $things  purchase → the material it goes in as; null for a new one
     * @param array<int, mixed> $counted purchases whose quantity was corrected in the receipt
     * @return array{0: list<array<string, mixed>>, 1: Table, 2: Table, 3: array<int, string>} changes, tables after them, purchase → mark
     */
    private function packChanges(int $order, array $things, Table $purchases, Table $money, array $counted = []): array
    {
        $s       = $this->structure();
        $changes = [];
        $done    = [];

        foreach ($s->hasField('description') ? array_diff_key($things, $counted) : [] as $purchase => $thing) {
            $pack = $this->receiptPack($purchase, $order, $thing);
            if (! $pack->converts()) {
                continue;
            }
            $was = max(1.0, (float) $purchases->first($purchase, $s->field('purchase_quantity')));
            [$changes[], $purchases, $money] = $this->rescaled($purchase, $was, $was * $pack->factor, $purchases, $money, true);
            $done[$purchase] = SourcePack::note((int) round($was), $pack->factor);
        }

        return [$changes, $purchases, $money, $done];
    }

    /**
     * Stefan 22.12. (Set-Kopf-Prüfung, JST-XH «1 St» = 1 Set à 7,99 €, every one of 460 pieces worth 7,99 €): a set whose purchase
     * counts the sets is counted in pieces in the same act as its receipt — «Anzahl» = the pieces of its rows, «Preis je Stück» =
     * the purchase's total over them, «Preis gesamt» kept — so the model's «Wert je Stück» (Einstandspreis first, D-1627) is the
     * piece's share (D-1381) and not the set's price. The head lot carries the D-1646 mark (sets × pieces per set), so
     * «Rückgängig» and «Set ändern» ({@see self::packsBack()}) count the purchase in sets again. A purchase that counts pieces
     * already (HUABAN «55 St» for 1 set), or sets whose pieces are no whole number per set, is left as it is; counted in
     * pieces once, it no longer counts the sets, so a second receipt converts nothing.
     *
     * @param array<int, ReceiptChoice> $choices
     * @param array<int, string>        $converted purchase → the mark of its conversion
     * @return array{0: list<array<string, mixed>>, 1: Table, 2: Table, 3: array<int, ReceiptChoice>, 4: array<int, string>}
     */
    private function setPieceChanges(array $choices, Table $purchases, Table $money, array $converted): array
    {
        $s       = $this->structure();
        $changes = [];

        if (! $s->hasField('description')) {
            return [$changes, $purchases, $money, $choices, $converted];
        }

        foreach ($choices as $purchase => $choice) {
            $set = $choice->set;

            if ($set === null || isset($converted[$purchase])) {
                continue;
            }

            $was    = (float) ($purchases->first($purchase, $s->field('purchase_quantity')) ?? 0);
            $sets   = $set->sets === null ? $was : (float) $set->sets;
            $pieces = array_sum(array_map(static fn (SplitRow $row): float => (float) Quantity::positive($row->quantity), $set->rows));
            $each   = $sets > 0.0 ? $pieces / $sets : 0.0;

            if ($was < 1.0 || abs($was - $sets) > 0.0000001 || abs($was - round($was)) > 0.0000001 || $each < 2.0 || abs($each - round($each)) > 0.0000001) {
                continue;
            }

            [$changes[], $purchases, $money] = $this->rescaled($purchase, $was, $pieces, $purchases, $money, true);
            $converted[$purchase] = SourcePack::note((int) round($was), (int) round($each));
            $choices[$purchase]   = $choice->asSet($set->sets(QuantityParts::text($sets)));
        }

        return [$changes, $purchases, $money, $choices, $converted];
    }

    /**
     * D-1646, D-1611: taking a receipt back counts a purchase in packs again only where its own lot carries the mark of the
     * conversion ({@see SourcePack::note()}) — the number of packs as the receipt found it. A receipt without the mark converted
     * nothing (an older one, or the 581 purchases corrected by hand), so its purchase stays as it is (Prüftor 02.12.).
     *
     * @param list<int> $purchases the purchases taken back; read before their lots go
     * @return list<array<string, mixed>>
     */
    public function packsBack(array $purchases): array
    {
        $s = $this->structure();

        if ($purchases === [] || ! $s->hasField('description')) {
            return [];
        }

        $lots   = $this->table('lot');
        $bought = $this->table('purchase');
        $money  = $this->purchaseMoney(array_map('intval', $purchases));
        $marks  = [];

        foreach ($lots->ids() as $lot) {
            $purchase = (int) $lots->first($lot, $s->field('lot_purchase'));
            $mark     = in_array($purchase, $purchases, true) ? SourcePack::fromNote((string) ($lots->first($lot, $s->field('description')) ?? '')) : null;
            if ($mark !== null) {
                $marks[$purchase] = $mark;
            }
        }

        $changes = [];
        foreach ($marks as $purchase => [$packs]) {
            $count = (float) $bought->first($purchase, $s->field('purchase_quantity'));
            if ($count > 0 && abs($count - $packs) > 0.0000001) {
                [$changes[], $bought, $money] = $this->rescaled($purchase, $count, (float) $packs, $bought, $money, true);
            }
        }

        return $changes;
    }

    /**
     * Concept R3: a lot purchase told apart into its parts, each with its material; the receipt books them after.
     *
     * @param list<SplitRow> $rows
     * @return array<string, mixed> the modeller's answer
     */
    public function splitPurchase(int $order, int $purchase, array $rows): array
    {
        $this->checkThings(array_values(array_filter(array_map(static fn (SplitRow $r): ?int => $r->thing, $rows))));
        $this->checkGroups(array_values(array_filter(array_map(static fn (SplitRow $r): ?NewThing => $r->new, $rows))));

        return $this->modelWrite(($this->bookings(current_time('Y-m-d')))->split($order, $purchase, $rows, $this->table('order'), $this->table('purchase'), $this->purchaseMoney(array_map('intval', $this->table('order')->all($order, $this->structure()->field('order_lines'))))));
    }

    /**
     * Stefan 08.12. «entspricht wieder nicht den vorgaben»: a supplier's name opens its contact — the node and record of the
     * firm of this name, or null when no firm is called so.
     *
     * @return array{node: int, record: int}|null
     */
    public function firmOf(string $merchant): ?array
    {
        $s = $this->structure();

        if (trim($merchant) === '' || ! $s->hasNode('firm')) {
            return null;
        }

        static $byName = null;

        if ($byName === null) {
            $byName = [];
            $name   = $s->hasField('firm_name') ? $s->field('firm_name') : $s->field('label');

            foreach ($this->modelTree($s->node('firm')) as $node => $row) {
                $table = $this->tableOf($node);

                foreach ($table->ids() as $id) {
                    $byName[mb_strtolower(trim((string) $table->first($id, $name)))] ??= ['node' => (int) $node, 'record' => (int) $id];
                }
            }
        }

        return $byName[mb_strtolower(trim($merchant))] ?? null;
    }

    /**
     * D-1018: the firms a source can name, grouped by the node they live in under «Organisation» (maker, seller …), each node
     * read once.
     *
     * @return array<string, array<int, string>> node name → record id → firm name
     */
    public function firms(): array
    {
        $s = $this->structure();

        if (! $s->hasNode('firm')) {
            return [];
        }

        $name = $s->hasField('firm_name') ? $s->field('firm_name') : $s->field('label');
        $out  = [];

        foreach ($this->modelTree($s->node('firm')) as $node => $row) {
            $table = $this->tableOf($node);

            foreach ($table->ids() as $id) {
                $out[$row['name']][$id] = (string) ($table->first($id, $name) ?? '#' . $id);
            }

            if (isset($out[$row['name']])) {
                asort($out[$row['name']], SORT_NATURAL | SORT_FLAG_CASE);
            }
        }

        return $out;
    }

    /**
     * D-1182: the firms as the modeller's record tree — every node under «Firma» with its depth and its own firms, for the tree chooser
     * with «New here …». Hidden nodes are left out.
     *
     * @return list<array{depth: int, name: string, records: array<int, string>, node: int}>
     */
    public function firmTree(): array
    {
        $s = $this->structure();

        if (! $s->hasNode('firm')) {
            return [];
        }

        $name  = $s->hasField('firm_name') ? $s->field('firm_name') : $s->field('label');
        $tiefe = [];
        $out   = [];
        $nodes = $this->modelTree($s->node('firm'));
        // Prüftor D-1850 (28.12.): archived firms are offered no more — {@see FirmChoice} keeps only the one already chosen.
        $ids   = [];

        foreach ($nodes as $node => $row) {
            if (! $row['hidden']) {
                array_push($ids, ...$this->tableOf($node)->ids());
            }
        }

        $retired = $this->retiredContacts($ids);

        foreach ($nodes as $node => $row) {
            $tiefe[$node] = isset($tiefe[$row['parent']]) ? $tiefe[$row['parent']] + 1 : 0;

            if ($row['hidden']) {
                continue;
            }

            $table   = $this->tableOf($node);
            $records = [];

            foreach ($table->ids() as $id) {
                $records[$id] = (string) ($table->first($id, $name) ?? '#' . $id);
            }

            asort($records, SORT_NATURAL | SORT_FLAG_CASE);
            $out[] = ['depth' => $tiefe[$node], 'name' => $row['name'], 'records' => $records, 'node' => (int) $node, 'retired' => array_intersect_key($retired, $records)];
        }

        return $out;
    }

    /**
     * D-1487: the firms «Plattform» points at once it is a reference — the records under the field's target, each by its own
     * word, read once per request. Empty while the field holds text.
     *
     * @return array<int, string> firm id → word
     */
    public function platformFirms(): array
    {
        if ($this->platformFirms !== null) {
            return $this->platformFirms;
        }

        $s     = $this->structure();
        $field = $s->hasField('order_platform') ? ($this->modelFields($s->node('order'))[$s->field('order_platform')] ?? null) : null;
        $this->platformFirms = [];

        // Before modeller 0.2.164 the field does not say whether it chooses records; a field without a data type does.
        if ($field === null || ! ($field['records'] ?? $field['type'] === null) || $field['target'] < 1) {
            return [];
        }

        $name = $s->hasField('firm_name') ? $s->field('firm_name') : $s->field('label');

        foreach (array_keys($this->modelTree($field['target'])) as $node) {
            $table = $this->tableOf((int) $node);

            foreach ($table->ids() as $id) {
                $this->platformFirms[$id] = trim((string) ($table->first($id, $name) ?? ''));
            }
        }

        return $this->platformFirms;
    }

    /** D-1487: an order's «Plattform» as a word — the stored text, or the word of the firm it points at. */
    public function platformWord(string $stored): string
    {
        $stored = trim($stored);
        $firms  = $stored === '' ? [] : $this->platformFirms();

        return $firms === [] ? $stored : ($firms[(int) $stored] ?? '#' . $stored);
    }

    /**
     * D-1487: what «Plattform» is written as for a shop's name — the name while the field is text, the firm's id once it is a
     * reference; `null` when the name names no firm ({@see \Taxmod\Core\Import\PlatformFirms}).
     */
    public function platformValue(string $name): ?string
    {
        $firms = $this->platformFirms();

        if ($firms === []) {
            return trim($name);
        }

        // The one rule import, order key and this share (Prüftor 2026-11-19): exact, else one firm beginning with the name.
        // Before modeller 0.2.164 the exact word alone.
        $id = class_exists(\Taxmod\Core\Import\PlatformFirms::class)
            ? (new \Taxmod\Core\Import\PlatformFirms($firms))->idOf($name)
            : (array_keys(array_filter($firms, static fn (string $word): bool => mb_strtolower($word) === mb_strtolower(trim($name))))[0] ?? null);

        return $id === null ? null : (string) $id;
    }

    /**
     * D-1249: the link templates of the firm whose name is `$shop`, read once per request for all firms — the order carries the
     * shop as text («Plattform»), so the firm is found by its name; no firm or no template gives empty strings. D-1709: also
     * the firm's cart file template (head, line pattern, upload page).
     *
     * @return array{order: string, product: string, cart_head: string, cart_line: string, cart_link: string}
     */
    public function linkTemplates(string $shop): array
    {
        $s    = $this->structure();
        $shop = mb_strtolower(trim($shop));

        if ($this->linkTemplates === null) {
            $this->linkTemplates = [];

            if ($s->hasNode('firm') && ($s->hasField('firm_order_link') || $s->hasField('firm_product_link') || $s->hasField('firm_cart_line'))) {
                $name = $s->hasField('firm_name') ? $s->field('firm_name') : $s->field('label');
                $read = static fn (Table $table, int $id, string $key): string => $s->hasField($key) ? trim((string) ($table->first($id, $s->field($key)) ?? '')) : '';

                foreach (array_keys($this->modelTree($s->node('firm'))) as $node) {
                    $table = $this->tableOf((int) $node);

                    foreach ($table->ids() as $id) {
                        $key = mb_strtolower(trim((string) ($table->first($id, $name) ?? '')));
                        $this->linkTemplates[$key] ??= ['order' => $read($table, $id, 'firm_order_link'), 'product' => $read($table, $id, 'firm_product_link'),
                            'cart_head' => $read($table, $id, 'firm_cart_head'), 'cart_line' => $read($table, $id, 'firm_cart_line'), 'cart_link' => $read($table, $id, 'firm_cart_link')];
                    }
                }
            }
        }

        $none = ['order' => '', 'product' => '', 'cart_head' => '', 'cart_line' => '', 'cart_link' => ''];

        return $shop === '' ? $none : ($this->linkTemplates[$shop] ?? $none);
    }

    /**
     * D-1256: a group's manufacturer field — the field of that group that points at the list of manufacturers, whichever branch
     * declares it (Bauteile, Hardware …); 0 where the group has none. One read of the group's fields.
     */
    public function manufacturerField(int $group): int
    {
        $s = $this->structure();

        if ($group < 1 || ! $s->hasNode('manufacturer')) {
            return 0;
        }

        foreach ($this->modelFields($group) as $relation => $field) {
            if ($field['target'] === $s->node('manufacturer') && $field['kind'] === 'aggregation') {
                return (int) $relation;
            }
        }

        return 0;
    }

    /** Stefan 01.01.2027: the manufacturer of the register with this name (case and spaces aside); 0 where none is. */
    /**
     * Prüftor r124: the shop's manufacturer as the register's record for the mask's chooser — id, its word and the relation of
     * `$group` that holds it (0 where the group has none).
     *
     * @return array{id: int, word: string, field: int}|null null where the register has no such manufacturer
     */
    public function manufacturerPick(string $name, int $group): ?array
    {
        [$id, $word] = $this->manufacturerMatch($name);

        return $id < 1 ? null : ['id' => $id, 'word' => $word !== '' ? $word : $name, 'field' => $this->manufacturerField($group)];
    }

    public function manufacturerNamed(string $name): int
    {
        return $this->manufacturerMatch($name)[0];
    }

    /** @return array{0: int, 1: string} the register's manufacturer of that name and its word; [0, ''] where there is none */
    private function manufacturerMatch(string $name): array
    {
        $s    = $this->structure();
        $want = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
        // Prüftor r124: «MEAN WELL» is «Mean Well» and «MeanWell» — compared without case, spaces and punctuation too.
        $bare = static fn (string $t): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($t));

        if ($want === '' || ! $s->hasNode('manufacturer')) {
            return [0, ''];
        }

        // CD-7: one read per node of the register — tableOf() keeps each node's records in memory, first() reads that array.
        foreach (array_keys($this->modelTree($s->node('manufacturer'))) as $node) {
            $table = $this->tableOf((int) $node);

            foreach ($table->ids() as $id) {
                $names = array_filter([$s->hasField('firm_name') ? $table->first($id, $s->field('firm_name')) : null, $table->first($id, $s->field('label'))], 'is_string');

                foreach ($names as $named) {
                    if (mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $named))) === $want || ($bare($named) !== '' && $bare($named) === $bare($want))) {
                        return [(int) $id, trim((string) ($table->first($id, $s->field('label')) ?? $named))];
                    }
                }
            }
        }

        return [0, ''];
    }

    /**
     * D-1255, his word 2026-11-09 «evtl herstelleer gleich in wareneingang mit angeben … gleich ins material übernehmen»: the
     * group's manufacturer control, drawn by the modeller (choice with «Neu hier …»); '' where the group has no such field.
     */
    public function manufacturerControl(int $group, string $prefix): string
    {
        $field = $this->manufacturerField($group);

        // D-1274: before modeller 0.2.50 the chooser came without its list and offered only «—».
        if ($field === 0 || version_compare((string) \Taxmod\WordPress\Plugin::VERSION, '0.2.50', '<')) {
            return '';
        }

        return $this->modelControls($group, [$field], $prefix)[$field] ?? '';
    }

    /**
     * @param array<int|string, mixed> $submitted `$_POST[$prefix]`; `mixed`: as posted
     * @return array<int, string> the manufacturer as a raw value for a new material in `$group`, or nothing
     */
    public function manufacturerTyped(array $submitted, int $group): array
    {
        $field = $this->manufacturerField($group);

        return $field === 0 || $submitted === [] ? [] : array_intersect_key($this->modelTyped($group, $submitted), [$field => true]);
    }

    /**
     * F37 (Stefan 18.12. «Namensregel gewinnt»), Earth r103: in a group that composes the «Bezeichnung» a new material is named by
     * the parts of the rule — relation → field name; empty where the group composes none.
     *
     * @return array<int, string>
     */
    public function namePartFields(int $group): array
    {
        return $group > 0 && $this->labelComposedAt($group) ? $this->namePartsOf($group, [])['parts'] : [];
    }

    /** Earth r103: the modeller's controls of the name parts of `$group`, each with its field name, posted under `$prefix`. */
    public function namePartControls(int $group, string $prefix): string
    {
        $parts    = $this->namePartFields($group);
        $controls = $parts === [] ? [] : $this->modelControls($group, array_keys($parts), $prefix);
        $html     = '';

        foreach ($parts as $relation => $name) {
            $html .= isset($controls[$relation]) ? '<label class="taxmod-block">' . esc_html($name) . '<br>' . $controls[$relation] . '</label>' : '';
        }

        return $html;
    }

    /**
     * @param array<int|string, mixed> $submitted `$_POST[$prefix]`; `mixed`: as posted
     * @return array<int, string> the name parts as raw values for a new material in `$group`
     */
    public function namePartsTyped(array $submitted, int $group): array
    {
        $parts = $this->namePartFields($group);

        return $parts === [] || $submitted === [] ? [] : array_intersect_key($this->modelTyped($group, $submitted), $parts);
    }

    /** N25: Fertigung's answer to «which bare boards does this order line name» — `['title' => line]`. */
    public const BOARDS_NAMED = 'taxmod_mf_boards_named';

    /**
     * N25 (2.0, assumption; Koordinator 23.12.): for order lines of a board («Leiterplatte <gerber name>», JLCPCB), the bare
     * board materials of the revisions they name, as Fertigung finds them — every fitting revision, none when no board fits.
     * Only a proposal: nothing is set, the person assigns. One ask per distinct title.
     *
     * @param array<int, string> $titles purchase → its line text
     * @return array<int, list<array{thing: int, revision: int, label: string}>> purchase → proposals
     */
    public function boardProposals(array $titles): array
    {
        $asked = [];
        $out   = [];

        foreach ($titles as $purchase => $title) {
            $title = trim($title);

            if (! str_starts_with($title, 'Leiterplatte ')) {
                continue;
            }

            if (! array_key_exists($title, $asked)) {
                $answer        = apply_filters(self::BOARDS_NAMED, null, ['title' => $title]);
                $asked[$title] = is_array($answer) ? array_values(array_filter($answer, static fn (mixed $b): bool => is_array($b) && (int) ($b['thing'] ?? 0) > 0)) : [];
            }

            if ($asked[$title] !== []) {
                $out[$purchase] = array_map(static fn (array $b): array => ['thing' => (int) $b['thing'], 'revision' => (int) ($b['revision'] ?? 0), 'label' => (string) ($b['label'] ?? '')], $asked[$title]);
            }
        }

        return $out;
    }

    /**
     * Stage 1.6 «Material vorschlagen» (KI-Konzept, step 2; provisional): for an order item without material, the materials it may
     * be — first without AI (earlier order items of the same title that have a material, then the modeller's similarity rule),
     * then, when the AI is on, its verdict: the same material, a similar one to copy with other values, or none. Nothing is
     * written; assigning stays the person's act in «Zuordnen».
     *
     * @return array{purchase: int, text: string, candidates: list<array{record: int, title: string, reason: string}>, ai: array<string, mixed>|null, ai_note: string}
     */
    public function suggestMaterial(int $purchase): array
    {
        $s         = $this->structure();
        $purchases = $this->table('purchase');

        if (! $purchases->has($purchase)) {
            throw StockError::noPurchase($purchase);
        }

        $text  = trim((string) ($purchases->first($purchase, $s->field('label')) ?? ''));
        $key   = \TaxmodStock\Core\Tidy::key($text);
        $out   = [];
        $words = $this->things();

        foreach ($key === '' ? [] : $purchases->ids() as $other) {
            $thing = (int) ($purchases->first($other, $s->field('purchase_model')) ?? 0);

            if ($other !== $purchase && $thing > 0 && ! isset($out[$thing]) && \TaxmodStock\Core\Tidy::key((string) ($purchases->first($other, $s->field('label')) ?? '')) === $key) {
                $out[$thing] = ['record' => $thing, 'title' => $words->word($thing), 'reason' => 'same_title'];
            }
        }

        // N25 (2.0, assumption): a board line names its revision — its bare board first, beside the same title's earlier ones.
        foreach ($this->boardProposals([$purchase => $text])[$purchase] ?? [] as $board) {
            if (! isset($out[$board['thing']])) {
                $out[$board['thing']] = ['record' => $board['thing'], 'title' => $words->word($board['thing']), 'reason' => 'board_revision'];
            }
        }

        foreach ($text === '' ? [] : $this->similarRecords('material', mb_substr($text, 0, 200), '', 5) as $hit) {
            if ($hit['record'] > 0 && ! isset($out[$hit['record']])) {
                $out[$hit['record']] = ['record' => $hit['record'], 'title' => $hit['title'], 'reason' => $hit['reason']];
            }
        }

        $candidates = array_values(array_slice($out, 0, 6, true));
        $ai         = null;
        $note       = '';

        if ($text !== '' && \TaxmodStock\WordPress\Ai\Assistant::usable()) {
            $answer = \TaxmodStock\WordPress\Ai\Assistant::ask('suggest-material',
                'You compare an electronics shop order line with candidate materials of a parts stock. Decide: "same" (one candidate is exactly the bought part), "similar" (one candidate is the same kind of part but some values differ, e.g. voltage or size: name each differing value) or "none". Answer in German for the notes.',
                (string) wp_json_encode(['bought' => $text, 'candidates' => array_map(static fn (array $c): array => ['id' => $c['record'], 'name' => $c['title']], $candidates)], JSON_UNESCAPED_UNICODE),
                ['type' => 'object', 'additionalProperties' => false, 'required' => ['case', 'candidate', 'differences', 'note'], 'properties' => [
                    'case'        => ['type' => 'string', 'enum' => ['same', 'similar', 'none']],
                    'candidate'   => ['type' => 'integer', 'description' => 'id of the chosen candidate, 0 for none'],
                    'differences' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['field', 'candidate_value', 'bought_value'], 'properties' => [
                        'field' => ['type' => 'string'], 'candidate_value' => ['type' => 'string'], 'bought_value' => ['type' => 'string'],
                    ]]],
                    'note'        => ['type' => 'string'],
                ]]);
            $ai   = is_array($answer) ? $answer : null;
            $note = $answer instanceof \WP_Error ? $answer->get_error_message() : '';
        }

        return ['purchase' => $purchase, 'text' => $text, 'candidates' => $candidates, 'ai' => $ai, 'ai_note' => $note];
    }

    /**
     * Stefan 28.12. (Karte «Alles in einer Stufe»): the positions of a demand whose material has no number at all — no maker
     * number, no «Bezugsquelle» with a number — with the AI's proposal for each ({@see PartNumberSuggestion}). With `$ask`
     * false only proposals already answered are shown (the background or an earlier click asked); nothing is written.
     *
     * @param int $max at most this many new questions, 0 for no limit
     * @return array{numbers: array<int, array{maker: string, mpn: string, lcsc: string, confidence: string, note: string}|null>, asked: int, left: int, note: string} thing → proposal (null: none yet)
     */
    public function numberSuggestions(int $demand, bool $ask, float $until = 0.0, int $max = 0): array
    {
        $out   = ['numbers' => [], 'asked' => 0, 'left' => 0, 'note' => ''];
        $lines = $this->demandLinesWithoutNumbers($demand);

        if ($lines === [] || ! \TaxmodStock\WordPress\Ai\Assistant::usable() && ! $this->anyNumberAnswered($lines)) {
            return ['numbers' => array_fill_keys(array_keys($lines), null)] + $out;
        }

        $until = $until > 0.0 ? $until : microtime(true) + 20.0;
        $words = $this->things();

        foreach ($lines as $thing => $label) {
            $data   = \TaxmodStock\Core\PartNumberSuggestion::question($words->word($thing), $label);
            $answer = \TaxmodStock\WordPress\Ai\Assistant::cached(\TaxmodStock\Core\PartNumberSuggestion::TASK, \TaxmodStock\Core\PartNumberSuggestion::SYSTEM, $data, \TaxmodStock\Core\PartNumberSuggestion::SCHEMA);

            if ($answer === null && $ask && \TaxmodStock\WordPress\Ai\Assistant::usable()) {
                if (microtime(true) > $until || ($max > 0 && $out['asked'] >= $max)) {
                    $out['left']++;
                    $out['numbers'][$thing] = null;

                    continue;
                }

                $given = \TaxmodStock\WordPress\Ai\Assistant::ask(\TaxmodStock\Core\PartNumberSuggestion::TASK, \TaxmodStock\Core\PartNumberSuggestion::SYSTEM, $data, \TaxmodStock\Core\PartNumberSuggestion::SCHEMA);
                $out['asked']++;

                if ($given instanceof \WP_Error) {
                    // Queued for Earth or refused: said once, the rest waits.
                    $out['note'] = $given->get_error_message();
                    $answer      = null;
                } else {
                    $answer = $given;
                }
            }

            $out['numbers'][$thing] = is_array($answer) ? \TaxmodStock\Core\PartNumberSuggestion::fromAnswer($answer, $words->word($thing)) : null;
        }

        return $out;
    }

    /**
     * Stefan 28.12.: the proposal taken over — the maker number into the material's «Teilenummer» (only where it has none), the
     * C-number as a «Bezugsquelle» of the shop that confirms it (a shop module answers the number with exactly that part).
     * One act, read once for all materials (CD-7); its way back is {@see self::untakeNumbers()}.
     *
     * @param list<int> $things
     * @return array{applied: list<mixed>, taken: int, confirmed: array<int, list<string>>}
     */
    public function takeNumbers(int $demand, array $things): array
    {
        $proposals = array_filter(array_intersect_key($this->numberSuggestions($demand, false)['numbers'], array_flip(array_map('intval', $things))));

        if ($proposals === []) {
            throw StockError::nothingToBook();
        }

        $ids       = array_map('intval', array_keys($proposals));
        $fields    = $this->makerNumberFields($ids);
        $sources   = $this->sourcesOfThings($ids);
        $firms     = array_replace([], ...array_values($this->firms() ?: [[]]));
        $confirmed = [];
        $changes   = [];
        $taken     = [];

        foreach ($proposals as $thing => $proposal) {
            $thing = (int) $thing;
            $take  = ['mpn' => '', 'source' => null, 'at' => time()];

            if (($fields[$thing] ?? 0) !== 0 && $proposal['mpn'] !== '') {
                // A list of one: a maker number such as «74LVC02AD,118» is not split at its comma.
                $changes[]   = ['op' => 'set_values', 'record' => (string) $thing, 'values' => [(string) $fields[$thing] => [$proposal['mpn']]]];
                $take['mpn'] = $proposal['mpn'];
            }

            // The shop's answer is an outside call per number, not a read of the model.
            foreach ($proposal['lcsc'] === '' ? [] : \TaxmodStock\Core\PartNumberSuggestion::confirmedBy($this->askOffers($proposal['lcsc']), $proposal['lcsc']) as $merchant) {
                $firm = \TaxmodStock\Core\ApiOffers::firmOf($firms, $merchant, \TaxmodStock\Core\ApiOffers::SHOP_FIRMS);

                if ($firm !== null) {
                    $changes            = [...$changes, ...$this->sourceAdded($thing, $sources[$thing] ?? [], $firm, $proposal['lcsc'])];
                    $take['source']     = [$firm, $proposal['lcsc']];
                    $confirmed[$thing][] = $merchant;
                    break;
                }
            }

            if ($take['mpn'] !== '' || $take['source'] !== null) {
                $taken[$thing] = $take;
            }
        }

        if ($changes === []) {
            throw StockError::nothingToBook();
        }

        // Prüftor 29.12.: its way back is read from the changelog of this act — {@see self::takenNumbers()}.
        // The person accepts the AI's proposal: the act says so, and that is how its way back finds it.
        $write   = fn (): array => $this->modelWrite($changes);
        $applied = (array) ((Plugin::takenFromLog() ? ModelDoor::confirming($write) : $write())['applied'] ?? []);
        $this->forgetTables('lager', 'source');
        $this->demandOffers = [];

        return ['applied' => $applied, 'taken' => count($taken), 'confirmed' => $confirmed];
    }

    /**
     * The way back of {@see self::takeNumbers()}: the taken maker number leaves the material again where it still stands, the
     * «Bezugsquelle» it added goes; one act, read once for all materials. Asked again, there is nothing left to take back.
     *
     * @param list<int> $things
     * @return array{applied: list<mixed>}
     */
    public function untakeNumbers(int $demand, array $things): array
    {
        $taken = array_intersect_key($this->takenNumbers($demand), array_flip(array_map('intval', $things)));

        if ($taken === []) {
            throw StockError::nothingToBook();
        }

        $ids     = array_map('intval', array_keys($taken));
        $fields  = $this->makerNumberFields($ids, true);
        $records = $this->modelRecords($ids);
        $sources = $this->sourcesOfThings($ids);
        $ops     = [];

        foreach ($taken as $thing => $take) {
            $field = $fields[(int) $thing] ?? 0;

            $held = array_values(array_filter(array_map('trim', $records?->all((int) $thing, $field) ?? [])));
            $left = array_values(array_filter($held, static fn (string $v): bool => SourcePack::key($v) !== SourcePack::key((string) ($take['mpn'] ?? ''))));

            // Only the taken number goes: a list field keeps the numbers beside it (Earth 29.12.), a single one is cleared.
            if ($field !== 0 && (string) ($take['mpn'] ?? '') !== '' && count($left) < count($held)) {
                $ops[] = ['op' => 'set_values', 'record' => (string) $thing, 'values' => [(string) $field => ($take['how'] ?? 'set') === 'appended' && $left !== [] ? ['values' => $left] : '']];
            }

            foreach (is_array($take['source'] ?? null) ? $sources[(int) $thing] ?? [] : [] as $row) {
                if ($row->part !== null && $row->firm === (int) $take['source'][0] && SourcePack::key($row->number) === SourcePack::key((string) $take['source'][1])) {
                    $ops[] = ['op' => 'remove_record', 'record' => $row->part];
                }
            }
        }

        $applied = $ops === [] ? [] : (array) ($this->modelWrite($ops)['applied'] ?? []);
        $this->forgetTables('lager', 'source');
        $this->demandOffers = [];

        if ($applied === []) {
            throw StockError::nothingToBook();
        }

        return ['applied' => $applied];
    }

    /**
     * Prüftor 29.12. (way back from the changelog, never from an option or transient): what {@see self::takeNumbers()} took over
     * for the materials of a demand — the maker number an act confirmed by a person set where the material had none (the
     * changelog's `confirmed_by`, {@see ModelDoor::confirming()}), still standing and at most {@see self::TAKEN_DAYS} days ago,
     * and the «Bezugsquelle» that same act created. Nothing is kept beside the model.
     *
     * @return array<int, array{mpn: string, how: 'set'|'appended', source: ?array{0: int, 1: string}, at: int, act: int}> thing → what was taken over
     */
    public function takenNumbers(int $demand): array
    {
        $s = $this->structure();

        if (! Plugin::takenFromLog()) {
            return [];
        }

        $purchases = $this->table('purchase');
        $things    = [];

        foreach (array_map('intval', $this->table('order')->all($demand, $s->field('order_lines'))) as $line) {
            $thing = (int) ($purchases->first($line, $s->field('purchase_model')) ?? 0);

            if ($thing > 0) {
                $things[$thing] = true;
            }
        }

        $ids     = array_keys($things);
        $fields  = $ids === [] ? [] : $this->makerNumberFields($ids, true);
        $byField = [];

        foreach (array_filter($fields) as $thing => $field) {
            $byField[$field][] = (int) $thing;
        }

        $since   = time() - self::TAKEN_DAYS * DAY_IN_SECONDS;
        $records = $byField === [] ? null : $this->modelRecords(array_keys(array_filter($fields)));
        $acts    = [];

        foreach ($byField as $field => $of) {
            foreach (ModelDoor::valueSetInAct($of, (int) $field) as $thing => $set) {
                $now   = array_map(static fn (string $v): string => SourcePack::key($v), array_filter(array_map('trim', $records?->all((int) $thing, (int) $field) ?? [])));
                $wrote = trim((string) ($set['after'] ?? ''));
                $how   = (string) ($set['how'] ?? 'set');

                // Taken over: confirmed by a person as {@see self::takeNumbers()} writes — appended to a list field (Earth 29.12.:
                // «Teilenummer» is one) or set where the field was empty —, still standing, not older than the way back lasts.
                if (($set['confirmed_by'] ?? null) !== null && $wrote !== '' && ($how === 'appended' || trim((string) $set['before']) === '')
                    && in_array(SourcePack::key($wrote), $now, true)
                    && ($at = (new \DateTimeImmutable($set['at'], wp_timezone()))->getTimestamp()) >= $since) {
                    $acts[(int) $thing] = ['mpn' => $wrote, 'how' => $how === 'appended' ? 'appended' : 'set', 'source' => null, 'at' => $at, 'act' => (int) $set['act']];
                }
            }
        }

        $sources = $acts === [] ? [] : $this->sourcesOfThings(array_keys($acts));
        $parts   = [];

        foreach ($sources as $thing => $rows) {
            foreach ($rows as $row) {
                if ($row->part !== null && $row->firm !== null && trim($row->number) !== '') {
                    $parts[$row->part] = [(int) $thing, $row];
                }
            }
        }

        foreach ($parts === [] ? [] : ModelDoor::createdInAct(array_keys($parts)) as $part => $act) {
            [$thing, $row] = $parts[$part];

            if (($acts[$thing]['act'] ?? 0) === (int) $act) {
                $acts[$thing]['source'] = [(int) $row->firm, trim($row->number)];
            }
        }

        return $acts;
    }

    /** Prüftor 28.12. (#835): how many days the way back of taken-over numbers is offered. */
    private const TAKEN_DAYS = 14;

    /**
     * The changes adding one «Bezugsquelle» to a material whose sources are known — as {@see self::addSource()}, without reading
     * them again; nothing where the material has it already. A new Lager record gets a ref of its own, so several go in one act.
     *
     * @param list<SourceRow> $rows
     * @return list<array<string, mixed>>
     */
    private function sourceAdded(int $thing, array $rows, int $firm, string $number): array
    {
        $s     = $this->structure();
        $parts = [];

        foreach ($rows as $row) {
            if ($row->firm === $firm && SourcePack::key($row->number) === SourcePack::key($number)) {
                return [];
            }

            $parts[(string) $row->part] = array_filter([
                (string) $s->field('source_firm')   => $row->firm === null ? '' : (string) $row->firm,
                (string) $s->field('source_number') => $row->number,
            ] + ($s->hasField('source_content') ? [(string) $s->field('source_content') => $row->content] : []), static fn (string $v): bool => $v !== '');
        }

        $parts['new0'] = [(string) $s->field('source_firm') => (string) $firm, (string) $s->field('source_number') => trim($number)];
        $lager         = $this->lagerRecordOf($thing);
        $changes       = (new \TaxmodStock\Core\LagerChanges($s))->sourceLines($thing, $lager, $parts, []);

        return $lager !== null ? $changes : array_map(static fn (array $c): array => array_replace($c, isset($c['ref']) ? ['ref' => 'lager' . $thing] : [], ($c['record'] ?? '') === '@lager' ? ['record' => '@lager' . $thing] : []), $changes);
    }

    /**
     * The demand's materials without any number, with the position's text.
     *
     * @return array<int, string> thing → position text
     */
    private function demandLinesWithoutNumbers(int $demand): array
    {
        $s         = $this->structure();
        $purchases = $this->table('purchase');
        $labels    = [];

        foreach (array_map('intval', $this->table('order')->all($demand, $s->field('order_lines'))) as $line) {
            $thing = (int) ($purchases->first($line, $s->field('purchase_model')) ?? 0);

            if ($thing > 0 && ! isset($labels[$thing])) {
                $labels[$thing] = trim((string) $purchases->first($line, $s->field('label')));
            }
        }

        if ($labels === []) {
            return [];
        }

        $makers  = $this->makerKeys(array_keys($labels));
        $sources = $this->sourcesOfThings(array_keys($labels));

        return array_filter($labels, static fn (int $thing): bool => ($makers[$thing] ?? []) === []
            && array_filter($sources[$thing] ?? [], static fn (SourceRow $row): bool => trim($row->number) !== '') === [], ARRAY_FILTER_USE_KEY);
    }

    /** @param array<int, string> $lines */
    private function anyNumberAnswered(array $lines): bool
    {
        $words = $this->things();

        foreach ($lines as $thing => $label) {
            if (\TaxmodStock\WordPress\Ai\Assistant::cached(\TaxmodStock\Core\PartNumberSuggestion::TASK, \TaxmodStock\Core\PartNumberSuggestion::SYSTEM, \TaxmodStock\Core\PartNumberSuggestion::question($words->word($thing), $label), \TaxmodStock\Core\PartNumberSuggestion::SCHEMA) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The «Teilenummer» field of each material's own node — one read of the nodes and the maker numbers, the fields once per
     * node (CD-7); 0 where it has none or (unless `$any`) already holds a number.
     *
     * @param list<int> $things
     * @return array<int, int> thing → field
     */
    private function makerNumberFields(array $things, bool $any = false): array
    {
        $nodes  = $this->nodesOf($things);
        $makers = $any ? [] : $this->makerKeys($things);
        $wanted = $this->partNumberFields();
        $byNode = [];
        $out    = [];

        foreach ($things as $thing) {
            $node = (int) ($nodes[$thing] ?? 0);

            if ($node !== 0 && ! isset($byNode[$node])) {
                $byNode[$node] = array_values(array_intersect($wanted, array_map('intval', array_keys($this->modelFields($node)))));
            }

            $out[$thing] = $node !== 0 && ($byNode[$node] ?? []) !== [] && ($any || ($makers[$thing] ?? []) === []) ? (int) $byNode[$node][0] : 0;
        }

        return $out;
    }

    /**
     * One search of every shop module for a number, as «Angebote» asks.
     *
     * @return list<array<string, mixed>>
     */
    private function askOffers(string $query): array
    {
        $answer = apply_filters(\TaxmodStock\WordPress\Admin\PurchasePage::OFFERS, ['list' => [], 'errors' => [], 'notes' => []], $query, 1);

        return is_array($answer['list'] ?? null) ? array_values(array_filter($answer['list'], 'is_array')) : [];
    }

    /**
     * D-1695: the materials or contacts that look like the one about to be made — the modeller's one rule (taxmod/similar-records),
     * the stock only naming its fields: a material by its name and every field pointing at the data element «Teilenummer», a
     * contact by its name.
     *
     * @return list<array{record: int, node: int, title: string, reason: string, score: float}>
     */
    public function similarRecords(string $kind, string $name, string $number = '', int $limit = 8): array
    {
        $s       = $this->structure();
        $contact = $kind === 'contact';
        $root    = $contact ? $this->contactRoot() : ($s->hasNode('material_root') ? $s->node('material_root') : ($this->modelFields($s->node('lager'))[$s->field('lager_thing')]['target'] ?? 0));
        $named   = $contact ? ($s->hasField('firm_name') ? $s->field('firm_name') : 0) : $s->field('label');
        $ids     = $contact ? [] : $this->partNumberFields();
        $values  = array_filter([$named => trim($name)] + ($ids === [] ? [] : [$ids[0] => trim($number)]), static fn (string $v): bool => $v !== '');

        if ($root === 0 || $named === 0 || $values === []) {
            return [];
        }

        $answer = apply_filters('taxmod_similar_records', [], $root, $values, $ids, [$named], ['limit' => $limit]);

        if ($answer instanceof \WP_Error) {
            throw StockError::fromModel($answer->get_error_message());
        }

        return array_values(array_map(static fn (array $m): array => [
            'record' => (int) ($m['record'] ?? 0), 'node' => (int) ($m['node'] ?? 0), 'title' => (string) ($m['title'] ?? ''),
            'reason' => (string) ($m['reason'] ?? ''), 'score' => (float) ($m['score'] ?? 0),
        ], array_filter((array) $answer, 'is_array')));
    }

    /**
     * Every field pointing at the data element «Teilenummer», in one ask of the modeller's field list (CD-7).
     *
     * @return list<int>
     */
    private function partNumberFields(): array
    {
        return $this->elementFieldsOf('part_number');
    }

    /**
     * Live 04.12. (151 of 201 findings, e.g. «Kauf 41273: 40 eingegangen, 1 gekauft»): a purchase counted in packs or strips
     * whose receipt booked the pieces is no double. Before D-1646 the receipt booked pieces and left the purchase in packs, so
     * its quantity times the pieces of one bought unit (D-1178, D-1596) or of the source's pack (D-1646) is what came in. A
     * receipt that converted the purchase itself carries the mark of D-1646 on its lot and is not multiplied again.
     *
     * @param list<array{purchase: int, thing: int, bought: float, received: float, lots: list<int>}> $rows
     * @return list<array{purchase: int, thing: int, bought: float, received: float, lots: list<int>}>
     */
    private function withoutPacksInPieces(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $s       = $this->structure();
        $lots    = $this->table('lot');
        $orders  = $this->table('order');
        $units   = $this->boughtUnits(array_values(array_unique(array_column($rows, 'thing'))));
        $orderOf = [];

        foreach ($orders->ids() as $order) {
            foreach ($orders->all($order, $s->field('order_lines')) as $purchase) {
                $orderOf[(int) $purchase] = $order;
            }
        }

        return array_values(array_filter($rows, function (array $row) use ($s, $lots, $units, $orderOf): bool {
            foreach ($row['lots'] as $lot) {
                if ($s->hasField('description') && SourcePack::fromNote((string) ($lots->first($lot, $s->field('description')) ?? '')) !== null) {
                    return true;
                }
            }

            $pack   = $this->sourcePack($row['purchase'], $orderOf[$row['purchase']] ?? 0, $row['thing']);
            $pieces = max(1, ($units[$row['thing']] ?? null)?->content ?? 1, $pack->converts() ? $pack->factor : 1);

            return $row['received'] > $row['bought'] * $pieces + 0.0000001;
        }));
    }

    /** D-1184: the root of the contact branch — its own node, or the firms' node on a structure that does not name it. */
    public function contactRoot(): int
    {
        $s = $this->structure();

        return $s->hasNode('contact') ? $s->node('contact') : ($s->hasNode('firm') ? $s->node('firm') : 0);
    }

    /**
     * D-1184: the contact branch, one read-tree.
     *
     * @return array<int, array{name: string, parent: int, class: string, hidden: bool}>
     */
    public function contactTree(): array
    {
        $root = $this->contactRoot();

        return $root > 0 ? $this->modelTree($root) : [];
    }

    /**
     * D-1184: the contacts under `$node` with the number of stock sources naming each — one read per node and one of the sources (CD-7).
     *
     * @return list<array{id: int, name: string, node: int, group: string, sources: int, roles: string}>
     */
    public function contacts(int $node, string $search = ''): array
    {
        $s    = $this->structure();
        $tree = $this->contactTree();
        $root = $this->contactRoot();

        if (! isset($tree[$node])) {
            return [];
        }

        $name    = $s->hasField('firm_name') ? $s->field('firm_name') : $s->field('label');
        $first   = $s->hasField('contact_first_name') ? $s->field('contact_first_name') : 0;
        $records = [];

        foreach (array_keys(Contacts::branch($tree, $node)) as $at) {
            $table = $this->tableOf($at);

            foreach ($table->ids() as $id) {
                $records[$at][$id] = Contacts::displayName((string) ($table->first($id, $name) ?? ''), $first > 0 ? (string) ($table->first($id, $first) ?? '') : '', $id);
            }
        }

        return Contacts::rows($tree, $root, $node, $records, $this->sourceCounts(), $search, null, $this->contactRoles($records));
    }

    /** Plan 2.0 N7: whether the model gives contacts the field «Rollen» (structure field contact_roles). */
    public function hasContactRoles(): bool
    {
        return $this->structure()->hasField('contact_roles');
    }

    /**
     * Plan 2.0 N7: each contact's partner roles (Lieferant, Hersteller, Kunde, Versanddienst) as one text — the field's choice list
     * read once, the values from the tables already read for the names (CD-7).
     *
     * @param array<int, array<int, string>> $records node → record → display name
     * @return array<int, string> contact → roles; a contact without one is left out
     */
    private function contactRoles(array $records): array
    {
        $s = $this->structure();

        if (! $s->hasField('contact_roles')) {
            return [];
        }

        $field  = $s->field('contact_roles');
        $choice = (int) ($this->modelFields($this->contactRoot())[$field]['target'] ?? 0);
        $names  = $choice > 0 ? array_map(static fn (array $node): string => (string) $node['name'], array_diff_key($this->modelTree($choice), [$choice => true])) : [];
        $out    = [];

        foreach (array_keys($records) as $at) {
            $table = $this->tableOf($at);

            foreach (array_keys($records[$at]) as $id) {
                $roles = Contacts::roles($table->all($id, $field), $names);

                if ($roles !== '') {
                    $out[$id] = $roles;
                }
            }
        }

        return $out;
    }

    /**
     * D-1184: contact → how many sources («Bezugsquellen») of the stock name it.
     *
     * @return array<int, int>
     */
    private function sourceCounts(): array
    {
        $s = $this->structure();

        if (! $s->hasNode('source') || ! $s->hasField('source_firm')) {
            return [];
        }

        $parts = $this->table('source');
        $out   = [];

        foreach ($parts->ids() as $part) {
            $firm = (int) ($parts->first($part, $s->field('source_firm')) ?? 0);

            if ($firm > 0) {
                $out[$firm] = ($out[$firm] ?? 0) + 1;
            }
        }

        return $out;
    }

    /**
     * D-1184: the materials whose sources name this contact, thing → name, for the row's details.
     *
     * @return array<int, string>
     */
    public function suppliedBy(int $contact): array
    {
        $s = $this->structure();

        if (! $s->hasNode('source') || ! $s->hasField('source_firm') || ! $s->hasField('lager_sources')) {
            return [];
        }

        $parts = $this->table('source');
        $lager = $this->table('lager');
        $mine  = [];

        foreach ($parts->ids() as $part) {
            if ((int) ($parts->first($part, $s->field('source_firm')) ?? 0) === $contact) {
                $mine[$part] = true;
            }
        }

        $things = [];

        foreach ($mine === [] ? [] : $lager->ids() as $record) {
            foreach ($lager->all($record, $s->field('lager_sources')) as $part) {
                if (isset($mine[(int) $part]) && ($thing = (int) ($lager->first($record, $s->field('lager_thing')) ?? 0)) > 0) {
                    $things[] = $thing;
                }
            }
        }

        $names = $this->recordLabels(array_values(array_unique($things)));
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /**
     * B18 (2.0, provisional): the materials the manufacturer no longer makes, each with its successor (0: none named). One read of
     * the Lager records; empty while the model has no «Abgekündigt».
     *
     * @return array<int, int> material → successor material
     */
    public function discontinued(): array
    {
        if ($this->discontinued !== null) {
            return $this->discontinued;
        }

        $s = $this->structure();

        if (! $s->hasField('lager_discontinued')) {
            return $this->discontinued = [];
        }

        $lager = $this->table('lager');
        $out   = [];

        foreach ($lager->ids() as $record) {
            $flag  = strtolower(trim((string) ($lager->first($record, $s->field('lager_discontinued')) ?? '')));
            $thing = (int) ($lager->first($record, $s->field('lager_thing')) ?? 0);

            if ($thing > 0 && in_array($flag, ['1', 'ja', 'yes', 'true'], true)) {
                $out[$thing] = $s->hasField('lager_successor') ? (int) ($lager->first($record, $s->field('lager_successor')) ?? 0) : 0;
            }
        }

        return $this->discontinued = $out;
    }

    /** @var array<int, int>|null */
    private ?array $discontinued = null;

    /**
     * N1 (2.0, provisional): per material the terms of the source that counts for reordering ({@see ReorderPoint::terms()}) —
     * lead time in days and minimum order quantity; empty while the model has neither field. One read of the sources.
     *
     * @param list<int> $things
     * @return array<int, array{lead: int, moq: float}>
     */
    public function reorderTerms(array $things): array
    {
        $s = $this->structure();

        if ($things === [] || ! $s->hasNode('source') || ! $s->hasField('lager_sources') || (! $s->hasField('source_lead_days') && ! $s->hasField('source_min_quantity'))) {
            return [];
        }

        $parts  = $this->table('source');
        $lager  = $this->table('lager');
        $number = static fn (int $part, string $key): float => $s->hasField($key) && is_numeric($parts->first($part, $s->field($key))) ? (float) $parts->first($part, $s->field($key)) : 0.0;
        $out    = [];

        foreach ($things as $thing) {
            $record = $this->things()->lagerOf($thing);
            $terms  = [];

            foreach ($record === null ? [] : $lager->all($record, $s->field('lager_sources')) as $part) {
                $terms[] = ['lead' => (int) $number((int) $part, 'source_lead_days'), 'moq' => $number((int) $part, 'source_min_quantity')];
            }

            if ($terms !== []) {
                $out[$thing] = \TaxmodStock\Core\ReorderPoint::terms($terms);
            }
        }

        return $out;
    }

    /**
     * N3 (2.0): what these lots went into and what they contain ({@see \TaxmodStock\Core\Trace}) — the bookings naming a
     * reference, one pass (CD-7).
     *
     * @param list<int> $lots
     * @return array{used: array<int, list<array{reference: int, kind: string, date: string, quantity: float}>>, contains: array<int, list<array{lot: int, thing: int, quantity: float, reference: int}>>}
     */
    public function traceOfLots(array $lots): array
    {
        $s = $this->structure();

        if ($lots === [] || ! $s->hasField('transaction_reference')) {
            return ['used' => [], 'contains' => []];
        }

        $kinds = [];

        foreach (['receipt', 'build', 'consumption', 'sale', 'loss', 'scrap'] as $kind) {
            if ($s->hasValue('kind_' . $kind)) {
                $kinds[(int) $s->value('kind_' . $kind)] = $kind;
            }
        }

        $ledger = $this->ledger();
        $deals  = $this->table('transaction');
        $lines  = $this->table('line');
        $found  = [];

        foreach ($deals->ids() as $deal) {
            $kind      = $kinds[(int) $deals->first($deal, $s->field('transaction_kind'))] ?? null;
            $reference = (int) $deals->first($deal, $s->field('transaction_reference'));

            if ($kind === null || $reference <= 0) {
                continue;
            }

            $date = substr((string) $deals->first($deal, $s->field('transaction_date')), 0, 10);

            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $lot = (int) $lines->first((int) $line, $s->field('line_lot'));

                if ($lot > 0) {
                    $found[] = ['kind' => $kind, 'reference' => $reference, 'date' => $date, 'lot' => $lot, 'thing' => (int) ($ledger->thingOf($lot) ?? 0), 'quantity' => (float) $lines->first((int) $line, $s->field('line_quantity'))];
                }
            }
        }

        return \TaxmodStock\Core\Trace::of($found, array_map('intval', $lots));
    }

    /**
     * N11 (2.0, provisional): the document journal beside the quantity journal — every transaction of a month as one line: its
     * date, kind, reference, how many lines and the pieces in and out. Read from the same transactions, nothing stored.
     *
     * @return list<array{deal: int, date: string, kind: int, reference: int, lines: int, in: float, out: float}> newest first
     */
    public function documentJournal(string $month): array
    {
        $s     = $this->structure();
        $deals = $this->table('transaction');
        $lines = $this->table('line');
        $refs  = $s->hasField('transaction_reference');
        $out   = [];

        foreach ($deals->ids() as $deal) {
            $date = (string) $deals->first($deal, $s->field('transaction_date'));

            if (substr($date, 0, 7) !== $month) {
                continue;
            }

            $in = $taken = 0.0;
            $ids = $deals->all($deal, $s->field('transaction_lines'));

            foreach ($ids as $line) {
                $quantity = (float) $lines->first((int) $line, $s->field('line_quantity'));
                $quantity >= 0.0 ? $in += $quantity : $taken -= $quantity;
            }

            $out[] = ['deal' => (int) $deal, 'date' => $date, 'kind' => (int) $deals->first($deal, $s->field('transaction_kind')),
                'reference' => $refs ? (int) $deals->first($deal, $s->field('transaction_reference')) : 0, 'lines' => count($ids), 'in' => $in, 'out' => $taken];
        }

        usort($out, static fn (array $a, array $b): int => [$b['date'], $b['deal']] <=> [$a['date'], $a['deal']]);

        return $out;
    }

    /**
     * N8 (2.0): the month report — the stock's value now, the month's losses and the slow movers. One pass over the bookings
     * (CD-7), the prices of the lots concerned in one read.
     *
     * @return array{value: float, unpriced: int, losses: array{rows: list<array{thing: int, pieces: float, value: float, unpriced: int}>, total: float}, slow: list<array{thing: int, pieces: float, value: float, last: string}>}
     */
    public function monthReport(string $month, string $today, int $slowDays = 365): array
    {
        $s      = $this->structure();
        $ledger = $this->ledger();
        $kinds  = [];

        foreach (['loss', 'scrap', 'consumption', 'sale', 'build'] as $kind) {
            if ($s->hasValue('kind_' . $kind)) {
                $kinds[(int) $s->value('kind_' . $kind)] = $kind;
            }
        }

        $deals   = $this->table('transaction');
        $lines   = $this->table('line');
        $found   = [];
        $lastOut = [];

        foreach ($deals->ids() as $deal) {
            $kind = $kinds[(int) $deals->first($deal, $s->field('transaction_kind'))] ?? null;

            if ($kind === null) {
                continue;
            }

            $date = substr((string) $deals->first($deal, $s->field('transaction_date')), 0, 10);

            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $lot      = (int) $lines->first((int) $line, $s->field('line_lot'));
                $thing    = $ledger->thingOf($lot);
                $quantity = (float) $lines->first((int) $line, $s->field('line_quantity'));

                if ($thing === null) {
                    continue;
                }

                if ($quantity < 0.0 && $date > ($lastOut[$thing] ?? '')) {
                    $lastOut[$thing] = $date;
                }

                if (in_array($kind, ['loss', 'scrap'], true) && substr($date, 0, 7) === $month) {
                    $found[] = ['date' => $date, 'kind' => $kind, 'thing' => $thing, 'lot' => $lot, 'quantity' => $quantity];
                }
            }
        }

        $rests = [];

        foreach ($ledger->things() as $thing) {
            foreach ($ledger->lotsOf($thing) as $lot) {
                $rest = $ledger->restOf($lot);

                if ($rest > 0.0) {
                    $rests[$lot] = [$thing, $rest];
                }
            }
        }

        $prices   = (new InboundService($this))->lotPrices(array_values(array_unique([...array_keys($rests), ...array_column($found, 'lot')])));
        $stock    = [];
        $unpriced = 0;

        foreach ($rests as $lot => [$thing, $rest]) {
            $stock[$thing] ??= ['pieces' => 0.0, 'value' => 0.0];
            $stock[$thing]['pieces'] += $rest;
            $stock[$thing]['value']  += $rest * ($prices[$lot] ?? 0.0);
            $unpriced                += isset($prices[$lot]) ? 0 : 1;
        }

        return [
            'value'    => array_sum(array_column($stock, 'value')),
            'unpriced' => $unpriced,
            'losses'   => \TaxmodStock\Core\MonthReport::losses($found, $prices, $month),
            'slow'     => \TaxmodStock\Core\MonthReport::slowMovers($stock, $lastOut, $today, $slowDays),
        ];
    }

    /**
     * N1 (2.0, provisional): what each material was used per day over the last `$days` days — the Verbrauch bookings, one pass over
     * the book (CD-7). A Storno of a consumption books the pieces back and so lowers it again.
     *
     * @return array<int, float> material → pieces per day
     */
    public function usedPerDay(string $today, int $days = 365): array
    {
        $s = $this->structure();

        if (! $s->hasValue('kind_consumption')) {
            return [];
        }

        $since  = (new \DateTimeImmutable(substr($today, 0, 10)))->modify('-' . max(1, $days) . ' days')->format('Y-m-d');
        $deals  = $this->table('transaction');
        $lines  = $this->table('line');
        $ledger = $this->ledger();
        $used   = [];

        foreach ($deals->ids() as $deal) {
            if ((int) $deals->first($deal, $s->field('transaction_kind')) !== $s->value('kind_consumption')
                || substr((string) $deals->first($deal, $s->field('transaction_date')), 0, 10) < $since) {
                continue;
            }

            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $thing = $ledger->thingOf((int) $lines->first((int) $line, $s->field('line_lot')));

                if ($thing !== null) {
                    $used[$thing] = ($used[$thing] ?? 0.0) - (float) $lines->first((int) $line, $s->field('line_quantity'));
                }
            }
        }

        return array_map(static fn (float $pieces): float => max(0.0, $pieces) / max(1, $days), $used);
    }

    /**
     * D-1184: a new contact in a node of the contact branch, by its name (and a person's first name); the rest is filled in the editor.
     *
     * @return int the new record
     */
    public function createContact(int $node, string $name, string $firstName = ''): int
    {
        $s    = $this->structure();
        $name = trim($name);

        if ($name === '' || ! $s->hasField('firm_name')) {
            throw StockError::contactWithoutName();
        }

        if (Contacts::branch($this->contactTree(), $node) === [] || $node === $this->contactRoot()) {
            throw StockError::notAContactGroup($node);
        }

        $values = [(string) $s->field('firm_name') => $name];

        if (trim($firstName) !== '' && $this->hasContactFirstName($node)) {
            $values[(string) $s->field('contact_first_name')] = trim($firstName);
        }

        $answer = $this->modelWrite([
            ['op' => 'create_record', 'ref' => 'kontakt', 'node' => (string) $node],
            ['op' => 'set_values', 'record' => '@kontakt', 'values' => $values],
        ]);

        return (int) ($answer['refs']['kontakt'] ?? 0);
    }

    /** D-1184: whether the node's contacts carry a first name (a person). */
    public function hasContactFirstName(int $node): bool
    {
        $s = $this->structure();

        return $s->hasField('contact_first_name') && isset($this->modelFields($node)[$s->field('contact_first_name')]);
    }

    /**
     * D-1010 for D-1184: the contact just created is taken back again.
     *
     * @return array<string, mixed> the modeller's answer
     */
    public function removeContact(int $record): array
    {
        return $this->modelWrite([['op' => 'remove_record', 'record' => $record]]);
    }

    /**
     * Stefan 28.12.2026 («tme» created as manufacturer by mistake, «Löschen sollte nur gehen wenn nicht verwendet, ansonsten
     * archiviert»): how many other records point at each contact — one query for all (CD-7). A contact nobody uses is absent.
     *
     * @param list<int> $contacts
     * @return array<int, int> contact → number of records referring to it
     */
    public function contactUses(array $contacts): array
    {
        $out = [];

        foreach ($this->modelReferrersOf(array_values(array_unique(array_filter($contacts)))) as $contact => $records) {
            $count = count(array_diff($records, [$contact]));

            if ($count > 0) {
                $out[(int) $contact] = $count;
            }
        }

        return $out;
    }

    /**
     * Earth 28.12. (1.9.12 red, contacts 47837/87163): the contact nodes that carry the contacts' field «Archiviert» — its own role
     * `contact_retired` (the material's `retired` 149000111899 stays at the material model); the modeller refuses a value a node does
     * not carry. One field read per contact node (few), cached. Without the role, no node: only unused contacts can go.
     *
     * @return array<int, true> node → carries «Archiviert»
     */
    public function contactNodesWithRetired(): array
    {
        if ($this->contactRetiredNodes !== null) {
            return $this->contactRetiredNodes;
        }

        $s   = $this->structure();
        $out = [];

        if ($s->hasField('contact_retired')) {
            $field = $s->field('contact_retired');

            foreach (array_keys($this->contactTree()) as $node) {
                if (isset($this->modelFields((int) $node)[$field])) {
                    $out[(int) $node] = true;
                }
            }
        }

        return $this->contactRetiredNodes = $out;
    }

    /** @var array<int, true>|null */
    private ?array $contactRetiredNodes = null;

    /**
     * Stefan 28.12.2026: the contacts archived — kept for the records that point at them, left out of the contact list unless asked
     * for. The same field «Archiviert» as a material's or a place's (it lies at the model's base node); one read for all.
     *
     * @param list<int> $contacts
     * @return array<int, true> contact → archived
     */
    public function retiredContacts(array $contacts): array
    {
        if ($contacts === [] || ! $this->structure()->hasField('contact_retired')) {
            return [];
        }

        $words = $this->fieldWords($contacts, ['contact_retired'])['contact_retired'] ?? [];

        return array_fill_keys(array_keys(array_filter($words, static fn (string $word): bool => $word === '1')), true);
    }

    /**
     * Stefan 28.12.2026: «Löschen / Archivieren» of contacts in one act — a contact nobody uses is removed, one in use is archived;
     * «Reaktivieren» (`$retire` false) brings archived ones back (D-1611). Its change number takes the act back.
     *
     * @param list<int> $contacts
     * @return array{answer: array<string, mixed>, deleted: int, archived: int}
     */
    public function deleteOrRetireContacts(array $contacts, bool $retire = true): array
    {
        $contacts = array_values(array_unique(array_filter($contacts)));

        if ($contacts === []) {
            throw StockError::nothingToBook();
        }

        $known = array_column($this->contacts($this->contactRoot()), 'node', 'id');

        foreach ($contacts as $contact) {
            if (! isset($known[$contact])) {
                throw StockError::notAContactGroup($contact);
            }
        }

        $s = $this->structure();

        if (! $retire) {
            if (! $s->hasField('contact_retired')) {
                throw StockError::cannotRetire(__('in use; archiving needs the field «Archiviert» at this contact node', 'taxmod-stock'));
            }

            $relation = (string) $s->field('contact_retired');

            return ['answer' => $this->modelWrite(array_map(static fn (int $one): array => ['op' => 'set_values', 'record' => (string) $one, 'values' => [$relation => '0']], $contacts)), 'deleted' => 0, 'archived' => 0];
        }

        $uses     = $this->contactUses($contacts);
        $used     = array_values(array_filter($contacts, static fn (int $one): bool => isset($uses[$one])));
        // Earth 28.12.: archiving needs the field at the contact's own node; else nothing is written and the reason is named.
        $carrying = $this->contactNodesWithRetired();
        $cannot   = array_values(array_filter($used, static fn (int $one): bool => ! isset($carrying[(int) $known[$one]])));

        if ($cannot !== []) {
            throw StockError::recordInUse('#' . implode(', #', $cannot) . ': ' . __('in use; archiving needs the field «Archiviert» at this contact node', 'taxmod-stock'));
        }

        $relation = $used === [] ? '' : (string) $s->field('contact_retired');
        $ops      = [];

        foreach ($contacts as $one) {
            $ops[] = isset($uses[$one])
                ? ['op' => 'set_values', 'record' => (string) $one, 'values' => [$relation => '1']]
                : ['op' => 'remove_record', 'record' => (string) $one];
        }

        return ['answer' => $this->modelWrite($ops), 'deleted' => count($contacts) - count($used), 'archived' => count($used)];
    }

    /** D-1474: whether the modeller can keep choice lists (0.2.152). */
    public function canKeepChoiceLists(): bool
    {
        return $this->modelCanKeepChoiceLists();
    }

    /** D-1474: the node every choice list hangs below (D-1457). */
    public function choiceRoot(): int
    {
        return $this->modelConstantsRoot();
    }

    /**
     * D-1474: every list and value below the Konstanten, one read-tree.
     *
     * @return array<int, array{name: string, parent: int, class: string, hidden: bool}>
     */
    public function choiceTree(): array
    {
        $root = $this->choiceRoot();

        return $root > 0 ? $this->modelTree($root) : [];
    }

    /**
     * D-1474: how many values choose each of these nodes, one query.
     *
     * @param list<int> $nodes
     * @return array<int, int>
     */
    public function choiceUses(array $nodes): array
    {
        return $this->modelConstantUses($nodes);
    }

    /** D-1474: «+ Wert» — a new value in a list, by the name he typed; its id. */
    public function addChoice(int $list, string $name): int
    {
        $name = trim($name);
        $this->choiceInTree($list);

        if ($name === '') {
            throw StockError::choiceWithoutName();
        }

        return $this->modelCreateChild($list, $name);
    }

    /** D-1474: «Umbenennen»; the change number. */
    public function renameChoice(int $node, string $name): int
    {
        $name = trim($name);
        $this->choiceInTree($node);

        if ($name === '') {
            throw StockError::choiceWithoutName();
        }

        return $this->modelKeepChoiceList('rename', [$node, $name]);
    }

    /** D-1474, D-1458: «Zusammenführen» into a value of the same list; the modeller refuses with a reason. The change number. */
    public function mergeChoice(int $from, int $into): int
    {
        $tree = $this->choiceInTree($from);

        if ($from === $into || ! isset($tree[$into]) || $tree[$into]['parent'] !== $tree[$from]['parent']) {
            throw StockError::notAChoice($into);
        }

        return $this->modelKeepChoiceList('merge', [$from, $into]);
    }

    /** D-1474: «Löschen» — only a value nothing chooses; the change number. */
    public function trashChoice(int $node): int
    {
        $this->choiceInTree($node);

        return $this->modelKeepChoiceList('trash', [$node]);
    }

    /** D-1755: whether the modeller knows the switch «+ im Formular» of a choice list (0.2.383). */
    public function canSwitchExtendable(): bool
    {
        return method_exists(ModelDoor::shared(), 'extendableLists');
    }

    /**
     * D-1755: list id → whether «+» beside its select may add values (unset = yes).
     *
     * @param list<int> $lists
     * @return array<int, bool>
     */
    public function extendableLists(array $lists): array
    {
        return $this->canSwitchExtendable() && $lists !== [] ? $this->modelAsk(fn (): array => ModelDoor::shared()->extendableLists($lists)) : [];
    }

    /** D-1755: switch «+» for a list on or off; the change number. */
    public function setExtendable(int $list, bool $on): int
    {
        $this->choiceInTree($list);

        if (! $this->canSwitchExtendable()) {
            throw StockError::fromModel('The Taxonomy Modeller is too old for the switch «+» of a choice list (0.2.383).');
        }

        return (int) ($this->modelAsk(fn (): array => ['act' => ModelDoor::shared()->setExtendable($list, $on)])['act'] ?? 0);
    }

    /** D-1771: whether the modeller keeps the units for the page «Einheiten» — 0.2.401 is the module's MIN_MODELLER (D-1422). */
    public function canKeepUnits(): bool
    {
        return version_compare((string) \Taxmod\WordPress\Plugin::VERSION, \TaxmodStock\WordPress\Plugin::MIN_MODELLER, '>=');
    }

    /**
     * D-1771: the quantities with their units and the prefixes, as {@see ModelDoor::unitCatalogue()} reads them.
     *
     * @return array{root: int, prefixRoot: int, prefixes: array<int, array{name: string, symbol: string, factor: string}>,
     *               quantities: array<int, array{name: string, reference: int, units: array<int, array{name: string, symbol: string, factor: string, offset: string, prefix: bool}>}>}
     */
    public function unitCatalogue(): array
    {
        return $this->modelAsk(fn (): array => ModelDoor::shared()->unitCatalogue());
    }

    /** D-1771: «+ Größe»; the change number. */
    public function addQuantity(string $name): int
    {
        $name = $this->unitName($name);

        return $this->keepUnits([['op' => 'create_node', 'name' => $name, 'parent' => (string) $this->unitCatalogue()['root'], 'class' => 'Quantity']]);
    }

    /**
     * D-1771: «+ Einheit» in a quantity — name, symbol, factor and offset towards the reference unit, whether it takes a prefix. The
     * first unit of a quantity without one becomes its reference unit (factor 1). The change number.
     */
    public function addUnit(int $quantity, string $name, string $symbol, string $factor, string $offset, bool $prefix): int
    {
        $katalog = $this->unitCatalogue();
        $menge   = $katalog['quantities'][$quantity] ?? throw StockError::notAUnit($quantity);
        $name    = $this->unitName($name);
        $ops     = [['op' => 'create_node', 'ref' => 'u', 'name' => $name, 'parent' => (string) $quantity, 'class' => 'Unit']];

        if ($menge['reference'] === 0 && $menge['units'] === []) {
            $ops[] = ['op' => 'set_setting', 'node' => (string) $quantity, 'attribute' => 'bezugseinheit', 'value' => '@u'];
        } else {
            $ops = [...$ops, ...$this->conversionOps('@u', $factor, $offset)];
        }

        $ops = [...$ops, ...$this->symbolOps('@u', $symbol)];
        $ops[] = ['op' => 'set_setting', 'node' => '@u', 'attribute' => 'mit_praefix', 'value' => $prefix ? '1' : '0'];

        return $this->keepUnits($ops);
    }

    /** D-1771: «Bearbeiten» of a unit — name, symbol, factor/offset (not at the reference unit), prefix, its quantity. The change number. */
    public function editUnit(int $unit, string $name, string $symbol, string $factor, string $offset, bool $prefix, int $quantity): int
    {
        $katalog = $this->unitCatalogue();
        [$heute, $daten] = $this->unitIn($katalog, $unit);
        $name    = $this->unitName($name);
        $ops     = [];

        if ($quantity !== $heute) {
            if (! isset($katalog['quantities'][$quantity]) || $katalog['quantities'][$heute]['reference'] === $unit) {
                throw StockError::notAUnit($quantity);
            }

            $ops[] = ['op' => 'move_node', 'node' => $unit, 'parent' => $quantity];
        }

        if ($name !== $daten['name']) {
            $ops[] = ['op' => 'rename_node', 'node' => (string) $unit, 'name' => $name];
        }

        if (trim($symbol) !== $daten['symbol']) {
            $ops = [...$ops, ...$this->symbolOps((string) $unit, $symbol)];
        }

        if ($katalog['quantities'][$heute]['reference'] !== $unit) {
            $ops = [...$ops, ...$this->conversionOps((string) $unit, $factor, $offset)];
        }

        if ($prefix !== $daten['prefix']) {
            $ops[] = ['op' => 'set_setting', 'node' => (string) $unit, 'attribute' => 'mit_praefix', 'value' => $prefix ? '1' : '0'];
        }

        return $ops === [] ? throw StockError::nothingToBook() : $this->keepUnits($ops);
    }

    /**
     * D-1771: «Als Bezugseinheit» — the quantity's reference becomes this unit, and every other unit's factor and offset are counted
     * over to it in the same act, so no value changes what it means: new factor = factor ÷ f, new offset = (offset − o) ÷ f, where
     * f, o are this unit's own; the old reference unit gets 1 ÷ f and −o ÷ f. The change number.
     */
    public function makeReferenceUnit(int $unit): int
    {
        $katalog = $this->unitCatalogue();
        [$menge, $daten] = $this->unitIn($katalog, $unit);
        $alt     = $katalog['quantities'][$menge]['reference'];

        if ($alt === $unit) {
            throw StockError::nothingToBook();
        }

        $f = (float) ($daten['factor'] === '' ? 0 : $daten['factor']);
        $o = (float) ($daten['offset'] === '' ? 0 : $daten['offset']);

        if ($alt !== 0 && $f == 0.0) {
            throw StockError::unitBadNumber($daten['factor']);
        }

        $ops = [['op' => 'set_setting', 'node' => (string) $menge, 'attribute' => 'bezugseinheit', 'value' => (string) $unit]];

        foreach ($katalog['quantities'][$menge]['units'] as $id => $andere) {
            if ($id === $unit || $alt === 0) {
                continue;
            }

            [$af, $ao] = $id === $alt ? [1.0, 0.0] : [(float) ($andere['factor'] === '' ? 0 : $andere['factor']), (float) ($andere['offset'] === '' ? 0 : $andere['offset'])];

            if ($id !== $alt && $af == 0.0) {
                continue;
            }

            $ops = [...$ops, ...$this->conversionOps((string) $id, DecimalText::stored($af / $f, 12), \Taxmod\Core\Renderer\DecimalText::stored(($ao - $o) / $f, 12))];
        }

        return $this->keepUnits($ops);
    }

    /** D-1771: «+ Präfix» or «Bearbeiten» of a prefix — name, symbol, factor. The change number. */
    public function keepPrefix(int $prefix, string $name, string $symbol, string $factor): int
    {
        $katalog = $this->unitCatalogue();
        $name    = $this->unitName($name);

        if ($prefix === 0) {
            return $this->keepUnits([
                ['op' => 'create_node', 'ref' => 'p', 'name' => $name, 'parent' => (string) $katalog['prefixRoot'], 'class' => 'Constant'],
                ...$this->conversionOps('@p', $factor, ''),
                ...$this->symbolOps('@p', $symbol),
            ]);
        }

        $daten = $katalog['prefixes'][$prefix] ?? throw StockError::notAUnit($prefix);
        $ops   = $name === $daten['name'] ? [] : [['op' => 'rename_node', 'node' => (string) $prefix, 'name' => $name]];
        $ops   = [...$ops, ...$this->conversionOps((string) $prefix, $factor, ''), ...(trim($symbol) === $daten['symbol'] ? [] : $this->symbolOps((string) $prefix, $symbol))];

        return $this->keepUnits($ops);
    }

    /** D-1771: take a change of the page «Einheiten» back by its number. */
    public function undoUnits(int $act): int
    {
        return $this->modelAsk(fn (): array => ['act' => ModelDoor::shared()->undoModel($act)])['act'] ?? 0;
    }

    /** @param list<array<string, mixed>> $ops */
    private function keepUnits(array $ops): int
    {
        if (! $this->canKeepUnits()) {
            throw StockError::fromModel('The Taxonomy Modeller is too old for the page «Einheiten» (0.2.401).');
        }

        return (int) ($this->modelAsk(fn (): array => ['act' => ModelDoor::shared()->keepUnits($ops)])['act'] ?? 0);
    }

    private function unitName(string $name): string
    {
        $name = trim($name);

        return $name === '' ? throw StockError::unitWithoutName() : $name;
    }

    /**
     * @param array{quantities: array<int, array{reference: int, units: array<int, array{name: string, symbol: string, factor: string, offset: string, prefix: bool}>}>} $katalog
     * @return array{0: int, 1: array{name: string, symbol: string, factor: string, offset: string, prefix: bool}} its quantity and its data
     */
    private function unitIn(array $katalog, int $unit): array
    {
        foreach ($katalog['quantities'] as $menge => $daten) {
            if (isset($daten['units'][$unit])) {
                return [(int) $menge, $daten['units'][$unit]];
            }
        }

        throw StockError::notAUnit($unit);
    }

    /** @return list<array<string, string>> factor (never 0) and offset as he typed them, D-1501 */
    private function conversionOps(string $node, string $factor, string $offset): array
    {
        $f = \Taxmod\Core\Renderer\DecimalText::typed($factor);
        $o = trim($offset) === '' ? '0' : \Taxmod\Core\Renderer\DecimalText::typed($offset);

        if ($f === null || (float) $f == 0.0) {
            throw StockError::unitBadNumber($factor);
        }

        if ($o === null) {
            throw StockError::unitBadNumber($offset);
        }

        return [
            ['op' => 'set_setting', 'node' => $node, 'attribute' => 'umrechnung', 'value' => 'conversion'],
            ['op' => 'set_setting', 'node' => $node, 'attribute' => 'factor', 'value' => $f],
            ['op' => 'set_setting', 'node' => $node, 'attribute' => 'offset', 'value' => $o],
        ];
    }

    /** @return list<array<string, string>> */
    private function symbolOps(string $node, string $symbol): array
    {
        $symbol = trim($symbol);

        return $symbol === '' ? [] : [['op' => 'set_label', 'node' => $node, 'role' => 'symbol', 'text' => $symbol]];
    }

    /** D-1474: take one of the changes above back by its number. */
    public function undoChoice(int $act): int
    {
        return $this->modelKeepChoiceList('undo', [$act]);
    }

    /**
     * @return array<int, array{name: string, parent: int, class: string, hidden: bool}> the tree, when `$node` lies below the root
     */
    private function choiceInTree(int $node): array
    {
        $tree = $this->choiceTree();

        if ($node === 0 || ! isset($tree[$node]) || $node === $this->choiceRoot()) {
            throw StockError::notAChoice($node);
        }

        return $tree;
    }

    /**
     * D-1019: the units and the prefixes a base unit is made of, each one read-tree; hidden ones left out.
     *
     * @return array{units: array<int, string>, prefixes: array<int, string>}
     */
    public function baseUnits(): array
    {
        $s   = $this->structure();
        $out = ['units' => [], 'prefixes' => []];

        foreach (['units' => 'base_units', 'prefixes' => 'prefixes'] as $kind => $key) {
            if (! $s->hasNode($key)) {
                continue;
            }

            foreach ($this->modelTree($s->node($key)) as $id => $row) {
                if (! $row['hidden'] && in_array($row['class'], ['Unit', 'Constant'], true)) {
                    $out[$kind][$id] = $row['name'];
                }
            }
        }

        return $out;
    }

    /**
     * D-1018: the sources on a Lager record, as its form shows them.
     *
     * @return list<SourceRow>
     */
    /**
     * D-1381: a set material's wanted content, material → quantity; empty where the model has no «Set-Inhalt» yet.
     *
     * @return array<int, float>
     */
    public function setContentOf(int $thing): array
    {
        $s      = $this->structure();
        $record = $this->lagerRecordOf($thing);

        if ($record === null || ! $s->hasNode('set_content') || ! $s->hasField('lager_set_content') || ! $s->hasField('set_content_thing')) {
            return [];
        }

        $parts = $this->table('set_content');
        $out   = [];

        foreach ($this->table('lager')->all($record, $s->field('lager_set_content')) as $part) {
            $material = (int) ($parts->first((int) $part, $s->field('set_content_thing')) ?? 0);

            if ($material > 0) {
                $amount          = $s->hasField('set_content_quantity') ? $parts->first((int) $part, $s->field('set_content_quantity')) : null;
                $out[$material]  = ($out[$material] ?? 0.0) + (is_numeric($amount) ? (float) $amount : 0.0);
            }
        }

        return $out;
    }

    /** Stage 1.4: the manufacturing module answers a kit material's content from its revision. */
    public const KIT_FILTER = 'taxmod_stock_kit';

    /**
     * Stage 1.4, Frage 5 (Stefan 23.12. «ja denke schon … beim drehgeber haben wir den drehgeber und den knopf im set das ist
     * wichtig»): every kit looks alike — a bought set or kit with its «Set-Inhalt», a kit packed in the manufacturing with the
     * content of its revision (L4). Null for a material that is none of them.
     *
     * @return array{source: 'set'|'revision', revision: int, content: array<int, float>}|null
     */
    public function kitOf(int $thing): ?array
    {
        $set = $this->setContentOf($thing);

        if ($set !== []) {
            return ['source' => 'set', 'revision' => 0, 'content' => $set];
        }

        $answer = apply_filters(self::KIT_FILTER, null, $thing);

        if (! is_array($answer) || ! is_array($answer['content'] ?? null)) {
            return null;
        }

        $content = [];

        foreach ($answer['content'] as $part => $quantity) {
            if ((int) $part > 0 && is_numeric($quantity)) {
                $content[(int) $part] = (float) $quantity;
            }
        }

        return ['source' => 'revision', 'revision' => (int) ($answer['revision'] ?? 0), 'content' => $content];
    }

    /** D-1381: the set lot a lot came from, 0 for none — read from the lot's own row, so a material's scoped view has it. */
    public function setHeadOf(int $lot): int
    {
        $s    = $this->structure();
        $head = $s->hasField('lot_from_set') ? (int) ($this->table('lot')->first($lot, $s->field('lot_from_set')) ?? 0) : 0;

        return \TaxmodStock\Core\SetContent::allowed($lot, $head, []) ? $head : 0;
    }

    /** D-1381: the material of any lot, also one outside a scoped view. */
    public function thingOfLot(int $lot): int
    {
        $s = $this->structure();

        if ($this->table('lot')->has($lot)) {
            return (int) ($this->table('lot')->first($lot, $s->field('lot_thing')) ?? 0);
        }

        return (int) ((($this->modelRecords([$lot]) ?? new Table([]))->first($lot, $s->field('lot_thing'))) ?? 0);
    }

    /**
     * D-1381: what these lots hold as set lots — the lots naming them as «aus Set», with material, rest and places. The
     * sub-lots are other materials' lots, so they are found by reference and counted from their own material's ledger,
     * never from this (possibly scoped) one (CD-7: one read per material).
     *
     * @param list<int> $heads
     * @return array<int, list<array{lot: int, thing: int, quantity: float, places: array<int, float>}>>
     */
    public function setHoldings(array $heads): array
    {
        $s = $this->structure();

        if ($heads === [] || ! $s->hasField('lot_from_set')) {
            return [];
        }

        $subs = $this->modelReferrers($heads, $s->field('lot_from_set')) ?? [];

        if ($subs === []) {
            return [];
        }

        $rows    = $this->modelRecords($subs) ?? new Table([]);
        $ledgers = [];
        $out     = [];

        foreach ($subs as $sub) {
            $head  = (int) ($rows->first($sub, $s->field('lot_from_set')) ?? 0);
            $thing = (int) ($rows->first($sub, $s->field('lot_thing')) ?? 0);

            if ($thing <= 0 || ! in_array($head, $heads, true) || ! \TaxmodStock\Core\SetContent::allowed($sub, $head, [])) {
                continue;
            }

            $ledgers[$thing] ??= (new self())->scopedTo($thing)->ledger();
            $out[$head][]      = ['lot' => $sub, 'thing' => $thing, 'quantity' => $ledgers[$thing]->restOf($sub), 'places' => $ledgers[$thing]->placesOf($sub)];
        }

        return $out;
    }

    public function sourcesOf(?int $lagerRecord): array
    {
        $s = $this->structure();

        if ($lagerRecord === null || ! $s->hasNode('source') || ! $s->hasField('lager_sources')) {
            return [];
        }

        return $this->sourceRows($this->table('lager'), $lagerRecord, $this->table('source'));
    }

    /**
     * D-1692 (Stefan 09.12. «2 zeilen brauche fast 3 sekunden»): the sources of a few things — the Lager records that name
     * them and their sources, one read each — without things(), which reads every Lager record and the whole book.
     *
     * @param list<int> $things
     * @return array<int, list<SourceRow>> thing → its sources, from its oldest Lager record as Things::lagerOf() picks it
     */
    public function sourcesOfThings(array $things): array
    {
        $s      = $this->structure();
        $things = array_values(array_unique(array_filter(array_map('intval', $things))));

        if ($things === [] || ! $s->hasNode('source') || ! $s->hasField('lager_sources')) {
            return [];
        }

        $named = $this->referringTo($things, 'lager_thing', 'lager');
        $lager = $named === null ? $this->table('lager') : $this->recordsOf('lager', $named);
        $ids   = $lager->ids();
        $wants = array_fill_keys($things, true);
        $of    = [];
        sort($ids);

        foreach ($ids as $record) {
            $thing = (int) $lager->first($record, $s->field('lager_thing'));

            if (isset($wants[$thing])) {
                $of[$thing] ??= $record;
            }
        }

        $parts = $this->recordsOf('source', array_values(array_unique(array_map('intval', array_merge([], ...array_map(
            static fn (int $record): array => $lager->all($record, $s->field('lager_sources')),
            array_values($of)
        ))))));
        $out   = [];

        foreach ($of as $thing => $record) {
            $out[$thing] = $this->sourceRows($lager, $record, $parts);
        }

        return $out;
    }

    /** @return list<SourceRow> */
    private function sourceRows(Table $lager, int $lagerRecord, Table $parts): array
    {
        $s   = $this->structure();
        $out = [];

        foreach ($lager->all($lagerRecord, $s->field('lager_sources')) as $part) {
            $firm  = $parts->first((int) $part, $s->field('source_firm'));
            $out[] = new SourceRow(
                (int) $part,
                $firm === null ? null : (int) $firm,
                (string) ($parts->first((int) $part, $s->field('source_number')) ?? ''),
                $s->hasField('source_content') ? (string) ($parts->first((int) $part, $s->field('source_content')) ?? '') : ''
            );
        }

        return $out;
    }

    /**
     * C1 (D-1320): the «Bezugsquellen» of a thing in its «Einkauf» view — each line the modeller's own controls for firm,
     * number and pack content (D-1250), posted as `quelle[<i>][<relation>]`; then `$blank` empty lines to add one. Derived
     * columns (link, price) are the page's.
     *
     * @return list<array{part: ?int, controls: array<int, string>, row: SourceRow}>
     */
    public function sourceLines(int $thing, string $formId, int $blank = 1): array
    {
        $s = $this->structure();

        if (! $s->hasNode('source') || ! $s->hasField('lager_sources')) {
            return [];
        }

        $fields = array_values(array_filter([$s->field('source_firm'), $s->field('source_number'), $s->hasField('source_content') ? $s->field('source_content') : 0]));
        $rows   = [...$this->sourcesOf($this->lagerRecordOf($thing)), ...array_fill(0, max(0, $blank), new SourceRow(null, null, ''))];
        $out    = [];

        foreach ($rows as $i => $row) {
            $out[] = ['part' => $row->part, 'controls' => $this->modelControls($s->node('source'), $fields, 'quelle[' . $i . ']', $formId, (int) $row->part), 'row' => $row];
        }

        return $out;
    }

    /**
     * C1: saves only the «Bezugsquellen» lines — what was typed into the modeller's controls, read back through it (D-1250);
     * a line marked «entfernen» or left empty without a part goes; the other fields of the Lager record stay as they are.
     *
     * @param array<int|string, mixed> $posted `quelle` as posted: index → relation → characters, plus `part` and `remove`
     * @return array<string, mixed>
     */
    public function saveSources(int $thing, array $posted): array
    {
        $this->checkThings([$thing]);
        $s = $this->structure();

        if (! $s->hasNode('source') || ! $s->hasField('lager_sources')) {
            throw StockError::notConfigured('fields.lager_sources');
        }

        $known   = array_map(static fn (SourceRow $row): int => (int) $row->part, $this->sourcesOf($this->lagerRecordOf($thing)));
        $parts   = [];
        $removed = [];

        foreach ($posted as $i => $line) {
            if (! is_array($line)) {
                continue;
            }

            $part   = absint($line['part'] ?? 0);
            $part   = in_array($part, $known, true) ? $part : 0;
            $values = $this->modelTyped($s->node('source'), array_diff_key($line, ['part' => 1, 'remove' => 1]));

            if (! empty($line['remove']) || $values === []) {
                if ($part > 0 && ! empty($line['remove'])) {
                    $removed[] = $part;
                }

                continue;
            }

            $parts[$part > 0 ? (string) $part : 'new' . (int) $i] = array_map('strval', $values);
        }

        return $this->modelWrite((new LagerChanges($s))->sourceLines($thing, $this->lagerRecordOf($thing), $parts, $removed));
    }

    /** @return array<string, mixed> the modeller's answer */
    public function saveLager(int $thing, LagerInput $input, string $stamp = ''): array
    {
        $this->checkThings([$thing]);

        if ($input->location !== null && ! $this->table('location')->has($input->location)) {
            throw StockError::notALocation($input->location);
        }

        $firms = array_replace([], ...array_values($this->firms()));

        foreach ($input->sources ?? [] as $row) {
            if ($row->firm !== null && ! isset($firms[$row->firm])) {
                throw StockError::notAFirm($row->firm);
            }

            if ($row->content !== '' && (! is_numeric($row->content) || (float) $row->content <= 0)) {
                throw StockError::notAPackContent($row->content);
            }
        }

        $units = $this->baseUnits();

        if (($input->unit !== null && ! isset($units['units'][$input->unit])) || ($input->prefix !== null && ! isset($units['prefixes'][$input->prefix]))) {
            throw StockError::notAUnit((int) ($input->unit ?? $input->prefix));
        }

        $changes = (new LagerChanges($this->structure()))->save($thing, $this->lagerRecordOf($thing), $input);

        // A22 (D-1148): a record somebody saved since the form read it refuses the save — ConcurrentChange, nothing written.
        if ($stamp !== '' && method_exists(ModelDoor::class, 'writeExpecting')) {
            return $this->modelAsk(fn (): array => ModelDoor::shared()->writeExpecting($changes, $stamp));
        }

        return $this->modelWrite($changes);
    }

    /**
     * The versions of these records for a form (D-1148, A22); empty under a modeller that cannot check them yet.
     *
     * @param list<int> $records
     */
    public function stampOf(array $records): string
    {
        return method_exists(ModelDoor::class, 'stamp') ? ModelDoor::stamp($records) : '';
    }

    /**
     * D-1039: a consumption takes from the place it names, else from where the lot lies — the place it came in first.
     * D-1088: reserved goods only for exactly their purpose — inside a reserved area its Bezug, for a lot a reservation
     * names that reservation's subject; any other purpose stays refused (D-1082).
     *
     * D-1398: for a material counted in pins, `$pieces` pieces of `$piecePins` pins are cut, each whole from one strip of
     * the lot at that place; the strips opened leave, what they leave comes back as lots of the same material. A plan that
     * cannot serve every piece books nothing.
     *
     * @return array<string, mixed>
     */
    public function bookConsumption(int $thing, ?int $lot, string $quantity, Purpose $purpose, string $today, string $title, ?int $place = null, string $reason = '', int $art = 0, int $pieces = 0, int $piecePins = 0): array
    {
        // D-1297: where «Verbrauch» has kinds below it, one of its leaves is required.
        $leaves = $this->consumptionLeaves();
        if ($leaves !== [] && ! in_array($art, $leaves, true)) {
            throw StockError::noConsumptionKind();
        }
        $purpose = $this->saleAware($purpose);
        $ledger = $this->ledger();
        // D-1299: a picked lot names its material.
        $thing  = $thing <= 0 && $lot !== null ? (int) ($ledger->thingOf($lot) ?? 0) : $thing;
        $lot  ??= $ledger->proposedLot($thing);
        $this->guardUnblocked([$lot]);

        if ($ledger->thingOf($lot) !== $thing) {
            throw StockError::noLot($thing);
        }

        // D-1567: a Bestandsposten is a Bezug too.
        if ($purpose->subject > 0 && $ledger->thingOf($purpose->subject) === null
            && ! in_array($purpose->subject, array_merge(...array_map('array_keys', array_values($this->purposes()))), true)) {
            throw StockError::noSubject();
        }

        // A place where this lot does not lie (another lot picked in the form) falls back to where it does.
        $reserved = $this->reservedPlaces();
        $place    = $place !== null && $ledger->restAt($lot, $place) > 0.0 ? $place : null;
        $place  ??= $this->takenFrom($lot, $ledger, $reserved, $purpose);
        $reserved->checkConsumption($place ?? $ledger->homeOf($lot), $purpose);
        $rests = [];

        if ($pieces > 0) {
            [$quantity, $rests] = $this->pinPieces($thing, $lot, $place ?? $ledger->homeOf($lot), $pieces, $piecePins, $ledger);
        }

        // Earth r85 (1.9.21): 999 booked out where 10 lay left −989 — every way in (dialog, page, abilities, Ersatzversand) comes
        // through here, so here it is refused: at most what lies at the place — without one, at the lot's home, as booked below.
        if ($pieces <= 0) {
            $rest = $ledger->restAt($lot, $place ?? $ledger->homeOf($lot));

            if ((float) Quantity::positive($quantity) > $rest + 1e-9) {
                throw StockError::consumptionTooLarge($lot, DecimalText::stored($rest));
            }
        }

        $this->reservations()->checkConsumption($lot, $quantity, $place ?? $ledger->homeOf($lot), $purpose, $ledger, $reserved);

        return $this->modelWrite(($this->bookings($today))->consumption($lot, $quantity, $purpose, $title, $place, $reason, $leaves === [] ? 0 : $art, $rests));
    }

    /**
     * Stefan 2026-12-02 «Massenfunktion … ausbuchen»: the ticked lots of a material's Bestand, each whole from the place it
     * lies at, in one Vorgang «Verbrauch» — the same checks as {@see bookConsumption()} per lot, all or nothing, one write.
     *
     * @param list<array{0: int, 1: int}> $lotsAt lot and the place it lies at
     * @return array<string, mixed>
     */
    public function bookOutLots(array $lotsAt, Purpose $purpose, string $today, string $title, string $reason = '', int $art = 0): array
    {
        $leaves = $this->consumptionLeaves();
        if ($leaves !== [] && ! in_array($art, $leaves, true)) {
            throw StockError::noConsumptionKind();
        }

        if ($purpose->subject > 0 && ! in_array($purpose->subject, array_merge(...array_map('array_keys', array_values($this->purposes()))), true)) {
            throw StockError::noSubject();
        }

        $this->guardUnblocked(array_column($lotsAt, 0));
        $purpose = $this->saleAware($purpose);
        $ledger       = $this->ledger();
        $reserved     = $this->reservedPlaces();
        $reservations = $this->reservations();
        $rows         = [];

        foreach ($lotsAt as [$lot, $place]) {
            if ($ledger->thingOf($lot) === null) {
                throw StockError::noLot($lot);
            }

            $rest = $ledger->restAt($lot, $place);

            if ($rest <= 0.0) {
                continue;
            }

            $quantity = DecimalText::stored($rest);
            $reserved->checkConsumption($place, $purpose);
            $reservations->checkConsumption($lot, $quantity, $place, $purpose, $ledger, $reserved);
            $rows[] = ['lot' => $lot, 'place' => $place, 'quantity' => $quantity];
        }

        return $this->modelWrite(($this->bookings($today))->consumptionOfLots($rows, $purpose, $title, $reason, $leaves === [] ? 0 : $art));
    }

    /**
     * Stefan 2026-12-02 «vielleicht reservieren»: the ticked lots of a material's Bestand, each with what lies at its place,
     * for one Bezug — one reservation (D-1083), its «Stornieren» gives them free again.
     *
     * @param list<array{0: int, 1: int}> $lotsAt lot and the place it lies at
     * @return array<string, mixed>
     */
    public function reserveLots(int $subject, string $deadline, array $lotsAt, string $today, string $title): array
    {
        $ledger = $this->ledger();
        $named  = $this->reservations()->boundLots();
        $rows   = [];

        foreach ($lotsAt as [$lot, $place]) {
            $thing = $ledger->thingOf($lot) ?? throw StockError::noLot($lot);
            // What another reservation already holds of the lot stays out, so a lot reserved in part can be ticked too.
            $rest  = min($ledger->restAt($lot, $place), $ledger->restOf($lot) - ($named[$lot] ?? 0.0));

            if ($rest > 0.0) {
                $rows[] = new ReservationRow($thing, DecimalText::stored($rest), $lot);
            }
        }

        if ($rows === []) {
            throw StockError::nothingToBook();
        }

        return $this->reserveRows($subject, $deadline, $rows, $today, $title);
    }

    /**
     * D-1398: the value per piece of these lots, read in two reads (the lots, then their money parts); a lot without a
     * value is left out.
     *
     * @param list<int> $lots
     * @return array<int, array{amount: float, unit: string|null}>
     */
    private function valuesPerPiece(array $lots): array
    {
        $s = $this->structure();

        if ($lots === [] || ! $s->hasField('lot_value')) {
            return [];
        }

        $table = $this->table('lot');
        $parts = [];

        foreach (array_unique($lots) as $lot) {
            $part = (int) $table->first($lot, $s->field('lot_value'));

            if ($part > 0) {
                $parts[$lot] = $part;
            }
        }

        $money = $parts === [] ? null : $this->modelRecords(array_values(array_unique($parts)));
        $out   = [];

        foreach ($parts as $lot => $part) {
            $amount = $money?->first($part, $s->field('money_amount'));

            if (is_numeric($amount)) {
                $unit      = $money->first($part, $s->field('money_unit'));
                $out[$lot] = ['amount' => (float) $amount, 'unit' => $unit === null || $unit === '' ? null : (string) $unit];
            }
        }

        return $out;
    }

    /** D-1398: a value per piece times a factor, as Bookings takes it; none stays none. @param array{amount: float, unit: string|null}|null $each @return array{amount: string, unit: string|null}|null */
    private static function scaled(?array $each, float $factor): ?array
    {
        return $each === null ? null : ['amount' => DecimalText::stored($each['amount'] * $factor), 'unit' => $each['unit']];
    }

    /**
     * D-1398: the pins a goods-out of whole pieces takes from a lot at one place — whole strips opened — and the rests
     * they leave, shortest strip first (the lot's own rest before its whole strips).
     *
     * @return array{0: string, 1: list<array{thing: int, quantity: int, name: string}>}
     */
    private function pinPieces(int $thing, int $lot, int $place, int $pieces, int $piecePins, Ledger $ledger): array
    {
        $pack = $this->packsOf([$thing])[$thing] ?? throw StockError::cutNotPossible($piecePins, 0);
        $full = $pack->content;
        $rows = ($this->stripFacts([$thing], $this->modelNodesOf([$thing]))['rows'][$thing] ?? 1);

        if ($piecePins < 1 || $piecePins > $full || $piecePins % $rows !== 0 || $full % $rows !== 0) {
            throw StockError::cutNotPossible($piecePins, $full);
        }

        $pins   = $ledger->restAt($lot, $place) ?: $ledger->restOf($lot);
        $whole  = (int) floor($pins / $full + 1e-9);
        $strips = array_fill(0, $whole, intdiv($full, $rows));
        $left   = (int) round($pins - $whole * $full);

        if ($left >= $rows) {
            $strips['r'] = intdiv($left, $rows);
        }

        $plan = StripCut::plan($pieces, intdiv($piecePins, $rows), $strips, $pack->lossPerCut, self::minRestColumns($rows));

        if ($plan->missing > 0) {
            throw StockError::cutTooShort($lot, $pieces);
        }

        $label = $this->recordLabels([$thing])[$thing] ?? '#' . $thing;
        $each  = $this->valuesPerPiece([$lot])[$lot] ?? null;
        $taken = 0;
        $rests = [];

        foreach ($plan->uses as $use) {
            $taken += $use['columns'] * $rows;

            if ($use['rest'] > 0) {
                $rests[] = ['thing' => $thing, 'quantity' => $use['rest'] * $rows, 'name' => sprintf('%s · Rest %d polig', $label, $use['rest'] * $rows), 'value' => self::scaled($each, 1.0)];
            }
        }

        return [(string) $taken, $rests];
    }

    /**
     * D-1146, for the manufacturing module (D-1142): what a build order takes from its box (more than 0) or gives back
     * (less than 0), in one Vorgang «Verbrauch» whose Bezug is the order. The box's own reservation (D-1082) is not checked:
     * a box reserved for production is there to be built from.
     *
     * @param array<int, float> $lines thing → pieces
     * @return int the Vorgang
     */
    public function bookBuild(int $reference, int $place, array $lines, string $today, string $title, int $position = 0): int
    {
        $rows = $this->buildPlan($reference, $place, $lines);
        $s    = $this->structureWithKinds();

        if ($position > 0 && ! $s->hasField('line_position')) {
            throw StockError::notConfigured('fields.line_position');
        }

        // D-1330: a build is booked as «Projekt» below «Verbrauch» once the structure names it.
        return $this->dealOf($this->modelWrite((new Bookings($s, $today, $this->quantityParts()))->build($rows, $reference, $title, $s->hasValue('kind_build') ? $s->value('kind_build') : 0, '', $position)));
    }

    /**
     * D-1146: the lots a build takes from its box or gives back, exactly as {@see bookBuild()} books them — D-1425 prices
     * the same plan before the booking.
     *
     * @param array<int, float> $lines thing → pieces
     * @return list<array{lot: int, place: int, quantity: float}> signed: negative is taken
     */
    public function buildPlan(int $reference, int $place, array $lines): array
    {
        if ($reference <= 0) {
            throw StockError::noSubject();
        }

        // Stage 1.4 «Bauen ohne Projektgebinde» (Variante A, Stefan 20.12.): place 0 = no box — the order takes only from its own
        // reservation where the reserved goods lie, and what comes back goes to the lot's home.
        if ($place !== 0 && ! $this->table('location')->has($place)) {
            throw StockError::notALocation($place);
        }

        // D-1721 (e2e Earth 06.12.): a sales box is no box to build from.
        if ($place !== 0 && $this->reservedPlaces()->isForSale($place)) {
            throw StockError::reservedForSale($place);
        }

        $this->checkThings(array_keys(array_filter($lines, static fn (float $q): bool => $q > 0.0)));
        $reserved = [];

        // D-1301, D-1088: what the box lacks comes from the order's own reservation; the consumption naming it lowers it.
        foreach ($this->reservationsOf([$reference])[$reference] as $position) {
            $reserved[$position['thing']][] = ['lot' => $position['lot'], 'quantity' => $position['quantity']];
        }

        // D-1582: what the box's other orders were given stays for them.
        $list   = $this->reservations();
        $own    = $list->boundLotsOf($reference);
        $others = [];

        // e2e 11.12. (after E2): a reservation names no place, and a lot's free part may now be picked into the box while the
        // reserved pieces stay where they lie — so only what the lot's places outside the box cannot hold is kept in the box.
        $box    = $place === 0 ? [] : $this->locationTree()->withAllBelow($place);
        $inside = array_flip($box);

        foreach ($list->boundLots() as $lot => $quantity) {
            $outside      = array_sum(array_diff_key($this->ledger()->placesOf((int) $lot), $inside));
            $others[$lot] = max(0.0, $quantity - ($own[$lot] ?? 0.0) - max(0.0, $outside));
        }

        // E4 (e2e 11.12.): places of another reserved area (a project's box beside this one) are the last a reserved lot is taken from.
        $areas  = $this->reservedPlaces();
        $own    = $place === 0 ? null : $areas->reservingPlaceOf($place);
        $fenced = [];

        foreach ($reserved as $positions) {
            foreach ($positions as $position) {
                foreach ($position['lot'] === null ? [] : array_keys($this->ledger()->placesOf((int) $position['lot'])) as $at) {
                    $area = $areas->reservingPlaceOf((int) $at);

                    if ($area !== null && $area !== $own) {
                        $fenced[(int) $at] = true;
                    }
                }
            }
        }

        return BuildPlan::rows($this->ledger(), $place, $box, $lines, $this->takenFor($reference), $reserved, $others, $fenced);
    }

    /**
     * D-1425, INF-132: thing → pieces the Vorgänge «Defekt/Ausschuss» naming `$reference` took — shown, not priced.
     *
     * @return array<int, float>
     */
    public function scrappedFor(int $reference): array
    {
        $s = $this->structure();

        if (! $s->hasField('transaction_reference') || ! $s->hasValue('kind_scrap')) {
            return [];
        }

        $deals  = $this->table('transaction');
        $lines  = $this->table('line');
        $ledger = $this->ledger();
        $out    = [];

        foreach ($deals->ids() as $deal) {
            if ((int) $deals->first($deal, $s->field('transaction_reference')) !== $reference || (int) $deals->first($deal, $s->field('transaction_kind')) !== $s->value('kind_scrap')) {
                continue;
            }

            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $thing = $ledger->thingOf((int) $lines->first((int) $line, $s->field('line_lot')));

                if ($thing !== null) {
                    $out[$thing] = ($out[$thing] ?? 0.0) - (float) ($lines->first((int) $line, $s->field('line_quantity')) ?? 0);
                }
            }
        }

        return array_filter($out, static fn (float $q): bool => $q > 0.0);
    }

    /**
     * D-1038: the inbox reported «versendet» or «zugestellt» for an order; the status moves forward, never back, and the
     * same message twice writes nothing.
     *
     * @return array<mixed> the model's answer, empty when nothing changed
     */
    /** @param list<array<string, mixed>> $more changes written with the status, in the same act (an old order arriving now) */
    public function orderEvent(int $order, string $event, array $more = []): array
    {
        $s = $this->structure();

        if (! $s->hasField('order_status')) {
            return [];
        }

        $orders  = $this->table('order');
        $current = $orders->has($order) ? (int) $orders->first($order, $s->field('order_status')) : null;

        if ($current === null) {
            return [];
        }

        $status  = (new OrderStatusEvent($s))->changes($order, $current, $event);
        $changes = [
            ...$status,
            // Only with the status it moves on: a report repeated for an order already delivered changes nothing.
            ...($status === [] ? [] : $more),
            // D-1317: the order's purchases give their pictures to materials that have none.
            ...$this->purchasePictureChanges(array_values(array_map('intval', $orders->all($order, $s->field('order_lines'))))),
        ];

        return $changes === [] ? [] : $this->modelWrite($changes);
    }

    /**
     * D-1143: the finished things of a build order go into stock at $place — thing → pieces, less than 0 takes them back
     * from what this order brought in. Answers the Vorgang's id. D-1425: `$unitCost` (euro per piece) is each new lot's value, `$calculation` is kept at the Vorgang.
     *
     * @param array<int, float> $lines
     */
    public function bookOutput(int $reference, int $place, array $lines, string $today, string $title, bool $tested = false, string $stage = '', ?float $unitCost = null, ?Calculation $calculation = null): int
    {
        $s       = $this->structure();
        $stageId = 0;

        if ($stage !== '') {
            if (! in_array($stage, Structure::STAGES, true) || ! $s->hasValue($stage) || ! $s->hasField('lot_stage')) {
                throw StockError::notConfigured('values.' . $stage);
            }

            $stageId = $s->value($stage);
        }

        if ($reference <= 0) {
            throw StockError::noSubject();
        }

        if (! $this->table('location')->has($place)) {
            throw StockError::notALocation($place);
        }

        $lines = array_filter($lines, static fn (float $q): bool => abs($q) > 1e-9);

        if ($lines === []) {
            throw StockError::nothingToBook();
        }

        $this->checkThings(array_keys($lines));
        $plan   = OutputPlan::rows($lines, $this->producedFor($reference));
        // D-1701 «Buchungen nur per Storno»: a lot taken back whole is the Storno of the receipt line that brought it in.
        $plan['back'] = $this->asStorno($plan['back'], $this->outputLinesFor($reference));
        $labels = $this->recordLabels(array_column($plan['new'], 'thing'));
        $new    = array_map(static fn (array $r): array => $r + ['name' => $labels[$r['thing']] ?? $title], $plan['new']);

        // D-1342: untested, each piece is a lot of its own — each gets its own test and is freed on its own.
        if (! $tested) {
            $new = array_merge(...array_map(static fn (array $r): array => (float) $r['quantity'] > 1.0 && floor((float) $r['quantity']) === (float) $r['quantity']
                ? array_fill(0, (int) $r['quantity'], ['quantity' => 1.0] + $r) : [$r], $new));
        }

        $deal = $this->dealOf($this->modelWrite(($this->bookings($today))->output($new, $plan['back'], $place, $reference, $title, $tested, $stageId, $unitCost === null ? null : rtrim(rtrim(number_format($unitCost, 4, '.', ''), '0'), '.'), $calculation)));
        $this->bookedIn(array_column($plan['new'], 'thing'));

        return $deal;
    }

    /**
     * Stefan 20.12.2026 «wenn ich neuen Bestand einbuche aus Fertigung oder Wareneingang und da ist ein Verkauf zu da, dass dann
     * ein Dialog abfragt»: tells the modules which materials just came into stock, so one with a recorded sale can ask.
     *
     * @param list<int|null> $things
     */
    private function bookedIn(array $things): void
    {
        $things = array_values(array_unique(array_filter(array_map('intval', array_filter($things, static fn ($t): bool => $t !== null)))));

        if ($things !== []) {
            do_action(self::BOOKED_IN, $things);
        }
    }

    /**
     * D-1425: the calculation each lot's receipt keeps, per board in euro, with the order and the date of that receipt;
     * null for a lot whose receipt has none. One read of the Vorgänge, their calculations and the amounts (CD-7).
     *
     * @param list<int> $lots
     * @return array<int, array<string, mixed>|null>
     */
    public function costBreakdown(array $lots): array
    {
        $found = $this->calculations($lots);
        $out   = [];

        foreach ($lots as $lot) {
            $out[$lot] = $found['byLot'][$lot] ?? null;
        }

        return $out;
    }

    /** D-1425: the newest calculation of a completion that brought `$thing` in — the time per board is preset from it. */
    public function latestCostBreakdown(int $thing): ?array
    {
        $found  = $this->calculations();
        $ledger = $this->ledger();
        $best   = null;

        foreach ($found['byLot'] as $lot => $breakdown) {
            if ($ledger->thingOf($lot) === $thing && ($best === null || [$breakdown['date'], $breakdown['deal']] > [$best['date'], $best['deal']])) {
                $best = $breakdown;
            }
        }

        return $best;
    }

    /**
     * `records`: per receipt, the records the calculation is kept in — its parts in breakdown order with the money part
     * each holds — and the lots it brought in, for {@see recalculateCost()}.
     *
     * @return array{byLot: array<int, array<string, mixed>>, records: array<int, array{calc: int, test: int, parts: list<array{record: int, price: int}>, lots: list<int>}>}
     */
    private function calculations(?array $lots = null): array
    {
        $s = $this->structure();

        if (! $s->hasField('transaction_calculation') || ! $s->hasNode('calculation')) {
            return ['byLot' => [], 'records' => []];
        }

        [$deals, $lines] = $lots === null ? [$this->table('transaction'), $this->table('line')] : $this->dealsOfLots($lots);
        $heads  = [];

        foreach ($deals->ids() as $deal) {
            $calc = (int) ($deals->first($deal, $s->field('transaction_calculation')) ?? 0);

            if ($calc > 0) {
                $heads[$deal] = $calc;
            }
        }

        if ($heads === []) {
            return ['byLot' => [], 'records' => []];
        }

        $calcs   = $this->recordsOf('calculation', array_values($heads));
        $partIds = [];
        $scrapIds = [];

        foreach ($heads as $calc) {
            $partIds  = [...$partIds, ...array_map('intval', $calcs->all($calc, $s->field('calc_parts')))];
            $scrapIds = [...$scrapIds, ...array_map('intval', $calcs->all($calc, $s->field('calc_scrap')))];
        }

        $parts = $this->recordsOf('calculation_part', $partIds);
        $scrap = $this->recordsOf('calculation_scrap', $scrapIds);
        $money = [];

        $times = array_values(array_filter(['calc_wage', 'calc_setup_hours', 'calc_minutes', 'calc_test_minutes', 'calc_consumables'], static fn (string $key): bool => $s->hasField($key)));

        foreach ($heads as $calc) {
            foreach ($times as $key) {
                $money[] = (int) ($calcs->first($calc, $s->field($key)) ?? 0);
            }
        }

        foreach ($partIds as $part) {
            $money[] = (int) ($parts->first($part, $s->field('calc_part_price')) ?? 0);
        }

        $amounts = $this->recordsOf('money', array_values(array_unique(array_filter($money))));
        $amount  = static function (?int $part) use ($amounts, $s): ?float {
            $value = $part === null || $part <= 0 ? null : $amounts->first($part, $s->field('money_amount'));

            return is_numeric($value) ? (float) $value : null;
        };
        $source = [
            $s->hasValue('price_source_lot') ? $s->value('price_source_lot') : -1                     => BuildPrices::LOT,
            $s->hasValue('price_source_last_purchase') ? $s->value('price_source_last_purchase') : -2 => BuildPrices::LAST_PURCHASE,
        ];
        $byLot   = [];
        $records = [];

        foreach ($heads as $deal => $calc) {
            $rows = [];
            $held = [];

            foreach (array_map('intval', $calcs->all($calc, $s->field('calc_parts'))) as $part) {
                $money  = (int) ($parts->first($part, $s->field('calc_part_price')) ?? 0);
                $price  = $amount($money);
                $held[] = ['record' => $part, 'price' => $money];
                $rows[] = [
                    'thing'      => (int) ($parts->first($part, $s->field('calc_part_thing')) ?? 0),
                    'lot'        => (int) ($parts->first($part, $s->field('calc_part_lot')) ?? 0),
                    'quantity'   => (float) ($parts->first($part, $s->field('calc_part_quantity')) ?? 0),
                    'unit_price' => $price,
                    'source'     => $price === null ? BuildPrices::NONE : ($source[(int) ($parts->first($part, $s->field('calc_part_source')) ?? 0)] ?? BuildPrices::NONE),
                ];
            }

            $pieces = array_map(static fn (int $piece): array => [
                'thing'    => (int) ($scrap->first($piece, $s->field('calc_scrap_thing')) ?? 0),
                'quantity' => (float) ($scrap->first($piece, $s->field('calc_scrap_quantity')) ?? 0),
            ], array_map('intval', $calcs->all($calc, $s->field('calc_scrap'))));
            $work   = $amount((int) ($calcs->first($calc, $s->field('calc_minutes')) ?? 0));
            $tested = $s->hasField('calc_test_minutes') ? (int) ($calcs->first($calc, $s->field('calc_test_minutes')) ?? 0) : 0;
            $joints = $s->hasField('calc_joints') ? $calcs->first($calc, $s->field('calc_joints')) : null;
            $use    = $s->hasField('calc_consumables') ? $amount((int) ($calcs->first($calc, $s->field('calc_consumables')) ?? 0)) : null;
            $breakdown = (new Calculation(
                $amount((int) ($calcs->first($calc, $s->field('calc_wage')) ?? 0)) ?? 0.0,
                $amount((int) ($calcs->first($calc, $s->field('calc_setup_hours')) ?? 0)) ?? 0.0,
                max((float) ($calcs->first($calc, $s->field('calc_setup_divisor')) ?? 1), 1e-9),
                $work,
                $rows,
                $pieces,
                $amount($tested),
                is_numeric($joints) ? (int) $joints : null,
                $use,
            ))->breakdown() + [
                'order' => (int) ($deals->first($deal, $s->field('transaction_reference')) ?? 0),
                'date'  => substr((string) ($deals->first($deal, $s->field('transaction_date')) ?? ''), 0, 10),
                'deal'  => $deal,
            ];

            $records[$deal] = ['calc' => $calc, 'test' => $tested, 'parts' => $held, 'lots' => []];

            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $lot = (int) ($lines->first((int) $line, $s->field('line_lot')) ?? 0);

                if ($lot > 0) {
                    $byLot[$lot]               = $breakdown;
                    $records[$deal]['lots'][] = $lot;
                }
            }
        }

        return ['byLot' => $byLot, 'records' => $records];
    }

    /**
     * D-1644 S3: only the Vorgänge that booked these lots, and their lines — two reads along the references instead of both whole
     * books. Profiled 02.12. on an order page: the cost of its lots read 35 073 + 23 925 value rows for a handful of lots.
     * Falls back to the whole books on a modeller that cannot follow references, or where they were read whole already.
     *
     * @param list<int> $lots
     * @return array{0: Table, 1: Table} the Vorgänge, their lines
     */
    private function dealsOfLots(array $lots): array
    {
        $s     = $this->structure();
        $whole = isset($this->tables[$s->node('transaction')], $this->tables[$s->node('line')]);
        $own   = $lots === [] || $whole ? null : $this->modelReferrers(array_values(array_unique(array_map('intval', $lots))), $s->field('line_lot'));
        $deals = $own === null || $own === [] ? null : $this->modelReferrers($own, $s->field('transaction_lines'));

        if ($lots === [] || $own === [] || $deals === []) {
            return [new Table([]), new Table([])];
        }

        if ($own === null || $deals === null) {
            return [$this->table('transaction'), $this->table('line')];
        }

        $dealTable = $this->recordsOf('transaction', $deals);
        $lineIds   = [];

        foreach ($dealTable->ids() as $deal) {
            foreach ($dealTable->all($deal, $s->field('transaction_lines')) as $line) {
                $lineIds[(int) $line] = true;
            }
        }

        return [$dealTable, $this->recordsOf('line', array_keys($lineIds))];
    }

    /**
     * D-1609, Stefan 01.12. «Preis neu berechnen»: the completion that brought `$lot` in — its frozen breakdown, the records
     * it is kept in, and the lots its build took. The frozen parts do not name their lots; the build is the one Vorgang
     * «Verbrauch» of the same order and day booked since the order's previous receipt ({@see CostRecalculation::buildOf()}).
     *
     * @return array{breakdown: array<string, mixed>, records: array{calc: int, test: int, parts: list<array{record: int, price: int}>, lots: list<int>}, taken: list<array{lot: int, place: int, quantity: float}>}
     */
    public function completionOf(int $lot): array
    {
        return $this->completionsOf([$lot], true)[$lot];
    }

    /**
     * D-1645 (CD-7): {@see completionOf()} for many lots from one read of the Vorgänge — keyed by the receipt («deal»), so
     * the boards of one completion share it. A lot without a calculation, or whose build is not found unambiguously, is
     * left out; with `$strict` it throws instead.
     *
     * @param list<int> $lots
     * @return array<int, array{breakdown: array<string, mixed>, records: array{calc: int, test: int, parts: list<array{record: int, price: int}>, lots: list<int>}, taken: list<array{lot: int, place: int, quantity: float}>, refills: array{taken: list<array{lot: int, place: int, quantity: float}>, per_board: array<int, float>}}> lot → its completion;
     *         refills: D-1652, {@see CostRecalculation::refillsOf()}
     */
    public function completionsOf(array $lots, bool $strict = false): array
    {
        $found  = $this->calculations($lots);
        $wanted = [];

        foreach ($lots as $lot) {
            if (isset($found['byLot'][$lot])) {
                $wanted[$lot] = $found['byLot'][$lot];
            } elseif ($strict) {
                throw StockError::noCalculation($lot);
            }
        }

        if ($wanted === []) {
            return [];
        }

        $s       = $this->structure();
        // D-1644 S3: only the Vorgänge of these orders, and their lines — not both books.
        [$deals, $lines] = $this->dealsNaming(array_map(static fn (array $b): int => (int) $b['order'], array_values($wanted)));
        $kinds   = array_filter([$s->hasValue('kind_build') ? $s->value('kind_build') : 0, $s->value('kind_consumption')]);
        $receipt = $s->value('kind_receipt');
        $positionField = $s->hasField('line_position') ? $s->field('line_position') : null;
        $paired        = $positionField === null ? [] : (new Storno($s))->pairedLines($this->withStornoLines($lines));
        $orders  = array_flip(array_map(static fn (array $b): int => (int) $b['order'], $wanted));
        $ofOrder = [];

        foreach ($deals->ids() as $deal) {
            $kind  = (int) $deals->first($deal, $s->field('transaction_kind'));
            $order = (int) $deals->first($deal, $s->field('transaction_reference'));

            if (! isset($orders[$order]) || ($kind !== $receipt && ! in_array($kind, $kinds, true))) {
                continue;
            }

            $rows    = [];
            $refill  = [];
            $arrived = [];

            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $row = [
                    'lot'      => (int) ($lines->first((int) $line, $s->field('line_lot')) ?? 0),
                    'place'    => (int) ($s->hasField('line_location') ? ($lines->first((int) $line, $s->field('line_location')) ?? 0) : 0),
                    'quantity' => (float) ($lines->first((int) $line, $s->field('line_quantity')) ?? 0),
                ];

                if ($kind === $receipt) {
                    // D-1652: which boards had arrived before a refill — its parts are shared out over them.
                    $arrived[] = $row;
                    continue;
                }

                $position = $positionField === null ? 0 : (int) ($lines->first((int) $line, $positionField) ?? 0);

                // D-1652: a refill names its parts-list position on every line; a Storno took back what it pairs.
                if ($position > 0) {
                    isset($paired[(int) $line]) || $refill[] = $row + ['position' => $position];
                    continue;
                }

                $rows[] = $row;
            }

            $ofOrder[$order][] = ['deal' => $deal, 'receipt' => $kind === $receipt, 'date' => substr((string) ($deals->first($deal, $s->field('transaction_date')) ?? ''), 0, 10), 'rows' => $rows,
                'refill' => $refill, 'arrived' => $arrived];
        }

        $out    = [];
        $seen   = array_keys($wanted);

        foreach ($ofOrder as $dealsOfOrder) {
            foreach ($dealsOfOrder as $deal) {
                foreach ([...$deal['rows'], ...$deal['refill'], ...$deal['arrived']] as $row) {
                    $seen[] = $row['lot'];
                }
            }
        }

        $thingOf = $this->thingsOfLots($seen);
        $boards  = $this->revisionPositionsOfLots(array_keys($wanted), $thingOf);

        foreach ($wanted as $lot => $breakdown) {
            $mine = array_values(array_filter($ofOrder[(int) $breakdown['order']] ?? [], static fn (array $d): bool => $d['refill'] === []));

            try {
                $taken = CostRecalculation::buildOf($mine, $breakdown['deal'], $breakdown['date'], $lot);
            } catch (StockError $e) {
                if ($strict) {
                    throw $e;
                }

                continue;
            }

            $thing   = $thingOf[$lot] ?? 0;
            $refills = CostRecalculation::refillsOf($ofOrder[(int) $breakdown['order']] ?? [], $breakdown['deal'], $boards[$lot] ?? [], static fn (int $l): int => $thingOf[$l] ?? 0, $thing);

            $out[$lot] = ['breakdown' => $breakdown, 'records' => $found['records'][$breakdown['deal']], 'taken' => $taken, 'refills' => $refills];
        }

        return $out;
    }

    /**
     * D-1652: the parts-list positions of each lot's board — material → «für Revision» → its positions; one read of the
     * materials and one of the revisions (CD-7). A lot whose material names no revision has none.
     *
     * @param list<int>       $lots
     * @param array<int, int> $thingOf lot → material, {@see thingsOfLots()}
     * @return array<int, list<int>> lot → positions
     */
    private function revisionPositionsOfLots(array $lots, array $thingOf): array
    {
        $s = $this->structure();

        if (! $s->hasField('thing_revision') || ! $s->hasField('revision_positions') || ! $s->hasField('line_position')) {
            return [];
        }

        $things = array_filter(array_combine($lots, array_map(static fn (int $lot): int => $thingOf[$lot] ?? 0, $lots)) ?: []);

        if ($things === []) {
            return [];
        }

        $materials = $this->modelRecords(array_values(array_unique($things)));
        $revisions = array_filter(array_map(static fn (int $thing): int => (int) ($materials?->first($thing, $s->field('thing_revision')) ?? 0), array_combine(array_values(array_unique($things)), array_values(array_unique($things)))));
        $plans     = $revisions === [] ? null : $this->modelRecords(array_values(array_unique($revisions)));
        $out       = [];

        foreach ($things as $lot => $thing) {
            $revision  = $revisions[$thing] ?? 0;
            $out[$lot] = $revision > 0 && $plans !== null ? array_map('intval', $plans->all($revision, $s->field('revision_positions'))) : [];
        }

        return $out;
    }

    /**
     * D-1425: the recalculated parts written into the completion's records and the new total as the value per piece of its
     * lots — one act, nothing booked.
     *
     * @param array{calc: int, test: int, parts: list<array{record: int, price: int}>, lots: list<int>} $records
     * @param list<array{thing: int, lot: int, quantity: float, unit_price: float|null, source: string}> $parts
     * @param list<array{thing: int, lot: int, quantity: float, unit_price: float|null, source: string}> $added D-1652: the last of
     *        `$parts`, refilled since the completion — written as new part records
     * @return array<mixed> the model's answer
     */
    public function rewriteCalculation(array $records, array $parts, float $total, ?TestTime $test = null, array $added = [], ?float $setupSeconds = null, ?float $workSeconds = null, bool $workHeld = true): array
    {
        $s      = $this->structure();
        $table  = $this->table('lot');
        $values = [];

        foreach ($records['lots'] as $lot) {
            $values[$lot] = (int) ($table->first($lot, $s->lotValueInput()) ?? 0);
        }

        // D-1652: refilled parts are new records of the calculation; the priced ones above are those it holds.
        $changes = [...CostRecalculation::changes($s, $records['parts'], array_slice($parts, 0, count($parts) - count($added)), $values, $total),
            ...CostRecalculation::addedParts($s, (int) $records['calc'], $added), ...CostRecalculation::testChanges($s, $records, $test),
            ...CostRecalculation::timeChanges($s, $records, $setupSeconds, $workSeconds, $workHeld)];

        return $changes === [] ? [] : $this->modelWrite($changes);
    }

    /**
     * D-1143: a new material in a group of the things' tree, by its name — for the finished board a build order brings in.
     *
     * @param array<int, string> $values D-1255: further fields asked with it (the manufacturer, {@see self::manufacturerTyped()})
     */
    public function createThing(string $name, int $group, array $values = []): int
    {
        if ($group < 1) {
            throw StockError::thingWithoutGroup();
        }

        if (! isset($this->tree()[$group])) {
            throw StockError::notAGroup($group);
        }

        // F37 (Stefan 18.12. «Namensregel gewinnt»): where the group composes the «Bezeichnung», the model writes it; a typed one is
        // neither asked for nor written.
        $composed = $this->labelComposedAt($group);

        if (! $composed && trim($name) === '') {
            throw StockError::thingWithoutName();
        }

        // F27 (Abnahme 18.12.): the material list shows the materials the stock knows (a booking or a Lager record) — a new one
        // without either was found nowhere. It gets its Lager record in the same write, empty but for the material.
        $answer = $this->modelWrite([
            ['op' => 'create_record', 'ref' => 'd', 'node' => (string) $group],
            ...($composed && $values === [] ? [] : [['op' => 'set_values', 'record' => '@d', 'values' => ($composed ? [] : [(string) $this->structure()->field('label') => trim($name)])
                + array_combine(array_map('strval', array_keys($values)), array_values($values))]]),
            ...(new LagerChanges($this->structure()))->save('@d', null, LagerInput::none(), 'dlager'),
        ]);

        return (int) (((array) ($answer['refs'] ?? []))['d'] ?? 0) ?: throw StockError::nothingToBook();
    }

    /** Plan 2.0 item 75: a shop's picture fetched into the media library; 0 when there is none or it cannot be fetched. */
    /**
     * @param array{shop?: string, page?: string} $from where the picture comes from: the shop and its product page (Stefan 03.12.
     *                                            «Fremdbilder bekommen Händler als Quelle»; 01.01.2027: a shop picture stood as his own photo)
     */
    private function sideloadPicture(string $url, string $title, array $from = []): int
    {
        if (! self::webAddress($url)) {
            return 0;
        }

        // Loaded already before the booking's lock ({@see self::prepareFromPart()}): taken once.
        $kept = get_transient(self::PICTURE_KEPT . md5($url));

        if (is_int($kept) && $kept > 0 && get_post($kept) !== null) {
            delete_transient(self::PICTURE_KEPT . md5($url));

            return $kept;
        }

        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        // Stefan 01.01.2027 («rödelt er Ewigkeiten»): WordPress waits up to 300 s for a download — the save then outlived the
        // server's limit and the material stood without its position. Short, and without the picture when the shop is slow.
        $file = download_url(esc_url_raw($url), self::PICTURE_SECONDS);

        if (is_wp_error($file)) {
            return 0;
        }

        $name = (string) wp_basename((string) wp_parse_url($url, PHP_URL_PATH));
        $name = preg_match('/\.(jpe?g|png|gif|webp)$/i', $name) === 1 ? $name : sanitize_file_name($title) . '.jpg';
        $shop = trim((string) ($from['shop'] ?? ''));
        $page = self::webAddress((string) ($from['page'] ?? '')) ? esc_url_raw((string) $from['page']) : '';
        // The source, never the own author and licence: «<title> (Bild: <Händler>)», the product page in the description and as
        // the credit of Usefull Blocks.
        $post = $shop === '' ? [] : [
            /* translators: 1: title, 2: shop */
            'post_excerpt' => sprintf(__('%1$s (Picture: %2$s)', 'taxmod-stock'), $title, $shop),
            /* translators: %s: shop, linked to its product page where known */
            'post_content' => sprintf(__('Picture: %s', 'taxmod-stock'), $page !== '' ? '<a href="' . esc_url($page) . '">' . esc_html($shop) . '</a>' : esc_html($shop)),
        ];
        $id   = media_handle_sideload(['name' => $name, 'tmp_name' => $file], 0, $title, $post);

        if (is_wp_error($id)) {
            wp_delete_file($file);

            return 0;
        }

        if ($shop !== '') {
            update_post_meta((int) $id, '_wp_attachment_image_alt', $title);
            update_post_meta((int) $id, '_ub_credit_author', $shop);

            if ($page !== '') {
                update_post_meta((int) $id, '_ub_credit_url', $page);
            }
        }

        return (int) $id;
    }

    /** A shop's address as given: http(s) and well formed; the fetch itself stays WordPress's safe request. */
    private static function webAddress(string $url): bool
    {
        return preg_match('#^https?://#i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * The shops' offer for a part number — the one whose number or maker number is it, else the first; with `$supplier` only that
     * shop's (Stefan 01.01.2027 «nur den Shop auswählen … und dann gibst du die Artikelnummer dazu»). Null where none answers.
     *
     * @return ?array<string, mixed>
     */
    public function partOffer(string $number, int $supplier = 0): ?array
    {
        $number = \TaxmodStock\Core\PartNumber::of($number);

        if ($number === '') {
            return null;
        }

        // Stefan 01.01.2027 («rödelt er Ewigkeiten»): «Aus Shop übernehmen» and the save asked every shop twice — the answer of the
        // last minutes is kept, so the save asks no shop again.
        $key  = self::OFFER_KEPT . md5($number . '|' . $supplier);
        $kept = get_transient($key);

        if (is_array($kept)) {
            return $kept;
        }

        $answer = apply_filters('taxmod_supplier_offers', ['list' => [], 'errors' => [], 'notes' => []], $number, 1);
        $list   = array_values(array_filter(is_array($answer['list'] ?? null) ? $answer['list'] : [], 'is_array'));
        $offer  = \TaxmodStock\Core\ApiOffers::partOffer($list, $number, $this->firmName($supplier), $this->datasheetShops());

        if ($offer !== null) {
            set_transient($key, $offer, self::OFFER_KEPT_SECONDS);
        }

        return $offer;
    }

    /**
     * Stefan 01.01.2027 («langes Erstellen blockiert andere»): what is slow in making a material from a part number — asking the
     * shops, loading the picture — is done before the booking's lock is taken; the save inside the lock then takes both from here.
     * Writes no record; nothing here is a booking.
     */
    public function prepareFromPart(string $typed, int $supplier = 0): void
    {
        $offer = \TaxmodStock\Core\PartNumber::of($typed) === '' ? null : $this->partOffer($typed, $supplier);
        $url   = $offer === null ? '' : trim((string) ($offer['image'] ?? ''));

        if ($url === '' || ! $this->structure()->hasField('images') || get_transient(self::PICTURE_KEPT . md5($url)) !== false) {
            return;
        }

        $picture = $this->sideloadPicture($url, trim((string) ($offer['description'] ?? '')) ?: \TaxmodStock\Core\PartNumber::of($typed), self::pictureSource($offer));

        if ($picture > 0) {
            set_transient(self::PICTURE_KEPT . md5($url), $picture, self::OFFER_KEPT_SECONDS);
        }
    }

    /**
     * The shop and product page a picture of `$offer` comes from.
     *
     * @param array<string, mixed> $offer
     * @return array{shop: string, page: string}
     */
    private static function pictureSource(array $offer): array
    {
        return ['shop' => trim((string) ($offer['merchant'] ?? '')), 'page' => trim((string) ($offer['url'] ?? ''))];
    }

    /** {@see self::prepareFromPart()}: a shop's picture loaded before the lock, by its address. */
    private const PICTURE_KEPT = 'taxmod_stock_offer_picture_';

    /** {@see self::partOffer()}: a shop's answer kept per number and shop, for this long. */
    private const OFFER_KEPT = 'taxmod_stock_offer_';

    private const OFFER_KEPT_SECONDS = 900;

    /** The longest a shop's picture may take to load while a material is made — slower, the material stands without it. */
    private const PICTURE_SECONDS = 8;

    /** Stefan 01.01.2027 («das Datenblatt von Mouser holen»): the shop asked first for a datasheet or picture, a setting. */
    public const DATASHEET_SHOP = 'taxmod_stock_datasheet_shop';

    /**
     * The firm names asked first for a missing datasheet or picture: the firm the setting names; not set yet, the firm the shop
     * assignment gives Mouser (Stefan's word), where the register has it. Set to none (0), no shop is preferred.
     *
     * @return list<string>
     */
    public function datasheetShops(): array
    {
        $kept = get_option(self::DATASHEET_SHOP, null);

        if ($kept === null || $kept === false) {
            $firms    = array_replace([], ...array_values($this->firms() ?: [[]]));
            $assigned = array_change_key_case(array_map('strval', (array) apply_filters('taxmod_stock_shop_firms', \TaxmodStock\Core\ApiOffers::SHOP_FIRMS)), CASE_LOWER);
            $kept     = \TaxmodStock\Core\ApiOffers::firmOf($firms, self::DATASHEET_SHOP_DEFAULT, $assigned) ?? 0;
        }

        $name = $this->firmName((int) $kept);

        return $name === '' ? [] : [$name];
    }

    /** The default of {@see self::DATASHEET_SHOP} by Stefan's word 01.01.2027, resolved through the shop assignment. */
    private const DATASHEET_SHOP_DEFAULT = 'mouser';

    /** A firm's name in the register, '' for none. */
    public function firmNamed(int $firm): string
    {
        return $this->firmName($firm);
    }

    /** The firm the setting {@see self::DATASHEET_SHOP} holds (0: none), for the settings page. */
    public function datasheetShop(): int
    {
        $kept = get_option(self::DATASHEET_SHOP, null);

        if ($kept !== null && $kept !== false) {
            return (int) $kept;
        }

        $names = $this->datasheetShops();
        $found = $names === [] ? false : array_search($names[0], array_replace([], ...array_values($this->firms() ?: [[]])), true);

        return $found === false ? 0 : (int) $found;
    }

    /**
     * The inner fields of a unit value — number, unit, prefix — as the modeller names them ({@see ModelDoor::unitValueFields()});
     * zeros where it names none. The mask finds a unit value's controls by them.
     *
     * @return array{amount: int, unit: int, prefix: int}
     */
    public function unitValueInner(): array
    {
        $door = ModelDoor::shared();
        [$number, $unit, $prefix] = method_exists($door, 'unitValueFields') ? $this->modelAsk(fn (): array => $door->unitValueFields()) + [0, 0, 0] : [0, 0, 0];

        return ['amount' => (int) $number, 'unit' => (int) $unit, 'prefix' => (int) $prefix];
    }

    /**
     * Stefan 01.01.2027 («die Daten … wie beim Kondensator … Toleranzen, Volt … einfüllen, und der Benutzer kann es nochmal
     * anpassen»): the values a shop's text names — «47nF», «50V», «±10%» — as amount, prefix and unit of the unit catalogue.
     * Only proposals for the mask; nothing is written.
     *
     * @return list<array{amount: string, prefix: int, unit: int, text: string}>
     */
    public function valuesInText(string $text): array
    {
        $catalogue = $this->unitCatalogue();
        $units     = [];
        $prefixes  = [];

        foreach ($catalogue['quantities'] as $quantity) {
            foreach ($quantity['units'] as $id => $unit) {
                $symbol = trim((string) $unit['symbol']);
                $units[$symbol] ??= ['id' => (int) $id, 'prefix' => ! empty($unit['prefix'])];
            }
        }

        foreach ($catalogue['prefixes'] as $id => $prefix) {
            $symbol = trim((string) $prefix['symbol']);

            if ($symbol !== '') {
                $prefixes[$symbol] ??= (int) $id;
            }
        }

        unset($units['']);

        return \TaxmodStock\Core\TextValues::of($text, array_map(static fn (array $u): int => $u['id'], $units),
            $prefixes + (isset($prefixes['µ']) ? ['u' => $prefixes['µ'], 'μ' => $prefixes['µ']] : []),
            array_keys(array_filter($units, static fn (array $u): bool => $u['prefix'])));
    }

    /**
     * Stage 2.0 items 75/77 (provisional): «Neues Material aus Teilenummer oder Link» — the shops are asked for the number
     * (`taxmod_supplier_offers`), the matching offer gives the designation where none was typed, the maker number goes to
     * «Alternative Bezeichnungen» and the shop with its number and price becomes the first source of supply. Without an
     * answer the material is made as typed and the number stands as its source number alone.
     *
     * @param array<int, string> $values D-1255: further fields asked with it (the manufacturer)
     * @param int                $supplier Stefan 01.01.2027: the supplier chosen in the mask — only its offer counts, it is the source
     * @return array{thing: int, offer: ?array<string, mixed>, number: string, refused?: string, aliased?: bool, unplaced?: string} `aliased`: the maker number was asked for «Alternative Bezeichnungen»; `unplaced`: the maker number the group has no field for
     */
    public function createThingFromPart(string $name, int $group, string $typed, array $values = [], int $supplier = 0): array
    {
        $number = \TaxmodStock\Core\PartNumber::of($typed);

        if ($number === '') {
            return ['thing' => $this->createThing($name, $group, $values), 'offer' => null, 'number' => ''];
        }

        $chosen = $this->firmName($supplier);
        $offer  = $this->partOffer($number, $supplier);
        $same   = static fn (mixed $a): bool => strcasecmp(trim((string) $a), $number) === 0;
        $text   = static fn (string $key): string => $offer === null ? '' : trim((string) ($offer[$key] ?? ''));
        $typedName = trim($name) !== '' && ! $same($name) && trim($name) !== trim($typed);
        $name   = $typedName ? $name : ($text('description') !== '' ? $text('description') : trim($text('maker') . ' ' . $text('maker_number')));
        // Stefan 01.01.2027 («wenn ich … den Lieferanten TME angebe, dass die Daten schon daraus vorbelegt werden»): the shop's
        // manufacturer goes in where none was chosen — only one of the register, never a new one (D-1257: searched by the target).
        $makerField = $this->manufacturerField($group);
        $makerId    = $makerField > 0 && ! isset($values[$makerField]) ? $this->manufacturerNamed($text('maker')) : 0;
        $values     = $makerId > 0 ? $values + [$makerField => ['values' => [(string) $makerId]]] : $values;
        $thing  = $this->createThing($name !== '' ? $name : $number, $group, $values);
        $s      = $this->structure();
        $alias  = $text('maker_number') !== '' ? $text('maker_number') : $number;

        // Earth r110: a group of its own may lack «Alternative Bezeichnungen» — the modeller then refused the whole act, number
        // and source of supply included. The alias is written only where the group has the field.
        $aliased = $s->hasField('thing_aliases') && $alias !== '' && isset($this->modelFields($group)[$s->field('thing_aliases')]);
        $changes = $aliased ? [$this->aliasChange($thing, $alias)] : [];
        // Prüftor 01.01.: without the field the maker number stands nowhere — the page says so.
        $unplaced = ! $aliased && $alias !== '' ? $alias : '';

        if ($s->hasNode('source') && $s->hasField('lager_sources')) {
            $firms = array_replace([], ...array_values($this->firms()));
            /** @var array<string, string> $assigned filter `taxmod_stock_shop_firms`: shop name (lower case) → firm name in the register */
            $assigned = (array) apply_filters('taxmod_stock_shop_firms', \TaxmodStock\Core\ApiOffers::SHOP_FIRMS);
            $firm     = $chosen !== '' ? $supplier : (\TaxmodStock\Core\ApiOffers::firmOf($firms, $text('merchant'), array_change_key_case(array_map('strval', $assigned), CASE_LOWER)) ?? false);
            $line  = [(string) $s->field('source_number') => $offer !== null && $text('number') !== '' ? $text('number') : $number];

            if ($firm !== false && $s->hasField('source_firm')) {
                $line[(string) $s->field('source_firm')] = (string) $firm;
            }

            $changes = [...$changes, ...(new LagerChanges($s))->sourceLines($thing, $this->lagerRecordOf($thing), ['new0' => $line], [])];
        }

        // Plan 2.0 item 75 (provisional): the shop's picture becomes the material's first picture, its datasheet address the
        // field «Datenblatt» where the model has it.
        $picture = $s->hasField('images') ? $this->sideloadPicture($text('image'), $name !== '' ? $name : $number, $offer === null ? [] : self::pictureSource($offer)) : 0;

        if ($picture > 0) {
            $changes[] = ['op' => 'set_values', 'record' => (string) $thing, 'values' => [(string) $s->field('images') => ['values' => ['media:' . $picture]]]];
        }

        if ($s->hasField('thing_datasheet') && self::webAddress($text('datasheet'))) {
            $changes[] = ['op' => 'set_values', 'record' => (string) $thing, 'values' => [(string) $s->field('thing_datasheet') => ['values' => [esc_url_raw($text('datasheet'))]]]];
        }

        // The material stands already; what the shop gave follows in one act — refused, the material stays as typed and the
        // refusal is named (Zwischenlauf 4: it was swallowed).
        try {
            if ($changes !== []) {
                $this->modelWrite($changes);
            }
        } catch (StockError $refused) {
            // The modeller's own words, without the reason code («model_refused: …»).
            return ['thing' => $thing, 'offer' => null, 'number' => $number, 'refused' => $refused->detail !== '' ? $refused->detail : $refused->reason,
                'aliased' => $aliased, 'unplaced' => $unplaced];
        }

        // Stefan 01.01.2027 («möglichst vollständige Informationen auch bei uns»): the shop's first price break stays at the new
        // source, as a receipt's price does (D-1314) — only in the site's own currency; a refusal leaves the material as it is.
        $priced = $this->rememberOfferPrice($thing, isset($firm) && $firm !== false ? (int) $firm : 0, $offer);

        return ['thing' => $thing, 'offer' => $offer, 'number' => $number, 'refused' => '', 'aliased' => $aliased, 'unplaced' => $unplaced, 'unpriced' => $priced['unpriced'], 'rate_day' => $priced['rate_day']];
    }

    /**
     * @param ?array<string, mixed> $offer
     * @return array{unpriced: string, rate_day: string} why the price was not written ('' when it was, CD-10: said, not swallowed);
     *                                                 the day of the rate used where it is not today
     */
    private function rememberOfferPrice(int $thing, int $firm, ?array $offer): array
    {
        if ($offer === null) {
            return ['unpriced' => '', 'rate_day' => ''];
        }

        // Prüftor r124: every way of leaving the price out is named — it was silent. Without breaks, the offer's own price.
        $break    = array_values((array) (array_values((array) ($offer['breaks'] ?? []))[0] ?? []));
        $each     = $break[1] ?? ($offer['price'] ?? null);
        // Nachtcheck 02.01. (G21): the shared reader — «1.234,56» stood as «1.234.56» and the price was dropped as «none named».
        $each     = is_string($each) ? DecimalText::typed($each) : $each;
        $currency = strtoupper(trim((string) ($offer['currency'] ?? '')));

        if ($firm < 1) {
            return ['unpriced' => __('the shop is no firm of the register', 'taxmod-stock'), 'rate_day' => ''];
        }

        // Earth r126: without a price field at «Bezugsquelle» (role source_price) there is nowhere to write it — said so.
        if (! $this->structure()->hasNode('source') || ! $this->structure()->hasField('source_price')) {
            return ['unpriced' => __('the source of supply has no price field', 'taxmod-stock'), 'rate_day' => ''];
        }

        if (! is_numeric($each) || (float) $each <= 0.0) {
            return ['unpriced' => __('the shop named no price', 'taxmod-stock'), 'rate_day' => ''];
        }

        // The site keeps euros: another currency at the ECB's rate, as the cart's prices (pricesInSiteCurrency).
        $euro = $this->pricesInSiteCurrency([['price' => (float) $each]], $currency)[0]['price'] ?? null;

        if (! is_numeric($euro) || (float) $euro <= 0.0) {
            /* translators: %s: currency code */
            return ['unpriced' => sprintf(__('no exchange rate for %s', 'taxmod-stock'), $currency), 'rate_day' => ''];
        }

        // Earth r125: the source just made, read by its material — the very row the act wrote, with its own number; the referrer
        // lookup of rememberSourcePrices did not see it yet.
        $this->forgetTables('lager', 'source');
        $row = array_values(array_filter($this->sourcesOf($this->lagerRecordOf($thing)), static fn (SourceRow $r): bool => $r->part !== null && $r->firm === $firm))[0] ?? null;

        if ($row === null) {
            return ['unpriced' => __('no source of supply of the material carries the shop and its number', 'taxmod-stock'), 'rate_day' => ''];
        }

        try {
            $written = $this->rememberSourcePrices([['thing' => $thing, 'firm' => $firm, 'number' => $row->number, 'price' => (float) $euro,
                'quantity' => max(1.0, (float) ($break[0] ?? 1)), 'date' => current_time('Y-m-d')]], [$thing => [$row]]);
        } catch (StockError $refused) {
            // The material and its source stand; the page names why the price is missing.
            return ['unpriced' => $refused->detail !== '' ? $refused->detail : $refused->reason, 'rate_day' => ''];
        }

        if ($written < 1) {
            return ['unpriced' => __('no source of supply of the material carries the shop and its number', 'taxmod-stock'), 'rate_day' => ''];
        }

        // Prüftor r125: a converted price names the day of its rate when that is not today — the day as the modeller's rates give it.
        $day = $currency !== '' && $currency !== 'EUR' && Plugin::hasRateDay() ? (string) ((new \Taxmod\WordPress\Currency\EcbRates())->quoteWithDayOn($currency, wp_date('Y-m-d'))['day'] ?? '') : '';

        return ['unpriced' => '', 'rate_day' => $day !== wp_date('Y-m-d') ? $day : ''];
    }

    /**
     * Zwischenlauf 4: «Alternative Bezeichnungen» is live a composition 0..* on «Alternative Bezeichnung» (one text field per
     * part), in the seed a plain list of texts — the alias is written in the form the field has.
     *
     * @return array<string, mixed>
     */
    private function aliasChange(int $thing, string $alias): array
    {
        $field = $this->structure()->field('thing_aliases');
        $door  = new ModelDoor();
        $inner = $door->fields($door->targetOf($field));
        $texts = array_filter($inner, static fn (array $f): bool => $f['kind'] === 'composition' && $f['type'] !== null && ! $f['records'] && ! str_contains($f['multiplicity'], '*'));
        $named = array_filter($texts, static fn (array $f): bool => preg_match('/bezeichnung|name|text/i', $f['name']) === 1);
        $text  = array_key_first($named !== [] ? $named : $texts);

        return ['op' => 'set_values', 'record' => (string) $thing, 'values' => [(string) $field => $text === null ? ['values' => [$alias]] : ['new0' => [(string) $text => $alias]]]];
    }

    /**
     * F37: whether this group composes the «Bezeichnung» of its materials from the group and their features (D-888), as the
     * modeller's door says (field «composed», modeller 0.2.415 = MIN_MODELLER).
     */
    public function labelComposedAt(int $group): bool
    {
        return $group > 0 && ! empty($this->modelFields($group)[$this->structure()->field('label')]['composed']);
    }

    /**
     * «Aus Bestand zuweisen» (his wish 2026-11-13 16:26): the materials in a group and below it that have free stock outside
     * `$except`, with that stock — one ledger pass, one read of the materials' nodes.
     *
     * @return array<int, float> thing → free pieces
     */
    public function thingsInStock(int $group, int $except = 0): array
    {
        $branch = array_flip($this->branchOf($group));
        $things = $this->ledger()->things();
        $inside = array_keys(array_filter($this->modelNodesOf($things), static fn (int $node): bool => isset($branch[$node])));
        $out    = [];

        foreach ($this->freeStockByPlace($inside, $except) as $thing => $at) {
            $total = array_sum($at);

            if ($total > 0.0) {
                $out[$thing] = $total;
            }
        }

        return $out;
    }

    /** Plan 1.3: a material's value per piece over the lots it has, weighted by what lies there; null without a value. */
    public function valuePerPieceOf(int $thing): ?float
    {
        $ledger = $this->ledger();
        $lots   = $ledger->lotsOf($thing);
        $values = $this->valuesPerPiece($lots);
        $sum    = 0.0;
        $pieces = 0.0;

        foreach ($values as $lot => $value) {
            $rest    = max(0.0, array_sum($ledger->placesOf($lot)));
            $sum    += $value['amount'] * max($rest, 1e-9);
            $pieces += max($rest, 1e-9);
        }

        return $pieces > 0.0 ? $sum / $pieces : null;
    }

    /**
     * Plan 2.0 (Material-Liste, Stefan 23.12.): the value per piece of many materials at once — as {@see self::valuePerPieceOf()},
     * the lots of all of them read in one run (CD-7).
     *
     * @param list<int> $things
     * @return array<int, float> thing → value per piece; a material without a value is absent
     */
    public function valuePerPieceByThing(array $things): array
    {
        $ledger = $this->ledger();
        $lotsOf = [];

        foreach ($things as $thing) {
            $lotsOf[$thing] = $ledger->lotsOf($thing);
        }

        $values = $this->valuesPerPiece(array_merge([], ...array_values($lotsOf)));
        $out    = [];

        foreach ($lotsOf as $thing => $lots) {
            $sum    = 0.0;
            $pieces = 0.0;

            foreach ($lots as $lot) {
                if (isset($values[$lot])) {
                    $rest    = max(max(0.0, array_sum($ledger->placesOf($lot))), 1e-9);
                    $sum    += $values[$lot]['amount'] * $rest;
                    $pieces += $rest;
                }
            }

            if ($pieces > 0.0) {
                $out[$thing] = $sum / $pieces;
            }
        }

        return $out;
    }

    /**
     * Plan 2.0 (Material-Liste): what of each material is ordered and not received yet — {@see self::orderedOf()} for all of
     * them in one run: the purchases, their lots and the orders read once.
     *
     * @return array<int, float> thing → pieces ordered
     */
    public function orderedByThing(): array
    {
        $s = $this->structure();

        if (! $s->hasField('purchase_model') || ! $s->hasField('order_lines')) {
            return [];
        }

        $purchases = $this->table('purchase');
        $lots      = $this->table('lot');
        $orders    = $this->table('order');
        $received  = [];

        foreach ($lots->ids() as $lot) {
            $received[(int) $lots->first($lot, $s->field('lot_purchase'))] = true;
        }

        $p   = $this->purchasing();
        $out = [];

        foreach ($orders->ids() as $order) {
            if (! $p->isOrdered($order, $orders)) {
                continue;
            }

            foreach ($orders->all($order, $s->field('order_lines')) as $purchase) {
                $purchase = (int) $purchase;
                $thing    = (int) $purchases->first($purchase, $s->field('purchase_model'));

                if ($thing > 0 && ! isset($received[$purchase])) {
                    $out[$thing] = ($out[$thing] ?? 0.0) + max(0.0, (float) ($purchases->first($purchase, $s->field('purchase_quantity')) ?? 0));
                }
            }
        }

        return $out;
    }

    /**
     * Plan 2.0 (Material-Liste): the parts of a group's naming rule in their order, and what each material shows in them — the
     * list puts them beside the name as columns of their own. Empty where the modeller cannot tell (before its naming parts)
     * or the group names none.
     *
     * @param list<int> $things
     * @return array{parts: array<int, string>, values: array<int, array<int, string>>} relation → field name; thing → relation → shown value
     */
    public function namePartsOf(int $group, array $things): array
    {
        $door = ModelDoor::shared();

        if ($group <= 0) {
            return ['parts' => [], 'values' => []];
        }

        $fields = $this->fieldsOf($group);
        $parts  = [];

        foreach ($door->nameParts($group) as $relation) {
            // The rule may name the category's own name (its own field id stands for it) — that is no value to compare.
            if (isset($fields[$relation])) {
                $parts[$relation] = $fields[$relation]['name'];
            }
        }

        return ['parts' => $parts, 'values' => $parts === [] || $things === [] ? [] : $door->firstValuesOf($things, array_keys($parts))];
    }

    /**
     * Plan 1.3 «Ähnliche Teile, wenn teuer oder nicht lieferbar» (provisional): the other materials of the same group with
     * free stock, most first — what may stand in for a part the shops do not have or sell dear. Read only.
     *
     * @return array<int, float> thing → free pieces, at most `$max`
     */
    public function alternativesInStock(int $thing, int $max = 5): array
    {
        $node = $thing > 0 ? (int) ($this->modelNodesOf([$thing])[$thing] ?? 0) : 0;

        if ($node === 0) {
            return [];
        }

        $free = $this->thingsInStock($node);
        unset($free[$thing]);
        arsort($free);

        return array_slice($free, 0, $max, true);
    }

    /**
     * D-1539 (CD-7): {@see self::thingsInStock()} for several nodes at once — node → thing → free pieces below it, from one read of
     * the book, so the production asks once for all catalogue nodes of its missing materials, not once per node.
     *
     * @param list<int> $nodes
     * @return array<int, array<int, float>>
     */
    public function thingsInStockByNode(array $nodes, int $except = 0): array
    {
        $branches = [];

        foreach (array_values(array_unique(array_filter($nodes))) as $node) {
            $branches[$node] = array_flip($this->branchOf($node));
        }

        if ($branches === []) {
            return [];
        }

        $nodeOf = $this->modelNodesOf($this->ledger()->things());
        $inside = array_keys(array_filter($nodeOf, static function (int $node) use ($branches): bool {
            foreach ($branches as $branch) {
                if (isset($branch[$node])) {
                    return true;
                }
            }

            return false;
        }));
        $free   = $this->freeStockByPlace($inside, $except);
        $out    = array_fill_keys(array_keys($branches), []);

        foreach ($free as $thing => $at) {
            $total = array_sum($at);

            if ($total <= 0.0) {
                continue;
            }

            foreach ($branches as $root => $branch) {
                if (isset($branch[$nodeOf[$thing] ?? 0])) {
                    $out[$root][$thing] = $total;
                }
            }
        }

        return $out;
    }

    /**
     * D-1146, the pick list of a build order: where the things lie free — not in the box `$except` or below it, not in a
     * reserved area (D-1082), less what reservations name of a lot (D-1083; E6 11.12.: no longer the whole lot).
     *
     * D-1582: with `$within` (the project of an order) its boxes count too, with what no order was given there.
     *
     * E45 (e2e): with `$for` (the order that asks) what its own reservations name is free for it — a cut piece reserved for
     * the order and sent back to its place by a Storno can come into the box again by «Bestand hinzufügen».
     *
     * @param list<int> $things
     * @return array<int, array<int, float>> thing → place → pieces, only more than nothing
     */
    public function freeStockByPlace(array $things, int $except = 0, int $within = 0, int $for = 0): array
    {
        $out = [];

        foreach ($this->stockByPlaceAndLot($things, $except, $within, $for, false) as $thing => $at) {
            foreach ($at as $place => $lots) {
                $out[$thing][$place] = array_sum($lots);
            }
        }

        return $out;
    }

    /**
     * Stefan 23.12. «einer der Posten gesperrt ist, aber … steht da frei» (order 141164, lot 138191): what lies at the same
     * places as {@see freeStockByPlace()} would offer it, but in blocked lots (D-1342) — shown with its reason, never offered.
     *
     * @param list<int> $things
     * @return array<int, array<int, list<array{lot: int, quantity: float, reason: string}>>> thing → place → blocked lots;
     *         reason «untested» (condition «ungetestet»), «test» (a test rule fits, no result yet) or «blocked» with the reason as note
     */
    public function blockedStockByPlace(array $things, int $except = 0, int $within = 0, int $for = 0): array
    {
        $found = $this->stockByPlaceAndLot($things, $except, $within, $for, true);

        if ($found === []) {
            return [];
        }

        $lots      = array_values(array_unique(array_merge([], ...array_map(static fn (array $at): array => array_merge([], ...array_map('array_keys', $at)), array_values($found)))));
        $s         = $this->structure();
        $table     = $s->hasField('lot_condition') ? $this->recordsOf('lot', $lots) : null;
        $untested  = $s->hasValue('condition_untested') ? (string) $s->value('condition_untested') : null;
        $why       = $this->blockReasons($lots);
        $out       = [];

        foreach ($found as $thing => $at) {
            foreach ($at as $place => $byLot) {
                foreach ($byLot as $lot => $quantity) {
                    $condition = $table === null ? '' : (string) ($table->first($lot, $s->field('lot_condition')) ?? '');
                    // Stage 2.0: a lot blocked with a reason of its own or its place names it («blocked» + note).
                    $out[$thing][$place][] = isset($why[$lot]) && $condition !== $untested
                        ? ['lot' => $lot, 'quantity' => $quantity, 'reason' => 'blocked', 'note' => $why[$lot]]
                        : ['lot' => $lot, 'quantity' => $quantity, 'reason' => $untested !== null && $condition === $untested ? 'untested' : 'test'];
                }
            }
        }

        return $out;
    }

    /**
     * The one reading behind {@see freeStockByPlace()} and {@see blockedStockByPlace()}: per thing, place and lot what lies
     * there outside `$except`, reserved areas and Warenausgang, less what reservations name — only unblocked lots, or with
     * `$blocked` only blocked ones (D-1342).
     *
     * @param list<int> $things
     * @return array<int, array<int, array<int, float>>> thing → place → lot → pieces
     */
    private function stockByPlaceAndLot(array $things, int $except, int $within, int $for, bool $blocked): array
    {
        $wanted   = array_flip($things);
        // D-1528 (W6): what lies on a Warenausgang place is provided for a sale, not free to pick.
        $skip     = ($except > 0 ? array_flip($this->locationTree()->withAllBelow($except)) : []) + array_flip($this->placeFunctions()->with(PlaceFunctions::OUTBOUND));
        // Profiled 26.12. live (order page 2–3 s): the lots of these things and their reservations, not the whole book.
        $lotIds   = $things === [] ? [] : $this->referringTo($things, 'lot_thing', 'lot');
        [$reservations, $ledger] = $lotIds === null ? [$this->reservations(), $this->ledger()] : $this->reservationsOfLots($lotIds);
        $reserved = $this->reservedPlaces();
        // E6 (e2e 11.12.): what reservations name of a lot is kept back, the rest of the lot is free — before, a lot with a single
        // reserved piece vanished from every place (live: 13 DIN sockets shown as missing, 100 of 200 resistors shown).
        $named    = $reservations->boundLots();
        $out      = [];

        // E45: the asking order's own reservations hold nothing back from it.
        foreach ($for > 0 ? $reservations->boundLotsOf($for) : [] as $lot => $quantity) {
            $named[$lot] = max(0.0, ($named[$lot] ?? 0.0) - $quantity);
        }

        $byPlace  = array_filter($ledger->stockByPlace(), static fn (array $at, int $lot): bool => isset($wanted[(int) $ledger->thingOf($lot)]), ARRAY_FILTER_USE_BOTH);
        // D-1342: a blocked lot (untested, or a test rule fits without a result) is refused by every booking, so it is never free.
        $locked   = array_flip($this->lockedLots(array_map('intval', array_keys($byPlace))));

        foreach ($byPlace as $lot => $at) {
            $thing = $ledger->thingOf($lot);

            if ($thing === null || isset($locked[$lot]) !== $blocked) {
                continue;
            }

            $given = $named[$lot] ?? 0.0;

            foreach ($at as $place => $quantity) {
                $area = $reserved->reservingPlaceOf($place);

                if (isset($skip[$place])) {
                    continue;
                }

                if ($area !== null && ($within <= 0 || $reserved->subjectAt($area) !== $within)) {
                    continue;
                }

                $kept      = min($given, $quantity);
                $given    -= $kept;
                $quantity -= $kept;

                if ($quantity > 0.000001) {
                    $out[$thing][$place][$lot] = ($out[$thing][$place][$lot] ?? 0.0) + $quantity;
                }
            }
        }

        return $out;
    }

    /**
     * D-1146: the picked lines go into the box, one Umbuchung naming the order; at each place the oldest free lot first.
     *
     * @param list<array{thing: int, from: int, quantity: float, pieces?: int, piece?: int, cuts?: array<int, int>}> $lines D-1398: `pieces` × `piece` pins cut whole from strips; P1: `cuts` = pins per piece → pieces, all in one plan
     * @return int the Vorgang
     */
    public function bookPick(int $reference, int $box, array $lines, string $today, string $title): int
    {
        // Several writes, one booking: whole or not at all (Verbucher, his word 2026-11-30 19:18).
        return $this->modelWhole(function () use ($reference, $box, $lines, $today, $title): int {
            if ($reference <= 0) {
                throw StockError::noSubject();
            }

            if (! $this->table('location')->has($box)) {
                throw StockError::notALocation($box);
            }

            $ledger = $this->ledger();
            // D-1387: what the order itself reserved is taken first and redeems its reservation; others' stays untouched.
            $own    = $this->reservations()->boundLotsOf($reference);
            $bound  = array_diff_key($this->boundLots(), $own);
            // E2 (e2e 11.12.): what other reservations name of a lot is left at the place; the rest of the lot is free to pick.
            $others = [];

            foreach ($this->reservations()->boundLots() as $lot => $quantity) {
                if (! isset($own[$lot]) && $quantity > 0.000001) {
                    $others[$lot] = $quantity;
                }
            }

            $plain  = [];
            $rows   = [];
            $moved  = [];
            $cuts   = [];
            // Stefan 23.12. (order 141164): a blocked lot at the place is passed over, an unblocked one next to it is taken —
            // decided once for all lines (CD-7).
            $locked = array_flip($this->lockedLots(array_values(array_unique(array_map('intval', array_merge([], ...array_map(static fn (array $l): array => $ledger->lotsOf($l['thing']), $lines)))))));
            $cutLine = static fn (array $l): bool => ($l['cuts'] ?? []) !== [] || (($l['pieces'] ?? 0) > 0 && ($l['piece'] ?? 0) > 0);
            $packs  = $this->packsOf(array_values(array_unique(array_column(array_filter($lines, $cutLine), 'thing'))));

            foreach ($lines as $line) {
                // D-1398: a strip counted in pins is picked as pieces, each cut whole from one strip lying at that place.
                if ($cutLine($line) && isset($packs[$line['thing']])) {
                    $cuts[] = $this->pickCut($line, $box, $packs[$line['thing']], $ledger, $bound, $own);

                    foreach ([['lot' => $cuts[array_key_last($cuts)]['lot'], 'take' => $cuts[array_key_last($cuts)]['take']], ...$cuts[array_key_last($cuts)]['more']] as $take) {
                        $moved[$take['lot']] = ($moved[$take['lot']] ?? 0.0) + $take['take'];
                    }

                    continue;
                }

                $left = $line['quantity'];
                $lots = $ledger->lotsOf($line['thing']);
                usort($lots, static fn (int $a, int $b): int => (int) isset($own[$b]) <=> (int) isset($own[$a]));
                $passed = 0;

                foreach ($lots as $lot) {
                    if (isset($locked[$lot])) {
                        $passed = $ledger->restAt($lot, $line['from']) > 0.000001 ? $lot : $passed;
                        continue;
                    }

                    $there = max(0.0, $ledger->restAt($lot, $line['from']) - ($others[$lot] ?? 0.0) - ($plain[$lot] ?? 0.0));

                    if ($left > 0.000001 && $there > 0.000001) {
                        $part        = min($there, $left);
                        $rows[]      = new TransferRow($lot, $line['from'], $box, DecimalText::stored($part));
                        $moved[$lot] = ($moved[$lot] ?? 0.0) + $part;
                        $plain[$lot] = ($plain[$lot] ?? 0.0) + $part;
                        $left       -= $part;
                    }
                }

                if ($left > 0.000001) {
                    throw $passed > 0 ? StockError::lotBlocked($passed) : StockError::notEnoughToPick($line['thing'], $line['from']);
                }
            }

            $deal = $cuts === [] ? 0 : $this->dealOf($this->modelWrite(($this->bookings($today))->cut($cuts, $reference, $title, [], __('Cut rest below 2 pins', 'taxmod-stock'))));

            if ($rows !== []) {
                // E2: a lot picked only from its free part leaves the reservation's pieces where they lie — not «reserved» for this move.
                $cutLots = array_flip(array_merge([], ...array_map(static fn (array $cut): array => [$cut['lot'], ...array_column($cut['more'], 'lot')], $cuts)));
                $deal    = $this->dealOf($this->modelWrite(($this->bookings($today))->transfer($rows, $title, $ledger, '', $this->reservedPlaces(), array_diff_key($bound, array_diff_key($plain, $cutLots)), $reference, $this->reservations())));
            }

            $redeem = [];
            $rests  = [];

            foreach ($this->reservationsOf([$reference])[$reference] ?? [] as $position) {
                $lot  = (int) $position['lot'];
                $take = min($moved[$lot] ?? 0.0, (float) $position['quantity']);

                if ($lot <= 0 || $take <= 0.000001) {
                    continue;
                }

                $redeem[]     = $position['line'];
                $moved[$lot] -= $take;

                // F58 (e2e 19.12.): part of a reservation picked into the box is redeemed by that part; the rest stays
                // reserved where it was taken, so the picked pieces count once — in the box.
                if ((float) $position['quantity'] - $take > 0.000001) {
                    $rests[] = new ReservationRow((int) $position['thing'], DecimalText::stored((float) $position['quantity'] - $take), $lot, (int) $position['position'] ?: null, (int) $position['place'] ?: null);
                }
            }

            if ($redeem !== []) {
                $this->releaseReservations($reference, $redeem, $today, $title);
            }

            if ($rests !== []) {
                $this->reserveRows($reference, '', $rests, $today, $title);
            }

            return $deal;
        });
    }

    /**
     * D-1398: for the picker — how many strips at each place cutting these pieces opens; a place they do not fit is left
     * out. Empty for a material not counted in pins.
     *
     * @param list<int> $places
     * @return array<int, int> place → strips opened
     */
    public function stripsToOpen(int $thing, array $places, int $pieces, int $piece): array
    {
        $pack = $this->packsOf([$thing])[$thing] ?? null;

        if ($pack === null || $pieces < 1 || $piece < 1) {
            return [];
        }

        $ledger = $this->ledger();
        $bound  = $this->boundLots();
        $out    = [];

        foreach ($places as $place) {
            try {
                $cut         = $this->pickCut(['thing' => $thing, 'from' => $place, 'quantity' => 0.0, 'pieces' => $pieces, 'piece' => $piece], 0, $pack, $ledger, $bound, []);
                $out[$place] = $cut['opened'];
            } catch (StockError) {
                continue;
            }
        }

        return $out;
    }

    /**
     * D-1535 (P1), for the staging's «Leisten zuschneiden»: at each place the one cut plan of all these pieces —
     * per strip opened its pins, whether it was whole, the pieces cut from it, its rest and its scrap. A place they do
     * not fit is left out; empty for a material not counted in pins. Read only.
     *
     * @param list<int>       $places
     * @param array<int, int> $cuts pins per piece → pieces
     * @return array<int, array{opened: int, strips: list<array{pins: int, whole: bool, cuts: array<int, int>, rest: int, scrap: int}>}>
     */
    public function pinCutPlans(int $thing, array $places, array $cuts): array
    {
        $pack = $this->packsOf([$thing])[$thing] ?? null;

        if ($pack === null || array_sum($cuts) < 1) {
            return [];
        }

        $ledger = $this->ledger();
        $bound  = $this->boundLots();
        $out    = [];

        foreach ($places as $place) {
            try {
                $cut = $this->pickCut(['thing' => $thing, 'from' => $place, 'quantity' => 0.0, 'cuts' => $cuts], 0, $pack, $ledger, $bound, []);
            } catch (StockError) {
                continue;
            }

            $rows   = $cut['rows'];
            $strips = [];

            foreach ($cut['plan'] as $use) {
                $pieces = [];

                foreach ($use['cuts'] as $columns => $count) {
                    $pieces[$columns * $rows] = $count;
                }

                $strips[] = ['pins' => $use['columns'] * $rows, 'whole' => $use['columns'] * $rows >= $pack->content, 'cuts' => $pieces, 'rest' => $use['rest'] * $rows, 'scrap' => $use['scrap'] * $rows];
            }

            $out[$place] = ['opened' => $cut['opened'], 'strips' => $strips];
        }

        return $out;
    }

    /**
     * D-1398: one pick line in pieces — the strips of this material lying free at its place (each lot's whole strips, its
     * pins beyond them as one rest strip), cut shortest first; the pieces' pins go into the box as one lot, what the strips
     * leave comes back where they lay, the loss per cut is used up.
     *
     * @param array{thing: int, from: int, quantity: float, pieces?: int, piece?: int, cuts?: array<int, int>} $line `cuts` = pins per piece → pieces (P1)
     * @param array<int, true> $bound
     * @param array<int, true> $own
     * @return array{lot: int, place: int, take: int, thing: int, pieces: int, into: int, name: string, value: array{amount: string, unit: string|null}|null, more: list<array{lot: int, place: int, take: int}>, rests: list<array{thing: string, quantity: int, name: string, place: int, value: array{amount: string, unit: string|null}|null}>, scrap: list<array{lot: int, place: int, pins: int}>, opened: int, plan: list<array<string, mixed>>, rows: int}
     */
    private function pickCut(array $line, int $box, Pack $pack, Ledger $ledger, array $bound, array $own): array
    {
        $thing = $line['thing'];
        $full  = $pack->content;
        $rows  = $this->stripFacts([$thing], $this->modelNodesOf([$thing]))['rows'][$thing] ?? 1;
        // D-1535 (P1): all piece lengths of this material in one plan; one length is the old line `pieces` × `piece`.
        $want  = $line['cuts'] ?? [(int) ($line['piece'] ?? 0) => (int) ($line['pieces'] ?? 0)];
        $demand = [];

        foreach ($want as $piece => $count) {
            if ($count < 1) {
                continue;
            }

            if ($piece < 1 || $piece > $full || $piece % $rows !== 0 || $full % $rows !== 0) {
                throw StockError::cutNotPossible((int) $piece, $full);
            }

            $demand[intdiv((int) $piece, $rows)] = (int) $count;
        }

        if ($demand === []) {
            throw StockError::cutNotPossible(0, $full);
        }

        $lots = $ledger->lotsOf($thing);
        usort($lots, static fn (int $a, int $b): int => (int) isset($own[$b]) <=> (int) isset($own[$a]));
        $loose  = $this->looseRestLots($lots);
        $strips = [];

        foreach ($lots as $lot) {
            // P3: a lot of loose rests is not cut by plan; he takes from it by hand.
            $pins = isset($bound[$lot]) || isset($loose[$lot]) ? 0.0 : $ledger->restAt($lot, $line['from']);
            $whole = (int) floor($pins / $full + 1e-9);

            for ($n = 0; $n < $whole; $n++) {
                $strips[$lot . ':' . $n] = intdiv($full, $rows);
            }

            $left = (int) round($pins - $whole * $full);

            if ($left >= $rows) {
                $strips[$lot . ':r'] = intdiv($left, $rows);
            }
        }

        $plan = StripCut::mixed($demand, $strips, $pack->lossPerCut, self::minRestColumns($rows));

        if ($plan->missing > 0 || $plan->uses === []) {
            throw StockError::notEnoughToPick($thing, $line['from']);
        }

        $values = $this->valuesPerPiece(array_values(array_unique(array_map(static fn (array $u): int => (int) explode(':', (string) $u['strip'])[0], $plan->uses))));
        $label  = $this->recordLabels([$thing])[$thing] ?? '#' . $thing;
        $takes  = [];
        $rests  = [];
        $scrap  = [];

        foreach ($plan->uses as $use) {
            $lot         = (int) explode(':', (string) $use['strip'])[0];
            $takes[$lot] = ['lot' => $lot, 'place' => $line['from'], 'take' => ($takes[$lot]['take'] ?? 0) + $use['columns'] * $rows];

            if ($use['rest'] > 0) {
                $rests[] = ['thing' => (string) $thing, 'quantity' => $use['rest'] * $rows, 'name' => sprintf('%s · Rest %d polig', $label, $use['rest'] * $rows), 'place' => $line['from'], 'value' => self::scaled($values[$lot] ?? null, 1.0)];
            }

            if ($use['scrap'] > 0) {
                $scrap[] = ['lot' => $lot, 'place' => $line['from'], 'pins' => $use['scrap'] * $rows];
            }
        }

        $first  = array_shift($takes);
        $pins   = 0;
        $shapes = [];

        foreach ($demand as $columns => $count) {
            $pins    += $count * $columns * $rows;
            $shapes[] = sprintf('%d × %d polig', $count, $columns * $rows);
        }

        return ['lot' => $first['lot'], 'place' => $first['place'], 'take' => $first['take'], 'thing' => $thing, 'pieces' => $pins, 'into' => $box,
            'name' => sprintf('%s · %s', $label, implode(', ', $shapes)), 'value' => self::scaled($values[$first['lot']] ?? null, 1.0), 'more' => array_values($takes), 'rests' => $rests, 'scrap' => $scrap, 'opened' => $plan->opened(intdiv($full, $rows)), 'plan' => $plan->uses, 'rows' => $rows];
    }

    /**
     * D-1535 (P3): the lots marked «Reste unsortiert» — loose old rests he counted roughly, which no cut plan
     * takes from; he takes from them by hand. None while the model has no such field.
     *
     * @param list<int> $lots
     * @return array<int, true>
     */
    private function looseRestLots(array $lots): array
    {
        $s = $this->structure();

        if ($lots === [] || ! $s->hasField('lot_loose_rests')) {
            return [];
        }

        // One read of the lot table, held for the request (CD-7).
        $table = $this->table('lot');
        $field = $s->field('lot_loose_rests');
        $out   = [];

        foreach ($lots as $lot) {
            if ((int) $table->first($lot, $field) === 1) {
                $out[$lot] = true;
            }
        }

        return $out;
    }

    /** D-1535 (P2): the shortest rest that goes back is 2 pins; a strip of R rows rests in whole columns. */
    private static function minRestColumns(int $rows): int
    {
        return intdiv(self::MIN_REST_PINS + max(1, $rows) - 1, max(1, $rows));
    }

    /**
     * D-1302: scrap from a build — taken like a build from the box and then the order's reservation, booked as «Defekt/
     * Ausschuss» with the order as Bezug and the reason as description. One Vorgang.
     *
     * @param array<int, float> $lines thing → pieces, each more than 0
     * @return int the Vorgang
     */
    public function bookScrap(int $reference, int $place, array $lines, string $reason, string $today, string $title): int
    {
        $s = $this->structureWithKinds();

        if (! $s->hasValue('kind_scrap')) {
            throw StockError::notConfigured('values.kind_scrap');
        }

        if ($reference <= 0) {
            throw StockError::noSubject();
        }

        if (! $this->table('location')->has($place)) {
            throw StockError::notALocation($place);
        }

        $lines = array_filter($lines, static fn (float $q): bool => $q > 0.0);
        $this->checkThings(array_keys($lines));
        $reserved = [];

        foreach ($this->reservationsOf([$reference])[$reference] as $position) {
            $reserved[$position['thing']][] = ['lot' => $position['lot'], 'quantity' => $position['quantity']];
        }

        $rows = BuildPlan::rows($this->ledger(), $place, $this->locationTree()->withAllBelow($place), $lines, [], $reserved);

        return $this->dealOf($this->modelWrite((new Bookings($s, $today, $this->quantityParts()))->build($rows, $reference, $title, $s->value('kind_scrap'), $reason)));
    }

    /**
     * D-1301 «Box leer räumen»: everything lying in the box and the places in it goes back where the order's pick list took
     * it from; a lot never picked goes to the place it came in, unless that is inside the box — then it stays. One Umbuchung.
     *
     * @return int the Vorgang
     */
    public function bookReturn(int $box, int $reference, string $today, string $title): int
    {
        if (! $this->table('location')->has($box)) {
            throw StockError::notALocation($box);
        }

        $ledger = $this->ledger();
        $rows   = $this->returnRows($box, $reference, $ledger);

        return $this->dealOf($this->modelWrite(($this->bookings($today))->transfer($rows, $title, $ledger, '', $this->reservedPlaces(), [], $reference, $this->reservations())));
    }

    /**
     * What {@see self::bookReturn()} would book, read only — for the window that shows each part with its target before the bulk
     * «Empty the container» books (stage 1.2, coordinator 22.12.: «ein Fenster je Teil zeigt den Zielort»).
     *
     * @return list<array{lot: int, name: string, quantity: float, from: string, to: string}>
     */
    public function returnPlan(int $box, int $reference): array
    {
        if (! $this->table('location')->has($box)) {
            throw StockError::notALocation($box);
        }

        $s      = $this->structure();
        $lots   = $this->table('lot');
        $places = $this->table('location');
        $name   = static fn (Table $t, int $id): string => (string) ($t->first($id, $s->field('label')) ?? '#' . $id);
        $out    = [];

        foreach ($this->returnRows($box, $reference, $this->ledger()) as $row) {
            $out[] = ['lot' => $row->lot, 'name' => $name($lots, $row->lot), 'quantity' => (float) $row->quantity, 'from' => $name($places, $row->from), 'to' => $name($places, $row->to)];
        }

        return $out;
    }

    /** @return list<TransferRow> each lot in the box (and the places in it) back where the pick took it from, else its home */
    private function returnRows(int $box, int $reference, Ledger $ledger): array
    {
        $inBox = array_flip($this->locationTree()->withAllBelow($box));
        $from  = $this->pickedFrom($reference);
        $rows  = [];

        foreach ($ledger->stockByPlace() as $lot => $at) {
            foreach (array_intersect_key($at, $inBox) as $place => $quantity) {
                $origin = $from[$lot] ?? $ledger->homeOf($lot);

                if ($origin > 0 && ! isset($inBox[$origin])) {
                    $rows[] = new TransferRow($lot, $place, $origin, DecimalText::stored($quantity));
                }
            }
        }

        return $rows;
    }

    /**
     * D-1528: takes back what a subject's picks brought into `$box` and still lies there — each lot to the place it was taken
     * from, one Umbuchung naming the subject. Other subjects' goods in the same box stay (unlike {@see self::bookReturn()}).
     *
     * @return int the Vorgang
     */
    public function bookUnpick(int $box, int $reference, string $today, string $title): int
    {
        if (! $this->table('location')->has($box)) {
            throw StockError::notALocation($box);
        }

        if ($reference <= 0) {
            throw StockError::noSubject();
        }

        $ledger = $this->ledger();
        $inBox  = array_flip($this->locationTree()->withAllBelow($box)) + [$box => true];
        $picked = $this->pickedInto($reference, $inBox);
        $rows   = [];

        foreach ($picked as $lot => $byPlace) {
            foreach ($byPlace as $place => $origins) {
                $left = min(array_sum($origins), $ledger->restAt($lot, $place));

                foreach ($origins as $origin => $quantity) {
                    $part = min($quantity, $left);

                    if ($part > 0.000001) {
                        $rows[] = new TransferRow($lot, $place, $origin, DecimalText::stored($part));
                        $left  -= $part;
                    }
                }
            }
        }

        if ($rows === []) {
            throw StockError::nothingToBook();
        }

        // D-1582: what leaves a reserved box ends its assignment there; the way back itself is not checked (D-1528).
        $bookings = $this->bookings($today);
        $changes  = $bookings->transfer($rows, $title, $ledger, '', null, [], $reference);
        $list     = $this->reservations();

        foreach ($list->endedBy($rows, $ledger, $this->reservedPlaces()) as $deal => $positions) {
            $changes = [...$changes, ...$bookings->cancelReservation($list->subjectOf($deal), $positions, $title, '')];
        }

        return $this->dealOf($this->modelWrite($changes));
    }

    /**
     * What the Umbuchungen naming `$reference` brought into these places, net of what they took out again.
     *
     * @param array<int, true> $into
     * @return array<int, array<int, array<int, float>>> lot → place in the box → origin → pieces
     */
    private function pickedInto(int $reference, array $into): array
    {
        $s = $this->structureWithKinds();

        if (! $s->hasField('transaction_reference') || ! $s->hasValue('kind_transfer')) {
            return [];
        }

        $deals = $this->table('transaction');
        $lines = $this->table('line');
        $out   = [];

        foreach ($deals->ids() as $deal) {
            if ((int) $deals->first($deal, $s->field('transaction_reference')) !== $reference || (int) $deals->first($deal, $s->field('transaction_kind')) !== $s->value('kind_transfer')) {
                continue;
            }

            $in   = [];
            $from = [];

            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $lot      = (int) $lines->first((int) $line, $s->field('line_lot'));
                $place    = (int) $lines->first((int) $line, $s->field('line_location'));
                $quantity = (float) ($lines->first((int) $line, $s->field('line_quantity')) ?? 0);

                if ($quantity > 0.0) {
                    $in[$lot][$place] = ($in[$lot][$place] ?? 0.0) + $quantity;
                } else {
                    $from[$lot][$place] = ($from[$lot][$place] ?? 0.0) - $quantity;
                }
            }

            foreach ($in as $lot => $places) {
                foreach ($places as $place => $quantity) {
                    $source = array_key_first(array_diff_key($from[$lot] ?? [], $into)) ?? array_key_first($from[$lot] ?? []);

                    if ($source === null) {
                        continue;
                    }

                    if (isset($into[$place]) && ! isset($into[$source])) {
                        $out[$lot][$place][$source] = ($out[$lot][$place][$source] ?? 0.0) + $quantity;
                    } elseif (! isset($into[$place]) && isset($into[$source])) {
                        // A pick taken back earlier: it leaves the box again.
                        $out[$lot][$source][$place] = ($out[$lot][$source][$place] ?? 0.0) - $quantity;
                    }
                }
            }
        }

        foreach ($out as $lot => $places) {
            foreach ($places as $place => $origins) {
                $out[$lot][$place] = array_filter($origins, static fn (float $q): bool => $q > 0.000001);
            }
        }

        return $out;
    }

    /** @return array<int, int> lot → the place the order's latest Umbuchung took it from */
    private function pickedFrom(int $reference): array
    {
        $s = $this->structureWithKinds();

        if ($reference <= 0 || ! $s->hasField('transaction_reference') || ! $s->hasValue('kind_transfer')) {
            return [];
        }

        $deals = $this->table('transaction');
        $lines = $this->table('line');
        $out   = [];

        foreach ($deals->ids() as $deal) {
            if ((int) $deals->first($deal, $s->field('transaction_reference')) !== $reference || (int) $deals->first($deal, $s->field('transaction_kind')) !== $s->value('kind_transfer')) {
                continue;
            }

            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                if ((float) ($lines->first((int) $line, $s->field('line_quantity')) ?? 0) < 0.0) {
                    $out[(int) $lines->first((int) $line, $s->field('line_lot'))] = (int) $lines->first((int) $line, $s->field('line_location'));
                }
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $answer the modeller's answer to a booking @return int the Vorgang it created */
    private function dealOf(array $answer): int
    {
        foreach ((array) ($answer['refs'] ?? []) as $ref => $id) {
            if (preg_match('/^v\d+$/', (string) $ref) === 1) {
                return (int) $id;
            }
        }

        throw StockError::nothingToBook();
    }

    /** @return array<int, array<int, array<int, float>>> thing → lot → place → pieces the receipts naming `$reference` brought in and still lie there */
    private function producedFor(int $reference): array
    {
        $s = $this->structure();

        if (! $s->hasField('transaction_reference')) {
            return [];
        }

        $ledger = $this->ledger();
        $stock  = $ledger->stockByPlace();
        $out    = [];

        foreach ($this->receivedFor($reference) as $lot) {
            $thing = $ledger->thingOf($lot);

            foreach ($thing === null ? [] : ($stock[$lot] ?? []) as $place => $quantity) {
                if ($quantity > 0.0) {
                    $out[$thing][$lot][$place] = $quantity;
                }
            }
        }

        return $out;
    }

    /**
     * Stefan 30.11. 20:31 «ich sehe nirgendwo, dass der Bestand Verbrauch gebucht wurde … es sollte hier ersichtlich sein»: the
     * Vorgänge naming `$reference`, oldest first, each with its date and what it moved per material. The Vorgänge are found by
     * their reference in one query where the modeller can (D-1195), else read whole.
     *
     * D-1615: a scrap («Defekt/Ausschuss») is its own kind with its reason, an Umbuchung naming the reference is «transfer»
     * (what it brought in), every Vorgang says whether a Storno took it back, and a scrap lists the Umbuchungen naming it
     * as their Bezug — its replacement — found in one more query for all scraps at once (CD-7).
     *
     * @return list<array{deal: int, date: string, kind: string, title: string, lines: array<int, float>, positions: list<int>, lots: list<int>, reason: string, cancelled: bool, replacements: list<array{deal: int, lines: array<int, float>, cancelled: bool}>}>
     *         kind: consumption | receipt | scrap | transfer; positions: the parts-list positions its lines name (D-1652);
     *         lots: D-1611, the lots its lines move — the production finds a scrapped board's Vorgang by it
     */
    public function bookingsOf(int $reference): array
    {
        $s = $this->structureWithKinds();

        if ($reference <= 0 || ! $s->hasField('transaction_reference')) {
            return [];
        }

        $scrap    = $s->hasValue('kind_scrap') ? $s->value('kind_scrap') : null;
        $transfer = $s->hasValue('kind_transfer') ? $s->value('kind_transfer') : null;
        [$deals, $lines, $thingOf] = $this->bookingsAbout($reference, $scrap, $transfer);
        $paired   = (new Storno($s))->pairedLines($lines);
        $naming   = fn (array $references): array => $this->modelReferrers($references, $s->field('transaction_reference'))
            ?? array_values(array_filter($deals->ids(), static fn (int $deal): bool => in_array((int) $deals->first($deal, $s->field('transaction_reference')), $references, true)));
        // Per Vorgang what it moved per material — for an Umbuchung only what it brought in — and whether a Storno took it back.
        $moved    = static function (int $deal, bool $inOnly) use ($deals, $lines, $thingOf, $paired, $s): array {
            $out  = [];
            $mine = array_map('intval', $deals->all($deal, $s->field('transaction_lines')));
            $at   = [];
            $lots = [];

            foreach ($mine as $line) {
                // D-1652: the parts-list position a refill's lines name.
                $position = $s->hasField('line_position') ? (int) ($lines->first($line, $s->field('line_position')) ?? 0) : 0;
                $position > 0 && $at[$position] = $position;

                $lot      = (int) ($lines->first($line, $s->field('line_lot')) ?? 0);
                $thing    = $thingOf($lot);
                $quantity = (float) ($lines->first($line, $s->field('line_quantity')) ?? 0);

                if ($thing > 0 && (! $inOnly || $quantity > 0.0)) {
                    $out[$thing] = ($out[$thing] ?? 0.0) + $quantity;
                    $lot > 0 && $lots[$lot] = $lot;
                }
            }

            return [$out, $mine !== [] && array_diff_key(array_flip($mine), $paired) === [], array_values($at), array_values($lots)];
        };
        $out      = [];

        foreach ($naming([$reference]) as $deal) {
            $deal = (int) $deal;
            $kind = (int) $deals->first($deal, $s->field('transaction_kind'));
            $word = match (true) {
                $scrap !== null && $kind === $scrap       => 'scrap',
                $s->isConsumption($kind)                  => 'consumption',
                $kind === $s->value('kind_receipt')       => 'receipt',
                $transfer !== null && $kind === $transfer => 'transfer',
                default                                   => '',
            };

            if ($word === '') {
                continue;
            }

            [$lineSums, $cancelled, $positions, $lots] = $moved($deal, $word === 'transfer');
            $out[] = ['deal' => $deal, 'date' => substr((string) ($deals->first($deal, $s->field('transaction_date')) ?? ''), 0, 10),
                'kind' => $word, 'title' => (string) ($deals->first($deal, $s->field('label')) ?? ''), 'lines' => $lineSums, 'positions' => $positions, 'lots' => $lots,
                'reason' => $word === 'scrap' && $s->hasField('description') ? (string) ($deals->first($deal, $s->field('description')) ?? '') : '',
                'cancelled' => $cancelled, 'replacements' => []];
        }

        $scraps = array_column(array_filter($out, static fn (array $b): bool => $b['kind'] === 'scrap'), 'deal');
        $by     = [];

        foreach ($scraps === [] || $transfer === null ? [] : $naming($scraps) as $deal) {
            $deal = (int) $deal;

            if ((int) $deals->first($deal, $s->field('transaction_kind')) === $transfer) {
                [$lineSums, $cancelled] = $moved($deal, true);
                $by[(int) $deals->first($deal, $s->field('transaction_reference'))][] = ['deal' => $deal, 'lines' => $lineSums, 'cancelled' => $cancelled];
            }
        }

        foreach ($out as $i => $b) {
            $out[$i]['replacements'] = $by[$b['deal']] ?? [];
        }

        usort($out, static fn (array $a, array $b): int => [$a['date'], $a['deal']] <=> [$b['date'], $b['deal']]);

        return $out;
    }

    /**
     * D-1644 S3: what {@see bookingsOf()} reads — the Vorgänge naming `$reference` and the Umbuchungen naming its scraps, their
     * lines with the Storno lines cancelling them, and the material of their lots — along the references. Profiled 03.12. on an
     * order page: its head built the whole book (≈ 58 000 rows). The whole books where they were read whole already, or the
     * modeller cannot follow references.
     *
     * @return array{0: Table, 1: Table, 2: \Closure(int): int} the Vorgänge, their lines, lot → material (0 for none)
     */
    private function bookingsAbout(int $reference, ?int $scrap, ?int $transfer): array
    {
        $s      = $this->structure();
        $direct = isset($this->tables[$s->node('line')]) ? null : $this->referringTo([$reference], 'transaction_reference', 'transaction');

        if ($direct === null) {
            $ledger = $this->ledger();

            return [$this->table('transaction'), $this->table('line'), static fn (int $lot): int => $ledger->thingOf($lot) ?? 0];
        }

        $first   = $this->recordsOf('transaction', $direct);
        $scraps  = $scrap === null ? [] : array_values(array_filter($direct, static fn (int $deal): bool => (int) $first->first($deal, $s->field('transaction_kind')) === $scrap));
        $more    = $scraps === [] || $transfer === null ? [] : ($this->referringTo($scraps, 'transaction_reference', 'transaction') ?? []);
        $deals   = $more === [] ? $first : $this->recordsOf('transaction', array_values(array_unique([...$direct, ...$more])));
        $lineIds = [];

        foreach ($deals->ids() as $deal) {
            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $lineIds[(int) $line] = true;
            }
        }

        $lines   = $this->withStornoLines($this->recordsOf('line', array_keys($lineIds)));
        $things  = $this->thingsOfLots(array_map(static fn (int $line): int => (int) $lines->first($line, $s->field('line_lot')), $lines->ids()));

        return [$deals, $lines, static fn (int $lot): int => $things[$lot] ?? 0];
    }

    /** @return list<int> the lots the receipts naming `$reference` brought in (D-1303, book_output), one read of the Vorgänge */
    private function receivedFor(int $reference): array
    {
        return $this->receivedForAll([$reference])[$reference];
    }

    /**
     * D-1433: per order, the lots its receipts brought in — all orders in one read of the Vorgänge (CD-7).
     *
     * @param list<int> $references
     * @return array<int, list<int>>
     */
    private function receivedForAll(array $references): array
    {
        $s   = $this->structure();
        $out = array_fill_keys($references, []);

        if (! $s->hasField('transaction_reference') || $references === []) {
            return $out;
        }

        [$deals, $lines] = $this->dealsNaming($references);

        foreach ($deals->ids() as $deal) {
            $reference = (int) $deals->first($deal, $s->field('transaction_reference'));

            if (! isset($out[$reference]) || (int) $deals->first($deal, $s->field('transaction_kind')) !== $s->value('kind_receipt')) {
                continue;
            }

            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $lot = (int) $lines->first((int) $line, $s->field('line_lot'));

                if ($lot > 0 && ! in_array($lot, $out[$reference], true)) {
                    $out[$reference][] = $lot;
                }
            }
        }

        return $out;
    }

    /**
     * D-1701: per lot the receipt line that brought it in for `$reference` and is not cancelled yet, with its quantity — the
     * line a take-back names as the one it cancels.
     *
     * @return array<int, array{line: int, quantity: float}>
     */
    private function outputLinesFor(int $reference): array
    {
        $s = $this->structure();

        if (! $s->hasField('transaction_reference') || ! $s->hasField('line_reverses')) {
            return [];
        }

        [$deals, $lines] = $this->dealsNaming([$reference]);
        $paired          = (new Storno($s))->pairedLines($lines);
        $out             = [];

        foreach ($deals->ids() as $deal) {
            if ((int) $deals->first($deal, $s->field('transaction_reference')) !== $reference || (int) $deals->first($deal, $s->field('transaction_kind')) !== $s->value('kind_receipt')) {
                continue;
            }

            foreach (array_map('intval', $deals->all($deal, $s->field('transaction_lines'))) as $line) {
                $lot      = (int) $lines->first($line, $s->field('line_lot'));
                $quantity = (float) $lines->first($line, $s->field('line_quantity'));

                if ($lot > 0 && $quantity > 0.0 && ! isset($paired[$line]) && ! isset($out[$lot])) {
                    $out[$lot] = ['line' => $line, 'quantity' => $quantity];
                }
            }
        }

        return $out;
    }

    /**
     * D-1701: a take-back row that empties a lot as its receipt line brought it in names that line («Storno von»); a part of a
     * lot stays a plain line, there is no half Storno.
     *
     * @param list<array{lot: int, place: int, quantity: float}>   $back
     * @param array<int, array{line: int, quantity: float}>        $received
     * @return list<array{lot: int, place: int, quantity: float, reverses?: int}>
     */
    private function asStorno(array $back, array $received): array
    {
        $taken = [];

        foreach ($back as $row) {
            $taken[$row['lot']] = ($taken[$row['lot']] ?? 0) + 1;
        }

        return array_map(static fn (array $row): array => $taken[$row['lot']] === 1 && isset($received[$row['lot']]) && abs($received[$row['lot']]['quantity'] - $row['quantity']) < 1e-9
            ? $row + ['reverses' => $received[$row['lot']]['line']] : $row, $back);
    }

    /** @var array<int, int>|null lot → the order whose receipt brought it in */
    private ?array $produced = null;

    /** @var array<int, int>|null lot → the Vorgang «Satz packen» that made it */
    private ?array $packed = null;

    /**
     * The lots a production brought in (D-1143: a receipt naming its order in «Bezug»), lot → order — read once per request
     * for all lots (CD-7). ⚠️ *Stefan 21.11. 15:08: «Bei den ISA-Risern steht auch Kauf, Inventur. Das müsste ja eigentlich
     * Produktion sein» — a lot without a purchase was called «Inventur» even when an order built it.*
     *
     * @return array<int, int>
     */
    public function producedLots(): array
    {
        if ($this->produced !== null) {
            return $this->produced;
        }

        $s = $this->structure();

        if (! $s->hasField('transaction_reference') || ! $s->hasValue('kind_receipt')) {
            return $this->produced = [];
        }

        $deals = $this->table('transaction');
        $lines = $this->table('line');
        $out   = [];

        foreach ($deals->ids() as $deal) {
            $reference = (int) $deals->first($deal, $s->field('transaction_reference'));

            if ($reference <= 0 || (int) $deals->first($deal, $s->field('transaction_kind')) !== $s->value('kind_receipt')) {
                continue;
            }

            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $lot = (int) $lines->first((int) $line, $s->field('line_lot'));
                $out[$lot] ??= $reference;
            }
        }

        unset($out[0]);

        return $this->produced = $out;
    }

    /**
     * Gesamttest 2.0 run 7 (B12): the lots a «Satz packen» made — lot → its Vorgang, so the origin says «Packed», not «Inventur».
     * Read from the booking: a consumption whose Bezug is the set material and whose one incoming line is a lot of that material.
     *
     * @return array<int, int>
     */
    public function packedLots(): array
    {
        if ($this->packed !== null) {
            return $this->packed;
        }

        $s = $this->structure();

        if (! $s->hasField('transaction_reference') || ! $s->hasValue('kind_consumption')) {
            return $this->packed = [];
        }

        $deals  = $this->table('transaction');
        $lines  = $this->table('line');
        $ledger = $this->ledger();
        $out    = [];

        foreach ($deals->ids() as $deal) {
            $reference = (int) $deals->first($deal, $s->field('transaction_reference'));

            if ($reference <= 0 || (int) $deals->first($deal, $s->field('transaction_kind')) !== $s->value('kind_consumption')) {
                continue;
            }

            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $lot = (int) $lines->first((int) $line, $s->field('line_lot'));

                if ($lot > 0 && (float) $lines->first((int) $line, $s->field('line_quantity')) > 0.0 && $ledger->thingOf($lot) === $reference) {
                    $out[$lot] ??= (int) $deal;
                }
            }
        }

        return $this->packed = $out;
    }

    /**
     * D-1419 for the production's step «Test»: the lots an order's receipts brought in, each with its material, the place
     * it lies at (0 when gone), its rest, and its state read from the same test report the block reads (D-1342):
     * blocked → untested; «funktioniert» → passed; «defekt» with nothing left → scrapped; another result → failed.
     *
     * @return array<int, array{thing: int, place: int, quantity: float, state: string, tested_on: string, note: string}>
     */
    public function testLots(int $reference): array
    {
        return $this->testLotsOf([$reference])[$reference];
    }

    /**
     * D-1433: {@see testLots()} for several orders at once — order → lot → the same row; one read of the Vorgänge, the
     * ledger and the blocks for all of them.
     *
     * @param list<int> $references
     * @return array<int, array<int, array{thing: int, place: int, quantity: float, state: string, tested_on: string, note: string}>>
     */
    public function testLotsOf(array $references): array
    {
        $s        = $this->structure();
        $received = $this->receivedForAll(array_values(array_unique($references)));
        $lots     = array_values(array_unique(array_merge([], ...array_values($received))));
        $ledger   = $this->ledgerOf($lots);
        $stock    = $ledger->stockByPlace();
        $table    = $this->recordsOf('lot', $lots);
        $blocked  = array_flip($this->blockedLots($lots));
        $read     = static fn (int $lot, string $key): string => $s->hasField($key) ? (string) ($table->first($lot, $s->field($key)) ?? '') : '';
        $all      = [];

        foreach ($received as $reference => $lots) {
            $out = [];

            foreach ($lots as $lot) {
                $condition = $read($lot, 'lot_condition');
                $rest      = $ledger->restOf($lot);
                $result    = TestResult::ofValue($s, $condition);
                $at        = array_keys(array_filter($stock[$lot] ?? [], static fn (float $q): bool => $q > 0.0));

                // Stefan 30.11.: a completion taken back («Zurück in Bau») leaves its untested boards empty — they are no boards of
                // the order any more. A tested one that left (sold, scrapped) stays.
                if ($result === null && $rest <= 0.0) {
                    continue;
                }

                $out[$lot] = [
                    'thing'     => (int) ($ledger->thingOf($lot) ?? 0),
                    'place'     => (int) ($at[0] ?? 0),
                    'quantity'  => $rest,
                    'state'     => match (true) {
                        isset($blocked[$lot])                                    => 'untested',
                        $result === TestResult::Ok                               => 'passed',
                        $result === TestResult::Defect && $rest <= 0.0           => 'scrapped',
                        $result !== null                                         => 'failed',
                        default                                                  => 'untested',
                    },
                    'tested_on' => substr($read($lot, 'lot_tested_on'), 0, 10),
                    'note'      => $read($lot, 'lot_test_note'),
                ];
            }

            $all[$reference] = $out;
        }

        return $all;
    }

    /** @return array<int, array<int, float>> thing → lot → pieces the Vorgänge naming `$reference` took, net of what came back */
    private function takenFor(int $reference): array
    {
        $s = $this->structureWithKinds();

        if (! $s->hasField('transaction_reference')) {
            return [];
        }

        $deals  = $this->table('transaction');
        $lines  = $this->table('line');
        $ledger = $this->ledger();
        $paired = (new Storno($s))->pairedLines($lines);
        $moves  = [];
        $ids    = $deals->ids();
        sort($ids);

        foreach ($ids as $deal) {
            if ((int) $deals->first($deal, $s->field('transaction_reference')) !== $reference || ! $s->isConsumption((int) $deals->first($deal, $s->field('transaction_kind')))) {
                continue;
            }

            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $lot   = (int) $lines->first((int) $line, $s->field('line_lot'));
                $thing = isset($paired[(int) $line]) ? null : $ledger->thingOf($lot);

                if ($thing !== null) {
                    $moves[] = ['thing' => $thing, 'lot' => $lot, 'quantity' => (float) ($lines->first((int) $line, $s->field('line_quantity')) ?? 0)];
                }
            }
        }

        return BuildPlan::taken($moves);
    }

    /**
     * D-1088: the purpose a consumption at `$place` is preselected with — the Bezug of the reserved area it lies in
     * (its project, else «Produktion»); null where the place is free.
     */
    public function purposeAt(int $place): ?Purpose
    {
        $reserved = $this->reservedPlaces();

        if ($place <= 0 || $reserved->reservingPlaceOf($place) === null) {
            return null;
        }

        $project = $reserved->subjectAt($place);

        return $project > 0 ? Purpose::subject($project) : Purpose::production();
    }

    /**
     * D-1168: the lots that still hold something, as a resend offers them — «Material · Datum · Rest n».
     *
     * @return array<int, string>
     */
    public function lotChoices(): array
    {
        $ledger = $this->ledger();
        $labels = $this->things()->all();
        $lots   = $this->table('lot');
        $date   = $this->structure()->field('lot_date');
        $out    = [];

        foreach (array_intersect_key($labels, array_flip($ledger->things())) as $thing => $label) {
            foreach ($ledger->lotsOf($thing) as $lot) {
                $rest = $ledger->restOf($lot);

                if ($rest > 0.0) {
                    // Live-Check 57: a lot without a date leaves the date out, not an empty «· ·».
                    $day       = ListPage::date(substr((string) $lots->first($lot, $date), 0, 10));
                    $out[$lot] = $label . ($day === '' ? '' : ' · ' . $day) . ' · ' . __('Rest', 'taxmod-stock') . ' ' . ListPage::number($rest);
                }
            }
        }

        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    /**
     * D-1168: goods sent a second time are a loss — a consumption from `$lot` with the sale as its Bezug (when the
     * structure knows sales) and the reason as its Grund. The same checks as any consumption (D-1088).
     */
    public function bookLoss(int $lot, string $quantity, int $sale, string $reason, string $today, string $title): int
    {
        $ledger = $this->ledger();
        $thing  = $ledger->thingOf($lot);

        if ($thing === null || $thing <= 0) {
            throw StockError::noLot(0);
        }

        // The piece went out: more than the lot holds cannot have gone.
        if ((float) \TaxmodStock\Core\Quantity::positive($quantity) > $ledger->restOf($lot)) {
            throw StockError::lossTooLarge($lot);
        }

        $known   = array_merge(...array_map('array_keys', array_values($this->purposes())));
        $purpose = $sale > 0 && in_array($sale, $known, true) ? Purpose::forSale($sale) : Purpose::none();

        // D-1297: the Ersatzversand books «Verlust/Schwund», named by the structure, never by its name.
        $s   = $this->structure();
        $art = $s->hasValue('kind_loss') && in_array($s->value('kind_loss'), $this->consumptionLeaves(), true) ? $s->value('kind_loss') : 0;
        if ($art === 0 && $this->consumptionLeaves() !== []) {
            throw StockError::notConfigured('values.kind_loss');
        }

        return $this->dealOf($this->bookConsumption($thing, $lot, $quantity, $purpose, $today, $title, null, $reason, $art));
    }

    /**
     * D-1260 for the sales module: the goods of a sale leave as one Vorgang «Verkauf» with the sale as Bezug. A lot a
     * reservation for this sale names gives first (D-1088); no lot gives more than it holds.
     *
     * @param array<int, string> $lines lot → quantity
     */
    public function bookSale(int $sale, array $lines, string $today, string $title, int $offer = 0): int
    {
        $this->guardUnblocked(array_keys($lines));

        $this->checkSale($sale);

        if ($offer > 0 && ! isset($this->offerIds()[$offer])) {
            throw StockError::noSubject();
        }

        // D-1720 (e2e Earth 06.12.): a sale that names no offer but sells lots exactly one offer's quota names comes from that quota.
        $offer = $offer > 0 ? $offer : $this->quotaOfferOf(array_keys($lines));

        [$rows, $quota] = $this->saleRows($sale, $lines, $offer);
        /* translators: %s: the sale's title */
        $quotaTitle = sprintf(__('Quota: %s', 'taxmod-stock'), $title);

        return $this->dealOf($this->modelWrite(($this->bookings($today))->sale($rows, $sale, $title, $quota, $quotaTitle)));
    }

    /**
     * The lines a sale's goods out takes, checked like every consumption (reservations, places, rests), and what it takes of an
     * offer's quota (D-1720) — shared by {@see bookSale()} and {@see rebookRecorded()}, so both check the same.
     *
     * @param array<int, string> $lines lot → quantity
     * @return array{0: list<array{lot: int, place: int|null, quantity: string}>, 1: array<string, mixed>}
     */
    private function saleRows(int $sale, array $lines, int $offer): array
    {
        $ledger   = $this->ledger();
        $reserved = $this->reservedPlaces();
        // D-1720: from an offer's quota the checks take what the offer holds as the sale's own; the Bezug stays the sale.
        $purpose  = Purpose::forSale($offer > 0 ? $offer : $sale);
        $rows     = [];
        // D-1720 (e2e Earth 06.12.): a sale from a quota takes the lots the offer holds, where they lie, before the lot the caller named.
        $picked   = $offer > 0 ? $this->quotaLines($offer, $lines, $ledger) : array_map(null, array_keys($lines), array_fill(0, count($lines), null), array_values($lines));
        $this->guardUnblocked(array_values(array_unique(array_column($picked, 0))));

        foreach ($picked as [$lot, $at, $quantity]) {
            if ($ledger->thingOf($lot) === null) {
                throw StockError::noLot(0);
            }

            if ((float) \TaxmodStock\Core\Quantity::positive($quantity) > $ledger->restOf($lot) + 1e-9) {
                throw StockError::saleTooLarge($lot);
            }

            $place = $at ?? $this->takenFrom($lot, $ledger, $reserved, $purpose);
            $reserved->checkConsumption($place ?? $ledger->homeOf($lot), $purpose);
            $this->reservations()->checkConsumption($lot, $quantity, $place ?? $ledger->homeOf($lot), $purpose, $ledger, $reserved);
            $rows[] = ['lot' => $lot, 'place' => $place, 'quantity' => $quantity];
        }

        $sold = [];

        foreach ($rows as $row) {
            $sold[$row['lot']] = DecimalText::stored((float) ($sold[$row['lot']] ?? 0) + (float) \TaxmodStock\Core\Quantity::positive($row['quantity']));
        }

        $quota = $offer > 0 ? $this->reservations()->quotaTaken($offer, $sold, $ledger) : [];

        return [$rows, $quota];
    }

    /**
     * Stefan 20.12.2026 «eine Aufräummöglichkeit … nach diesen manuell eingebuchten Beständen schauen»: the recordings
     * («Nacherfassung», D-1260) of sales that still stand — a lot whose receipt names a sale, with the goods out that took it.
     * Read once, in three tables (CD-7).
     *
     * @return list<array{lot: int, sale: int, thing: int, quantity: float, receipt: int, out: int, place: int|null}> lines by id
     */
    public function recordedLots(): array
    {
        $s = $this->structure();

        if (! $s->hasNode('sale') || ! $s->hasValue('kind_sale') || ! $s->hasField('transaction_reference') || ! $s->hasField('line_reverses')) {
            return [];
        }

        $sales  = $this->labels('sale');
        $deals  = $this->table('transaction');
        $lines  = $this->table('line');
        $paired = (new Storno($s))->pairedLines($lines);
        $where  = $s->hasField('line_location') ? $s->field('line_location') : null;
        $ledger = $this->ledger();
        $in     = [];
        $out    = [];

        foreach ($deals->ids() as $deal) {
            $sale = (int) $deals->first($deal, $s->field('transaction_reference'));
            $kind = (int) $deals->first($deal, $s->field('transaction_kind'));

            if (! isset($sales[$sale]) || ($kind !== $s->value('kind_receipt') && $kind !== $s->value('kind_sale'))) {
                continue;
            }

            foreach (array_map('intval', $deals->all($deal, $s->field('transaction_lines'))) as $line) {
                $quantity = (float) $lines->first($line, $s->field('line_quantity'));

                if (isset($paired[$line]) || ($kind === $s->value('kind_receipt') ? $quantity <= 1e-9 : $quantity >= -1e-9)) {
                    continue;
                }

                $lot = (int) $lines->first($line, $s->field('line_lot'));
                $row = ['line' => $line, 'sale' => $sale, 'quantity' => abs($quantity), 'place' => $where === null ? null : ((int) $lines->first($line, $where) ?: null)];

                if ($kind === $s->value('kind_receipt')) {
                    $in[$lot] = $row;
                } else {
                    $out[$lot][$sale] ??= $row;
                }
            }
        }

        $found = [];

        foreach ($in as $lot => $receipt) {
            $sold = $out[$lot][$receipt['sale']] ?? null;

            if ($sold !== null) {
                $found[] = ['lot' => $lot, 'sale' => $receipt['sale'], 'thing' => (int) $ledger->thingOf($lot), 'quantity' => $receipt['quantity'],
                    'receipt' => $receipt['line'], 'out' => $sold['line'], 'place' => $receipt['place']];
            }
        }

        return $found;
    }

    /**
     * Stefan 20.12.2026: a recorded sale gets real stock — in one act the recording is taken back (its receipt and its goods
     * out, each by Storno) and the same pieces leave `$to` as «Verkauf» of the same sale, checked like any sale. Every place
     * that assigns stock to a recorded sale calls this, nothing books it twice («kapseln … nicht doppelt implementieren»).
     * Answers the new goods out.
     */
    public function rebookRecorded(int $lot, int $to, string $now, string $who): int
    {
        $recorded = array_values(array_filter($this->recordedLots(), static fn (array $r): bool => $r['lot'] === $lot))[0] ?? throw StockError::notRecorded($lot);
        $ledger   = $this->ledger();
        $others   = array_column($this->recordedLots(), 'lot');

        if ($to === $lot || in_array($to, $others, true) || $ledger->thingOf($to) !== $recorded['thing'] || $ledger->restOf($to) + 1e-9 < $recorded['quantity']) {
            throw StockError::notForRecorded($to);
        }

        $amount  = DecimalText::stored($recorded['quantity']);
        [$rows]  = $this->saleRows($recorded['sale'], [$to => $amount], 0);
        /* translators: %s: record id of the sale */
        $title   = sprintf(__('Stock assigned to sale #%s', 'taxmod-stock'), $recorded['sale']);
        $book    = $this->bookings(substr($now, 0, 10));
        $changes = [
            ...$book->cancelRecording(
                [['lot' => $lot, 'place' => $recorded['place'], 'quantity' => '-' . $amount, 'reverses' => $recorded['receipt']]],
                [['lot' => $lot, 'place' => $recorded['place'], 'quantity' => $amount, 'reverses' => $recorded['out']]],
                $recorded['sale'], $title, $who . ', ' . $now),
            ...$book->sale($rows, $recorded['sale'], $title),
        ];

        $deals = array_filter((array) ($this->modelWrite($changes)['refs'] ?? []), static fn (string $ref): bool => preg_match('/^v\d+$/', $ref) === 1, ARRAY_FILTER_USE_KEY);

        // The goods out is the act's last Vorgang, after the two Stornos.
        uksort($deals, static fn (string $a, string $b): int => (int) substr($a, 1) <=> (int) substr($b, 1));

        return $deals === [] ? throw StockError::nothingToBook() : (int) end($deals);
    }

    /**
     * D-1260: an old sale without stock — a lot «Nacherfassung» on the day of the sale, out again at once as «Verkauf», in
     * one act. The place: the one given, else the material's own, its group's (D-1259), else the one for purchases without
     * material; none of them refuses, no place is made up. Answers the new lot.
     */
    public function bookBackfill(int $thing, string $quantity, int $sale, string $today, ?string $value, int $place, string $title): int
    {
        $this->checkSale($sale);
        $this->checkThings([$thing]);
        $place = $this->backfillPlace($thing, $place);
        /* translators: %s: the material backfilled */
        $name   = sprintf(__('Late recording: %s', 'taxmod-stock'), $this->recordLabels([$thing])[$thing] ?? '#' . $thing);
        $answer = $this->modelWrite(($this->bookings($today))->backfill($name, $thing, $quantity, $value, $place, $sale, $title));

        foreach ((array) ($answer['refs'] ?? []) as $ref => $id) {
            if (preg_match('/^l\d+$/', (string) $ref) === 1) {
                return (int) $id;
            }
        }

        throw StockError::nothingToBook();
    }

    /**
     * D-1328: kind and poles of some strips, in two reads (the things, then their unit values). null without the
     * modeller's narrow read.
     *
     * @param list<int>       $ids
     * @param array<int, int> $nodes thing → node
     * @return array{kinds: array<int, string|null>, loose: array<int, string|null>, poles: array<int, int>, rows: array<int, int>, things: Table, values: Table, contact: array<int, mixed>}|null
     */
    private function stripFacts(array $ids, array $nodes): ?array
    {
        $s      = $this->structure();
        $things = $ids === [] ? new Table([]) : $this->modelRecords($ids);

        if ($things === null) {
            return null;
        }

        $field = static fn (string $key): int => $s->hasField($key) ? $s->field($key) : 0;
        $unit  = [$field('connector_poles'), $field('connector_rows'), $field('connector_pitch')];
        $parts = [];

        foreach ($ids as $thing) {
            foreach ($unit as $relation) {
                $part = $relation > 0 ? (int) $things->first($thing, $relation) : 0;

                if ($part > 0) {
                    $parts[] = $part;
                }
            }
        }

        $values    = $parts === [] ? new Table([]) : ($this->modelRecords(array_values(array_unique($parts))) ?? new Table([]));
        $canonical = static function (int $relation, int $thing) use ($things, $values): ?string {
            $part = $relation > 0 ? (int) $things->first($thing, $relation) : 0;

            if ($part === 0) {
                return null;
            }

            $all = $values->valuesOf($part);
            ksort($all);

            return (string) wp_json_encode($all);
        };
        $kinds   = [];
        $loose   = [];
        $poles   = [];
        $rows    = [];
        $contact = [];

        foreach ($ids as $thing) {
            $form          = $field('thing_form') > 0 ? $things->first($thing, $field('thing_form')) : null;
            $rowPart       = $field('connector_rows') > 0 ? (int) $things->first($thing, $field('connector_rows')) : 0;
            // D-1327: no rows given is one row.
            $rows[$thing]  = $rowPart > 0 ? max(1, (int) round((float) $values->first($rowPart, $s->field('money_amount')))) : 1;
            $kinds[$thing] = CutSources::kindOf($nodes[$thing] ?? 0, $canonical($field('connector_rows'), $thing), $canonical($field('connector_pitch'), $thing), $things->first($thing, $field('connector_orientation')), $form);
            // D-1724: the same kind but for the rows — 2×N from 2 × 1×N.
            $loose[$thing] = CutSources::kindOf($nodes[$thing] ?? 0, null, $canonical($field('connector_pitch'), $thing), $things->first($thing, $field('connector_orientation')), $form);
            $part          = (int) $things->first($thing, $field('connector_poles'));
            $poles[$thing] = $part > 0 ? (int) round((float) $values->first($part, $s->field('money_amount'))) : 0;
            // D-1535 (P4): the «Kontaktart», none where the strip has none.
            $contact[$thing] = $field('connector_contact') > 0 ? $things->first($thing, $field('connector_contact')) : null;
        }

        return ['kinds' => $kinds, 'loose' => $loose, 'poles' => $poles, 'rows' => $rows, 'things' => $things, 'values' => $values, 'contact' => $contact];
    }

    /**
     * D-1535 (P4): plain strip → its round-contact counterpart (RoundContact), all strips of their nodes read once (CD-7).
     * Without «Kontaktart» or «Rundkontakt» in the structure, none.
     *
     * @param list<int> $things
     * @return array<int, int>
     */
    public function roundCounterparts(array $things): array
    {
        $s = $this->structure();

        if ($things === [] || ! $s->hasField('connector_contact') || ! $s->hasValue('contact_round') || ! $s->hasField('connector_poles')) {
            return [];
        }

        $nodes = $this->modelNodesOf($things);
        $all   = $things;

        foreach (array_unique(array_values($nodes)) as $node) {
            $all = [...$all, ...$this->modelTable($node)->ids()];
        }

        $all   = array_values(array_unique($all));
        $facts = $this->stripFacts($all, $nodes + $this->modelNodesOf(array_values(array_diff($all, $things))));

        return $facts === null ? [] : RoundContact::counterparts($things, $facts['kinds'], $facts['poles'], $facts['contact'], (string) $s->value('contact_round'));
    }

    /**
     * D-1328 (D9): the longer strips of the same kind a missing strip can be cut from, for all missing things in one
     * read (CD-7). Without the connector fields in the structure, or without the modeller's narrow read, none.
     *
     * @param array<int, float> $wanted thing → missing pieces
     * @return array<int, list<array{thing: int, pins: int, lot: int, place: int, left: float}>>
     */
    public function cutSources(array $wanted, int $except = 0): array
    {
        $s = $this->structure();

        if ($wanted === [] || ! $s->hasField('connector_poles') || ! $s->hasField('connector_pitch') || ! $s->hasField('connector_orientation')) {
            return [];
        }

        $ledger = $this->ledger();
        $stock  = [];

        foreach ($ledger->stockByPlace() as $lot => $places) {
            $thing = $ledger->thingOf($lot);

            if ($thing !== null) {
                $stock[$thing][$lot] = $places;
            }
        }

        $nodes  = $this->modelNodesOf(array_values(array_unique([...array_keys($wanted), ...array_keys($stock)])));
        $wanted = array_filter($wanted, static fn (int $thing): bool => ($nodes[$thing] ?? 0) > 0, ARRAY_FILTER_USE_KEY);
        $wantedNodes = array_flip(array_map(static fn (int $thing): int => $nodes[$thing], array_keys($wanted)));
        $stock  = array_filter($stock, static fn (int $thing): bool => isset($wantedNodes[$nodes[$thing] ?? 0]), ARRAY_FILTER_USE_KEY);
        $facts = $this->stripFacts(array_values(array_unique([...array_keys($wanted), ...array_keys($stock)])), $nodes);

        if ($facts === null) {
            return [];
        }

        // E33: the loss per cut of each source, as bookCut() reckons it, so `gives` matches what the cut will take.
        $loss = $this->cutLossesOf(array_keys($stock));

        return (new CutSources($facts['kinds'], $facts['poles'], $facts['contact'], $facts['rows'], $facts['loose']))->for($wanted, $stock, $except, $loss);
    }

    /**
     * D-1328 (D9): books the cuts of a build order in one Vorgang — the long strips leave, the pieces come into the box,
     * what is left stays as shorter strips. A rest strip of a length no material has yet becomes a copy of the long
     * strip's material with its poles changed.
     *
     * D-1724: a piece of more rows may be cut from single strips of its kind (2×4 from 1×40: 2 × 1×4 per piece).
     *
     * @param list<array{from: int, thing: int, pieces: int}> $cuts
     * @param list<array{thing: int, quantity: int, lot: int}>|null $pieces filled: per cut, the material, pieces and lot that came into `$into`
     * @return int the Vorgang
     */
    public function bookCut(int $reference, int $into, array $cuts, string $today, string $title, ?array &$pieces = null): int
    {
        $s = $this->structure();

        if ($cuts === [] || ! $s->hasField('connector_poles')) {
            throw StockError::nothingToBook();
        }

        if (! $this->table('location')->has($into)) {
            throw StockError::notALocation($into);
        }

        $ledger  = $this->ledger();
        $sources = [];

        foreach ($cuts as $cut) {
            $sources[$cut['from']] = $ledger->thingOf($cut['from']) ?? throw StockError::cutNoLot($cut['from']);
        }

        [$facts, $byKind] = $this->stripsOfKind(array_values(array_unique([...array_values($sources), ...array_column($cuts, 'thing')])));

        $lager   = $this->table('lager');
        $known   = $this->things();
        $prelude = [];
        $rows    = [];
        $made    = [];
        $label   = static fn (int $thing): string => (string) ($facts['things']->first($thing, $s->field('label')) ?? '#' . $thing);

        foreach ($cuts as $i => $cut) {
            $source = $sources[$cut['from']];
            $kind   = $facts['kinds'][$source] ?? null;
            $over   = max(1, $facts['rows'][$cut['thing']] ?? 1);
            // D-1724: a piece of more rows from single strips of its kind — each piece is that many single pieces.
            $single = $kind !== null && $kind !== ($facts['kinds'][$cut['thing']] ?? null) && $over > 1 && ($facts['rows'][$source] ?? 1) === 1
                && ($facts['poles'][$cut['thing']] ?? 0) % $over === 0 && ($facts['loose'][$source] ?? null) === ($facts['loose'][$cut['thing']] ?? null);

            // D-1724 (e2e 06.12.): the same «Kontaktart» too; a Rundkontakt strip is never cut for another.
            // Stefan 28.12.: a piece naming no «Kontaktart» takes any; it is then cut as the length of the source's kind.
            if ($kind === null || (! $single && $kind !== ($facts['kinds'][$cut['thing']] ?? null)) || ! CutSources::contactFits($facts['contact'][$cut['thing']] ?? null, $facts['contact'][$source] ?? null)) {
                throw StockError::cutNotPossible($facts['poles'][$cut['thing']] ?? 0, $facts['poles'][$source] ?? 0);
            }

            $record = $known->lagerOf($source);
            $pack   = Pack::of($s, $lager, $record);
            $loss   = $this->cutLossesOf([$source])[$source];
            if ($pack !== null) {
                if ($single) {
                    throw StockError::cutNotPossible($facts['poles'][$cut['thing']] ?? 0, $facts['poles'][$source] ?? 0);
                }

                $rows[]   = $this->pinCut($cut, $source, $into, $facts, $loss, $label, $ledger);
                $made[$i] = ['thing' => (string) $cut['thing'], 'quantity' => $cut['pieces']];
                continue;
            }

            $columns = intdiv($facts['poles'][$cut['thing']] ?? 0, $over);
            // Stefan 28.12.: a generic piece (no «Kontaktart») cut from a strip that names one becomes that strip's length — the
            // Federkontakt 1×10 from a Federkontakt 1×40 —, so the box holds what really lies there; the position keeps its line.
            $generic = ! $single && CutSources::lengthKey(null, $facts['contact'][$cut['thing']] ?? null) !== CutSources::lengthKey(null, $facts['contact'][$source] ?? null);
            $piece   = $single || $generic
                ? $this->lengthThing($source, $single ? $columns : (int) ($facts['poles'][$cut['thing']] ?? 0), $facts, $byKind, $prelude, sprintf('Abgelängt aus «%s», %d polig.', $label($source), $single ? $columns : (int) ($facts['poles'][$cut['thing']] ?? 0)))
                : (string) $cut['thing'];
            $count   = $single ? $cut['pieces'] * $over : $cut['pieces'];
            $plan    = CutPlan::of($count, $single ? $columns : $facts['poles'][$cut['thing']], $facts['poles'][$source], $loss);
            $places = array_filter($ledger->placesOf($cut['from']), static fn (float $q, int $place): bool => $place !== $into && $q > 0, ARRAY_FILTER_USE_BOTH);
            arsort($places);
            $place  = (int) array_key_first($places);

            if ($place === 0 || $places[$place] + 1e-9 < $plan->strips) {
                throw StockError::cutTooShort($cut['from'], $plan->strips);
            }

            $rests = [];
            // D-1398: the strip's value per pin goes with what is cut from it — pieces and rests alike.
            $perStrip = $this->valuesPerPiece([$cut['from']])[$cut['from']] ?? null;
            $perPin   = $perStrip === null ? null : ['amount' => $perStrip['amount'] / max(1, $facts['poles'][$source]), 'unit' => $perStrip['unit']];

            // e2e 06.12.: its own name — `$count` (the pieces) must not be overwritten by a rest's number of strips.
            foreach ($plan->rests as $poles => $restStrips) {
                $rests[] = ['thing' => $this->lengthThing($source, $poles, $facts, $byKind, $prelude, sprintf('Rest aus dem Ablängen von «%s», %d polig.', $label($source), $poles)), 'quantity' => $restStrips, 'name' => sprintf('%s · Rest %d polig', $label($source), $poles), 'value' => self::scaled($perPin, (float) $poles)];
            }

            $rows[]   = ['lot' => $cut['from'], 'place' => $place, 'take' => $plan->strips, 'thing' => $piece, 'pieces' => $count, 'into' => $into,
                'name' => $single || $generic ? sprintf('%s · %d polig', $label($source), $single ? $columns : (int) ($facts['poles'][$cut['thing']] ?? 0)) : $label($cut['thing']), 'value' => self::scaled($perPin, (float) ($single ? $columns : $facts['poles'][$cut['thing']])), 'rests' => $rests];
            $made[$i] = ['thing' => $piece, 'quantity' => $count];
        }

        $book   = $this->bookings($today);
        $answer = $this->modelWrite($book->cut($rows, $reference, $title, $prelude, __('Cut rest below 2 pins', 'taxmod-stock')));
        $refs   = (array) ($answer['refs'] ?? []);
        $id     = static fn (string $ref): int => str_starts_with($ref, '@') ? (int) ($refs[substr($ref, 1)] ?? 0) : (int) $ref;
        $pieces = [];

        // What came into the box per cut, and its lot — a length written ahead of the booking by its ref (D-1724: the caller
        // reserves that lot, so no read of the ledger written a moment ago is needed).
        foreach (array_values($made) as $i => $m) {
            $pieces[] = ['thing' => $id($m['thing']), 'quantity' => $m['quantity'], 'lot' => $id((string) ($book->cutLots[$i] ?? ''))];
        }

        // A new length's ref the answer does not name: its material read back from the lot it came into.
        $unknown = array_values(array_filter(array_column(array_filter($pieces, static fn (array $p): bool => $p['thing'] === 0), 'lot')));
        $lots    = $unknown === [] ? null : $this->modelRecords($unknown);

        foreach ($pieces as $i => $p) {
            if ($p['thing'] === 0 && $p['lot'] > 0 && $lots !== null) {
                $pieces[$i]['thing'] = (int) $lots->first($p['lot'], $s->field('lot_thing'));
            }
        }

        return $this->dealOf($answer);
    }

    /**
     * D-1596: «Zerlegen» — `$strips` strips of a lot at one place, each split by hand into the same pieces (columns, in
     * cut order); every length is a material of its own (found among the strips of the same kind, else copied from the
     * strip with its number of poles changed), the rest behind the last cut too. One Vorgang at the same place, the
     * material as its Bezug.
     *
     * ⚠️ *INFERRED: the strip is counted in whole strips, so the loss per cut and the extra loss he enters cost no stock
     * of their own; they are written into the Vorgang's description.*
     *
     * @param list<int> $pattern pieces in columns, in the order they are cut
     * @return int the Vorgang
     */
    public function splitStrips(int $lot, int $place, array $pattern, int $strips, int $extraLoss, string $today, string $title): int
    {
        $s = $this->structure();

        if ($strips < 1 || ! $s->hasField('connector_poles')) {
            throw StockError::nothingToBook();
        }

        $ledger = $this->ledger();
        $source = $ledger->thingOf($lot) ?? throw StockError::cutNoLot($lot);

        if ((float) ($ledger->placesOf($lot)[$place] ?? 0.0) + 1e-9 < $strips) {
            throw StockError::cutTooShort($lot, $strips);
        }

        if (! $this->splitBy($source)) {
            throw StockError::cutNotPossible(0, 0);
        }

        [$facts, $byKind] = $this->stripsOfKind([$source]);
        $poles = $facts['poles'][$source] ?? 0;
        $rows  = $facts['rows'][$source] ?? 1;

        if (($facts['kinds'][$source] ?? null) === null || $poles < 2 || $poles % $rows !== 0) {
            throw StockError::cutNotPossible(0, $poles);
        }

        $split    = StripSplit::of(intdiv($poles, $rows), $pattern, $this->cutLossOf($source), self::minRestColumns($rows));
        $perStrip = $this->valuesPerPiece([$lot])[$lot] ?? null;
        $perPin   = $perStrip === null ? null : ['amount' => $perStrip['amount'] / $poles, 'unit' => $perStrip['unit']];
        $name     = (string) ($facts['things']->first($source, $s->field('label')) ?? '#' . $source);
        $prelude  = [];
        $out      = [];

        foreach ($split->pieces as $columns => $count) {
            $pins  = $columns * $rows;
            $out[] = ['thing' => $this->lengthThing($source, $pins, $facts, $byKind, $prelude, sprintf('Zerlegt aus «%s», %d polig.', $name, $pins)),
                'quantity' => $count * $strips, 'name' => sprintf('%s · %d polig', $name, $pins), 'value' => self::scaled($perPin, (float) $pins), 'place' => $place];
        }

        $first = array_shift($out);
        $loss  = $split->scrap * $rows * $strips + max(0, $extraLoss);
        $note  = sprintf(
            /* translators: 1: strips, 2: the pieces of one strip, 3: pins lost */
            __('Split: %1$d × (%2$s); loss %3$d pins.', 'taxmod-stock'),
            $strips,
            implode(' + ', array_map(static fn (int $columns): string => ($rows > 1 ? $rows . '×' : '') . $columns, $pattern)),
            $loss
        );

        return $this->dealOf($this->modelWrite(($this->bookings($today))->cut(
            [['lot' => $lot, 'place' => $place, 'take' => $strips, 'thing' => $first['thing'], 'pieces' => $first['quantity'], 'into' => $place, 'name' => $first['name'], 'value' => $first['value'], 'rests' => $out]],
            $source,
            $title,
            $prelude,
            '',
            $note
        )));
    }

    /**
     * Plan 1.2 «Vereinzeln» (provisional; Idealbild «Sortimentskasten auflösen»): `$sets` of a set or kit lot at one place
     * are taken apart into their content (D-1381 «Set-Inhalt», or the revision of a kit) — one Vorgang, the parts as new lots
     * at the same place with the source's Bestellposition as Herkunft. The value of a set is split evenly over its pieces
     * (D-1381 «Gesamt ÷ Teile»).
     *
     * @return int the Vorgang
     */
    public function separateLot(int $lot, int $place, int $sets, string $today, string $title = ''): int
    {
        $s      = $this->structure();
        $ledger = $this->ledger();
        $source = $ledger->thingOf($lot) ?? throw StockError::cutNoLot($lot);
        $kit    = $this->kitOf($source);

        if ($sets < 1 || $kit === null || $kit['content'] === []) {
            throw StockError::nothingToBook();
        }

        if ((float) ($ledger->placesOf($lot)[$place] ?? 0.0) + 1e-9 < $sets) {
            throw StockError::cutTooShort($lot, $sets);
        }

        $things   = $this->things();
        $perSet   = $this->valuesPerPiece([$lot])[$lot] ?? null;
        $pieces   = array_sum($kit['content']);
        $perPiece = $perSet === null || $pieces <= 0.0 ? null : ['amount' => $perSet['amount'] / $pieces, 'unit' => $perSet['unit']];
        $purchase = $s->hasField('lot_purchase') ? (int) ($this->table('lot')->first($lot, $s->field('lot_purchase')) ?? 0) : 0;
        $name     = $things->word($source);
        $parts    = [];

        foreach ($kit['content'] as $thing => $quantity) {
            $parts[] = ['thing' => $thing, 'quantity' => $quantity * $sets, 'name' => $things->word($thing), 'value' => self::scaled($perPiece, 1.0)];
        }

        /* translators: 1: sets, 2: the set material, 3: the lot */
        $note  = sprintf(__('Separated: %1$d × «%2$s» from lot #%3$d.', 'taxmod-stock'), $sets, $name, $lot);
        $title = trim($title) !== '' ? trim($title) : sprintf(/* translators: %s: the set material */ __('Separation %s', 'taxmod-stock'), $name);

        return $this->dealOf($this->modelWrite(($this->bookings($today))->separate($lot, $place, (float) $sets, $purchase > 0 ? $purchase : null, $parts, $source, $title, $note)));
    }

    /**
     * Plan 2.0 B12 «Satz packen» (provisional): `$sets` sets of a set or kit material packed at one place from what lies free
     * there — per part its target from «Set-Inhalt» or the kit's revision, oldest lot first; what reservations name stays.
     * One Vorgang: the parts out, one new lot of the set in at the same place, worth what its parts were worth.
     *
     * @return int the Vorgang
     */
    public function packSet(int $set, int $sets, int $place, string $today, string $title = ''): int
    {
        $kit = $this->kitOf($set);

        if ($sets < 1 || $place <= 0 || $kit === null || $kit['content'] === []) {
            throw StockError::nothingToBook();
        }

        $ledger = $this->ledger();
        $named  = $this->reservations()->boundLots();
        $takes  = [];

        foreach ($kit['content'] as $thing => $each) {
            $needed = $each * $sets;
            $lots   = $ledger->lotsOf($thing);
            sort($lots);

            foreach ($lots as $lot) {
                $there = (float) ($ledger->placesOf($lot)[$place] ?? 0.0);
                $free  = max(0.0, $there - (float) ($named[$lot] ?? 0.0));
                $take  = min($free, $needed);

                if ($take > 1e-9) {
                    $takes[] = ['lot' => $lot, 'take' => $take];
                    $needed -= $take;
                }

                if ($needed <= 1e-9) {
                    break;
                }
            }

            if ($needed > 1e-9) {
                // Gesamttest 2.0 run 7: the refusal names the part and the place, not their ids.
                throw StockError::notEnoughToPack($thing, $place, $this->things()->word($thing), $this->places()[$place] ?? '#' . $place);
            }
        }

        // The set is worth what its parts were worth — known only when every part carries a value in one unit.
        $values = $this->valuesPerPiece(array_column($takes, 'lot'));
        $units  = array_unique(array_map(static fn (array $v): ?string => $v['unit'], $values));
        $value  = count($values) === count(array_unique(array_column($takes, 'lot'))) && count($units) === 1
            ? self::scaled(['amount' => array_sum(array_map(static fn (array $t): float => $values[$t['lot']]['amount'] * $t['take'], $takes)), 'unit' => reset($units)], 1.0 / $sets)
            : null;

        $name  = $this->things()->word($set);
        /* translators: 1: sets, 2: the set material */
        $note  = sprintf(__('Packed: %1$d × «%2$s» from its parts.', 'taxmod-stock'), $sets, $name);
        $title = trim($title) !== '' ? trim($title) : sprintf(/* translators: %s: the set material */ __('Packing %s', 'taxmod-stock'), $name);

        return $this->dealOf($this->modelWrite(($this->bookings($today))->pack($takes, $set, (float) $sets, $name, $value, $place, $title, $note)));
    }

    /**
     * 2.0 item 36 «Demontage» (provisional): `$pieces` of a device lot at one place are taken apart; what is won comes in
     * at the same place as new lots, with the device's Bestellposition as Herkunft and the device as Bezug — one Vorgang of
     * the kind «Demontage» (act 894660). Without parts named, an own board gives the parts list of its revision. Won parts
     * carry no value: what they are worth is not known.
     *
     * @param array<int, float> $parts thing → pieces won from all devices together
     * @return int the Vorgang
     */
    public function dismantleLot(int $lot, int $place, int $pieces, array $parts, string $today, string $title = ''): int
    {
        $s = $this->structureWithKinds();

        if (! $s->hasValue('kind_dismantle')) {
            throw StockError::notConfigured('values.kind_dismantle');
        }

        $ledger = $this->ledger();
        $source = $ledger->thingOf($lot) ?? throw StockError::cutNoLot($lot);

        if ($pieces < 1) {
            throw StockError::nothingToBook();
        }

        if ((float) ($ledger->placesOf($lot)[$place] ?? 0.0) + 1e-9 < $pieces) {
            throw StockError::cutTooShort($lot, $pieces);
        }

        $parts = array_filter($parts, static fn (float $q): bool => $q > 0.0);

        if ($parts === []) {
            $kit   = $this->kitOf($source);
            $parts = array_map(static fn (float $q): float => $q * $pieces, $kit['content'] ?? []);
        }

        if ($parts === []) {
            throw StockError::nothingToBook();
        }

        $this->checkThings(array_keys($parts));
        $things   = $this->things();
        $purchase = $s->hasField('lot_purchase') ? (int) ($this->table('lot')->first($lot, $s->field('lot_purchase')) ?? 0) : 0;
        $name     = $things->word($source);
        $won      = [];

        foreach ($parts as $thing => $quantity) {
            $won[] = ['thing' => $thing, 'quantity' => $quantity, 'name' => $things->word($thing), 'value' => null];
        }

        /* translators: 1: pieces, 2: the device, 3: the lot */
        $note  = sprintf(__('Dismantled: %1$d × «%2$s» from lot #%3$d.', 'taxmod-stock'), $pieces, $name, $lot);
        $title = trim($title) !== '' ? trim($title) : sprintf(/* translators: %s: the device */ __('Dismantling %s', 'taxmod-stock'), $name);

        return $this->dealOf($this->modelWrite(($this->bookings($today))->separate($lot, $place, (float) $pieces, $purchase > 0 ? $purchase : null, $won, $source, $title, $note, 'kind_dismantle')));
    }

    /**
     * D-1597: the lots a Vorgang brought in (its lines with a positive quantity) — after «Zerlegen» the pieces and the rest.
     *
     * @return list<int>
     */
    public function lotsBroughtInBy(int $deal): array
    {
        $s     = $this->structure();
        $lines = $this->table('line');
        $out   = [];

        foreach (array_map('intval', $this->table('transaction')->all($deal, $s->field('transaction_lines'))) as $line) {
            if ((float) $lines->first($line, $s->field('line_quantity')) > 0.0) {
                $out[] = (int) $lines->first($line, $s->field('line_lot'));
            }
        }

        return array_values(array_unique(array_filter($out)));
    }

    /**
     * D-1596: whether «Zerlegen» is offered for these materials — a strip with poles and a kind (D-1328), read once.
     *
     * @param list<int> $things
     * @return array<int, array{poles: int, rows: int, loss: int}> only the materials that can be split
     */
    public function splittable(array $things): array
    {
        if ($things === [] || ! $this->structure()->hasField('connector_poles')) {
            return [];
        }

        $facts = $this->stripFacts($things, $this->modelNodesOf($things));
        $out   = [];

        foreach ($things as $thing) {
            $poles = $facts['poles'][$thing] ?? 0;
            $rows  = $facts['rows'][$thing] ?? 1;

            if ($facts !== null && ($facts['kinds'][$thing] ?? null) !== null && $poles >= 2 && $poles % $rows === 0 && intdiv($poles, $rows) >= 2 && $this->splitBy($thing)) {
                $out[$thing] = ['poles' => $poles, 'rows' => $rows, 'loss' => $this->cutLossOf($thing)];
            }
        }

        return $out;
    }

    /**
     * D-1596: «Teilbar nach» at the material's Lager record names the field that counts the parts; empty is «not
     * splittable». Only «Polzahl» is counted so far (Flachband follows).
     *
     * ⚠️ *Assumption named for the Prüftor (29.11.): while the model has no «Teilbar nach», every strip with poles and a
     * kind (D-1328) can be split.*
     */
    private function splitBy(int $thing): bool
    {
        $s = $this->structure();

        // Stefan 20.12.: «Teilbar nach» at the material's group (its own value or the group's live preset) decides first.
        $own = $this->elementValuesOf('split_by_element', [$thing])[$thing] ?? null;

        if ($own !== null) {
            return $s->hasField('connector_poles') && $own === (string) $s->field('connector_poles');
        }

        if (! $s->hasField('lager_split_by')) {
            return true;
        }

        $record = $this->lagerRecordOf($thing);

        // Stefan 13.12. (1×34 from an Ablängen): a length cut before its Lager record was written has none — a strip
        // without a Lager record of its own is split by its poles; an empty «Teilbar nach» still says «not splittable».
        if ($record === null) {
            return true;
        }

        $by = trim((string) $this->table('lager')->first($record, $s->field('lager_split_by')));

        return $by !== '' && $by === (string) $s->field('connector_poles');
    }

    /** D-1178: the loss per cut named in the material's Lager record, 0 without one. */
    private function cutLossOf(int $thing): int
    {
        return $this->cutLossesOf([$thing])[$thing];
    }

    /**
     * D-1178, Stefan 20.12.: the loss per cut of these materials — «Verlust je Schnitt» at the material (its group carries the
     * field), else the one in its Lager record as before; 0 without either. One read for all (CD-7).
     *
     * @param list<int> $things
     * @return array<int, int> thing → pieces lost per cut
     */
    public function cutLossesOf(array $things): array
    {
        $s     = $this->structure();
        $own   = $this->elementValuesOf('cut_loss_element', $things);
        $lager = $s->hasField('lager_cut_loss') ? $this->table('lager') : null;
        $out   = [];

        foreach ($things as $thing) {
            if (($own[$thing] ?? null) !== null) {
                $out[$thing] = max(0, (int) $own[$thing]);
                continue;
            }

            $record      = $lager === null ? null : $this->lagerRecordOf($thing);
            $out[$thing] = $record === null ? 0 : max(0, (int) $lager->first($record, $s->field('lager_cut_loss')));
        }

        return $out;
    }

    /** @var array<string, array<int, string|null>> role → thing → value, for the request */
    private array $elementValues = [];

    /** @var array<string, list<int>> role → the fields pointing at its Feldkatalog element */
    private array $elementFields = [];

    /**
     * Stefan 20.12. («Felder nur in den Gruppen, wo sie nötig sind … gezielt auf dieses Feldkatalogfeld checken»): the value these
     * materials carry for the Feldkatalog element named by `$role` — their own or their group's live preset, as every record read
     * gives it. null where no field of the element holds a value, so the caller keeps its former source. One read for all (CD-7).
     *
     * @param list<int> $things
     * @return array<int, string|null> thing → value
     */
    public function elementValuesOf(string $role, array $things): array
    {
        $known   = $this->elementValues[$role] ?? [];
        $missing = array_values(array_filter($things, static fn (int $thing): bool => ! array_key_exists($thing, $known)));

        if ($missing !== []) {
            $fields = $this->elementFieldsOf($role);
            $table  = $fields === [] ? null : $this->modelRecords($missing);

            foreach ($missing as $thing) {
                $known[$thing] = null;

                foreach ($table === null ? [] : $fields as $field) {
                    $value = trim((string) $table->first($thing, $field));

                    if ($value !== '') {
                        $known[$thing] = $value;
                        break;
                    }
                }
            }

            $this->elementValues[$role] = $known;
        }

        return array_intersect_key($known, array_flip($things));
    }

    /** Stefan 20.12.: the Feldkatalog elements of the material tab «Extras» — process fields of the group, out of its data. */
    public const EXTRAS_ELEMENTS = ['split_by_element', 'cut_loss_element'];

    /**
     * Stefan 20.12.: the fields of this group that point at an «Extras» element; none without the roles.
     *
     * @return array<int, array<string, mixed>> relation id → field, as {@see fieldsOf()} gives it
     */
    public function extrasFieldsOf(int $node): array
    {
        $s      = $this->structure();
        $wanted = [];

        foreach (self::EXTRAS_ELEMENTS as $role) {
            if ($s->hasNode($role)) {
                $wanted[$s->node($role)] = true;
            }
        }

        $out = [];

        foreach ($wanted === [] || $node <= 0 ? [] : $this->fieldsOf($node) as $relation => $field) {
            if (isset($wanted[(int) ($field['target'] ?? 0)])) {
                $out[$relation] = $field;
            }
        }

        return $out;
    }

    /**
     * Stefan 20.12. (Earth probe: «Bearbeiten» showed them as bare text boxes): the modeller's own controls for the material's
     * «Extras», so «Teilbar nach» chooses as its renderer says.
     *
     * @return array<int, string> relation id → control markup, escaped
     */
    public function extrasControls(int $thing, string $prefix, string $formId): array
    {
        $node = $this->nodesOf([$thing])[$thing] ?? 0;
        $own  = array_keys($this->extrasFieldsOf($node));

        return $own === [] ? [] : $this->modelControls($node, $own, $prefix, $formId, $thing);
    }

    /**
     * Stefan 20.12.: writes the material's «Extras» as typed; a field left empty loses its own value and follows the group's
     * preset again. One act, undone like every write.
     *
     * @param array<int|string, mixed> $submitted `$_POST[prefix]`, as posted
     * @return array<string, mixed> the modeller's answer
     */
    public function saveExtras(int $thing, array $submitted): array
    {
        $this->checkThings([$thing]);
        $node   = $this->nodesOf([$thing])[$thing] ?? 0;
        $own    = array_keys($this->extrasFieldsOf($node));

        if ($own === []) {
            throw StockError::nothingToBook();
        }

        $typed  = $this->modelTyped($node, $submitted);
        $values = [];

        foreach ($own as $relation) {
            $values[(string) $relation] = isset($typed[$relation]) && is_string($typed[$relation]) ? $typed[$relation] : '';
        }

        return $this->modelWrite([['op' => 'set_values', 'record' => $thing, 'values' => $values]]);
    }

    /**
     * The fields of the Feldkatalog element named by `$role`, wherever a group carries one (like «Teilenummer», D-1695); none
     * without the role. Load time 22.12.: the modeller's door lists them in one query; the field list ability also counted the values
     * of every field in the model (one GROUP BY over all values, ~135 ms on a live copy, on every Fertigung page via the cut losses).
     *
     * @return list<int>
     */
    public function elementFieldsOf(string $role): array
    {
        if (isset($this->elementFields[$role])) {
            return $this->elementFields[$role];
        }

        $s = $this->structure();

        return $this->elementFields[$role] = $s->hasNode($role) ? ModelDoor::shared()->fieldsPointingAt($s->node($role)) : [];
    }

    /**
     * Every strip of the nodes of these things with its facts, and per kind the material of each number of poles — so a
     * piece or rest finds a material of its length that has no stock yet (D-1398, D-1596). One read (CD-7).
     *
     * @param list<int> $ids
     * @return array{0: array{kinds: array<int, ?string>, poles: array<int, int>, rows: array<int, int>, things: Table, values: Table}, 1: array<string, array<int, string>>}
     */
    private function stripsOfKind(array $ids): array
    {
        $nodes = $this->modelNodesOf($ids);
        $all   = [];

        foreach (array_unique(array_values($nodes)) as $node) {
            $all = [...$all, ...$this->modelTable($node)->ids()];
        }

        $all   = array_values(array_unique([...$ids, ...$all]));
        $facts = $this->stripFacts($all, $nodes + $this->modelNodesOf(array_values(array_diff($all, $ids))));

        if ($facts === null) {
            throw StockError::notConfigured('modeller.records');
        }

        $byKind = [];

        foreach ($all as $thing) {
            if (($facts['kinds'][$thing] ?? null) !== null && $facts['poles'][$thing] > 0) {
                $byKind[CutSources::lengthKey($facts['kinds'][$thing], $facts['contact'][$thing] ?? null)][$facts['poles'][$thing]] ??= (string) $thing;
            }
        }

        return [$facts, $byKind];
    }

    /**
     * The material of `$poles` of the strip's kind; where there is none, a copy of the strip with its number of poles
     * changed is written ahead of the booking and found again by its ref.
     *
     * @param array{kinds: array<int, ?string>, things: Table, values: Table} $facts
     * @param array<string, array<int, string>>                              $byKind
     * @param list<array<string, mixed>>                                     $prelude
     */
    private function lengthThing(int $source, int $poles, array $facts, array &$byKind, array &$prelude, string $description): string
    {
        $s    = $this->structure();
        $kind = CutSources::lengthKey($facts['kinds'][$source], $facts['contact'][$source] ?? null);

        if (! isset($byKind[$kind][$poles])) {
            $ref       = 'rest' . count($prelude);
            $part      = (int) $facts['things']->first($source, $s->field('connector_poles'));
            $unit      = $facts['values']->valuesOf($part);
            $prelude[] = ['op' => 'duplicate_record', 'record' => (string) $source, 'ref' => $ref];
            $prelude[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [
                // The copied part «0» overwritten: its unit and prefix stay, the number of poles changes.
                (string) $s->field('connector_poles') => ['0' => [(string) $s->field('money_amount') => (string) $poles] + array_map(static fn (array $v): string => (string) ($v[0] ?? ''), $unit)],
            ] + ($s->hasField('description') ? [(string) $s->field('description') => $description] : [])];
            $prelude = [...$prelude, ...$this->lengthLager($source, '@' . $ref, $ref . 'l')];
            $byKind[$kind][$poles] = '@' . $ref;
        }

        return $byKind[$kind][$poles];
    }

    /**
     * Stefan 13.12. «springt ins Material statt in den Dialog»: a length made by a cut is splittable and loses per cut like
     * its strip, so it gets a Lager record with the strip's «Teilbar nach» and «Schwund je Schnitt».
     *
     * @return list<array<string, mixed>>
     */
    private function lengthLager(int $source, string $thing, string $ref): array
    {
        $s      = $this->structure();
        $record = $this->lagerRecordOf($source);

        if ($record === null || ! $s->hasField('lager_split_by')) {
            return [];
        }

        $lager  = $this->table('lager');
        $values = [(string) $s->field('lager_thing') => $thing];

        foreach (['lager_split_by', 'lager_cut_loss'] as $field) {
            $value = $s->hasField($field) ? trim((string) $lager->first($record, $s->field($field))) : '';

            if ($value !== '') {
                $values[(string) $s->field($field)] = $value;
            }
        }

        return count($values) === 1 ? [] : [
            ['op' => 'create_record', 'ref' => $ref, 'node' => (string) $s->node('lager')],
            ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $values],
        ];
    }

    /**
     * D-1398: a strip counted in pins is cut piece by piece, each piece whole from one strip. The strips are this lot's
     * whole strips plus, as one strip each, every lot of the same material holding less than a strip (a rest); the
     * shortest that fits is cut first. What a strip leaves goes back as a lot of the same material where it lay.
     *
     * ⚠️ *INFERRED: a lot's pins beyond its whole strips are one strip (pins cut before D-1398 left one rest); the loss per
     * cut counts in columns, so a two-row strip loses two pins.*
     *
     * @param array{from: int, thing: int, pieces: int}                                     $cut
     * @param array{poles: array<int, int>, rows: array<int, int>}                         $facts
     * @param \Closure(int): string                                                         $label
     * @return array{lot: int, place: int, take: int, thing: int, pieces: int, into: int, name: string, more: list<array{lot: int, place: int, take: int}>, rests: list<array{thing: string, quantity: int, name: string, place: int}>}
     */
    private function pinCut(array $cut, int $source, int $into, array $facts, int $loss, \Closure $label, Ledger $ledger): array
    {
        $rows   = $facts['rows'][$source] ?? 1;
        $full   = $facts['poles'][$source] ?? 0;
        $piece  = $facts['poles'][$cut['thing']] ?? 0;

        if ($full < 1 || $piece < 1 || $piece % $rows !== 0 || $full % $rows !== 0) {
            throw StockError::cutNotPossible($piece, $full);
        }

        // Strip key «lot:place:n» → its columns; the pins of each strip are columns × rows.
        $strips = [];
        $lie    = static fn (int $lot): array => array_filter($ledger->placesOf($lot), static fn (float $q, int $place): bool => $place !== $into && $q > 1e-9, ARRAY_FILTER_USE_BOTH);

        foreach ($lie($cut['from']) as $place => $pins) {
            $whole = (int) floor($pins / $full + 1e-9);

            for ($n = 0; $n < $whole; $n++) {
                $strips[$cut['from'] . ':' . $place . ':' . $n] = intdiv($full, $rows);
            }

            $left = (int) round($pins - $whole * $full);

            if ($left >= $rows) {
                $strips[$cut['from'] . ':' . $place . ':r'] = intdiv($left, $rows);
            }
        }

        $loose = $this->looseRestLots($ledger->lotsOf($source));

        foreach ($ledger->lotsOf($source) as $lot) {
            if ($lot === $cut['from'] || isset($loose[$lot])) {
                continue;
            }

            foreach ($lie($lot) as $place => $pins) {
                if ($pins + 1e-9 < $full && (int) round($pins) >= $rows) {
                    $strips[$lot . ':' . $place . ':r'] = intdiv((int) round($pins), $rows);
                }
            }
        }

        $plan = StripCut::plan($cut['pieces'], intdiv($piece, $rows), $strips, $loss, self::minRestColumns($rows));

        if ($plan->missing > 0) {
            throw StockError::cutTooShort($cut['from'], $cut['pieces']);
        }

        $takes  = [];
        $rests  = [];
        $scrap  = [];
        $values = $this->valuesPerPiece(array_values(array_unique(array_map(static fn (array $u): int => (int) explode(':', (string) $u['strip'])[0], $plan->uses))));

        foreach ($plan->uses as $use) {
            [$lot, $place] = array_map('intval', explode(':', (string) $use['strip']));
            $key          = $lot . ':' . $place;
            $takes[$key]  = ['lot' => $lot, 'place' => $place, 'take' => ($takes[$key]['take'] ?? 0) + $use['columns'] * $rows];

            if ($use['rest'] > 0) {
                $rests[] = ['thing' => (string) $source, 'quantity' => $use['rest'] * $rows, 'name' => sprintf('%s · Rest %d polig', $label($source), $use['rest'] * $rows), 'place' => $place, 'value' => self::scaled($values[$lot] ?? null, 1.0)];
            }

            if ($use['scrap'] > 0) {
                $scrap[] = ['lot' => $lot, 'place' => $place, 'pins' => $use['scrap'] * $rows];
            }
        }

        $first = array_shift($takes);

        return ['lot' => $first['lot'], 'place' => $first['place'], 'take' => $first['take'], 'thing' => $cut['thing'], 'pieces' => $cut['pieces'], 'into' => $into, 'name' => $label($cut['thing']),
            'value' => self::scaled($values[$first['lot']] ?? null, (float) $piece), 'more' => array_values($takes), 'rests' => $rests, 'scrap' => $scrap];
    }

    /**
     * D-1260: the lots of these materials with something left, for the sales module to pick from — read only.
     *
     * @param list<int> $things
     * @return array<int, array<int, float>> material → lot → rest, oldest lot first
     */
    public function lotsWithRest(array $things): array
    {
        $ledger = $this->ledger();
        $out    = [];

        foreach (array_unique($things) as $thing) {
            foreach ($ledger->lotsOf($thing) as $lot) {
                $rest = $ledger->restOf($lot);

                if ($rest > 1e-9) {
                    $out[$thing][$lot] = $rest;
                }
            }
        }

        return $out;
    }

    /**
     * Ablauf-Test Verkauf 23.12. (VK03, Blocker): {@see lotsWithRest()} for a sale — per material the lots that lie at least
     * partly on a free place or in a sales box (D-1721: their Bezug is any sale) come first, lots lying only on places
     * reserved for another Bezug after them; oldest first within each group. The lock itself stays as it is
     * ({@see ReservedPlaces::checkConsumption()}): where only reserved stock is left, the booking still says why not.
     *
     * @param list<int> $things
     * @return array<int, array<int, float>>
     */
    public function lotsWithRestFreeFirst(array $things): array
    {
        $ledger = $this->ledger();
        $places = $this->reservedPlaces();
        $out    = [];

        foreach ($this->lotsWithRest($things) as $thing => $lots) {
            $later = [];

            foreach ($lots as $lot => $rest) {
                $open = false;

                foreach (array_keys($ledger->placesOf($lot)) as $place) {
                    if ($places->reservingPlaceOf($place) === null || $places->isForSale($place)) {
                        $open = true;
                        break;
                    }
                }

                if ($open) {
                    $out[$thing][$lot] = $rest;
                } else {
                    $later[$lot] = $rest;
                }
            }

            $out[$thing] = ($out[$thing] ?? []) + $later;
        }

        return $out;
    }

    private function backfillPlace(int $thing, int $given): int
    {
        $s      = $this->structure();
        $places = $this->table('location');

        if ($given > 0) {
            return $places->has($given) ? $given : throw StockError::notALocation($given);
        }

        $record = $this->lagerRecordOf($thing);
        $own    = $record !== null && $s->hasField('lager_location') ? (int) $this->table('lager')->first($record, $s->field('lager_location')) : 0;
        $node   = $this->modelNodesOf([$thing])[$thing] ?? 0;
        $group  = $node > 0 ? ($this->groupProperty(self::PLACE_PROPERTY, [$node])[$node] ?? null) : null;

        foreach ([$own, is_int($group) ? $group : 0, (int) $this->locationSettings([])->unreferenced] as $place) {
            if ($place > 0 && $places->has($place)) {
                return $place;
            }
        }

        throw StockError::noBackfillPlace($thing);
    }

    private function checkSale(int $sale): void
    {
        $known = array_merge(...array_map('array_keys', array_values($this->purposes())));

        if ($sale <= 0 || ! in_array($sale, $known, true)) {
            throw StockError::noSubject();
        }
    }

    /**
     * D-1262, D-1010: a sale taken back — every Vorgang «Verkauf» naming it and not yet cancelled, in one Storno act. The
     * Vorgang is found through its Bezug, never kept at the sale. A backfill stays: it is where the piece came from.
     *
     * Stage 1.5 «Rücknahme» (question 9, provisional, coordinator 23.12.): with `$into` the goods come back onto that place (a
     * place «Zu klären» to check the return) instead of where they were taken; then put away or booked out as usual.
     *
     * @return int the number of Vorgänge cancelled; 0 when none was open
     */
    public function cancelSale(int $sale, string $now, string $who, int $into = 0): int
    {
        if ($into > 0 && ! $this->table('location')->has($into)) {
            throw StockError::notALocation($into);
        }

        $s = $this->structure();

        if (! $s->hasValue('kind_sale') || ! $s->hasField('transaction_reference')) {
            throw StockError::notConfigured('values.kind_sale');
        }

        $deals  = $this->table('transaction');
        $lines  = $this->table('line');
        $storno = new Storno($s);
        $rows   = [];
        $count  = 0;

        foreach ($deals->ids() as $deal) {
            if ((int) $deals->first($deal, $s->field('transaction_kind')) !== $s->value('kind_sale') || (int) $deals->first($deal, $s->field('transaction_reference')) !== $sale) {
                continue;
            }

            try {
                $rows = [...$rows, ...$storno->consumptionRows($deal, $deals, $lines)];
                $count++;
            } catch (StockError $e) {
                if ($e->reason !== 'already_cancelled') {
                    throw $e;
                }
            }
        }

        if ($rows === []) {
            return 0;
        }

        if ($into > 0) {
            $rows = array_map(static fn (array $row): array => ['place' => $into] + $row, $rows);
        }

        /* translators: %s: record id of the sale taken back */
        $title   = sprintf(__('Cancellation sale #%s', 'taxmod-stock'), $sale);
        // One Bookings for the whole act: its refs count on, so the Vorgänge of this write never share one.
        $book    = $this->bookings($now);
        $changes = $book->cancelConsumption($rows, $title, $who . ', ' . $now);
        $quota   = $this->quotaTakenBy($sale, $deals, $lines);

        // D-1720: the whole act back — what the sale took of an offer's quota is reserved for the offer again.
        $this->modelWrite($quota === [] ? $changes : [...$changes, ...$book->restoreQuota($quota, $sale, $title, $who . ', ' . $now)]);

        return $count;
    }

    /** Stage 1.5: where a return is checked — the first place with the function «Zu klären»; 0 when there is none. */
    public function returnCheckPlace(): int
    {
        return (int) ($this->placeFunctions()->with(\TaxmodStock\Core\PlaceFunctions::CLARIFY)[0] ?? 0);
    }

    /**
     * D-1720: the one offer whose open reservation names any of these lots; 0 when none does or several do.
     *
     * @param list<int> $lots
     */
    private function quotaOfferOf(array $lots): int
    {
        $offers = $this->offerIds();

        if ($offers === [] || $lots === []) {
            return 0;
        }

        $wanted = array_flip($lots);
        $found  = [];

        foreach ($this->reservations()->open() as $head) {
            if (! isset($offers[$head['subject']])) {
                continue;
            }

            foreach ($head['positions'] as $position) {
                if ($position['lot'] !== null && isset($wanted[$position['lot']])) {
                    $found[$head['subject']] = true;
                }
            }
        }

        return count($found) === 1 ? (int) array_key_first($found) : 0;
    }

    /**
     * D-1720: the lines of a sale from offer `$offer`'s quota — per material first the lots the offer's reservation names,
     * where they lie (sales boxes first), up to what it holds of each; only what is left comes from the lot the caller named
     * (its place found as for any sale).
     *
     * @param array<int, string> $lines lot → quantity
     * @return list<array{0: int, 1: int|null, 2: string}> lot, place (null: find it), quantity
     */
    private function quotaLines(int $offer, array $lines, Ledger $ledger): array
    {
        $held   = [];
        $places = $this->reservedPlaces();

        foreach ($this->reservationsOf([$offer])[$offer] ?? [] as $position) {
            if ($position['lot'] !== null) {
                $held[$position['thing']][$position['lot']] = ($held[$position['thing']][$position['lot']] ?? 0.0) + $position['quantity'];
            }
        }

        $out = [];

        foreach ($lines as $lot => $quantity) {
            $thing = (int) $ledger->thingOf($lot);
            $left  = (float) \TaxmodStock\Core\Quantity::positive($quantity);
            $lots  = $held[$thing] ?? [];

            // The lot named first, when the offer holds it.
            if (isset($lots[$lot])) {
                $lots = [$lot => $lots[$lot]] + $lots;
            }

            foreach ($lots as $own => $holds) {
                $where = $ledger->placesOf($own);
                uksort($where, static fn (int $a, int $b): int => (int) $places->isForSale($b) <=> (int) $places->isForSale($a));

                foreach ($where as $place => $there) {
                    $take = min($left, $holds, $there);

                    if ($take > 0.000001) {
                        $out[]  = [$own, $place > 0 ? $place : null, DecimalText::stored($take)];
                        $left  -= $take;
                        $holds -= $take;
                        $held[$thing][$own] = $holds;
                    }
                }
            }

            if ($left > 0.000001) {
                $out[] = [$lot, null, DecimalText::stored($left)];
            }
        }

        return $out;
    }

    /**
     * D-1720: the Storno lines a sale from a quota booked on the offer's reservation (Vorgang «Reservierung», Bezug the
     * sale, only cancelling lines) that are not given back yet.
     *
     * @return array<int, array{thing: int, lot: int|null, quantity: float}> Storno line → what it took back
     */
    private function quotaTakenBy(int $sale, Table $deals, Table $lines): array
    {
        $s = $this->structure();

        if (! $s->hasValue('kind_reservation') || ! $s->hasField('line_reverses')) {
            return [];
        }

        $reverses = $s->field('line_reverses');
        $undone   = [];

        foreach ($lines->ids() as $line) {
            $undone[(int) $lines->first($line, $reverses)] = true;
        }

        $out = [];

        foreach ($deals->ids() as $deal) {
            if ((int) $deals->first($deal, $s->field('transaction_kind')) !== $s->value('kind_reservation') || (int) $deals->first($deal, $s->field('transaction_reference')) !== $sale) {
                continue;
            }

            foreach (array_map('intval', $deals->all($deal, $s->field('transaction_lines'))) as $line) {
                $quantity = (float) $lines->first($line, $s->field('line_quantity'));

                if ((int) $lines->first($line, $reverses) > 0 && $quantity < 0.0 && ! isset($undone[$line])) {
                    $lot        = (int) $lines->first($line, $s->field('line_lot'));
                    $thing      = $s->hasField('line_thing') ? (int) $lines->first($line, $s->field('line_thing')) : 0;
                    $out[$line] = ['thing' => $thing, 'lot' => $lot > 0 ? $lot : null, 'quantity' => -$quantity];
                }
            }
        }

        return $out;
    }

    /** D-1168: the Storno of a loss booked by {@see bookLoss()}. */
    public function cancelLoss(int $deal, string $now, string $who): int
    {
        return $this->dealOf($this->cancelConsumption($deal, $now, $who));
    }

    /**
     * D-1036 for a consumption: the goods come back where they were taken; who and when stand in the Storno.
     *
     * @return array<string, mixed>
     */
    public function cancelConsumption(int $deal, string $now, string $who): array
    {
        $s = $this->structureWithKinds();
        // R8 load time (G7, Slot 4 26.12.: «Zurück in Bau» ≈ 1 s): the Vorgang, its lines and the Storno lines naming them — not the
        // whole book; {@see Storno::pairedLines()} pairs them as over the whole book ({@see withStornoLines()}).
        [$deals, $lines] = $this->dealWithLines($deal);
        // Earth-e2e 19.12.: a sale's goods out goes back only with its sale (cancelSale), never on its own.
        if ($s->hasValue('kind_sale') && (int) $deals->first($deal, $s->field('transaction_kind')) === $s->value('kind_sale')) {
            throw StockError::notCancellable($deal);
        }

        $rows  = (new Storno($s))->consumptionRows($deal, $deals, $lines);
        /* translators: %s: the name of the Vorgang taken back */
        $title = sprintf(__('Cancellation: %s', 'taxmod-stock'), (string) ($deals->first($deal, $s->field('label')) ?? '#' . $deal));
        $this->guardPiecesStillThere($rows);

        return $this->modelWrite(($this->bookings($now))->cancelConsumption($rows, $title, $who . ', ' . $now));
    }

    /**
     * One Vorgang and its lines with the Storno lines that cancel one of them — the whole nodes where they were read whole already.
     * A record of another node is absent, as in the whole node.
     *
     * @return array{0: Table, 1: Table}
     */
    private function dealWithLines(int $deal): array
    {
        $s = $this->structure();

        if (isset($this->tables[$s->node('transaction')], $this->tables[$s->node('line')])) {
            return [$this->table('transaction'), $this->table('line')];
        }

        $node  = $s->node('transaction');
        $deals = (int) ($this->modelNodesOf([$deal])[$deal] ?? 0) === $node ? $this->recordsOf('transaction', [$deal]) : new Table([]);
        $lines = $deals->has($deal) ? array_values(array_unique(array_map('intval', $deals->all($deal, $s->field('transaction_lines'))))) : [];

        return [$deals, $this->withStornoLines($this->recordsOf('line', $lines))];
    }

    /**
     * E38: the Storno of an «Ablängen» takes its pieces and rests out again — only while they still lie where the cut put them.
     *
     * @param list<array{lot: int, place: int|null, quantity: string, reverses: int}> $rows
     */
    private function guardPiecesStillThere(array $rows): void
    {
        $taking = array_values(array_filter($rows, static fn (array $row): bool => str_starts_with($row['quantity'], '-')));

        // R8 load time: only a Storno that takes goods out again asks, and only the book of those lots.
        if ($taking === []) {
            return;
        }

        $ledger = $this->ledgerOf(array_values(array_unique(array_map(static fn (array $row): int => (int) $row['lot'], $taking))));

        foreach ($taking as $row) {
            if (str_starts_with($row['quantity'], '-') && $ledger->restAt($row['lot'], (int) ($row['place'] ?? $ledger->homeOf($row['lot']))) + 1e-9 < (float) substr($row['quantity'], 1)) {
                throw StockError::cutPieceMoved($row['lot']);
            }
        }
    }

    /**
     * Prüftor 04.12. (D-1701): «Zurück in Bau» of the Fertigung takes the build's consumption back by Storno — each open
     * consumption Vorgang of `$reference` gets its own Storno, so the lots come back where they were taken and the pair stands
     * for nothing in the double check. Refused (`not_cancellable`) where a line was given back the old way.
     *
     * @return list<int> the Stornos
     */
    public function cancelBuild(int $reference, string $now, string $who): array
    {
        $s     = $this->structureWithKinds();
        $kind  = $s->hasValue('kind_build') ? $s->value('kind_build') : $s->value('kind_consumption');
        [$deals, $lines] = $this->dealsNaming([$reference]);
        $out   = [];

        foreach ((new Storno($s))->buildDeals($reference, $kind, $deals, $this->withStornoLines($lines)) as $deal) {
            $out[] = $this->dealOf($this->cancelConsumption($deal, $now, $who));
        }

        return $out;
    }

    /**
     * D-1036 for a count: the counted goods go out again, the whole Inventur or one position (`$line`); who and when
     * stand in the Storno.
     *
     * @return array<string, mixed>
     */
    public function cancelCount(int $deal, ?int $line, string $now, string $who): array
    {
        $s     = $this->structure();
        $deals = $this->table('transaction');
        $rows  = (new Storno($s))->countRows($deal, $line, $deals, $this->table('line'));
        /* translators: %s: the name of the Vorgang taken back */
        $title = sprintf(__('Cancellation: %s', 'taxmod-stock'), (string) ($deals->first($deal, $s->field('label')) ?? '#' . $deal));

        return $this->modelWrite(($this->bookings($now))->cancelCount($rows, $title, $who . ', ' . $now));
    }

    /**
     * Where a consumption takes from when no place is named: where the lot came in if something lies there, else where
     * most lies — a reserved place only when nothing lies elsewhere or the purpose is its Bezug, so a refusal names it.
     */
    private function takenFrom(int $lot, Ledger $ledger, ReservedPlaces $reserved, Purpose $purpose): ?int
    {
        if (! $this->structure()->hasField('line_location')) {
            return null;
        }

        $places = array_filter($ledger->placesOf($lot), static fn (float $q, int $place): bool => $q > 0.0 && $place > 0, ARRAY_FILTER_USE_BOTH);
        $free   = array_filter($places, static fn (int $place): bool => $reserved->reservingPlaceOf($place) === null, ARRAY_FILTER_USE_KEY);
        $places = $free === [] ? $places : $free;

        if ($places === []) {
            return null;
        }

        if (isset($places[$ledger->homeOf($lot)])) {
            return $ledger->homeOf($lot);
        }

        arsort($places);

        return (int) array_key_first($places);
    }

    /**
     * D-1396: the test steps of each lot's revision — the material's «bestückte Revision», its «Prüfschritte» in their
     * order (setting «position», then as stored). Three reads for all lots (CD-7); a lot without revision or steps is left
     * out, and so is everything while the structure names no steps.
     *
     * @param list<int> $lots
     * @return array<int, list<array{instruction: string, firmware: string, kind: string, target: ?float, tolerance: ?float, unit: int}>> lot → steps
     */
    public function testStepsOf(array $lots): array
    {
        $s = $this->structure();

        foreach (['thing_revision', 'revision_tests', 'test_instruction'] as $key) {
            if (! $s->hasField($key)) {
                return $this->withUnitSymbols($this->moreTestSteps([], $lots));
            }
        }

        $ledger = $this->ledger();
        $things = [];

        foreach ($lots as $lot) {
            $thing = $ledger->thingOf($lot);

            if ($thing !== null) {
                $things[$lot] = $thing;
            }
        }

        $materials = $things === [] ? null : $this->modelRecords(array_values(array_unique($things)));
        $revisions = [];

        foreach (array_unique($things) as $thing) {
            $revision = (int) $materials?->first($thing, $s->field('thing_revision'));

            if ($revision > 0) {
                $revisions[$thing] = $revision;
            }
        }

        $heads = $revisions === [] ? null : $this->modelRecords(array_values(array_unique($revisions)));
        $steps = [];

        foreach (array_unique($revisions) as $revision) {
            $steps[$revision] = array_values(array_map('intval', $heads?->all($revision, $s->field('revision_tests')) ?? []));
        }

        $all   = array_values(array_unique(array_merge([], ...array_values($steps))));
        $parts = $all === [] ? null : $this->modelRecords($all);
        $order = $s->hasField('test_order') ? $s->field('test_order') : 0;
        $lists = [];
        $kinds = [];

        foreach (\TaxmodStock\Core\ProtocolStep::KINDS as $kind) {
            if ($s->hasValue('test_kind_' . $kind)) {
                $kinds[(string) $s->value('test_kind_' . $kind)] = $kind;
            }
        }

        $number = static function (int $step, string $key) use ($s, $parts): ?float {
            $text = $s->hasField($key) ? trim((string) $parts?->first($step, $s->field($key))) : '';

            return $text === '' ? null : (float) $text;
        };

        foreach ($steps as $revision => $ids) {
            $rank = array_flip($ids);
            usort($ids, static fn (int $a, int $b): int => [(int) ($order > 0 ? ($parts?->first($a, $order) ?? PHP_INT_MAX) : 0), $rank[$a]] <=> [(int) ($order > 0 ? ($parts?->first($b, $order) ?? PHP_INT_MAX) : 0), $rank[$b]]);
            $lists[$revision] = array_values(array_filter(array_map(static fn (int $step): array => [
                'instruction' => trim((string) $parts?->first($step, $s->field('test_instruction'))),
                'firmware'    => $s->hasField('test_firmware') ? trim((string) $parts?->first($step, $s->field('test_firmware'))) : '',
                // B25 (model act pending): the step's kind and, for a measuring point, its target, tolerance and unit.
                'kind'        => $kinds[(string) ($s->hasField('test_kind') ? $parts?->first($step, $s->field('test_kind')) : '')] ?? \TaxmodStock\Core\ProtocolStep::CHECK,
                'target'      => $number($step, 'test_target'),
                'tolerance'   => $number($step, 'test_tolerance'),
                'unit'        => $s->hasField('test_unit') ? (int) $parts?->first($step, $s->field('test_unit')) : 0,
            ], $ids), static fn (array $step): bool => $step['instruction'] !== ''));
        }

        $out = [];

        foreach ($things as $lot => $thing) {
            $list = $lists[$revisions[$thing] ?? 0] ?? [];

            if ($list !== []) {
                $out[$lot] = $list;
            }
        }

        return $this->withUnitSymbols($this->moreTestSteps($out, $lots, $things));
    }

    /**
     * 2.0 R2 (Earth 196: «V» missing in the pass dialog and the measurement columns): each step with a unit also carries its
     * symbol («V»), read once from the unit catalogue; a unit without symbol gives its name, an unknown unit nothing.
     *
     * @param array<int, list<array<string, mixed>>> $out
     * @return array<int, list<array<string, mixed>>>
     */
    private function withUnitSymbols(array $out): array
    {
        $ids = [];

        foreach ($out as $list) {
            foreach ($list as $step) {
                if ((int) ($step['unit'] ?? 0) > 0) {
                    $ids[] = (int) $step['unit'];
                }
            }
        }

        $symbols = $this->unitSymbols($ids);

        foreach ($out as $lot => $list) {
            foreach ($list as $n => $step) {
                $out[$lot][$n]['symbol'] = $symbols[(int) ($step['unit'] ?? 0)] ?? '';
            }
        }

        return $out;
    }

    /**
     * Unit node → its symbol («V»), or its name where it has none; only the units asked for, nothing when none is asked.
     *
     * @param list<int> $units
     * @return array<int, string>
     */
    public function unitSymbols(array $units): array
    {
        $units = array_flip(array_filter($units));

        if ($units === []) {
            return [];
        }

        $out = [];

        foreach ($this->unitCatalogue()['quantities'] as $quantity) {
            foreach ($quantity['units'] as $id => $unit) {
                if (isset($units[(int) $id])) {
                    $out[(int) $id] = trim((string) $unit['symbol']) !== '' ? trim((string) $unit['symbol']) : (string) $unit['name'];
                }
            }
        }

        return $out;
    }

    /**
     * Stefan 26.12.2026 (module «Entwicklung», Prüftor Lager): the test plan sits at the revision *and* at the hardware category
     * — `apply_filters(TEST_STEPS_FILTER, $out, ['lots' => …, 'things' => lot → material])` lets that module add the steps of
     * the material's category, also for a bought device without revision. One call for all lots (CD-7); without the module the
     * steps stay as they are. A step the filter returns must carry the keys above.
     *
     * @param array<int, list<array<string, mixed>>> $out
     * @param list<int>                             $lots
     * @param array<int, int>|null                  $things lot → material, when already known
     * @return array<int, list<array{instruction: string, firmware: string, kind: string, target: ?float, tolerance: ?float, unit: int}>>
     */
    private function moreTestSteps(array $out, array $lots, ?array $things = null): array
    {
        if (! has_filter(self::TEST_STEPS_FILTER)) {
            return $out;
        }

        if ($things === null) {
            $s      = $this->structure();
            $things = [];

            if ($s->hasField('lot_thing')) {
                // Only these lots, not the whole ledger (CD-7).
                $table = $this->recordsOf('lot', array_values($lots));

                foreach ($lots as $lot) {
                    $thing = (int) $table->first((int) $lot, $s->field('lot_thing'));

                    if ($thing > 0) {
                        $things[$lot] = $thing;
                    }
                }
            }
        }

        $more  = apply_filters(self::TEST_STEPS_FILTER, $out, ['lots' => array_values($lots), 'things' => $things]);
        $shape = static fn (mixed $step): bool => is_array($step) && is_string($step['instruction'] ?? null) && trim($step['instruction']) !== '';

        if (! is_array($more)) {
            return $out;
        }

        $clean = [];

        foreach ($more as $lot => $list) {
            $list = array_values(array_filter(is_array($list) ? $list : [], $shape));

            if ($list !== []) {
                $clean[(int) $lot] = array_map(static fn (array $st): array => [
                    'instruction' => trim($st['instruction']),
                    'firmware'    => (string) ($st['firmware'] ?? ''),
                    'kind'        => in_array($st['kind'] ?? null, \TaxmodStock\Core\ProtocolStep::KINDS, true) ? $st['kind'] : \TaxmodStock\Core\ProtocolStep::CHECK,
                    'target'      => isset($st['target']) && is_numeric($st['target']) ? (float) $st['target'] : null,
                    'tolerance'   => isset($st['tolerance']) && is_numeric($st['tolerance']) ? (float) $st['tolerance'] : null,
                    'unit'        => (int) ($st['unit'] ?? 0),
                ], $list);
            }
        }

        return $clean;
    }

    /**
     * B25/INF-128 (2.0): the test protocols of lots, oldest first ({@see \TaxmodStock\Core\TestProtocol::read()}); [] for each
     * lot while the model keeps none. Three reads for all lots (CD-7).
     *
     * @param list<int> $lots
     * @return array<int, list<array{id: int, date: string, result: ?TestResult, note: string, order: int, steps: list<array{instruction: string, ok: ?bool, value: ?float, unit: int, firmware: string}>}>>
     */
    public function protocolsOf(array $lots): array
    {
        $s        = $this->structure();
        $protocol = new \TaxmodStock\Core\TestProtocol($s);
        $lots     = array_values(array_unique(array_filter(array_map('intval', $lots))));

        if ($lots === [] || ! $protocol->isConfigured()) {
            return array_fill_keys($lots, []);
        }

        $table = $this->recordsOf('lot', $lots);
        $of    = [];

        foreach ($lots as $lot) {
            $of[$lot] = array_values(array_map('intval', $table->all($lot, $s->field('lot_protocols'))));
        }

        $ids       = array_values(array_unique(array_merge([], ...array_values($of))));
        $protocols = $ids === [] ? new Table([]) : ($this->modelRecords($ids) ?? new Table([]));
        $stepIds   = [];

        foreach ($s->hasField('protocol_steps') ? $ids : [] as $id) {
            $stepIds = [...$stepIds, ...array_map('intval', $protocols->all($id, $s->field('protocol_steps')))];
        }

        $steps = $stepIds === [] ? new Table([]) : ($this->modelRecords(array_values(array_unique($stepIds))) ?? new Table([]));

        return $protocol->read($of, $protocols, $steps);
    }

    /**
     * B25 «Erstmuster»: per material the lot tested first ({@see \TaxmodStock\Core\TestProtocol::firstArticle()}) — derived from
     * the protocols of all its lots, never stored. A material without protocols is left out.
     *
     * @param list<int> $things
     * @return array<int, int> material → its first article lot
     */
    public function firstArticles(array $things): array
    {
        if (! (new \TaxmodStock\Core\TestProtocol($this->structure()))->isConfigured()) {
            return [];
        }

        $things = array_values(array_unique(array_map('intval', $things)));
        $lotsOf = array_fill_keys($things, []);
        $found  = $this->referringTo($things, 'lot_thing', 'lot');

        // CD-7: one query for all materials, the lots sorted to theirs by «Material»; the whole book only where the lot table is read whole.
        if ($found === null) {
            foreach ($things as $thing) {
                $lotsOf[$thing] = $this->ledger()->lotsOf($thing);
            }
        } else {
            $table = $this->recordsOf('lot', $found);
            $field = $this->structure()->field('lot_thing');

            foreach ($found as $lot) {
                $thing = (int) $table->first($lot, $field);

                if (isset($lotsOf[$thing])) {
                    $lotsOf[$thing][] = $lot;
                }
            }
        }

        $protocols = $this->protocolsOf(array_merge([], ...array_values($lotsOf)));
        $out       = [];

        foreach ($lotsOf as $thing => $lots) {
            $first = \TaxmodStock\Core\TestProtocol::firstArticle(array_intersect_key($protocols, array_flip($lots)));

            if ($first !== null) {
                $out[$thing] = $first;
            }
        }

        return $out;
    }

    /**
     * N6 (2.0): the Lebenslauf of lots — their bookings and tests in order ({@see \TaxmodStock\Core\LotLife}). One pass over the
     * Vorgänge (CD-7), as the traceability does.
     *
     * @param list<int> $lots
     * @return array<int, list<array<string, mixed>>>
     */
    public function lifeOfLots(array $lots, ?int $firstArticle = null): array
    {
        $s    = $this->structure();
        $lots = array_values(array_unique(array_filter(array_map('intval', $lots))));

        if ($lots === []) {
            return [];
        }

        $kinds = [];

        foreach (['receipt', 'build', 'consumption', 'sale', 'loss', 'scrap', 'transfer', 'relocation', 'count', 'dismantle'] as $kind) {
            if ($s->hasValue('kind_' . $kind)) {
                $kinds[(int) $s->value('kind_' . $kind)] = $kind;
            }
        }

        $mine   = array_flip($lots);
        // #807: only the lines of these lots and their Vorgänge, read along the references — never the whole book.
        $lineIds = $this->referringTo($lots, 'line_lot', 'line');
        $dealIds = $lineIds === null ? null : $this->referringTo($lineIds, 'transaction_lines', 'transaction');
        $lines   = $lineIds === null || $dealIds === null ? $this->table('line') : $this->recordsOf('line', $lineIds);
        $deals   = $lineIds === null || $dealIds === null ? $this->table('transaction') : $this->recordsOf('transaction', $dealIds);
        $place  = $s->hasField('line_location') ? $s->field('line_location') : 0;
        $ref    = $s->hasField('transaction_reference') ? $s->field('transaction_reference') : 0;
        $moves  = [];
        $skip   = $s->hasValue('kind_reservation') ? (int) $s->value('kind_reservation') : -1;

        foreach ($deals->ids() as $deal) {
            $kind = (int) $deals->first($deal, $s->field('transaction_kind'));

            if ($kind === $skip) {
                continue;
            }

            foreach ($deals->all($deal, $s->field('transaction_lines')) as $line) {
                $lot = (int) $lines->first((int) $line, $s->field('line_lot'));

                if (isset($mine[$lot])) {
                    $moves[] = [
                        'lot'       => $lot,
                        'deal'      => (int) $deal,
                        'date'      => substr((string) $deals->first($deal, $s->field('transaction_date')), 0, 10),
                        'kind'      => $kinds[$kind] ?? 'other',
                        'reference' => $ref > 0 ? (int) $deals->first($deal, $ref) : 0,
                        'quantity'  => (float) $lines->first((int) $line, $s->field('line_quantity')),
                        'place'     => $place > 0 ? (int) $lines->first((int) $line, $place) : 0,
                    ];
                }
            }
        }

        return \TaxmodStock\Core\LotLife::of($moves, $this->protocolsOf($lots), $lots, $firstArticle);
    }

    /**
     * N6 (2.0): the measured values of a material's lots side by side ({@see \TaxmodStock\Core\MeasureSeries}).
     *
     * @return array{columns: list<array{instruction: string, unit: int, min: float, max: float, mean: float, count: int}>, rows: array<int, array<int, array{value: float, date: string, tests: int}>>}
     */
    public function measureSeriesOf(int $thing): array
    {
        return \TaxmodStock\Core\MeasureSeries::of($this->protocolsOf($this->lotsOfThing($thing)));
    }

    /**
     * The lots of a material, read along «Material» of the lots (#807: not the whole book); the ledger only on an older modeller.
     *
     * @return list<int>
     */
    private function lotsOfThing(int $thing): array
    {
        return $this->referringTo([$thing], 'lot_thing', 'lot') ?? $this->ledger()->lotsOf($thing);
    }

    /**
     * D-1419: the test result of several lots in one act — each lot's test report (D-1342: «Zustand», «Getestet am»,
     * «Testbefund») set to «funktioniert» or «defekt», which frees it; one undo takes all back (D-1410).
     *
     * @param list<int> $lots
     * @return array<string, mixed> the modeller's answer, with its change number as `act`
     */
    public function recordTests(array $lots, ?TestResult $result, string $note, string $today, array $steps = [], int $order = 0): array
    {
        return $this->modelWrite($this->testChanges($this->configuredQueue(), $lots, $result, $note, $today, $steps, $order));
    }

    /**
     * D-1433: whole lots, from every place they lie at, to `$place` as one Vorgang «Umbuchung» (D-1233), with the order as
     * its Bezug — and, in the same act, their test result: «passed» (Test → Wareneingang Produktion) or back to untested
     * (`null`, «zurück in Fertigung»). One change number undoes both (D-1410).
     *
     * @param list<int> $lots
     * @param false|TestResult|null $result false: no result is written
     * @return array<string, mixed> the modeller's answer, with its change number as `act`
     */
    public function moveLotsTested(array $lots, int $place, string $today, string $title, int $reference, false|TestResult|null $result, string $note = '', array $steps = []): array
    {
        $lots = array_values(array_unique(array_filter(array_map('intval', $lots))));

        // A lot freed by its result in this same act may leave the test place; any other blocked lot may not (D-1342).
        if ($result !== TestResult::Ok) {
            $this->guardUnblocked($lots);
        }

        if (! $this->table('location')->has($place)) {
            throw StockError::notALocation($place);
        }

        $ledger = $this->ledger();
        $rows   = [];

        foreach ($lots as $lot) {
            if (! $this->table('lot')->has($lot)) {
                throw StockError::noLot($lot);
            }

            foreach ($ledger->placesOf($lot) as $from => $rest) {
                if ($rest > 0.0 && (int) $from !== $place) {
                    $rows[] = new TransferRow($lot, (int) $from, $place, DecimalText::stored($rest));
                }
            }
        }

        $tests = $result === false ? [] : $this->testChanges($this->configuredQueue(), $lots, $result, $note, $today, $steps, $reference);

        if ($rows === [] && $tests === []) {
            throw StockError::nothingToBook();
        }

        $moves = $rows === [] ? [] : ($this->bookings($today))->transfer($rows, $title, $ledger, '', $this->reservedPlaces(), $this->boundLots(), $reference, $this->reservations());

        return $this->modelWrite([...$tests, ...$moves]);
    }

    /** @return array<int, int> place → its parent place, for the place functions (D-1503) — one pass over the tree (CD-7) */
    private function placeParents(): array
    {
        $tree = $this->locationTree();
        $out  = [];

        foreach (array_keys($tree->labels()) as $place) {
            $out[(int) $place] = $tree->parentOf((int) $place);
        }

        return $out;
    }

    /**
     * D-1503: where a lot made by the goods receipt waits for its test — the test place inside the goods receipt
     * («Wareneingang › Test»), else D-1111's «Lagerort für Test».
     */
    public function receiptTestPlace(TestSettings $settings): ?int
    {
        $place = $this->placeFunctions()->firstWithBoth(PlaceFunctions::TEST, PlaceFunctions::INBOUND, $this->placeParents());

        return $place ?? ($settings->place !== null && $this->table('location')->has($settings->place) ? $settings->place : null);
    }

    /** @return list<int> D-1503: the test places, those inside them left out — the choices of the «Test» tab's filter */
    public function testPlaces(): array
    {
        $all     = $this->placeFunctions()->with(PlaceFunctions::TEST);
        $parents = $this->placeParents();

        return array_values(array_filter($all, static fn (int $p): bool => ! in_array($parents[$p] ?? 0, $all, true)));
    }

    /**
     * D-1503: a test result for several lots in one act; «defekt» and «teilweise OK» also move what lies on a test place to
     * the nearest «Klärung» (D-1233 «Umbuchung»). One change number undoes both (D-1410).
     *
     * @param list<int> $lots
     * @return array<string, mixed> the modeller's answer, with its change number as `act`
     */
    public function recordTestsRouted(array $lots, TestResult $result, string $note, string $today, string $title, array $steps = []): array
    {
        $tests = $this->testChanges($this->configuredQueue(), $lots, $result, $note, $today, $steps);

        if (! in_array($result, [TestResult::Defect, TestResult::Partial], true)) {
            return $this->modelWrite($tests);
        }

        $functions = $this->placeFunctions();
        $parents   = $this->placeParents();
        $ledger    = $this->ledger();
        $rows      = [];

        foreach (array_values(array_unique(array_map('intval', $lots))) as $lot) {
            foreach ($ledger->placesOf($lot) as $from => $rest) {
                $to = $rest > 0.0 && $functions->is((int) $from, PlaceFunctions::TEST) ? $functions->nearest(PlaceFunctions::CLARIFY, (int) $from, $parents) : null;

                if ($to !== null && $to !== (int) $from) {
                    $rows[] = new TransferRow($lot, (int) $from, $to, DecimalText::stored($rest));
                }
            }
        }

        $moves = $rows === [] ? [] : ($this->bookings($today))->transfer($rows, $title, $ledger, $note, $this->reservedPlaces(), $this->boundLots(), 0, $this->reservations());

        return $this->modelWrite([...$tests, ...$moves]);
    }

    /**
     * D-1611 (Stefan 08.12. «Architekt hat versagt»): the way back of a test result — «Zurück in Test». The lots are
     * «ungetestet» again (their finding kept as note, D-1433), and what the result moved to «Klärung» goes back to its test
     * place as a Storno of just that lot's line pair (D-1036/D-1701, never undo). One act for all.
     *
     * @param list<int> $lots
     * @return array<string, mixed> the modeller's answer
     */
    public function reopenTests(array $lots, string $now, string $who): array
    {
        $queue = $this->configuredQueue();
        $s     = $this->structure();
        $table = $this->table('lot');
        $lots  = array_values(array_unique(array_filter(array_map('intval', $lots))));

        if ($lots === []) {
            throw StockError::nothingToBook();
        }

        $changes = [];

        foreach ($lots as $lot) {
            if (! $table->has($lot)) {
                throw StockError::noLot($lot);
            }

            $changes = [...$changes, ...$queue->reopen($lot, (string) ($table->first($lot, $s->field('lot_test_note')) ?? ''))];
        }

        $rows  = array_values((new Storno($this->structureWithKinds()))->testRouteRows($lots, $this->table('transaction'), $this->table('line'), $this->ledger(), $this->placeFunctions()));
        /* translators: %s: who took the result back, and when */
        $title = sprintf(__('Cancellation: Test: for clarification (%s)', 'taxmod-stock'), $who);
        $moves = $rows === [] ? [] : ($this->bookings($now))->transfer($rows, $title, $this->ledger(), $who . ', ' . $now, $this->reservedPlaces(), $this->boundLots(), 0, $this->reservations());

        return $this->modelWrite([...$changes, ...$moves]);
    }

    /**
     * RW1 (D-1611): the lots put away after their test in the last `$days` days, still where «Einlagern» put them — the
     * overview of the way back beside «Getestet – einlagern».
     *
     * @return array<int, array{row: \TaxmodStock\Core\TransferRow, deal: int, date: string}> lot → its Storno row and Vorgang
     */
    public function lotsPutAway(int $days = 28): array
    {
        if (! (new TestQueue($this->structure()))->isConfigured()) {
            return [];
        }

        $since = gmdate('Y-m-d', (int) strtotime(current_time('Y-m-d') . ' -' . max(1, $days) . ' days'));

        return (new Storno($this->structureWithKinds()))->putAwayRows($since, $this->table('transaction'), $this->table('line'), $this->ledger(), $this->placeFunctions());
    }

    /**
     * RW1 (D-1611, Stefan 22.12.): «Einlagern nach Test» taken back as a Storno, lot by lot — each lot goes back to the test
     * place it came from and stands in «Getestet – einlagern» again; the other lots of the same Vorgang stay where they went.
     *
     * @param list<int> $lots
     * @return array<string, mixed>
     */
    public function unstoreTested(array $lots, string $now, string $who): array
    {
        $lots = array_values(array_unique(array_filter(array_map('intval', $lots))));
        $open = $this->lotsPutAway(366);
        $rows = [];

        foreach ($lots as $lot) {
            if (! isset($open[$lot])) {
                throw StockError::nothingToBook();
            }

            $rows[] = $open[$lot]['row'];
        }

        if ($rows === []) {
            throw StockError::nothingToBook();
        }

        /* translators: %s: who took the put-away back, and when */
        $title = sprintf(__('Cancellation: Put away after test (%s)', 'taxmod-stock'), $who);

        return $this->modelWrite(($this->bookings($now))->transfer($rows, $title, $this->ledger(), $who . ', ' . $now, $this->reservedPlaces(), $this->boundLots(), 0, $this->reservations()));
    }

    /**
     * D-1611: the lots with a test result that did not pass — «Defekt», «Teilweise OK», «Wartung nötig» — still lying on a
     * test place or at «Klärung»: the overview of «Zurück in Test» beside «Getestet – einlagern».
     *
     * @return list<int>
     */
    public function lotsWithFinding(): array
    {
        $s     = $this->structure();
        $queue = new TestQueue($s);

        if (! $queue->isConfigured()) {
            return [];
        }

        $functions = $this->placeFunctions();
        $at        = array_flip([...$functions->with(PlaceFunctions::TEST), ...$functions->with(PlaceFunctions::CLARIFY)]);

        if ($at === []) {
            return [];
        }

        $failed = array_flip(array_map(static fn (TestResult $r): string => (string) $s->value($r->value), array_filter([TestResult::Defect, TestResult::Partial, TestResult::Maintenance], static fn (TestResult $r): bool => $s->hasValue($r->value))));
        $lots   = $this->table('lot');
        $field  = $s->field('lot_condition');
        $out    = [];

        foreach ($this->ledger()->stockByPlace() as $lot => $places) {
            if (isset($failed[(string) ($lots->first((int) $lot, $field) ?? '')]) && array_intersect_key(array_filter($places, static fn (float $q): bool => $q > 0.0), $at) !== []) {
                $out[] = (int) $lot;
            }
        }

        return $out;
    }

    /**
     * D-1503: the lots that passed and still lie on a test place inside the goods receipt — «Einlagern» takes them on.
     *
     * @return list<int>
     */
    public function lotsToStore(): array
    {
        $functions = $this->placeFunctions();
        $s         = $this->structure();
        $queue     = new TestQueue($s);

        if (! $queue->isConfigured()) {
            return [];
        }

        $inbound = array_flip(array_intersect($functions->with(PlaceFunctions::TEST), $functions->with(PlaceFunctions::INBOUND)));

        if ($inbound === []) {
            return [];
        }

        $failed = array_map(static fn (TestResult $r): string => (string) $s->value($r->value), [TestResult::Defect, TestResult::Partial, TestResult::Maintenance]);
        $lots   = $this->table('lot');
        $field  = $s->field('lot_condition');
        $out    = [];

        foreach ($this->ledger()->stockByPlace() as $lot => $at) {
            $condition = (string) ($lots->first((int) $lot, $field) ?? '');

            if (array_intersect_key(array_filter($at, static fn (float $q): bool => $q > 0.0), $inbound) !== [] && $condition !== '' && ! in_array($condition, $failed, true)
                && $this->blockedLots([(int) $lot]) === []) {
                $out[] = (int) $lot;
            }
        }

        sort($out);

        return $out;
    }

    /**
     * D-1503 «Einlagern» after the test: from the test place to where the material is stored — its own Standard-Lagerort,
     * else its group's (D-972, D-1259); the target is read from what is stored, no field of its own. One Umbuchung (D-1233).
     *
     * @param list<int> $lots
     * @return array<string, mixed> the modeller's answer, with its change number as `act`
     */
    public function storeTested(array $lots, string $today, string $title): array
    {
        $lots = array_values(array_unique(array_filter(array_map('intval', $lots))));
        $this->guardUnblocked($lots);

        $functions = $this->placeFunctions();
        $ledger    = $this->ledger();
        $things    = array_filter(array_map(static fn (int $lot): ?int => $ledger->thingOf($lot), array_combine($lots, $lots) ?: []));
        $usual     = $this->usualPlaces(array_values(array_unique($things)));
        $rows      = [];

        foreach ($lots as $lot) {
            $to = $usual[$things[$lot] ?? 0] ?? 0;

            if ($to <= 0) {
                throw StockError::notALocation(0);
            }

            foreach ($ledger->placesOf($lot) as $from => $rest) {
                if ($rest > 0.0 && (int) $from !== $to && $functions->is((int) $from, PlaceFunctions::TEST)) {
                    $rows[] = new TransferRow($lot, (int) $from, $to, DecimalText::stored($rest));
                }
            }
        }

        if ($rows === []) {
            // e2e 12.12.: say why — every lot already lies at the place chosen.
            // Nacht-Review 12.12.: this method has no `$lotsAt` (the line came from {@see moveLotsHome()}); its lots are `$lots`.
            throw $lots !== [] ? StockError::samePlace($lots[0]) : StockError::nothingToBook();
        }

        return $this->modelWrite(($this->bookings($today))->transfer($rows, $title, $ledger, '', $this->reservedPlaces(), $this->boundLots(), 0, $this->reservations()));
    }

    /**
     * Where each material is stored when nothing else is said — the place {@see receiptLocations()} proposes without a test.
     *
     * @param list<int> $things
     * @return array<int, int> material → location record, 0 where none
     */
    public function usualPlaces(array $things): array
    {
        $s        = $this->structure();
        $nodes    = $this->modelNodesOf($things);
        $settings = $this->locationSettings(array_values($nodes));
        $rules    = new LocationRules($settings->branches, array_map(static fn (int $place): array => [], $settings->branches), $settings->unreferenced, $s->value('location_default'));
        $lager    = $this->table('lager');
        $all      = $this->things();
        $out      = [];

        foreach ($things as $thing) {
            $record      = $all->lagerOf($thing);
            $own         = $record !== null && $s->hasField('lager_location') ? (int) $lager->first($record, $s->field('lager_location')) : 0;
            $out[$thing] = $rules->propose($own > 0 ? $own : null, $nodes[$thing] ?? null);
        }

        return $out;
    }

    private function configuredQueue(): TestQueue
    {
        $queue = new TestQueue($this->structure());

        if (! $queue->isConfigured()) {
            throw StockError::notConfigured('fields.lot_condition, lot_tested_on, lot_test_note');
        }

        return $queue;
    }

    /**
     * D-1419 «Verschrotten …»: the lots leave whole, from every place they lie at, as one Vorgang «Defekt/Ausschuss»
     * (kind_scrap, D-1302) with the order as Bezug and the reason as description; their test report says «defekt» with
     * that reason in the same act — so an untested board is freed by its result, never by skipping the block (D-1342).
     *
     * @param list<int> $lots
     * @return int the Vorgang
     */
    public function scrapLots(array $lots, int $reference, string $reason, string $today, string $title): int
    {
        $s     = $this->structureWithKinds();
        $queue = new TestQueue($s);

        if (! $s->hasValue('kind_scrap')) {
            throw StockError::notConfigured('values.kind_scrap');
        }

        if ($reference <= 0) {
            throw StockError::noSubject();
        }

        $changes = $queue->isConfigured() ? $this->testChanges($queue, $lots, TestResult::Defect, $reason, $today, [], $reference) : [];
        $stock   = $this->ledger()->stockByPlace();
        $rows    = [];

        foreach ($lots as $lot) {
            foreach ($stock[$lot] ?? [] as $place => $quantity) {
                $rows[] = ['lot' => $lot, 'place' => (int) $place, 'quantity' => -$quantity];
            }
        }

        if ($rows === []) {
            throw StockError::nothingToBook();
        }

        return $this->dealOf($this->modelWrite([...$changes, ...(new Bookings($s, $today, $this->quantityParts()))->build($rows, $reference, $title, $s->value('kind_scrap'), $reason)]));
    }

    /**
     * @param list<int> $lots
     * @param array<int, list<\TaxmodStock\Core\ProtocolStep>> $steps lot → the step results of this test (B25), [] for none
     * @return list<array<string, mixed>>
     */
    private function testChanges(TestQueue $queue, array $lots, ?TestResult $result, string $note, string $today, array $steps = [], int $order = 0): array
    {
        $lots     = array_values(array_unique(array_filter(array_map('intval', $lots))));
        $table    = $this->table('lot');
        $protocol = new \TaxmodStock\Core\TestProtocol($this->structure());

        if ($lots === []) {
            throw StockError::nothingToBook();
        }

        $changes = [];

        foreach ($lots as $lot) {
            if (! $table->has($lot)) {
                throw StockError::noLot($lot);
            }

            // D-1433: no result is «back to test» — untested and blocked again.
            $changes = [...$changes, ...($result === null ? $queue->reopen($lot, $note) : $queue->record($lot, $result, $note, $today))];
            // B25/INF-128: each test a protocol of its own beside the current state, where the model keeps them.
            $changes = [...$changes, ...$protocol->changes($lot, $result, $note, $today, $order, $steps[$lot] ?? [], $protocol->isConfigured() ? $table->all($lot, $this->structure()->field('lot_protocols')) : [])];
        }

        return $changes;
    }

    /**
     * D-1342 (QK status): the lots that are blocked — waiting for their test. Derived, never stored: a lot is blocked while
     * its condition is «ungetestet», or empty while its material lies in a branch with «Test nach Wareneingang» (D-1002).
     * An entered test result frees it, «defekt» too.
     *
     * @param list<int> $lots
     * @return list<int> the blocked ones among them
     */
    public function blockedLots(array $lots): array
    {
        $s = $this->structure();

        if ($lots === [] || ! $s->hasField('lot_condition')) {
            return [];
        }

        $table     = $this->recordsOf('lot', $lots);
        $untested  = $s->hasValue('condition_untested') ? (string) $s->value('condition_untested') : null;
        $condition = static fn (int $lot): string => (string) ($table->first($lot, $s->field('lot_condition')) ?? '');
        $empty     = array_values(array_filter($lots, static fn (int $lot): bool => $condition($lot) === ''));
        $out       = array_values(array_filter($lots, static fn (int $lot): bool => $untested !== null && $condition($lot) === $untested));

        if ($empty !== []) {
            // D-1552: per lot, so a filter on the lot, its purchase or its process counts.
            $required = $this->testRequiredForLots($empty);
            $queue    = new TestQueue($s);

            foreach ($empty as $lot) {
                if ($queue->needsTest($required[$lot] ?? false, '')) {
                    $out[] = $lot;
                }
            }
        }

        return $out;
    }

    /** D-1342: refuses an act on a blocked lot — moving, using, selling, reserving — naming it. */
    private function guardUnblocked(array $lots): void
    {
        $lots    = array_values(array_unique(array_map('intval', $lots)));
        $reasons = $this->blockReasons($lots);

        if ($reasons !== []) {
            throw StockError::lotBlockedFor((int) array_key_first($reasons), (string) reset($reasons));
        }

        $blocked = $this->blockedLots($lots);

        if ($blocked !== []) {
            throw StockError::lotBlocked($blocked[0]);
        }
    }

    /**
     * Every blocked lot among `$lots`: blocked by condition or test (D-1342) or with a reason of its own or its place (stage 1.2
     * «Sperren mit Grund») — the one list free stock, picking and reserving leave out.
     *
     * @param list<int> $lots
     * @return list<int>
     */
    public function lockedLots(array $lots): array
    {
        return array_values(array_unique([...$this->blockedLots($lots), ...array_keys($this->blockReasons($lots))]));
    }

    /**
     * Stage 1.2 «Sperren mit Grund» (provisional until the fields are in the model): why a lot is blocked — its own reason, else
     * the reason of a place it lies at. A lot without either is not named.
     *
     * @param list<int> $lots
     * @return array<int, string> lot → reason
     */
    public function blockReasons(array $lots): array
    {
        $s = $this->structure();

        if ($lots === [] || (! $s->hasField('lot_block_reason') && ! $s->hasField('location_block_reason'))) {
            return [];
        }

        $own    = $s->hasField('lot_block_reason') ? $this->recordsOf('lot', $lots) : null;
        $ledger = $this->ledger();
        $places = [];

        foreach ($lots as $lot) {
            $places += array_fill_keys(array_keys($ledger->placesOf($lot)), true);
        }

        $placeTable = $s->hasField('location_block_reason') && $places !== [] ? $this->recordsOf('location', array_keys($places)) : null;
        $out        = [];

        foreach ($lots as $lot) {
            $reason = trim((string) ($own?->first($lot, $s->field('lot_block_reason')) ?? ''));

            foreach ($reason === '' && $placeTable !== null ? array_keys($ledger->placesOf($lot)) : [] as $place) {
                $reason = trim((string) ($placeTable->first((int) $place, $s->field('location_block_reason')) ?? ''));

                if ($reason !== '') {
                    break;
                }
            }

            if ($reason !== '') {
                $out[$lot] = $reason;
            }
        }

        return $out;
    }

    /**
     * Stage 1.2: blocks a lot or a place with a reason, or releases it with an empty reason — one act, its undo the way back.
     *
     * @return array<string, mixed>
     */
    public function setBlock(string $kind, int $record, string $reason): array
    {
        $s     = $this->structure();
        $role  = $kind === 'location' ? 'location_block_reason' : 'lot_block_reason';
        $table = $kind === 'location' ? 'location' : 'lot';

        if (! $s->hasField($role)) {
            throw StockError::notConfigured($role);
        }

        if (! $this->table($table)->has($record)) {
            throw $kind === 'location' ? StockError::notALocation($record) : StockError::noLot($record);
        }

        return $this->write([['op' => 'set_values', 'record' => (string) $record, 'values' => [(string) $s->field($role) => trim($reason) === '' ? [] : [trim($reason)]]]]);
    }

    /**
     * «Umbuchen» (D-1039): a quantity of a lot from the place it lies at to another, as a Vorgang «Umbuchung» with the
     * lines «− old place, + new place» — also when the whole lot moves. Replaces writing the lot's «Lagerort» (0.10.x).
     *
     * @return array<string, mixed>
     */
    public function moveLot(int $lot, int $from, int $location, string $quantity, string $today, string $title, bool $emptySource = false, string $found = ''): array
    {
        $this->guardUnblocked([$lot]);

        if (! $this->table('lot')->has($lot)) {
            throw StockError::noLot($lot);
        }

        if (! $this->table('location')->has($location)) {
            throw StockError::notALocation($location);
        }

        return $this->writeTransfer([new TransferRow($lot, $from, $location, $quantity)], $today, $title, $this->ledger(), $emptySource, $found);
    }

    /**
     * Umbuchung #140497: the other lots of the moved lots' material still lying at the place, which «Quelle danach leer»
     * would book out besides the moved ones.
     *
     * @param list<int> $moved
     * @return array<int, float> lot → rest at the place
     */
    public function otherLotsAt(array $moved, int $place): array
    {
        return $this->ledger()->otherLotsAt($moved, $place);
    }

    /** D-1438: what the system holds of the lot's material at the place — all its lots there together. */
    public function restOfThingAt(int $lot, int $place): float
    {
        $ledger = $this->ledger();
        $rest   = 0.0;

        foreach ($ledger->lotsOf((int) $ledger->thingOf($lot)) ?: [$lot] as $one) {
            $rest += $ledger->restAt($one, $place);
        }

        return $rest;
    }

    /**
     * D-1414: an «Umbuchung», and with «Quelle danach leer» what is left of its lots at the source booked out as a Vorgang
     * «Inventur» (kind_count, D-1382) — both in one write, so one undo takes both back.
     *
     * D-1438: «leer» is always the moved material at that place — every lot of it there, not only the moved one. $found
     * is the answer «Noch dort» to the question «Platz leer?»: that much is booked back in at the source as «Inventur».
     *
     * @param list<TransferRow> $rows
     * @return array<string, mixed>
     */
    private function writeTransfer(array $rows, string $today, string $title, Ledger $ledger, bool $emptySource, string $found = ''): array
    {
        $bookings = $this->bookings($today);
        $changes  = $bookings->transfer($rows, $title, $ledger, '', $this->reservedPlaces(), $this->boundLots(), 0, $this->reservations());

        $foundQuantity = $emptySource ? 0.0 : (float) DecimalText::typed($found);

        if ($foundQuantity > 1e-9) {
            $first   = $rows[0];
            $changes = [...$changes, ...$bookings->correction([['lot' => $first->lot, 'thing' => 0, 'purchase' => 0, 'place' => $first->from, 'value' => null,
                'quantity' => DecimalText::stored($foundQuantity), 'name' => (string) ($this->table('lot')->first($first->lot, $this->structure()->field('label')) ?? '')]],
                'Inventur: Platz nach Umbuchen nicht leer', 'Noch dort nach Umbuchen')];
        }

        if (! $emptySource) {
            return $this->modelWrite($changes);
        }

        $source = [];

        foreach ($rows as $row) {
            foreach ($ledger->lotsOf((int) $ledger->thingOf($row->lot)) ?: [$row->lot] as $lot) {
                $source[] = [$lot, $row->from];
            }
        }

        $lots   = $this->table('lot');
        $s      = $this->structure();
        $moved  = [];
        $rest   = [];

        foreach ($rows as $row) {
            $moved[$row->lot . ':' . $row->from] = ($moved[$row->lot . ':' . $row->from] ?? 0.0) + (float) DecimalText::typed($row->quantity);
        }

        foreach ([...array_map(static fn (TransferRow $r): array => [$r->lot, $r->from], $rows), ...$source] as [$lot, $place]) {
            $key = $lot . ':' . $place;

            if (isset($rest[$key])) {
                continue;
            }

            $left = $ledger->restAt($lot, $place) - ($moved[$key] ?? 0.0);

            if ($left > 1e-9) {
                $rest[$key] = ['lot' => $lot, 'thing' => 0, 'purchase' => 0, 'place' => $place, 'value' => null,
                    'quantity' => '-' . DecimalText::stored($left), 'name' => (string) ($lots->first($lot, $s->field('label')) ?? '')];
            }
        }

        if ($rest !== []) {
            $changes = [...$changes, ...$bookings->correction(array_values($rest), 'Inventur: Quelle nach Umbuchen leer', 'Quelle nach Umbuchen leer')];
        }

        return $this->modelWrite($changes);
    }

    /**
     * Umbuchung #140497, answer «Alle mitnehmen»: the moved quantity as asked (oldest of $lots first) and every other lot of the
     * material at the place whole along with it — one Vorgang «Umbuchung»; the place is empty after it, nothing booked out.
     *
     * @param list<int> $lots
     * @return array<string, mixed>
     */
    public function moveLotsWithOthers(array $lots, int $from, int $location, string $quantity, string $today, string $title): array
    {
        $ledger = $this->ledger();
        $others = $ledger->otherLotsAt($lots, $from);
        $this->guardUnblocked([...$lots, ...array_keys($others)]);

        if (! $this->table('location')->has($location)) {
            throw StockError::notALocation($location);
        }

        $left = (float) DecimalText::typed($quantity);
        $rows = [];
        sort($lots);

        foreach ($lots as $lot) {
            if (! $this->table('lot')->has($lot)) {
                throw StockError::noLot($lot);
            }

            $take = min($left, $ledger->restAt($lot, $from));

            if ($take > 0.0) {
                $rows[] = new TransferRow($lot, $from, $location, DecimalText::stored($take));
                $left  -= $take;
            }
        }

        if ($rows === [] || $left > 1e-9) {
            throw StockError::nothingToBook();
        }

        foreach ($others as $lot => $rest) {
            $rows[] = new TransferRow($lot, $from, $location, DecimalText::stored($rest));
        }

        // «Quelle danach leer» still holds for the rest of the moved lots themselves.
        return $this->writeTransfer($rows, $today, $title, $ledger, true);
    }

    /**
     * D-1181: «Umbuchen» of a line standing for several lots of the same data at one place — the quantity from them, oldest
     * lot first, as one Vorgang «Umbuchung».
     *
     * @param list<int> $lots
     * @return array<string, mixed>
     */
    public function moveLots(array $lots, int $from, int $location, string $quantity, string $today, string $title, bool $emptySource = false, string $found = ''): array
    {
        $this->guardUnblocked($lots);

        if (! $this->table('location')->has($location)) {
            throw StockError::notALocation($location);
        }

        $ledger = $this->ledger();
        $left   = (float) DecimalText::typed($quantity);
        $rows   = [];
        sort($lots);

        foreach ($lots as $lot) {
            if (! $this->table('lot')->has($lot)) {
                throw StockError::noLot($lot);
            }

            $take = min($left, $ledger->restAt($lot, $from));

            if ($take > 0.0) {
                $rows[] = new TransferRow($lot, $from, $location, DecimalText::stored($take));
                $left  -= $take;
            }
        }

        if ($rows === [] || $left > 1e-9) {
            throw StockError::nothingToBook();
        }

        // D-1438: with «Quelle danach leer» every lot of the material at the place counts, also one nothing was taken from.
        return $this->writeTransfer($rows, $today, $title, $ledger, $emptySource, $found);
    }

    /**
     * «An Standard-Lagerort» for the ticked lots of «Platzbestand» (Stefan 30.11. 20:27): each lot whole to its material's
     * {@see homePlaces()}; one without stops the act and is named. One Vorgang «Umbuchung», one write.
     *
     * @param list<array{0: int, 1: int}> $lotsAt lot and the place it lies at
     * @return array<string, mixed>
     */
    public function moveLotsHome(array $lotsAt, string $today, string $title): array
    {
        $ledger = $this->ledger();
        $homes  = $this->homePlaces(array_values(array_unique(array_filter(array_map(static fn (array $at): ?int => $ledger->thingOf($at[0]), $lotsAt)))));
        $to     = [];
        $none   = [];

        foreach ($lotsAt as [$lot, $from]) {
            $home = $homes[$ledger->thingOf($lot) ?? 0] ?? 0;

            if ($home > 0) {
                $to[$home][] = [$lot, $from];
            } else {
                $none[] = $lot;
            }
        }

        if ($none !== []) {
            throw StockError::noStandardPlace(array_values(array_unique($none)));
        }

        $this->guardUnblocked(array_column($lotsAt, 0));
        $rows = [];

        foreach ($to as $home => $lots) {
            foreach ($lots as [$lot, $from]) {
                $rest = $ledger->restAt($lot, $from);

                if ($rest > 0.0 && $from !== $home) {
                    $rows[] = new TransferRow($lot, $from, $home, DecimalText::stored($rest));
                }
            }
        }

        if ($rows === []) {
            // e2e 12.12.: say why — every lot already lies at the place chosen.
            throw $lotsAt !== [] ? StockError::samePlace((int) $lotsAt[0][0]) : StockError::nothingToBook();
        }

        return $this->modelWrite(($this->bookings($today))->transfer($rows, $title, $ledger, '', $this->reservedPlaces(), $this->boundLots(), 0, $this->reservations()));
    }

    /**
     * Stefan 30.11. 20:27 «Standard-Lagerort, sonst selbst wählen», Wareneingang nie: each material's first Standard-Lagerort
     * that is no goods-receipt place; a material without one is left out.
     *
     * @param list<int> $things
     * @return array<int, int> material → place
     */
    public function homePlaces(array $things): array
    {
        $functions = $this->placeFunctions();
        $out       = [];

        foreach ($this->standardPlaces($things) as $thing => $places) {
            foreach ($places as $place) {
                if (! $functions->is($place, PlaceFunctions::INBOUND) && $this->table('location')->has($place)) {
                    $out[$thing] = $place;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * D-1224: «Umbuchen nach …» for the ticked lots of «Platzbestand» — each lot whole, from the place it lies at, to one
     * place: one Vorgang «Umbuchung», one write.
     *
     * @param list<array{0: int, 1: int}> $lotsAt lot and the place it lies at
     * @return array<string, mixed>
     */
    public function moveLotsWhole(array $lotsAt, int $location, string $today, string $title): array
    {
        $this->guardUnblocked(array_column($lotsAt, 0));

        if (! $this->table('location')->has($location)) {
            throw StockError::notALocation($location);
        }

        $ledger = $this->ledger();
        $rows   = [];

        foreach ($lotsAt as [$lot, $from]) {
            if (! $this->table('lot')->has($lot)) {
                throw StockError::noLot($lot);
            }

            $rest = $ledger->restAt($lot, $from);

            if ($rest > 0.0 && $from !== $location) {
                $rows[] = new TransferRow($lot, $from, $location, DecimalText::stored($rest));
            }
        }

        if ($rows === []) {
            // e2e 12.12.: say why — every lot already lies at the place chosen.
            throw $lotsAt !== [] ? StockError::samePlace((int) $lotsAt[0][0]) : StockError::nothingToBook();
        }

        return $this->modelWrite(($this->bookings($today))->transfer($rows, $title, $ledger, '', $this->reservedPlaces(), $this->boundLots(), 0, $this->reservations()));
    }

    /**
     * Stefan 22.12. (bulk «Umbuchen nach …» on «Eingebucht»): as {@see moveLotsWhole()}, but never for a lot lying in a reserved
     * area (project box, «Produktion», sale box) or named by a reservation — moved out it would end that reservation unasked
     * (D-1582). Refused and named; such a lot is moved at the lot itself.
     *
     * @param list<array{0: int, 1: int}> $lotsAt lot and the place it lies at
     * @return array<string, mixed>
     */
    public function moveReceivedLots(array $lotsAt, int $location, string $today, string $title): array
    {
        $this->reservedPlaces()->checkBulkTransfer($lotsAt, $this->boundLots());

        return $this->moveLotsWhole($lotsAt, $location, $today, $title);
    }

    /**
     * D-1637 «Falsches Material»: the lots, their purchases and the purchases' other lots of the same material go to `$to`, in
     * one act (D-1410). The way back is the same step to the old material (D-1611).
     *
     * @param list<int> $lots
     * @return array<string, mixed>
     */
    public function changeLotMaterial(array $lots, int $to): array
    {
        $this->checkThings([$to]);

        return $this->modelWrite(\TaxmodStock\Core\MaterialChange::changes(
            $this->structure(),
            $lots,
            $to,
            $this->table('lot'),
            $this->table('purchase'),
            $this->producedLots(),
            $this->boundLots()
        ));
    }

    /**
     * The Umbuchung asked for over MCP (Prüftor 2026-11-20, Stefan's THT box 20:31): the same Vorgang «Umbuchung» as the screens,
     * every row a lot, the place it lies at, where it goes and how much (empty: all that lies there). All rows are checked first,
     * all or nothing, one write — D-1233: a lot's place changes only so.
     *
     * @param list<array{lot?: int, from?: int, to?: int, quantity?: string}> $rows
     * @return array<string, mixed>
     */
    public function bookTransfers(array $rows, string $note, string $today): array
    {
        $note = trim($note);

        if ($note === '') {
            throw new \InvalidArgumentException('An Umbuchung needs a note saying why.');
        }

        $lots   = $this->table('lot');
        $places = $this->table('location');
        $ledger = $this->ledger();
        $moves  = TransferRequest::rows($rows, $lots->has(...), $places->has(...), $ledger->restAt(...));

        if ($moves === []) {
            throw StockError::nothingToBook();
        }

        $this->guardUnblocked(array_map(static fn (TransferRow $move): int => $move->lot, $moves));

        return $this->modelWrite(($this->bookings($today))->transfer($moves, 'Umbuchung: ' . $note, $ledger, '', $this->reservedPlaces(), $this->boundLots(), 0, $this->reservations()));
    }

    /**
     * «Umbuchen nach …» for several materials at once (his wish 2026-11-03: «3 material wählen alle umbuchen nach»): all
     * of each one, every lot from every place it lies at, to one place — one Vorgang «Umbuchung», one write.
     *
     * @param list<int> $things
     * @return array<string, mixed>
     */
    public function moveThings(array $things, int $location, string $today, string $title): array
    {
        if (! $this->table('location')->has($location)) {
            throw StockError::notALocation($location);
        }

        $ledger = $this->ledger();
        $rows   = [];

        foreach ($things as $thing) {
            foreach ($ledger->lotsOf($thing) as $lot) {
                foreach ($ledger->placesOf($lot) as $place => $quantity) {
                    if ($quantity > 0.0 && (int) $place !== $location) {
                        $rows[] = new TransferRow($lot, (int) $place, $location, DecimalText::stored($quantity, 3));
                    }
                }
            }
        }

        if ($rows === []) {
            throw StockError::nothingToBook();
        }

        $this->guardUnblocked(array_map(static fn (TransferRow $row): int => $row->lot, $rows));

        return $this->modelWrite(($this->bookings($today))->transfer($rows, $title, $ledger, '', $this->reservedPlaces(), $this->boundLots(), 0, $this->reservations()));
    }

    /**
     * D-1036: an Umbuchung taken back as a Storno — the goods go back where they lay; who did it and when stand in the
     * Storno's description and date.
     *
     * @return array<string, mixed>
     */
    public function cancelTransfer(int $deal, string $now, string $who): array
    {
        $s     = $this->structure();
        $deals = $this->table('transaction');
        $rows  = (new Storno($s))->transferRows($deal, $deals, $this->table('line'), $this->ledger());
        /* translators: %s: the name of the Vorgang taken back */
        $title = sprintf(__('Cancellation: %s', 'taxmod-stock'), (string) ($deals->first($deal, $s->field('label')) ?? '#' . $deal));

        // The way back is an Umbuchung too: it may not carry reserved goods into a reserved area (D-1082).
        return $this->modelWrite(($this->bookings($now))->transfer($rows, $title, $this->ledger(), $who . ', ' . $now, $this->reservedPlaces(), $this->boundLots(), 0, $this->reservations()));
    }

    /**
     * Stage 1.2 «ein Storno-Baustein für alle Buchungsarten»: one way back for every Vorgang — the kind decides which Storno
     * runs (Umbuchung/Umlagerung, Reservierung, Inventur, Verbrauch with its sub-kinds, loss, scrap and build). A sale goes
     * back only with its sale, a receipt only by «Wareneingang rückgängig» — both refused here with their way. The Storno
     * itself stays the counter-booking with line_reverses (D-1036).
     *
     * @return array{kind: string, way: string} without $book; with it plus storno (the Storno's id)
     */
    public function cancelDeal(int $deal, ?int $line, string $now, string $who, bool $book = true): array
    {
        $s    = $this->structureWithKinds();
        $kind = (int) $this->table('transaction')->first($deal, $s->field('transaction_kind'));
        $is   = static fn (string $value): bool => $s->hasValue($value) && $kind === $s->value($value);
        $way  = match (true) {
            $kind <= 0                                                 => throw StockError::notCancellable($deal),
            $is('kind_sale'), $is('kind_receipt')                      => throw StockError::notCancellable($deal),
            $is('kind_transfer'), $is('kind_relocation')               => 'transfer',
            $is('kind_reservation')                                    => 'reservation',
            $is('kind_count')                                          => 'count',
            $s->isConsumption($kind), $is('kind_loss'), $is('kind_scrap'), $is('kind_build'), $is('kind_dismantle') => 'consumption',
            default                                                    => throw StockError::notCancellable($deal),
        };

        if (! $book) {
            return ['kind' => $way, 'way' => $way, 'forecast' => $this->cancelForecast($deal)];
        }

        $answer = match ($way) {
            'transfer'    => $this->cancelTransfer($deal, $now, $who),
            'reservation' => $this->cancelReservation($deal, $line, $now, $who),
            'count'       => $this->cancelCount($deal, $line, $now, $who),
            default       => $this->cancelConsumption($deal, $now, $who),
        };

        return ['kind' => $way, 'way' => $way, 'storno' => $this->dealOf($answer)];
    }

    /**
     * Plan 1.2 «Prognose-Knopf» (provisional): what taking back a Vorgang would do before it is done — per material the change
     * of stock, and where that leaves less than is reserved, the reservations and sales of that material it would hit («löst
     * 2 Reservierungen, trifft Verkauf V-88»). Read only; an Umbuchung changes no total and so hits nothing here.
     *
     * @return array{changes: array<int, float>, short: array<int, float>, hits: list<array{thing: int, reservation: int, label: string, subject: int, quantity: float}>}
     */
    public function cancelForecast(int $deal): array
    {
        $s      = $this->structureWithKinds();
        $deals  = $this->table('transaction');
        $lines  = $this->table('line');
        $ledger = $this->ledger();
        $change = [];

        if ($s->hasValue('kind_reservation') && (int) $deals->first($deal, $s->field('transaction_kind')) === $s->value('kind_reservation')) {
            return ['changes' => [], 'short' => [], 'hits' => []];
        }

        foreach (array_map('intval', $deals->all($deal, $s->field('transaction_lines'))) as $line) {
            $thing = $ledger->thingOf((int) $lines->first($line, $s->field('line_lot')));

            if ($thing !== null) {
                $change[$thing] = ($change[$thing] ?? 0.0) - (float) $lines->first($line, $s->field('line_quantity'));
            }
        }

        $change   = array_filter($change, static fn (float $q): bool => abs($q) > 0.0000001);
        $reserved = null;
        $short    = [];
        $hits     = [];
        $heads    = null;

        foreach ($change as $thing => $delta) {
            if ($delta >= 0.0) {
                continue;
            }

            // Read only when a Storno takes stock away — a consumption's Storno, the common case, gives back and asks nothing.
            $reserved ??= $this->reservedByThing();
            $free       = $ledger->stockOf($thing) - ($reserved[$thing] ?? 0.0);

            if ($free + $delta >= -0.0000001) {
                continue;
            }

            $short[$thing] = -($free + $delta);
            $heads       ??= $this->reservations()->all();

            foreach ($this->reservations()->ofThing($thing) as $reservation => $quantity) {
                $hits[] = ['thing' => $thing, 'reservation' => $reservation, 'label' => (string) ($heads[$reservation]['label'] ?? ''), 'subject' => (int) ($heads[$reservation]['subject'] ?? 0), 'quantity' => $quantity];
            }
        }

        return ['changes' => $change, 'short' => $short, 'hits' => $hits];
    }

    /** D-1615: {@see cancelTransfer()} answering the Storno's id, as {@see cancelLoss()} does. */
    public function cancelTransferDeal(int $deal, string $now, string $who): int
    {
        return $this->dealOf($this->cancelTransfer($deal, $now, $who));
    }

    /** D-1027: purchasing — demand, source, order per supplier. */
    public function purchasing(): Purchasing
    {
        return new Purchasing($this->structureWithKinds(), current_time('Y-m-d'), $this->quantityParts(), $this->shopsFor(...));
    }

    /**
     * «Nachbestellen»: what is missing, in the unit the Lager counts the material in, into an open demand or a new one. A
     * material bought in packs of the Lager (D-1178) is ordered in whole packs (Prüftor-Befund #14); a strip is counted as a
     * strip already (D-1724). Manufacturing hands its shortfall in pieces.
     *
     * Stefan 07.12.: `$reference` names what the positions are wanted for (a production order, project or sale), so the
     * staging can show how far each is — announced, ordered, received.
     *
     * @param array<int, string> $quantities thing → quantity in the material's stock unit
     * @return array<string, mixed>
     */
    public function reorder(array $quantities, ?int $demand, string $newName, int $reference = 0): array
    {
        $this->checkThings(array_keys($quantities));
        $units = $this->boughtUnits(array_keys($quantities));

        foreach ($units as $thing => $unit) {
            $quantities[$thing] = (string) $unit->unitsFor((float) Quantity::positive((string) $quantities[$thing]));
        }

        return $this->addToDemand($quantities, $demand, $newName, $reference);
    }

    /**
     * Stefan 07.12. «dann weiß ich, wie weit jeder Auftrag ist»: per Bezug and material what is announced, in a supplier's
     * draft and ordered but not yet received — in the material's stock unit, packs counted as their content (D-1178).
     *
     * @param list<int> $references
     * @return array<int, array<int, array{announced: float, drafted: float, ordered: float}>>
     */
    public function supplyOf(array $references): array
    {
        // Review 10.12. (order page of the Fertigung, live 5–13 s): only the purchases wanted for these Bezüge are read, along
        // the reference — the whole purchase node was 36 000 value rows for a handful of positions. Whole where it is read already
        // or the modeller cannot follow references; a position of another Bezug reads as «no Bezug» and is left out, as before.
        $bought    = $this->structure()->hasField('purchase_reference') ? $this->referringTo($references, 'purchase_reference', 'purchase') : null;
        $purchases = $bought === null ? $this->table('purchase') : $this->recordsOf('purchase', $bought);
        $supply    = $bought === [] ? [] : $this->purchasing()->supplyOf($references, $this->table('order'), $purchases, $this->receivedPurchases());
        $things = [];

        foreach ($supply as $rows) {
            $things += array_fill_keys(array_keys($rows), true);
        }

        $units = $things === [] ? [] : $this->boughtUnits(array_keys($things));

        foreach ($supply as $reference => $rows) {
            foreach ($rows as $thing => $stages) {
                $unit = $units[$thing] ?? null;

                if ($unit !== null) {
                    $supply[$reference][$thing] = array_map(static fn (float $n): float => $n * $unit->content, $stages);
                }
            }
        }

        return $supply;
    }

    /**
     * The things with their quantities as bought units into an open demand or a new one; each thing must be a material in the tree.
     *
     * @param array<int, string> $quantities thing → quantity in bought units
     * @return array<string, mixed>
     */
    public function addToDemand(array $quantities, ?int $demand, string $newName, int $reference = 0): array
    {
        $this->checkThings(array_keys($quantities));
        $labels = $this->recordLabels(array_keys($quantities));
        $rows   = [];

        foreach ($quantities as $thing => $quantity) {
            $rows[$thing] = ['label' => $labels[$thing] ?? '', 'quantity' => $quantity] + ($reference > 0 ? ['reference' => $reference] : []);
        }

        $result = $this->modelWrite($this->purchasing()->reorder($rows, $demand, $newName, $this->table('order'), $this->table('purchase')));
        // Stefan 01.01.2027 «dass ich dann in den Bedarf lande»: the demand the things went into — the chosen one, or the new one
        // (Purchasing::reorder names it `b<n>`).
        $made = array_filter((array) ($result['refs'] ?? []), static fn (int|string $id, int|string $ref): bool => preg_match('/^b\d+$/', (string) $ref) === 1, ARRAY_FILTER_USE_BOTH);

        return $result + ['demand' => $demand ?? (int) (reset($made) ?: 0)];
    }

    /**
     * D-1130: «Nochmal bestellen» — the materials and quantities of an order or demand as a new demand; the original stays as
     * it is. A position without a material has nothing to order again and stays behind.
     *
     * @return array<string, mixed>
     */
    public function reorderOrder(int $order): array
    {
        $s         = $this->structure();
        $orders    = $this->table('order');
        $purchases = $this->table('purchase');

        if (! $orders->has($order)) {
            throw StockError::notADemand($order);
        }

        $quantities = [];
        $lines      = $orders->all($order, $s->field('order_lines'));

        // D-1320 ergänzt: a finished demand holds nothing of its own — its materials are the positions it passed on.
        if ($lines === [] && $s->hasField('purchase_demand')) {
            $lines = array_values(array_filter($purchases->ids(), static fn (int $id): bool => (int) $purchases->first($id, $s->field('purchase_demand')) === $order));
        }

        foreach ($lines as $line) {
            $thing = (int) ($purchases->first((int) $line, $s->field('purchase_model')) ?? 0);

            if ($thing > 0) {
                $quantities[$thing] = QuantityParts::text((float) ($quantities[$thing] ?? 0) + max(1.0, (float) ($purchases->first((int) $line, $s->field('purchase_quantity')) ?? 1)));
            }
        }

        $label = trim((string) $orders->first($order, $s->field('label')));

        return $this->addToDemand($quantities, null, sprintf(/* translators: %s: name of the original order */ __('%s (again)', 'taxmod-stock'), $label === '' ? '#' . $order : $label));
    }

    /**
     * Stefan 12.12. (Karte «Zuordnen, bleibt im Bedarf»): a hit chosen in a position's offers (🔍) only assigns — the shop's
     * number becomes the material's «Bezugsquelle», the shop a column of the demand («Angefragt bei») and the price, in euro,
     * a kept offer as a read-back cart would leave it (D-1743). The position stays in the demand; ordering stays with the
     * column's choice and «Bestellungen erzeugen».
     *
     * @return array<string, mixed>
     */
    public function assignOffer(int $demand, int $purchase, string $merchant, string $number, string $maker, ?string $euro, ?int $stock, string $url = '', ?bool $net = null, bool $confirmed = false): array
    {
        $names = array_replace(...array_values($this->firms() ?: [[]]));
        $firm  = null;

        foreach ($names as $id => $name) {
            if (trim($merchant) !== '' && \TaxmodStock\Core\ApiOffers::sameShop((string) $name, $merchant)) {
                $firm = (int) $id;
                break;
            }
        }

        $thing = (int) ($this->table('purchase')->first($purchase, $this->structure()->field('purchase_model')) ?? 0);

        if ($firm === null) {
            throw StockError::noMerchant();
        }
        if ($thing <= 0 || trim($number) === '') {
            throw StockError::nothingToBook();
        }

        // Stefan 30.12. («übernimmt er nicht die Mindestbestellmenge … müsste er 100 draus machen»): what the shop sells at least
        // and in which steps comes with the shop's own answer for this number (Prüftor 28.12.: never from the form).
        $shop = $this->shopOffer((string) $names[$firm], $number, $purchase);
        // Koordinator 30.12. (#47055 «33 Ω» carried TME MF0W4FF220JA50, a 22 Ω part): a number whose shop names another value
        // is assigned only once Stefan confirmed it (Stefan 30.12. «kenntlich machen» — warn, not refuse).
        $other = \TaxmodStock\Core\PartValue::other((string) $this->table('purchase')->first($purchase, $this->structure()->field('label')), (string) ($shop['description'] ?? ''), trim($number));

        if ($other !== null && ! $confirmed) {
            throw StockError::otherValue(\TaxmodStock\Core\PartValue::format($other));
        }

        $done = $this->addSource($thing, $firm, $number);
        $this->setAsked($demand, [$firm]);

        // Stefan 28.12.: the chosen hit's price stays with its «Bezugsquelle», dated — the next estimate needs no question.
        if ($euro !== null && is_numeric($euro)) {
            // Koordinator 28.12.: stored as the cost price with tax, as a receipt stores it — a stored price never gets VAT again.
            $this->rememberSourcePrices([['thing' => $thing, 'firm' => $firm, 'number' => trim($number), 'price' => (float) $euro * $this->grossFactor($firm, $net),
                'quantity' => max(1.0, (float) ($shop['min'] ?? 1)), 'date' => current_time('Y-m-d')]]);
        }

        // Stefan 30.12. («wenn er einmal zugewiesen hat, macht er das nicht mehr»): a new choice replaces the shop's earlier
        // price for this material — its other numbers there and a proposal of the same value leave the column.
        $kept = get_transient(self::CART_OFFERS);
        $kept = $this->forgetShopOffers(is_array($kept) ? $kept : [], $thing, $firm, (string) $names[$firm], [trim($number)]);
        set_transient(self::CART_OFFERS, $kept, \TaxmodStock\Core\CartOffers::DAYS * DAY_IN_SECONDS);
        unset($this->demandOffers[$demand]);

        if ($euro !== null && is_numeric($euro)) {
            set_transient(self::CART_OFFERS, \TaxmodStock\Core\CartOffers::remember($kept, (string) $names[$firm],
                [['number' => trim($number), 'maker' => $maker, 'price' => $euro, 'stock' => $stock, 'url' => $url, 'net' => $this->quotesNet($firm, $net)]
                    + array_intersect_key($shop ?? [], array_flip(['min', 'mult', 'better']))], current_time('d.m.Y'), time(), 'Auswahl'), \TaxmodStock\Core\CartOffers::DAYS * DAY_IN_SECONDS);
            unset($this->demandOffers[$demand]);
        }

        return $done;
    }

    /**
     * The kept offers without this shop's prices for this material: its numbers at the firm (but `$keep`) and a proposal of the
     * same value ({@see \TaxmodStock\Core\ValueOffers}).
     *
     * @param array<string, array<string, mixed>> $kept
     * @param list<string>                        $keep numbers that stay
     * @return array<string, array<string, mixed>>
     */
    private function forgetShopOffers(array $kept, int $thing, int $firm, string $name, array $keep = []): array
    {
        $stay    = array_map(static fn (string $n): string => SourcePack::key($n), $keep);
        $numbers = [];

        foreach ($this->sourcesOf($this->lagerRecordOf($thing)) as $row) {
            if ($row->firm === $firm && ! in_array(SourcePack::key($row->number), $stay, true)) {
                $numbers[] = (string) $row->number;
            }
        }

        foreach (\TaxmodStock\Core\CartOffers::ofThing($kept, $thing, time()) as $offer) {
            if (\TaxmodStock\Core\ApiOffers::sameShop($name, (string) ($offer['merchant'] ?? ''))) {
                $numbers[] = (string) ($offer['number'] ?? '');
            }
        }

        return \TaxmodStock\Core\CartOffers::forget($kept, $name, array_values(array_filter($numbers)));
    }

    /**
     * Stefan 30.12. (deleted the whole position to get rid of an assignment): one shop's choice for one position taken back —
     * its «Bezugsquelle» with that number leaves the material in one act (the way back: «Rückgängig» / Änderungen), its price
     * leaves the column; the position stays in the demand.
     *
     * @return array<string, mixed>
     */
    public function unassignOffer(int $demand, int $purchase, int $firm, string $number): array
    {
        $name  = trim((string) (array_replace([], ...array_values($this->firms() ?: [[]]))[$firm] ?? ''));
        $thing = (int) ($this->table('purchase')->first($purchase, $this->structure()->field('purchase_model')) ?? 0);
        $key   = SourcePack::key($number);

        if ($name === '') {
            throw StockError::noMerchant();
        }
        if ($thing <= 0 || $key === '') {
            throw StockError::nothingToBook();
        }

        $lager   = $this->lagerRecordOf($thing);
        $removed = array_values(array_map(static fn ($row): int => (int) $row->part, array_filter($this->sourcesOf($lager),
            static fn ($row): bool => $row->part !== null && $row->firm === $firm && SourcePack::key($row->number) === $key)));
        $kept    = get_transient(self::CART_OFFERS);
        set_transient(self::CART_OFFERS, \TaxmodStock\Core\CartOffers::forget(is_array($kept) ? $kept : [], $name, [$number]), \TaxmodStock\Core\CartOffers::DAYS * DAY_IN_SECONDS);
        unset($this->demandOffers[$demand]);

        // A proposal of the same value has no source: its price alone leaves.
        return $removed === [] ? ['applied' => []] : $this->modelWrite((new \TaxmodStock\Core\LagerChanges($this->structure()))->sourceLines($thing, $lager, [], $removed));
    }

    /**
     * The shop's answer for exactly this number, as {@see \TaxmodStock\Core\ApiOffers::best()} reads it for the position's
     * quantity — only that shop asked; null without a module or a hit. The modules keep their answers a while, so a hit just
     * shown in 🔍 costs no new call.
     *
     * @return array<string, mixed>|null
     */
    private function shopOffer(string $name, string $number, int $purchase): ?array
    {
        if ($name === '' || trim($number) === '' || ! has_filter(\TaxmodStock\WordPress\Admin\PurchasePage::OFFERS)) {
            return null;
        }

        $quantity = max(1, (int) ceil((float) ($this->table('purchase')->first($purchase, $this->structure()->field('purchase_quantity')) ?? 1)));
        $answer   = apply_filters(\TaxmodStock\WordPress\Admin\PurchasePage::OFFERS, ['list' => [], 'errors' => [], 'notes' => []], trim($number), $quantity, [$name]);
        $list     = is_array($answer['list'] ?? null) ? array_values(array_filter($answer['list'], 'is_array')) : [];

        return \TaxmodStock\Core\ApiOffers::best($list, $name, trim($number), $quantity, $this->euroRate());
    }

    /**
     * Today's ECB quote per currency for {@see \TaxmodStock\Core\OfferComparison::rank()}, each currency read once
     * (Prüftor 30.12.: one place for the background and the pasted number).
     *
     * @return \Closure(string): ?float
     */
    private function euroRate(): \Closure
    {
        $rates = [];

        return static function (string $currency) use (&$rates): ?float {
            if (! array_key_exists($currency, $rates)) {
                $quote            = (new \Taxmod\WordPress\Currency\EcbRates())->quoteOn($currency, wp_date('Y-m-d'));
                $rates[$currency] = $quote === null || ! is_numeric($quote) ? null : (float) $quote;
            }

            return $rates[$currency];
        };
    }

    /**
     * Stefan 30.12. «einfach die Artikelnummer einfügen könnte, ohne dann die große Suche zu starten»: a shop's number pasted for
     * a position is assigned as {@see self::assignOffer()} does; only that shop is asked once for exactly that number, so its
     * price comes along where it answers — without an answer the number is assigned all the same, the background prices it.
     *
     * @return array<string, mixed>
     */
    public function assignNumber(int $demand, int $purchase, int $firm, string $number, bool $confirmed = false): array
    {
        $name   = trim((string) (array_replace([], ...array_values($this->firms() ?: [[]]))[$firm] ?? ''));
        $number = trim($number);

        if ($name === '') {
            throw StockError::noMerchant();
        }
        if ($number === '') {
            throw StockError::nothingToBook();
        }

        $row = $this->shopOffer($name, $number, $purchase);

        return $this->assignOffer($demand, $purchase, $name, $row === null ? $number : $row['number'], $row['maker'] ?? '', $row === null ? null : (string) $row['price'],
            $row['stock'] ?? null, '', isset($row['net']) && is_bool($row['net']) ? $row['net'] : null, $confirmed);
    }

    /**
     * Stefan 28.12. «mehrfach auswahl … nur eins pro lieferant»: the ticked hits of one position assigned together, each like
     * {@see self::assignOffer()}; two of one supplier are refused before anything is written.
     *
     * @param list<array<string, string>> $picks merchant, number, maker_number, url, euro, stock
     * @return array{applied: list<mixed>, assigned: int}
     */
    public function assignOffers(int $demand, int $purchase, array $picks): array
    {
        $picks = array_values(array_filter($picks, static fn (array $p): bool => trim($p['merchant'] ?? '') !== '' && trim($p['number'] ?? '') !== ''));

        if ($picks === []) {
            throw StockError::nothingToBook();
        }

        $names = array_replace([], ...array_values($this->firms() ?: [[]]));
        $seen  = [];

        foreach ($picks as $pick) {
            $firm = null;

            foreach ($names as $id => $name) {
                if (\TaxmodStock\Core\ApiOffers::sameShop((string) $name, $pick['merchant'])) {
                    $firm = (int) $id;
                    break;
                }
            }

            $key = $firm === null ? 'm:' . mb_strtolower(trim($pick['merchant'])) : 'f:' . $firm;

            if (isset($seen[$key])) {
                throw StockError::onePerSupplier(trim($pick['merchant']));
            }

            $seen[$key] = true;
        }

        // Prüftor 28.12.: all picks in one act, so the way back is one step.
        $applied = $this->modelWhole(function () use ($demand, $purchase, $picks): array {
            $applied = [];

            foreach ($picks as $pick) {
                $done    = $this->assignOffer($demand, $purchase, $pick['merchant'], $pick['number'], $pick['maker_number'] ?? '', ($pick['euro'] ?? '') === '' ? null : $pick['euro'],
                    ($pick['stock'] ?? '') === '' ? null : (int) $pick['stock'], (string) ($pick['url'] ?? ''), ($pick['net'] ?? '') === '' ? null : $pick['net'] === '1');
                $applied = [...$applied, ...(array) ($done['applied'] ?? [])];
            }

            return $applied;
        });

        return ['applied' => $applied, 'assigned' => count($picks)];
    }

    /**
     * «Bezugsquelle wählen»: a firm of the register or a merchant typed in; the firm's name becomes the order's «Händler».
     *
     * @return array<string, mixed>
     */
    public function sourcePosition(int $demand, int $purchase, ?int $firm, string $merchant, string $number, ?string $unitPrice, ?string $quantity = null): array
    {
        $names = array_replace(...array_values($this->firms() ?: [[]]));

        // E34 (e2e 12.12.): the firm comes preselected from the material's first source (Mouser); a merchant typed into
        // «oder Händler» (AliExpress) is the choice made, so it wins — the 10 kΩ landed in the Mouser draft.
        if (trim($merchant) !== '' && $firm !== null && trim((string) ($names[$firm] ?? '')) !== trim($merchant)) {
            $firm = null;
        }

        if ($firm !== null) {
            $merchant = $names[$firm] ?? throw StockError::notAFirm($firm);
        } else {
            // A merchant typed in or named by an offer («Mouser») takes the register's name when one starts with it
            // («Mouser Electronics»), so both land in the same draft.
            foreach ($names as $name) {
                if (trim($merchant) !== '' && stripos($name, trim($merchant)) === 0) {
                    $merchant = $name;
                    break;
                }
            }
        }

        $changes = $this->purchasing()->source($demand, $purchase, $merchant, $number, $unitPrice, $this->table('order'), $this->table('purchase'), $quantity);
        $firmId  = $firm ?? (array_search($merchant, $names, true) ?: null);
        $thing   = (int) ($this->table('purchase')->first($purchase, $this->structure()->field('purchase_model')) ?? 0);

        // Stefan 07.12.: the number chosen at a supplier stays with the material as its «Bezugsquelle», so the next search finds it.
        if ($firmId !== null && $thing > 0 && trim($number) !== '' && $this->structure()->hasNode('source')) {
            $this->addSource($thing, (int) $firmId, $number);
        }

        return $this->modelWrite($changes);
    }

    /**
     * «Warenkorb einlesen»: a shop's cart file read with its firm's own pattern, each number looked up among the materials'
     * «Bezugsquellen» of that firm. Nothing is written.
     *
     * Stefan 10.12.: a number the firm's sources do not know yet finds its material by the mark «M-123» the file carries
     * back (`{ref}`); such a line is `new` — taking it gives the material that number as a new «Bezugsquelle».
     *
     * @return array{firm: string, rows: list<array{number: string, quantity: string, thing: ?int, label: string, new: bool}>, unread: list<string>}
     */
    public function readCart(int $firm, string $text): array
    {
        $names = array_replace([], ...array_values($this->firms() ?: [[]]));
        $name  = $names[$firm] ?? throw StockError::notAFirm($firm);
        $tpl   = $this->linkTemplates($name);
        // Stefan 28.12.: a workbook the shop's BOM tool gave back (LCSC .xls) is read by its column names, not the firm's pattern.
        $sheet = \TaxmodStock\Core\Spreadsheet::is($text) ? \TaxmodStock\Core\Spreadsheet::rows($text) : null;
        $read  = $sheet === null ? CartFile::parse($tpl['cart_head'], $tpl['cart_line'], $text) : (CartFile::parseSheet($sheet) ?? ['rows' => [], 'unread' => []]);
        $read['rows'] = $this->pricesInSiteCurrency($read['rows'], (string) ($read['currency'] ?? ''));
        $index = $this->sourceIndex($firm);
        $marks = array_values(array_unique(array_filter(array_map(static fn (array $row): ?int => isset($index[SourcePack::key($row['number'])]) ? null : ($row['ref'] ?? null), $read['rows']))));
        // Review 10.12.: a mark counts only where it names a material (a record under the things' root), not any record.
        $tree  = $marks === [] ? [] : $this->tree();
        $known = $marks === [] ? [] : array_intersect_key(array_flip($marks), array_filter($this->modelNodesOf($marks), static fn (int|string $node): bool => isset($tree[$node])));
        $mark  = static fn (array $row): ?int => $index[SourcePack::key($row['number'])] ?? (isset($row['ref'], $known[$row['ref']]) ? (int) $row['ref'] : null);
        // E31 (e2e 12.12.): a shop's number no source knows finds its material by the maker number the file carries ({hnr}).
        $maker = [];

        foreach ($read['rows'] as $row) {
            $number = trim((string) ($row['maker'] ?? ''));

            if ($mark($row) === null && $number !== '' && ! array_key_exists(SourcePack::key($number), $maker)) {
                $maker[SourcePack::key($number)] = $this->thingByMakerNumber($number);
            }
        }

        $pick  = static fn (array $row): ?int => $mark($row) ?? $maker[SourcePack::key(trim((string) ($row['maker'] ?? '')))] ?? null;
        $found = array_values(array_unique(array_filter(array_map($pick, $read['rows']))));
        $label = $found === [] ? [] : $this->recordLabels($found);
        $rows  = [];

        foreach ($read['rows'] as $row) {
            $thing  = $pick($row);
            $rows[] = $row + ['thing' => $thing, 'label' => $thing === null ? '' : (string) ($label[$thing] ?? '#' . $thing), 'new' => $thing !== null && ! isset($index[SourcePack::key($row['number'])])];
        }

        return ['firm' => $name, 'rows' => $rows, 'unread' => $read['unread']];
    }

    /**
     * «Warenkorb einlesen», second step: the read lines into the firm's draft. A line whose number no material knew takes the
     * material chosen for it, and that material keeps the number as a new «Bezugsquelle», so the next file finds it.
     *
     * @param list<array{number: string, quantity: string, thing: ?int}> $rows   as {@see self::readCart()} gave them
     * @param array<int, int>                                            $chosen row index → material for an unknown number
     * @return array<string, mixed>
     */
    public function importCart(int $firm, array $rows, array $chosen, string $label, int $demand = 0): array
    {
        return $this->modelWhole(fn (): array => $this->importCartNow($firm, $rows, $chosen, $label, $demand));
    }

    /**
     * Stefan 10.12. «die Daten in die Materialien schreiben … entscheide später»: the read lines give their materials the
     * shop's numbers as «Bezugsquellen» — no draft, one act (the way back: {@see self::undoSourceTakes()}, D-1611).
     *
     * @param list<array{number: string, quantity: string, thing: ?int, new?: bool}> $rows   as {@see self::readCart()} gave them
     * @param array<int, int>                                                        $chosen row index → material for an unknown number
     * @return array<string, mixed>
     */
    public function importCartSources(int $firm, array $rows, array $chosen): array
    {
        $names = array_replace([], ...array_values($this->firms() ?: [[]]));
        $names[$firm] ?? throw StockError::notAFirm($firm);

        $applied = $this->modelWhole(function () use ($firm, $rows, $chosen): array {
            $applied = [];
            $given   = [];

            foreach ($this->newSources($rows, $chosen) as [$thing, $number]) {
                // Review 10.12.: a material named twice in the file keeps both numbers — its sources are read again.
                if (isset($given[$thing])) {
                    $this->forgetTables('lager', 'source');
                }

                $applied       = [...$applied, ...(array) ($this->addSource($thing, $firm, $number)['applied'] ?? [])];
                $given[$thing] = true;
            }

            return $applied;
        });
        // Stefan 10.12.: the shop's prices stand as offers of each position (shown only, D-1314), the numbers go to the materials.
        // Review 10.12. (M5): kept only after the numbers are written.
        $offers = $this->rememberCartOffers($names[$firm], $rows);

        if ($applied === [] && $offers === 0) {
            throw StockError::nothingToBook();
        }

        // D-1611 (Prüftor 11.12.): its way back is read from the changelog — {@see self::sourceTakes()}; nothing is kept beside the model.
        return ['applied' => $applied, 'offers' => $offers];
    }

    /**
     * Stefan 10.12.: the open positions of a demand with the offers of the carts read back, for {@see \TaxmodStock\Core\OfferMatrix}.
     * Searched by the material's numbers (sources, maker numbers), never by its name.
     *
     * @return list<array{purchase: int, quantity: float, offers: list<array<string, mixed>>, thing: int, label: string}>
     */
    public function demandCartOffers(int $demand): array
    {
        if (isset($this->demandOffers[$demand])) {
            return $this->demandOffers[$demand];
        }

        $s         = $this->structure();
        $purchases = $this->table('purchase');
        $out       = [];
        $kept      = get_transient(self::CART_OFFERS);
        // Bedarf 132150 live 6,4 s (Stefan 10.12.): without a read cart there is nothing to find — no sources, no maker numbers read.
        $any       = is_array($kept) && $kept !== [];
        $lines     = array_map('intval', $this->table('order')->all($demand, $s->field('order_lines')));
        $things    = array_values(array_unique(array_filter(array_map(static fn (int $line): int => (int) ($purchases->first($line, $s->field('purchase_model')) ?? 0), $lines))));
        $records   = $any && $things !== [] && $this->partNumberFields() !== [] ? $this->modelRecords($things) : null;
        $stored    = $this->storedPrices($things);

        foreach ($lines as $line) {
            $thing  = (int) ($purchases->first($line, $s->field('purchase_model')) ?? 0);
            $label  = trim((string) $purchases->first($line, $s->field('label')));
            $offers = [];

            foreach ($any && $thing > 0 ? $this->offerQueries($thing, $label, $records) : [] as $term) {
                if (! $term['name']) {
                    // Review 10.12. (M3): a shop's own number finds that shop's offers only — the same digits at another shop are another part.
                    $offers = [...$offers, ...array_values(array_filter($this->cartOffers($term['query']), static fn (array $offer): bool => $term['firm'] === ''
                        || mb_strtolower(trim((string) ($offer['merchant'] ?? ''))) === mb_strtolower(trim($term['firm']))))];
                }
            }

            // Stefan 16.12.: what a source stored stands in its shop's column where the shop has not answered — no call.
            $offers = \TaxmodStock\Core\StoredSourcePrice::offers($offers, $stored[$thing] ?? []);
            // Stefan 30.12.: a resistor of the same value stands in a shop's column only where the material's own numbers found nothing there.
            $own    = array_map(static fn (array $o): string => mb_strtolower(trim((string) ($o['merchant'] ?? ''))), $offers);
            $offers = [...$offers, ...array_values(array_filter($any ? \TaxmodStock\Core\CartOffers::ofThing($kept, $thing, time()) : [], static fn (array $o): bool => ! in_array(mb_strtolower(trim((string) ($o['merchant'] ?? ''))), $own, true)))];
            $out[]  = ['purchase' => $line, 'quantity' => (float) ($purchases->first($line, $s->field('purchase_quantity')) ?? 1), 'offers' => $offers, 'thing' => $thing, 'label' => $label];
        }

        return $this->demandOffers[$demand] = $out;
    }

    /** Tables written within one act are read again by its next step. */
    private function forgetTables(string ...$nodes): void
    {
        $s = $this->structure();

        foreach ($nodes as $node) {
            if ($s->hasNode($node)) {
                unset($this->tables[$s->node($node)]);
            }
        }

        if (in_array('lager', $nodes, true)) {
            $this->things       = null;
            $this->lagerByThing = null;
        }
    }

    /** @var array<int, list<array<string, mixed>>> demandCartOffers per demand, for one request (steps and matrix read it both) */
    private array $demandOffers = [];

    /**
     * «Bestellungen erzeugen»: each picked position to its shop's draft (D-1027: one order per merchant), as one act; the way
     * back is the existing «Bestellung → Bedarf» (D-1611).
     *
     * Stefan 28.12.: a shop selling at least `min`, in steps of `mult`, gets that quantity — the rest beyond the position's
     * stays free stock at the receipt ({@see \TaxmodStock\Core\Purchasing::source()}); the demand's quantity is not changed.
     * Prüftor 28.12.: minimum and steps are read from the offers kept for the position, never from the form; without one, 1.
     *
     * @param array<int, array{merchant: string, number: string, price: string}> $picks purchase → the chosen offer
     * @return array<string, mixed>
     */
    public function sourcePicked(int $demand, array $picks): array
    {
        if ($picks === []) {
            throw StockError::nothingToBook();
        }

        $kept = [];
        foreach ($this->demandCartOffers($demand) as $line) {
            $kept[$line['purchase']] = $line['offers'];
        }

        return $this->modelWhole(function () use ($demand, $picks, $kept): array {
            $applied = [];

            $made = [];

            foreach ($picks as $purchase => $pick) {
                $offer   = array_values(array_filter($kept[(int) $purchase] ?? [], static fn (array $o): bool => \TaxmodStock\Core\ApiOffers::sameShop($pick['merchant'], (string) ($o['merchant'] ?? ''))
                    && SourcePack::key((string) ($o['number'] ?? '')) === SourcePack::key($pick['number'])))[0] ?? [];
                $held    = (float) ($this->table('purchase')->first((int) $purchase, $this->structure()->field('purchase_quantity')) ?? 0);
                $mult    = max(1, (int) ($offer['mult'] ?? 1));
                $buy     = $held > 0.0 ? ceil(max((float) max(1, (int) ($offer['min'] ?? 1)), ceil($held)) / $mult) * $mult : 0.0;
                $applied = [...$applied, ...(array) ($this->sourcePosition($demand, (int) $purchase, null, $pick['merchant'], $pick['number'], $pick['price'] === '' ? null : $pick['price'],
                    $buy > $held + 1e-9 ? (string) $buy : null)['applied'] ?? [])];
                // Review 10.12.: the next pick of a shop reads the draft its first one made — else every position opens a draft of its own.
                $shop = mb_strtolower(trim($pick['merchant']));

                if (! isset($made[$shop]) || ! $this->structure()->composes('order_lines')) {
                    $this->forgetTables('order');
                }

                $made[$shop] = true;
            }

            return ['applied' => $applied];
        });
    }

    /**
     * N14 (2.0): the shipping entered per default shop, firm → rule; a shop with neither a cost nor a duty is left out. Live 28.12.:
     * a duty without a cost leaves the cost null — the shipping is then what the shop's module tells, or none.
     *
     * @return array<int, array{cost: ?float, free_from: ?float, customs: ?float}>
     */
    public function shopShipping(): array
    {
        $kept = get_option(self::SHOP_SHIPPING, []);
        $out  = [];

        foreach (is_array($kept) ? $kept : [] as $firm => $rule) {
            $duty = is_array($rule) && is_numeric($rule['customs'] ?? null) && (float) $rule['customs'] > 0 ? (float) $rule['customs'] : null;

            $net  = is_array($rule) && is_bool($rule['net'] ?? null) ? $rule['net'] : null;

            if (is_array($rule) && (is_numeric($rule['cost'] ?? null) || $duty !== null || $net !== null) && (int) $firm > 0) {
                $out[(int) $firm] = ['cost' => is_numeric($rule['cost'] ?? null) ? (float) $rule['cost'] : null,
                    'free_from' => is_numeric($rule['free_from'] ?? null) ? (float) $rule['free_from'] : null, 'customs' => $duty] + ($net === null ? [] : ['net' => $net]);
            }
        }

        return $out;
    }

    /**
     * N14: the entered shipping by the shop's name, as the offer comparison counts shops; what he entered wins over what a shop
     * module answers.
     *
     * @param mixed $given what shop modules answered; `mixed`: filter input
     * @return array<string, array{cost: ?float, free_from: ?float, customs?: ?float, net?: bool}>
     */
    public function shippingByName(mixed $given): array
    {
        $given = is_array($given) ? $given : [];
        $rules = $this->shopShipping();
        $names = array_replace([], ...array_values($this->firms() ?: [[]]));

        foreach ($rules as $firm => $rule) {
            if (! isset($names[$firm])) {
                continue;
            }

            $name = (string) $names[$firm];
            // Live 28.12.: only a duty entered — the module's shipping stays, the duty joins it; without one the shipping stays unknown (null).
            $given[$name] = $rule['cost'] !== null ? $rule
                : ['customs' => $rule['customs']] + (is_array($given[$name] ?? null) && is_numeric($given[$name]['cost'] ?? null) ? $given[$name] : ['cost' => null, 'free_from' => null]);
            // Koordinator 28.12.: «Nettopreise» ticked at the firm — its offers that say nothing themselves get the VAT.
            $given[$name] += isset($rule['net']) ? ['net' => $rule['net']] : [];
        }

        return $given;
    }

    /**
     * Stefan 16.12. (Karte «Jetzt bauen»): the standard shops — firms of the register still there, in the order chosen.
     *
     * @return list<int>
     */
    public function standardShops(): array
    {
        $kept  = get_option(self::STANDARD_SHOPS, []);
        $firms = array_replace([], ...array_values($this->firms() ?: [[]]));

        return is_array($kept) ? array_values(array_unique(array_filter(array_map('intval', $kept), static fn (int $firm): bool => isset($firms[$firm])))) : [];
    }

    /**
     * Stefan 01.01.2027: the board makers — firms of the register still there, in the order chosen; none until chosen.
     *
     * @return list<int>
     */
    public function boardShops(): array
    {
        $kept  = get_option(self::BOARD_SHOPS, []);
        $firms = array_replace([], ...array_values($this->firms() ?: [[]]));

        return is_array($kept) ? array_values(array_unique(array_filter(array_map('intval', $kept), static fn (int $firm): bool => isset($firms[$firm])))) : [];
    }

    /** @var array<int, true>|null */
    private ?array $bareBoards = null;

    /**
     * Stefan 29.12.2026: the bare board materials (branch «Platine»), read once per request.
     *
     * @return array<int, true>
     */
    public function bareBoards(): array
    {
        if ($this->bareBoards !== null) {
            return $this->bareBoards;
        }

        $s = $this->structure();

        if (! $s->hasNode('bare_board') || ! self::nodeAlive($s->node('bare_board'))) {
            return $this->bareBoards = [];
        }

        return $this->bareBoards = array_fill_keys(array_map('intval', $this->table('bare_board')->ids()), true);
    }

    /** @var array<int, int>|null bare board → its revision */
    private ?array $boardRevisions = null;

    /** Stefan 01.01.2027: the revision a bare board material is made for, 0 for none. */
    public function boardRevision(int $thing): int
    {
        if ($this->boardRevisions === null) {
            $this->boardRevisions = [];
            $s = $this->structure();

            if ($this->bareBoards() !== [] && $s->hasField('bare_board_revision')) {
                $boards = $this->table('bare_board');

                foreach ($boards->ids() as $board) {
                    $this->boardRevisions[(int) $board] = (int) ($boards->first($board, $s->field('bare_board_revision')) ?? 0);
                }
            }
        }

        return $this->boardRevisions[$thing] ?? 0;
    }

    /**
     * Stefan 02.01.2027 «den Bezug von Platine zu den Fertigmaterialien herstellen … ist ne 1:n Beziehung wegen Bestückung»:
     * the kin of a board material through its revision — the bare board(s) «für Revision» and every finished or kit material
     * whose «Revision» names it (one per assembly variant). Nothing is stored twice: both sides already point at the revision.
     *
     * @param int $revision the material's own «Revision» (finished material), 0 to take it from a bare board
     * @return array{revision: int, boards: list<int>, made: list<int>} empty lists and revision 0 for any other material
     */
    public function boardKin(int $thing, int $revision = 0): array
    {
        $s        = $this->structure();
        $revision = $revision > 0 ? $revision : (isset($this->bareBoards()[$thing]) ? $this->boardRevision($thing) : 0);

        if ($revision <= 0) {
            return ['revision' => 0, 'boards' => [], 'made' => [], 'projects' => []];
        }

        $this->boardRevision(0);
        $boards = array_keys(array_filter($this->boardRevisions ?? [], static fn (int $of): bool => $of === $revision));
        $made   = $s->hasField('thing_revision') ? ($this->modelReferrers([$revision], $s->field('thing_revision')) ?? []) : [];
        $made   = array_values(array_diff(array_map('intval', $made), $boards));
        sort($boards);
        sort($made);

        return ['revision' => $revision, 'boards' => array_map('intval', $boards), 'made' => $made, 'projects' => $this->revisionProjects($revision)];
    }

    /**
     * Stefan 02.01.2027 «kein Link zum Projekt»: the projects a board revision belongs to, along the references revision →
     * board (board_revisions) → project (project_boards); none while the model holds no such way.
     *
     * @return list<int>
     */
    public function revisionProjects(int $revision): array
    {
        $s = $this->structure();

        if ($revision <= 0 || ! $s->hasField('board_revisions') || ! $s->hasField('project_boards')) {
            return [];
        }

        $plans    = array_values(array_filter(array_map('intval', $this->modelReferrers([$revision], $s->field('board_revisions')) ?? [])));
        $projects = $plans === [] ? [] : array_values(array_unique(array_filter(array_map('intval', $this->modelReferrers($plans, $s->field('project_boards')) ?? []))));
        sort($projects);

        return $projects;
    }

    /**
     * Stefan 01.01.2027: the shops a demand of these materials starts with — bare boards only: the board makers; none: the
     * standard shops; both: both.
     *
     * @param list<int> $things
     * @return list<int>
     */
    public function shopsFor(array $things = []): array
    {
        return \TaxmodStock\Core\ShopKinds::shopsFor($things, $this->bareBoards(), $this->standardShops(), $this->boardShops());
    }

    /**
     * Stefan 10.12. «Angebot angefragt (BOM gedownloaded)»: the shops a demand's cart files were fetched for — the field with
     * the role `order_asked` («Angefragt bei», firms 0..n); without that field none (the step then shows nothing).
     *
     * @return list<int> firm ids
     */
    public function askedFirms(int $demand): array
    {
        $s = $this->structure();

        return $s->hasField('order_asked') ? array_values(array_filter(array_map('intval', $this->table('order')->all($demand, $s->field('order_asked'))))) : [];
    }

    /**
     * The demand's «Angefragt bei» with these firms added (`$add`) or taken away (`$add` false, the way back D-1611).
     *
     * @param list<int> $firms
     * @return array<string, mixed>
     */
    public function setAsked(int $demand, array $firms, bool $add = true): array
    {
        $s = $this->structure();

        if (! $s->hasField('order_asked')) {
            return [];
        }

        $now  = $this->askedFirms($demand);
        $next = $add ? array_values(array_unique([...$now, ...$firms])) : array_values(array_diff($now, $firms));
        sort($now);
        sort($next);

        if ($next === $now) {
            return [];
        }

        $done = $this->modelWrite([['op' => 'set_values', 'record' => (string) $demand, 'values' => [(string) $s->field('order_asked') => ['values' => array_map('strval', $next)]]]]);

        if (! $add) {
            $this->forgetCartOffers($demand, array_values(array_diff($now, $next)));
        }

        return $done;
    }

    /**
     * D-1743: a shop taken off a demand takes its read cart's prices for the demand's positions along — «＋ Shop» again starts empty.
     *
     * @param list<int> $firms
     */
    private function forgetCartOffers(int $demand, array $firms): void
    {
        $kept  = get_transient(self::CART_OFFERS);
        $names = array_replace([], ...array_values($this->firms() ?: [[]]));

        if (! is_array($kept) || $kept === []) {
            return;
        }

        // Review 10.12. (M2): the cache is one for all demands — a shop another demand still compares keeps its prices.
        $s       = $this->structure();
        $orders  = $this->table('order');
        $elsewhere = [];

        foreach ($orders->ids() as $other) {
            if ((int) $other !== $demand && $this->purchasing()->isDemand((int) $other, $orders)) {
                $elsewhere += array_fill_keys(array_map('intval', $orders->all((int) $other, $s->field('order_asked'))), true);
            }
        }

        foreach (array_filter($firms, static fn (int $firm): bool => ! isset($elsewhere[$firm])) as $firm) {
            $name    = mb_strtolower(trim((string) ($names[$firm] ?? '')));
            $numbers = [];

            foreach ($this->demandCartOffers($demand) as $line) {
                foreach ($line['offers'] as $offer) {
                    if ($name !== '' && mb_strtolower(trim((string) ($offer['merchant'] ?? ''))) === $name) {
                        $numbers[] = (string) ($offer['number'] ?? '');
                    }
                }
            }

            $kept = \TaxmodStock\Core\CartOffers::forget($kept, $name, $numbers);
        }

        set_transient(self::CART_OFFERS, $kept, \TaxmodStock\Core\CartOffers::DAYS * DAY_IN_SECONDS);
        $this->demandOffers = [];
    }

    /**
     * D-1743, bulk way back: the ticked demands without their asked shops, as one act.
     *
     * @param list<int> $demands
     * @return array<string, mixed>
     */
    public function unaskDemands(array $demands): array
    {
        return $this->modelWhole(function () use ($demands): array {
            $applied = [];

            foreach ($demands as $demand) {
                $applied = [...$applied, ...(array) ($this->setAsked($demand, $this->askedFirms($demand), false)['applied'] ?? [])];
            }

            return $applied === [] ? throw StockError::nothingToBook() : ['applied' => $applied];
        });
    }

    /**
     * Stefan 10.12. «weiß das Programm, von wem der Warenkorb kommt?»: the firm whose cart head is the file's first line, else 0.
     *
     * @param list<int> $among only these firms when given (the shops asked)
     */
    public function cartFirmOf(string $text, array $among = []): int
    {
        // Stefan 28.12.: a shop's workbook names the shop in its number column («LCSC#») — the one firm whose name begins so.
        if (\TaxmodStock\Core\Spreadsheet::is($text)) {
            $rows  = \TaxmodStock\Core\Spreadsheet::rows($text);
            $shop  = mb_strtolower((string) (($rows === null ? null : CartFile::parseSheet($rows))['shop'] ?? ''));
            $names = array_replace([], ...array_values($this->firms() ?: [[]]));
            $hits  = $shop === '' ? [] : array_keys(array_filter($names, static fn (string $name, int|string $id): bool => str_starts_with(mb_strtolower(trim($name)), $shop) && ($among === [] || in_array((int) $id, $among, true)), ARRAY_FILTER_USE_BOTH));

            return count($hits) === 1 ? (int) $hits[0] : 0;
        }

        $first = strtolower(trim((string) preg_replace('/^\x{FEFF}/u', '', (string) strtok(ltrim($text), "\r\n"))));
        $names = array_replace([], ...array_values($this->firms() ?: [[]]));
        $hits  = [];

        foreach ($names as $id => $name) {
            $head = strtolower(trim(str_replace('\\t', "\t", $this->linkTemplates($name)['cart_head'])));

            if ($first !== '' && $head !== '' && $head === $first && ($among === [] || in_array((int) $id, $among, true))) {
                $hits[] = (int) $id;
            }
        }

        return count($hits) === 1 ? $hits[0] : 0;
    }

    /**
     * Stefan 28.12.: a shop's prices in another currency (LCSC «Unit Price(USD)») turned into euros by today's ECB quote, as
     * the offers kept from a cart stand in euros ({@see \TaxmodStock\Core\CartOffers}); without a quote no price.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function pricesInSiteCurrency(array $rows, string $currency): array
    {
        // CartOffers keeps every cart price as EUR, the ECB's reference.
        if ($currency === '' || strtoupper($currency) === 'EUR') {
            return $rows;
        }

        $quote = class_exists(\Taxmod\WordPress\Currency\EcbRates::class) ? (new \Taxmod\WordPress\Currency\EcbRates())->quoteOn($currency, wp_date('Y-m-d')) : null;
        $rate  = is_numeric($quote) && (float) $quote > 0 ? (float) $quote : null;

        return array_map(static fn (array $row): array => ['price' => isset($row['price']) && is_numeric($row['price']) && $rate !== null ? round((float) $row['price'] / $rate, 4) : null] + $row, $rows);
    }

    private const CART_OFFERS = 'taxmod_stock_cart_offers';

    /** Action: materials just booked into stock (goods in, build output, inventory), as a list of ids. */
    public const BOOKED_IN = 'taxmod_stock_booked_in';

    /** Action: the numbers a shop is about to be asked for, all at once, for modules that ask many in one call (Nexar BOM match). */
    public const OFFERS_PREFETCH = 'taxmod_supplier_offers_prefetch';

    /**
     * D-1611 (review 10.12.; Prüftor 11.12., AR-1): the steps that gave materials new «Bezugsquellen», newest first — read from
     * the changelog (the act each source was created in), never from a store beside the model: the way back stands as long as
     * the numbers do. One entry per act and firm.
     *
     * @param list<int>|null $things only the sources of these materials (a scoped read); null for all
     * @param int            $limit  the newest entries only; 0 for all
     * @return array<string, array{act: int, firm: int, name: string, things: list<int>, parts: list<int>, numbers: list<string>}> id → step
     */
    public function sourceTakes(?array $things = null, int $limit = 0): array
    {
        $s = $this->structure();

        if (! method_exists(ModelDoor::class, 'createdInAct') || ! $s->hasNode('source') || ! $s->hasField('lager_sources')) {
            return [];
        }

        $of = [];

        if ($things !== null) {
            $of = $this->sourcesOfThings($things);
        } else {
            $lager = $this->table('lager');

            foreach ($lager->ids() as $record) {
                $thing = (int) $lager->first($record, $s->field('lager_thing'));

                foreach ($this->sourcesOf($record) as $row) {
                    $of[$thing][] = $row;
                }
            }
        }

        $parts = [];

        foreach ($of as $thing => $rows) {
            foreach ($rows as $row) {
                if ($row->part !== null && $row->firm !== null && trim($row->number) !== '') {
                    $parts[$row->part] = [(int) $thing, $row];
                }
            }
        }

        $acts  = $parts === [] ? [] : ModelDoor::createdInAct(array_keys($parts));
        $names = array_replace([], ...array_values($this->firms() ?: [[]]));
        $out   = [];

        foreach ($acts as $part => $act) {
            [$thing, $row] = $parts[$part];
            $id            = 'a' . $act . 'f' . $row->firm;
            $out[$id]    ??= ['act' => $act, 'firm' => (int) $row->firm, 'name' => (string) ($names[$row->firm] ?? '#' . $row->firm), 'things' => [], 'parts' => [], 'numbers' => []];
            $out[$id]['parts'][]   = (int) $part;
            $out[$id]['numbers'][] = trim($row->number);

            if (! in_array($thing, $out[$id]['things'], true)) {
                $out[$id]['things'][] = $thing;
            }
        }

        uasort($out, static fn (array $a, array $b): int => [$b['act'], $a['name']] <=> [$a['act'], $b['name']]);

        return $limit > 0 ? array_slice($out, 0, $limit, true) : $out;
    }

    /**
     * D-1611 (review 10.12., M5; Prüftor 11.12.): the way back of «Als Angebote übernehmen» — the «Bezugsquellen» the step
     * created leave their materials again, in one act; their prices leave the offers (a cache only, D-1314).
     *
     * @param list<string> $ids as {@see self::sourceTakes()} names them
     * @return array<string, mixed>
     */
    public function undoSourceTakes(array $ids): array
    {
        $picked = array_intersect_key($this->sourceTakes(), array_flip($ids));

        if ($picked === []) {
            throw StockError::nothingToBook();
        }

        $applied = (array) ($this->modelWrite(array_map(
            static fn (int $part): array => ['op' => 'remove_record', 'record' => $part],
            array_values(array_unique(array_merge([], ...array_map(static fn (array $take): array => $take['parts'], array_values($picked)))))
        ))['applied'] ?? []);
        $offers  = get_transient(self::CART_OFFERS);

        if (is_array($offers)) {
            foreach ($picked as $take) {
                $offers = \TaxmodStock\Core\CartOffers::forget($offers, $take['name'], $take['numbers']);
            }

            set_transient(self::CART_OFFERS, $offers, \TaxmodStock\Core\CartOffers::DAYS * DAY_IN_SECONDS);
        }

        $this->forgetTables('lager', 'source');
        $this->demandOffers = [];

        return ['applied' => $applied, 'taken' => count($picked)];
    }

    /**
     * A read cart's priced lines as offers for {@see \TaxmodStock\Core\CartOffers::DAYS} days.
     *
     * @param list<array<string, mixed>> $rows
     * @return int how many lines carried a price
     */
    public function rememberCartOffers(string $merchant, array $rows): int
    {
        $kept = get_transient(self::CART_OFFERS);
        $next = \TaxmodStock\Core\CartOffers::remember(is_array($kept) ? $kept : [], $merchant, $rows, current_time('d.m.Y'), time());
        set_transient(self::CART_OFFERS, $next, \TaxmodStock\Core\CartOffers::DAYS * DAY_IN_SECONDS);
        $this->demandOffers = [];

        return count(array_filter($rows, static fn (array $row): bool => isset($row['price']) && is_numeric($row['price'])));
    }

    /**
     * D-1749, Stefan 12.12. «warum guckt er nicht selbst bei Mouser»: a shop with an API asked for every open position of a demand at
     * once — what it answers for a position's numbers (its own «Bezugsquelle», the maker's number; never the name) stands
     * in the shop's column like a cart read back (D-1743), for the same 14 days; nothing is ordered (D-1314). A shop without
     * an API answers nothing for its name in the first five searches and is not asked further. Positions the shop already priced
     * are skipped, so a second click goes on where a long first one stopped.
     *
     * @param float $until the moment (microtime) to stop at, 0 for 20 s from now — «Alle Shops abfragen» shares one page's time
     * @param int   $max   at most this many searches, 0 for no limit — the background asks a few at a time (Stefan 28.12.)
     * @return array{api: bool, asked: int, found: int, left: int, notes: array<string, string>, stored: int}
     */
    public function askShopApi(int $demand, int $firm, float $until = 0.0, int $max = 0): array
    {
        $name = trim((string) (array_replace([], ...array_values($this->firms() ?: [[]]))[$firm] ?? ''));
        $out  = ['api' => false, 'asked' => 0, 'found' => 0, 'left' => 0, 'notes' => [], 'stored' => 0];

        if ($name === '' || ! has_filter(\TaxmodStock\WordPress\Admin\PurchasePage::OFFERS)) {
            return $out;
        }

        $shop  = mb_strtolower($name);
        $rate  = $this->euroRate();
        $rows  = [];
        $until = $until > 0.0 ? $until : microtime(true) + 20.0;
        $lines = $this->demandCartOffers($demand);
        $terms = [];
        // Prüftor 30.12. (CD-7): the Bauformen of all positions in one read, for the value search below.
        $this->rememberForms(array_values(array_unique(array_filter(array_map('intval', array_column($lines, 'thing'))))));

        // Stefan 16.12.: a stored price is no answer of the shop — asking again renews it. Stefan 28.12. («einmal ausgewählte
        // Ergebnisse mit Datum … wenn veraltet, neu gesucht»): only once it is older than the fresh days; a fresh one counts as answered.
        $fresh = wp_date('Y-m-d', time() - $this->priceDays() * DAY_IN_SECONDS);
        $asked = static fn (array $o): bool => mb_strtolower(trim((string) ($o['merchant'] ?? ''))) === $shop
            && (! \TaxmodStock\Core\StoredSourcePrice::isStored($o) || (string) ($o['date'] ?? '') >= $fresh);
        $keep  = [];
        // Stefan 01.01.2027: a board maker is not searched for a part, a shop not for a bare board.
        $boards   = $this->bareBoards();
        $standard = $this->standardShops();
        $makers   = $this->boardShops();
        $lines    = array_values(array_filter($lines, static fn (array $line): bool => \TaxmodStock\Core\ShopKinds::asks($firm, (int) $line['thing'], $boards, $standard, $makers)));

        foreach ($lines as $i => $line) {
            if ($line['thing'] > 0 && array_filter($line['offers'], $asked) === []) {
                $terms[$i] = array_slice(array_values(array_filter($this->offerQueries($line['thing'], $line['label']), static fn (array $t): bool => ! $t['name']
                    && ($t['firm'] === '' || mb_strtolower($t['firm']) === $shop))), 0, 3);
            }
        }

        // Stefan 16.12. «längere BOM»: the first number of every open position named at once, so a module that can ask many in
        // one call (Nexar) does so; the searches per position below are then answered from its cache.
        do_action(self::OFFERS_PREFETCH, array_values(array_unique(array_filter(array_map(static fn (array $t): string => (string) ($t[0]['query'] ?? ''), $terms)))));

        foreach ($lines as $i => $line) {
            $priced = array_filter($line['offers'], $asked);

            if ($priced !== [] || $line['thing'] <= 0) {
                continue;
            }

            // Strato: a page has some 30 s; what is left waits for the next click (or the background's next run).
            if (microtime(true) > $until || ($max > 0 && $out['asked'] >= $max)) {
                $out['left'] = count($lines) - $i;
                break;
            }

            $quantity = max(1, (int) ceil($line['quantity']));

            // Stefan 30.12.: a resistor none of whose numbers the shop carries is asked once by its value; its cheapest part of
            // the same value, tolerance, power and Bauform stands in the column as a proposal (ValueOffers), never as a source.
            $value = \TaxmodStock\Core\ValueOffers::query($line['label']);
            $steps = [...($terms[$i] ?? []), ...($value === null ? [] : [['query' => $value, 'value' => true]])];

            foreach ($steps as $term) {
                if (! empty($term['value']) && ($max > 0 && $out['asked'] >= $max || microtime(true) > $until)) {
                    $out['left'] = count($lines) - $i;
                    break 2;
                }

                // Stefan 30.12. «nur TME ausgewiesen, dann nur TME suchen»: the modules are told which shop is asked.
                $answer = apply_filters(\TaxmodStock\WordPress\Admin\PurchasePage::OFFERS, ['list' => [], 'errors' => [], 'notes' => []], $term['query'], $quantity, [$name]);
                $said   = array_filter((array) ($answer['errors'] ?? []) + (array) ($answer['notes'] ?? []), static fn (string $who): bool => \TaxmodStock\Core\ApiOffers::sameShop($name, $who), ARRAY_FILTER_USE_KEY);
                $list   = is_array($answer['list'] ?? null) ? array_values(array_filter($answer['list'], 'is_array')) : [];

                if ($said !== []) {
                    // No key, a refusal or the call limit: said once, the rest waits.
                    $out['api']          = true;
                    $out['notes'][$name] = implode(' ', array_map('strval', $said));
                    $out['left']         = count($lines) - $i;
                    break 2;
                }

                // e2e 12.12. (0.64.382): a refusal («kein Schlüssel») asked nothing — only an answered search counts.
                $out['asked']++;
                $out['api'] = $out['api'] || array_filter($list, static fn (array $o): bool => isset($o['breaks']) && \TaxmodStock\Core\ApiOffers::sameShop($name, (string) ($o['merchant'] ?? ''))) !== [];

                if (! $out['api'] && $out['asked'] >= 5) {
                    // Five answers without a part or a word of this shop: it has no API here (a missing part alone says nothing).
                    return $out;
                }

                if (! empty($term['value'])) {
                    if (($row = \TaxmodStock\Core\ValueOffers::best($list, $name, $line['label'], $this->formNameOf($line['thing']), $quantity, $rate)) !== null) {
                        $rows[] = $row + ['thing' => $line['thing']];
                        $out['found']++;
                    }

                    break;
                }

                if (($row = \TaxmodStock\Core\ApiOffers::best($list, $name, $term['query'], $quantity, $rate)) !== null) {
                    $rows[] = $row;
                    // Koordinator 28.12.: kept as the cost price with tax, as a receipt keeps it.
                    $keep[] = ['thing' => $line['thing'], 'firm' => $firm, 'number' => $row['number'], 'price' => $row['price'] * $this->grossFactor($firm, $row['net'] ?? null),
                        'quantity' => max(1.0, (float) $row['quantity']), 'date' => current_time('Y-m-d')];
                    $out['found']++;
                    break;
                }
            }
        }

        if ($rows !== []) {
            $kept = get_transient(self::CART_OFFERS);
            set_transient(self::CART_OFFERS, \TaxmodStock\Core\CartOffers::remember(is_array($kept) ? $kept : [], $name, $rows, current_time('d.m.Y'), time(), 'API'), \TaxmodStock\Core\CartOffers::DAYS * DAY_IN_SECONDS);
            $this->demandOffers = [];
            // Stefan 16.12. «oder auch bei neuen Anfragen»: the answer stays at the matching «Bezugsquelle» for the next estimate.
            $out['stored'] = $this->rememberSourcePrices($keep);
        }

        return $out;
    }

    /**
     * The read carts' offers for a search term, for the filter `taxmod_supplier_offers`.
     *
     * @return list<array<string, mixed>>
     */
    public function cartOffers(string $query): array
    {
        $kept = get_transient(self::CART_OFFERS);

        return is_array($kept) ? \TaxmodStock\Core\CartOffers::find($kept, $query, time()) : [];
    }

    /**
     * @param list<array{number: string, thing: ?int, new?: bool}> $rows
     * @param array<int, int>                                      $chosen
     * @return list<array{0: int, 1: string}> material and number of each line whose number is new to the material
     */
    private function newSources(array $rows, array $chosen): array
    {
        $out = [];

        foreach ($rows as $i => $row) {
            $thing = $row['thing'] ?? ($chosen[$i] ?? 0);

            if ($thing > 0 && (($row['thing'] ?? null) === null || ! empty($row['new']))) {
                $out[] = [(int) $thing, (string) $row['number']];
            }
        }

        // E46 (e2e 12.12.): the cart file falls back on the maker's number where the shop's is unknown (Stefan 07.12.); coming
        // back in the shop's column it is still the maker's — never a «Bezugsquelle» of the shop.
        $makers = $this->makerKeys(array_values(array_unique(array_column($out, 0))));

        return array_values(array_filter($out, static fn (array $o): bool => ! isset($makers[$o[0]][SourcePack::key($o[1])])));
    }

    /**
     * The maker's numbers of these materials, as {@see SourcePack::key()}, one read.
     *
     * @param list<int> $things
     * @return array<int, array<string, true>>
     */
    private function makerKeys(array $things): array
    {
        $fields = $this->partNumberFields();
        $record = $fields === [] || $things === [] ? null : $this->modelRecords($things);
        $out    = [];

        foreach ($record === null ? [] : $things as $thing) {
            foreach ($fields as $field) {
                foreach ($record->all($thing, $field) as $number) {
                    $key = SourcePack::key((string) $number);
                    if ($key !== '') {
                        $out[$thing][$key] = true;
                    }
                }
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function importCartNow(int $firm, array $rows, array $chosen, string $label, int $demand = 0): array
    {
        $names  = array_replace([], ...array_values($this->firms() ?: [[]]));
        $name   = $names[$firm] ?? throw StockError::notAFirm($firm);
        $things = [];

        foreach ($this->newSources($rows, $chosen) as [$thing, $number]) {
            $this->addSource($thing, $firm, $number);
        }

        // The tables are kept per request: the sources just written are read again, so sourcing a demand adds none twice.
        $this->forgetTables('lager', 'source');

        foreach ($rows as $i => $row) {
            $thing = $row['thing'] ?? ($chosen[$i] ?? 0);

            if ($thing < 1) {
                continue;
            }

            $things[$thing] = ['label' => '', 'quantity' => isset($things[$thing]) ? QuantityParts::text((float) $things[$thing]['quantity'] + (float) $row['quantity']) : $row['quantity'], 'number' => $row['number']];
        }

        if ($things === []) {
            throw StockError::nothingToBook();
        }

        $this->checkThings(array_keys($things));

        foreach ($this->recordLabels(array_keys($things)) as $thing => $text) {
            $things[$thing]['label'] = (string) $text;
        }

        // E7 (e2e 11.12.): what an open demand asks for goes into the draft as that demand's position, with its Bezug — else
        // the demand stays open beside the draft and is ordered twice. Only the rest of a line comes in without a Bezug.
        [$things, $applied] = $this->cartFromDemands($firm, $name, $things, $demand);

        if ($things === []) {
            return ['applied' => $applied];
        }

        $done = $this->modelWrite($this->purchasing()->cartImport($name, $label, $things, $this->table('order'), $this->table('purchase')));

        return ['applied' => [...$applied, ...(array) ($done['applied'] ?? [])]] + $done;
    }

    /**
     * E7: the cart's lines taken from open demand positions of the same material — the demand the file was read for first,
     * then the demands that asked this firm («Angefragt bei»), oldest first. A position larger than the line is split
     * ({@see Purchasing::source()}), so its rest stays in the demand.
     *
     * @param array<int, array{label: string, quantity: string, number: string}> $things
     * @return array{0: array<int, array{label: string, quantity: string, number: string}>, 1: list<mixed>} the rest, and what was written
     */
    private function cartFromDemands(int $firm, string $merchant, array $things, int $demand): array
    {
        $s       = $this->structure();
        $orders  = $this->table('order');
        $demands = [];

        foreach ($orders->ids() as $order) {
            if ($this->purchasing()->isDemand((int) $order, $orders) && ((int) $order === $demand || in_array($firm, $this->askedFirms((int) $order), true))) {
                $demands[] = (int) $order;
            }
        }

        usort($demands, static fn (int $a, int $b): int => [$a !== $demand, $a] <=> [$b !== $demand, $b]);
        $applied = [];

        foreach ($demands as $order) {
            foreach (array_map('intval', $this->table('order')->all($order, $s->field('order_lines'))) as $purchase) {
                $purchases = $this->table('purchase');
                $thing     = (int) ($purchases->first($purchase, $s->field('purchase_model')) ?? 0);
                $wanted    = (float) ($things[$thing]['quantity'] ?? 0);
                $there     = (float) ($purchases->first($purchase, $s->field('purchase_quantity')) ?? 0);

                if ($wanted <= 0.0 || $there <= 0.0) {
                    continue;
                }

                $part      = min($wanted, $there);
                $applied   = [...$applied, ...(array) ($this->sourcePosition($order, $purchase, $firm, $merchant, $things[$thing]['number'], null, $part < $there ? QuantityParts::text($part) : null)['applied'] ?? [])];
                $rest      = $wanted - $part;
                $this->forgetTables('order', 'purchase');

                if ($rest > 0.0) {
                    $things[$thing]['quantity'] = QuantityParts::text($rest);
                } else {
                    unset($things[$thing]);
                }
            }
        }

        return [$things, $applied];
    }

    /**
     * Stefan 07.12. «da kommt aber nichts»: what the offers are searched with, most exact first — the material's numbers at
     * its suppliers («Bezugsquellen»), its maker numbers (every field pointing at «Teilenummer», D-1695), then its name made
     * searchable («10 kΩ · ±1 % · 0207» → «10k 1% 0207»). Each term once.
     *
     * @return list<array{query: string, why: string, name: bool, firm: string}> `firm`: the firm whose own number the term is, '' for a maker's number or the name
     */
    public function offerQueries(int $thing, string $label, ?Table $records = null): array
    {
        $out  = [];
        $seen = [];
        $add  = static function (string $query, string $why, bool $name = false, string $firm = '') use (&$out, &$seen): void {
            $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
            $key   = mb_strtolower($query);

            // Stefan 28.12. (Mouser «InvalidCharacters» for «RX24/100W-4Ω±1%»): a number with signs outside ASCII is no shop's
            // number — it is left out, not cleaned into another one. The name is made readable by searchableName().
            if (! $name && preg_match('/[^\x20-\x7E]/', $query) === 1) {
                return;
            }

            if ($query !== '' && ! isset($seen[$key])) {
                $seen[$key] = true;
                $out[]      = ['query' => $query, 'why' => $why, 'name' => $name, 'firm' => $firm];
            }
        };

        if ($thing > 0) {
            $names = array_replace([], ...array_values($this->firms() ?: [[]]));

            foreach ($this->sourcesOf($this->lagerRecordOf($thing)) as $row) {
                $add($row->number, $row->firm === null ? __('Source', 'taxmod-stock') : (string) ($names[$row->firm] ?? __('Source', 'taxmod-stock')), false, $row->firm === null ? '' : (string) ($names[$row->firm] ?? ''));
            }

            $fields = $this->partNumberFields();
            $record = $fields === [] ? null : ($records ?? $this->modelRecords([$thing]));

            foreach ($fields as $field) {
                foreach ($record?->all($thing, $field) ?? [] as $number) {
                    $add((string) $number, __('Manufacturer number', 'taxmod-stock'));
                }
            }
        }

        $add(self::searchableName($label), __('Name', 'taxmod-stock'), true);

        return $out;
    }

    /** A material's name as shops search it: no middle dots or plus-minus, «kΩ» as «k», «µ» as «u». */
    public static function searchableName(string $label): string
    {
        $text = str_replace(['·', '±', 'Ω', 'µ', 'μ', ' %'], [' ', '', '', 'u', 'u', '%'], $label);
        $text = preg_replace('/(\d)\s+((?:[pnumkKMG](?:F|H|V|A|W|Hz)?)|F|H|V|A|W|Hz)\b/u', '$1$2', $text) ?? $text;
        // Stefan 13.12. (Mouser «Invalid Character» on «Rückstellsicherung (PTC) · 500 mA · 1812»): brackets and other
        // punctuation become spaces, and a word shops cannot read (umlauts, other letters outside ASCII) is left out — the
        // German category word finds nothing anyway, its values and the bracketed short word («PTC 500mA 1812») do.
        $text = preg_replace('/(\d),(\d)/u', '$1.$2', $text) ?? $text;
        $text = preg_replace('/[()\[\]{}<>,;:"\'!?*#&|\\\\]+/u', ' ', $text) ?? $text;
        $text = implode(' ', array_filter(preg_split('/\s+/u', $text) ?: [], static fn (string $w): bool => $w !== '' && preg_match('/^[A-Za-z0-9.%+\-\/]+$/', $w) === 1));

        return trim($text);
    }

    /**
     * Stefan 07.12. «lass es uns doch gleich beheben»: the rows of a supplier's draft for its cart file, each with what the
     * material knows — the supplier's number from its «Bezugsquelle» of that firm where the position has none, and the
     * maker's number (every field pointing at «Teilenummer», D-1695) for {@see CartFile}'s fallback. One read of the materials.
     *
     * Stefan 10.12. «eine BOM für verschiedene Anbieter»: with `$for` the same rows for another firm — its numbers from the
     * «Bezugsquellen», else the maker's — so one draft gives each shop its file; `ref` the material's mark for the way back.
     *
     * @return list<array{number: string, quantity: float, label: string, thing: int, maker: string, ref: string}>
     */
    public function cartRows(int $order, int $for = 0): array
    {
        $orders = $this->table('order');
        $p      = $this->purchasing();
        $rows   = $p->cartRows($order, $orders, $this->table('purchase'));
        $things = array_values(array_unique(array_filter(array_column($rows, 'thing'))));

        if ($things === []) {
            return array_map(static fn (array $row): array => $row + ['maker' => '', 'ref' => ''], $rows);
        }

        $names  = array_replace([], ...array_values($this->firms() ?: [[]]));
        $wanted = mb_strtolower(trim($p->merchantOf($order, $orders)));
        $firm   = $for > 0 && isset($names[$for]) ? $for : 0;

        foreach ($firm > 0 ? [] : $names as $id => $name) {
            if ($wanted !== '' && mb_strtolower(trim($name)) === $wanted) {
                $firm = (int) $id;
                break;
            }
        }

        $fields  = $this->partNumberFields();
        $record  = $fields === [] ? null : $this->modelRecords($things);
        // P6: also the orders that name the supplier only as «Plattform» (the mail import's), by his firm's id.
        $earlier = $p->earlierNumbers($p->merchantOf($order, $orders), $things, $order, $orders, $this->table('purchase'), $firm > 0 ? $firm : ($this->firmOfOrder($order) ?? 0));
        // D-1692: the sources of these materials alone, not every Lager record and the whole book (things()).
        $sources = $firm > 0 ? $this->sourcesOfThings($things) : [];
        $out     = [];

        foreach ($rows as $row) {
            $thing = $row['thing'];
            $maker = '';

            foreach ($thing > 0 ? $fields : [] as $field) {
                foreach ($record?->all($thing, $field) ?? [] as $number) {
                    if (($maker = trim((string) $number)) !== '') {
                        break 2;
                    }
                }
            }

            // Stefan 08.12.: the number at this supplier follows the material's «Bezugsquellen» — a number another firm sells it
            // under does not go into this supplier's cart, his own (or the maker's) does.
            if ($firm > 0 && $thing > 0) {
                $row['number'] = SupplierNumber::at($row['number'], $firm, $sources[$thing] ?? [])->number;
            }

            // E46: without a source of supply here, the number this supplier sold it under before — not silently the maker's.
            if (trim($row['number']) === '' && isset($earlier[$thing])) {
                $row['number'] = $earlier[$thing];
            }

            // Live 28.12.: whether the number is this supplier's own — a source of the firm or what he sold it under before.
            $key        = SourcePack::key($row['number']);
            $row['own'] = $key !== '' && ($key === SourcePack::key((string) ($earlier[$thing] ?? ''))
                || array_filter($sources[$thing] ?? [], static fn ($s): bool => $s->firm === $firm && SourcePack::key($s->number) === $key) !== []);

            $out[] = $row + ['maker' => $maker, 'ref' => $thing > 0 ? (class_exists(\Taxmod\WordPress\Admin\ObjectNumber::class) ? \Taxmod\WordPress\Admin\ObjectNumber::text('M', $thing) : (string) $thing) : ''];
        }

        return $out;
    }

    /**
     * One more «Bezugsquelle» (firm + number) at a material, its other sources kept as they are.
     *
     * @return array<string, mixed> the modeller's answer, [] when the material had the number already
     */
    private function addSource(int $thing, int $firm, string $number): array
    {
        $this->checkThings([$thing]);
        $s     = $this->structure();
        $lager = $this->lagerRecordOf($thing);
        $parts = [];

        foreach ($this->sourcesOf($lager) as $row) {
            if ($row->firm === $firm && SourcePack::key($row->number) === SourcePack::key($number)) {
                return [];
            }

            $parts[(string) $row->part] = array_filter([
                (string) $s->field('source_firm')   => $row->firm === null ? '' : (string) $row->firm,
                (string) $s->field('source_number') => $row->number,
            ] + ($s->hasField('source_content') ? [(string) $s->field('source_content') => $row->content] : []), static fn (string $v): bool => $v !== '');
        }

        $parts['new0'] = [(string) $s->field('source_firm') => (string) $firm, (string) $s->field('source_number') => trim($number)];

        return $this->modelWrite((new \TaxmodStock\Core\LagerChanges($s))->sourceLines($thing, $lager, $parts, []));
    }

    /** E31: the one material whose «Teilenummer» is this maker number; none where no or several materials carry it. */
    private function thingByMakerNumber(string $number): ?int
    {
        $hits = array_values(array_unique(array_column(array_filter($this->similarRecords('material', '', $number, 3), static fn (array $m): bool => $m['reason'] === 'identifier' && $m['record'] > 0), 'record')));

        return count($hits) === 1 ? (int) $hits[0] : null;
    }

    /** @return array<string, int> number key → material, over the «Bezugsquellen» of one firm; the first material wins */
    private function sourceIndex(int $firm): array
    {
        $s = $this->structure();

        if (! $s->hasNode('source') || ! $s->hasField('lager_sources')) {
            return [];
        }

        $lager = $this->table('lager');
        $out   = [];

        foreach ($lager->ids() as $record) {
            foreach ($this->sourcesOf($record) as $row) {
                if ($row->firm === $firm && trim($row->number) !== '') {
                    $out[SourcePack::key($row->number)] ??= (int) $lager->first($record, $s->field('lager_thing'));
                }
            }
        }

        return array_filter($out);
    }

    /**
     * Stefan 10.12.: «Bedarf zurücknehmen» of the Fertigung — what is announced or in a supplier's draft for this Bezug and
     * these materials is removed as one act; ordered positions stay.
     *
     * @param list<int> $things
     * @return array<string, mixed>
     */
    public function withdrawReorder(int $reference, array $things): array
    {
        return $this->modelWrite($this->purchasing()->withdraw($reference, array_values(array_unique(array_map('intval', $things))), $this->table('order'), $this->table('purchase')));
    }

    /** @return array<string, mixed> */
    public function unsourcePosition(int $draft, int $purchase): array
    {
        return $this->modelWrite($this->purchasing()->unsource($draft, $purchase, $this->table('order'), $this->table('purchase')));
    }

    /**
     * Stefan 08.12.: several positions of a supplier draft back into their demand as one act; `[]` = all that came from one.
     *
     * @param list<int> $purchases
     * @return array<string, mixed>
     */
    public function unsourcePositions(int $draft, array $purchases): array
    {
        return $this->modelWrite($this->purchasing()->unsourceMany($draft, $purchases, $this->table('order'), $this->table('purchase')));
    }

    /**
     * Stefan 08.12.: the ticked drafts of «Bestellen», each with every position that came from a demand, back as one act.
     * A draft without such a position is left as it is.
     *
     * @param list<int> $drafts
     * @return array<string, mixed>
     */
    public function unsourceOrders(array $drafts): array
    {
        $orders    = $this->table('order');
        $purchases = $this->table('purchase');
        $p         = $this->purchasing();
        $changes   = [];

        foreach (array_values(array_unique($drafts)) as $draft) {
            if ($p->hasDemandLines($draft, $orders, $purchases)) {
                $changes = [...$changes, ...$this->purchasing()->unsourceMany($draft, [], $orders, $purchases)];
            }
        }

        return $changes === [] ? throw StockError::nothingToBook() : $this->modelWrite($changes);
    }

    /**
     * C5: positions of a demand moved into another demand, or a new one with this name.
     *
     * @param list<int> $positions
     * @return array<string, mixed>
     */
    public function moveDemandLines(int $from, array $positions, ?int $to, string $newName): array
    {
        return $this->modelWrite($this->purchasing()->moveLines($from, $positions, $to, $newName, $this->table('order')));
    }

    /**
     * Stefan 08.12./11.12.: ticked demands, or drafts of one supplier, into the oldest ({@see Purchasing::merge()}).
     *
     * @param list<int> $orders
     * @return array<string, mixed>
     */
    public function mergeOrders(array $orders): array
    {
        return $this->modelWrite($this->purchasing()->merge($orders, $this->table('order'), $this->purchasing()->brackets($this->table('purchase'))));
    }

    /** @return array<string, mixed> */
    public function setPositionQuantity(int $order, int $purchase, string $quantity): array
    {
        return $this->modelWrite($this->purchasing()->setQuantity($order, $purchase, $quantity, $this->table('order'), $this->table('purchase'), $this->receivedPurchases()));
    }

    /**
     * D-1308/D-1671: the quantities of a draft's positions from the one «Speichern» of its page, in one write; a quantity
     * left as the page showed it is not written again.
     *
     * @param array<int|string, string> $quantities purchase → quantity as typed
     * @return array<string, mixed>
     */
    public function setPositionQuantities(int $order, array $quantities): array
    {
        $orders    = $this->table('order');
        $purchases = $this->table('purchase');
        $field     = $this->structure()->field('purchase_quantity');
        $received  = $this->receivedPurchases();
        $changes   = [];

        foreach ($quantities as $purchase => $quantity) {
            if (trim($quantity) !== trim((string) ($purchases->first((int) $purchase, $field) ?? '1'))) {
                array_push($changes, ...$this->purchasing()->setQuantity($order, (int) $purchase, $quantity, $orders, $purchases, $received));
            }
        }

        return $changes === [] ? ['applied' => []] : $this->modelWrite($changes);
    }

    /**
     * Stefan 09.12. «oben die Kopfdaten … Bestellnummer des Händlers ist dann ja Teil des Kopfes»: the fields of an order's head —
     * its name and description and the fields the order node declares itself, without its positions and status (process,
     * D-1632) and without what every record inherits (Bilder, Herkunft …).
     *
     * @return array<int, string> relation id → name, in the model's order
     */
    public function orderHeadFields(): array
    {
        $s      = $this->structure();
        $node   = $s->node('order');
        $fields = $this->modelFields($node);
        $skip   = array_filter([$s->field('order_lines'), $s->field('order_status'), $s->hasField('title_image') ? $s->field('title_image') : 0]);
        $first  = array_filter([$s->field('label'), $s->hasField('description') ? $s->field('description') : 0]);
        $out    = [];

        foreach ($first as $id) {
            if (isset($fields[$id])) {
                $out[$id] = $fields[$id]['name'];
            }
        }

        foreach ($fields as $id => $field) {
            // An older modeller does not say where a field is declared: then every field but the skipped ones.
            $own = ! isset($field['declared']) || (int) $field['declared'] === 0 || (int) $field['declared'] === $node;

            if ($own && ! in_array($id, $skip, true) && ! isset($out[$id])) {
                $out[$id] = $field['name'];
            }
        }

        return $out;
    }

    /**
     * The head's fields as the modeller's own controls (D-1250), posted as `kopf[relation]` in `$form`.
     *
     * @return array<int, array{name: string, control: string}>
     */
    public function orderHeadControls(int $order, string $form): array
    {
        $fields   = $this->orderHeadFields();
        $controls = $this->modelControls($this->structure()->node('order'), array_keys($fields), 'kopf', $form, $order);
        $out      = [];

        foreach ($fields as $id => $name) {
            if (isset($controls[$id])) {
                $out[$id] = ['name' => $name, 'control' => $controls[$id]];
            }
        }

        return $out;
    }

    /**
     * The changes of the head as posted: what was typed, and an emptied text field cleared.
     *
     * @param array<int|string, mixed> $posted `$_POST['kopf']`
     * @return list<array<string, mixed>>
     */
    public function orderHeadChanges(int $order, array $posted): array
    {
        if ($posted === []) {
            return [];
        }

        $node   = $this->structure()->node('order');
        $typed  = $this->modelTyped($node, $posted);
        $orders = $this->table('order');
        $values = [];

        foreach (array_keys($this->orderHeadFields()) as $id) {
            if (array_key_exists($id, $typed)) {
                $values[(string) $id] = $typed[$id];
            } elseif (isset($posted[$id]) && ! is_array($posted[$id]) && trim((string) $posted[$id]) === '' && (string) ($orders->first($order, $id) ?? '') !== '') {
                $values[(string) $id] = '';
            }
        }

        return $values === [] ? [] : [['op' => 'set_values', 'record' => (string) $order, 'values' => $values]];
    }

    /**
     * Stefan 09.12.: one «Speichern» for the order's page — its head and its quantities in one write.
     *
     * @param array<int|string, string> $quantities
     * @param array<int|string, mixed>  $head
     * @return array<string, mixed>
     */
    public function saveOrderPage(int $order, array $quantities, array $head): array
    {
        $changes = $this->orderHeadChanges($order, $head);
        $orders  = $this->table('order');
        $purchases = $this->table('purchase');
        $field   = $this->structure()->field('purchase_quantity');
        $received = $this->receivedPurchases();

        foreach ($quantities as $purchase => $quantity) {
            if (trim($quantity) !== trim((string) ($purchases->first((int) $purchase, $field) ?? '1'))) {
                array_push($changes, ...$this->purchasing()->setQuantity($order, (int) $purchase, $quantity, $orders, $purchases, $received));
            }
        }

        return $changes === [] ? ['applied' => []] : $this->modelWrite($changes);
    }

    /** @return array<string, mixed> */
    public function removePosition(int $order, int $purchase): array
    {
        return $this->withDiscarded($order, $this->purchasing()->removeLine($order, $purchase, $this->table('order')));
    }

    /**
     * @param list<int> $purchases
     * @return array<string, mixed>
     */
    public function removePositions(int $order, array $purchases): array
    {
        return $this->withDiscarded($order, $this->purchasing()->removeLines($order, $purchases, $this->table('order')));
    }

    /**
     * D-1611: tells the page that the emptied draft was dropped, so it does not land on a discarded order's page.
     *
     * @param list<array<string, mixed>> $changes
     * @return array<string, mixed>
     */
    private function withDiscarded(int $order, array $changes): array
    {
        $status = (string) $this->structure()->field('order_status');
        $discarded = array_filter($changes, static fn (array $change): bool => ($change['record'] ?? '') === (string) $order && isset($change['values'][$status]));

        return ['discarded' => $discarded !== []] + $this->modelWrite($changes);
    }

    /**
     * Plan 1.1 P2 (Aktionen-Matrix Nr. 7): «Als bestellt markieren» for the ticked drafts of «Bestellen», without an order
     * number (it can be typed on the order later) — one act; «Zurück in Entwurf» under «Bestellt» is the way back.
     *
     * @param list<int> $drafts
     */
    public function markOrderedMany(array $drafts): array
    {
        $orders = $this->table('order');

        return $this->ordersAtOnce($drafts, function (int $draft, Table $table) use ($orders): array {
            $merchant = $this->structure()->hasField('order_merchant') ? (string) $orders->first($draft, $this->structure()->field('order_merchant')) : '';

            return $this->purchasing()->markOrdered($draft, '', $table, $this->linkTemplates($merchant)['order'] !== '' ? $this->platformValue($merchant) : null);
        });
    }

    /**
     * @param array<int|string, mixed> $head `$_POST['kopf']`
     * @return array<string, mixed>
     */
    public function markOrdered(int $draft, string $number, array $head = []): array
    {
        $orders   = $this->table('order');
        $s        = $this->structure();
        // Stefan 09.12.: the head is saved with the step — the supplier's order number typed there is the order's number.
        $changes  = $this->orderHeadChanges($draft, $head);
        $typed    = $head === [] ? [] : $this->modelTyped($s->node('order'), $head);
        $number   = $s->hasField('order_number') && is_string($typed[$s->field('order_number')] ?? null) && trim((string) $typed[$s->field('order_number')]) !== '' ? trim((string) $typed[$s->field('order_number')]) : $number;
        $merchant = $s->hasField('order_merchant') ? (string) (is_string($typed[$s->field('order_merchant')] ?? null) ? $typed[$s->field('order_merchant')] : $orders->first($draft, $s->field('order_merchant'))) : '';

        // D-1405 (INFERRED): a firm is a platform when it carries an order link template (D-1249) — the model marks nothing else.
        return $this->modelWrite([...$changes, ...$this->purchasing()->markOrdered($draft, $number, $orders, $this->linkTemplates($merchant)['order'] !== '' ? $this->platformValue($merchant) : null)]);
    }

    /**
     * Back from «bestellt»: refused once the order has arrived (its «Eingegangen am», as the cockpit reads it).
     *
     * @return array<string, mixed>
     */
    public function orderBackToDraft(int $order, string $receivedOn): array
    {
        return $this->modelWrite($this->purchasing()->backToDraft($order, $this->table('order'), $receivedOn));
    }

    /** @return array<string, mixed> */
    public function discardOrder(int $order): array
    {
        return $this->modelWrite($this->purchasing()->discard($order, $this->table('order'), $this->table('purchase')));
    }

    /** @return array<string, mixed> */
    public function restoreOrder(int $order): array
    {
        return $this->modelWrite($this->purchasing()->restore($order, $this->table('order')));
    }

    /**
     * D-1611 (Stefan 08.12. «Architekt hat versagt»): the ticked orders of a list in one act — «Verwerfen», «Zurück zu
     * Entwurf» (order → its received day) and «Wiederherstellen», each the way back of the other step.
     *
     * @param list<int> $orders
     * @return array<string, mixed>
     */
    public function discardOrders(array $orders): array
    {
        $orders = array_values(array_unique(array_filter(array_map('intval', $orders))));

        if (count($orders) < 2) {
            $purchases = $this->table('purchase');

            return $this->ordersAtOnce($orders, fn (int $order, Table $table): array => $this->purchasing()->discard($order, $table, $purchases));
        }

        // Review 10.12. (M8): demands sharing a supplier's draft are discarded one after the other, each reading what the one
        // before left — the draft emptied by the last is dropped; still one act.
        return $this->modelWhole(function () use ($orders): array {
            $applied = [];

            foreach ($orders as $order) {
                $applied = [...$applied, ...(array) ($this->discardOrder($order)['applied'] ?? [])];
                $this->forgetTables('order', 'purchase');
            }

            return ['applied' => $applied];
        });
    }

    /**
     * @param array<int, string> $orders order → the day its goods arrived, '' for none
     * @return array<string, mixed>
     */
    public function ordersBackToDraft(array $orders): array
    {
        return $this->ordersAtOnce(array_keys($orders), fn (int $order, Table $table): array => $this->purchasing()->backToDraft($order, $table, $orders[$order] ?? ''));
    }

    /**
     * @param list<int> $orders
     * @return array<string, mixed>
     */
    public function restoreOrders(array $orders): array
    {
        return $this->ordersAtOnce($orders, fn (int $order, Table $table): array => $this->purchasing()->restore($order, $table));
    }

    /**
     * @param list<int> $orders
     * @param \Closure(int, Table): list<array<string, mixed>> $step
     * @return array<string, mixed>
     */
    private function ordersAtOnce(array $orders, \Closure $step): array
    {
        $orders = array_values(array_unique(array_filter(array_map('intval', $orders))));

        if ($orders === []) {
            throw StockError::nothingToBook();
        }

        $table   = $this->table('order');
        $changes = [];

        foreach ($orders as $order) {
            $changes = [...$changes, ...$step($order, $table)];
        }

        return $this->modelWrite($changes);
    }

    /** @param list<int> $things each must be a record under the things' root */
    private function checkThings(array $things): void
    {
        if ($things === []) {
            return;
        }

        $tree  = $this->tree();
        $nodes = $this->modelNodesOf($things);

        foreach ($things as $thing) {
            if (! isset($nodes[$thing], $tree[$nodes[$thing]])) {
                throw StockError::notAThing($thing);
            }
        }
    }

    /** @param list<NewThing> $new each goes into a node under the things' root */
    private function checkGroups(array $new): void
    {
        $tree = $this->tree();

        foreach ($new as $thing) {
            if (! isset($tree[$thing->node])) {
                throw StockError::notAGroup($thing->node);
            }
        }
    }

    /**
     * D-1360: a material's Standard-Lagerorte with some of them replaced, as set_values takes them — an ordered list (the
     * modeller refuses a plain value on a field holding several), none empty; a place standing twice afterwards stays once.
     *
     * @param list<int> $places
     * @param callable(int): int $replace
     * @return string|array{values: list<string>}
     */
    private static function placesReplaced(array $places, callable $replace): string|array
    {
        $out = array_values(array_unique(array_filter(array_map($replace, $places), static fn (int $at): bool => $at > 0)));

        return $out === [] ? '' : ['values' => array_map('strval', $out)];
    }

    // ── The model through the one door of the request (D-1644, S1) ──────────────────────────────────────────────────────
    // *The module kept a gateway with its own door; every module now reads through `ModelDoor::shared()`, which reads a node
    // once for all of them and again after any write into the model. A refusal is said in the module's words.*



    private function modelTable(int $node): Table
    {
        return $this->quantitiesFolded(new Table($this->modelAsk(fn (): array => ModelDoor::shared()->records($node))));
    }

    /**
     * D-1656: every quantity a table holds, read through the one reader — a part becomes its number in the material's Lager unit.
     * Only a table that holds a quantity asks; one read for the parts, one for their conversions (CD-7).
     */
    private function quantitiesFolded(Table $table): Table
    {
        $s      = $this->structure();
        $keys   = [];

        foreach (QuantityParts::KEYS as $key) {
            if ($s->hasField($key)) {
                $keys[$s->field($key)] = $key;
            }
        }

        $fields = [];

        foreach ($table->ids() as $record) {
            foreach (array_intersect_key($table->valuesOf($record), $keys) as $field => $values) {
                $fields[$field] = true;
            }

            if (count($fields) === count($keys)) {
                break;
            }
        }

        if ($fields === []) {
            return $table;
        }

        $fields     = array_keys($fields);
        $quantities = $this->quantityParts();
        $parts      = $quantities->partsIn($table, $fields);

        if ($parts === []) {
            return $table;
        }

        $held = $this->modelAsk(fn (): array => ModelDoor::shared()->unitValueParts($parts));

        return $quantities->folded(
            $table,
            $fields,
            $held,
            fn (int $record, int $field): ?int => $this->thingOfQuantity($table, $record, $keys[$field]),
            fn (array $prefixes): array => $this->modelAsk(fn (): array => ModelDoor::shared()->factorsOf($prefixes))
        );
    }

    /** D-1656: the material a quantity counts — the position's own, else its lot's. */
    private function thingOfQuantity(Table $table, int $record, string $key): ?int
    {
        $s     = $this->structure();
        $owner = ['set_content_quantity' => 'set_content_thing', 'calc_scrap_quantity' => 'calc_scrap_thing', 'line_quantity' => 'line_thing',
            'purchase_quantity' => 'purchase_model', 'position_count' => 'position_part', 'sub_line_count' => 'sub_line_thing'][$key] ?? '';
        // Stefan 16.12.: a source's «Ab Menge» names no material of its own — counted as written.
        $own   = $owner !== '' && $s->hasField($owner) ? (int) $table->first($record, $s->field($owner)) : 0;

        if ($own > 0) {
            return $own;
        }

        $lot = $key === 'line_quantity' ? (int) $table->first($record, $s->field('line_lot')) : 0;

        return $lot > 0 ? ((int) $this->table('lot')->first($lot, $s->field('lot_thing')) ?: null) : null;
    }

    /**
     * D-1656: the one reader and writer of quantities; plain numbers on a modeller without unit-value parts or before the act.
     */
    public function quantityParts(): QuantityParts
    {
        if ($this->quantityParts !== null) {
            return $this->quantityParts;
        }

        $s      = $this->structure();
        $fields = array_values(array_map(static fn (string $key): int => $s->field($key), array_filter(QuantityParts::KEYS, static fn (string $key): bool => $s->hasField($key))));
        $door   = ModelDoor::shared();

        if ($fields === [] || ! method_exists($door, 'unitValueParts') || ! $s->hasValue('unit_piece')) {
            return $this->quantityParts = QuantityParts::plain();
        }

        $amounts = $this->modelAsk(fn (): array => $door->amountFields($fields));

        if ($amounts === []) {
            return $this->quantityParts = QuantityParts::plain();
        }

        [$number, $unit, $prefix] = $this->modelAsk(fn (): array => $door->unitValueFields());

        return $this->quantityParts = new QuantityParts(
            array_fill_keys($amounts, true),
            $number,
            $unit,
            $prefix,
            $s->value('unit_piece'),
            fn (int $thing): array => $this->lagerUnitOf($thing),
            fn (int $lot): ?int => ((int) $this->table('lot')->first($lot, $s->field('lot_thing'))) ?: null,
        );
    }

    /**
     * D-1656, D-1019: the Lager unit and prefix of a material, 0 where it names none — from the Lager view, not through
     * {@see self::things()}, which reads the ledger and so the quantities themselves.
     *
     * @return array{unit: int, prefix: int}
     */
    private function lagerUnitOf(int $thing): array
    {
        $s = $this->structure();

        if (! $s->hasField('lager_unit')) {
            return ['unit' => 0, 'prefix' => 0];
        }

        $lager = $this->table('lager');

        $record = $this->lagerRecordOf($thing);

        return $record === null ? ['unit' => 0, 'prefix' => 0] : [
            'unit'   => (int) $lager->first($record, $s->field('lager_unit')),
            'prefix' => $s->hasField('lager_prefix') ? (int) $lager->first($record, $s->field('lager_prefix')) : 0,
        ];
    }

    /** D-1656: a Vorgang's bookings, writing quantities through {@see self::quantityParts()}. */
    private function bookings(string $today): Bookings
    {
        return new Bookings($this->structureWithKinds(), $today, $this->quantityParts());
    }

    /**
     * D-1555: the Feldkatalog in tree order; empty on a modeller without it.
     *
     * @return list<array{id: int, name: string, parent: int, depth: int, role: string, uses: int}>
     */
    private function modelCatalogue(): array
    {
        return method_exists(ModelDoor::shared(), 'catalogue') ? $this->modelAsk(fn (): array => ModelDoor::shared()->catalogue()) : [];
    }

    /** @return array<int, array{name: string, target: int, type: string|null, kind: string, multiplicity: string}> relation id → field */
    private function modelFields(int $node): array
    {
        return $this->modelAsk(fn (): array => ModelDoor::shared()->fields($node));
    }

    /**
     * D-1250: the modeller's own controls for these fields, posted as `$prefix[relation]`; nothing on a modeller without them.
     *
     * @param list<int>          $relations
     * @param array<int, string> $values characters by relation id where there is no record yet
     * @param array<int, int>    $roots  relation id → the node its chooser is narrowed to
     * @param list<int>          $required relations whose choice this form demands an answer for (D-1921)
     * @return array<int, string> relation id → markup, escaped
     */
    private function modelControls(int $node, array $relations, string $prefix, string $formId = '', int $record = 0, array $values = [], array $roots = [], array $required = []): array
    {
        // D-1298: `$roots` narrows a chooser to a branch (modeller 0.2.63). D-1921: `$required` — the choices this form demands an
        // answer for get `required` from the modeller (1.9.38, MIN_MODELLER).
        return method_exists(ModelDoor::shared(), 'controls') ? ModelDoor::shared()->controls($node, $relations, $prefix, $formId, $record, $values, $roots, $required) : [];
    }

    /**
     * @param array<int|string, mixed> $submitted `$_POST[$prefix]`; `mixed`: as posted
     * @return array<int, string> relation id → raw value, empty ones left out
     */
    private function modelTyped(int $node, array $submitted): array
    {
        // Earth r105: a value the modeller cannot read (a word in a record field) is a message, never a white page (CD-10, D-1254).
        try {
            return method_exists(ModelDoor::shared(), 'typed') ? ModelDoor::shared()->typed($node, $submitted) : [];
        } catch (\Taxmod\Core\Exception\DomainError $e) {
            throw StockError::modelRefused($e->getMessage());
        }
    }

    /**
     * D-1259: a group property of these nodes, own or inherited; empty on a modeller without group properties.
     *
     * @param list<int> $nodes
     * @return array<int, bool|int|null> node → value
     */
    private function modelProperties(array $nodes, string $key): array
    {
        return $nodes !== [] && method_exists(ModelDoor::shared(), 'propertiesOf') ? $this->modelAsk(fn (): array => ModelDoor::shared()->propertiesOf($nodes, $key)) : [];
    }

    /**
     * D-1259: only the values set at these nodes themselves, nothing inherited (modeller 0.2.43).
     *
     * @param list<int> $nodes
     * @return array<int, bool|int> node → own value; a node without one is missing
     */
    private function modelOwnProperties(array $nodes, string $key): array
    {
        return $nodes !== [] && method_exists(ModelDoor::shared(), 'ownPropertiesOf') ? $this->modelAsk(fn (): array => ModelDoor::shared()->ownPropertiesOf($nodes, $key)) : [];
    }

    /**
     * D-1268: who points at these records through any field, in one read (modeller 0.2.45; deleting needs 0.2.47).
     *
     * @param list<int> $records
     * @return array<int, list<int>> referred record → the records pointing at it
     */
    private function modelReferrersOf(array $records): array
    {
        // D-1270: before 0.2.47 removing a place emptied the oldest line naming it, and that line's stock moved home.
        if (! method_exists(ModelDoor::shared(), 'referrersOf') || version_compare((string) \Taxmod\WordPress\Plugin::VERSION, '0.2.47', '<')) {
            throw StockError::fromModel('The Taxonomy Modeller is too old to delete a place (0.2.47).');
        }

        return $records === [] ? [] : $this->modelAsk(fn (): array => ModelDoor::shared()->referrersOf($records));
    }

    /** D-1284: the node a field points to (modeller 0.2.56); 0 before, so a label by Bauform simply stays away. */
    private function modelTargetOf(int $relation): int
    {
        return method_exists(ModelDoor::shared(), 'targetOf') ? $this->modelAsk(fn (): array => [ModelDoor::shared()->targetOf($relation)])[0] : 0;
    }

    /**
     * D-1291: the modeller's words for these fields of these records (modeller 0.2.59); none before, and the caller keeps its
     * plain number.
     *
     * @param list<int> $records
     * @param list<int> $relations
     * @return array<int, array<int, string>> relation id → record id → word
     */
    private function modelFieldWords(array $records, array $relations): array
    {
        return method_exists(ModelDoor::shared(), 'fieldWords') ? $this->modelAsk(fn (): array => ModelDoor::shared()->fieldWords($records, $relations)) : [];
    }

    /** D8, D-1331: whether the modeller can make a node below another (0.2.79). */
    private function modelCanCreateChild(): bool
    {
        return method_exists(ModelDoor::shared(), 'createChild');
    }

    /** D8, D-1331: a new node below `$parent`, of its default child class; one act, undoable. */
    private function modelCreateChild(int $parent, string $name): int
    {
        if (! $this->modelCanCreateChild()) {
            throw StockError::fromModel('The Taxonomy Modeller is too old to create a group (0.2.79).');
        }

        return (int) ($this->modelAsk(fn (): array => ['id' => ModelDoor::shared()->createChild($parent, $name)])['id'] ?? 0);
    }

    /** D-1474: whether the modeller offers the choice-list door (0.2.152). */
    private function modelCanKeepChoiceLists(): bool
    {
        return method_exists(ModelDoor::shared(), 'constantsRoot');
    }

    /** D-1479: whether the modeller knows variants (0.2.154): parents in the lists, «Als Varianten zusammenfassen». */
    private function modelKnowsVariants(): bool
    {
        return method_exists(ModelDoor::shared(), 'variantParents');
    }

    /**
     * D-1479: variant → parent among the records of these nodes.
     *
     * @param list<int> $nodes
     * @return array<int, int>
     */
    private function modelVariantParents(array $nodes): array
    {
        return $this->modelKnowsVariants() && $nodes !== [] ? $this->modelAsk(fn (): array => ModelDoor::shared()->variantParents($nodes)) : [];
    }

    /** D-1474: the node every choice list hangs below. */
    private function modelConstantsRoot(): int
    {
        return $this->modelCanKeepChoiceLists() ? (int) ($this->modelAsk(fn (): array => ['id' => ModelDoor::shared()->constantsRoot()])['id'] ?? 0) : 0;
    }

    /**
     * D-1474: how many values choose each of these nodes, in one query.
     *
     * @param list<int> $nodes
     * @return array<int, int>
     */
    private function modelConstantUses(array $nodes): array
    {
        return $this->modelCanKeepChoiceLists() ? $this->modelAsk(fn (): array => ModelDoor::shared()->constantUses($nodes)) : [];
    }

    /**
     * D-1474: one change to a choice list through the modeller's door — `rename`, `merge`, `trash` or `undo`; its change number.
     *
     * @param list<int|string> $arguments
     */
    private function modelKeepChoiceList(string $change, array $arguments): int
    {
        if (! $this->modelCanKeepChoiceLists()) {
            throw StockError::fromModel('The Taxonomy Modeller is too old to keep choice lists (0.2.152).');
        }

        return (int) ($this->modelAsk(fn (): array => ['act' => match ($change) {
            'rename' => ModelDoor::shared()->renameNode((int) $arguments[0], (string) $arguments[1]),
            'merge'  => ModelDoor::shared()->mergeConstant((int) $arguments[0], (int) $arguments[1]),
            'trash'  => ModelDoor::shared()->trashUnusedConstant((int) $arguments[0]),
            'undo'   => ModelDoor::shared()->undoModel((int) $arguments[0]),
        }])['act'] ?? 0);
    }

    /** D-1259: one act, undoable; null lets the node inherit again. */
    private function modelSetProperty(int $node, string $key, bool|int|null $value): void
    {
        if (! method_exists(ModelDoor::shared(), 'ownPropertiesOf')) {
            throw StockError::fromModel('The Taxonomy Modeller is too old for group properties (0.2.43).');
        }

        $this->modelAsk(function () use ($node, $key, $value): array {
            ModelDoor::shared()->setProperty($node, $key, $value);

            return [];
        });
    }

    /** @return array<int, array{name: string, parent: int, class: string, hidden: bool}> */
    private function modelTree(int $root): array
    {
        return $this->modelAsk(fn (): array => ModelDoor::shared()->tree($root));
    }

    /**
     * @param list<int> $records
     * @return array<int, int> record id → node id
     */
    private function modelNodesOf(array $records): array
    {
        return ModelDoor::shared()->nodesOf($records);
    }

    /**
     * @param list<int>                                   $nodes
     * @param list<array{text: string, nodes: list<int>}> $conditions
     * @return list<int>
     */
    private function modelRecordsMatching(array $nodes, array $conditions, int $limit): array
    {
        return ModelDoor::shared()->recordsMatching($nodes, $conditions, $limit);
    }

    /**
     * @param list<int> $nodes
     * @return array<int, int> record id → node id
     */
    private function modelRecordsOf(array $nodes, int $limit): array
    {
        return ModelDoor::shared()->recordsOf($nodes, $limit);
    }

    /**
     * The records whose field `$relation` points at one of these, or null from a modeller without that read (before 0.1.184).
     *
     * @param list<int> $records
     * @return list<int>|null
     */
    /**
     * Live-Check 53: the records of a node dated `$from` to `$to` (both included); null on a modeller without the read.
     *
     * @return list<int>|null
     */
    private function modelRecordsDated(int $node, int $relation, string $from, string $to): ?array
    {
        return method_exists(ModelDoor::shared(), 'recordsDated') ? $this->modelAsk(fn (): array => ModelDoor::shared()->recordsDated($node, $relation, $from, $to)) : null;
    }

    private function modelReferrers(array $records, int $relation): ?array
    {
        return method_exists(ModelDoor::shared(), 'referrers') ? ModelDoor::shared()->referrers($records, $relation) : null;
    }

    /** D-1541: whether the modeller has the one rule book (0.2.194). */
    private function modelKnowsRules(): bool
    {
        return method_exists(ModelDoor::shared(), 'firstRule');
    }

    /**
     * D-1541: the first rule that holds, decided by the modeller's rule book; null: none holds — the caller's default.
     *
     * @param list<array{id: int, position: int, conditions: array<int, int>, filters: list<array{field: int, value: string, operator: string}>}> $rules
     * @param array<int, list<int>>    $context
     * @param array<int, list<string>> $values
     */
    private function modelFirstRule(array $rules, array $context, array $values): ?int
    {
        return ModelDoor::shared()->firstRule($rules, $context, $values);
    }

    /** @param list<int> $records */
    private function modelRecords(array $records): ?Table
    {
        return $this->quantitiesFolded(new Table(ModelDoor::shared()->valuesOf($records)));
    }

    /** @return array<int, string> child node id → name */
    private function modelChildren(int $node): array
    {
        return $this->modelAsk(fn (): array => ModelDoor::shared()->children($node));
    }

    /** @return array{name: string, steps: array<int, int>} */
    private function modelSubtree(int $root): array
    {
        return $this->modelAsk(fn (): array => ModelDoor::shared()->subtree($root));
    }


    /**
     * @param list<array<string, mixed>> $changes
     * @return array<string, mixed> the modeller's answer, with the new ids under `refs`
     */
    private function modelWrite(array $changes): array
    {
        $this->refuseRevisionAsMaterial($changes);

        $result = $this->modelAsk(fn (): array => ModelDoor::shared()->write($changes));

        // Stage 1.2 step 1: the stored place stock follows every booking, in the same act (D-1419) — only the booking writes it.
        $this->followPlaceStock($changes, $result);

        return $result;
    }

    /**
     * Stefan 02.01.2027: no lot or stock record gets a board revision as its material — the bare board or the
     * finished material is meant. Old cases can still be booked out and moved away ({@see RevisionAsMaterial}).
     *
     * @param list<array<string, mixed>> $changes
     */
    private function refuseRevisionAsMaterial(array $changes): void
    {
        $s      = $this->structure();
        $fields = array_values(array_map(static fn (string $key): int => $s->field($key), array_filter(['lot_thing', 'lager_thing'], static fn (string $key): bool => $s->hasField($key))));

        if ($fields === [] || ! $s->hasNode('board_revision') || \TaxmodStock\Core\RevisionAsMaterial::named($changes, $fields, [0 => true], true) === []
            || ! self::nodeAlive($s->node('board_revision'))) {
            return;
        }

        $named = \TaxmodStock\Core\RevisionAsMaterial::named($changes, $fields, array_fill_keys(array_map('intval', $this->table('board_revision')->ids()), true));

        if ($named !== []) {
            throw StockError::revisionAsMaterial($named[0]);
        }
    }

    /**
     * Stage 1.2 step 1 (Stefan 23.12. «Ja, schrittweise»): the stored rows of the lots a write touched, made what the book says.
     * Nothing without the node «Platzbestand» (before its data act) or with the switch off.
     *
     * @param list<array<string, mixed>> $changes
     * @param array<mixed>               $result the write's answer, whose `refs` name the records it created
     */
    private function followPlaceStock(array $changes, array $result): void
    {
        $s = $this->structure();

        if (! self::placeStockKept($s)) {
            return;
        }

        $refs = (array) ($result['refs'] ?? []);
        $lots = [];

        foreach (\TaxmodStock\Core\PlaceStock::touchedLots($s, $changes) as $lot) {
            $id = is_int($lot) ? $lot : (int) ($refs[$lot] ?? 0);

            if ($id > 0) {
                $lots[$id] = $id;
            }
        }

        if ($lots === []) {
            return;
        }

        $writes = (new self())->placeStockWrites(array_values($lots));

        if ($writes !== []) {
            $this->modelAsk(fn (): array => ModelDoor::shared()->write($writes));
        }
    }

    /** Stage 1.2 step 1: whether the stored place stock is kept — the node is there and the switch is not off. */
    public static function placeStockKept(\TaxmodStock\Core\Structure $s): bool
    {
        return $s->hasNode('place_stock') && $s->hasField('place_stock_lot') && $s->hasField('place_stock_quantity')
            && get_option(self::PLACE_STOCK_OPTION, 'on') !== 'off' && self::nodeAlive($s->node('place_stock'));
    }

    /** @var array<int, bool> node id → whether the model still has it, per request */
    private static array $alive = [];

    /**
     * Lauf 8 (Gesamttest 2.0): whether the model still has this node — after the way back of a model act its role may still
     * stand in the structure; such a role is a finding ({@see staleRoles()}), it never breaks a page or a booking.
     */
    public static function nodeAlive(int $node): bool
    {
        if ($node <= 0) {
            return false;
        }

        if (! isset(self::$alive[$node])) {
            try {
                ModelDoor::shared()->fields($node);
                self::$alive[$node] = true;
            } catch (\Throwable) {
                self::$alive[$node] = false;
            }
        }

        return self::$alive[$node];
    }

    /**
     * Lauf 8: the roles of the structure whose node, field or value is no longer in the model — remove them under Settings ›
     * Structure. Nachtcheck 25.12.: fields (e.g. place_stock_*) and values (e.g. function_resource) too, each in one query.
     *
     * @return list<array{role: string, node: int, kind: string}> node: the id the role names
     */
    public function staleRoles(): array
    {
        $roles = $this->structure()->toArray();
        $out   = [];

        foreach ((array) ($roles['nodes'] ?? []) as $role => $node) {
            if ((int) $node > 0 && ! self::nodeAlive((int) $node)) {
                $out[] = ['role' => (string) $role, 'node' => (int) $node, 'kind' => 'node'];
            }
        }

        $door = ModelDoor::shared();

        $fields  = (array) ($roles['fields'] ?? []);
        $targets = $door->targetsOf(array_values(array_map('intval', $fields)));

        foreach ($fields as $role => $field) {
            if ((int) $field > 0 && ! isset($targets[(int) $field])) {
                $out[] = ['role' => (string) $role, 'node' => (int) $field, 'kind' => 'field'];
            }
        }

        $values = array_values(array_filter(array_map('intval', (array) ($roles['values'] ?? [])), static fn (int $id): bool => $id > 0));
        // A value is mostly a node of the constants (a choice), some are records (location_default): known as either, two reads.
        $known  = $values === [] ? [] : $door->pathsOf($values) + $door->nodesOf($values);

        foreach ((array) ($roles['values'] ?? []) as $role => $value) {
            if ((int) $value > 0 && ! isset($known[(int) $value])) {
                $out[] = ['role' => (string) $role, 'node' => (int) $value, 'kind' => 'value'];
            }
        }

        return $out;
    }

    /** Stage 1.2 step 1: «off» stops writing the stored place stock (way back without a release); «read» lets pages read it. */
    public const PLACE_STOCK_OPTION = 'taxmod_stock_place_stock';

    /**
     * The writes that make the stored rows of these lots what the book says (empty: they agree), read fresh.
     *
     * @param list<int> $lots
     * @return list<array<string, mixed>>
     */
    public function placeStockWrites(array $lots): array
    {
        $s = $this->structure();

        $ledger = $this->ledgerOf($lots);

        return \TaxmodStock\Core\PlaceStock::changes($s, \TaxmodStock\Core\PlaceStock::differences(
            \TaxmodStock\Core\PlaceStock::computed($ledger, $lots, $this->placedReservations($ledger)),
            $this->storedPlaceStock($lots)
        ));
    }

    /**
     * The stored rows of these lots — along the reference «Posten», else the node read whole and filtered.
     *
     * @param list<int>|null $lots null: every row
     * @return array<string, array{row: int, lot: int, place: int, thing: int, quantity: float}>
     */
    public function storedPlaceStock(?array $lots = null): array
    {
        $s    = $this->structure();
        $rows = $lots === null ? null : $this->referringTo($lots, 'place_stock_lot', 'place_stock');
        $all  = \TaxmodStock\Core\PlaceStock::stored($s, $rows === null ? $this->table('place_stock') : $this->recordsOf('place_stock', $rows));

        if ($lots === null || $rows !== null) {
            return $all;
        }

        $wanted = array_flip($lots);

        return array_filter($all, static fn (array $row): bool => isset($wanted[$row['lot']]));
    }

    /**
     * Plan 2.0 B9: one stored place stock row by its id — what its label code «S-<row>» names; null when the id is no such row.
     *
     * @return array{row: int, lot: int, place: int, thing: int, reference: int, quantity: float}|null
     */
    public function placeStockRow(int $row): ?array
    {
        $s = $this->structure();

        if ($row <= 0 || ! self::placeStockKept($s)) {
            return null;
        }

        foreach (\TaxmodStock\Core\PlaceStock::stored($s, $this->recordsOf('place_stock', [$row])) as $found) {
            if ($found['row'] === $row && $found['lot'] > 0 && $found['thing'] > 0) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The stored row of this lot at this place without a Bezug — the row a place stock label names; 0 when none is kept.
     */
    public function placeStockRowAt(int $lot, int $place): int
    {
        if ($lot <= 0 || $place <= 0 || ! self::placeStockKept($this->structure())) {
            return 0;
        }

        return (int) ($this->storedPlaceStock([$lot])[$lot . ':' . $place . ':0']['row'] ?? 0);
    }

    /**
     * Stage 1.2 step 1: stored against computed for the whole book — the nightly comparison and the migration's dry run.
     *
     * @return list<array{kind: string, lot: int, place: int, thing: int, row: int, stored: float, computed: float}>
     */
    public function placeStockDifferences(): array
    {
        if (! $this->structure()->hasNode('place_stock')) {
            return [];
        }

        $ledger = $this->ledger();

        return \TaxmodStock\Core\PlaceStock::differences(
            \TaxmodStock\Core\PlaceStock::computed($ledger, $this->table('lot')->ids(), $this->placedReservations($ledger)),
            $this->storedPlaceStock()
        );
    }

    /**
     * Stage 1.2 step 2, the move of the old reservations (Stefan 23.12.: «eigene Karte mit Probelauf»): every open position without
     * lot or place gets lot and place — its own lot where it names one, else the material's lots oldest first; per lot the places
     * outside reserved places first (INF-158), only what is not reserved there yet. Dry run: the proposal only. Written: per
     * position one act — the old position taken back (Storno), the same Bezug and deadline reserved at the rows proposed.
     *
     * @return array{dry_run: bool, positions: list<array{line: int, deal: int, subject: int, thing: int, quantity: float, rows: list<array{lot: int, place: int, quantity: float}>, left: float, refused: string}>, moved: int}
     */
    public function moveReservationsToPlaces(bool $dryRun, string $now = '', string $who = ''): array
    {
        $ledger   = $this->ledger();
        $res      = $this->reservations();
        $at       = $res->atPlaces($ledger);
        $heads    = $res->all();
        $reserved = $this->reservedPlaces();
        $taken    = [];
        $out      = [];

        foreach ($at['placed'] as $r) {
            $taken[$r['lot']][$r['place']] = ($taken[$r['lot']][$r['place']] ?? 0.0) + $r['quantity'];
        }

        foreach ($at['unplaced'] as $u) {
            $left = $u['quantity'];
            $rows = [];

            foreach ($u['lot'] !== null ? [$u['lot']] : $ledger->lotsOf($u['thing']) as $lot) {
                $places = $ledger->placesOf($lot);
                // INF-158: outside reserved places first, then the rest; each in the book's order.
                uksort($places, static fn (int $a, int $b): int => (int) $reserved->isFlagged($a) <=> (int) $reserved->isFlagged($b));

                foreach ($places as $place => $there) {
                    $free = (float) $there - ($taken[$lot][$place] ?? 0.0);
                    $part = min($left, $free);

                    if ($part <= 0.0000001) {
                        continue;
                    }

                    $rows[]                  = ['lot' => (int) $lot, 'place' => (int) $place, 'quantity' => $part];
                    $taken[$lot][$place]     = ($taken[$lot][$place] ?? 0.0) + $part;
                    $left                   -= $part;

                    if ($left <= 0.0000001) {
                        break 2;
                    }
                }
            }

            $out[] = $u + ['rows' => $rows, 'left' => max(0.0, $left), 'refused' => ''];
        }

        $moved = 0;

        foreach ($dryRun ? [] : $out as $i => $p) {
            if ($p['rows'] === []) {
                continue;
            }

            try {
                $this->modelWhole(function () use ($p, $heads, $now, $who): void {
                    (new self())->cancelReservation($p['deal'], $p['line'], $now, $who);
                    (new self())->reserveRows($p['subject'], (string) ($heads[$p['deal']]['deadline'] ?? ''), array_map(
                        static fn (array $row): ReservationRow => new ReservationRow($p['thing'], \TaxmodStock\Core\QuantityParts::text($row['quantity']), $row['lot'], null, $row['place']),
                        $p['rows']
                    ), $now, (string) ($heads[$p['deal']]['label'] ?? ''));
                });
                $moved++;
            } catch (StockError $e) {
                $out[$i]['refused'] = $e->reason . ': ' . $e->detail;
            }
        }

        return ['dry_run' => $dryRun, 'positions' => $out, 'moved' => $moved];
    }

    /**
     * Stage 1.2 step 2 (Stefan 23.12. «Ja, am Platzbestand»): the reservations standing at a lot and place, once the row carries
     * a Bezug; none before its field is there.
     *
     * @return list<array{lot: int, place: int, subject: int, quantity: float}>
     */
    private function placedReservations(Ledger $ledger): array
    {
        return $this->structure()->hasField('place_stock_reference') ? $this->reservations()->atPlaces($ledger)['placed'] : [];
    }

    /**
     * Stage 1.2 step 1, the migration: every row the book says, written in acts of at most `$chunk` writes. Dry run: only the counts.
     *
     * Lauf 8: in batches of at most `$maxOps` operations (the modeller takes 500), and at most `$limit` rows per call (0 = all) so
     * a call stays short; each batch is one act, whole or not at all. Run again, it starts from what still differs — a call
     * broken off by a timeout goes on without doubles. `left` = rows still to write after this call.
     *
     * @return array{dry_run: bool, missing: int, extra: int, quantity: int, written: int, acts: int, left: int}
     */
    public function buildPlaceStock(bool $dryRun, int $maxOps = 400, int $limit = 0): array
    {
        $s     = $this->structure();
        $diffs = $this->placeStockDifferences();
        $count = ['missing' => 0, 'extra' => 0, 'quantity' => 0];

        foreach ($diffs as $d) {
            $count[$d['kind']]++;
        }

        $written = 0;
        $acts    = 0;
        $now     = $limit > 0 ? array_slice($diffs, 0, $limit) : $diffs;

        if (! $dryRun && $now !== []) {
            foreach (\TaxmodStock\Core\PlaceStock::batches($s, $now, min(500, $maxOps)) as $changes) {
                $this->modelWhole(fn (): array => $this->modelAsk(fn (): array => ModelDoor::shared()->write($changes)));
                // A row is one remove/set, or a create with its set.
                $written += count(array_filter($changes, static fn (array $c): bool => $c['op'] !== 'create_record'));
                $acts++;
            }
        }

        return ['dry_run' => $dryRun] + $count + ['written' => $written, 'acts' => $acts, 'left' => count($diffs) - $written];
    }

    /**
     * Several writes of one booking as one act: whole or not at all (D-1419), and one undo (D-1410).
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function modelWhole(callable $work): mixed
    {
        // ⚠️ *An older modeller without the bracket: the writes stand one by one, as before.*
        if (! method_exists(ModelDoor::class, 'inAct')) {
            return $work();
        }

        return ModelDoor::inAct($work)['result'];
    }

    /**
     * @param callable(): array<mixed> $read
     * @return array<mixed>
     */
    private function modelAsk(callable $read): array
    {
        try {
            return $read();
        } catch (ModelDoorRefused $refused) {
            throw StockError::fromModel($refused->getMessage());
        }
    }
}
