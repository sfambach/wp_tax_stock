<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Listing\Wildcard;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\StatusBar;
use TaxmodStock\Core\InboundOrder;
use TaxmodStock\Core\InboundStage;
use TaxmodStock\Core\PurchasePictures;
use TaxmodStock\Core\PurchaseStatus;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\Table;
use TaxmodStock\Core\TestResult;
use TaxmodStock\WordPress\InboundService;

/**
 * The page «Wareneingang», under the Taxmod menu (D-1028): every incoming order in one stage, a tab per stage (D-1001) —
 * Bestellt → Versendet → Angekommen → Eingebucht, like the eBay shipping page the other way round (D-985).
 *
 * Drawn with the modeller's shared list page (D-989). «Angekommen» is the goods receipt check: its details hold the
 * booking form of the Lager page, so there is one receipt and not two. Every button posts to one handler, in the order
 * of CD-5, and writes in one call.
 *
 * ```mermaid
 * flowchart LR
 *   O["Bestellt"] -->|tracking number| S["Versendet"] -->|delivered · button| A["Angekommen"] -->|receipt| B["Eingebucht"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/lager/cockpit-wareneingang.md
 */
final class InboundPage
{
    /** The cockpit keeps the slug of the former menu «Logistik» (D-1004, D-1028). */
    public const PAGE   = Pages::INBOUND;
    public const ACTION = 'taxmod_stock_inbound';

    /** The value of `back` with which a receipt booked here returns here. */
    public const BACK = 'inbound';

    private const ALL         = 'all';

    /**
     * D-1452: the stages shown as one list of purchases, each naming its order — no order view of their own.
     * Stefan 30.12.2026 (changes D-1440/D-1448): «Angekommen» is a list of orders again like Bedarf … Unterwegs — «damit man das
     * einheitlich hat»; its order items are booked in the order's details ({@see details()}).
     */
    private const POSITION_STAGES = [InboundStage::Booked];
    /** The stages whose order items have the receipt row (cells, buttons, dialogs) on their own page ({@see purchaseRow()}). */
    private const RECEIPT_STAGES = [InboundStage::Arrived, InboundStage::Booked];
    /** D-1002: the lots that wait for their test, after «Eingebucht». */
    private const TEST        = 'test';
    private const OVERDUE     = 'overdue';
    private const FILTER_FORM = 'taxmod-stock-inbound-filter';
    private const BULK_FORM   = 'taxmod-stock-inbound-bulk';
    /** D-1503: the list of tested lots on «Wareneingang › Test» has its own ticks. */
    private const STORE_FORM  = 'taxmod-stock-inbound-store';
    /** RW1 (D-1611): the ticks of «Eingelagert», the lots whose put-away can be cancelled. */
    private const STORED_FORM = 'taxmod-stock-inbound-stored';
    /** D-1611: the ticks of «Mit Befund», the lots whose failed result can go back to test. */
    private const FINDING_FORM = 'taxmod-stock-inbound-finding';

    /** Carrier events shown in a row's details, newest first. */
    private const EVENTS = 5;

    /** Whether the page draws one order's own view: its forms come back there, not to the list. */
    private bool $detail = false;

    /** Built once per request: it indexes every lot and line. */
    private ?\TaxmodStock\Core\Ledger $ledger = null;

    /** @var array<string, list<array{id: int, platform: string, received: string}>>|null F32: open shop questions by order number, read once */
    private ?array $questions = null;

    /**
     * Nacht-Review 12.12. (lager-rest Nr. 13, D14): the tab the page drew — an order opened without `tab`, or by an old one, stands
     * at its own stage; the menu marks that stage ({@see LogisticsShell::wrap()}). '' before the page is drawn.
     */
    private static string $shownTab = '';

    public static function shownTab(): string
    {
        return self::$shownTab;
    }

    public function __construct(private readonly InboundService $inbound = new InboundService())
    {
    }

    /** @param array<string, int|string> $query */
    public static function url(array $query = []): string
    {
        return add_query_arg(array_filter(['page' => self::PAGE] + $query), admin_url('admin.php'));
    }

    /**
     * His word 2026-11-09 «sollte dann auf eingebucht oben springen wenn einbuchen button gedrück wurde … sollte generell so sein»:
     * after an action the order's own view opens at the stage it stands in now — arrow, way back and menu alike; read afresh.
     */
    public static function orderUrl(int $order, string $tab): string
    {
        // F46: «Alle» stays «Alle», and an order opened without a tab opens there.
        if ($tab === self::ALL || $tab === '') {
            return self::url(['tab' => self::ALL, 'order' => $order]);
        }

        $inbound = new InboundService();
        $stock   = $inbound->stock();

        try {
            $one = $inbound->orders()[$order] ?? null;
            $now = $one?->stage($stock->structure(), $stock->inboundArchive(current_time('Y-m-d')));
            $all = $one === null ? [] : array_map(static fn (InboundStage $st): string => $st->value, $one->stages($stock->structure(), $stock->inboundArchive(current_time('Y-m-d'))));
        } catch (StockError) {
            $now = null;
            $all = [];
        }

        // D-1411: an order partly here stands in several tabs; the one asked for stays while the order is still in it.
        $tab = in_array($tab, $all, true) ? $tab : ($now !== null && in_array($now->value, self::tabSlugs(), true) ? $now->value : $tab);

        return self::url(['tab' => $tab, 'order' => $order]);
    }

    /** Abhakliste 74: the suggestions of the last «Material vorschlagen», kept for the next page of this user only. */
    private const SUGGESTED = 'taxmod_stock_suggested_';

    /** @param list<array<string, mixed>> $rows */
    private function suggested(array $rows): string
    {
        set_transient(self::SUGGESTED . get_current_user_id(), $rows, 10 * MINUTE_IN_SECONDS);

        /* translators: %d: order items */
        return sprintf(_n('Suggestions for %d order item without material — see above the list; nothing was assigned.', 'Suggestions for %d order items without material — see above the list; nothing was assigned.', count($rows), 'taxmod-stock'), count($rows));
    }

    /** Abhakliste 74: the kept suggestions as one table — order item, its text, the candidates (each a link) and the AI's word. */
    private function suggestions(): string
    {
        $rows = get_transient(self::SUGGESTED . get_current_user_id());

        if (! is_array($rows) || $rows === []) {
            return '';
        }

        delete_transient(self::SUGGESTED . get_current_user_id());
        $reasons = ['same_title' => __('same title bought before', 'taxmod-stock'), 'board_revision' => __('board of this revision', 'taxmod-stock')];
        $body    = [];

        foreach ($rows as $row) {
            $hits = array_map(static fn (array $hit): string => \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl((int) $hit['record'], 'daten'), (string) $hit['title'])
                . ' <span class="description">' . esc_html($reasons[$hit['reason']] ?? (string) $hit['reason']) . '</span>', (array) ($row['candidates'] ?? []));
            $ai   = is_array($row['ai'] ?? null) ? trim((string) ($row['ai']['case'] ?? '') . ': ' . (string) ($row['ai']['note'] ?? ''), ': ') : (string) ($row['ai_note'] ?? '');
            $body[] = [esc_html((string) $row['text']), $hits === [] ? '—' : implode('<br>', $hits), esc_html($ai === '' ? '—' : $ai),
                \Taxmod\WordPress\Admin\Link::to(self::orderUrl((int) $row['order'], InboundStage::Arrived->value), __('Open order', 'taxmod-stock'))];
        }

