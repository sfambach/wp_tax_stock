<?php declare(strict_types=1);

namespace TaxmodStock\WordPress;

use TaxmodStock\Core\BuildPrices;
use TaxmodStock\Core\Calculation;
use TaxmodStock\Core\CostRecalculation;
use TaxmodStock\Core\TestTime;
use TaxmodStock\Core\InboundChanges;
use TaxmodStock\Core\InboundOrder;
use TaxmodStock\Core\InboundStage;
use TaxmodStock\Core\Ledger;
use TaxmodStock\Core\NotStocked;
use TaxmodStock\Core\PlatformLink;
use TaxmodStock\Core\Plausibility;
use TaxmodStock\Core\PriceCheck;
use TaxmodStock\Core\PurchaseStatus;
use TaxmodStock\Core\ReceiptReversal;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\Storno;
use TaxmodStock\Core\Table;
use TaxmodStock\Core\TestQueue;
use TaxmodStock\Core\TestResult;

/**
 * Reads the incoming orders for the goods receipt cockpit and writes its buttons (D-1001).
 *
 * The order fields come from the modeller's import targets — the inbox writes there, so they are one fact with one owner
 * (D-952). The carrier stages come from the carrier modules' filters in their default mode, which hand back the last
 * answer and never call the carrier; only {@see refreshTracking()} asks. D-1132: DHL first, then GLS, the first answer wins.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/lager/cockpit-wareneingang.md WC2, WC3
 */
final class InboundService
{
    /** The DHL module's filter (wp_tax_api_dhl); its third argument `refresh` asks DHL now. */
    public const DHL_FILTER = 'taxmod_dhl_tracking';

    /** The GLS module's filter (wp_tax_api_gls), same arguments and answer as DHL's (D-1132). */
    public const GLS_FILTER = 'taxmod_gls_tracking';

    /** Carrier → its filter, in the order they are asked (D-1132). */
    public const CARRIERS = ['DHL' => self::DHL_FILTER, 'GLS' => self::GLS_FILTER];

    /** The roles of the order fields the cockpit reads, as the import targets name them. */
    private const ROLES = ['ordered_at', 'received_at', 'tracking', 'platform', 'merchant', 'order_number'];

    /** @var array<int, InboundOrder>|null read once per request */
    private ?array $orders = null;

    /** @var array<string, int>|null role → field of the order, {@see self::fields()} */
    private ?array $fields = null;

    /** @var array<int, list<int>>|null purchase → its lots, read once per request */
    private ?array $lotsOfPurchase = null;

    /** @var array{order: Table, purchase: Table, received: array<int, true>}|null the tables {@see self::ordersOf()} read last */
    private ?array $scope = null;

    /** @var array{0: list<int>, 1: array<int, InboundOrder>}|null the ids {@see self::ordersOf()} read last and their orders */
    private ?array $built = null;

    /** @var array<string, array<string, mixed>> tracking number → the first carrier's last answer plus `carrier`; `mixed`: its summary */
    private array $answers = [];

    public function __construct(private readonly StockService $stock = new StockService())
    {
    }

    public function stock(): StockService
    {
        return $this->stock;
    }

    /** @return array<int, InboundOrder> record id → order, every order the model has */
    public function orders(): array
    {
        if ($this->orders !== null) {
            return $this->orders;
        }

        return $this->orders = $this->build(
            $this->stock->table('order'),
            $this->stock->table('purchase'),
            $this->stock->receivedPurchases(),
            $this->bookedOn($this->stock->table('transaction'), $this->stock->table('line'))
        );
    }

    /**
     * Every order's stage and the tabs it stands in, for the bar's counts and to pick a tab's rows. Kept until a record of the
     * orders, purchases, lots, lines or Vorgänge changes (D-1738) or the day turns; the open orders are asked afresh each time,
     * since a carrier's answer (outside the model) moves them. Measured 10.12.: building every order took most of 9,3 s.
     *
     * @return array<int, array{0: InboundStage, 1: list<InboundStage>}> order → [stage, tabs]
     */
    public function stageMap(string $today): array
    {
        $s       = $this->stock->structure();
        $archive = $this->stock->inboundArchive($today);
        $cases   = InboundStage::cases();
        $build   = function () use ($s, $archive, $cases): array {
            $out = [];

            foreach ($this->orders() as $id => $order) {
                $out[(string) $id] = self::encode($order->stage($s, $archive), $order->stages($s, $archive), $cases);
            }

            return $out;
        };
        $tiles   = \Taxmod\WordPress\Admin\Tiles::class;
        $nodes   = array_map(static fn (string $node): int => $s->node($node), ['order', 'purchase', 'lot', 'line', 'transaction']);
        $source  = 'inbound-stages|' . TAXMOD_STOCK_VERSION . '|' . $archive->since . '|' . $archive->days . '|' . $today;
        $coded   = class_exists($tiles) && method_exists($tiles, 'cachedCountsOf') ? $tiles::cachedCountsOf($nodes, $source, $build) : $build();
        $out     = [];

        foreach ($coded as $id => $code) {
            $out[(int) $id] = self::decode((int) $code, $cases);
        }

        $open = array_keys(array_filter($out, static fn (array $at): bool => in_array($at[0], [InboundStage::Ordered, InboundStage::Shipped, InboundStage::Arrived], true)));

        foreach ($this->ordersOf($open) as $id => $order) {
            $out[$id] = [$order->stage($s, $archive), $order->stages($s, $archive)];
        }

        return $out;
    }

    /**
     * How many lots wait for their test ({@see self::lotsToTest()} reads the whole book), kept until a lot, line, Vorgang or
     * test rule changes or the model does (D-1738). F5 (1.0): a rule asks for the material's own fields too, so the material
     * branch (the nodes of the material chooser) is watched as well — a material edited counts again at once.
     */
    public function toTestCount(): int
    {
        $s     = $this->stock->structure();
        $tiles = \Taxmod\WordPress\Admin\Tiles::class;
        $count = fn (): array => ['n' => count($this->lotsToTest())];
        $nodes = array_map(static fn (string $node): int => $s->node($node), array_values(array_filter(['lot', 'line', 'transaction', 'test_rule', 'test_rule_filter'], static fn (string $node): bool => $s->hasNode($node))));
        $nodes = [...$nodes, ...array_keys($this->stock->pickerTree())];

        return (int) ((class_exists($tiles) && method_exists($tiles, 'cachedCountsOf') ? $tiles::cachedCountsOf($nodes, 'inbound-to-test|' . TAXMOD_STOCK_VERSION, $count) : $count())['n'] ?? 0);
    }

    /**
     * @param list<InboundStage> $tabs
     * @param list<InboundStage> $cases
     */
    private static function encode(InboundStage $stage, array $tabs, array $cases): int
    {
        $code = (int) array_search($stage, $cases, true);

        foreach ($tabs as $tab) {
            $code |= 1 << (4 + (int) array_search($tab, $cases, true));
        }

        return $code;
    }

    /**
     * @param list<InboundStage> $cases
     * @return array{0: InboundStage, 1: list<InboundStage>}
     */
    private static function decode(int $code, array $cases): array
    {
        $tabs = array_values(array_filter($cases, static fn (InboundStage $c, int $i): bool => ($code & (1 << (4 + $i))) !== 0, ARRAY_FILTER_USE_BOTH));

        return [$cases[$code & 15] ?? InboundStage::None, $tabs];
    }

