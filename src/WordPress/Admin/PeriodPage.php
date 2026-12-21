<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\Table;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\Core\Renderer\GridMarkup;
use Taxmod\Core\Tile\Period;
use Taxmod\Core\Tile\PeriodChart;
use Taxmod\Core\Tile\PeriodSpan;
use Taxmod\Core\Tile\Tile;
use Taxmod\Core\Tile\TileTone;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Tiles;
use TaxmodStock\Core\PeriodActivity;
use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\StockService;

/**
 * «Zeitraum» in the cockpit (D-1167): one day, month or year of the stock, switched and stepped by plain links — what
 * happened, against the period before, as tiles, a chart of in and out, the Vorgänge and the things moved most, and the key
 * figures of the model for the same period.
 *
 * ```mermaid
 * flowchart LR
 *   R["?span=day|month|year&day=YYYY-MM-DD"] --> P["Period"]
 *   P --> A["PeriodActivity: Vorgänge of the period and the one before"]
 *   A --> T["tiles per kind"] & C["chart in/out"] & L["list + most moved"]
 *   P --> K["Tiles::metrics(period)"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/kacheln/konzept.md §6
 */
final class PeriodPage
{
    /** How many Vorgänge the list shows; a day rarely has more, a year always. */
    private const LIST_LIMIT = 50;

    /** How many things the list «most moved» names. */
    private const TOP = 10;

    public function __construct(private readonly StockService $stock = new StockService())
    {
    }

    /** Where the period stands on the cockpit (D-1241). */
    public const ANCHOR = 'taxmod-period';

    /** The cockpit at its period; the switch adds span and day to it, the browser jumps to the period. */
    public static function url(): string
    {
        return add_query_arg(['page' => CockpitPage::PAGE], admin_url('admin.php')) . '#' . self::ANCHOR;
    }

    public function render(): string
    {
        $period = Tiles::periodFromRequest(PeriodSpan::Day);
        $html   = Tiles::periodBar($period, self::url());

        try {
            $html .= $this->activity($period);
        } catch (StockError $e) {
            $html .= '<div class="notice notice-error"><p>' . esc_html(Messages::of($e)) . '</p></div>';
        }

        return $html . Tiles::metricsGrid(null, $period);
    }

    private function activity(Period $period): string
    {
        $s        = $this->stock->structureWithKinds();
        $before   = $period->previous();
        $from     = min($before->start(), $period->chartStart());
        // Live-Check 53: only the book of the window, not the whole (214 MB for one day); the window ends the day before end().
        $book     = $this->stock->scopedToPeriod($from, (new \DateTimeImmutable($period->end()))->modify('-1 day')->format('Y-m-d'));
        $activity = new PeriodActivity(
            $s,
            $book->table('transaction'),
            $book->table('line'),
            $book->table('lot'),
            $from,
            $period->end()
        );
        $now      = $activity->countsByKind($period->start(), $period->end());
        $then     = $activity->countsByKind($before->start(), $before->end());
        $events   = $activity->events($period->start(), $period->end());
        $tiles    = [];

        foreach ($this->kinds() as $kind => $label) {
            $tiles[] = self::compared($label, (float) ($now[$kind] ?? 0), (float) ($then[$kind] ?? 0));
        }

        $sum = static fn (array $list, string $key): float => array_sum(array_column($list, $key));
        $old = $activity->events($before->start(), $before->end());

        $tiles[] = self::compared(__('Receipt (quantity)', 'taxmod-stock'), $sum($events, 'in'), $sum($old, 'in'));
        $tiles[] = self::compared(__('Issue (quantity)', 'taxmod-stock'), $sum($events, 'out'), $sum($old, 'out'));

        if ($s->hasField('order_date')) {
            [$orders, $earlier] = $this->orders($period, $book);
            $tiles[]            = self::compared(__('Orders', 'taxmod-stock'), (float) $orders, (float) $earlier);
        }

        $steps = $period->steps();
        $flow  = $activity->flow($steps);
        $chart = PeriodChart::of(
            array_map(static fn (string $step): string => Tiles::stepName($period, $step), $steps),
            [__('Receipt', 'taxmod-stock') => $flow['in'], __('Issue', 'taxmod-stock') => $flow['out']],
            $period->span === PeriodSpan::Day ? count($steps) - 1 : null
        );

        return Tiles::grid($tiles, sprintf(__('Stock · %s', 'taxmod-stock'), Tiles::periodName($period)))
            . Screen::title(__('History', 'taxmod-stock'), 'taxmod-tiles-heading') . $chart
            . '<div class="taxmod-panels"><section class="taxmod-panel"><h3>' . esc_html__('What happened', 'taxmod-stock') . '</h3>' . $this->eventList($events, $book) . '</section>'
            . '<section class="taxmod-panel"><h3>' . esc_html__('Most moved material', 'taxmod-stock') . '</h3>' . $this->mostMoved($activity, $period, $book) . '</section></div>'
            . $this->consumptionByKind($s);
    }

