<?php declare(strict_types=1);

/**
 * Plan 2.0 B9 (provisional): a lot at a place prints as «S-<row>», the code of its stored place stock row; the scan page and the
 * scan links resolve it. Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/place-stock-label-check.php [path/to/wordpress]
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\Core\InventoryRow;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$neu  = (new StockService())->createThing('__Platzbestand Teil', (int) $r['teile']);
$alt  = (new StockService())->bookInventory([new InventoryRow($neu, null, '__Platzbestand Teil', '7', null, '', null)], '2026-12-23', 'Inventur vor dem Knoten');
$lotA = (int) ((new StockService())->ledger()->lotsOf($neu)[0] ?? 0);

// The data act of the node «Platzbestand» (plan-2.0/etappe-1.2-akt-platzbestand.md), here in the clamp.
$ps = (array) ($apply([
    ['op' => 'create_node', 'ref' => 'ps', 'name' => '__Platzbestand', 'parent' => (string) $r['stock']],
    $field('ps_lot', '@ps', 'Bestandsposten', (string) $r['lot'], 'aggregation', '1..1'),
    $field('ps_lo', '@ps', 'Lagerort', (string) $r['lo'], 'aggregation', '1..1'),
    $field('ps_mat', '@ps', 'Material', 402, 'aggregation', '1..1'),
    $field('ps_menge', '@ps', 'Menge', $decimal, 'composition', '1..1'),
])['refs'] ?? []);
update_option(StockService::OPTION, array_replace_recursive((array) get_option(StockService::OPTION), [
    'nodes'  => ['place_stock' => (int) $ps['ps']],
    'fields' => ['place_stock_lot' => (int) $ps['ps_lot'], 'place_stock_location' => (int) $ps['ps_lo'], 'place_stock_thing' => (int) $ps['ps_mat'], 'place_stock_quantity' => (int) $ps['ps_menge']],
]));

$s = (new StockService())->structure();
$pruefe($s->hasNode('place_stock') && StockService::placeStockKept($s), 'the node «Platzbestand» is known and kept');

// Before the migration: the lot booked earlier has no row — the nightly comparison names it.
$befund = (new StockService())->consistency('2026-12-01')['place_stock'] ?? null;

// Plan 2.0 B9: a lot counted after the node has its row; its label at that place is «S-<row>», and the code names the row.
(new StockService())->bookInventory([new InventoryRow($neu, null, '__Platzbestand Teil', '5', null, '', null)], '2026-12-23', 'Inventur');
$lots = (new StockService())->ledger()->lotsOf($neu);
$lot  = (int) end($lots);
$home = (int) (new StockService())->ledger()->homeOf($lot);
$row  = (new StockService())->placeStockRowAt($lot, $home);
$pruefe($row > 0, 'the lot at its place has a stored row ' . $row);
$named = (new StockService())->placeStockRow($row);
$pruefe($named !== null && $named['lot'] === $lot && $named['place'] === $home && $named['thing'] === $neu && abs($named['quantity'] - 5.0) < 1e-9, 'S-' . $row . ' names lot, place, material and 5');
$pruefe((new StockService())->placeStockRow($neu) === null, 'a material id is no place stock row');

$items = (new ReflectionMethod(\TaxmodStock\WordPress\Admin\StockPage::class, 'labelItems'))->invoke(null, [$lot . ':' . $home . ':' . $neu, (string) $neu]);
$pruefe($items === [[$neu, $lot, $home], [$neu, 0, 0]], 'a ticked lot keeps its place for the label');

$_GET[\TaxmodStock\WordPress\Admin\ScanPage::FIELD] = 'S-' . $row;
$page = (new \TaxmodStock\WordPress\Admin\ScanPage())->render();
$pruefe(str_contains($page, '__Platzbestand Teil') && str_contains($page, 'taxmod-stock-scan-card') && ! str_contains($page, 'notice-warning'), 'the scan page shows the row of S-' . $row);
$links = \TaxmodStock\WordPress\Plugin::scanLinks([], 'S', $row);
$pruefe($links !== [], 'a place stock code carries the links of its lot');
$pruefe(isset(\TaxmodStock\WordPress\Plugin::labelKinds([])['S']), 'the letter S is registered');

echo $fehler === 0 ? "place-stock-label-check: green\n" : "place-stock-label-check: red ($fehler)\n";
exit($fehler === 0 ? 0 : 1);