    /**
     * These orders only, read along their references ({@see StockService::inboundTablesOf()}): a list shows a handful of
     * orders, and reading every order with every purchase, lot and line cost 9,3 s (measured 10.12. on «Bestellt»). Whole
     * where the modeller cannot read along the references or the orders were read whole already.
     *
     * @param list<int> $ids
     * @return array<int, InboundOrder> record id → order; an id that is no order is left out
     */
    public function ordersOf(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        if ($ids === []) {
            return [];
        }

        if ($this->built !== null && array_diff($ids, $this->built[0]) === []) {
            return array_intersect_key($this->built[1], array_flip($ids));
        }

        $tables = $this->orders === null ? $this->stock->inboundTablesOf($ids) : null;

        if ($tables === null) {
            return array_intersect_key($this->orders(), array_flip($ids));
        }

        $received    = Ledger::receivedPurchases($this->stock->structure(), $tables['lot'], $tables['line']);
        $this->scope = ['order' => $tables['order'], 'purchase' => $tables['purchase'], 'received' => $received];

        $built       = $this->build($tables['order'], $tables['purchase'], $received, $this->bookedOn($tables['transaction'], $tables['line']));
        $this->built = [$ids, $built];

        return $built;
    }

    /**
     * The orders of this table, each with its purchases' statuses.
     *
     * @param array<int, true>   $booked   purchase → in stock
     * @param array<int, string> $bookedOn order → its latest receipt day
     * @return array<int, InboundOrder>
     */
    private function build(Table $table, Table $purchaseTable, array $booked, array $bookedOn): array
    {
        $s      = $this->stock->structure();
        $fields = $this->fields();
        $out    = [];
        $closed = NotStocked::purchases($s, $purchaseTable);
        $arrivedOn = $this->arrivedOn($purchaseTable);

        foreach ($table->ids() as $id) {
            $tracking = array_values(array_filter(array_map('trim', $table->all($id, $fields['tracking'])), static fn (string $n): bool => $n !== ''));
            $stages   = [];

            foreach ($tracking as $number) {
                $answer = $this->trackingAnswer($number);

                if ($answer !== null) {
                    $stages[$number] = (string) ($answer['stage'] ?? '');
                }
            }

            $status   = $table->first($id, $s->field('order_status'));
            $lines    = array_map('intval', $table->all($id, $s->field('order_lines')));
            $own      = array_fill_keys(array_values(array_filter($lines, static fn (int $p): bool => isset($arrivedOn[$p]))), true);
            $make     = static fn (array $purchases): InboundOrder => new InboundOrder(
                $id,
                $status === null || $status === '' ? null : (int) $status,
                $table->first($id, $fields['ordered_at']),
                $table->first($id, $fields['received_at']),
                $tracking,
                $stages,
                NotStocked::wholeOrder($s, $table, $id, $booked, $closed),
                NotStocked::allIn($s, $table, $id, $booked, $closed),
                $purchases,
                $own,
                $bookedOn[$id] ?? null
            );
            // D-1411: each purchase's own status, from the one rule in the core.
            $out[$id] = $make(PurchaseStatus::of($s, $make([]), $lines, $arrivedOn, $booked, $closed));
        }

        return $out;
    }

    /**
     * D-1639 (his word 2026-12-02 «das einbuchungsdatum sollte zählen»): order → the day of its latest goods receipt Vorgang
     * that a Storno did not take back, from one read of the Vorgänge and their lines (CD-7).
     *
     * @return array<int, string>
     */
    private function bookedOn(Table $deals, Table $lines): array
    {
        $s = $this->stock->structureWithKinds();

        if (! $s->hasField('transaction_order') || ! $s->hasField('transaction_date') || ! $s->hasValue('kind_receipt')) {
            return [];
        }

        $paired = (new Storno($s))->pairedLines($lines);
        $out    = [];
        // A receipt whose every line a Storno paired off was taken back: it books nothing, so it dates nothing.
        $active = static function (int $deal) use ($deals, $paired, $s): bool {
            $mine = array_map('intval', $deals->all($deal, $s->field('transaction_lines')));

            return $mine === [] || array_diff_key(array_flip($mine), $paired) !== [];
        };

        foreach ($deals->ids() as $deal) {
            $order = (int) $deals->first($deal, $s->field('transaction_order'));
            $day   = substr(trim((string) ($deals->first($deal, $s->field('transaction_date')) ?? '')), 0, 10);

            if ($order > 0 && $day !== '' && (int) $deals->first($deal, $s->field('transaction_kind')) === $s->value('kind_receipt') && $day > ($out[$order] ?? '') && $active($deal)) {
                $out[$order] = $day;
            }
        }

        return $out;
    }

    /** @return array<int, string> purchase → its own «Angekommen am» (D-1411); empty without the field */
    private function arrivedOn(Table $purchases): array
    {
        $s = $this->stock->structure();

        if (! $s->hasField('purchase_arrived_on')) {
            return [];
        }

        $out = [];

        foreach ($purchases->ids() as $id) {
            $on = trim((string) ($purchases->first($id, $s->field('purchase_arrived_on')) ?? ''));

            if ($on !== '') {
                $out[$id] = $on;
            }
        }

        return $out;
    }

    /**
     * The orders' labels, from the tables {@see self::ordersOf()} read where it read these orders.
     *
     * @param list<int> $ids
     * @return array<int, string> record id → its label
     */
    public function labelsOf(array $ids): array
    {
        $field = $this->stock->structure()->field('label');
        $out   = [];

        foreach ($ids as $id) {
            $out[$id] = (string) ($this->orderTable($id)->first($id, $field) ?? '#' . $id);
        }

        return $out;
    }

    /** The order table {@see self::ordersOf()} read where it holds this order, else the whole one. */
    private function orderTable(int $order): Table
    {
        return $this->scopeHas($order) ? $this->scope['order'] : $this->stock->table('order');
    }

    private function scopeHas(int $order): bool
    {
        return $this->scope !== null && $this->scope['order']->has($order);
    }

    /** The order's own text fields the list shows: platform, seller, number. */
    public function about(int $order): string
    {
        $table  = $this->orderTable($order);
        $fields = $this->fields();

        $stock  = $this->stock;

        return implode(' · ', array_filter(array_map(
            // D-1487: the platform may point at a firm — its word, not its id.
            static fn (string $role): string => $role === 'platform' ? $stock->platformWord((string) $table->first($order, $fields[$role])) : trim((string) $table->first($order, $fields[$role])),
            ['platform', 'merchant', 'order_number']
        )));
    }

    /** The order's number as its platform gave it, '' without one. */
    public function orderNumber(int $order): string
    {
        return trim((string) ($this->orderTable($order)->first($order, $this->fields()['order_number']) ?? ''));
    }

    /** D-1249: the link to the order at its platform, built from the firm's template and the order number; null without either. */
    public function orderLink(int $order): ?string
    {
        $table  = $this->orderTable($order);
        $fields = $this->fields();

        return PlatformLink::filled($this->templates($order)['order'], (string) ($table->first($order, $fields['order_number']) ?? ''));
    }

    /**
     * D-1448: where an order was placed and under which number, with the link to it at the platform (null without template) —
     * read from the order table already in memory, no query per order.
     *
     * @return array{platform: string, number: string, link: ?string}
     */
    public function orderFacts(int $order): array
    {
        $table = $this->orderTable($order);

        return [
            'platform' => $this->stock->platformWord((string) ($table->first($order, $this->fields()['platform']) ?? '')),
            'number'   => trim((string) ($table->first($order, $this->fields()['order_number']) ?? '')),
            'link'     => $this->orderLink($order),
        ];
    }

    /** D-1249: the link to a purchase's product at the order's platform, from its article number; null without template or number. */
    public function productLink(int $order, string $articleNumber): ?string
    {
        return PlatformLink::filled($this->templates($order)['product'], $articleNumber);
    }

    /** @return array{order: string, product: string} the templates of the firm named in the order's «Plattform» */
    private function templates(int $order): array
    {
        return $this->stock->linkTemplates($this->stock->platformWord((string) ($this->orderTable($order)->first($order, $this->fields()['platform']) ?? '')));
    }