        return '<section class="taxmod-record-section"><h3>' . esc_html__('Material suggestions', 'taxmod-stock') . '</h3>'
            . '<p class="description">' . esc_html__('Nothing is assigned: open the order item and choose the material in «Zuordnen».', 'taxmod-stock') . '</p>'
            // D-1500: a hint list without bulk actions — the shared grid, not a list without its bar.
            . \Taxmod\WordPress\Admin\Table::plain([[__('Order item', 'taxmod-stock')], [__('Candidates', 'taxmod-stock')], [__('AI', 'taxmod-stock')], ['']], $body) . '</section>';
    }

    public function render(): string
    {
        $html = Notice::take() . $this->suggestions();

        try {
            $html .= $this->body();
        } catch (StockError $e) {
            $html .= '<div class="notice notice-error"><p>' . esc_html(Messages::of($e)) . '</p></div>';
        }

        // D-1373: the page in the modeller's template.
        return Screen::settings(__('Goods in', 'taxmod-stock'), '', '', $html, (string) TAXMOD_STOCK_VERSION);
    }

    /** admin-post handler: capability → nonce → validate → sanitize → act → back to the tab with a notice. */
    public function handle(): void
    {
        if (! current_user_can(StockRights::INBOUND)) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        Acts::nonce(self::ACTION);

        // A row's button names its op; the bulk bar sends its choice as «bulk» (see {@see bulkBar()}).
        $op    = sanitize_key((string) ($_POST['op'] ?? '')) ?: sanitize_key((string) ($_POST['bulk'] ?? ''));
        $ids   = array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))) ?: array_filter([absint($_POST['order'] ?? 0)]);
        $tab   = sanitize_key((string) ($_POST['tab'] ?? ''));
        $today = current_time('Y-m-d');

        try {
            $text = match ($op) {
                'arrived' => $this->applied($this->inbound->markArrived(array_values($ids), $today)),
                // Abhakliste 74 (2.0): suggestions for the order items without material, shown once above the list.
                'suggest' => $this->suggested($this->inbound->suggestionsFor(array_values($ids))),
                // Nacht-Review 12.12. (Rückwege): every ticked order, not only the first.
                'back'    => $this->applied($this->inbound->markNotArrivedMany(array_values($ids))),
                // Stefan 28.12.2026: «Bestellt» is one list now; the purchasing's way back («Zurück zur Einkaufsliste») stands here too.
                'draft'   => current_user_can(StockRights::PURCHASE)
                    ? $this->applied($this->inbound->stock()->ordersBackToDraft(array_map(fn (int $one): string => (string) ($this->inbound->orderDates()[$one]['received'] ?? ''), array_combine($ids, $ids))))
                    : Acts::deny(__('No permission.', 'taxmod-stock')),
                'unbook'  => $this->applied($this->inbound->unbook((int) ($ids[0] ?? 0))),
                // D-1638, his word 2026-12-02: one purchase, or every purchase of the ticked orders, back under «Angekommen».
                'fetch'   => $this->fetchedText($this->fetch($ids, absint($_POST['purchase'] ?? 0), $today)),
                // D-1060: a purchase marked private already in the order view, and taken back.
                'private'   => $this->applied($this->inbound->stock()->closeWithoutStock((int) ($ids[0] ?? 0), absint($_POST['purchase'] ?? 0), __('private', 'taxmod-stock'))),
                'unprivate' => $this->applied($this->inbound->stock()->reopenForStock((int) ($ids[0] ?? 0), absint($_POST['purchase'] ?? 0))),
                // His word 2026-12-03: the whole order (or every ticked one) private, and back.
                'private_order'   => $this->applied($this->inbound->stock()->closeOrdersWithoutStock(array_values($ids), __('private', 'taxmod-stock'))),
                'unprivate_order' => $this->applied($this->inbound->stock()->reopenOrdersForStock(array_values($ids))),
                // D-1264: the purchase's picture behind its material's pictures.
                'take_picture' => $this->applied($this->inbound->stock()->takePurchasePicture(absint($_POST['purchase'] ?? 0))),
                'tracking' => $this->applied($this->inbound->addTracking((int) ($ids[0] ?? 0), sanitize_text_field(wp_unslash((string) ($_POST['number'] ?? ''))))),
                // Nacht-Review 12.12. (Rückwege, D-1611): one number on the order's page; without one — the list row and the ticked
                // orders — every number of each, so the order stands under «Bestellt» again.
                'untrack' => $this->applied(($number = sanitize_text_field(wp_unslash((string) ($_POST['number'] ?? '')))) === ''
                    ? $this->inbound->removeAllTracking(array_values($ids))
                    : $this->inbound->removeTracking((int) ($ids[0] ?? 0), $number)),
                'test'    => $this->applied($this->inbound->recordTest(
                    absint($_POST['lot'] ?? 0),
                    TestResult::tryFrom(sanitize_key((string) ($_POST['result'] ?? ''))) ?? throw StockError::nothingToBook(),
                    sanitize_textarea_field(wp_unslash((string) ($_POST['reason'] ?? ''))),
                    $today
                )),
                // D-1503: tested lots from «Wareneingang › Test» to where their material is stored.
                'store'   => $this->applied($this->inbound->stock()->storeTested(array_values($ids), $today, __('Put away after test', 'taxmod-stock'))),
                // D-1611 (Stefan 08.12.): the way back of a result — untested again, its move to «Klärung» cancelled (Storno).
                // RW1 (D-1611, Stefan 22.12.): the way back of «Einlagern» — a Storno, the lot back at its test place.
                'unstore' => $this->applied($this->inbound->stock()->unstoreTested(array_values($ids), current_time('Y-m-d H:i:s'), wp_get_current_user()->display_name)),
                'retest'  => $this->applied($this->inbound->stock()->reopenTests(array_values($ids), current_time('Y-m-d H:i:s'), wp_get_current_user()->display_name)),
                TestResult::Ok->value     => $this->applied($this->inbound->recordTests(array_values($ids), TestResult::Ok, $today)),
                TestResult::Defect->value => $this->applied($this->inbound->recordTests(array_values($ids), TestResult::Defect, $today)),
                'refresh' => sprintf(
                    /* translators: %d: number of tracking numbers a carrier answered for */
                    _n('An answer came for %d tracking number.', 'An answer came for %d tracking numbers.', $n = $this->inbound->refreshTracking(array_values($ids)), 'taxmod-stock'),
                    $n
                ),
                default   => throw StockError::nothingToBook(),
            };
            Notice::remember('success', $text);
            // A fetched purchase is to be booked again: the order opens where it now stands.
            // Stefan 30.12.2026: «ist angekommen» in an order's details opens it under «Angekommen», with its order items to book in.
            $tab = $op === 'fetch' || ($op === 'arrived' && ! empty($_POST['detail'])) ? InboundStage::Arrived->value : $tab;
        } catch (StockError $e) {
            Notice::remember('error', Messages::of($e));
        }

        $tab = in_array($tab, self::tabSlugs(), true) ? $tab : '';
        // Nacht-Review 12.12. (lager-rest Nr. 18): back to the list as it stood — its search, filter and page come from the address
        // the act was sent from, while that is this tab.
        parse_str((string) wp_parse_url((string) wp_get_referer(), PHP_URL_QUERY), $from);
        $kept = ($from['page'] ?? '') === self::PAGE && sanitize_key((string) ($from['tab'] ?? '')) === $tab
            ? array_filter(['s' => sanitize_text_field((string) ($from['s'] ?? '')), 'filter' => sanitize_key((string) ($from['filter'] ?? '')), ListPage::PAGE_QUERY => absint($from[ListPage::PAGE_QUERY] ?? 0), 'ort' => absint($from['ort'] ?? 0)])
            : [];
        wp_safe_redirect(empty($_POST['detail']) ? self::url(['tab' => $tab] + $kept) : self::orderUrl((int) ($ids[0] ?? 0), $tab));
        exit;
    }

    /**
     * @param list<int> $orders
     * @return array{done: list<int>, skipped: array<int, int>}
     */
    private function fetch(array $orders, int $purchase, string $today): array
    {
        if ($purchase > 0) {
            return $this->inbound->fetchBack((int) ($orders[0] ?? 0), [$purchase], $today);
        }

        // CD-7: the ticked orders in one plan and one write.
        return $this->inbound->fetchBackMany(array_fill_keys(array_map('intval', $orders), []), $today);
    }

    /** @param array{done: list<int>, skipped: array<int, int>} $fetched */
    private function fetchedText(array $fetched): string
    {
        /* translators: %d: number of purchases */
        $text = sprintf(_n('%d order item is back under «Arrived».', '%d order items are back under «Arrived».', count($fetched['done']), 'taxmod-stock'), count($fetched['done']));

        foreach ($fetched['skipped'] as $purchase => $lot) {
            /* translators: 1: purchase id, 2: lot id */
            $text .= ' ' . sprintf(__('Order item #%1$d stays: its lot #%2$d has already been consumed or counted. Undo that booking first.', 'taxmod-stock'), $purchase, $lot);
        }

        return $text;
    }

    private function stay(): string
    {
        return $this->detail ? '<input type="hidden" name="detail" value="1">' : '';
    }

    private function body(): string
    {
        $s       = $this->inbound->stock()->structure();
        $today   = current_time('Y-m-d');
        $archive = $this->inbound->stock()->inboundArchive($today);
        // 10.12. (9,3 s on «Bestellt» for one row): stages and tabs of every order from the kept map, only the shown orders read.
        $map     = $this->inbound->stageMap($today);
        $stages  = array_map(static fn (array $at): InboundStage => $at[0], $map);
        // D-1411: every tab an order stands in through one of its purchases.
        $tabsOf  = array_map(static fn (array $at): array => $at[1], $map);
        $open    = absint($_GET['order'] ?? 0);
        // F46, Stefan 18.12.: «Alle» is where an order opens — every purchase with its status; a tab asked for stays.
        $tab     = sanitize_key((string) ($_GET['tab'] ?? ($open > 0 ? self::ALL : InboundStage::Arrived->value)));
        $tab     = in_array($tab, self::tabSlugs(), true) ? $tab : InboundStage::Arrived->value;
        $search  = sanitize_text_field(wp_unslash((string) ($_GET['s'] ?? '')));
        $filter  = sanitize_key((string) ($_GET['filter'] ?? ''));
        $counts  = array_count_values(array_merge([], ...array_values(array_map(static fn (array $sts): array => array_map(static fn (InboundStage $st): string => $st->value, $sts), $tabsOf))));
        $testing = $this->inbound->tests()->isConfigured();

        // His word 2026-11-09: «oben ist der blaue Pfeil ist immer noch bei bestellt» — an opened order stands at its own stage.
        if ($tab !== self::ALL && $open > 0 && isset($stages[$open]) && in_array($stages[$open]->value, self::tabSlugs(), true) && ! in_array(InboundStage::tryFrom($tab), $tabsOf[$open], true)) {
            $tab = $stages[$open]->value;
        }

        self::$shownTab = $tab;
        $total          = count(array_filter($stages, static fn (InboundStage $stage): bool => $stage !== InboundStage::Archived));

        if ($tab === self::TEST) {
            $toTest = $this->inbound->lotsToTest();

            return PurchaseProcess::bar($tab, null, $counts + ['test' => count($toTest), 'all' => $total]) . $this->testList($toTest, absint($_GET['ort'] ?? 0), $search) . $this->storeList() . $this->storedList() . $this->findingList();
        }

        // Stefan 28.12.2026: one bar for purchasing and goods in (Bedarf … Test · Alle).
        $bar     = PurchaseProcess::bar($tab, null, $counts + ($testing ? ['test' => $this->inbound->toTestCount()] : []) + ['all' => $total]);
        $inTab   = array_keys(array_filter($stages, fn (InboundStage $stage, int $id): bool => $tab === self::ALL ? $stage->inAll(trim($search) !== '') : in_array(InboundStage::tryFrom($tab), $tabsOf[$id], true), ARRAY_FILTER_USE_BOTH));
        // Load time 22.12. (Slot 4: «Archiviert» built every archived order, 418 of 542 ms): a paged tab without search or filter
        // is sorted by the order date alone, and only its page is built.
        $early   = $this->pageFirst($tab, $inTab, $open, $search, $filter);
        $orders  = $this->inbound->ordersOf($early !== null ? $early['build'] : ($open > 0 && isset($stages[$open]) ? [...$inTab, $open] : $inTab));
        $labels  = $this->inbound->labelsOf(array_keys($orders));

        // His word 2026-11-05: «man klickt auf das item und bekommt eine teilview des listeneintrags mit den postionen».
        if ($open > 0 && isset($orders[$open])) {
            $here  = InboundStage::tryFrom($tab);
            $stage = $here !== null && in_array($here, $tabsOf[$open], true) ? $here : $stages[$open];

            if ($tab === self::ALL) {
                return $bar . $this->detailView($orders[$open], $stages[$open], $labels[$open] ?? '#' . $open, $today, $tab);
            }

            // D-1452: «Eingebucht» has no order view; an old link to one lands on the list, at its rows. «Angekommen» has one again
            // (Stefan 30.12.2026, changes D-1448): the order's items with their receipt acts.
            if (! in_array($stage, self::POSITION_STAGES, true)) {
                return $bar . $this->detailView($orders[$open], $stage, $labels[$open] ?? '#' . $open, $today, $tab);
            }

            $tab = $stage->value;
        }

        $shown  = [];

        foreach ($orders as $id => $order) {
            if (! in_array($id, $inTab, true)) {
                continue;
            }

            if ($filter === self::OVERDUE && ! $order->overdue($s, $today, $archive)) {
                continue;
            }

            if ($search !== '' && ! $this->matches($search, $labels[$id] ?? '', $this->inbound->about($id), $order->tracking)) {
                continue;
            }

            $shown[$id] = $order;
        }

        // Newest order first; one without a date at the end.
        uasort($shown, static fn (InboundOrder $a, InboundOrder $b): int => strcmp((string) $b->orderedOn, (string) $a->orderedOn) ?: $b->id <=> $a->id);

        // F46 «wie bei Bestand» (D-1329): a search under «Alle» with exactly one hit — a scanned tracking number — opens that order.
        if ($tab === self::ALL && trim($search) !== '' && count($shown) === 1) {
            $one = (int) array_key_first($shown);

            return $bar . $this->detailView($shown[$one], $stages[$one], $labels[$one] ?? '#' . $one, $today, $tab);
        }

        // D-1500 (D-1462): the search stands in the list's one bar, on the right — not in a row of its own above it.
        $searchBox = ListPage::searchBox(self::FILTER_FORM, $search, __('Order, supplier, tracking number …', 'taxmod-stock'), ['page' => self::PAGE, 'tab' => $tab], __('Search', 'taxmod-stock'));
        $html      = $bar . ($tab === InboundStage::Archived->value ? self::demandArchive() : '');

        // D-1440, his words 2026-11-18 11:33/11:36: «oder ich zeige gleich die Position», «einbuchen … sollte das Teil des
        // angekommenen Bildschirms sein» — every purchase that arrived as a row under its order's line, one bar, one form.
        // D-1452, his word 2026-11-18 17:57: «ab angekommen würde ich die Positionen anzeigen … auch bei eingebucht, zu testen, und bei
        // archiviert würde ich dann wieder nur die Aufträge anzeigen» — «Eingebucht» is the same list of purchases.
        if (in_array(InboundStage::tryFrom($tab), self::POSITION_STAGES, true)) {
            $heads = [];
            $pages = '';

            // Review 10.12. (M9, live 11,4 s and a page 60 000 px high): «Eingebucht» holds every order ever booked — it is
            // shown page by page (D-1545); an order opened by a link stands first, so its rows are on the page it lands on.
            if ($tab === InboundStage::Booked->value && $early !== null) {
                $shown = self::inPageOrder($shown, $early['rows']);
                $pages = $early['pages'];
            } elseif ($tab === InboundStage::Booked->value) {
                if ($open > 0 && isset($shown[$open]) && absint($_GET[ListPage::PAGE_QUERY] ?? 0) < 2) {
                    $shown = [$open => $shown[$open]] + $shown;
                }

                $page  = ListPage::paged('stock-inbound-booked', array_keys($shown), static fn (array $query): string => add_query_arg($query, self::url(array_filter(['tab' => $tab, 's' => $search]))));
                $shown = array_intersect_key($shown, array_flip($page['rows']));
                $pages = $page['pages'];
            }

            foreach ($shown as $id => $order) {
                $heads[$id] = $this->orderCell($order, $labels[$id] ?? '#' . $id);
            }

            $went = $tab === InboundStage::Booked->value ? $this->wentWithPictures(array_keys($heads)) : null;

            return $html . (new StockPage($this->inbound->stock()))->receiptTable($heads, self::BACK, $tab, $went, $searchBox, $pages) . (new StockPage($this->inbound->stock()))->script(true);
        }

        // Load time 11.12. («Archiviert» 2018 rows, 3,6 s on the server and 20 s in the browser): the archive is shown page by page
        // (D-1545), like «Eingebucht»; an order opened by a link stands first.
        $pages = '';
        $count = $early !== null ? $early['total'] : count($shown);

        if ($tab === InboundStage::Archived->value && $early !== null) {
            $shown = self::inPageOrder($shown, $early['rows']);
            $pages = $early['pages'];
        } elseif ($tab === InboundStage::Archived->value) {
            if ($open > 0 && isset($shown[$open]) && absint($_GET[ListPage::PAGE_QUERY] ?? 0) < 2) {
                $shown = [$open => $shown[$open]] + $shown;
            }

            $page  = ListPage::paged('stock-inbound-archived', array_keys($shown), static fn (array $query): string => add_query_arg($query, self::url(array_filter(['tab' => $tab, 's' => $search, 'filter' => $filter]))));
            $shown = array_intersect_key($shown, array_flip($page['rows']));
            $pages = $page['pages'];
        }

        $html .= $this->bulkBar($tab, $filter, $count, $searchBox, $pages);
        $rows = '';

        foreach ($shown as $id => $order) {
            $rows .= $this->row($order, $stages[$id], $labels[$id] ?? '#' . $id, $today, $tab);
        }

        $columns = [[__('Order', 'taxmod-stock'), ''], [__('Ordered on', 'taxmod-stock'), '8em'], [__('Shipment', 'taxmod-stock'), '22%'],
            [__('Arrived', 'taxmod-stock'), '8em'], [__('Order items', 'taxmod-stock'), '10em']];

        if ($tab === self::ALL) {
            $columns[] = [__('Stage', 'taxmod-stock'), '8em'];
        }

        $rows = $rows !== '' ? $rows : '<tr class="no-items"><td class="colspanchange" colspan="' . esc_attr((string) (count($columns) + 2)) . '">' . esc_html__('Nothing found.', 'taxmod-stock') . '</td></tr>';

        return $html . \Taxmod\WordPress\Admin\Table::list($columns, $rows) . (new StockPage($this->inbound->stock()))->script(true);
    }

    /**
     * The page of a paged tab («Eingebucht», «Archiviert») chosen before the orders are built: sorted as the built list is
     * (newest order date first, then the higher id; an order opened by a link first on the first page), paged by the same list.
     * Null with a search or a filter: those need the built orders, and the whole tab is built as before.
     *
     * @param list<int> $inTab
     * @return array{rows: list<int>, pages: string, total: int, build: list<int>}|null
     */
    private function pageFirst(string $tab, array $inTab, int $open, string $search, string $filter): ?array
    {
        if ($search !== '' || $filter !== '' || ! in_array($tab, [InboundStage::Booked->value, InboundStage::Archived->value], true)
            || get_option(self::PAGE_FIRST, '1') === '0') {
            return null;
        }

        $dates = $this->inbound->orderedOnOf($inTab);
        $ids   = array_keys($dates);
        usort($ids, static fn (int $a, int $b): int => strcmp($dates[$b], $dates[$a]) ?: $b <=> $a);

        if ($open > 0 && in_array($open, $ids, true) && absint($_GET[ListPage::PAGE_QUERY] ?? 0) < 2) {
            $ids = [$open, ...array_values(array_diff($ids, [$open]))];
        }

        $archived = $tab === InboundStage::Archived->value;
        $page     = ListPage::paged(
            $archived ? 'stock-inbound-archived' : 'stock-inbound-booked',
            $ids,
            static fn (array $query): string => add_query_arg($query, self::url(array_filter($archived ? ['tab' => $tab, 's' => $search, 'filter' => $filter] : ['tab' => $tab, 's' => $search])))
        );
        $rows     = array_values(array_map('intval', $page['rows']));

        return ['rows' => $rows, 'pages' => $page['pages'], 'total' => count($ids), 'build' => $open > 0 ? [...$rows, $open] : $rows];
    }

    /**
     * @param array<int, InboundOrder> $shown
     * @param list<int>                $rows
     * @return array<int, InboundOrder>
     */
    private static function inPageOrder(array $shown, array $rows): array
    {
        $out = [];

        foreach ($rows as $id) {
            if (isset($shown[$id])) {
                $out[$id] = $shown[$id];
            }
        }

        return $out;
    }

    /** Switch: `0` builds every order of a paged tab, as before 22.12. (the check compares both). */
    public const PAGE_FIRST = 'taxmod_stock_inbound_page_first';

    /** @return list<string> */
    private static function tabSlugs(): array
    {
        return [...array_map(static fn (InboundStage $st): string => $st->value, InboundStage::tabs()), self::TEST, InboundStage::Archived->value, self::ALL];
    }

    /**
     * D-1002: one row per lot that waits for its test; its details hold the form for the result.
     *
     * @param list<int> $lots
     * @param int       $place  D-1503: only what lies on this test place or inside it, 0 for all
     * @param string    $search words the material's name must hold, each of them (D-1536)
     */
    private function testList(array $lots, int $place = 0, string $search = ''): string
    {
        $stock     = $this->inbound->stock();
        $s         = $stock->structure();
        $table     = $stock->table('lot');
        $ledger    = $stock->ledger();
        $things    = $stock->things();
        $orderOf   = $this->inbound->orderOfPurchase();
        $orders    = $stock->labels('order');
        $inbound   = $this->inbound->orders();
        $places    = $stock->places();
        $steps     = $stock->testStepsOf($lots);
        // D-1461, his wish 2026-11-18 18:41: the lot's label from «Test» too, read once for all lots.
        $choices   = $stock->testPlaces();
        $place     = in_array($place, $choices, true) ? $place : 0;
        $tree      = $stock->locationTree();
        $within    = $place > 0 ? array_flip($tree->withAllBelow($place)) + [$place => true] : [];
        $lots      = $within === [] ? $lots : array_values(array_filter($lots, static fn (int $lot): bool => array_intersect_key(array_filter($ledger->placesOf($lot), static fn (float $q): bool => $q > 0.0), $within) !== []));
        $words     = array_filter(preg_split('/\s+/u', mb_strtolower(trim($search))) ?: []);
        $lots      = $words === [] ? $lots : array_values(array_filter($lots, static function (int $lot) use ($ledger, $things, $words): bool {
            $thing = $ledger->thingOf($lot);
            $name  = $thing === null ? '' : mb_strtolower($things->word($thing));

            return array_filter($words, static fn (string $w): bool => ! str_contains($name, $w)) === [];
        }));
        $labels    = (new StockPage($stock))->lotLabelButtons(array_map('intval', $lots));
        $rows      = '';

        foreach ($lots as $lot) {
            $thing    = $ledger->thingOf($lot);
            $purchase = (int) $table->first($lot, $s->field('lot_purchase'));
            $order    = $orderOf[$purchase] ?? 0;
            $rows    .= ListPage::row(self::BULK_FORM, (string) $lot, [
                // His words 2026-11-20 «link zum bestand fehlt bei test auch», «link zum material um umstellen das test nicht nötig ist»:
                // the material opens its page, «Bestand» its lot, the group the setting «Nach Wareneingang testen».
                '<strong>' . ($thing === null ? esc_html('#' . $lot) : \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($thing, ''), $things->word($thing))) . '</strong> <span class="description">' . esc_html(sprintf(/* translators: %d: material number */ __('No. %d', 'taxmod-stock'), (int) $thing)) . '</span>'
                    // Nacht-Review 12.12. (lager-rest Nr. 10): both through the shared link — another area opens in its own tab (D-1682).
                    . ($thing === null ? '' : '<br><span class="description">' . \Taxmod\WordPress\Admin\Link::to(StockPage::lotUrl($thing, $lot), __('Stock', 'taxmod-stock'))
                    . (($group = $things->nodeOf($thing)) === null ? '' : ' · ' . \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => StockPage::PAGE, 'tab' => 'material', 'group' => $group], admin_url('admin.php')), $stock->path($group), '', __('It says «Test after goods in» there.', 'taxmod-stock')))
                    . '</span>'),
                // D-1452: the order named as on «Angekommen» — platform, number with its link, tracking.
                $order > 0 && isset($inbound[$order]) ? $this->orderCell($inbound[$order], $orders[$order] ?? '#' . $order) : esc_html($order > 0 ? ($orders[$order] ?? '#' . $order) : '—'),
                ListPage::dateCell(substr((string) $table->first($lot, $s->field('lot_date')), 0, 10)),
                // D-1503: where it lies now — the test place, not the place it came in at.
                $this->placesCell($lot, $places),
                esc_html(ListPage::number($ledger->restOf($lot))),
            ], '', $this->testForm($lot, $steps[$lot] ?? []) . (($labels[$lot] ?? '') === '' ? '' : ' <span class="taxmod-row-actions">' . $labels[$lot] . '</span>'), true);
        }

        $rows = $rows !== '' ? $rows : '<tr class="no-items"><td class="colspanchange" colspan="7">' . esc_html__('Nothing to test.', 'taxmod-stock') . '</td></tr>';

        return '<p>' . esc_html__('Stock lots that a test rule fits (Settings › Test rules), still without a result, and everything «untested». New goods go through without a test. Untested is not sold.', 'taxmod-stock') . '</p>'
            // His word 2026-11-20 «massen aktionen fehlen»: the ticked lots get one result together (D-1403: in the bulk choice).
            . $this->testBulkBar(count($lots), $choices, $place, $search)
            . \Taxmod\WordPress\Admin\Table::list([[__('Material', 'taxmod-stock'), ''], [__('Order', 'taxmod-stock'), ''], [__('Received on', 'taxmod-stock'), '9em'],
                [__('Storage place', 'taxmod-stock'), '10em'], [__('Quantity', 'taxmod-stock'), '6em']], $rows);
    }

    /** The bulk bar of «Test»: the results that need no reason, for every ticked lot (Stefan 2026-11-20). */
    /** @param list<int> $choices D-1503: the test places the list can be narrowed to */
    private function testBulkBar(int $count, array $choices = [], int $place = 0, string $search = ''): string
    {
        $tree    = $this->inbound->stock()->locationTree();
        $places  = [];

        foreach ($choices as $one) {
            $places[(string) $one] = $tree->pathOf($one);
        }

        // D-1658 (Design-Crawl 09.12.): the places alphabetically, «Alle» stays on top.
        $options = ['' => __('All test places', 'taxmod-stock')] + \Taxmod\WordPress\Draw\SelectMarkup::ordered($places);

        $filters = count($choices) < 2 ? '' : ListPage::filters(self::FILTER_FORM, [['ort', $options, $place > 0 ? (string) $place : '', __('Test place', 'taxmod-stock')]]);
        $search  = ListPage::searchBox(self::FILTER_FORM, $search, __('Material …', 'taxmod-stock'), ['page' => self::PAGE, 'tab' => self::TEST], __('Search', 'taxmod-stock'));
        $bar     = Bar::bulk(self::BULK_FORM, self::ACTION, [
            TestResult::Ok->value     => __('Result: OK', 'taxmod-stock'),
            TestResult::Defect->value => __('Result: Defective', 'taxmod-stock'),
        ], sprintf(/* translators: %d: number of lots */ _n('%d lot', '%d lot', $count, 'taxmod-stock'), $count), $filters, true, [], $search);

        // As {@see bulkBar()}: admin-post routes on «action», the choice travels as «bulk». F62 (Stefan 28.12.2026): a bulk result
        // asks first while a lot's own test result («Ergebnis speichern») is typed and not saved.
        return str_replace(
            ['name="action" id="' . self::BULK_FORM . '-action"', '</form>', 'id="' . self::BULK_FORM . '" action='],
            ['name="bulk" id="' . self::BULK_FORM . '-action"', '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TEST) . '"></form>',
                'id="' . self::BULK_FORM . '"' . \TaxmodStock\WordPress\Plugin::leaves() . ' action='],
            $bar
        );
    }

    /** @param array<int, string> $places place → its label */
    private function placesCell(int $lot, array $places): string
    {
        $tree = $this->inbound->stock()->locationTree();
        $at   = array_keys(array_filter($this->inbound->stock()->ledger()->placesOf($lot), static fn (float $q): bool => $q > 0.0));

        return esc_html(implode(', ', array_map(static fn (int $p): string => $places[$p] ?? $tree->pathOf($p), array_map('intval', $at))));
    }

    /**
     * D-1503: what passed its test and still lies on «Wareneingang › Test»; «Einlagern» books it on to where its material is
     * stored (Standard-Lagerort, else the group's) — read from what is stored, never a field of its own.
     */
    private function storeList(): string
    {
        $stock = $this->inbound->stock();
        $lots  = $stock->lotsToStore();

        if ($lots === []) {
            return '';
        }

        $ledger = $stock->ledger();
        $things = $stock->things();
        $places = $stock->places();
        $tree   = $stock->locationTree();
        $usual  = $stock->usualPlaces(array_values(array_unique(array_filter(array_map(static fn (int $lot): ?int => $ledger->thingOf($lot), $lots)))));
        $rows   = '';

        foreach ($lots as $lot) {
            $thing = $ledger->thingOf($lot);
            $to    = $usual[$thing ?? 0] ?? 0;
            $rows .= ListPage::row(self::STORE_FORM, (string) $lot, [
                '<strong>' . ($thing === null ? esc_html('#' . $lot) : \Taxmod\WordPress\Admin\Link::to(StockPage::lotUrl($thing, $lot), $things->word($thing))) . '</strong>',
                $this->placesCell($lot, $places),
                esc_html($to > 0 ? ($places[$to] ?? $tree->pathOf($to)) : '—'),
                esc_html(ListPage::number($ledger->restOf($lot))),
            ], $this->retestButton($lot) . ($to <= 0 ? '' : '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
                . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="op" value="store">'
                . '<input type="hidden" name="selected[]" value="' . esc_attr((string) $lot) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TEST) . '">'
                . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
                . ListPage::iconButton('download', __('Put away', 'taxmod-stock'), primary: true) . '</form>'), '');
        }

        // D-1611: «Zurück in Test» is the way back of the result, per row and ticked.
        $bar = Bar::bulk(self::STORE_FORM, self::ACTION, ['store' => __('Put away', 'taxmod-stock'), 'retest' => __('Back to test', 'taxmod-stock')], sprintf(/* translators: %d: number of lots */ _n('%d lot', '%d lot', count($lots), 'taxmod-stock'), count($lots)));
        $bar = str_replace(
            ['name="action" id="' . self::STORE_FORM . '-action"', '</form>'],
            ['name="bulk" id="' . self::STORE_FORM . '-action"', '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TEST) . '"></form>'],
            $bar
        );

        return Screen::title(__('Tested – put away', 'taxmod-stock'))
            . '<p>' . esc_html__('Tested and still at the test place in goods in. «Put away» transfers to the material\'s storage place (otherwise that of its product group). Back: «Cancel put-away» under «Already put away» below; the lot is then back here. Defective and Partly OK go to clarification right away with the result.', 'taxmod-stock') . '</p>'
            . $bar
            . \Taxmod\WordPress\Admin\Table::list([[__('Material', 'taxmod-stock'), ''], [__('Lies at', 'taxmod-stock'), '12em'], [__('Target', 'taxmod-stock'), '12em'], [__('Quantity', 'taxmod-stock'), '6em']], $rows);
    }

    /**
     * RW1 (D-1611, Stefan 22.12. «Ja, vor 1.0 bauen»): what «Einlagern» put away in the last 28 days and still lies there —
     * the way back of that step per row and ticked, a Storno of the Umbuchung lot by lot.
     */
    private function storedList(): string
    {
        $stock = $this->inbound->stock();
        $lots  = $stock->lotsPutAway();

        if ($lots === []) {
            return '';
        }

        $ledger = $stock->ledger();
        $things = $stock->things();
        $places = $stock->places();
        $rows   = '';

        foreach ($lots as $lot => $put) {
            $thing = $ledger->thingOf($lot);
            $rows .= ListPage::row(self::STORED_FORM, (string) $lot, [
                '<strong>' . ($thing === null ? esc_html('#' . $lot) : \Taxmod\WordPress\Admin\Link::to(StockPage::lotUrl($thing, $lot), $things->word($thing))) . '</strong>',
                esc_html(ListPage::date($put['date']) ?: $put['date']),
                $this->placesCell($lot, $places),
                esc_html(ListPage::number((float) $put['row']->quantity)),
            ], $this->rowAct($lot, 'unstore', 'undo', __('Cancel put-away', 'taxmod-stock')), '');
        }

        $bar = Bar::bulk(self::STORED_FORM, self::ACTION, ['unstore' => __('Cancel put-away', 'taxmod-stock')], sprintf(/* translators: %d: number of lots */ _n('%d lot', '%d lot', count($lots), 'taxmod-stock'), count($lots)));
        $bar = str_replace(
            ['name="action" id="' . self::STORED_FORM . '-action"', '</form>'],
            ['name="bulk" id="' . self::STORED_FORM . '-action"', '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TEST) . '"></form>'],
            $bar
        );

        return Screen::title(__('Already put away', 'taxmod-stock'))
            . '<p>' . esc_html__('Put away after the test in the last 28 days and still there. «Cancel put-away» books a Storno of the transfer: the lot goes back to its test place and stands under «Tested – put away» again.', 'taxmod-stock') . '</p>'
            . $bar
            . \Taxmod\WordPress\Admin\Table::list([[__('Material', 'taxmod-stock'), ''], [__('Put away on', 'taxmod-stock'), '8em'], [__('Lies at', 'taxmod-stock'), '12em'], [__('Quantity', 'taxmod-stock'), '6em']], $rows);
    }

    /** RW1: one act of one lot, an icon square with its word as tooltip, as {@see retestButton()}. */
    private function rowAct(int $lot, string $op, string $icon, string $word): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="op" value="' . esc_attr($op) . '">'
            . '<input type="hidden" name="selected[]" value="' . esc_attr((string) $lot) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TEST) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::iconButton($icon, $word) . '</form> ';
    }

    /**
     * D-1611 (Stefan 08.12. «Architekt hat versagt»): the lots whose result did not pass and that still lie on a test place or
     * at «Klärung» — the overview of «Zurück in Test», per row and ticked. The move to «Klärung» goes back as a Storno.
     */
    private function findingList(): string
    {
        $stock = $this->inbound->stock();
        $lots  = $stock->lotsWithFinding();

        if ($lots === []) {
            return '';
        }

        $s      = $stock->structure();
        $table  = $stock->table('lot');
        $ledger = $stock->ledger();
        $things = $stock->things();
        $places = $stock->places();
        $rows   = '';

        foreach ($lots as $lot) {
            $thing = $ledger->thingOf($lot);
            $rows .= ListPage::row(self::FINDING_FORM, (string) $lot, [
                '<strong>' . ($thing === null ? esc_html('#' . $lot) : \Taxmod\WordPress\Admin\Link::to(StockPage::lotUrl($thing, $lot), $things->word($thing))) . '</strong>',
                esc_html(trim((string) ($table->first($lot, $s->field('lot_test_note')) ?? '')) ?: '—'),
                $this->placesCell($lot, $places),
                esc_html(ListPage::number($ledger->restOf($lot))),
            ], $this->retestButton($lot), '');
        }

        $bar = Bar::bulk(self::FINDING_FORM, self::ACTION, ['retest' => __('Back to test', 'taxmod-stock')], sprintf(/* translators: %d: number of lots */ _n('%d lot', '%d lot', count($lots), 'taxmod-stock'), count($lots)));
        $bar = str_replace(
            ['name="action" id="' . self::FINDING_FORM . '-action"', '</form>'],
            ['name="bulk" id="' . self::FINDING_FORM . '-action"', '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TEST) . '"></form>'],
            $bar
        );

        return Screen::title(__('With finding', 'taxmod-stock'))
            . '<p>' . esc_html__('Defective, Partly OK or Maintenance needed, still at the test place or in clarification. «Back to test» takes the result back: the lot is untested again, the transfer to clarification is cancelled.', 'taxmod-stock') . '</p>'
            . $bar
            . \Taxmod\WordPress\Admin\Table::list([[__('Material', 'taxmod-stock'), ''], [__('Finding', 'taxmod-stock'), ''], [__('Lies at', 'taxmod-stock'), '12em'], [__('Quantity', 'taxmod-stock'), '6em']], $rows);
    }

    /** D-1611: «Zurück in Test» of one lot, an icon square with its word as tooltip. */
    private function retestButton(int $lot): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="op" value="retest">'
            . '<input type="hidden" name="selected[]" value="' . esc_attr((string) $lot) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TEST) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::iconButton('undo', __('Back to test', 'taxmod-stock')) . '</form> ';
    }

    /** @param list<array{instruction: string, firmware: string}> $steps D-1396: the revision's test steps, in order */
    private function testForm(int $lot, array $steps = []): string
    {
        $choices = [
            TestResult::Ok->value          => __('OK', 'taxmod-stock'),
            TestResult::Partial->value     => __('Partly OK', 'taxmod-stock'),
            TestResult::Maintenance->value => __('Maintenance needed', 'taxmod-stock'),
            TestResult::Defect->value      => __('Defective', 'taxmod-stock'),
        ];
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="op" value="test">'
            . '<input type="hidden" name="lot" value="' . esc_attr((string) $lot) . '"><input type="hidden" name="tab" value="' . esc_attr(self::TEST) . '">'
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false);
        $radios = ListPage::field(InputKind::Choice, 'result', '', ['choices' => $choices, 'required' => true]);

        // D-1396: the revision's test steps to tick off while testing; the ticks guide, the result is what is stored.
        $list = '';

        foreach ($steps as $n => $step) {
            $list .= '<li><label>' . ListPage::field(InputKind::Tick, 'steps[]', (string) ($n + 1)) . ' ' . esc_html($step['instruction']) . '</label>'
                . ($step['firmware'] === '' ? '' : ' <span class="description">' . esc_html(sprintf(/* translators: %s: firmware name and version */ __('Firmware: %s', 'taxmod-stock'), $step['firmware'])) . '</span>') . '</li>';
        }

        return $html . StockPage::actForm([
            ...($list === '' ? [] : [['label' => __('Test steps', 'taxmod-stock'), 'control' => '<ol class="taxmod-check-steps">' . $list . '</ol>']]),
            ['label' => __('Result', 'taxmod-stock'), 'control' => $radios],
            ['label' => __('Justification', 'taxmod-stock'), 'for' => 'taxmod-stock-test-reason-' . $lot, 'control' => ListPage::field(InputKind::LongText, 'reason', '', ['id' => 'taxmod-stock-test-reason-' . $lot, 'rows' => 2, 'columns' => 60]),
                'hint' => __('Required for «Partly OK» and «Maintenance needed», e.g. «replace capacitors».', 'taxmod-stock')],
        ], StockPage::saveButton(__('Save result', 'taxmod-stock'))) . '</form>';
    }

    private function bulkBar(string $tab, string $filter, int $count, string $search = '', string $pages = ''): string
    {
        // D-1638: done orders go back under «Angekommen» together, as each does on its own.
        $actions = in_array($tab, [InboundStage::Booked->value, InboundStage::Archived->value], true)
            ? ['fetch' => __('Back to goods in', 'taxmod-stock'), 'unprivate_order' => __('Undo do-not-put-away', 'taxmod-stock')]
            : ['arrived' => __('Arrived', 'taxmod-stock'), 'private_order' => __('Private (do not put away)', 'taxmod-stock'), 'unprivate_order' => __('Undo do-not-put-away', 'taxmod-stock')];
        // Abhakliste 74 (2.0): «Material vorschlagen» for every item without material of the ticked orders; nothing is written.
        $actions['suggest'] = __('Suggest material', 'taxmod-stock');

        // Nacht-Review 12.12. (Rückwege, D-1611): each step's way back as a bulk action too — «Versendet → Bestellt» where shipped
        // orders stand, «Angekommen → zurück» on the overview «Alle» (the tab «Angekommen» has it in its own list of positions).
        if (in_array($tab, [InboundStage::Shipped->value, self::ALL], true)) {
            $actions['untrack'] = __('Remove tracking numbers (back to «Ordered»)', 'taxmod-stock');
        }

        if (in_array($tab, [InboundStage::Arrived->value, self::ALL], true)) {
            $actions['back'] = __('Undo arrived', 'taxmod-stock');
        }

        // On «Angekommen» everything is arrived already (Stefan 30.12.: a list of orders there too).
        if ($tab === InboundStage::Arrived->value) {
            unset($actions['arrived']);
        }

        if ($tab === InboundStage::Ordered->value && current_user_can(StockRights::PURCHASE)) {
            $actions['draft'] = __('Back to the shopping list', 'taxmod-stock');
        }

        if ($this->inbound->hasTracking()) {
            $actions['refresh'] = __('Update shipment status', 'taxmod-stock');
        }

        $bar = Bar::bulk(self::BULK_FORM, self::ACTION, $actions, sprintf(
            /* translators: %d: number of orders */
            _n('%d order', '%d orders', $count, 'taxmod-stock'),
            $count
        ), ListPage::filters(self::FILTER_FORM, [['filter', ['' => __('All orders', 'taxmod-stock'), self::OVERDUE => __('Overdue', 'taxmod-stock')], $filter, __('Filter', 'taxmod-stock')]]), false, [], $search, $pages);

        // The shared bar posts its choice as «action», which admin-post routes on: the handler's name goes in its place,
        // the choice travels as «bulk».
        return str_replace(
            ['name="action" id="' . self::BULK_FORM . '-action"', '</form>'],
            ['name="bulk" id="' . self::BULK_FORM . '-action"', '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="tab" value="' . esc_attr($tab) . '"></form>'],
            $bar
        );
    }

    private function row(InboundOrder $order, InboundStage $stage, string $label, string $today, string $tab): string
    {
        $s      = $this->inbound->stock()->structure();
        $counts = $this->inbound->purchaseCounts($order->id);
        $about  = $this->inbound->about($order->id);
        $late   = $order->overdue($s, $today, $this->inbound->stock()->inboundArchive($today));
        $cells  = [
            // F46: an order opens under «Alle», every purchase with its status — from «Angekommen» there, to book its items in (Stefan 30.12.).
            '<strong>' . \Taxmod\WordPress\Admin\Link::to(self::url(['tab' => $tab === InboundStage::Arrived->value ? $tab : self::ALL, 'order' => $order->id]), $label) . '</strong>' . $this->questionMark($order->id) . ($late ? ' <span class="taxmod-error taxmod-semibold">' . esc_html__('overdue', 'taxmod-stock') . '</span>' : '')
                . ($about === '' ? '' : '<br><span class="description">' . esc_html($about) . '</span>'),
            ListPage::dateCell(substr((string) $order->orderedOn, 0, 10)),
            $this->trackingCell($order),
            ListPage::dateCell(substr((string) $order->receivedOn, 0, 10)),
            esc_html((string) $counts['total'])
                . ($counts['undetermined'] > 0 ? '<br><span class="description">' . esc_html(sprintf(/* translators: %d: purchases not yet determined */ __('%d undetermined', 'taxmod-stock'), $counts['undetermined'])) . '</span>' : '')
                . ($counts['booked'] > 0 ? '<br><span class="description">' . esc_html(sprintf(/* translators: %d: purchases in stock */ __('%d booked', 'taxmod-stock'), $counts['booked'])) . '</span>' : ''),
        ];

        if ($tab === self::ALL) {
            $cells[] = esc_html(self::stageName($stage));
        }

        return ListPage::row(self::BULK_FORM, (string) $order->id, $cells, $this->buttons($order, $stage, $counts['booked'], $tab), '');
    }

    /** D-1440: an order's line above its purchases on «Angekommen» — its name opens its own view with its acts. */
    /**
     * D-1448, his word 2026-11-18 17:57 «bei Bestellungen würde reichen, wo bestellt und die Sendungsnummer … Absprungpunkt
     * zur Amazon … maximal 2 Zeilen»: platform and number, the number linking to the order at the platform, then the tracking
     * numbers. Without platform and number the order's label stands (escaped).
     */
    private function orderCell(InboundOrder $order, string $label): string
    {
        // Stefan 30.12.: «intern» the order's page, «Lieferant» the order at the platform ({@see TwoWayCell}).
        $facts = $this->inbound->orderFacts($order->id);
        $first = TwoWayCell::order($this->inbound, $order->id, $facts['platform'] === '' && $facts['number'] === '' ? $label : '');

        return $first . $this->questionMark($order->id) . ($order->tracking === [] ? '' : '<br><span class="description">' . esc_html(implode(', ', $order->tracking)) . '</span>');
    }

    /**
     * F32, Stefan 17.12. «Rückfrage von Mouser … mit 'nem Ausrufezeichen bei 'ner Bestellung»: an order whose shop asked
     * something (an open mail of kind «other» in the inbox) carries «!», linked to the inbox; discarding the mail there clears it.
     * The open questions are read once per page; without a modeller that answers, nothing shows.
     */
    private function questionMark(int $order): string
    {
        if ($this->questions === null) {
            // No numbers: every open question at once — they are few, the orders on a page many.
            $answer          = apply_filters('taxmod_inbox_questions', [], []);
            $this->questions = is_array($answer) ? $answer : [];
        }

        // The number the order shows (the import's «Bestellnummer»), so the mark and the cell speak of the same order.
        $number = $this->questions === [] ? '' : $this->inbound->orderFacts($order)['number'];
        $asked  = $number === '' ? [] : ($this->questions[$number] ?? []);

        if ($asked === []) {
            return '';
        }

        $last = end($asked);
        // Stefan 2026-12-26: an order held back for a later payment is marked as well (kind «surcharge», modeller 1.9.1 on).
        $title = ($last['kind'] ?? '') === 'surcharge'
            /* translators: 1: shop, 2: date paid */
            ? sprintf(__('Later payment to %1$s (%2$s) waits in the inbox. Take it there so it counts in the order.', 'taxmod-stock'), $last['platform'], ListPage::date($last['received']))
            /* translators: 1: shop, 2: date the mail came in */
            : sprintf(__('%1$s asked something (mail of %2$s); it waits in the inbox. Discard it there once answered.', 'taxmod-stock'), $last['platform'], ListPage::date($last['received']));

        return ' ' . \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => \Taxmod\WordPress\Plugin::INBOX_PAGE], admin_url('admin.php')), '!', 'taxmod-error taxmod-semibold', $title);
    }

    private function orderLine(InboundOrder $order, string $label, string $today, string $tab): string
    {
        $about = $this->inbound->about($order->id);
        $late  = $order->overdue($this->inbound->stock()->structure(), $today, $this->inbound->stock()->inboundArchive($today));
        $facts = array_filter([
            ($order->orderedOn ?? '') === '' ? '' : esc_html(sprintf(/* translators: %s: date */ __('ordered %s', 'taxmod-stock'), ListPage::date(substr((string) $order->orderedOn, 0, 10)))),
            ($order->receivedOn ?? '') === '' ? '' : esc_html(sprintf(/* translators: %s: date */ __('arrived %s', 'taxmod-stock'), ListPage::date(substr((string) $order->receivedOn, 0, 10)))),
            $this->trackingCell($order),
            // R1: what is still to be told apart, and what is already in stock.
            ($counts = $this->inbound->purchaseCounts($order->id))['undetermined'] > 0 ? esc_html(sprintf(/* translators: %d: purchases not yet determined */ __('%d undetermined', 'taxmod-stock'), $counts['undetermined'])) : '',
            $counts['booked'] > 0 ? esc_html(sprintf(/* translators: %d: purchases in stock */ __('%d booked', 'taxmod-stock'), $counts['booked'])) : '',
        ]);

        return '<strong>' . \Taxmod\WordPress\Admin\Link::to(self::url(['tab' => self::ALL, 'order' => $order->id]), $label) . '</strong>'
            . ($late ? ' <span class="taxmod-error taxmod-semibold">' . esc_html__('overdue', 'taxmod-stock') . '</span>' : '')
            . ($about === '' ? '' : ' <span class="description">' . esc_html($about) . '</span>')
            . ($facts === [] ? '' : '<br><span class="description">' . implode(' · ', $facts) . '</span>');
    }

    /** One order's own view: its head with the buttons, then its purchases — the receipt form once it has arrived. */
    private function detailView(InboundOrder $order, InboundStage $stage, string $label, string $today, string $tab): string
    {
        $this->detail = true;
        $counts = $this->inbound->purchaseCounts($order->id);
        $about  = $this->inbound->about($order->id);
        $late   = $order->overdue($this->inbound->stock()->structure(), $today, $this->inbound->stock()->inboundArchive($today));
        $orderLink = $this->inbound->orderLink($order->id);
        $fact   = static fn (string $name, string $value): array => $value === '' ? [] : [[esc_html($name), $value]];

        // His mark 2026-11-09: no empty line between the arrows and the way back — the arrows keep their own margin.
        return '<p class="taxmod-flush-top"><a href="' . esc_url(self::url(['tab' => $tab])) . '">← ' . esc_html(sprintf(/* translators: %s: name of the tab */ __('Back to «%s»', 'taxmod-stock'), $this->tabName($tab))) . '</a></p>'
            . '<div class="taxmod-order-head">'
            . '<div>' . Screen::title($label, 'taxmod-order-title', after: $late ? ' <span class="taxmod-error taxmod-smaller">' . esc_html__('overdue', 'taxmod-stock') . '</span>' : '')
            . ($about === '' ? '' : '<p class="description taxmod-flush-top">' . esc_html($about) . '</p>') . '</div></div>'
            // D-1308: the order's acts as the toolbar, top left under its name — unless the purchases come as the one table,
            // whose bar carries them (D-1403, his word 2026-11-16 «was ist aus der einen toolbar geworden»).
            // Earth 2026-12-03 (order 88525): with the one table the whole-order «privat» stands here, drawn with the page and not
            // only once the positions have loaded.
            // F46 (D-1329 «wie bei Bestand»): under «Alle» the order's acts and the search for the next order, without going back.
            . ($tab === self::ALL ? Bar::buttons([$this->buttons($order, $stage, $counts['booked'], $tab), [self::orderSearch('')]])
                : (self::oneTable($stage, $counts['total']) ? Bar::buttons([$this->privateButtons($order, $tab)]) : Bar::buttons([$this->buttons($order, $stage, $counts['booked'], $tab)])))
            . '<div class="taxmod-order-overview">'
            // D-1665: the order's facts through the shared grid.
            . \Taxmod\WordPress\Admin\Table::plain([], [
                ...$fact(__('Stage', 'taxmod-stock'), esc_html(self::stageName($stage))),
                ...$fact(__('Ordered on', 'taxmod-stock'), esc_html(ListPage::date(substr((string) $order->orderedOn, 0, 10)))),
                // D-1249: the order at its platform, from the firm's template — built here, never stored.
                ...$fact(__('Order', 'taxmod-stock'), $orderLink === null ? '' : \Taxmod\WordPress\Admin\Link::to($orderLink, __('Open at the platform', 'taxmod-stock'))),
                ...$fact(__('Shipment', 'taxmod-stock'), $this->trackingCell($order)),
                ...$fact(__('Arrived', 'taxmod-stock'), esc_html(ListPage::date(substr((string) $order->receivedOn, 0, 10)))),
                ...$fact(__('Order items', 'taxmod-stock'), esc_html(sprintf(/* translators: 1: purchases, 2: of them in stock */ __('%1$d, of which %2$d booked', 'taxmod-stock'), $counts['total'], $counts['booked']))),
            ], '', 'taxmod-max-40em')
            . $this->supplierLogo($order->id) . '</div>'
            . $this->details($order, $stage, $tab, true, $tab === self::ALL)
            . (new StockPage($this->inbound->stock()))->script(true);
    }

    /** D-1403: the stages whose purchases stand in the one table of the Lager page, with the order's acts in its bar. */
    private static function oneTable(InboundStage $stage, int $purchases): bool
    {
        return $stage === InboundStage::Arrived || ($purchases > 0 && in_array($stage, [InboundStage::Ordered, InboundStage::Shipped], true));
    }

    /**
     * Stefan 30.12. («in der Position … nicht die gleichen Optionen wie in der Übersicht»): an order item that arrived or is booked
     * shows on its own page the very row of «Angekommen»/«Eingebucht» — same cells, buttons and dialogs ({@see StockPage::receiptTable()});
     * a booking from it comes back to `$return`. '' while the item is not in one of those tabs.
     */
    public function purchaseRow(int $purchase, string $return): string
    {
        $order = $this->inbound->orderOfPurchase()[$purchase] ?? null;
        $one   = $order === null ? null : ($this->inbound->ordersOf([$order])[$order] ?? null);
        $stage = $one?->purchases[$purchase] ?? null;
        $stage = $stage?->stage();

        if ($order === null || ! in_array($stage, self::RECEIPT_STAGES, true)) {
            return '';
        }

        $labels = $this->inbound->labelsOf([$order]);
        $went   = $stage === InboundStage::Booked ? $this->wentWithPictures([$order]) : null;
        $page   = new StockPage($this->inbound->stock());

        return $page->receiptTable([$order => $this->orderCell($one, $labels[$order] ?? '#' . $order)], self::BACK, $stage->value, $went, only: [$purchase], return: $return)
            . $page->script(true);
    }

    /** D-1403: the order's own acts for the bar of the one table, as its view would show them. */
    public function orderActs(int $id): string
    {
        $stock = $this->inbound->stock();
        $order = $this->inbound->orders()[$id] ?? null;

        if ($order === null) {
            return '';
        }

        $stage        = $order->stage($stock->structure(), $stock->inboundArchive(current_time('Y-m-d')));
        $this->detail = true;

        return $this->buttons($order, $stage, $this->inbound->purchaseCounts($id)['booked'], $stage->value, false);
    }

    private function tabName(string $tab): string
    {
        $stage = InboundStage::tryFrom($tab);

        return match (true) {
            $tab === self::ALL  => __('All', 'taxmod-stock'),
            $tab === self::TEST => __('Test', 'taxmod-stock'),
            $stage !== null     => self::stageName($stage),
            default             => __('Goods in', 'taxmod-stock'),
        };
    }

    /** Each tracking number with its carrier's last stage, where one answered. */
    private function trackingCell(InboundOrder $order): string
    {
        $out = [];

        foreach ($order->tracking as $number) {
            $answer = $this->inbound->trackingAnswer($number);
            $stage  = is_array($answer) ? (string) ($answer['stage'] ?? '') : '';
            $out[]  = '<code>' . esc_html($number) . '</code>' . ($stage === '' ? '' : ' <span class="description">' . esc_html((string) ($answer['carrier'] ?? '') . ' ' . $this->carrierStageName($stage)) . '</span>');
        }

        return implode('<br>', $out);
    }

    /**
     * His word 2026-12-03 «privat nicht einlagern für den ganzen Kauf»: every open purchase of the order closed as «privat» at
     * once while one is open; the way back stands beside it once one is closed (D-1611).
     */
    private function privateButtons(InboundOrder $order, string $tab): string
    {
        $statuses = array_values($order->purchases);

        return (array_filter($statuses, static fn (PurchaseStatus $p): bool => $p->isOpen()) !== []
                ? $this->button($order->id, 'private_order', __('Whole order private (do not put away)', 'taxmod-stock'), $tab, false) : '')
            . (in_array(PurchaseStatus::NotStocked, $statuses, true)
                ? $this->button($order->id, 'unprivate_order', __('Undo do-not-put-away (whole order)', 'taxmod-stock'), $tab, false) : '');
    }

    private function buttons(InboundOrder $order, InboundStage $stage, int $booked, string $tab, bool $withPrivate = true): string
    {
        $html = '';

        if (in_array($stage, [InboundStage::Ordered, InboundStage::Shipped], true) || ($stage === InboundStage::Arrived && ($order->receivedOn ?? '') === '' && $booked === 0)) {
            $html .= $this->button($order->id, 'arrived', __('Arrived', 'taxmod-stock'), $tab, true);
        }

        if ($stage === InboundStage::Arrived && ($order->receivedOn ?? '') !== '' && $booked === 0) {
            $html .= $this->button($order->id, 'back', __('Back', 'taxmod-stock'), $tab, false);
        }

        // D-1009: back from «Eingebucht» takes the goods out of stock again — he asked to be told before it happens. D-1638 (his
        // word 2026-12-02): it lands under «Angekommen» even for an order of the history, and a history order with nothing
        // booked is brought back the same way.
        if (in_array($stage, [InboundStage::Booked, InboundStage::Archived], true) && ($booked > 0 || $this->fetchable($order) !== [])) {
            $html .= $this->button($order->id, 'fetch', __('Back to goods in', 'taxmod-stock'), $tab, false, $booked > 0
                ? __('The goods in of this order is booked out again: stock lots and booking are deleted, the order items are back under «Arrived». An order item whose lot has already been consumed stays. Continue?', 'taxmod-stock')
                : '');
        }

        // His word 2026-12-03 «bei der Übersicht fehlt der Button … privat nicht einlagern für den ganzen Kauf»: every open purchase
        // of the order closed as «privat» at once, in every stage that still has one; the way back stands beside it (D-1611).
        $html .= $withPrivate ? $this->privateButtons($order, $tab) : '';

        // His wish 2026-11-01: «sendungsnummer hinzufügen mit in den kopf auf nehmen … als button der dialog öffnet» (D-1063).
        if (! in_array($stage, [InboundStage::Booked, InboundStage::Archived], true)) {
            $html .= $this->trackingButton($order->id, $tab);
        }

        // Stefan 28.12.2026: the way back of «Bestellen» in the one list «Bestellt» — an order without tracking back to its shopping list.
        if ($stage === InboundStage::Ordered && $order->tracking === [] && current_user_can(StockRights::PURCHASE)) {
            $html .= $this->button($order->id, 'draft', __('Back to the shopping list', 'taxmod-stock'), $tab, false,
                __('Put this order back on the shopping list? It is then no longer ordered.', 'taxmod-stock'));
        }

        // Nacht-Review 12.12. (Rückwege, D-1611): «Versendet → Bestellt» in the list row — on the order's own page each number
        // has its own «Entfernen» ({@see details()}).
        if ($stage === InboundStage::Shipped && $order->tracking !== [] && ! $this->detail) {
            $html .= $this->button($order->id, 'untrack', __('Remove tracking numbers (back to «Ordered»)', 'taxmod-stock'), $tab, false,
                __('Remove all tracking numbers of this order? It is then back under «Ordered».', 'taxmod-stock'));
        }

        if ($order->tracking !== [] && $this->inbound->hasTracking() && ! in_array($stage, [InboundStage::Booked, InboundStage::Archived], true)) {
            $html .= $this->button($order->id, 'refresh', __('Update shipment status', 'taxmod-stock'), $tab, false);
        }

        return $html;
    }

    private function trackingButton(int $order, string $tab): string
    {
        $field = StockPage::actForm([['label' => __('Tracking number', 'taxmod-stock'), 'control' => ListPage::field(InputKind::Line, 'number', '', ['size' => 40])]]);
        $form  = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="order" value="' . esc_attr((string) $order) . '"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">' . $this->stay()
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false);

        return $form . ListPage::dialogAction('taxmod-stock-track-' . $order, __('Tracking number', 'taxmod-stock'), __('Add tracking number', 'taxmod-stock'), $field, 'op', 'tracking', __('Add', 'taxmod-stock'), icon: 'location') . '</form> ';
    }

    private function button(int $order, string $op, string $label, string $tab, bool $primary, string $confirm = ''): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline"'
            . ($confirm === '' ? '' : ListPage::confirm($confirm)) . '>'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="op" value="' . esc_attr($op) . '">'
            . '<input type="hidden" name="order" value="' . esc_attr((string) $order) . '"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">' . $this->stay()
            . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            // D-1500: a row's action is an icon square, its word the tooltip.
            // Nacht-Review 12.12., A14: the row's main function is filled (D-1683) — in a list row only, never in a page's bar.
            . ListPage::iconButton(self::ICONS[$op] ?? 'admin-generic', $label, primary: $primary && ! $this->detail) . '</form> ';
    }

    /** D-1500: the icon of each row action of an order or a purchase. */
    private const ICONS = [
        'arrived'      => 'yes-alt',
        'back'         => 'undo',
        'draft'        => 'undo',
        'untrack'      => 'undo',
        'unbook'       => 'undo',
        'fetch'        => 'undo',
        'refresh'      => 'update',
        'private'      => 'hidden',
        'unprivate'    => 'undo',
        'private_order'   => 'hidden',
        'unprivate_order' => 'undo',
        'take_picture' => 'format-image',
    ];

    /** «Angekommen»: the Lager page's booking form, loaded once it shows; else the purchases, the carrier's events and a tracking field. */
    /**
     * His wish 2026-11-09: «bei eingebucht auch die materialbilder anzeigen … rechts neben der box oben» — the title picture of
     * each material the order went in as, once each, linked to the material; none when lists show no pictures (one switch).
     */
    /**
     * D-1452: «Eingebucht» as a list of purchases — each row where its purchase went ({@see whereItWent()}) and its lots' label
     * buttons; the picture has its own leading column (Stefan 12.12.).
     *
     * @param list<int> $orders
     * @return \Closure(int): array{material: string, place: string, date: string, actions: string}
     */
    private function wentWithPictures(array $orders): \Closure
    {
        $stock  = $this->inbound->stock();
        $s      = $stock->structure();
        // D-1461, his wish 2026-11-18 18:41: «bei eingebucht … ein Bestandsetikett» — each lot's label button, read once for all.
        $lotsOf = [];

        foreach ($orders as $order) {
            foreach (array_map('intval', $stock->table('order')->all($order, $s->field('order_lines'))) as $purchase) {
                $lotsOf[$purchase] = array_map('intval', $this->inbound->lotsOf($purchase));
            }
        }

        $labels = (new StockPage($stock))->lotLabelButtons(array_values(array_unique(array_merge([], ...array_values($lotsOf)))), true);

        return function (int $purchase) use ($lotsOf, $labels): array {
            $cells = $this->whereItWent($purchase, $labels);
            // Plan 1.1 P1 (Stefan 22.12. «Set bleibt zusammen»): a set's sub-lots print from inside its folded list; the row keeps the set label.
            $parts = $this->setPartsOf($lotsOf[$purchase] ?? []);
            $print = implode(' ', array_filter(array_map(static fn (int $lot): string => isset($parts[$lot]) ? '' : ($labels[$lot] ?? ''), $lotsOf[$purchase] ?? [])));
            // Stefan 03.12. «die Buttons alle zusammen … sieht nicht so schön aus»: the label buttons stand in the row's action column, not under the day.
            $cells['actions'] = $print;
            // Earth-e2e 12.12.: the picture stands in the leading column of «Eingebucht» only ({@see StockPage::receiptTable()}), not twice.
            return $cells;
        };
    }

    /**
     * Stefan 2026-12-28 «für bestellungen könnten wir das logo des lieferanten oben anzeigen»: the supplier contact's title picture
     * beside the order's facts, linked to the contact; nothing without one (no placeholder). The materials' pictures stand in the rows.
     */
    private function supplierLogo(int $order): string
    {
        $stock = $this->inbound->stock();
        $firm  = $stock->firmOfOrder($order);
        // Prüftor 28.12.: only the contacts' own «Bilder» (role contact_images) — never a guess among other picture fields.
        $media = $firm === null ? 0 : (int) ($stock->firmLogos([$firm])[$firm] ?? 0);
        $image = $media > 0 ? (string) wp_get_attachment_image($media, 'medium', false, ['class' => 'taxmod-record-head-image', 'loading' => 'lazy', 'decoding' => 'async', 'alt' => '']) : '';

        if ($image === '') {
            return '';
        }

        $name  = (string) (array_replace([], ...array_values($stock->firms() ?: [[]]))[$firm] ?? '');
        $found = $name === '' ? null : $stock->firmOf($name);
        $link  = $found === null ? $image : '<a href="' . esc_url(ContactsPage::url(['tab' => (string) $found['node'], 'kontakt' => (string) $found['record']])) . '" title="' . esc_attr($name) . '" aria-label="' . esc_attr($name) . '">' . $image . '</a>';

        return '<div class="taxmod-record-head-images">' . $link . '</div>';
    }

    /**
     * His question of 2026-10-28 on a booked order: «wo befinden die?» — per lot its material, its place and the day it came
     * in, each a link (his wish 2026-11-09, his choice «Als Spalten in der Käufe-Tabelle»): the material to the material, the
     * place to its stock, the day to the lot.
     *
     * @return array{material: string, place: string, date: string} cells, one line per lot
     */
    private function whereItWent(int $purchase, array $labels = []): array
    {
        $stock  = $this->inbound->stock();
        $s      = $stock->structure();
        $lots   = $stock->table('lot');
        $ledger = $this->ledger ??= $stock->ledger();
        $things = $stock->things();
        $places = $stock->places();
        $out    = ['material' => [], 'place' => [], 'date' => []];
        $all    = array_map('intval', $this->inbound->lotsOf($purchase));
        // Plan 1.1 P1 (Stefan 22.12. «Set bleibt zusammen … Unterpositionen eingeklappt»): a set's sub-lots fold under its head line.
        $parts  = $this->setPartsOf($all);
        $folded = [];

        $placeLinks = static function (array $where) use ($places, $stock): string {
            return implode(', ', array_map(static function (int $at) use ($places, $stock): string {
                $place = $at > 0 ? ($places[$at] ?? $stock->locationTree()->pathOf($at)) : '';

                return $place === '' ? '—' : \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => StockPage::PAGE, 'tab' => 'lagerorte', 'ort' => $at], admin_url('admin.php')), $place);
            }, $where));
        };

        $where = [];

        foreach ($all as $lot) {
            // Stefan 07.12. (Umbuchen on «Eingebucht»): where the lot lies now by its lines, not the place it came in at.
            $where[$lot] = array_values(array_filter(array_keys($ledger->placesOf($lot)))) ?: [(int) $lots->first($lot, $s->field('lot_location'))];
        }

        foreach ($all as $lot) {
            $thing = $ledger->thingOf($lot);
            $word  = $thing === null ? esc_html('#' . $lot) : \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($thing, 'daten'), $things->word($thing));

            if (isset($parts[$lot])) {
                $head = $parts[$lot];
                // The part's own place only where it left the set's place; its label button stands beside it.
                $away = array_values(array_diff($where[$lot], $where[$head] ?? []));
                $folded[$head][] = '<li>' . $word . ($away === [] ? '' : ' · ' . $placeLinks($away)) . (($labels[$lot] ?? '') === '' ? '' : ' ' . $labels[$lot]) . '</li>';
                continue;
            }

            $date  = substr((string) $lots->first($lot, $s->field('lot_date')), 0, 10);
            $out['material'][$lot] = $word;
            // His word 2026-11-09: «weiterhin fehlt der platz auf dem es jetzt liegt mit absprunglink zu platz bestand».
            $out['place'][$lot]    = $placeLinks($where[$lot]);
            $out['date'][$lot]     = $thing === null || $date === '' ? esc_html($date === '' ? '—' : ListPage::date($date)) : \Taxmod\WordPress\Admin\Link::to(StockPage::lotUrl($thing, $lot), ListPage::date($date));
        }

        foreach ($folded as $head => $items) {
            if (isset($out['material'][$head])) {
                $out['material'][$head] .= self::setPartsList($items);
            }
        }

        return array_map(static fn (array $cells): string => implode('<br>', $cells), $out);
    }

    /**
     * Plan 1.1 P1: which of these lots are parts of a set whose head is among them — part → head. A part whose head came
     * in with another purchase stands as its own line.
     *
     * @param list<int> $lots
     * @return array<int, int>
     */
    private function setPartsOf(array $lots): array
    {
        $stock = $this->inbound->stock();
        $mine  = array_flip($lots);
        $parts = [];

        foreach ($lots as $lot) {
            $head = $stock->setHeadOf($lot);

            if ($head > 0 && isset($mine[$head])) {
                $parts[$lot] = $head;
            }
        }

        return $parts;
    }

    /** Plan 1.1 P1: the folded list of a set's parts under its head — «11 kinds», opened by the reader. */
    private static function setPartsList(array $items): string
    {
        return '<details class="taxmod-stock-set-parts"><summary>' . esc_html(sprintf(
            /* translators: %d: kinds of material in the set */
            _n('%d kind in the set', '%d kinds in the set', count($items), 'taxmod-stock'),
            count($items)
        )) . '</summary><ul>' . implode('', $items) . '</ul></details>';
    }

    /**
     * Stefan 30.12.: the order item in two lines — «intern» its page, «Lieferant» its article at the platform ({@see TwoWayCell}) —
     * the description below in small.
     */
    private function purchaseCell(Table $table, int $order, int $purchase, string $label): string
    {
        $s       = $this->inbound->stock()->structure();
        $article = $s->hasField('purchase_number') ? trim((string) ($table->first($purchase, $s->field('purchase_number')) ?? '')) : '';

        return TwoWayCell::purchase($this->inbound, $purchase, $order, $label, $article) . self::purchaseFacts($this->inbound, $table, $order, $purchase, false);
    }

    /**
     * INF-116: what tells two purchases apart before they arrive — the description (variant, pack) and the article number,
     * in full under the name; the number links to the product at the platform where its firm has a template (D-1249).
     */
    public static function purchaseFacts(InboundService $inbound, Table $table, int $order, int $purchase, bool $withNumber = true): string
    {
        $s     = $inbound->stock()->structure();
        $facts = [];

        // Stefan 30.12.: beside a {@see TwoWayCell} the article number stands in its «Lieferant» line already.
        foreach (['description' => '', ...($withNumber ? ['purchase_number' => __('Item number', 'taxmod-stock')] : [])] as $key => $name) {
            $value = $s->hasField($key) ? trim((string) ($table->first($purchase, $s->field($key)) ?? '')) : '';

            if ($value === '') {
                continue;
            }

            $link    = $key === 'purchase_number' ? $inbound->productLink($order, $value) : null;
            $facts[] = ($name === '' ? '' : esc_html($name) . ': ')
                . ($link === null ? esc_html($value) : \Taxmod\WordPress\Admin\Link::to($link, $value));
        }

        return $facts === [] ? '' : '<br><span class="description">' . implode(' · ', $facts) . '</span>';
    }


    /**
     * D-1375: the warning beside a unit price — how far above or below the last purchase, and a link to that one.
     *
     * @param array{previous: int, previous_unit: float, unit: float, percent: float, previous_order: ?int}|null $warning
     */
    public static function priceWarning(?array $warning, bool $hidden = false): string
    {
        if ($warning === null) {
            return '';
        }

        $order   = $warning['previous_order'];
        $share   = ListPage::number(round(abs($warning['percent'])), 0);
        $before  = ListPage::money($warning['previous_unit'], 'EUR');
        $text    = $warning['percent'] < 0
            /* translators: 1: percent below, 2: the earlier unit price with its currency */
            ? sprintf(__('%1$s %% below the last order item (%2$s)', 'taxmod-stock'), $share, $before)
            /* translators: 1: percent above, 2: the earlier unit price with its currency */
            : sprintf(__('%1$s %% above the last order item (%2$s)', 'taxmod-stock'), $share, $before);
        $shown   = $order === null ? '<span class="taxmod-stock-price-text">' . esc_html($text) . '</span>' : \Taxmod\WordPress\Admin\Link::to(self::url(['order' => $order]) . '#taxmod-stock-purchase-' . $warning['previous'], $text);

        // Stefan 10.12.: drawn hidden where the row's quantity may still bring it up ({@see StockPage::priceLive()}).
        return '<span class="taxmod-stock-price-warning-line"' . ($hidden ? ' hidden' : '') . '><br><span class="taxmod-stock-price-warning taxmod-error taxmod-nowrap" title="' . esc_attr__('Please check: pack price instead of unit price, or price slipped?', 'taxmod-stock') . '">⚠ ' . $shown . '</span></span>';
    }

    /**
     * Stage 2.0 item B2 (provisional): the plausibility hints of one order item beside its name — a hint only, in the colour of
     * a warning, never a lock; each says why ({@see \TaxmodStock\Core\Plausibility}).
     *
     * @param list<array<string, mixed>> $hints
     */
    public static function plausibilityHints(array $hints): string
    {
        $lines = '';

        foreach ($hints as $hint) {
            $text = match ($hint['kind'] ?? '') {
                \TaxmodStock\Core\Plausibility::LIMIT => sprintf(
                    /* translators: 1: the key value with its unit, 2: the form, 3: the most that form usually carries */
                    __('%1$s is unusual for %2$s (usually at most %3$s)', 'taxmod-stock'),
                    self::inUnit((float) $hint['value'], (string) $hint['symbol']),
                    (string) $hint['form'],
                    self::inUnit((float) $hint['max'], (string) $hint['symbol'])
                ),
                \TaxmodStock\Core\Plausibility::TEXT_FACTOR => sprintf(
                    /* translators: 1: the value the order item's text names, 2: the material's value */
                    __('The text names %1$s, the material holds %2$s: nF/µF mixed up?', 'taxmod-stock'),
                    self::inUnit((float) $hint['text'], (string) $hint['symbol']),
                    self::inUnit((float) $hint['value'], (string) $hint['symbol'])
                ),
                \TaxmodStock\Core\Plausibility::PACK => sprintf(
                    /* translators: 1: pieces the text names, 2: the quantity bought */
                    __('The text names %1$s pieces, the order item counts %2$s: pack content missing?', 'taxmod-stock'),
                    ListPage::number((int) $hint['pieces'], 0),
                    ListPage::number((float) $hint['value'])
                ),
                \TaxmodStock\Core\Plausibility::DATES => isset($hint['ordered'])
                    /* translators: 1: arrival date, 2: order date */
                    ? sprintf(__('Arrived on %1$s, before it was ordered (%2$s)', 'taxmod-stock'), ListPage::date((string) $hint['arrived']), ListPage::date((string) $hint['ordered']))
                    /* translators: %s: arrival date */
                    : sprintf(__('Arrival date %s lies in the future', 'taxmod-stock'), ListPage::date((string) $hint['arrived'])),
                default => '',
            };

            if ($text !== '') {
                $lines .= '<br><span class="taxmod-stock-plausibility taxmod-error" title="' . esc_attr__('Plausibility hint: please check, nothing is blocked.', 'taxmod-stock') . '">⚠ ' . esc_html($text) . '</span>';
            }
        }

        return $lines;
    }

    /** A number in its base unit with the prefix that reads best — 1.0E-7 F as «100 nF». */
    private static function inUnit(float $base, string $symbol): string
    {
        $prefixes = [1e9 => 'G', 1e6 => 'M', 1e3 => 'k', 1.0 => '', 1e-3 => 'm', 1e-6 => 'µ', 1e-9 => 'n', 1e-12 => 'p'];

        foreach ([1e9, 1e6, 1e3, 1.0, 1e-3, 1e-6, 1e-9, 1e-12] as $factor) {
            if (abs($base) >= $factor * 0.9995 || $factor === 1e-12) {
                return ListPage::number($base / $factor) . "\u{00A0}" . $prefixes[$factor] . $symbol;
            }
        }

        return ListPage::number($base) . "\u{00A0}" . $symbol;
    }

    /** @param bool $every F46: every purchase of the order, each with its own status (the view «Alle») */
    private function details(InboundOrder $order, InboundStage $stage, string $tab, bool $open, bool $every = false): string
    {
        if ($stage === InboundStage::Arrived && ! $every) {
            $pick = implode(',', array_filter(array_map('absint', explode(',', sanitize_text_field(wp_unslash((string) ($_GET['pick'] ?? '')))))));

            return '<div class="taxmod-stock-positions" id="taxmod-stock-positions-' . esc_attr((string) $order->id) . '" data-order="' . esc_attr((string) $order->id) . '" data-back="' . esc_attr(self::BACK) . '" data-stage="' . esc_attr($stage->value) . '"' . ($pick === '' ? '' : ' data-pick="' . esc_attr($pick) . '"') . '></div>';
        }

        $labels    = $this->inbound->stock()->labels('purchase');
        $s         = $this->inbound->stock()->structure();
        // D-1411: a tab shows the purchases that stand in it.
        $lines     = array_map('intval', $this->inbound->stock()->table('order')->all($order->id, $s->field('order_lines')));
        $purchases = $every ? $lines : $order->purchasesIn($stage, $lines);
        $done      = ! $every && in_array($stage, [InboundStage::Booked, InboundStage::Archived], true);
        $merged    = ! $every && $purchases !== [] && in_array($stage, [InboundStage::Ordered, InboundStage::Shipped], true);
        $rows      = '';
        $table     = $this->inbound->stock()->table('purchase');
        $parts     = [];

        foreach ($merged ? [] : $purchases as $purchase) {
            foreach (['purchase_unit_price', 'purchase_total_price'] as $key) {
                if ($s->hasField($key)) {
                    $parts[] = (int) $table->first((int) $purchase, $s->field($key));
                }
            }
        }

        // Only this order's amounts: the whole amounts node is every price of the installation (Stefan 2026-11-02: «Versendet» slow).
        $money     = $this->inbound->stock()->recordsOf('money', array_values(array_filter($parts)));
        $amountOf  = static function (?string $part) use ($money, $s): ?float {
            $amount = $part === null || $part === '' ? null : $money->first((int) $part, $s->field('money_amount'));

            return $amount === null || $amount === '' ? null : (float) $amount;
        };
        $shown     = static fn (?float $amount): string => $amount === null ? '—' : ListPage::number($amount, 4);

        $stock   = $this->inbound->stock();
        $closing = $stock->canCloseWithoutStock();
        $booked  = $stock->receivedAmong(array_map('intval', $purchases));
        $fetchable = array_fill_keys($this->fetchable($order), true);
        // His wish 2026-11-09 (INF-116): «um zu entscheiden ob etwas angekommen ist ist das wenig info» — the picture (D-1204),
        // and what the purchase already says, read from the one table of this order's purchases (CD-7).
        $ids      = $merged ? [] : array_map('intval', $purchases);
        // D-1264, «Bild übernehmen»: offered where the purchase has a picture its material does not hold yet — one read for both.
        $models   = array_filter(array_combine($ids, array_map(static fn (int $p): int => (int) $table->first($p, $s->field('purchase_model')), $ids)) ?: []);
        // Stefan 2026-12-28 «bilder sollten in der ersten spalte der zeile sein und nicht oben gesammelt»: each row's picture in its own
        // leading column (12.12.: empty without one, all aligned) — the purchase's own, else its material's (the chosen one, else
        // the one its lot went in as), linked to that material; one read for all.
        $images   = ListPage::showsImages();
        $ledger   = $images && $ids !== [] ? ($this->ledger ??= $stock->ledger()) : null;
        $things   = [];

        foreach ($ledger === null ? [] : $ids as $id) {
            $thing = $models[$id] ?? 0;

            foreach ($thing > 0 ? [] : $this->inbound->lotsOf($id) as $lot) {
                $thing = (int) ($ledger->thingOf($lot) ?? 0);

                if ($thing > 0) {
                    break;
                }
            }

            $thing > 0 && $things[$id] = $thing;
        }

        $titles   = $images ? $stock->titleImages(array_values(array_unique([...$ids, ...array_values($things)]))) : [];
        $thumbs   = $images ? ListPage::thumbnails(array_map(static fn (int $p): int => ($titles[$p] ?? 0) ?: ($titles[$things[$p] ?? 0] ?? 0), array_combine($ids, $ids) ?: [])) : [];
        $pictures = [];

        foreach ($thumbs as $id => $img) {
            $pictures[$id] = $img === '' || ! isset($things[$id]) ? $img
                : '<a class="taxmod-stock-material-pictures" href="' . esc_url(StockPage::thingUrl($things[$id], 'daten')) . '" title="' . esc_attr(sprintf(/* translators: %d: material id */ __('Open material #%d', 'taxmod-stock'), $things[$id])) . '">' . $img . '</a>';
        }

        $held     = $stock->picturesOf([...$ids, ...array_values($models)]);

        // D-1291, his word 2026-11-09 «auch fehlt die einheit (€)»: the prices as the modeller words them, with their unit.
        $words = $stock->fieldWords($ids, ['purchase_unit_price', 'purchase_total_price']);
        // D-1375: a unit price far above the last purchase of the same material is marked, before anything is booked.
        $warned = $done || $merged ? [] : $this->inbound->priceWarnings($ids);
        // Stage 2.0 item B2 (provisional): what looks implausible, as a hint beside the name — before anything is booked.
        $hinted = $done || $merged ? [] : $this->inbound->plausibilityHints($ids);

        foreach ($merged ? [] : $purchases as $purchase) {
            $purchase = (int) $purchase;
            $reason   = $closing ? $stock->notStockedReason($purchase) : '';
            // D-1060: private purchases are marked here, before anything arrives; a marked one can always be taken back.
            $button   = match (true) {
                ! $closing || isset($booked[$purchase]) => '',
                $reason !== ''                          => ' <em>(' . esc_html($reason) . ')</em> ' . $this->purchaseButton($order->id, $purchase, 'unprivate', __('Undo', 'taxmod-stock'), $tab),
                default                                 => ' ' . $this->purchaseButton($order->id, $purchase, 'private', __('Private', 'taxmod-stock'), $tab),
            };
            // D-1638: each purchase of a done order back under «Angekommen» on its own — a booked one out of stock first.
            if ($done && (isset($booked[$purchase]) || isset($fetchable[$purchase]))) {
                $button .= ' ' . $this->purchaseButton($order->id, $purchase, 'fetch', __('Back to goods in', 'taxmod-stock'), $tab, isset($booked[$purchase])
                    ? __('The stock lot of this order item is deleted with its booking, the order item is back under «Arrived». If some of it has been consumed, this is refused. Continue?', 'taxmod-stock')
                    : '');
            }

            $picture = PurchasePictures::titleOf($held[$purchase] ?? null);

            if ($picture > 0 && isset($models[$purchase]) && ! PurchasePictures::holds($held[$models[$purchase]] ?? ['title' => null, 'pictures' => []], $picture)) {
                $button .= ' ' . $this->purchaseButton($order->id, $purchase, 'take_picture', __('Take over image', 'taxmod-stock'), $tab);
            }

            $count = (float) ($table->first($purchase, $s->field('purchase_quantity')) ?? 0);
            $each  = $amountOf($table->first($purchase, $s->field('purchase_unit_price')));
            $total = $s->hasField('purchase_total_price') ? $amountOf($table->first($purchase, $s->field('purchase_total_price'))) : null;
            $total ??= $each === null || $count <= 0.0 ? null : $each * $count;
            // Stefan 30.12. («Bild, Material, Lieferantenlink und dann Lagerort»): where it went in its own columns at every stage —
            // the material linked (the chosen one before booking), the item's own words as the link to the supplier, the place;
            // empty while nothing is assigned or booked. The order's number stands in the head, not in each row.
            $went  = $this->inbound->lotsOf($purchase) === [] ? null : $this->whereItWent($purchase);
            $chose = $went === null && isset($models[$purchase]) ? \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($models[$purchase], 'daten'), $stock->things()->word($models[$purchase])) : '';
            // D-1310: a link to one purchase jumps to its row.
            $rows .= '<tr id="taxmod-stock-purchase-' . esc_attr((string) $purchase) . '"><th scope="row" class="check-column"></th>' . ($images ? '<td>' . ($pictures[$purchase] ?? '') . '</td>' : '')
                . '<td>' . ($went['material'] ?? $chose) . '</td>'
                . '<td class="taxmod-normal-wrap">' . $this->purchaseCell($table, $order->id, $purchase, (string) ($labels[$purchase] ?? '')) . self::plausibilityHints($hinted[$purchase] ?? []) . '</td>'
                . '<td>' . ($went['place'] ?? '') . '</td>'
                . ($done ? '<td>' . ($went['date'] ?? '') . '</td>' : '')
                . ($every ? '<td>' . $this->statusCell($order, $purchase, $stage) . '</td>' : '')
                . '<td class="taxmod-right">' . esc_html($count > 0.0 ? ListPage::number($count) : '—') . '</td>'
                . '<td class="taxmod-right">' . esc_html($words['purchase_unit_price'][$purchase] ?? $shown($each)) . self::priceWarning($warned[$purchase] ?? null) . '</td>'
                . '<td class="taxmod-right">' . esc_html($words['purchase_total_price'][$purchase] ?? $shown($total)) . '</td>'
                . '<td class="taxmod-right taxmod-nowrap">' . $button . '</td></tr>';
        }

        // His wish 2026-11-01: «wissen wir doch schon anzahl und preis und sowas können wir das nicht schöner anzeigen».
        $columns = array_merge(
            $images && ! $merged ? [[__('Image', 'taxmod-stock'), '52px']] : [],
            [[__('Material', 'taxmod-stock'), '14em'], [__('Order item', 'taxmod-stock')], [__('Storage place', 'taxmod-stock'), '12em']],
            $done ? [[__('Booked in on', 'taxmod-stock'), '8em']] : [],
            $every ? [[__('Status', 'taxmod-stock'), '8em']] : [],
            [[__('Quantity', 'taxmod-stock'), '5em'], [__('Price per piece', 'taxmod-stock'), '7em'], [__('Total', 'taxmod-stock'), '7em']]
        );
        // His choice 2026-11-09 (INF-116): «Material schon am Kauf wählen» — the receipt's own choosing, before anything arrives;
        // it keeps the choice and books nothing. His word 2026-11-16 «eine bitte nur mit beiden funktionen»: then it is the one table.
        $html = '<h4 class="taxmod-space-below-0-3em">' . esc_html__('Order items', 'taxmod-stock') . '</h4>'
            . ($merged ? '<div class="taxmod-stock-positions" data-order="' . esc_attr((string) $order->id) . '" data-back="' . esc_attr(self::BACK) . '" data-assign="1" data-stage="' . esc_attr($stage->value) . '"></div>' : \Taxmod\WordPress\Admin\Bar::list('') . \Taxmod\WordPress\Admin\Table::list($columns, $rows)); // G17 (Stefan 21.12.): under the one bar

        $html .= $this->events($order);

        if (! in_array($stage, [InboundStage::Booked, InboundStage::Archived], true)) {
            // D-1009: every step can be taken back — a number added by mistake comes off here.
            foreach ($order->tracking as $number) {
                $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-flush taxmod-space-below-0-3em">'
                    . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="op" value="untrack">'
                    . '<input type="hidden" name="order" value="' . esc_attr((string) $order->id) . '"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">' . $this->stay()
                    . '<input type="hidden" name="number" value="' . esc_attr($number) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
                    . '<code>' . esc_html($number) . '</code> ' . ListPage::iconButton('trash', __('Remove', 'taxmod-stock')) . '</form>';
            }

        }

        return $html;
    }

    /**
     * F46: a purchase's own stage, linked to the view of the order in that stage, where its work is done (an order without
     * purchase statuses gives every purchase its own stage).
     */
    private function statusCell(InboundOrder $order, int $purchase, InboundStage $stage): string
    {
        $own = ($order->purchases[$purchase] ?? null)?->stage() ?? $stage;

        return \Taxmod\WordPress\Admin\Link::to(self::url(['tab' => $own->value, 'order' => $order->id]) . '#taxmod-stock-purchase-' . $purchase, self::stageName($own));
    }

    /**
     * F46 (D-1329 «wie bei Bestand»): the search over every order not archived — order number, supplier, tracking number — with
     * the camera; it lands under «Alle», a single hit opens its order.
     */
    public static function orderSearch(string $value, string $placeholder = ''): string
    {
        return ListPage::searchBox('taxmod-stock-order-search', $value, $placeholder === '' ? __('Find next order …', 'taxmod-stock') : $placeholder,
            ['page' => self::PAGE, 'tab' => self::ALL], __('Search', 'taxmod-stock'));
    }

    /**
     * The open purchases of a history order (D-1008) that «Zurück in Wareneingang» can bring forward (D-1638).
     *
     * @return list<int>
     */
    private function fetchable(InboundOrder $order): array
    {
        if (! $this->inbound->stock()->inboundArchive(current_time('Y-m-d'))->isHistory($order->orderedOn)) {
            return [];
        }

        return array_keys(array_filter($order->purchases, static fn (PurchaseStatus $p): bool => $p->isOpen()));
    }

    private function purchaseButton(int $order, int $purchase, string $op, string $label, string $tab, string $confirm = ''): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline"'
            . ($confirm === '' ? '' : ListPage::confirm($confirm)) . '>'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="op" value="' . esc_attr($op) . '">'
            . '<input type="hidden" name="order" value="' . esc_attr((string) $order) . '"><input type="hidden" name="purchase" value="' . esc_attr((string) $purchase) . '">'
            . '<input type="hidden" name="tab" value="' . esc_attr($tab) . '">' . $this->stay() . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::iconButton(self::ICONS[$op] ?? 'admin-generic', $label) . '</form>';
    }

    /** The carrier's last events per tracking number, newest first. */
    private function events(InboundOrder $order): string
    {
        $html = '';

        foreach ($order->tracking as $number) {
            $answer = $this->inbound->trackingAnswer($number);
            $events = is_array($answer) && is_array($answer['events'] ?? null) ? array_slice($answer['events'], 0, self::EVENTS) : [];

            if ($events === []) {
                continue;
            }

            $html .= '<h4 class="taxmod-space-below-0-3em">' . esc_html((string) ($answer['carrier'] ?? '')) . ' <code>' . esc_html($number) . '</code></h4><ul class="taxmod-flush-top">';

            foreach ($events as $event) {
                $html .= '<li>' . esc_html(trim(substr((string) ($event['at'] ?? ''), 0, 16) . ' · ' . (string) ($event['description'] ?? $event['status'] ?? '')
                    . (($event['place'] ?? '') === '' ? '' : ' · ' . (string) $event['place']), ' ·')) . '</li>';
            }

            $html .= '</ul>';
        }

        return $html;
    }

    /** @param list<string> $tracking */
    private function matches(string $search, string $label, string $about, array $tracking): bool
    {
        $haystack = $label . ' ' . $about . ' ' . implode(' ', $tracking);

        // D-1357: every word must match, each by the one rule with «*».
        foreach (preg_split('/\s+/', trim($search)) ?: [] as $word) {
            if ($word !== '' && ! Wildcard::matches($haystack, $word)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $result the modeller's answer; `mixed`: it nests */
    private function applied(array $result): string
    {
        $applied = count((array) ($result['applied'] ?? []));

        return $applied === 0
            ? __('Nothing to change.', 'taxmod-stock')
            /* translators: %d: number of changes the modeller applied */
            : sprintf(__('Saved: %d changes in one step.', 'taxmod-stock'), $applied);
    }

    /**
     * Stefan 28.12.2026: «Abgeschlossen › Archiv» holds the finished and the archived demands too — demands whose positions all went
     * on into shopping lists; their lists stay on the purchasing page, linked here with their counts.
     */
    private static function demandArchive(): string
    {
        if (! current_user_can(StockRights::PURCHASE)) {
            return '';
        }

        $counts = PurchasePage::stageCounts();
        $links  = [];

        foreach (['beendet' => __('Finished demands', 'taxmod-stock'), 'archiviert' => __('Archived demands', 'taxmod-stock')] as $tab => $label) {
            $links[] = \Taxmod\WordPress\Admin\Link::to(PurchasePage::url(['tab' => $tab]), $label . ' (' . (int) ($counts[$tab] ?? 0) . ')');
        }

        return '<p class="description">' . implode(' · ', $links) . '</p>';
    }

    private static function stageName(InboundStage $stage): string
    {
        return match ($stage) {
            InboundStage::Ordered => __('Ordered', 'taxmod-stock'),
            InboundStage::Shipped => __('In transit', 'taxmod-stock'),
            InboundStage::Arrived => __('Arrived', 'taxmod-stock'),
            InboundStage::Booked  => __('Booked in', 'taxmod-stock'),
            InboundStage::Archived => __('Archived', 'taxmod-stock'),
            InboundStage::None    => __('Draft/cancelled', 'taxmod-stock'),
        };
    }

    /** The carrier modules' stages (announced, shipped, delivered, problem), alike for DHL and GLS. */
    private function carrierStageName(string $stage): string
    {
        return match ($stage) {
            'announced' => __('announced', 'taxmod-stock'),
            'shipped'   => __('in transit', 'taxmod-stock'),
            'delivered' => __('delivered', 'taxmod-stock'),
            'problem'   => __('Problem', 'taxmod-stock'),
            default     => $stage,
        };
    }


}
