<?php declare(strict_types=1);

namespace TaxmodStock\WordPress;

/**
 * Stage 1.2 step 1 (Stefan 23.12. «Ja, schrittweise»): the stored place stock built from the bookings, once — the migration.
 * Dry run by default: it only counts what would be written. The bookings stay the truth; a run again writes only what differs.
 */
final class PlaceStockAbility
{
    public const NAME = 'taxmod-stock/place-stock';

    public function register(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        wp_register_ability(self::NAME, [
            'label'               => __('Build the stored place stock', 'taxmod-stock'),
            'description'         => 'Stage 1.2 step 1. Compares the stored place stock rows (node «Platzbestand»: lot, place, material, quantity) with what the bookings say and, with dry_run=false, writes the difference in acts of at most 400 rows: missing rows are created, rows with another quantity set, rows without stock removed. dry_run (default true) only counts: missing, extra, quantity. Needs the node «Platzbestand» (data act first). The bookings stay the truth; nothing else changes.',
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => ['dry_run' => ['type' => 'boolean', 'default' => true]],
                'additionalProperties' => false,
            ],
            'execute_callback'    => static fn (mixed $input = null): mixed => Plugin::booking(static function () use ($input): array|\WP_Error {
                $service = new StockService();

                if (! $service->structure()->hasNode('place_stock')) {
                    return new \WP_Error('taxmod_stock_no_place_stock', 'The node «Platzbestand» is not there yet: run its data act first.');
                }

                try {
                    return $service->buildPlaceStock(! is_array($input) || ($input['dry_run'] ?? true) !== false);
                } catch (\InvalidArgumentException | \RuntimeException $e) {
                    return new \WP_Error('taxmod_stock_refused', $e->getMessage());
                }
            }),
            'permission_callback' => static fn (): bool => current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
        ]);
    }
}