    /**
     * Abhakliste 74 (2.0): «Material vorschlagen» for many — the order items of the ticked orders that have no material yet,
     * each with {@see StockService::suggestMaterial()}. Nothing is written; at most `$limit` items (the AI asks once per item).
     *
     * @param list<int> $orders
     * @return list<array{order: int, purchase: int, text: string, candidates: list<array{record: int, title: string, reason: string}>, ai: array<string, mixed>|null, ai_note: string}>
     */
    public function suggestionsFor(array $orders, int $limit = 20): array
    {
        $s         = $this->stock->structure();
        $purchases = $this->stock->table('purchase');
        $out       = [];

        foreach ($orders as $order) {
            foreach (array_map('intval', $this->orderTable($order)->all($order, $s->field('order_lines'))) as $purchase) {
                if ((int) ($purchases->first($purchase, $s->field('purchase_model')) ?? 0) > 0) {
                    continue;
                }

                if (count($out) >= $limit) {
                    return $out;
                }

                $out[] = ['order' => $order] + $this->stock->suggestMaterial($purchase);
            }
        }

        return $out;
    }

    /**
     * Per order: its purchases, how many are not yet determined (R1) and how many are in stock.
     *
     * @return array{total: int, undetermined: int, booked: int}
     */
    public function purchaseCounts(int $order): array
    {
        $s         = $this->stock->structure();
        $purchases = $this->scopeHas($order) ? $this->scope['purchase'] : $this->stock->table('purchase');
        $ids       = array_map('intval', $this->orderTable($order)->all($order, $s->field('order_lines')));
        $received  = $this->scopeHas($order) ? $this->scope['received'] : $this->stock->receivedAmong($ids);

        return [
            'total'        => count($ids),
            'undetermined' => count(array_filter($ids, static fn (int $id): bool => $purchases->first($id, $s->field('purchase_undetermined')) === '1')),
            'booked'       => count(array_filter($ids, static fn (int $id): bool => isset($received[$id]))),
        ];
    }

    /**
     * The last answer for a number from the first carrier module that has one, DHL before GLS (D-1132).
     *
     * @return array<string, mixed>|null its summary with `carrier` (DHL, GLS) added; `mixed`: the module's summary array
     */
    public function trackingAnswer(string $number): ?array
    {
        if (! array_key_exists($number, $this->answers)) {
            $this->answers[$number] = [];

            foreach ($this->carriers() as $carrier => $filter) {
                $answer = apply_filters($filter, null, $number);

                if (is_array($answer)) {
                    $this->answers[$number] = ['carrier' => $carrier] + $answer;
                    break;
                }
            }
        }

        return $this->answers[$number] === [] ? null : $this->answers[$number];
    }

    public function hasTracking(): bool
    {
        return $this->carriers() !== [];
    }

    /** @return array<string, string> carrier → filter, only the modules that are active */
    private function carriers(): array
    {
        return array_filter(self::CARRIERS, static fn (string $filter): bool => has_filter($filter) !== false);
    }

    /**
     * «Angekommen» for the chosen orders, in one write.
     *
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    public function markArrived(array $ids, string $today): array
    {
        $changes = $this->changes()->arrived($this->pick($ids), $today);

        return $changes === [] ? ['applied' => []] : $this->stock->write($changes);
    }

    /**
     * D-1411: «Angekommen …» for the ticked purchases of one order.
     *
     * @param list<int> $purchases
     * @return array<string, mixed>
     */
    public function markPurchasesArrived(int $id, array $purchases, string $today): array
    {
        $changes = $this->changes()->purchasesArrived($this->pick([$id])[0], $purchases, $today);
        $this->orders = null;

        return $changes === [] ? ['applied' => []] : $this->stock->write($changes);
    }

    /**
     * D-1927: the import reported some purchases of an order delivered — the same as «Angekommen …» for them (D-1411),
     * then the status moves on: «zugestellt» once every open purchase is here, else «versendet».
     *
     * @param list<int> $purchases
     */
    public function reportedArrived(int $id, array $purchases, string $day): void
    {
        $order = $this->ordersOf([$id])[$id] ?? null;

        if ($order === null) {
            return;
        }

        $purchases = array_values(array_intersect($purchases, array_keys($order->purchases)));

        if ($purchases === []) {
            return;
        }

        $changes = $this->changes()->purchasesArrived($order, $purchases, $day);
        $this->orders = null;

        if ($changes !== []) {
            $this->stock->write($changes);
        }

        $this->stock->orderEvent($id, \TaxmodStock\Core\OrderStatusEvent::afterPurchases($order, $purchases));
    }

    /**
     * D-1411: «Nicht angekommen …» for the ticked purchases of one order.
     *
     * @param list<int> $purchases
     * @return array<string, mixed>
     */
    public function markPurchasesNotArrived(int $id, array $purchases): array
    {
        $order   = $this->pick([$id])[0];
        $changes = $this->changes()->purchasesNotArrived($order, $purchases, $this->arrivedOn($this->stock->table('purchase')), $this->isHistory($order), current_time('Y-m-d'));
        $changes = [...$changes, ...$this->deliveredBack($order, $purchases)];
        $this->orders = null;

        return $changes === [] ? ['applied' => []] : $this->stock->write($changes);
    }

    /** @return array<string, mixed> */
    public function markNotArrived(int $id): array
    {
        $order   = $this->pick([$id])[0];
        $changes = $this->changes()->notArrived($order, $this->purchaseCounts($id)['booked'], $this->arrivedOn($this->stock->table('purchase')), $this->isHistory($order));
        $changes = [...$changes, ...$this->deliveredBack($order, null)];

        return $changes === [] ? ['applied' => []] : $this->stock->write($changes);
    }

    /**
     * Nacht-Review 12.12. (Rückwege, D-1611): «Angekommen → zurück» for every ticked order, planned from one read and written
     * in one act (CD-7); an order that has not arrived adds nothing, a booked one refuses the whole act with its reason.
     *
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    public function markNotArrivedMany(array $ids): array
    {
        $arrivedOn = $this->arrivedOn($this->stock->table('purchase'));
        $changes   = [];

        foreach ($this->pick($ids) as $order) {
            $changes = [...$changes, ...$this->changes()->notArrived($order, $this->purchaseCounts($order->id)['booked'], $arrivedOn, $this->isHistory($order)), ...$this->deliveredBack($order, null)];
        }

        return $changes === [] ? ['applied' => []] : $this->stock->write($changes);
    }

    /**
     * «Eingebucht» → «Angekommen», the receipt goes back out of stock as a Storno (W1-01, D-1036 instead of D-1009).
     *
     * @return array<string, mixed>
     */
    public function unbook(int $id): array
    {
        $stock = $this->stock;
        $this->pick([$id]);

        $plan  = (new ReceiptReversal($stock->structureWithKinds()))->reverseFree($id, $stock->table('order'), $stock->table('lot'), $stock->table('line'), $stock->table('transaction'));

        if ($plan['skipped'] !== []) {
            $lot = (int) array_values($plan['skipped'])[0];

            throw ($plan['blocking'][$lot] ?? []) === [] ? StockError::lotAlreadyUsed($lot) : StockError::followUpBookings($lot, $plan['blocking'][$lot]);
        }

        // D-1646: a purchase counted in pieces at the receipt counts its packs again.
        return $stock->write([...$stock->receiptStornos([$id => $plan], ...$this->stamp()), ...$stock->receiptBack($plan['done'])]);
    }

    /**
     * Architecture 16.11. («alle rückgängig»): each booked purchase whose lots are untouched goes back; one whose lot was
     * moved on or used stays with its lot, and the others go on.
     *
     * @return array{done: list<int>, skipped: array<int, int>} purchases taken back; skipped purchase → its lot
     */
    /** @param list<int> $only the purchases to take back; empty means every one of the order */
    public function unbookFree(int $id, array $only = []): array
    {
        $stock = $this->stock;
        $this->pick([$id]);
        $plan  = (new ReceiptReversal($stock->structureWithKinds()))->reverseFree($id, $stock->table('order'), $stock->table('lot'), $stock->table('line'), $stock->table('transaction'), $only);
        $stock->write([...$stock->receiptStornos([$id => $plan], ...$this->stamp()), ...$stock->receiptBack($plan['done'])]);

        return ['done' => $plan['done'], 'skipped' => $plan['skipped']];
    }

