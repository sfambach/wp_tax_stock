<?php declare(strict_types=1);

namespace TaxmodStock\WordPress;

use TaxmodStock\Core\Consistency;

/**
 * The check of the bookings as an ability, read only: what does not add up — a lot below nothing, an Umbuchung ≠ 0, a suspected
 * double booking, a line without lot or Vorgang (his word 2026-11-30 19:16). Corrections go as a card through the WP upload.
 *
 * @see Consistency
 */
final class ConsistencyAbility
{
    public const NAME = 'taxmod-stock/consistency';

    /** How far back Vorgänge are compared by default. */
    private const DAYS = 28;

    /** At most this many rows per kind of finding; `counts` still counts them all. */
    private const LIMIT = 200;

    public function register(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        wp_register_ability(self::NAME, [
            'label'               => __('Check the stock bookings', 'taxmod-stock'),
            'description'         => __('Read only. Lists what in the stock bookings does not add up: negative (lot below nothing at a place, always the whole stock), unbalanced (Umbuchung whose lines per lot do not sum to nothing), doubles (Vorgänge of the same kind, day and reference with the same lots, quantities and places — suspected second click), orphans (line without lot or without Vorgang), overbooked (purchase whose lots took in more than its quantity), import_and_stored (lot still on a Wareneingang place while the same material lies stored as another lot of that purchase, or of none counted since), same_purchase (two received purchases of one material, day and quantity in different orders or without one). The same check runs every night and after an update; the cockpit tile «Konsistenz» shows its last answer. days 1–366 (default 28): how far back Vorgänge are compared. At most 200 rows per kind; counts has all, more names how many per kind were left out.', 'taxmod-stock'),
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => ['days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 366, 'default' => self::DAYS]],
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
        $days  = min(366, max(1, (int) ($input['days'] ?? self::DAYS)));
        $since = gmdate('Y-m-d', time() - $days * DAY_IN_SECONDS);

        try {
            $found = (new StockService())->consistency($since);
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            return new \WP_Error('taxmod_stock_refused', $e->getMessage());
        }

        $answer = ['since' => $since, 'counts' => array_map('count', $found)];

        // Prüftor 2026-11-30: at most LIMIT rows per kind; `more` names what was left out.
        foreach ($found as $kind => $rows) {
            $answer[$kind] = array_slice($rows, 0, self::LIMIT);

            if (count($rows) > self::LIMIT) {
                $answer['more'][$kind] = count($rows) - self::LIMIT;
            }
        }

        return $answer;
    }
}
