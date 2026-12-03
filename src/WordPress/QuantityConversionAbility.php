<?php declare(strict_types=1);

namespace TaxmodStock\WordPress;

use TaxmodStock\Core\StockError;

/**
 * D-1656 as an ability: «Menge» becomes a unit value, every number kept with its material's unit — run once over the WP upload,
 * first with dry_run, then for real with Stefan's card.
 *
 * @see StockService::convertQuantities()
 */
final class QuantityConversionAbility
{
    public const NAME = 'taxmod-stock/convert-quantities';

    /** The last run's answer, kept beside the act: a run the connector gave up on (60 s) still finishes on the server. */
    public const LAST = 'taxmod_stock_quantity_conversion_last';

    public function register(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        wp_register_ability(self::NAME, [
            'label'               => __('Give the quantities their unit', 'taxmod-stock'),
            'description'         => __('D-1656, once: the quantities of the Vorgang positions, set contents and calculation scrap become one unit-value data element «Menge», each number kept with its material\'s Lager unit and prefix, «Stück» where the material names none. One act; undo_act takes it back. dry_run (default true) writes nothing and answers fits with the counts. A real run makes the backup first (backup, default true) and compares the stock of every material and the consistency findings with before; a difference rolls it back whole.', 'taxmod-stock'),
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'dry_run' => ['type' => 'boolean', 'default' => true],
                    'backup'  => ['type' => 'boolean', 'default' => true],
                    'last'    => ['type' => 'boolean', 'default' => false, 'description' => __('Only read the answer of the last run (or that one is still running); runs nothing.', 'taxmod-stock')],
                ],
                'additionalProperties' => false,
            ],
            // Through the Verbucher: no booking runs beside it, and a stock that reads otherwise afterwards rolls the act back whole.
            'execute_callback'    => fn (mixed $input = null): array|\WP_Error => $this->run(is_array($input) ? $input : [], fn (): array|\WP_Error => Plugin::booking(fn (): array|\WP_Error => $this->answer(is_array($input) ? $input : []))),
            'permission_callback' => static fn (): bool => current_user_can(\Taxmod\WordPress\Rights::MODEL),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false]],
        ]);
    }

    /**
     * ⚠️ *Gemessen 03.12. live: der Lauf dauerte länger als die 60 s des Connectors — er lief auf dem Server weiter, die Antwort war
     * verloren. Darum steht sie danach hier, `last` liest sie, ohne zu sperren.*
     *
     * @param array<string, mixed> $input
     * @param (\Closure(): (array<string, mixed>|\WP_Error))|null $booked the run through the Verbucher; without it, as a check calls it
     * @return array<string, mixed>|\WP_Error
     */
    public function run(array $input, ?\Closure $booked = null): array|\WP_Error
    {
        if (! empty($input['last'])) {
            $last = get_option(self::LAST, null);

            return is_array($last) ? $last : new \WP_Error('taxmod_stock_no_run', __('No conversion has run yet.', 'taxmod-stock'));
        }

        $asked = ['dry_run' => ($input['dry_run'] ?? true) !== false, 'backup' => ($input['backup'] ?? true) !== false];
        update_option(self::LAST, ['state' => 'running', 'since' => gmdate('c')] + $asked, false);

        $answer = $booked !== null ? $booked() : Plugin::booking(fn (): array|\WP_Error => $this->answer($input));

        update_option(self::LAST, ['state' => is_wp_error($answer) ? 'refused' : 'done', 'at' => gmdate('c')] + $asked
            + (is_wp_error($answer) ? ['error' => $answer->get_error_message()] : ['answer' => $answer]), false);

        return $answer;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|\WP_Error
     */
    public function answer(array $input): array|\WP_Error
    {
        try {
            return (new StockService())->convertQuantities(($input['dry_run'] ?? true) !== false, ($input['backup'] ?? true) !== false);
        } catch (StockError | \InvalidArgumentException | \RuntimeException $e) {
            return new \WP_Error('taxmod_stock_refused', $e->getMessage());
        }
    }
}
