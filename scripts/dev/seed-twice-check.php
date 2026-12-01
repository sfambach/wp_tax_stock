<?php declare(strict_types=1);
/**
 * The stock seed run twice writes nothing the second time (Prüftor 01.12.): counted before and after, and a site that is not
 * this machine is refused.
 *
 *     php scripts/dev/seed-twice-check.php [path/to/wordpress]
 *
 * Seeds a local test WordPress if it is not seeded yet, then runs the seed again and expects 0 changes, the same number of
 * nodes, fields and records, and the option and the shared roles unchanged.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/lib/seed.php';

use TaxmodStock\WordPress\StockService;

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$count = static function (): array {
    global $wpdb;

    $out = [];
    foreach (['taxmod_nodes', 'taxmod_relations', 'taxmod_node_records', 'taxmod_relation_records'] as $table) {
        $out[$table] = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}{$table}");
    }

    return $out;
};

$seed = static fn (): int => taxmod_seed_model(__DIR__ . '/seed/stock-model.json', StockService::OPTION, __DIR__ . '/../../structure-live.json');

try {
    taxmod_seed_guard();
    $seed();
} catch (SeedRefused $e) {
    echo 'seed-twice-check: ' . $e->getMessage() . "\n";
    exit(1);
}

$before  = $count();
$options = [get_option(StockService::OPTION), get_option('taxmod_roles')];
$second  = $seed();
$after   = $count();

$pruefe($second === 0, "the second run writes nothing ({$second})");
$pruefe($before === $after, 'nodes, fields and records stay as many: ' . json_encode($after));
$pruefe($options === [get_option(StockService::OPTION), get_option('taxmod_roles')], 'the option and the shared roles point at the same ids');

$live = static fn (): string => 'https://www.example.org';
add_filter('pre_option_siteurl', $live);
try {
    taxmod_seed_guard();
    $pruefe(false, 'a site that is not local is refused');
} catch (SeedRefused) {
    $pruefe($count() === $after, 'a site that is not local is refused, nothing written');
}
remove_filter('pre_option_siteurl', $live);

echo $bad === 0 ? "seed-twice-check: green\n" : "seed-twice-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
