<?php declare(strict_types=1);

namespace TaxmodStock\WordPress;

use TaxmodStock\Core\Consistency;

/**
 * The check of the bookings (D-1605) run without anyone asking: every night after the backup, and once after an update of the
 * stock, the modeller or its schema. The last answer is kept so the cockpit can show it without checking in a page view.
 *
 * ```mermaid
 * flowchart LR
 *   N["nachts 04:00"] --> R["Consistency::findings"]
 *   U["neue Fassung / Schema"] --> R
 *   K["«Jetzt prüfen», nach Korrektur"] --> R
 *   R --> O["letztes Ergebnis"] --> C["Cockpit-Kachel · Befundliste"]
 * ```
 *
 * The kept answer is derived and may be thrown away at any time; nothing reads it as the truth about the stock.
 *
 * @see Consistency
 */
final class ConsistencyWatch
{
    public const HOOK = 'taxmod_stock_consistency_night';

    /** One run soon, after an update or a correction — in cron, never in the page view that asked for it. */
    public const HOOK_ONCE = 'taxmod_stock_consistency_once';

    public const OPTION = 'taxmod_stock_consistency_last';

    /** How far back Vorgänge are compared for doubles, as the ability's default. */
    public const DAYS = 28;

    /** At most this many rows per kind are kept; `counts` still counts them all. */
    public const LIMIT = 200;

    public static function boot(): void
    {
        add_action('init', static function (): void {
            if (! is_admin() && ! wp_doing_cron()) {
                return;
            }

            if (! wp_next_scheduled(self::HOOK)) {
                wp_schedule_event(self::nextNight(), 'daily', self::HOOK);
            }

            if (self::isStale()) {
                self::soon();
            }
        });
        // D-1805 (INF-159, Stefan 22.12. «Eigener Leser für nachts»): cron has no user, so the run reads the model as the
        // scheduled reader of its own hook — read only; «Jetzt prüfen» and catchUp read as the user who asked.
        add_filter('taxmod_scheduled_readers', static fn (array $readers): array => $readers + [
            self::HOOK      => __('Stock: consistency check at night', 'taxmod-stock'),
            self::HOOK_ONCE => __('Stock: consistency check after an update', 'taxmod-stock'),
        ]);
        add_action(self::HOOK, static fn () => \Taxmod\WordPress\ModelDoor::asScheduledReader(self::HOOK, static fn (): array => self::run()));
        add_action(self::HOOK_ONCE, static fn () => \Taxmod\WordPress\ModelDoor::asScheduledReader(self::HOOK_ONCE, static fn (): array => self::run()));
    }

    /** Asks for one run in the next cron, unless one is waiting already. */
    public static function soon(): void
    {
        if (! wp_next_scheduled(self::HOOK_ONCE)) {
            wp_schedule_single_event(time(), self::HOOK_ONCE);
        }
    }

    /**
     * Checks and keeps the answer.
     *
     * @return array<string, mixed> what was kept
     */
    public static function run(): array
    {
        $since = gmdate('Y-m-d', time() - self::DAYS * DAY_IN_SECONDS);
        $kept  = ['at' => time(), 'since' => $since, 'versions' => self::versions()];

        try {
            $found = (new StockService())->consistency($since);
            $kept += ['counts' => array_map('count', $found), 'rows' => array_map(static fn (array $rows): array => array_slice($rows, 0, self::LIMIT), $found)];
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            $kept += ['error' => $e->getMessage()];
        }

        update_option(self::OPTION, $kept, false);

        // Stage 1.7: findings go to Home Assistant when that event is ticked.
        $total = isset($kept['counts']) ? (int) array_sum($kept['counts']) : 0;

        if ($total > 0) {
            do_action(Notify\HomeAssistant::ACTION, 'consistency_findings', __('Stock check: findings', 'taxmod-stock'),
                sprintf(/* translators: %d: findings */ _n('%d finding in the bookings.', '%d findings in the bookings.', $total, 'taxmod-stock'), $total), Admin\ConsistencyPage::url());
        }

        return $kept;
    }

    /**
     * The last answer; empty before the first run.
     *
     * @return array{at?: int, since?: string, versions?: array<string, string>, counts?: array<string, int>, rows?: array<string, list<array<string, mixed>>>, error?: string}
     */
    public static function last(): array
    {
        $kept = get_option(self::OPTION, []);

        return is_array($kept) ? $kept : [];
    }

    /** The number of findings of the last run, null before the first or after a failed one. */
    public static function total(): ?int
    {
        $last = self::last();

        return isset($last['counts']) && ! isset($last['error']) ? (int) array_sum($last['counts']) : null;
    }

    /**
     * e2e 0.64.305: an update put in without a request that runs cron (WP-CLI, a host without cron) left the tile at «Noch nicht
     * geprüft». The first page that shows the answer checks itself when the kept one belongs to other versions — once: a
     * second view while it runs, or after it failed, waits for cron rather than checking again.
     */
    public static function catchUp(): void
    {
        if (! self::isStale() || get_transient(self::RUNNING) !== false) {
            return;
        }

        set_transient(self::RUNNING, 1, 10 * MINUTE_IN_SECONDS);

        try {
            self::run();
        } finally {
            delete_transient(self::RUNNING);
        }
    }

    private const RUNNING = 'taxmod_stock_consistency_running';

    /** Whether the stock, the modeller or the modeller's schema changed since the last run, or none ran yet. */
    private static function isStale(): bool
    {
        return (self::last()['versions'] ?? null) !== self::versions();
    }

    /** @return array<string, string> */
    private static function versions(): array
    {
        return [
            'stock'    => (string) TAXMOD_STOCK_VERSION,
            'modeller' => \Taxmod\WordPress\Plugin::VERSION,
            // The modeller's Schema::VERSION_OPTION, named here so the 3,700-line schema is not compiled on every admin page (D-1187).
            'schema'   => (string) get_option('taxmod_schema_version', ''),
        ];
    }

    /** After the modeller's night copy at 03:00 (D-1407), so both never run at once on the shared host. */
    private static function nextNight(): int
    {
        $night = new \DateTimeImmutable('today 04:00', wp_timezone());

        return ($night->getTimestamp() > time() ? $night : $night->modify('+1 day'))->getTimestamp();
    }
}
