<?php declare(strict_types=1);

namespace TaxmodStock\WordPress;

/**
 * Stage 1.3, Frage 2 (provisional after the recommendation «Knopf + nachts»): the shops of every open demand asked at night as
 * «Query all shops» does, so the demand opens with today's prices. Off until the option is set; the button stays. It only
 * fills the kept cart offers (a transient) and the price at the source, and orders nothing. A run takes at most
 * {@see self::BUDGET} seconds and goes on the next night where it stopped.
 *
 * Stefan 28.12. (Karte «Alles in einer Stufe»): «langsam im Hintergrund … alle Viertelstunde, bis alles da ist» — mode
 * {@see self::STEADY} asks every quarter of an hour, at most {@see self::PER_SHOP} searches per shop and run, so the shops
 * are never flooded; a new demand is reached at the next quarter hour. What a shop already priced is skipped.
 */
final class NightOffers
{
    public const HOOK = 'taxmod_stock_night_offers';

    /** 1: ask at night; 2: every quarter hour, a few at a time; 0 (default): only on the button. */
    public const OPTION = 'taxmod_stock_night_offers';

    public const OFF = 0;
    public const NIGHT = 1;
    public const STEADY = 2;

    /** The cron schedule of {@see self::STEADY}. */
    public const QUARTER = 'taxmod_quarter_hour';

    /** Searches per shop and quarter hour in {@see self::STEADY}: eight an hour, about 200 a day per shop. */
    public const PER_SHOP = 2;

    /** Seconds a quarter-hour run may take: well inside one cron request on Strato. */
    public const STEADY_BUDGET = 20.0;

    /** Where the last run stopped and what it found — derived, may be thrown away. */
    public const LAST = 'taxmod_stock_night_offers_last';

    public const BUDGET = 120.0;

    public static function boot(): void
    {
        add_action('init', static function (): void {
            if (! is_admin() && ! wp_doing_cron()) {
                return;
            }

            $mode = self::mode();
            $want = match ($mode) {
                self::NIGHT  => 'daily',
                self::STEADY => self::QUARTER,
                default      => null,
            };
            $next = wp_next_scheduled(self::HOOK);
            $now  = $next ? wp_get_schedule(self::HOOK) : false;

            if ($next && $now !== $want) {
                // Mode changed (or off): the old schedule goes, the new one starts below.
                wp_clear_scheduled_hook(self::HOOK);
                $next = false;
            }

            if ($want === 'daily' && ! $next) {
                $night = new \DateTimeImmutable('today 03:00', wp_timezone());
                wp_schedule_event(($night->getTimestamp() > time() ? $night : $night->modify('+1 day'))->getTimestamp(), 'daily', self::HOOK);
            } elseif ($want === self::QUARTER && ! $next) {
                wp_schedule_event(time() + 60, self::QUARTER, self::HOOK);
            }
        });
        add_filter('cron_schedules', static fn (array $schedules): array => $schedules + [self::QUARTER => ['interval' => 15 * MINUTE_IN_SECONDS, 'display' => __('Every quarter hour', 'taxmod-stock')]]);
        add_filter('taxmod_scheduled_readers', static fn (array $readers): array => $readers + [self::HOOK => __('Stock: shop offers at night', 'taxmod-stock')]);
        add_action(self::HOOK, static fn () => \Taxmod\WordPress\ModelDoor::asScheduledReader(self::HOOK, static fn (): array => self::mode() === self::STEADY
            ? self::run(null, self::STEADY_BUDGET, self::PER_SHOP)
            : self::run()));
    }

    public static function mode(): int
    {
        $mode = (int) get_option(self::OPTION, self::OFF);

        return in_array($mode, [self::NIGHT, self::STEADY], true) ? $mode : self::OFF;
    }

    /**
     * @param int $perShop at most this many searches per shop in this run, 0 for no limit
     * @return array{at: int, demands: int, found: int, asked: int, next: int, day: string, blind: array<int, int>, seen: array<int, bool>, proposed: int}
     */
    public static function run(?StockService $stock = null, float $budget = self::BUDGET, int $perShop = 0): array
    {
        $stock  = $stock ?? new StockService();
        $orders = $stock->table('order');
        $buy    = $stock->purchasing();
        $last   = (array) get_option(self::LAST, []);
        $from   = (int) ($last['next'] ?? 0);
        $until  = microtime(true) + $budget;
        $out    = ['at' => time(), 'demands' => 0, 'found' => 0, 'asked' => 0, 'next' => 0, 'day' => wp_date('Y-m-d'), 'blind' => []];
        // A shop that answered five searches today without one offer of its own has no API here (Reichelt, a shop by cart file):
        // it is left out until tomorrow, so the quarter hours do not ask every module for it again and again.
        $blind  = ($last['day'] ?? '') === $out['day'] && is_array($last['blind'] ?? null) ? array_map('intval', $last['blind']) : [];
        // Stefan 30.12. (TME left out all day after five numbers it does not carry): a shop that answered once today with an
        // offer of its own has an API — numbers it does not carry never make it «blind».
        $seen   = ($last['day'] ?? '') === $out['day'] && is_array($last['seen'] ?? null) ? array_map('boolval', $last['seen']) : [];
        $open   = array_values(array_filter(array_map('intval', $orders->ids()), static fn (int $order): bool => $buy->isDemand($order, $orders)));
        sort($open);
        // Where the last night stopped first, then from the start again.
        $open = [...array_filter($open, static fn (int $d): bool => $d >= $from), ...array_filter($open, static fn (int $d): bool => $d < $from)];

        $used = [];

        foreach ($open as $demand) {
            if (microtime(true) > $until) {
                $out['next'] = $demand;
                break;
            }

            $asked = array_map('intval', $stock->askedFirms($demand));
            $asked = array_values(array_filter($asked, static fn (int $firm): bool => ($blind[$firm] ?? 0) < 5));
            $firms = array_values(array_filter($asked, static fn (int $firm): bool => $perShop === 0 || ($used[$firm] ?? 0) < $perShop));

            if ($asked === []) {
                continue;
            }

            if ($firms === []) {
                // Every shop of this demand had its share: the next quarter hour starts here.
                $out['next'] = $demand;
                break;
            }

            $out['demands']++;

            foreach ($firms as $firm) {
                $api           = $stock->askShopApi($demand, $firm, $until, $perShop === 0 ? 0 : $perShop - ($used[$firm] ?? 0));
                $used[$firm]   = ($used[$firm] ?? 0) + $api['asked'];

                if ($api['api']) {
                    $seen[$firm] = true;
                    unset($blind[$firm]);
                } elseif ($api['asked'] > 0 && ! isset($seen[$firm])) {
                    $blind[$firm] = ($blind[$firm] ?? 0) + $api['asked'];
                }
                $out['found'] += $api['found'];
                $out['asked'] += $api['asked'];
            }
        }

        // Stefan 28.12.: a material without any number is never found — the AI proposes one meanwhile, a few per run, so the
        // proposal stands when he opens the demand; taking it over stays his.
        $out['proposed'] = 0;

        if ($perShop > 0 && \TaxmodStock\WordPress\Ai\Assistant::usable()) {
            foreach ($open as $demand) {
                if (microtime(true) > $until || $out['proposed'] >= self::PER_SHOP) {
                    break;
                }

                $out['proposed'] += $stock->numberSuggestions($demand, true, $until, self::PER_SHOP - $out['proposed'])['asked'];
            }
        }

        $out['blind'] = $blind;
        $out['seen']  = $seen;
        update_option(self::LAST, $out, false);

        return $out;
    }
}