    /**
     * D-1297: the value of what was consumed, per kind and year — a Vorgang on «Verbrauch» itself, from before the kinds, in a row
     * of its own; lines whose lot has no value are counted apart, not as 0 (D-1250).
     */
    public function consumptionByKind(\TaxmodStock\Core\Structure $s): string
    {
        // Live-Check 53: all years need the whole book — read once and kept as figures until a record changes (D-1198).
        $report = \TaxmodStock\Core\ConsumptionByKind::fromFigures(Tiles::cachedCounts(Tiles::MODEL, 'stock.consumption.by-kind', function () use ($s): array {
            $deals = $this->stock->table('transaction');
            $lines = $this->stock->table('line');
            $lots  = $this->stock->table('lot');
            $money = $this->stock->recordsOf('money', \TaxmodStock\Core\ConsumptionByKind::valueParts($s, $deals, $lines, $lots));

            return \TaxmodStock\Core\ConsumptionByKind::from($s, $deals, $lines, $lots, $money)->figures();
        }));
        $years  = $report->years();
        if ($years === []) {
            return '';
        }
        $names = [];
        foreach ($this->stock->consumptionKindTree() as $kind => $node) {
            $names[$kind] = $node['name'];
        }
        $plain = $s->hasValue('kind_consumption') ? $s->value('kind_consumption') : 0;
        $names[$plain] = $names === [] ? __('Consumption', 'taxmod-stock') : __('Consumption (without kind)', 'taxmod-stock');
        $rows  = [];
        foreach ($report->cells() as $kind => $byYear) {
            $row = [esc_html($names[$kind] ?? '#' . $kind)];
            foreach ($years as $year) {
                $cell  = $byYear[$year] ?? null;
                $row[] = ($cell === null ? '' : esc_html(ListPage::money(round($cell['value'], 2)) // Nacht-Review 12.12. (D-1715): money with two decimals and its currency, as the «Wert» tile.
                    /* translators: %d: lines whose lot has no value */
                    . ($cell['unvalued'] > 0 ? ' · ' . sprintf(_n('%d without value', '%d without value', $cell['unvalued'], 'taxmod-stock'), $cell['unvalued']) : '')));
            }
            $rows[] = $row;
        }
        $columns = [[__('Kind', 'taxmod-stock')], ...array_map(static fn (string $year): array => [$year, GridMarkup::NUMBER], $years)];

        return Screen::title(__('Consumption by kind and year', 'taxmod-stock'), 'taxmod-tiles-heading')
            . '<p class="description">' . esc_html__('Value: booked-out quantity times the lot\'s value per piece. Rows without value per piece do not count and are shown as «without value» beside it.', 'taxmod-stock') . '</p>'
            . Table::plain($columns, $rows);
    }

    /** A count against the one before: grey when both are nothing, the trend as ▲ or ▼. */
    private static function compared(string $label, float $now, float $then): Tile
    {
        $format = static fn (float $v): string => ListPage::number(round($v, 2), 2);

        return new Tile(
            $label,
            '',
            $format($now),
            [sprintf(__('Before: %s', 'taxmod-stock'), $format($then))],
            $now == 0 && $then == 0 ? TileTone::Empty : TileTone::Normal,
            trend: [1 => '▲', 0 => '', -1 => '▼'][$now <=> $then],
        );
    }

