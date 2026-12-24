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
            'description'         => 'Stage 1.2 step 1. Compares the stored place stock rows (node «Platzbestand»: lot, place, material, quantity) with what the bookings say and, with dry_run=false, writes the difference in acts of at most 400 operations (a missing row is two): missing rows are created, rows with another quantity set, rows without stock removed. limit (default 1000, 0 = all) caps the rows written per call so a call stays short; call again until left is 0 — each call starts from what still differs, so a call broken off goes on without doubles. dry_run (default true) only counts: missing, extra, quantity, left. Needs the node «Platzbestand» (data act first). The bookings stay the truth; nothing else changes.',
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => ['dry_run' => ['type' => 'boolean', 'default' => true], 'limit' => ['type' => 'integer', 'minimum' => 0, 'default' => 1000]],
                'additionalProperties' => false,
            ],
            'execute_callback'    => static fn (mixed $input = null): mixed => Plugin::booking(static function () use ($input): array|\WP_Error {
                $service = new StockService();

                if (! $service->structure()->hasNode('place_stock')) {
                    return new \WP_Error('taxmod_stock_no_place_stock', 'The node «Platzbestand» is not there yet: run its data act first.');
                }

                try {
                    return $service->buildPlaceStock(! is_array($input) || ($input['dry_run'] ?? true) !== false, 400, max(0, (int) (is_array($input) ? ($input['limit'] ?? 1000) : 1000)));
                } catch (\InvalidArgumentException | \RuntimeException $e) {
                    return new \WP_Error('taxmod_stock_refused', $e->getMessage());
                }
            }),
            // N12: building the stored place stock is a migration, the administrator's.
            'permission_callback' => static fn (): bool => current_user_can(\Taxmod\WordPress\Rights::CONFIGURE),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
        ]);

        // Stage 1.2 step 2 (Stefan 23.12. «Ja, am Platzbestand»; the move gets its own card with a dry run).
        wp_register_ability(self::MOVE, [
            'label'               => __('Move reservations to their place stock', 'taxmod-stock'),
            'description'         => 'Stage 1.2 step 2. Every open reservation position without lot or without place gets lot and place: its own lot where it names one, else the material\'s lots oldest first; per lot the places outside reserved places first (INF-158), only what is not reserved there yet. dry_run (default true): the proposal per position (rows lot/place/quantity, left = what finds no stock). dry_run=false: per position one act — the old position cancelled (Storno), the same Bezug and deadline reserved at the proposed rows; refused names why. Way back: undo_act per act.',
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => ['dry_run' => ['type' => 'boolean', 'default' => true]],
                'additionalProperties' => false,
            ],
            'execute_callback'    => static fn (mixed $input = null): mixed => Plugin::booking(static function () use ($input): array|\WP_Error {
                try {
                    $user = wp_get_current_user();

                    return (new StockService())->moveReservationsToPlaces(! is_array($input) || ($input['dry_run'] ?? true) !== false, current_time('mysql'), $user->display_name);
                } catch (\InvalidArgumentException | \RuntimeException $e) {
                    return new \WP_Error('taxmod_stock_refused', $e->getMessage());
                }
            }),
            // N12 (2.0, Objektmodell): a migration is the administrator's, not the stock role's.
            'permission_callback' => static fn (): bool => current_user_can(\Taxmod\WordPress\Rights::CONFIGURE),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false]],
        ]);

        // Stage 1.2: one Storno building block for every kind of booking.
        wp_register_ability(self::CANCEL, [
            'label'               => __('Cancel a Vorgang', 'taxmod-stock'),
            'description'         => 'Stage 1.2, one Storno for every kind of Vorgang: transaction (the Vorgang id), line (optional, one position of a reservation or count). The kind decides the way back — transfer/relocation, reservation, count, consumption with loss, scrap and build. A sale goes back only with its sale, a receipt only by «Wareneingang rückgängig»: refused (not_cancellable). dry_run (default true) answers kind only; dry_run=false books the Storno (counter-booking with line_reverses) and answers its id.',
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => ['transaction' => ['type' => 'integer', 'minimum' => 1], 'line' => ['type' => 'integer', 'minimum' => 1], 'dry_run' => ['type' => 'boolean', 'default' => true]],
                'required'             => ['transaction'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => static fn (mixed $input = null): mixed => Plugin::booking(static function () use ($input): array|\WP_Error {
                $input = is_array($input) ? $input : [];

                try {
                    // N12 (2.0, Objektmodell): a Storno with consequences — it hits reservations or sales — only for the administrator;
                    // the dry run shows them to anyone who may cancel.
                    if (($input['dry_run'] ?? true) === false && ! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)
                        && (new StockService())->cancelForecast((int) ($input['transaction'] ?? 0))['hits'] !== []) {
                        return new \WP_Error('taxmod_stock_forbidden', __('This Storno hits reservations or sales; only an administrator may book it.', 'taxmod-stock'));
                    }

                    return (new StockService())->cancelDeal((int) ($input['transaction'] ?? 0), isset($input['line']) ? (int) $input['line'] : null, current_time('mysql'), wp_get_current_user()->display_name, ($input['dry_run'] ?? true) === false);
                } catch (\InvalidArgumentException | \RuntimeException $e) {
                    return new \WP_Error('taxmod_stock_refused', $e->getMessage());
                }
            }),
            'permission_callback' => static fn (): bool => current_user_can(\TaxmodStock\WordPress\Admin\StockRights::CANCEL),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false]],
        ]);

        self::registerProjectBoxes();
        self::registerBlock();
        self::registerSuggest();

        // Stage 1.5 «Rücknahme» (question 9, provisional, coordinator 23.12.).
        wp_register_ability(self::RETURN_SALE, [
            'label'               => __('Take a sale back to check', 'taxmod-stock'),
            'description'         => 'Stage 1.5 (question 9, provisional): a sale taken back — the Storno of its goods-out Vorgänge (E28 way back), the goods coming back onto place (default: the first place with the function «Zu klären») to be checked, then put away or booked out as usual. dry_run (default true) answers the place only. dry_run=false answers how many Vorgänge were cancelled. Way back: the Storno of the Storno is not possible — book the goods out again.',
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => ['sale' => ['type' => 'integer', 'minimum' => 1], 'place' => ['type' => 'integer', 'minimum' => 1], 'dry_run' => ['type' => 'boolean', 'default' => true]],
                'required'             => ['sale'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => static fn (mixed $input = null): mixed => Plugin::booking(static function () use ($input): array|\WP_Error {
                $input   = is_array($input) ? $input : [];
                $service = new StockService();
                $place   = (int) ($input['place'] ?? 0) ?: $service->returnCheckPlace();

                if ($place <= 0) {
                    return new \WP_Error('taxmod_stock_no_return_place', 'No place with the function «Zu klären»: name a place.');
                }

                try {
                    return ($input['dry_run'] ?? true) === false
                        ? ['place' => $place, 'cancelled' => $service->cancelSale((int) ($input['sale'] ?? 0), current_time('mysql'), wp_get_current_user()->display_name, $place)]
                        : ['place' => $place, 'dry_run' => true];
                } catch (\InvalidArgumentException | \RuntimeException $e) {
                    return new \WP_Error('taxmod_stock_refused', $e->getMessage());
                }
            }),
            'permission_callback' => static fn (): bool => current_user_can(\TaxmodStock\WordPress\Admin\StockRights::CANCEL),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false]],
        ]);
    }

    /**
     * Stage 1.4, Frage 8 (Stefan 23.12. card «Ja, normale Boxen»): the project boxes under one place («Projekte») move into
     * the shelf, as «Verschieben» in a place's list does — a box with all it holds, a Vorgang «Umlagerung» each, one act. Dry
     * run by default: it names each box with where it stands and where it would go. Way back: the same with from and to swapped.
     */
    private static function registerProjectBoxes(): void
    {
        wp_register_ability(self::PROJECT_BOXES, [
            'label'               => __('Move the project boxes into the shelf', 'taxmod-stock'),
            'description'         => 'Stage 1.4 (question 8, Stefan 2026-12-23 «Ja, normale Boxen»). Lists the project boxes (places bound to a project) standing directly under place `from` and, with dry_run=false, hangs them under place `to` with all they hold, in one act (a Vorgang «Umlagerung» per movable box). `boxes` narrows to these ids. dry_run (default true) answers the boxes with path now and path then. Way back: run again with from and to swapped and the same boxes (a box move is a booking, Storno instead of undo). Contents, project binding and reservations stay.',
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'from'    => ['type' => 'integer', 'minimum' => 1],
                    'to'      => ['type' => 'integer', 'minimum' => 1],
                    'boxes'   => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]],
                    'dry_run' => ['type' => 'boolean', 'default' => true],
                ],
                'required'             => ['from', 'to'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => static fn (mixed $input = null): mixed => Plugin::booking(static function () use ($input): array|\WP_Error {
                $input   = is_array($input) ? $input : [];
                $service = new StockService();
                [$from, $to] = [(int) ($input['from'] ?? 0), (int) ($input['to'] ?? 0)];
                $tree    = $service->locationTree();
                $only    = array_map('intval', (array) ($input['boxes'] ?? []));
                $boxes   = array_values(array_filter(array_keys($service->projectBoxes()), static fn (int $box): bool => $tree->parentOf($box) === $from && ($only === [] || in_array($box, $only, true))));

                if ($from === $to || ! isset($tree->labels()[$to])) {
                    return new \WP_Error('taxmod_stock_bad_target', 'Name another existing place as `to`.');
                }

                $plan = array_map(static fn (int $box): array => ['box' => $box, 'now' => $tree->pathOf($box), 'then' => $tree->pathOf($to) . ' › ' . $tree->titleOf($box)], $boxes);

                if (($input['dry_run'] ?? true) !== false || $boxes === []) {
                    return ['dry_run' => true, 'boxes' => $plan];
                }

                try {
                    $answer = $service->movePlaces($boxes, $to, current_time('Y-m-d'), 'Projektboxen ins Regal');
                } catch (\InvalidArgumentException | \RuntimeException $e) {
                    return new \WP_Error('taxmod_stock_refused', $e->getMessage());
                }

                return ['boxes' => $plan, 'act' => $answer['act'] ?? null];
            }),
            'permission_callback' => static fn (): bool => current_user_can(\TaxmodStock\WordPress\Admin\StockRights::ofKind('ort')),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    /** Stage 1.2 «Sperren mit Grund» (provisional; needs the fields lot_block_reason / location_block_reason, model act with its card). */
    private static function registerBlock(): void
    {
        wp_register_ability(self::BLOCK, [
            'label'               => __('Block or release a lot or place', 'taxmod-stock'),
            'description'         => 'Stage 1.2 («Sperren mit Grund»). Blocks a lot (`lot`) or a place (`place`, every lot lying there) with `reason`; an empty reason releases it. A blocked lot cannot be moved, used, sold or reserved and is left out of «Verfügbar»; the refusal names the reason. One act; way back: the same call with an empty reason, or undo the act. Refused while the model lacks the field.',
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'lot'    => ['type' => 'integer', 'minimum' => 1],
                    'place'  => ['type' => 'integer', 'minimum' => 1],
                    'reason' => ['type' => 'string', 'description' => 'Why it is blocked; empty releases'],
                ],
                'required'             => ['reason'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => static fn (mixed $input = null): mixed => Plugin::booking(static function () use ($input): array|\WP_Error {
                $input = is_array($input) ? $input : [];
                [$lot, $place] = [(int) ($input['lot'] ?? 0), (int) ($input['place'] ?? 0)];

                if (($lot > 0) === ($place > 0)) {
                    return new \WP_Error('taxmod_stock_bad_input', 'Name either `lot` or `place`.');
                }

                try {
                    $answer = (new StockService())->setBlock($place > 0 ? 'location' : 'lot', $place > 0 ? $place : $lot, (string) ($input['reason'] ?? ''));
                } catch (\InvalidArgumentException | \RuntimeException $e) {
                    return new \WP_Error('taxmod_stock_refused', $e->getMessage());
                }

                return ['blocked' => trim((string) ($input['reason'] ?? '')) !== '', 'act' => $answer['act'] ?? null];
            }),
            'permission_callback' => static fn (): bool => current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    public const BLOCK = 'taxmod-stock/block';

    public const SUGGEST = 'taxmod-stock/suggest-material';

    /** Stage 1.6 «Material vorschlagen» (provisional): read only. */
    private static function registerSuggest(): void
    {
        wp_register_ability(self::SUGGEST, [
            'label'               => __('Suggest a material for an order item', 'taxmod-stock'),
            'description'         => 'Stage 1.6 (KI-Konzept «Material vorschlagen»). For the order item `purchase`, the materials it may be: earlier order items of the same title with a material (reason same_title), then the modeller\'s similarity rule (name/identifier). When the AI is on (Lager settings: key + monthly limit), `ai` holds its verdict {case: same|similar|none, candidate, differences[{field, candidate_value, bought_value}], note}; otherwise `ai` is null and `ai_note` says why when a call failed. Writes nothing; assigning stays «Zuordnen».',
            'category'            => 'taxmod',
            'input_schema'        => ['type' => 'object', 'properties' => ['purchase' => ['type' => 'integer', 'minimum' => 1]], 'required' => ['purchase'], 'additionalProperties' => false],
            'execute_callback'    => static function (mixed $input = null): array|\WP_Error {
                try {
                    return (new StockService())->suggestMaterial((int) ((is_array($input) ? $input : [])['purchase'] ?? 0));
                } catch (\InvalidArgumentException | \RuntimeException $e) {
                    return new \WP_Error('taxmod_stock_refused', $e->getMessage());
                }
            },
            'permission_callback' => static fn (): bool => current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    public const PROJECT_BOXES = 'taxmod-stock/project-boxes-to-shelf';

    public const MOVE = 'taxmod-stock/reservations-to-places';

    public const CANCEL = 'taxmod-stock/cancel';

    public const RETURN_SALE = 'taxmod-stock/return-sale';
}