    /**
     * D-1638, his words 2026-12-02 «zurück in wareneingang … der aber auch dann den damit gebuchten bestand rausbucht … vorher
     * geprüft werden, ob … schon irgendwas verbraucht wurde»: the given purchases go back under «Angekommen». A booked one is
     * taken out of stock first ({@see ReceiptReversal::reverseFree()}); one whose lot was used is refused and named, its
     * consumption has to be taken back on its own first. One write for all of it.
     *
     * @param list<int> $purchases empty means every purchase of the order
     * @return array{done: list<int>, skipped: array<int, int>} purchases now under «Angekommen»; skipped purchase → its used lot
     */
    public function fetchBack(int $id, array $purchases, string $today): array
    {
        return $this->fetchBackMany([$id => $purchases], $today);
    }

    /**
     * The bulk choice (CD-7): every order planned from the tables read once, then one write for all of them. An order with
     * nothing to fetch back is left out while others go on; alone it is refused.
     *
     * @param array<int, list<int>> $orders order → its purchases, empty for every one
     * @return array{done: list<int>, skipped: array<int, int>}
     */
    public function fetchBackMany(array $orders, string $today): array
    {
        $stock    = $this->stock;
        $reversal = new ReceiptReversal($stock->structureWithKinds());
        $tables   = [$stock->table('order'), $stock->table('lot'), $stock->table('line'), $stock->table('transaction')];
        $arrived  = $this->arrivedOn($this->stock->table('purchase'));
        $changes  = [];
        $plans    = [];
        $out      = ['done' => [], 'skipped' => []];
        $refusal  = null;

        foreach ($orders as $id => $purchases) {
            $order     = $this->pick([(int) $id])[0];
            $purchases = $purchases === [] ? array_keys($order->purchases) : array_values(array_intersect($purchases, array_keys($order->purchases)));
            $booked    = array_values(array_filter($purchases, static fn (int $p): bool => ($order->purchases[$p] ?? null) === PurchaseStatus::Booked));
            $open      = array_values(array_filter($purchases, static fn (int $p): bool => ($order->purchases[$p] ?? null)?->isOpen() === true));
            $plan      = ['rows' => [], 'status' => [], 'skipped' => [], 'done' => [], 'blocking' => []];

            try {
                if ($booked !== []) {
                    $plan = $reversal->reverseFree((int) $id, ...[...$tables, $booked]);
                }
            } catch (StockError $e) {
                $refusal = $e;
            }

            $done = [...$open, ...$plan['done']];

            if ($done === []) {
                $refusal ??= StockError::nothingToUnbook();
                continue;
            }

            // Back from a later stage the purchase was under «Angekommen» anyway; a history order needs the purchase's own date.
            $dates   = $this->isHistory($order) ? $this->changes()->purchasesFetched($order, $done, $arrived, $today) : [];
            if ($plan['status'] !== []) {
                $plans[(int) $id] = $plan;
            }

            $changes = [...$changes, ...$stock->receiptBack($plan['done']), ...$dates];
            $out     = ['done' => [...$out['done'], ...$done], 'skipped' => $out['skipped'] + $plan['skipped']];
        }

        if ($out['done'] === []) {
            throw $refusal ?? StockError::nothingToUnbook();
        }

        // The Stornos first: the packs and dates read nothing they write.
        $stock->write([...$stock->receiptStornos($plans, ...$this->stamp()), ...$changes]);
        $this->orders = null;
        $this->lotsOfPurchase = null;

        return $out;
    }

    /**
     * Stefan 19.12. (Amazon 302-1841943-4257117 of 2014, «landete direkt im Archiv statt im Eingang»): an order from before
     * the start day that is reported delivered now — taken from the import inbox — comes in under «Angekommen» like any
     * other: its open purchases get today as their own «Angekommen am», as «Zurück in Wareneingang» does (D-1638). An order
     * with a purchase dated or not open is left where it is; one the report does not move on (already delivered or received)
     * too — {@see StockService::orderEvent()} writes these changes only with the status.
     *
     * @return list<array<string, mixed>> the changes, for the caller to write with the status
     */
    public function arrivesNow(int $id, string $today): array
    {
        $s     = $this->stock->structure();
        $order = $this->ordersOf([$id])[$id] ?? null;

        if ($order === null || ! $this->isHistory($order) || $order->purchases === [] || $order->ownArrival !== [] || ! $s->hasField('purchase_arrived_on')) {
            return [];
        }

        foreach ($order->purchases as $status) {
            if (! $status->isOpen()) {
                return [];
            }
        }

        return $this->changes()->purchasesFetched($order, array_keys($order->purchases), [], $today);
    }

    /** Ordered before the receipt's start day: history (D-1008), which only a fetched-back purchase brings forward. */
    private function isHistory(InboundOrder $order): bool
    {
        return $this->stock->inboundArchive(current_time('Y-m-d'))->isHistory($order->orderedOn);
    }

    /** @return array<string, mixed> */
    public function addTracking(int $id, string $number): array
    {
        $changes = $this->changes()->tracking($this->pick([$id])[0], $number);

        return $changes === [] ? ['applied' => []] : $this->stock->write($changes);
    }

    /** @return array<string, mixed> */
    public function removeTracking(int $id, string $number): array
    {
        $changes = $this->changes()->untrack($this->pick([$id])[0], $number);

        return $changes === [] ? ['applied' => []] : $this->stock->write($changes);
    }

    /**
     * Nacht-Review 12.12. (Rückwege, D-1611): «Versendet → Bestellt» for a list row and for the ticked orders — every tracking
     * number of each taken off, in one act.
     *
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    public function removeAllTracking(array $ids): array
    {
        $changes = [];

        foreach ($this->pick($ids) as $order) {
            $changes = [...$changes, ...$this->changes()->untrackAll($order)];
        }

        return $changes === [] ? ['applied' => []] : $this->stock->write($changes);
    }

    /**
     * Asks the carriers now for every tracking number of the chosen orders: the one that answered before, else DHL, then
     * GLS until one answers (D-1132). Each module keeps its own pause between calls and its budget.
     *
     * @param list<int> $ids
     * @return int how many numbers got an answer
     */
    public function refreshTracking(array $ids): int
    {
        $answered = 0;

        foreach ($this->pick($ids) as $order) {
            foreach ($order->tracking as $number) {
                $known    = (string) ($this->trackingAnswer($number)['carrier'] ?? '');
                $carriers = $this->carriers();
                $carriers = isset($carriers[$known]) ? [$known => $carriers[$known]] : $carriers;

                foreach ($carriers as $filter) {
                    if (is_array(apply_filters($filter, null, $number, 'refresh'))) {
                        ++$answered;
                        break;
                    }
                }
            }
        }

        return $answered;
    }

    public function tests(): TestQueue
    {
        return new TestQueue($this->stock->structure());
    }

    /**
     * D-1002: the lots that wait for their test, newest receipt first.
     *
     * @return list<int>
     */
    public function lotsToTest(): array
    {
        $stock   = $this->stock;
        $ledger  = $stock->ledger();
        $s       = $stock->structure();
        $open    = [];

        // Load time 11.12. (WE Test 5,4 s live, 244 MB; profile: the test rules were decided for every lot): only a lot that is
        // there and has no condition yet can wait by its rule — a tested one never, an «ungetestet» one always (TestQueue).
        if ($this->tests()->isConfigured()) {
            $condition = $s->field('lot_condition');

            foreach ($stock->table('lot')->ids() as $lot) {
                if ((string) ($stock->table('lot')->first($lot, $condition) ?? '') === '' && $ledger->restOf($lot) > 0.0) {
                    $open[] = $lot;
                }
            }
        }

        // D-1541, D-1552: one decision per lot — its material, itself, its purchase, its process — read once for all (CD-7).
        $required = $open === [] ? [] : $stock->testRequiredForLots($open);
        $lots     = $this->tests()->waiting($ledger, $stock->table('lot'), $required);
        $date = $stock->structure()->field('lot_date');
        usort($lots, static fn (int $a, int $b): int => strcmp((string) $stock->table('lot')->first($b, $date), (string) $stock->table('lot')->first($a, $date)) ?: $b <=> $a);

        return $lots;
    }