    /** @return array<int, string> kind value → its word, only the kinds this model has */
    private function kinds(): array
    {
        $s     = $this->stock->structure();
        $words = [
            'kind_receipt'     => __('Goods in', 'taxmod-stock'),
            'kind_consumption' => __('Consumption', 'taxmod-stock'),
            'kind_count'       => __('Stocktaking', 'taxmod-stock'),
            'kind_transfer'    => __('Transfer', 'taxmod-stock'),
            'kind_relocation'  => __('Box relocation', 'taxmod-stock'),
            'kind_reservation' => __('Reservation', 'taxmod-stock'),
            'kind_sale'        => __('Sale', 'taxmod-stock'),
        ];
        $out   = [];

        foreach ($words as $key => $word) {
            if ($s->hasValue($key)) {
                $out[$s->value($key)] = $word;
            }
        }

        return $out;
    }

    /** @return array{0: int, 1: int} orders dated in the period and in the one before */
    private function orders(Period $period, StockService $book): array
    {
        $s      = $this->stock->structure();
        $orders = $book->table('order');
        $before = $period->previous();
        $count  = [0, 0];

        foreach ($orders->ids() as $order) {
            $date      = (string) $orders->first($order, $s->field('order_date'));
            $count[0] += $period->contains($date) ? 1 : 0;
            $count[1] += $before->contains($date) ? 1 : 0;
        }

        return $count;
    }

    /** @param list<array{deal: int, date: string, kind: int, art?: int, in: float, out: float, lines: int, things: array<int, float>}> $events */
    private function eventList(array $events, StockService $book): string
    {
        if ($events === []) {
            return '<p class="description">' . esc_html__('Nothing booked.', 'taxmod-stock') . '</p>';
        }

        $kinds  = $this->kinds();
        $arts   = array_map(static fn (array $node): string => $node['name'], $this->stock->consumptionKindTree());
        $things = $book->things();
        $rows   = [];

        foreach (array_slice($events, 0, self::LIST_LIMIT) as $e) {
            $names = array_map(
                static fn (int $thing): string => \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($thing, 'bestand'), $things->has($thing) ? $things->name($thing) : '#' . $thing),
                array_keys($e['things'])
            );
            $rows[] = [
                ListPage::dateCell(substr((string) $e['date'], 0, 10)),
                esc_html(($kinds[$e['kind']] ?? '–') . (isset($arts[$e['art'] ?? 0]) ? ' · ' . $arts[$e['art']] : '')),
                implode(', ', $names),
                esc_html($e['in'] > 0 ? '+' . ListPage::number(round($e['in'], 2), 2) : ''),
                esc_html($e['out'] > 0 ? '−' . ListPage::number(round($e['out'], 2), 2) : ''),
            ];
        }

        $more = count($events) > self::LIST_LIMIT
            /* translators: 1: shown, 2: all */
            ? '<p class="description">' . esc_html(sprintf(__('The last %1$d of %2$d transactions.', 'taxmod-stock'), self::LIST_LIMIT, count($events))) . '</p>'
            : '';

        return Table::plain([[__('Date', 'taxmod-stock')], [__('Kind', 'taxmod-stock')], [__('Material', 'taxmod-stock')],
            [__('Receipt', 'taxmod-stock'), GridMarkup::NUMBER], [__('Issue', 'taxmod-stock'), GridMarkup::NUMBER]], $rows) . $more;
    }

    private function mostMoved(PeriodActivity $activity, Period $period, StockService $book): string
    {
        $moved = $activity->mostMoved(self::TOP, $period->start(), $period->end());

        if ($moved === []) {
            return '<p class="description">' . esc_html__('Nothing moved.', 'taxmod-stock') . '</p>';
        }

        $things = $book->things();
        $rows   = [];

        foreach ($moved as $thing => $quantity) {
            $rows[] = [\Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($thing, 'bestand'), $things->has($thing) ? $things->name($thing) : '#' . $thing),
                esc_html(ListPage::number(round($quantity, 2), 2))];
        }

        return Table::plain([[__('Material', 'taxmod-stock')], [__('Moved', 'taxmod-stock'), GridMarkup::NUMBER]], $rows);
    }
}
