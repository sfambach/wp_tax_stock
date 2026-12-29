<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\Table;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use TaxmodStock\WordPress\ConsistencyWatch;
use TaxmodStock\WordPress\Plugin;
use TaxmodStock\WordPress\StockService;

/**
 * The findings of the last check of the bookings as a list of tasks (Idealbild P0 «Datenqualität»: erkennen, per Korrekturbuchung
 * bereinigen): each finding links to its lot, Vorgang, purchase and material, and offers what puts it right — a Korrektur booked
 * as the inventory books it (D-1382), or the Storno of a Vorgang (D-1036). Nothing is corrected without a person pressing the
 * button (D-1605); the way back is the Storno of what was booked (D-1611).
 *
 * ```mermaid
 * flowchart LR
 *   L["letztes Ergebnis"] --> T["Befundliste"]
 *   T -- "Korrektur buchen (einzeln · ausgewählte)" --> K["Vorgang Inventur/Korrektur"]
 *   T -- "Stornieren" --> S["Gegenbuchung"]
 *   K --> N["neue Prüfung im nächsten Cron"]
 *   S --> N
 * ```
 *
 * @see ConsistencyWatch
 */
final class ConsistencyPage
{
    public const ACTION = 'taxmod_stock_consistency';

    /** The query key that opens the findings instead of the cockpit. */
    public const VIEW = 'befunde';

    private const FORM = 'taxmod-stock-findings';

    public function __construct(private readonly StockService $stock = new StockService())
    {
    }

    public static function url(): string
    {
        return add_query_arg(['page' => Pages::COCKPIT, self::VIEW => '1'], admin_url('admin.php'));
    }

    /** @return array<string, string> kind of finding → its name in the list */
    public static function kindNames(): array
    {
        return [
            'negative'          => __('Below zero at a place', 'taxmod-stock'),
            'unbalanced'        => __('Transfer does not balance', 'taxmod-stock'),
            'doubles'           => __('Transaction booked twice (suspected)', 'taxmod-stock'),
            'orphans'           => __('Position without lot or transaction', 'taxmod-stock'),
            'overbooked'        => __('More received than bought', 'taxmod-stock'),
            'import_and_stored' => __('Still in goods in and already put away', 'taxmod-stock'),
            'same_purchase'     => __('Order item recorded twice (suspected)', 'taxmod-stock'),
            'place_stock'       => __('Stored place stock differs from the bookings', 'taxmod-stock'),
            'underway'          => __('Taken and not put down for a week', 'taxmod-stock'),
            'stale_roles'       => __('Role on a node no longer in the model', 'taxmod-stock'),
            'board_twice'       => __('Two board materials for one revision', 'taxmod-stock'),
        ];
    }

    public function render(): string
    {
        ConsistencyWatch::catchUp();
        $last = ConsistencyWatch::last();
        $html = Notice::take(StockPage::NOTICE);
        $head = isset($last['at'])
            ? sprintf(/* translators: 1: when, 2: since which day doubles are compared */ __('Last checked: %1$s (double bookings from %2$s).', 'taxmod-stock'), ListPage::date((int) $last['at'], true), ListPage::date((string) ($last['since'] ?? '')))
            : __('Not checked yet. The check runs every night and after every update.', 'taxmod-stock');

        $html .= '<form id="' . esc_attr(self::FORM) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . '<p>' . esc_html($head) . ' ' . ListPage::button(__('Check now', 'taxmod-stock'), '', false, 'booking', 'pruefen', self::FORM)
            . ' · ' . \Taxmod\WordPress\Admin\Link::to(TidyPage::url(), __('Tidy up the materials', 'taxmod-stock')) . '</p>';

        if (isset($last['error'])) {
            $html .= '<div class="notice notice-error"><p>' . esc_html((string) $last['error']) . '</p></div>';
        }

        $total = ConsistencyWatch::total();

        if ($total === 0) {
            $html .= '<div class="notice notice-success"><p>' . esc_html__('All consistent: no findings.', 'taxmod-stock') . '</p></div>';
        }

        if ((int) $total > 0) {
            $html .= $this->findings($last);
        }

        return Screen::settings(__('Consistency', 'taxmod-stock'), '', '', $html . '</form>', (string) TAXMOD_STOCK_VERSION);
    }

