<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\Tiles;
use TaxmodStock\Core\InboundOrder;
use TaxmodStock\Core\InboundStage;
use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\InboundService;

/**
 * The entry of the stock interface, «Logistik» in the Taxmod menu (D-1029, D-1053): what is due, as tiles with a count, each
 * opening the list behind it. Starter tiles only; own selections come with the cockpit of design section 6.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1053
 */
final class CockpitPage
{
    public const PAGE = Pages::COCKPIT;

    public function __construct(private readonly InboundService $inbound = new InboundService())
    {
    }

    /** The query key naming the area (and, below it, the group) whose overview the page shows instead of the cockpit (D-1128). */
    public const AREA  = 'area';
    public const GROUP = 'group';

    /** Filter `(string $html, string $area): string` — the process bar a module draws atop an area's overview (D-1258). */
    public const PROCESS_BAR = 'taxmod_logistics_process_bar';

    /**
     * Filter `(list<array{0: string, 1: int|null, 2: string, 3?: list<string>, 4?: bool}> $tiles): list<…>` — tiles a module
     * adds to «what is due»: label, count, link, lines, red. Notices of other plugins are hidden on these pages (design 7.3), so a
     * module's warning that needs him (Taxmod Mail: mails no reader understood, 2026-12-18) stands here instead.
     */
    public const DUE_TILES = 'taxmod_logistics_due_tiles';

    /**
     * Filter `(string $html, string $area): string` — Stefan 02.01.2027 («bei Entwicklung und Fertigung machen wir doch eine
     * Übersichtsseite»): a module's own overview of an area — what was opened and changed last, drawn with the modeller's picture
     * cards and stage lanes (`Tiles::pictures()`, `Tiles::lanes()`). Given, it stands in place of the area's bar and tiles.
     */
    public const AREA_BOARD = 'taxmod_logistics_area_board';

    /** How many of the last created records a tile names (D-1134: «od er5»). */
    private const LATEST = 5;

    public function render(): string
    {
        // W1-06: the findings of the last check of the bookings open behind the tile «Konsistenz».
        if (isset($_GET[ConsistencyPage::VIEW])) {
            return (new ConsistencyPage())->render();
        }

        // Stage 1.6: the tidy-up list (doubles, incomplete) behind its own link.
        if (isset($_GET[TidyPage::VIEW])) {
            return (new TidyPage())->render();
        }

        // Stage 1.7: the scan page for the phone and the hand scanner — since 2026-12-28 reached from the head's scan field.
        if (isset($_GET[UnderwayPage::VIEW])) {
            return (new UnderwayPage())->render();
        }

        if (isset($_GET[ScanPage::VIEW])) {
            return (new ScanPage())->render();
        }

        $area  = self::areaKey(sanitize_key((string) ($_GET[self::AREA] ?? '')));
        $group = sanitize_text_field(wp_unslash((string) ($_GET[self::GROUP] ?? '')));
        $found = $area === '' || $area === 'cockpit' ? null : self::areaOf($area);

        // e2e 12.12.: the head reads «Logistik › Cockpit» like the menu line, not «Logistik › Logistik».
        $title = $found === null ? __('Cockpit', 'taxmod-stock') : $found['label'] . ($group === '' ? '' : ' › ' . str_replace('/', ' › ', $group));
        $html  = '';

        try {
            // *The cockpit adds the key figures chosen on any node of the model (D-1149); an overview keeps to its items.*
            // D-1241: the period (D-1167) stands below what is due, on the same page; it is no longer an item of its own.
            $html .= $found === null
                ? '<p class="taxmod-stock-scan-open">' . UnderwayPage::button() . '</p>' . $this->tiles($this->dueTiles()) . $this->slowPagesTile() . Tiles::metricsGrid()
                    . Screen::title(__('Period', 'taxmod-stock'), 'taxmod-tiles-heading', PeriodPage::ANCHOR)
                    . (new PeriodPage($this->inbound->stock()))->render()
                // F46, Stefan 18.12.: «Wareneingang» is its process bar and the search over every order, no tiles.
                // Stefan 28.12.2026: «Einkauf & Wareneingang» is one area with one bar; its overview keeps the order search.
                // Stefan 30.12.2026 (screenshot «Einkauf»: three tiles without a count): every overview of the area — its groups
                // «Einkauf», «Abgeschlossen» too — is the one bar and the search over every order, «auf allen 3 Seiten gleich».
                : ($this->board($found['key'], $group) ?: $this->processBar($found['key'], $group) . ($found['key'] === 'purchasing' ? InboundPage::orderSearch('', __('Order, supplier, tracking number …', 'taxmod-stock')) : $this->tiles($this->overviewTiles($found, $group)))
                    // D-1385, his correction 2026-11-15: the material search on the page «Bestand» opens, below its tiles;
                    // D-1472: «Stammdaten» holds the material now, so its page carries the same search.
                    . (in_array($found['key'], ['stock', 'masterdata'], true) && $group === '' ? MaterialPicker::page($found['key'] === 'stock') : ''));
        } catch (StockError $e) {
            $html .= '<div class="notice notice-error"><p>' . esc_html(Messages::of($e)) . '</p></div>';
        }

        // D-1373: the page in the modeller's template.
        return Screen::settings($title, '', '', $html, (string) TAXMOD_STOCK_VERSION);
    }