    /**
     * D-1375: the purchases among these whose unit price lies more than the set share above the last earlier purchase of
     * the same material, compared in the reference currency. One read of the purchases, their orders and their amounts (CD-7).
     *
     * @param list<int> $checked
     * @return array<int, array{previous: int, previous_unit: float, unit: float, percent: float, previous_order: ?int}>
     */
    public function priceWarnings(array $checked, array $typed = []): array
    {
        $limit = (float) $this->stock->priceWarnPercent();

        return array_map(static fn (array $w): array => array_diff_key($w, ['pack' => 0, 'was' => 0]), array_filter($this->priceComparisons($checked, $typed), static fn (array $w): bool => abs($w['percent']) > $limit));
    }

    /**
     * Stefan 10.12. («wenn ich die Menge ändere … dass die Nachricht verschwindet oder auftaucht»): every checked purchase with an
     * earlier one to compare with, warned or not — what the row needs to say the warning anew while its quantity is typed.
     *
     * @param list<int>          $checked
     * @param array<int, string> $typed purchase → the quantity typed in its row
     * @return array<int, array{previous: int, previous_unit: float, unit: float, percent: float, previous_order: ?int, pack: int, was: float}>
     */
    public function priceComparisons(array $checked, array $typed = []): array
    {
        $stock     = $this->stock;
        $s         = $stock->structure();
        $purchases = $stock->table('purchase');
        $wanted    = [];

        foreach ($checked as $id) {
            $material = (int) ($purchases->first($id, $s->field('purchase_model')) ?? 0);

            if ($material > 0) {
                $wanted[$material] = true;
            }
        }

        if ($wanted === []) {
            return [];
        }

        $orderOf = $this->orderOfPurchase();
        $packs   = [];
        $facts   = $this->inPieces($this->purchaseFacts(array_keys($wanted), $orderOf), $checked, $orderOf, $typed, $packs);

        $out = [];

        foreach (PriceCheck::warnings($checked, $facts, -1.0) as $id => $w) {
            $out[$id] = $w + [
                'previous_order' => $orderOf[$w['previous']] ?? null,
                'pack'           => $packs[$id] ?? 1,
                'was'            => (float) ($purchases->first($id, $s->field('purchase_quantity')) ?? 0),
            ];
        }

        return $out;
    }

    /** D-1422: whether the modeller reads key values in their base unit ({@see Plugin::QUANTITIES_MODELLER}). */
    public static function readsQuantities(): bool
    {
        return version_compare((string) \Taxmod\WordPress\Plugin::VERSION, Plugin::QUANTITIES_MODELLER, '>=');
    }

    /** Stage 2.0 item B2: the filter that replaces the plausibility rules ({@see Plausibility::DEFAULT_RULES}) — rules as data. */
    public const PLAUSIBILITY_RULES_FILTER = 'taxmod_stock_plausibility_rules';

    /**
     * Stage 2.0 item B2 (provisional, hint only — never blocks a booking): what looks wrong in these order items, weighed by
     * {@see Plausibility} — a key value above the most its form carries, a text naming the value × 1000, pieces in the text
     * without a pack, an arrival before the order or in the future. One read of the materials' forms and key values (CD-7);
     * a refused or missing model read leaves those rules quiet, never the page empty.
     *
     * @param list<int> $checked
     * @return array<int, list<array<string, mixed>>> order item → its hints ({@see Plausibility::hints()})
     */
    public function plausibilityHints(array $checked): array
    {
        $checked = array_values(array_unique(array_filter(array_map('intval', $checked))));

        if ($checked === []) {
            return [];
        }

        $stock     = $this->stock;
        $s         = $stock->structure();
        $purchases = $stock->table('purchase');
        $orders    = $stock->table('order');
        $orderOf   = $this->orderOfPurchase();
        $materialOf = [];

        foreach ($checked as $id) {
            $material = (int) ($purchases->first($id, $s->field('purchase_model')) ?? 0);

            if ($material > 0) {
                $materialOf[$id] = $material;
            }
        }

        $materials = array_values(array_unique($materialOf));
        $forms     = [];
        $values    = [];

        try {
            $door   = \Taxmod\WordPress\ModelDoor::shared();
            $forms  = $materials !== [] && $s->hasField('thing_form') ? $door->firstValuesOf($materials, [$s->field('thing_form')]) : [];
            // D-1422: gated by the modeller's version — its read of key values in their base unit comes with stage 2.0 (B2).
            $values = $materials !== [] && self::readsQuantities() ? $door->quantitiesOf($materials) : [];
        } catch (\Taxmod\Core\Exception\ModelDoorRefused) {
            $forms  = [];
            $values = [];
        }

        $facts = [];

        foreach ($checked as $id) {
            $material = $materialOf[$id] ?? 0;
            $order    = $orderOf[$id] ?? 0;
            $pack     = $stock->receiptPack($id, $order, $material > 0 ? $material : null);
            $facts[$id] = [
                // 01.01.2027: name and description, as the goods receipt reads the pack ({@see StockService::sourcePack()}).
                'text'     => $stock->purchaseText($id),
                'form'     => $material > 0 && $s->hasField('thing_form') ? (string) ($forms[$material][$s->field('thing_form')] ?? '') : '',
                'values'   => $material > 0 ? ($values[$material] ?? []) : [],
                'quantity' => (float) ($purchases->first($id, $s->field('purchase_quantity')) ?? 0),
                'pack'     => $pack->converts() ? $pack->factor : 1,
                'ordered'  => $order > 0 && $s->hasField('order_date') ? (string) ($orders->first($order, $s->field('order_date')) ?? '') : null,
                'arrived'  => $s->hasField('purchase_arrived_on') ? (string) ($purchases->first($id, $s->field('purchase_arrived_on')) ?? '') : null,
            ];
        }

        $rules = apply_filters(self::PLAUSIBILITY_RULES_FILTER, Plausibility::DEFAULT_RULES);

        return Plausibility::hints($facts, is_array($rules) ? array_values(array_filter($rules, 'is_array')) : Plausibility::DEFAULT_RULES, current_time('Y-m-d'));
    }

    /**
     * Stefan 10.12. «bei der preisschranke stimmt was nicht» (10 € for «x 10 Stück» against 0,29 € a piece): a purchase not yet
     * received is compared per piece as the receipt will count it — by the quantity typed in its row, else by its pack (D-1646).
     *
     * @param array<int, array{material: int, date: string, unit: float|null}> $facts
     * @param list<int>                                                       $checked
     * @param array<int, int>                                                 $orderOf purchase → order
     * @param array<int, string>                                              $typed   purchase → the quantity typed in its row
     * @param array<int, int>                                                 $packs   filled: purchase → the pack it was divided by
     * @return array<int, array{material: int, date: string, unit: float|null}>
     */
    private function inPieces(array $facts, array $checked, array $orderOf, array $typed, array &$packs = []): array
    {
        $stock     = $this->stock;
        $s         = $stock->structure();
        $purchases = $stock->table('purchase');
        $received  = $stock->receivedAmong(array_map('intval', $checked));
        $corrected = $stock->correctedQuantities($typed);

        foreach ($checked as $id) {
            if (! isset($facts[$id]) || $facts[$id]['unit'] === null || isset($received[$id])) {
                continue;
            }

            $was = (float) ($purchases->first($id, $s->field('purchase_quantity')) ?? 0);

            if (isset($corrected[$id])) {
                $now = (float) \Taxmod\Core\Renderer\DecimalText::typed(trim($typed[$id]));
                // E42, D-1750 (e2e 12.12.): fewer than bought is a partial delivery — the rest stays open, the price per piece stays.
                $partial            = $now < $was && $purchases->first($id, $s->field('purchase_undetermined')) !== '1';
                $facts[$id]['unit'] = $was > 0 && $now > 0 && ! $partial ? $facts[$id]['unit'] * $was / $now : $facts[$id]['unit'];
                continue;
            }

            $pack = $stock->receiptPack($id, $orderOf[$id] ?? 0, $facts[$id]['material']);
            if ($pack->converts()) {
                $facts[$id]['unit'] /= $pack->factor;
                $packs[$id]          = $pack->factor;
            }
        }

        return $facts;
    }

