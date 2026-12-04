<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\ListPage;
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

    /** How many of the last created records a tile names (D-1134: «od er5»). */
    private const LATEST = 5;

    public function render(): string
    {
        // W1-06: the findings of the last check of the bookings open behind the tile «Konsistenz».
        if (isset($_GET[ConsistencyPage::VIEW])) {
            return (new ConsistencyPage())->render();
        }

        $area  = sanitize_key((string) ($_GET[self::AREA] ?? ''));
        $group = sanitize_text_field(wp_unslash((string) ($_GET[self::GROUP] ?? '')));
        $found = $area === '' || $area === 'cockpit' ? null : self::areaOf($area);

        $title = $found === null ? __('Logistik', 'taxmod-stock') : $found['label'] . ($group === '' ? '' : ' › ' . str_replace('/', ' › ', $group));
        $html  = '';

        try {
            // *The cockpit adds the key figures chosen on any node of the model (D-1149); an overview keeps to its items.*
            // D-1241: the period (D-1167) stands below what is due, on the same page; it is no longer an item of its own.
            $html .= $found === null
                ? $this->tiles($this->dueTiles()) . $this->slowPagesTile() . Tiles::metricsGrid()
                    . '<h2 id="' . esc_attr(PeriodPage::ANCHOR) . '" class="taxmod-tiles-heading">' . esc_html__('Zeitraum', 'taxmod-stock') . '</h2>'
                    . (new PeriodPage($this->inbound->stock()))->render()
                : $this->processBar($found['key'], $group) . $this->tiles($this->overviewTiles($found, $group))
                    // D-1385, his correction 2026-11-15: the material search on the page «Bestand» opens, below its tiles;
                    // D-1472: «Stammdaten» holds the material now, so its page carries the same search.
                    . (in_array($found['key'], ['stock', 'masterdata'], true) && $group === '' ? MaterialPicker::page($found['key'] === 'stock') : '');
        } catch (StockError $e) {
            $html .= '<div class="notice notice-error"><p>' . esc_html(Messages::of($e)) . '</p></div>';
        }

        // D-1373: the page in the modeller's template.
        return ListPage::page($title, [], [['html' => $html]], (string) TAXMOD_STOCK_VERSION);
    }

    /**
     * D-1258, his word «auf den hauptseiten mit den tiles sollte als erstes die prozess kette stehen also für we und für wa»:
     * an area's overview opens with the bar of its process. The goods receipt draws its own; another area's comes from the
     * module that owns its stages, through the filter {@see self::PROCESS_BAR} (the Warenausgang from the sales module).
     */
    private function processBar(string $area, string $group): string
    {
        if ($group !== '') {
            return '';
        }

        if ($area === 'inbound') {
            $counts = $this->stageCounts();

            // D-1303: a module may add its own line below, the production's receipt line.
            return (string) apply_filters(self::PROCESS_BAR, InboundPage::processBar($counts, $counts['test'] ?? null, ''), $area);
        }

        return (string) apply_filters(self::PROCESS_BAR, '', $area);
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
        $counts = $area['key'] === 'inbound' ? $this->stageCounts() : [];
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
        return Tiles::cachedCounts(Tiles::MODEL, 'stock.inbound.stages.' . current_time('Y-m-d'), fn (): array => $this->countStages());
    }

    /** @return array<string, int> */
    private function countStages(): array
    {
        $s       = $this->inbound->stock()->structure();
        $archive = $this->inbound->stock()->inboundArchive(current_time('Y-m-d'));
        $counts  = array_count_values(array_merge([], ...array_values(array_map(static fn (InboundOrder $o): array => array_map(static fn (InboundStage $st): string => $st->value, $o->stages($s, $archive)), $this->inbound->orders()))));

        if ($this->inbound->tests()->isConfigured()) {
            $counts['test'] = count($this->inbound->lotsToTest());
        }

        return $counts;
    }

    /** @return list<array{0: string, 1: int|null, 2: string, 3?: list<string>, 4?: bool}> */
    private function dueTiles(): array
    {
        $counts = $this->stageCounts();
        $tiles  = [
            [__('Angekommen, einbuchen', 'taxmod-stock'), $counts[InboundStage::Arrived->value] ?? 0, InboundPage::url(['tab' => InboundStage::Arrived->value])],
            [__('Unterwegs', 'taxmod-stock'), $counts[InboundStage::Shipped->value] ?? 0, InboundPage::url(['tab' => InboundStage::Shipped->value])],
            [__('Bestellt, nicht versendet', 'taxmod-stock'), $counts[InboundStage::Ordered->value] ?? 0, InboundPage::url(['tab' => InboundStage::Ordered->value])],
        ];

        if (isset($counts['test'])) {
            $tiles[] = [__('Test', 'taxmod-stock'), $counts['test'], InboundPage::url(['tab' => 'test'])];
        }

        return [...$tiles, $this->consistencyTile()];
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
            isset($last['error']) => __('Prüfung fehlgeschlagen', 'taxmod-stock'),
            $total === null       => __('Noch nicht geprüft', 'taxmod-stock'),
            $total === 0          => sprintf(/* translators: %s: when */ __('Alles stimmig · geprüft %s', 'taxmod-stock'), ListPage::date((int) ($last['at'] ?? 0), true)),
            default               => sprintf(/* translators: %s: when */ __('Geprüft %s', 'taxmod-stock'), ListPage::date((int) ($last['at'] ?? 0), true)),
        };

        return [__('Konsistenz', 'taxmod-stock'), $total, ConsistencyPage::url(), [$line], $total !== 0];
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
            __('%1$s: %2$s ms (Ziel %3$s) · %4$s×', 'taxmod-stock'),
            $page['page'],
            ListPage::number($page['median_ms'], 0),
            ListPage::number($page['target_ms'], 0),
            ListPage::number($page['calls'], 0)
        ), array_slice($slow, 0, self::SLOW_LINES));

        return Tiles::grid([Tiles::counted(__('Langsame Seiten (7 Tage)', 'taxmod-stock'), count($slow), '', $lines, $slow !== [])]);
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
            __('%1$s: %2$s ms (Ziel %3$s) · %4$s×', 'taxmod-stock'),
            $page['page'],
            ListPage::number($page['median_ms'], 0),
            ListPage::number($page['target_ms'], 0),
            ListPage::number($page['calls'], 0)
        ), array_slice($slow, 0, self::SLOW_LINES));

        return Tiles::grid([Tiles::counted(__('Langsame Seiten (7 Tage)', 'taxmod-stock'), count($slow), '', $lines, $slow !== [])]);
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
                : Tiles::counted($label, $count, $url, $latest === [] ? [] : [__('Zuletzt angelegt:', 'taxmod-stock'), ...$latest]);
        }

        return Tiles::grid($shared);
    }
}