    /** @param array<string, mixed> $last */
    private function findings(array $last): string
    {
        $s      = $this->stock->structureWithKinds();
        $lots   = $this->stock->table('lot');
        $deals  = $this->stock->table('transaction');
        $places = $this->stock->places();
        $thing  = static fn (int $lot): int => $lots->has($lot) ? (int) $lots->first($lot, $s->field('lot_thing')) : 0;
        $all    = [];
        $counts = [];

        // D-1545: one list, every kind a column of it, drawn page by page.
        // Gesamttest 1.9.2: every kind the check finds, the ones of the service (place stock, underway, stale roles) too.
        foreach (array_keys(self::kindNames()) as $kind) {
            $count = (int) ($last['counts'][$kind] ?? 0);

            if ($count === 0) {
                continue;
            }

            $kept     = (array) ($last['rows'][$kind] ?? []);
            $counts[] = esc_html(self::kindNames()[$kind]) . ': ' . esc_html(ListPage::count($count))
                . ($count > count($kept) ? ' ' . esc_html(sprintf(/* translators: %d: rows not kept */ __('(%d not shown)', 'taxmod-stock'), $count - count($kept))) : '');

            foreach ($kept as $row) {
                $all[] = [$kind, (array) $row];
            }
        }

        $page = ListPage::paged('stock-findings', $all, static fn (array $query): string => add_query_arg($query, self::url()));
        $body = '';
        $any  = false;

        foreach ($page['rows'] as [$kind, $row]) {
            [$what, $material, $actions, $pick] = match ($kind) {
                'negative'          => $this->negativeRow($row, $thing((int) $row['lot']), $places),
                'unbalanced'        => $this->unbalancedRow($row, $thing((int) $row['lot']), $deals, $s),
                'doubles'           => $this->doublesRow($row, $deals, $s),
                'orphans'           => [sprintf(/* translators: %s: link to the line */ __('Position %s', 'taxmod-stock'), self::record((int) $row['line'])) . ' · ' . esc_html($row['reason'] === 'no_lot' ? __('its lot is missing', 'taxmod-stock') : __('belongs to no transaction', 'taxmod-stock')), 0, '', ''],
                'overbooked'        => [sprintf(/* translators: 1: link to the purchase, 2: received, 3: bought, 4: links to the lots */ __('Order item %1$s: %2$s received, %3$s bought · lot %4$s', 'taxmod-stock'), self::record((int) $row['purchase']), esc_html(ListPage::number((float) $row['received'])), esc_html(ListPage::number((float) $row['bought'])), implode(', ', array_map(self::record(...), array_map('intval', (array) $row['lots'])))), (int) $row['thing'], '', ''],
                'import_and_stored' => $this->importRow($row, $places),
                'same_purchase'     => [sprintf(/* translators: 1: links to the purchases, 2: day, 3: quantity */ __('Order items %1$s on %2$s, each %3$s', 'taxmod-stock'), implode(', ', array_map(self::record(...), array_map('intval', (array) $row['purchases']))), esc_html(ListPage::date((string) $row['date'])), esc_html(ListPage::number((float) $row['quantity']))), (int) $row['thing'], '', ''],
                // Stage 1.2 step 1: the stored row against the bookings; the bookings win, «Platzbestand aufbauen» writes them again.
                'place_stock'       => [sprintf(/* translators: 1: link to the lot, 2: link to the place, 3: stored, 4: from the bookings */ __('Lot %1$s at %2$s: stored %3$s, bookings %4$s', 'taxmod-stock'), self::record((int) $row['lot']), self::record((int) $row['place']), esc_html(ListPage::number((float) $row['stored'])), esc_html(ListPage::number((float) $row['computed']))), (int) $row['thing'], '', ''],
                // Plan 2.0 B3: on a resource since that day; «Unterwegs» puts it down.
                'underway'          => [sprintf(/* translators: 1: link to the lot, 2: link to the resource, 3: quantity, 4: day */ __('Lot %1$s on %2$s: %3$s since %4$s', 'taxmod-stock'), self::record((int) $row['lot']), self::record((int) $row['place']), esc_html(ListPage::number((float) $row['quantity'])), esc_html(ListPage::date((string) $row['since']))), (int) $row['thing'], \Taxmod\WordPress\Admin\Link::to(UnderwayPage::url(), __('Put down', 'taxmod-stock')), ''],
                // Lauf 8: the role stays in the structure after the node went; removed under Settings › Structure.
                'stale_roles'       => [sprintf(match ((string) ($row['kind'] ?? 'node')) {
                    /* translators: 1: role, 2: field id */
                    'field' => __('Role «%1$s»: field %2$d is no longer in the model — remove the role under Settings › Structure', 'taxmod-stock'),
                    /* translators: 1: role, 2: value id */
                    'value' => __('Role «%1$s»: value %2$d is no longer in the model — remove the role under Settings › Structure', 'taxmod-stock'),
                    /* translators: 1: role, 2: node id */
                    default => __('Role «%1$s»: node %2$d is no longer in the model — remove the role under Settings › Structure', 'taxmod-stock'),
                }, esc_html((string) $row['role']), (int) $row['node']), 0, '', ''],
                // Stefan 29.12.2026: one board material per revision; which one stays is decided per case.
                'board_twice'       => [sprintf(/* translators: 1: link to the revision, 2: links to the board materials */ (! empty($row['variant']) ? __('Revision %1$s: board materials %2$s, bought under other names — own variant without its revision?', 'taxmod-stock') : __('Revision %1$s: board materials %2$s', 'taxmod-stock')), self::record((int) $row['revision']), implode(', ', array_map(static fn (int $board): string => \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($board, 'bestand'), '#' . $board), array_map('intval', (array) $row['boards'])))), 0, '', ''],
                default             => ['', 0, '', ''],
            };
            $any   = $any || $pick !== '';
            // Live 04.12.: the list block draws the tick column and «Aktionen» itself (Table::list); a row brings its tick as the
            // row head and its actions as the last cell, the columns name only what lies between.
            $body .= '<tr><th scope="row" class="check-column">' . $pick . '</th><td>' . esc_html(self::kindNames()[$kind] ?? $kind) . '</td><td class="taxmod-normal-wrap">' . $what . '</td><td>'
                . ($material > 0 ? \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($material, 'bestand'), sprintf(/* translators: %d: record id */ __('Material #%d', 'taxmod-stock'), $material)) : '')
                . '</td><td class="taxmod-right taxmod-nowrap">' . $actions . '</td></tr>';
        }

        $html = '<p>' . implode(' · ', $counts) . '</p>'
            . Bar::list(sprintf(/* translators: %d: findings */ _n('%d finding', '%d findings', $page['total'], 'taxmod-stock'), $page['total']), '', '', false, '', $page['pages'])
            . Table::list([[__('Kind', 'taxmod-stock'), '14em'], [__('Finding', 'taxmod-stock'), ''], [__('Material', 'taxmod-stock'), '9em']], $body, '', $page['complete'], '10em');

        // D-1611: what one row does, ticked rows do in one Vorgang.
        $bulk = $any ? '<p>' . ListPage::dialogAction('taxmod-stock-findings-bulk', __('Correct selected …', 'taxmod-stock'), __('Book correction for the selected findings', 'taxmod-stock'),
            '<p>' . esc_html__('Each selected row is booked with its quantity in one transaction «Stocktaking/correction». Way back: «Cancel booking» in the material\'s stock.', 'taxmod-stock') . '</p>',
            'booking', 'sammelkorrektur', __('Book correction', 'taxmod-stock'), self::FORM) . '</p>' : '';

        return $bulk . $html;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string> $places
     * @return array{0: string, 1: int, 2: string, 3: string}
     */
    private function negativeRow(array $row, int $thing, array $places): array
    {
        $lot      = (int) $row['lot'];
        $place    = (int) $row['place'];
        $quantity = (float) $row['quantity'];
        $what     = sprintf(/* translators: 1: link to the lot, 2: place, 3: quantity */ __('Lot %1$s at %2$s: %3$s', 'taxmod-stock'), self::record($lot), esc_html($places[$place] ?? '#' . $place), esc_html(ListPage::number($quantity)));

        return [$what, $thing, $this->correction($lot, $place, -$quantity, __('bring to zero', 'taxmod-stock')), self::pick($lot, $place)];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string> $places
     * @return array{0: string, 1: int, 2: string, 3: string}
     */
    private function importRow(array $row, array $places): array
    {
        $lot      = (int) $row['lot'];
        $place    = (int) $row['place'];
        $quantity = (float) $row['quantity'];
        $what     = sprintf(/* translators: 1: link to the lot, 2: place, 3: quantity, 4: link to the purchase, 5: links to the stored lots */ __('Lot %1$s still lies with %3$s at %2$s (order item %4$s); put away as %5$s', 'taxmod-stock'),
            self::record($lot), esc_html($places[$place] ?? '#' . $place), esc_html(ListPage::number($quantity)), self::record((int) $row['purchase']), implode(', ', array_map(self::record(...), array_map('intval', (array) $row['stored']))));

        return [$what, (int) $row['thing'], $this->correction($lot, $place, -$quantity, __('Book out goods in', 'taxmod-stock')), self::pick($lot, $place)];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: string, 1: int, 2: string, 3: string}
     */
    private function unbalancedRow(array $row, int $thing, \TaxmodStock\Core\Table $deals, \TaxmodStock\Core\Structure $s): array
    {
        $deal = (int) $row['deal'];
        $what = sprintf(/* translators: 1: link to the Vorgang, 2: day, 3: link to the lot, 4: what is left */ __('Transfer %1$s of %2$s, lot %3$s: sum %4$s', 'taxmod-stock'),
            self::record($deal), esc_html(ListPage::date((string) $row['date'])), self::record((int) $row['lot']), esc_html(ListPage::number((float) $row['sum'])));

        // e2e 0.64.305: an Umbuchung whose «−» and «+» do not meet has no Storno — it takes back pairs only (Storno::transferRows),
        // so a button here could only be refused. It is put right by a Korrektur on the material's Bestand.
        return [$what . ' · ' . esc_html__('cannot be cancelled as a whole, correct it in the material\'s stock', 'taxmod-stock'), $thing, '', ''];
    }

    /**
     * The last of the doubled Vorgänge is the one offered for a Storno: the first stands, as it was meant.
     *
     * @param array<string, mixed> $row
     * @return array{0: string, 1: int, 2: string, 3: string}
     */
    private function doublesRow(array $row, \TaxmodStock\Core\Table $deals, \TaxmodStock\Core\Structure $s): array
    {
        $list = array_map('intval', (array) $row['deals']);
        $what = sprintf(/* translators: 1: links to the Vorgänge, 2: day, 3: lines each */ __('Transactions %1$s of %2$s, each %3$d positions', 'taxmod-stock'),
            implode(', ', array_map(self::record(...), $list)), esc_html(ListPage::date((string) $row['date'])), (int) $row['lines']);

        return [$what, 0, $this->storno((int) end($list), $deals, $s), ''];
    }

    /** The Korrektur of one lot at one place, its quantity proposed and changeable before it is booked. */
    private function correction(int $lot, int $place, float $quantity, string $what): string
    {
        $key  = $lot . '-' . $place;
        $body = '<p>' . esc_html(sprintf(/* translators: 1: lot, 2: what */ __('Lot #%1$d: %2$s. Quantity with sign (+ add, − remove):', 'taxmod-stock'), $lot, $what)) . '</p>'
            . '<p>' . ListPage::field(\Taxmod\Core\Description\InputKind::Line, 'quantity[' . $key . ']', ListPage::number($quantity, 6), ['size' => 10]) . '</p>'
            . '<p class="description">' . esc_html__('Booked as transaction «Stocktaking/correction». Way back: «Cancel booking» in the material\'s stock.', 'taxmod-stock') . '</p>';

        return ListPage::dialogAction('taxmod-stock-finding-' . $key, __('Book correction', 'taxmod-stock'), __('Book correction', 'taxmod-stock'), $body, 'booking', 'korrektur-' . $key, __('Book correction', 'taxmod-stock'), self::FORM);
    }

    /** The Storno of a Vorgang where its kind has one here (Umbuchung, Verbrauch); else nothing — the link shows the Vorgang. */
    private function storno(int $deal, \TaxmodStock\Core\Table $deals, \TaxmodStock\Core\Structure $s): string
    {
        if (self::stornoKind($deal, $deals, $s) === null) {
            return '';
        }

        return ListPage::dialogAction('taxmod-stock-finding-storno-' . $deal, __('Cancel booking', 'taxmod-stock'), __('Cancel transaction', 'taxmod-stock'),
            '<p>' . esc_html(sprintf(/* translators: %d: Vorgang */ __('Transaction #%d is cancelled by a counter-booking; both stay in the log.', 'taxmod-stock'), $deal)) . '</p>',
            'booking', 'storno-' . $deal, __('Cancel booking', 'taxmod-stock'), self::FORM, back: __('Back', 'taxmod-stock'));
    }

    /** @return 'transfer'|'consumption'|null */
    private static function stornoKind(int $deal, \TaxmodStock\Core\Table $deals, \TaxmodStock\Core\Structure $s): ?string
    {
        $kind = (int) $deals->first($deal, $s->field('transaction_kind'));

        return match (true) {
            $s->hasValue('kind_transfer') && $kind === $s->value('kind_transfer') => 'transfer',
            $kind === $s->value('kind_consumption')                                 => 'consumption',
            default                                                                 => null,
        };
    }

    private static function pick(int $lot, int $place): string
    {
        return ListPage::field(\Taxmod\Core\Description\InputKind::Tick, 'pick[]', $lot . '-' . $place, ['label' => __('Select for the bulk correction', 'taxmod-stock')]);
    }

    private static function record(int $id): string
    {
        // Nacht-Review 12.12. (lager-stockpage Nr. 8): a reference through the shared link — another area opens in its own tab.
        return \Taxmod\WordPress\Admin\Link::to(RecordPage::url($id), '#' . $id);
    }

    /** Capability, nonce, then the one act asked for; a booking runs serially (D-1148) and asks for a new check in cron. */
    public function handle(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        Acts::nonce(self::ACTION);
        $booking = sanitize_key((string) ($_POST['booking'] ?? ''));

        if ($booking === 'pruefen') {
            ConsistencyWatch::run();
            Notice::remember('success', __('Checked.', 'taxmod-stock'));

            return;
        }

        if (! current_user_can(StockRights::BOOK)) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        $quantities = array_map(static fn (mixed $q): string => trim(str_replace("\u{00A0}", ' ', sanitize_text_field(wp_unslash((string) $q)))), (array) ($_POST['quantity'] ?? []));
        $today      = current_time('Y-m-d');

        if (preg_match('/^storno-(\d+)$/', $booking, $m) === 1) {
            $deal = (int) $m[1];
            $s    = $this->stock->structureWithKinds();
            $kind = self::stornoKind($deal, $this->stock->table('transaction'), $s);
            $now  = current_time('Y-m-d H:i:s');
            $who  = wp_get_current_user()->display_name;

            if ($kind === null) {
                Acts::deny(__('This transaction cannot be cancelled here.', 'taxmod-stock'));
            }

            if (! $this->refusedBy(fn () => Plugin::serially(fn () => $kind === 'transfer' ? $this->stock->cancelTransfer($deal, $now, $who) : $this->stock->cancelConsumption($deal, $now, $who)))) {
                return;
            }

            ConsistencyWatch::soon();
            Notice::remember('success', __('Cancelled: the counter-booking cancels the transaction, both stay in the log.', 'taxmod-stock'));

            return;
        }

        $keys = match (true) {
            preg_match('/^korrektur-(\d+-\d+)$/', $booking, $m) === 1 => [$m[1]],
            $booking === 'sammelkorrektur'                            => array_values(array_filter(array_map(static fn (mixed $k): string => sanitize_text_field((string) $k), (array) ($_POST['pick'] ?? [])), static fn (string $k): bool => preg_match('/^\d+-\d+$/', $k) === 1)),
            default                                                   => [],
        };

        if ($keys === []) {
            Acts::deny(__('Nothing selected.', 'taxmod-stock'));
        }

        $rows = [];

        foreach ($keys as $key) {
            [$lot, $place] = array_map('intval', explode('-', $key));
            $rows[]        = ['lot' => $lot, 'place' => $place, 'quantity' => $quantities[$key] ?? ''];
        }

        if (! $this->refusedBy(fn () => Plugin::serially(fn () => $this->stock->bookCorrection($rows, __('Consistency check: correction', 'taxmod-stock'), $today)))) {
            return;
        }

        ConsistencyWatch::soon();
        Notice::remember('success', __('Correction booked. The findings are checked again in the next run.', 'taxmod-stock'));
    }

    /**
     * Runs a booking; a refusal is said on the page instead of passing for success (e2e 0.64.305: «Storno ohne Wirkung, kein
     * Hinweis»).
     *
     * @return bool whether it was booked
     */
    private function refusedBy(callable $booking): bool
    {
        try {
            $booking();
        } catch (\TaxmodStock\Core\StockError $e) {
            Notice::remember('error', Messages::of($e));

            return false;
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            Notice::remember('error', $e->getMessage());

            return false;
        }

        return true;
    }
}
