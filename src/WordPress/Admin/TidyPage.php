<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\Link;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\Table;
use TaxmodStock\Core\Tidy;
use TaxmodStock\WordPress\StockService;

/**
 * Stage 1.6 «Aufräumseite» (first without AI): the materials named alike (suspected doubles) and those missing a picture or never
 * stocked — each a link to the material, where merging, retiring or deleting are its own acts. Opens from the cockpit
 * (`?aufraeumen=1`), beside the findings of the bookings.
 */
final class TidyPage
{
    public const VIEW = 'aufraeumen';

    /** How many incomplete materials the page lists at most. */
    private const MAX = 300;

    public function __construct(private readonly StockService $stock = new StockService())
    {
    }

    public static function url(string $part = ''): string
    {
        return add_query_arg(array_filter(['page' => Pages::COCKPIT, self::VIEW => '1', 'teil' => $part]), admin_url('admin.php'));
    }

    public function render(): string
    {
        $things  = $this->stock->things();
        $retired = $this->stock->retiredThings();
        $labels  = [];

        foreach (array_keys($things->all()) as $thing) {
            if (! isset($retired[$thing])) {
                $labels[$thing] = $things->word($thing);
            }
        }

        $part    = sanitize_key((string) ($_GET['teil'] ?? 'dubletten'));
        $doubles = Tidy::doubles($labels);
        $html    = '<p>' . Link::to(self::url('dubletten'), sprintf(/* translators: %d: groups */ __('Named alike (%d)', 'taxmod-stock'), count($doubles))) . ' · '
            . Link::to(self::url('unvollstaendig'), __('Incomplete', 'taxmod-stock')) . '</p>';

        $html .= $part === 'unvollstaendig' ? $this->incomplete($labels) : $this->doubles($doubles, $labels);

        return Screen::settings(__('Tidy up', 'taxmod-stock'), '', '', $html, (string) TAXMOD_STOCK_VERSION);
    }

    /**
     * @param list<list<int>>   $groups
     * @param array<int, string> $labels
     */
    private function doubles(array $groups, array $labels): string
    {
        if ($groups === []) {
            return '<div class="notice notice-success inline"><p>' . esc_html__('No two materials are named alike.', 'taxmod-stock') . '</p></div>';
        }

        $rows = '';

        foreach ($groups as $group) {
            $rows .= '<tr><td>' . esc_html($labels[$group[0]] ?? '') . '</td><td>' . implode(' · ', array_map(static fn (int $thing): string => Link::to(StockPage::thingUrl($thing, 'bestand'), '#' . $thing), $group)) . '</td></tr>';
        }

        return '<p class="description">' . esc_html__('Same name apart from case, spaces and punctuation: perhaps one material recorded twice. Open them and merge or retire one there.', 'taxmod-stock') . '</p>'
            . Table::list([[__('Name', 'taxmod-stock')], [__('Materials', 'taxmod-stock'), '40%']], $rows);
    }

    /** @param array<int, string> $labels */
    private function incomplete(array $labels): string
    {
        $ledger  = $this->stock->ledger();
        $stocked = [];

        foreach (array_keys($labels) as $thing) {
            $stocked[$thing] = $ledger->lotsOf($thing) !== [];
        }

        $missing = Tidy::incomplete($labels, $this->stock->titleImages(array_keys($labels)), $stocked);
        $words   = [Tidy::NO_PICTURE => __('no picture', 'taxmod-stock'), Tidy::NEVER_STOCKED => __('never in stock', 'taxmod-stock')];
        $rows    = '';

        foreach (array_slice($missing, 0, self::MAX, true) as $thing => $what) {
            $rows .= '<tr><td>' . Link::to(StockPage::thingUrl($thing, 'bestand'), ($labels[$thing] ?? '') !== '' ? $labels[$thing] : '#' . $thing) . '</td><td>'
                . esc_html(implode(', ', array_map(static fn (string $w): string => $words[$w] ?? $w, $what))) . '</td></tr>';
        }

        if ($rows === '') {
            return '<div class="notice notice-success inline"><p>' . esc_html__('Every material has a picture and has been in stock.', 'taxmod-stock') . '</p></div>';
        }

        return '<p class="description">' . esc_html(sprintf(/* translators: 1: shown, 2: all */ __('%1$d of %2$d materials missing something.', 'taxmod-stock'), min(self::MAX, count($missing)), count($missing))) . '</p>'
            . Table::list([[__('Material', 'taxmod-stock')], [__('Missing', 'taxmod-stock'), '40%']], $rows);
    }
}
