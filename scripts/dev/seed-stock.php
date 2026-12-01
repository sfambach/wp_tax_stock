<?php declare(strict_types=1);
/**
 * Seeds a local test WordPress with the stock model (Prüftor 01.12.): refuses any site that is not localhost or 127.0.0.1,
 * writes the ids into the option taxmod_stock_structure, and a second run writes nothing.
 *
 *     php scripts/dev/seed-stock.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller and this module active (WP_ROOT overrides the path). Runs once before the boundary checks,
 * outside their no-write bracket; other modules' seeds (manufacturing) run after it.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/lib/seed.php';

use TaxmodStock\WordPress\StockService;

try {
    taxmod_seed_guard();
    $written = taxmod_seed_model(__DIR__ . '/seed/stock-model.json', StockService::OPTION, __DIR__ . '/../../structure-live.json');
} catch (SeedRefused $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}

printf("seed-stock: %d changes written\n", $written);
exit(0);
