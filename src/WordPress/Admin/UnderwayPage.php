<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\Link;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use TaxmodStock\Core\PlaceFunctions;
use TaxmodStock\WordPress\StockService;

/**
 * Plan 2.0 B3 «Zweistufig umbuchen» (provisional; couch 11.12. «Ressource statt Unterwegs», concept §8 «Entnahme quittieren →
 * Unterwegs → Ablage quittieren»): Cockpit › «Unterwegs» — what each resource (a place with the function «Ressource»: a person,
 * cart or terminal) carries, oldest first, each row with «Ablegen» to its target place. Taking is an ordinary «Umbuchen» onto
 * the resource; a reservation goes with the lot both times.
 *
 * ```mermaid
 * flowchart LR
 *   A["Platz"] -->|Umbuchen| R["Ressource (Unterwegs)"] -->|Ablegen| Z["Zielplatz"]
 *   R -->|"> 7 Tage"| B["Befund «nicht abgelegt»"]
 * ```
 */
final class UnderwayPage
{
    public const VIEW = 'unterwegs';

    public function __construct(private readonly StockService $stock = new StockService())
    {
    }

    public static function url(): string
    {
        return add_query_arg(['page' => Pages::COCKPIT, self::VIEW => '1'], admin_url('admin.php'));
    }

    /** The cockpit's button «Unterwegs (n)» — only where the model has resources. */
    public static function button(): string
    {
        $stock = new StockService();

        if ($stock->placeFunctions()->with(PlaceFunctions::RESOURCE) === []) {
            return '';
        }

        $count = count($stock->underway());

        return ' ' . Link::to(self::url(), sprintf(/* translators: %d: rows on the resources */ __('Underway (%d)', 'taxmod-stock'), $count), 'button button-large');
    }

    public function render(): string
    {
        $resources = $this->stock->placeFunctions()->with(PlaceFunctions::RESOURCE);

        if ($resources === []) {
            $body = '<div class="notice notice-info inline"><p>' . esc_html__('No place has the function «Resource» yet. Give a person, cart or terminal a place with that function; what is moved onto it lies here until it is put down.', 'taxmod-stock') . '</p></div>';

            return Screen::list(__('Underway', 'taxmod-stock'), [['html' => $body]], '', (string) TAXMOD_STOCK_VERSION);
        }

        $rows   = $this->stock->underway();
        $things = $this->stock->things();
        $places = $this->stock->places();
        $old    = gmdate('Y-m-d', time() - StockService::UNDERWAY_DAYS * DAY_IN_SECONDS);
        $body   = '<p class="description taxmod-flush-top">' . esc_html__('Take: «Umbuchen» onto a resource. Put down: here, to the target place. A reservation goes with the lot.', 'taxmod-stock') . '</p>';

        if ($rows === []) {
            return Screen::list(__('Underway', 'taxmod-stock'), [['html' => $body . '<p>' . esc_html__('Nothing is underway.', 'taxmod-stock') . '</p>']], '', (string) TAXMOD_STOCK_VERSION);
        }

        $lines = '';

        foreach ($rows as $row) {
            $late   = $row['since'] !== '' && strcmp($row['since'], $old) < 0;
            $lines .= '<tr><th scope="row" class="check-column"></th>'
                . '<td>' . esc_html($places[$row['place']] ?? '#' . $row['place']) . '</td>'
                . '<td>' . Link::to(StockPage::thingUrl($row['thing'], 'bestand'), $things->word($row['thing'])) . ' · ' . \Taxmod\WordPress\Admin\ObjectNumber::link('P', $row['lot'], StockPage::thingUrl($row['thing'], 'bestand')) . '</td>'
                . '<td>' . esc_html(ListPage::number($row['quantity'])) . '</td>'
                . '<td' . ($late ? ' class="taxmod-warning"' : '') . '>' . esc_html($row['since'] === '' ? '—' : ListPage::date($row['since'])) . '</td>'
                . '<td class="taxmod-right taxmod-nowrap">' . $this->putDownForm($row) . '</td></tr>';
        }

        $body .= \Taxmod\WordPress\Admin\Bar::list(sprintf(/* translators: %d: rows */ _n('%d row', '%d rows', count($rows), 'taxmod-stock'), count($rows)))
            . \Taxmod\WordPress\Admin\Table::list([
            [__('Resource', 'taxmod-stock'), '12em'], [__('Material and lot', 'taxmod-stock'), ''], [__('Quantity', 'taxmod-stock'), '6em'], [__('Since', 'taxmod-stock'), '8em'],
        ], $lines);

        return Screen::list(__('Underway', 'taxmod-stock'), [['html' => $body]], '', (string) TAXMOD_STOCK_VERSION);
    }

    /** @param array{lot: int, thing: int, place: int, quantity: float, since: string} $row */
    private function putDownForm(array $row): string
    {
        if (! current_user_can(StockRights::BOOK)) {
            return '';
        }

        $id   = 'taxmod-stock-putdown-' . $row['lot'] . '-' . $row['place'];
        $body = '<input type="hidden" name="thing" value="' . esc_attr((string) $row['thing']) . '"><input type="hidden" name="lot" value="' . esc_attr((string) $row['lot']) . '">'
            . '<input type="hidden" name="from" value="' . esc_attr((string) $row['place']) . '"><input type="hidden" name="return" value="' . esc_attr(self::url()) . '">'
            . ListPage::settings([
                ['label' => __('Target place', 'taxmod-stock'), 'control' => $this->stock->placeChooser('location', 0, '', [$row['place']], title: __('Where it is put down', 'taxmod-stock'))],
                ['label' => __('Quantity', 'taxmod-stock'), 'control' => ListPage::field(\Taxmod\Core\Description\InputKind::Number, 'quantity', ListPage::number($row['quantity']), ['min' => 0, 'step' => 'any', 'required' => true])],
            ]);

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(StockPage::ACTION) . '">' . wp_nonce_field(StockPage::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction($id, __('Put down', 'taxmod-stock'), __('Put down', 'taxmod-stock'), $body, 'booking', 'ablegen', __('Put down now', 'taxmod-stock'))
            . '</form>';
    }
}