    /** Stefan 02.01.2027: a module's own overview of the area ({@see self::AREA_BOARD}); empty leaves the bar and the tiles. */
    private function board(string $area, string $group): string
    {
        return $group === '' ? (string) apply_filters(self::AREA_BOARD, '', $area) : '';
    }

    /**
     * D-1258, his word «auf den hauptseiten mit den tiles sollte als erstes die prozess kette stehen also für we und für wa»:
     * an area's overview opens with the bar of its process. The goods receipt draws its own; another area's comes from the
     * module that owns its stages, through the filter {@see self::PROCESS_BAR} (the Warenausgang from the sales module).
     */
    private function processBar(string $area, string $group): string
    {
        if ($group !== '' && $area !== 'purchasing') {
            return '';
        }

        if ($area === 'purchasing') {
            // D-1303: a module may add its own line below, the production's receipt line.
            return (string) apply_filters(self::PROCESS_BAR, PurchaseProcess::bar('', null, $this->stageCounts()), $area);
        }

        return (string) apply_filters(self::PROCESS_BAR, '', $area);
    }

    /**
     * The goods in's orders per stage, `test` and `all`, as the cockpit keeps them (D-1738) — for the one purchasing bar.
     *
     * @return array<string, int>
     */
    public static function inboundCounts(): array
    {
        try {
            return (new self())->stageCounts();
        } catch (StockError) {
            return [];
        }
    }

    /** Stefan 28.12.2026: the area «Wareneingang» went into «Einkauf & Wareneingang»; an old address opens that. */
    public static function areaKey(string $area): string
    {
        return $area === 'inbound' ? 'purchasing' : $area;
    }

    /** The address of an area's overview, or of a group inside it (`$group` = its path, joined by «/»). */
    public static function overviewUrl(string $area, string $group = ''): string
    {
        return add_query_arg(array_filter(['page' => self::PAGE, self::AREA => $area, self::GROUP => $group]), admin_url('admin.php'));
    }

    /** @return array{key: string, label: string, items: list<array<string, mixed>>}|null */
    private static function areaOf(string $key): ?array
    {
        foreach (LogisticsShell::navigation()->areas() as $area) {
            if ($area['key'] === $key) {
                return $area;
            }
        }

        return null;
    }

    /**
     * D-1128, his word «auf dem hauptknoten eine übersicht … mit abstprung»: one tile per item of the area or group, a group
     * below it as one tile opening its own overview; a count where the list behind it has one.
     *
     * @param array{key: string, label: string, items: list<array<string, mixed>>} $area
     * @return list<array{0: string, 1: int|null, 2: string}>
     */
    private function overviewTiles(array $area, string $group): array
    {
        $depth  = $group === '' ? 0 : count(explode('/', $group));
        $counts = $area['key'] === 'purchasing' ? $this->stageCounts() : [];
        $tiles  = [];
        $seen   = [];

        foreach ($area['items'] as $item) {
            $path = array_values((array) ($item['path'] ?? []));

            if ($depth > 0 && implode('/', array_slice($path, 0, $depth)) !== $group) {
                continue;
            }

            if (count($path) > $depth) {
                $sub = implode('/', array_slice($path, 0, $depth + 1));

                if (! isset($seen[$sub])) {
                    $seen[$sub] = true;
                    $tiles[]    = [$path[$depth], null, self::overviewUrl($area['key'], $sub)];
                }
                continue;
            }

            [$count, $latest] = $this->recordsOf((string) $item['key']) ?? [$counts[(string) $item['tab']] ?? null, []];
            $tiles[]          = [(string) $item['label'], $count, LogisticsShell::url($item), $latest];
        }

        return $tiles;
    }

