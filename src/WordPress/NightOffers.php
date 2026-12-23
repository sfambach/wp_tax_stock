<?php declare(strict_types=1);

namespace TaxmodStock\WordPress;

/**
 * Stage 1.3, Frage 2 (provisional after the recommendation «Knopf + nachts»): the shops of every open demand asked at night as
 * «Query all shops» does, so the demand opens with today's prices. Off until the option is set; the button stays. It only
 * fills the kept cart offers (a transient), never the model, and orders nothing. A run takes at most {@see self::BUDGET}
 * seconds and goes on the next night where it stopped.
 */
final class NightOffers
{
    public const HOOK = 'taxmod_stock_night_offers';

    /** 1: ask at night; 0 (default): only on the button. */
    public const OPTION = 'taxmod_stock_night_offers';

    /** Where the last run stopped and what it found — derived, may be thrown away. */
    public const LAST = 'taxmod_stock_night_offers_last';

    public const BUDGET = 120.0;

    public static function boot(): void
    {
        add_action('init', static function (): void {
            if (! is_admin() && ! wp_doing_cron()) {
                return;
            }

            $on   = (int) get_option(self::OPTION, 0) === 1;
            $next = wp_next_scheduled(self::HOOK);

            if ($on && ! $next) {
                $night = new \DateTimeImmutable('today 03:00', wp_timezone());
                wp_schedule_event(($night->getTimestamp() > time() ? $night : $night->modify('+1 day'))->getTimestamp(), 'daily', self::HOOK);
            } elseif (! $on && $next) {
                wp_clear_scheduled_hook(self::HOOK);
            }
        });
        add_filter('taxmod_scheduled_readers', static fn (array $readers): array => $readers + [self::HOOK => __('Stock: shop offers at night', 'taxmod-stock')]);
        add_action(self::HOOK, static fn () => \Taxmod\WordPress\ModelDoor::asScheduledReader(self::HOOK, static fn (): array => self::run()));
    }

    /** @return array{at: int, demands: int, found: int, asked: int, next: int} */
    public static function run(?StockService $stock = null, float $budget = self::BUDGET): array
    {
        $stock  = $stock ?? new StockService();
        $orders = $stock->table('order');
        $buy    = $stock->purchasing();
        $last   = (array) get_option(self::LAST, []);
        $from   = (int) ($last['next'] ?? 0);
        $until  = microtime(true) + $budget;
        $out    = ['at' => time(), 'demands' => 0, 'found' => 0, 'asked' => 0, 'next' => 0];
        $open   = array_values(array_filter(array_map('intval', $orders->ids()), static fn (int $order): bool => $buy->isDemand($order, $orders)));
        sort($open);
        // Where the last night stopped first, then from the start again.
        $open = [...array_filter($open, static fn (int $d): bool => $d >= $from), ...array_filter($open, static fn (int $d): bool => $d < $from)];

        foreach ($open as $demand) {
            if (microtime(true) > $until) {
                $out['next'] = $demand;
                break;
            }

            $firms = $stock->askedFirms($demand);

            if ($firms === []) {
                continue;
            }

            $out['demands']++;

            foreach ($firms as $firm) {
                $api           = $stock->askShopApi($demand, (int) $firm, $until);
                $out['found'] += $api['found'];
                $out['asked'] += $api['asked'];
            }
        }

        update_option(self::LAST, $out, false);

        return $out;
    }
}