    /**
     * D-1375, D-1425: every purchase of these materials with its order date and its price per piece in the reference
     * currency (null where it has none or cannot be converted) — one read of the purchases, orders and amounts (CD-7).
     *
     * @param list<int>       $materials
     * @param array<int, int> $orderOf purchase → order, {@see orderOfPurchase()}
     * @return array<int, array{material: int, date: string, unit: float|null}>
     */
    public function purchaseFacts(array $materials, array $orderOf): array
    {
        return $this->factsOf($materials, $this->stock->table('purchase'), $this->stock->table('order'), $orderOf);
    }

    /**
     * @param list<int>       $materials
     * @param array<int, int> $orderOf purchase → order
     * @return array<int, array{material: int, date: string, unit: float|null}>
     */
    private function factsOf(array $materials, Table $purchases, Table $orders, array $orderOf): array
    {
        $s         = $this->stock->structure();
        $wanted    = array_flip($materials);
        $about     = array_values(array_filter($purchases->ids(), static fn (int $id): bool => isset($wanted[(int) ($purchases->first($id, $s->field('purchase_model')) ?? 0)])));
        $parts     = array_combine($about, array_map(static fn (int $id): int => (int) ($purchases->first($id, $s->field('purchase_unit_price')) ?? 0), $about)) ?: [];
        $euro      = $this->inEuro(array_values($parts));
        $facts     = [];

        foreach ($about as $id) {
            $order = $orderOf[$id] ?? null;
            $date  = $order === null || ! $s->hasField('order_date') ? '' : substr(trim((string) $orders->first($order, $s->field('order_date'))), 0, 10);

            $facts[$id] = ['material' => (int) $purchases->first($id, $s->field('purchase_model')), 'date' => $date, 'unit' => $euro[$parts[$id]] ?? null];
        }

        return $facts;
    }

    /**
     * D-1644 S3: {@see purchaseFacts()} for these materials, reading only their purchases and the orders holding them — along
     * the references, not the whole Käufe and Bestellungen (profiled 02.12. on an order page: 35 073 + 23 925 value rows to
     * price a handful of lots). The whole books where the modeller cannot follow references or they were read whole already.
     *
     * @param list<int> $materials
     * @return array<int, array{material: int, date: string, unit: float|null}>
     */
    public function purchaseFactsOf(array $materials): array
    {
        $stock = $this->stock;
        $s     = $stock->structure();
        $about = $stock->referringTo($materials, 'purchase_model', 'purchase');
        $held  = $about === null || $about === [] ? null : $stock->referringTo($about, 'order_lines', 'order');

        if ($about === []) {
            return [];
        }

        if ($about === null || $held === null) {
            return $this->purchaseFacts($materials, $this->orderOfPurchase());
        }

        $purchases = $stock->recordsOf('purchase', $about);
        $orders    = $stock->recordsOf('order', $held);
        $orderOf   = [];

        foreach ($orders->ids() as $order) {
            foreach ($orders->all($order, $s->field('order_lines')) as $purchase) {
                $orderOf[(int) $purchase] = $order;
            }
        }

        return $this->factsOf($materials, $purchases, $orders, $orderOf);
    }

    /**
     * Money parts → their amount in the reference currency; a foreign amount through the frozen rate the modeller keeps at
     * it (D-966: 1 euro = rate units). A part without amount, or foreign without rate, is left out.
     *
     * @param list<int> $parts
     * @return array<int, float>
     */
    public function inEuro(array $parts): array
    {
        $s         = $this->stock->structure();
        $parts     = array_values(array_unique(array_filter($parts)));
        $money     = $this->stock->recordsOf('money', $parts);
        $rateField = (int) get_option('taxmod_unit_value_rate_field', 0);
        $reference = $s->hasValue('currency_default') ? (string) $s->value('currency_default') : '';
        $out       = [];

        foreach ($parts as $part) {
            $amount = $money->first($part, $s->field('money_amount'));
            $unit   = (string) ($money->first($part, $s->field('money_unit')) ?? '');
            $rate   = $rateField > 0 ? $money->first($part, $rateField) : null;
            $value  = match (true) {
                $amount === null || ! is_numeric($amount) => null,
                $unit === '' || $unit === $reference      => (float) $amount,
                is_numeric($rate) && (float) $rate > 0.0  => (float) $amount / (float) $rate,
                default                                   => null,
            };

            if ($value !== null) {
                $out[$part] = $value;
            }
        }

        return $out;
    }

    /**
     * D-1425: what a build of `$lines` would take from `$place`, per material and lot with its price per piece, planned as
     * {@see StockService::bookBuild()} books it — and what this order scrapped so far, shown but not priced (INF-132).
     *
     * @param array<int, float> $lines thing → pieces
     * @return array{parts: array<int, list<array{lot: int, quantity: float, unit_price: float|null, source: string}>>, scrap: array<int, float>}
     */
    public function buildPrices(int $reference, int $place, array $lines): array
    {
        $taking = array_filter($lines, static fn (float $q): bool => $q > 0.0);

        return [
            'parts' => $this->pricesOf($taking === [] ? [] : $this->stock->buildPlan($reference, $place, $taking)),
            'scrap' => $this->stock->scrappedFor($reference),
        ];
    }

    /**
     * D-1609, Stefan 01.12. «Preis neu berechnen»: the price of a completion again, each part at today's value per piece of
     * the lots its build took ({@see pricesOf()}, the rule the completion was priced by); quantities, set-up and work stay
     * as frozen. Nothing is booked. D-1624: `$test` sets the test time per board when the boards pass, or clears it when they
     * go back into test; null keeps it.
     *
     * @return array<string, mixed> the new breakdown, with `order`, `deal` and the model's `act`
     */
    public function recalculateCost(int $lot, ?TestTime $test = null, ?float $setupHours = null, ?float $workMinutes = null): array
    {
        $completion = $this->stock->completionOf($lot);
        $frozen     = $completion['breakdown'];
        $parts      = CostRecalculation::parts($frozen['parts'], $this->pricesOf($completion['taken']));
        // D-1652: the parts refilled since the completion join the price, priced like the build's (D-1425).
        $added      = $this->refillParts($completion);
        $parts      = [...$parts, ...$added];
        // Stefan 30.12.2026: the production may give the staging and the work time anew (time entries changed after the completion).
        $minutes    = $workMinutes ?? $frozen['work']['minutes'];
        $setup      = $setupHours ?? (float) $frozen['setup']['hours'];
        $was        = $frozen['test']['minutes'] ?? null;
        $tested     = $test === null ? ($was === null ? null : (float) $was * 60.0) : $test->seconds;
        $breakdown  = (new Calculation((float) $frozen['setup']['wage'], $setup * 3600.0, (float) $frozen['setup']['divisor'], $minutes === null ? null : (float) $minutes * 60.0, $parts, $frozen['scrap'], $tested,
            $frozen['consumables']['joints'] ?? null, (float) ($frozen['consumables']['amount'] ?? 0) > 0 ? (float) $frozen['consumables']['amount'] : null))->breakdown();
        // A second press with nothing new to price writes nothing (Prüftor 01.12., D-1609).
        $same       = $added === [] && $parts === $frozen['parts'] && abs($breakdown['total'] - (float) $frozen['total']) < 1e-9 && $breakdown['test']['minutes'] === $was;
        $times      = abs($setup - (float) $frozen['setup']['hours']) > 1e-6 || ($minutes !== null && ($frozen['work']['minutes'] === null || abs((float) $minutes - (float) $frozen['work']['minutes']) > 1e-6));
        $same       = $same && ! $times;
        $answer     = $same ? [] : $this->stock->rewriteCalculation($completion['records'], $parts, $breakdown['total'], $test, $added,
            $times ? $setup * 3600.0 : null, $times && $minutes !== null ? (float) $minutes * 60.0 : null, $frozen['work']['minutes'] !== null);

        return $breakdown + ['order' => $frozen['order'], 'deal' => $frozen['deal'], 'act' => (int) ($answer['act'] ?? 0)];
    }

