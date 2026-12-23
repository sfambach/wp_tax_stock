<?php declare(strict_types=1);

/**
 * Stage 1.3, Frage 2 (provisional): the shops of the open demands asked at night — off by default, scheduled once the option is
 * set and unscheduled again without it; the run reads as the scheduled reader and writes nothing to the model.
 *
 *     WP_ROOT=… php scripts/dev/night-offers-check.php
 */

define('DOING_CRON', true);
define('WP_USE_THEMES', false);

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

require rtrim($wordpress, '/') . '/wp-load.php';

// No trace after the run: without the bracket its reads left the stock's roles adopted in the shared role table, and the
// next check of the same CI shard read a site whose roles it had not built (workplace-places-check, 23.12.).
$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';

use TaxmodStock\WordPress\NightOffers;

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};
$before = get_option(NightOffers::OPTION, null);

delete_option(NightOffers::OPTION);
wp_clear_scheduled_hook(NightOffers::HOOK);
do_action('init');
$pruefe(wp_next_scheduled(NightOffers::HOOK) === false, 'off by default: nothing scheduled');

update_option(NightOffers::OPTION, 1, false);
do_action('init');
$pruefe(wp_next_scheduled(NightOffers::HOOK) !== false, 'on: scheduled nightly');

$acts = (int) $GLOBALS['wpdb']->get_var("SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}taxmod_changelog");
do_action(NightOffers::HOOK);
$last = (array) get_option(NightOffers::LAST, []);
$pruefe(isset($last['at'], $last['demands'], $last['next']), 'the run keeps its answer');
$pruefe((int) $GLOBALS['wpdb']->get_var("SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}taxmod_changelog") === $acts, 'the run writes nothing to the model');

update_option(NightOffers::OPTION, 0, false);
do_action('init');
$pruefe(wp_next_scheduled(NightOffers::HOOK) === false, 'off again: unscheduled');

$before === null ? delete_option(NightOffers::OPTION) : update_option(NightOffers::OPTION, $before, false);

echo $bad === 0 ? "night-offers-check: green\n" : "night-offers-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