    /**
     * D-1134, his word «anzahl paltzarten zuletzt ersteltl ? plätze im layoout zuletzt erstellten 3 plätze ? … od er5»:
     * how many records an item lists and the last ones created (record ids rise, so the largest are the newest).
     *
     * @return array{0: int, 1: list<string>}|null null for an item that lists no records of its own
     */
    private function recordsOf(string $item): ?array
    {
        $names = match ($item) {
            'place-types' => $this->inbound->stock()->placeTypes()->names(),
            'structure'   => $this->inbound->stock()->places(),
            default       => null,
        };

        if ($names === null) {
            return null;
        }

        krsort($names);

        return [count($names), array_values(array_slice($names, 0, self::LATEST, true))];
    }

    /**
     * Kept by the modeller until a record changes (D-1198); the day is part of what is counted, because the archive moves
     * with it.
     *
     * @return array<string, int> orders per inbound stage, by the stage's tab
     */
    private function stageCounts(): array
    {
        // D-1738 (Stefan 09.12. «leere seite 4,5 sekunden»): kept until an order, a purchase or the book changes, not until any record
        // anywhere is written. The hour stands for what no node records — a carrier's answer, a test rule at the material — as the
        // hour's lifetime did before; the archive's days are a setting.
        $s     = $this->inbound->stock()->structure();
        $nodes = array_map(static fn (string $key): int => $s->hasNode($key) ? $s->node($key) : 0, ['order', 'purchase', 'lot', 'line', 'transaction', 'lager']);

        return method_exists(Tiles::class, 'cachedCountsOf')
            ? Tiles::cachedCountsOf($nodes, 'stock.inbound.stages.' . TAXMOD_STOCK_VERSION . '.' . current_time('Y-m-d H') . '.' . $this->inbound->stock()->inboundArchiveDays(), fn (): array => $this->countStages())
            : Tiles::cachedCounts(Tiles::MODEL, 'stock.inbound.stages.' . current_time('Y-m-d'), fn (): array => $this->countStages());
    }

    /** @return array<string, int> */
    private function countStages(): array
    {
        $map    = $this->inbound->stageMap(current_time('Y-m-d'));
        $counts = array_count_values(array_merge([], ...array_values(array_map(static fn (array $at): array => array_map(static fn (InboundStage $st): string => $st->value, $at[1]), $map))));
        // F46: «Alle» counts the orders not archived, each once.
        $counts['all'] = count(array_filter($map, static fn (array $at): bool => $at[0] !== InboundStage::Archived));

        // Stefan 2026-12-24 «Lieferungen, die zu lange brauchen … getrennt nach Ein- und Ausgang»: the orders the list marks
        // «overdue» (InboundOrder::ORDERED_DAYS / SHIPPED_DAYS), read only among those still on their way.
        $today   = current_time('Y-m-d');
        $s       = $this->inbound->stock()->structure();
        $archive = $this->inbound->stock()->inboundArchive($today);
        $waiting = array_keys(array_filter($map, static fn (array $at): bool => in_array($at[0], [InboundStage::Ordered, InboundStage::Shipped], true)));
        $counts['overdue'] = count(array_filter($this->inbound->ordersOf($waiting), static fn (InboundOrder $order): bool => $order->overdue($s, $today, $archive)));

        if ($this->inbound->tests()->isConfigured()) {
            $counts['test'] = $this->inbound->toTestCount();
        }

        return $counts;
    }

