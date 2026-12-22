<?php declare(strict_types=1);

/**
 * Load time 22.12. (live page times after modeller 0.2.445): «assign material» and «put away» in the goods-in write where each
 * receipt is planned to go (`StockService::planPlaces`, option taxmod_stock_planned_places) on every post. Unnamed, that option
 * moved the modeller's snapshot generation, and the page after every goods-in act read the large Lager nodes anew. Named through
 * the modeller's filter `taxmod_quiet_options` it keeps the generation; a real Lager setting saved by a form still moves it.
 * Slot 4, K7: the same post also wrote the option into the chronicle as «setting changed», and a row of that kind leaves the
 * chronicle window unknown; named through `taxmod_settings_journal_skip` it stays out, a real setting is still journalled.
 *
 *     php scripts/dev/quiet-options-check.php /path/to/wordpress
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require $modeller . '/scripts/dev/lib/no-write.php';

use Taxmod\WordPress\Persistence\ShapeSnapshots;
use TaxmodStock\WordPress\Plugin;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

$filters = apply_filters(Plugin::QUIET_OPTIONS_FILTER, []);
$check(is_array($filters) && in_array(StockService::PLANNED_PLACES, $filters, true), 'the stock names its planned places as quiet');
$check(is_array($filters) && array_diff(['taxmod_stock_consistency_last', 'taxmod_stock_branch_move_failures', 'taxmod_stock_quantity_conversion_last'], $filters) === [],
    'and its other process options: the last consistency run, the branch move note, the last quantity conversion');
$check(is_array($filters) && array_intersect([StockService::PRICE_WARN_PERCENT, StockService::OPTION, StockService::VIEWS], $filters) === [], 'but none of its settings');
$skipped = apply_filters(Plugin::JOURNAL_SKIP_FILTER, []);
$check(is_array($skipped) && array_diff(Plugin::QUIET_OPTIONS, $skipped) === [], 'the same names are state for the settings journal');
$check(is_array($skipped) && array_intersect([StockService::PRICE_WARN_PERCENT, StockService::OPTION, StockService::VIEWS], $skipped) === [], 'but none of its settings');

if (! defined(ShapeSnapshots::class . '::QUIET_FILTER')) {
    // Until the modeller with the filter is released every such act moves the generation, as it did before.
    echo "  SKIP this modeller asks no filter for quiet options: the generation moves as before\n";
    exit($bad === 0 ? 0 : 1);
}

$check(ShapeSnapshots::QUIET_FILTER === Plugin::QUIET_OPTIONS_FILTER, 'the stock uses the modeller\'s filter name');

global $wpdb;
$generation = static fn (): string => (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", ShapeSnapshots::GENERATION));
$act        = static function (callable $write) use ($generation): array {
    // As a fresh request: nothing written in it yet.
    (new ReflectionProperty(\Taxmod\WordPress\Persistence\Query::class, 'modelWritten'))->setValue(null, 0);
    ShapeSnapshots::forgetRequest();
    $before = $generation();
    $page   = $GLOBALS['pagenow'] ?? '';
    // As the goods-in form posts: through admin-post.php, where the settings journal listens.
    $GLOBALS['pagenow']        = 'admin-post.php';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $write();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $GLOBALS['pagenow']        = $page;
    ShapeSnapshots::endOfRequest();

    return [$before, $generation()];
};

// Warmed before the act: the first read of the structure under a new version shares the roles once (an option; live: once per update).
$stock = new StockService();
$stock->planPlaces([999999999 => 0]);
$journalled = static fn (string $option): int => (int) $wpdb->get_var($wpdb->prepare(
    'SELECT COUNT(*) FROM ' . $wpdb->prefix . "taxmod_changelog WHERE owner_kind = 'option' AND owner_id = %d",
    crc32($option)
));
$rows = $journalled(StockService::PLANNED_PLACES);
// A plan that really changes: a stored entry the act forgets (an unchanged option fires no hook).
update_option(StockService::PLANNED_PLACES, [999999998 => 1], false);
[$before, $after] = $act(static fn () => $stock->planPlaces([999999998 => 0]));
$check(! isset(get_option(StockService::PLANNED_PLACES, [])[999999998]), 'the act did change the planned places');
$check($before === $after, '«assign material»/«put away» planning places keeps the generation', "{$before} → {$after}");
$check($journalled(StockService::PLANNED_PLACES) === $rows, 'and writes no «setting changed» into the chronicle', ($journalled(StockService::PLANNED_PLACES) - $rows) . ' rows');
$setting = $journalled(StockService::PRICE_WARN_PERCENT);

[$before, $after] = $act(static fn () => update_option(StockService::PRICE_WARN_PERCENT, (int) get_option(StockService::PRICE_WARN_PERCENT, 0) + 1, false));
$check($before !== $after, 'a stock setting saved by a form still moves it', "{$before} → {$after}");
$check($journalled(StockService::PRICE_WARN_PERCENT) > $setting, 'and is still journalled as a setting changed');

echo $bad === 0 ? "all green\n" : "{$bad} FAILED\n";
exit($bad === 0 ? 0 : 1);
