<?php declare(strict_types=1);

namespace TaxmodStock\WordPress;

use TaxmodStock\Core\StockError;

/**
 * Etappe 1.2 Weg A, the data step as an ability: set heads worth 0, set pieces the purchase's total over all pieces. Run once,
 * first with dry_run, then for real only with Stefan's card — and together with the model step («Wert eingegeben» first).
 *
 * @see StockService::repairSetValues()
 */
final class SetValueRepairAbility
{
    public const NAME = 'taxmod-stock/repair-set-values';

    public function register(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        wp_register_ability(self::NAME, [
            'label'               => __('Repair the values of set lots', 'taxmod-stock'),
            'description'         => __('Etappe 1.2 Weg A, once: every set head lot gets «Wert eingegeben» 0, every lot from the set the purchase\'s total over all pieces of the set (D-1381). One act; undo_act takes it back. dry_run (default true) writes nothing and lists each lot with old and new value.', 'taxmod-stock'),
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => ['dry_run' => ['type' => 'boolean', 'default' => true]],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null): array|\WP_Error => Plugin::booking(fn (): array|\WP_Error => $this->answer(is_array($input) ? $input : [])),
            'permission_callback' => static fn (): bool => current_user_can(\Taxmod\WordPress\Rights::MODEL),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|\WP_Error
     */
    public function answer(array $input): array|\WP_Error
    {
        try {
            return (new StockService())->repairSetValues(($input['dry_run'] ?? true) !== false);
        } catch (StockError | \InvalidArgumentException | \RuntimeException $e) {
            return new \WP_Error('taxmod_stock_refused', $e->getMessage());
        }
    }
}