    /** @return list<array{0: string, 1: int|null, 2: string, 3?: list<string>, 4?: bool}> */
    private function dueTiles(): array
    {
        $counts = $this->stageCounts();
        $tiles  = [
            [__('Arrived, book in', 'taxmod-stock'), $counts[InboundStage::Arrived->value] ?? 0, InboundPage::url(['tab' => InboundStage::Arrived->value])],
            [__('In transit', 'taxmod-stock'), $counts[InboundStage::Shipped->value] ?? 0, InboundPage::url(['tab' => InboundStage::Shipped->value])],
            [__('Ordered, not shipped', 'taxmod-stock'), $counts[InboundStage::Ordered->value] ?? 0, InboundPage::url(['tab' => InboundStage::Ordered->value])],
        ];

        if (isset($counts['test'])) {
            $tiles[] = [__('Test', 'taxmod-stock'), $counts['test'], InboundPage::url(['tab' => 'test'])];
        }

        if (($counts['overdue'] ?? 0) > 0) {
            $tiles[] = [__('Inbound overdue', 'taxmod-stock'), $counts['overdue'], InboundPage::url(['tab' => 'all', 'filter' => 'overdue']),
                [sprintf(/* translators: 1: days without shipping, 2: days without arrival */ __('Not shipped after %1$d days or not arrived after %2$d days', 'taxmod-stock'), InboundOrder::ORDERED_DAYS, InboundOrder::SHIPPED_DAYS)], true];
        }

        $tiles = [...$tiles, $this->consistencyTile()];
        $added = apply_filters(self::DUE_TILES, []);

        // A module's tile is taken only in the shape the grid draws; anything else is left out rather than breaking the page.
        foreach (is_array($added) ? $added : [] as $tile) {
            if (self::fits($tile)) {
                $tiles[] = $tile;
            }
        }

        return $tiles;
    }

    /** Whether a module's tile has the shape {@see self::tiles()} draws: label, count or null, address, lines of text, red. */
    private static function fits(mixed $tile): bool
    {
        if (! is_array($tile) || ! is_string($tile[0] ?? null) || ! is_string($tile[2] ?? null) || ! (is_int($tile[1] ?? null) || (array_key_exists(1, $tile) && $tile[1] === null))) {
            return false;
        }

        $lines = $tile[3] ?? [];

        return is_array($lines) && array_is_list($lines) && array_filter($lines, 'is_string') === $lines && (! array_key_exists(4, $tile) || is_bool($tile[4]));
    }

    /**
     * W1-06 (Idealbild P0 «Datenqualität»): the findings of the last check of the bookings, red while there are any; read from
     * the kept answer, never checked in the page view.
     *
     * @return array{0: string, 1: int|null, 2: string, 3: list<string>, 4: bool}
     */
    private function consistencyTile(): array
    {
        \TaxmodStock\WordPress\ConsistencyWatch::catchUp();
        $last  = \TaxmodStock\WordPress\ConsistencyWatch::last();
        $total = \TaxmodStock\WordPress\ConsistencyWatch::total();
        $line  = match (true) {
            isset($last['error']) => __('Check failed', 'taxmod-stock'),
            $total === null       => __('Not checked yet', 'taxmod-stock'),
            $total === 0          => sprintf(/* translators: %s: when */ __('All consistent · checked %s', 'taxmod-stock'), ListPage::date((int) ($last['at'] ?? 0), true)),
            default               => sprintf(/* translators: %s: when */ __('Checked %s', 'taxmod-stock'), ListPage::date((int) ($last['at'] ?? 0), true)),
        };

        return [__('Consistency', 'taxmod-stock'), $total, ConsistencyPage::url(), [$line], $total !== 0];
    }

    /** How many slow pages the tile names. */
    private const SLOW_LINES = 5;