    /**
     * D-1645 (extends D-1609 by the marker of D-1627): which of these lots' completions are «veraltet» — complete, but a part
     * would take another price today ({@see CostRecalculation::outdated()}). One read of the Vorgänge and one pricing of all
     * the lots the builds took (CD-7); a lot whose build is not found unambiguously is not marked.
     *
     * @param list<int> $lots
     * @return array<int, bool> lot → outdated
     */
    public function outdatedOf(array $lots): array
    {
        $completions = array_filter($this->stock->completionsOf($lots), static fn (array $c): bool => ($c['breakdown']['complete'] ?? false) === true);

        if ($completions === []) {
            return [];
        }

        $pricing = $this->lotPricing(array_merge(...array_map(static fn (array $c): array => array_column($c['taken'], 'lot'), array_values($completions))));
        $byDeal  = [];
        $out     = [];

        foreach ($completions as $lot => $completion) {
            $frozen = $completion['breakdown'];
            $deal   = (int) $frozen['deal'];
            // D-1652: a refill booked since the completion and not yet in its price makes it «veraltet» too.
            $byDeal[$deal] ??= CostRecalculation::outdated($frozen['parts'], CostRecalculation::parts($frozen['parts'], BuildPrices::of($completion['taken'], ...$pricing)))
                || $this->refillMissing($completion) !== [];
            $out[$lot] = $byDeal[$deal];
        }

        return $out;
    }

    /**
     * D-1624, Stefan 23.12. «der Fehler wurde beim Fertigstellen trotzdem angezeigt … scheint das nicht neu zu laden»: the
     * frozen parts of these lots' completions priced with today's value of the lots their builds took — what «Preis neu
     * berechnen» and «Bestanden» would write ({@see recalculateCost()}), only read. One read of the Vorgänge and one pricing
     * of all lots taken (CD-7); a lot whose build is not found unambiguously is left out.
     *
     * @param list<int> $lots
     * @return array<int, list<array{thing: int, lot: int, quantity: float, unit_price: float|null, source: string}>> lot → parts
     */
    public function partsTodayOf(array $lots): array
    {
        $completions = $this->stock->completionsOf($lots);
        $taken       = array_merge([], ...array_map(static fn (array $c): array => array_column($c['taken'], 'lot'), array_values($completions)));

        if ($taken === []) {
            return [];
        }

        $pricing = $this->lotPricing($taken);
        $out     = [];

        foreach ($completions as $lot => $completion) {
            $out[$lot] = CostRecalculation::parts($completion['breakdown']['parts'], BuildPrices::of($completion['taken'], ...$pricing));
        }

        return $out;
    }

    /**
     * D-1652: per material, the pieces per board refilled since the completion and not yet in its price.
     *
     * @param array<string, mixed> $completion {@see StockService::completionsOf()}
     * @return array<int, float>
     */
    private function refillMissing(array $completion): array
    {
        $refills = (array) ($completion['refills']['per_board'] ?? []);

        if ($refills === []) {
            return [];
        }

        $thingOf = $this->stock->thingsOfLots(array_column((array) $completion['taken'], 'lot'));
        $made    = max(1, count((array) ($completion['records']['lots'] ?? [])));
        $build   = [];

        foreach ((array) $completion['taken'] as $row) {
            $thing         = $thingOf[(int) $row['lot']] ?? 0;
            $build[$thing] = ($build[$thing] ?? 0.0) - (float) $row['quantity'] / $made;
        }

        return CostRecalculation::refillMissing((array) $completion['breakdown']['parts'], $build, $refills);
    }

    /**
     * D-1652: the refilled parts missing from the price, as new parts priced from the lots the refills took.
     *
     * @param array<string, mixed> $completion
     * @return list<array{thing: int, lot: int, quantity: float, unit_price: float|null, source: string}>
     */
    private function refillParts(array $completion): array
    {
        $missing = $this->refillMissing($completion);

        if ($missing === []) {
            return [];
        }

        $thingOf  = $this->stock->thingsOfLots(array_column((array) $completion['refills']['taken'], 'lot'));
        $firstLot = [];

        foreach ((array) $completion['refills']['taken'] as $row) {
            $firstLot[$thingOf[(int) $row['lot']] ?? 0] ??= (int) $row['lot'];
        }

        $parts = [];

        foreach ($missing as $thing => $quantity) {
            $parts[] = ['thing' => (int) $thing, 'lot' => $firstLot[$thing] ?? 0, 'quantity' => $quantity, 'unit_price' => null, 'source' => BuildPrices::NONE];
        }

        return CostRecalculation::parts($parts, $this->pricesOf((array) $completion['refills']['taken']));
    }

    /**
     * D-1425: the lots a build takes, each with its price per piece — its own value, else the price of the purchase it came
     * from, else the material's last purchase ({@see BuildPrices}).
     *
     * @param list<array{lot: int, place: int, quantity: float}> $rows signed: negative is taken
     * @return array<int, list<array{lot: int, quantity: float, unit_price: float|null, source: string}>> material → the lots taken
     */
    private function pricesOf(array $rows): array
    {
        return BuildPrices::of($rows, ...$this->lotPricing(array_column($rows, 'lot')));
    }

    /**
     * D-1728, Stefan 07.12. «nimm den EK»: the purchase price per piece in euro of these lots — the lot's own value, else the price
     * of the purchase it came from — by the same rule a build is priced by ({@see lotPricing()}). Lots without a price are left out.
     *
     * @param list<int> $lots
     * @return array<int, float> lot → euro per piece
     */
    public function lotPrices(array $lots): array
    {
        $lots = array_values(array_filter(array_map('intval', $lots), static fn (int $lot): bool => $lot > 0));

        return $lots === [] ? [] : $this->lotPricing($lots)[1];
    }

