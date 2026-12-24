<?php declare(strict_types=1);

namespace TaxmodStock\WordPress;

use TaxmodStock\Core\PositionSearch;
use TaxmodStock\WordPress\Admin\InboundPage;
use TaxmodStock\WordPress\Admin\StockPage;

/**
 * Ability `taxmod-stock/find-position`: the order items a delivery may belong to, with status, lots, places and links — the
 * first step of every goods receipt in one call instead of a search, a referrers call and a stock call.
 *
 * ⚠️ *Reads only. The purchases, orders and lots are read once each (CD-7); statuses, lots and places only for the page
 * answered.*
 *
 * @see src/Core/PositionSearch.php
 */
final class FindPositionAbility
{
    public const NAME = 'taxmod-stock/find-position';

    public function register(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        wp_register_ability(self::NAME, [
            'label'               => __('Find order items', 'taxmod-stock'),
            'description'         => __('The order items (Bestellpositionen) matching every criterion given: search (each word in the item\'s name, description, article number or order number; case and umlauts folded), material (record id of the item\'s material), order_number (part of it). Open items (ordered, shipped, arrived) first, then newest order. Each row: purchase, text, article number, material with word, order with number and date, status (ordered, shipped, arrived, booked, not_stocked), lots booked from it, the places those lots lie at, and links (purchase in the goods in, material stock, each lot). limit 1–100 (default 20), offset, total.', 'taxmod-stock'),
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'search'       => ['type' => 'string'],
                    'material'     => ['type' => 'integer', 'minimum' => 1],
                    'order_number' => ['type' => 'string'],
                    'limit'        => ['type' => 'integer', 'minimum' => 1, 'maximum' => PositionSearch::MAX_LIMIT, 'default' => PositionSearch::DEFAULT_LIMIT],
                    'offset'       => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
                ],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null): array|\WP_Error => $this->answer(is_array($input) ? $input : []),
            'permission_callback' => static fn (): bool => current_user_can(\Taxmod\WordPress\Rights::VIEW),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|\WP_Error
     */
    public function answer(array $input): array|\WP_Error
    {
        $limit  = max(1, min(PositionSearch::MAX_LIMIT, (int) ($input['limit'] ?? PositionSearch::DEFAULT_LIMIT)));
        $offset = max(0, (int) ($input['offset'] ?? 0));

        try {
            $stock   = new StockService();
            $inbound = new InboundService($stock);
            $items   = $this->items($stock, $inbound->orderOfPurchase());
            $found   = PositionSearch::matching($items, (string) ($input['search'] ?? ''), (int) ($input['material'] ?? 0), (string) ($input['order_number'] ?? ''));
            $status  = $this->statuses($inbound, $found, $items);
            $found   = PositionSearch::ordered($found, $status, array_map(static fn (array $i): string => $i['ordered_on'], $items));
            $page    = array_slice($found, $offset, $limit);

            return ['total' => count($found), 'offset' => $offset, 'items' => $this->rows($stock, $inbound, $page, $items, $status)];
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            return new \WP_Error('taxmod_stock_refused', $e->getMessage());
        }
    }

    /**
     * @param array<int, int> $orderOf purchase → order
     * @return array<int, array{text: string, number: string, material: int, order: int, order_number: string, ordered_on: string}>
     */
    private function items(StockService $stock, array $orderOf): array
    {
        $s         = $stock->structure();
        $purchases = $stock->table('purchase');
        $orders    = $stock->table('order');
        $text      = static fn (int $id, string $key): string => $s->hasField($key) ? trim((string) ($purchases->first($id, $s->field($key)) ?? '')) : '';
        $items     = [];

        foreach ($purchases->ids() as $id) {
            $order      = (int) ($orderOf[$id] ?? 0);
            $number     = $text($id, 'purchase_number');
            $items[$id] = [
                'text'         => trim($text($id, 'label') . ' ' . $text($id, 'description') . ' ' . $number),
                'number'       => $number,
                'material'     => (int) ($purchases->first($id, $s->field('purchase_model')) ?? 0),
                'order'        => $order,
                'order_number' => $order > 0 && $s->hasField('order_number') ? trim((string) ($orders->first($order, $s->field('order_number')) ?? '')) : '',
                'ordered_on'   => $order > 0 && $s->hasField('order_date') ? substr(trim((string) ($orders->first($order, $s->field('order_date')) ?? '')), 0, 10) : '',
            ];
        }

        return $items;
    }

    /**
     * @param list<int> $found
     * @param array<int, array{order: int}> $items
     * @return array<int, string> purchase → status value (D-1411)
     */
    private function statuses(InboundService $inbound, array $found, array $items): array
    {
        $orders = array_values(array_unique(array_filter(array_map(static fn (int $p): int => $items[$p]['order'], $found))));
        $out    = [];

        foreach ($inbound->ordersOf($orders) as $order) {
            foreach ($order->purchases as $purchase => $status) {
                $out[(int) $purchase] = $status->value;
            }
        }

        return $out;
    }

    /**
     * @param list<int> $page
     * @param array<int, array{text: string, number: string, material: int, order: int, order_number: string, ordered_on: string}> $items
     * @param array<int, string> $status
     * @return list<array<string, mixed>>
     */
    private function rows(StockService $stock, InboundService $inbound, array $page, array $items, array $status): array
    {
        $things = $stock->things();
        $places = $page === [] ? [] : $stock->placesOfPurchases($page);
        $rows   = [];

        foreach ($page as $purchase) {
            $item     = $items[$purchase];
            $material = $item['material'];
            $lots     = $inbound->lotsOf($purchase);
            $stockUrl = $material > 0 ? StockPage::thingUrl($material, 'bestand') : '';

            $rows[] = [
                'purchase'      => $purchase,
                'text'          => $item['text'],
                'number'        => $item['number'],
                'material'      => $material,
                'material_word' => $material > 0 && $things->has($material) ? $things->word($material) : '',
                'order'         => $item['order'],
                'order_number'  => $item['order_number'],
                'ordered_on'    => $item['ordered_on'],
                'status'        => $status[$purchase] ?? '',
                'lots'          => $lots,
                'places'        => $places[$purchase] ?? [],
                'links'         => array_filter([
                    'purchase' => $item['order'] > 0 ? InboundPage::url(['order' => $item['order']]) . '#taxmod-stock-purchase-' . $purchase : '',
                    'material' => $stockUrl,
                ]) + ($stockUrl === '' ? [] : ['lots' => array_combine($lots, array_map(static fn (int $lot): string => add_query_arg('leere', '1', $stockUrl) . '#taxmod-stock-lot-' . $lot, $lots)) ?: []]),
            ];
        }

        return $rows;
    }
}