    /**
     * D-1692: «Langsame Seiten (7 Tage)» — the pages whose median of the last seven days breaks its target: page, median, target,
     * calls. The modeller judges them from its page times; against an older modeller the tile is left out.
     */
    private function slowPagesTile(): string
    {
        if (! method_exists(\Taxmod\WordPress\Admin\PageTimesLog::class, 'slowPages')) {
            return '';
        }

        $slow  = \Taxmod\WordPress\Admin\PageTimesLog::slowPages();
        $lines = array_map(static fn (array $page): string => sprintf(
            /* translators: 1: page, 2: median ms, 3: target ms, 4: calls */
            __('%1$s: %2$s ms (target %3$s) · %4$s×', 'taxmod-stock'),
            self::slowPageName((string) $page['page']),
            ListPage::number($page['median_ms'], 0),
            ListPage::number($page['target_ms'], 0),
            ListPage::number($page['calls'], 0)
        ), array_slice($slow, 0, self::SLOW_LINES));

        return Tiles::grid([Tiles::counted(__('Slow pages (7 days)', 'taxmod-stock'), count($slow), '', $lines, $slow !== [])]);
    }

    /**
     * Nacht-Review 12.12. (Abschnitt 3, «action:taxmod_node:save_record»): what was measured (`page/tab:area`, `action:name:do`,
     * {@see \Taxmod\WordPress\Admin\PageTimesLog::subject()}) worded as the menu says it; an unknown one keeps its words, without the signs.
     */
    private static function slowPageName(string $subject): string
    {
        if (str_starts_with($subject, 'action:')) {
            [, $action, $do] = explode(':', $subject) + ['', '', ''];
            $forms = [
                'taxmod_node'                => __('Record form', 'taxmod-stock'),
                StockPage::ACTION            => __('Book stock', 'taxmod-stock'),
                InboundPage::ACTION          => __('Goods in', 'taxmod-stock'),
                PurchasePage::ACTION         => __('Purchasing', 'taxmod-stock'),
                ContactsPage::ACTION         => __('Contacts', 'taxmod-stock'),
                ChoiceListsPage::ACTION      => __('Choice lists', 'taxmod-stock'),
                SettingsPage::ACTION         => __('Basic settings', 'taxmod-stock'),
                ConsistencyPage::ACTION      => __('Consistency', 'taxmod-stock'),
            ];
            $steps = [
                'save_record'        => __('Save record', 'taxmod-stock'),
                'save_record_anyway' => __('Save record anyway', 'taxmod-stock'),
                'add_record'         => __('Create record', 'taxmod-stock'),
                'filter_records'     => __('Filter records', 'taxmod-stock'),
            ];
            $form  = $forms[$action] ?? ucfirst(str_replace(['taxmod_', '_'], ['', ' '], $action));

            if (isset($steps[$do])) {
                return $steps[$do];
            }

            return $do === ''
                ? sprintf(/* translators: %s: the form or module */ __('Action «%s»', 'taxmod-stock'), $form)
                : sprintf(/* translators: 1: the form or module, 2: what it was sent for */ __('Action «%1$s»: %2$s', 'taxmod-stock'), $form, str_replace('_', ' ', $do));
        }

        [$path, $area] = explode(':', $subject, 2) + ['', ''];
        [$page, $tab]  = explode('/', $path, 2) + ['', ''];

        foreach (LogisticsShell::navigation()->areas() as $one) {
            // An area's overview is the cockpit page with `area`.
            if ($page === self::PAGE && $area !== '' && $one['key'] === $area) {
                return (string) $one['label'];
            }

            foreach ($area !== '' ? [] : $one['items'] as $item) {
                if ($item['page'] === $page && (string) $item['tab'] === $tab && ($item['module'] ?? '') === '') {
                    return $one['label'] === $item['label'] ? (string) $item['label'] : $one['label'] . ' › ' . $item['label'];
                }
            }
        }

        return $subject;
    }

    /**
     * The modeller's shared tiles (D-1149): a count of 0 is the shrunk empty tile, the last created stand as lines.
     *
     * @param list<array{0: string, 1: int|null, 2: string, 3?: list<string>, 4?: bool}> $tiles label, count (null: none), address, last created or (with 4) own lines, red
     */
    private function tiles(array $tiles): string
    {
        $shared = [];

        foreach ($tiles as $tile) {
            [$label, $count, $url] = $tile;
            $latest                = $tile[3] ?? [];
            $shared[]              = isset($tile[4])
                ? Tiles::counted($label, $count, $url, $latest, $tile[4])
                : Tiles::counted($label, $count, $url, $latest === [] ? [] : [__('Last created:', 'taxmod-stock'), ...$latest]);
        }

        return Tiles::grid($shared);
    }
}