    /**
     * What {@see BuildPrices::of()} prices lots by: lot → material, lot → price per piece (its own value, else the price of
     * the purchase it came from), material → price per piece of its last purchase.
     *
     * @param list<int> $lots
     * @return array{0: array<int, int>, 1: array<int, float>, 2: array<int, float>}
     */
    private function lotPricing(array $lots): array
    {
        $stock   = $this->stock;
        $s       = $stock->structure();
        $lots    = array_values(array_unique($lots));
        // D-1644 S3: only these lots and the purchases they came from, not the whole books.
        $table   = $stock->recordsOf('lot', $lots);
        $thingOf = $stock->thingsOfLots($lots);

        // The consumed lot's own value per piece; else the price of the purchase it came from.
        $valueOf    = $s->hasField('lot_value') ? array_filter(array_combine($lots, array_map(static fn (int $lot): int => (int) $table->first($lot, $s->field('lot_value')), $lots)) ?: []) : [];
        $purchaseOf = array_filter(array_combine($lots, array_map(static fn (int $lot): int => (int) $table->first($lot, $s->field('lot_purchase')), $lots)) ?: []);
        // Stefan 01.12. «trotz preis errechnet er es bei prod nicht»: the lot's own purchase is read directly, landed price first as at
        // receipt — not through the purchases of the lot's material, which miss a purchase whose «Modell» names another record.
        $paidOf     = [];
        $purchases  = $stock->recordsOf('purchase', array_values(array_unique($purchaseOf)));

        foreach (array_unique($purchaseOf) as $purchase) {
            $part = $purchases->first($purchase, $s->field('purchase_landed_price')) ?? $purchases->first($purchase, $s->field('purchase_unit_price'));

            if ($part !== null) {
                $paidOf[$purchase] = (int) $part;
            }
        }

        $euro       = $this->inEuro([...array_values($valueOf), ...array_values($paidOf)]);
        $facts      = $thingOf === [] ? [] : $this->purchaseFactsOf(array_values(array_unique($thingOf)));
        $lotPrice   = [];

        foreach ($lots as $lot) {
            $price = isset($valueOf[$lot]) ? ($euro[$valueOf[$lot]] ?? null) : null;
            $price ??= isset($purchaseOf[$lot], $paidOf[$purchaseOf[$lot]]) ? ($euro[$paidOf[$purchaseOf[$lot]]] ?? null) : null;

            if ($price !== null) {
                $lotPrice[$lot] = $price;
            }
        }

        return [$thingOf, $lotPrice, BuildPrices::lastPurchase($facts)];
    }

    /** @return array<int, int> purchase → the order it is a line of */
    public function orderOfPurchase(): array
    {
        $s     = $this->stock->structure();
        $table = $this->stock->table('order');
        $out   = [];

        foreach ($table->ids() as $order) {
            foreach ($table->all($order, $s->field('order_lines')) as $purchase) {
                $out[(int) $purchase] = $order;
            }
        }

        return $out;
    }

    /** @return array{0: string, 1: string} when and who, as every Storno names them (D-1036) */
    private function stamp(): array
    {
        return [current_time('Y-m-d H:i:s'), wp_get_current_user()->display_name];
    }

    /** @return list<int> the lots booked from a purchase — where its goods went; a lot whose receipt a Storno took back is not (W1-01) */
    public function lotsOf(int $purchase): array
    {
        if ($this->lotsOfPurchase === null) {
            $s     = $this->stock->structure();
            $table = $this->stock->table('lot');
            $back  = (new Storno($s))->takenBackLots($this->stock->table('line'));
            $this->lotsOfPurchase = [];

            foreach ($table->ids() as $lot) {
                $from = (int) $table->first($lot, $s->field('lot_purchase'));

                if ($from > 0 && ! isset($back[$lot])) {
                    $this->lotsOfPurchase[$from][] = $lot;
                }
            }
        }

        return $this->lotsOfPurchase[$purchase] ?? [];
    }

    /** @return array<string, mixed> */
    public function recordTest(int $lot, TestResult $result, string $reason, string $today): array
    {
        if (! $this->stock->table('lot')->has($lot)) {
            throw StockError::nothingToBook();
        }

        // D-1503: «defekt» and «teilweise OK» go on to «Klärung» in the same act.
        return $this->stock->recordTestsRouted([$lot], $result, $reason, $today, __('Test: for clarification', 'taxmod-stock'));
    }

    /**
     * Stefan 2026-11-20 «massen aktionen fehlen im zu testen»: one result for every ticked lot, as one act. A result that needs a
     * reason is not given in bulk — each lot has its own.
     *
     * @param list<int> $lots
     * @return array<string, mixed>
     */
    public function recordTests(array $lots, TestResult $result, string $today): array
    {
        $table = $this->stock->table('lot');
        $lots  = array_values(array_filter($lots, static fn (int $lot): bool => $table->has($lot)));

        if ($lots === []) {
            throw StockError::nothingToBook();
        }

        return $this->stock->recordTestsRouted($lots, $result, '', $today, __('Test: for clarification', 'taxmod-stock'));
    }

    /**
     * @param list<int> $ids
     * @return list<InboundOrder>
     */
    private function pick(array $ids): array
    {
        $orders = $this->orders();
        $picked = array_values(array_filter(array_map(static fn (int $id): ?InboundOrder => $orders[$id] ?? null, $ids)));

        return $picked === [] ? throw StockError::nothingToBook() : $picked;
    }

    /**
     * e2e 12.12.: the status «zugestellt» steps back to «versendet» with the last arrived purchase ({@see InboundChanges::deliveredBack()}).
     *
     * @param list<int>|null $purchases
     * @return list<array<string, mixed>>
     */
    private function deliveredBack(InboundOrder $order, ?array $purchases): array
    {
        $s = $this->stock->structure();

        if ($this->isHistory($order) || ! $s->hasValue('status_delivered') || ! $s->hasField('order_status')) {
            return [];
        }

        $back = $s->hasValue('status_shipped') ? $s->value('status_shipped') : ($s->hasValue('status_ordered') ? $s->value('status_ordered') : 0);

        return $back === 0 ? [] : $this->changes()->deliveredBack($order, $purchases, $s->field('order_status'), $s->value('status_delivered'), $back);
    }

    private function changes(): InboundChanges
    {
        $fields = $this->fields();

        $s      = $this->stock->structure();

        return new InboundChanges($fields['received_at'], $fields['tracking'], $s->hasField('purchase_arrived_on') ? $s->field('purchase_arrived_on') : null);
    }

    /**
     * D-1692 (Einkauf ≤ 1 s): order → the day it was ordered and the day it arrived, straight from the order's own fields — what
     * {@see orders()} carries as `orderedOn` and `receivedOn`, without the stages, tracking and the book behind them. Measured
     * 04.12. live: «Einkauf › Bedarf» built every order's goods receipt (≈ 1.9 s, 140 MB) for these two dates.
     *
     * @return array<int, array{ordered: string, received: string}>
     */
    public function orderDates(): array
    {
        $table  = $this->stock->table('order');
        $fields = $this->fields();
        $out    = [];

        foreach ($table->ids() as $id) {
            $out[$id] = ['ordered' => (string) ($table->first($id, $fields['ordered_at']) ?? ''), 'received' => (string) ($table->first($id, $fields['received_at']) ?? '')];
        }

        return $out;
    }

    /**
     * Load time 22.12. (Slot 4, «Archiviert» 418 of 542 ms in {@see StockService::inboundTablesOf()} for every archived order):
     * the order date of these orders, from the orders alone — enough to sort a paged tab before its page is built. The same
     * field and the same first value as {@see InboundOrder::$orderedOn}; an id that is no order stays out, as in {@see self::ordersOf()}.
     *
     * @param list<int> $ids
     * @return array<int, string> order id → its order date ('' without one)
     */
    public function orderedOnOf(array $ids): array
    {
        $ids = $this->stock->ordersAmong($ids);

        if ($ids === []) {
            return [];
        }

        $table = $this->stock->recordsOf('order', $ids);
        $field = $this->fields()['ordered_at'];
        $out   = [];

        foreach ($ids as $id) {
            if ($table->has($id)) {
                $out[$id] = (string) $table->first($id, $field);
            }
        }

        return $out;
    }

    /**
     * The order fields from the modeller's import targets.
     *
     * @return array<string, int> role → relation id
     */
    private function fields(): array
    {
        // Once per request: the modeller reads its import targets from the database on every call, and each order asks.
        if ($this->fields !== null) {
            return $this->fields;
        }

        $targets = \Taxmod\WordPress\Import\Targets::class;
        $raw     = class_exists($targets) && method_exists($targets, 'raw') ? (array) ($targets::raw()['order_fields'] ?? []) : [];
        $out     = [];

        foreach (self::ROLES as $role) {
            $out[$role] = (int) ($raw[$role] ?? 0) ?: throw StockError::noImportTargets($role);
        }

        return $this->fields = $out;
    }
}
