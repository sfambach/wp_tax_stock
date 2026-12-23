<?php declare(strict_types=1);

/**
 * Stage 1.2 step 1 (Stefan 23.12. «Ja, schrittweise»): the stored place stock follows every booking in its act, the nightly
 * comparison names a row that differs, the migration writes what is missing (dry run only counts), «off» stops writing, and
 * «read» gives a place the same book as the bookings.
 *
 *     php scripts/dev/place-stock-check.php [path/to/wordpress]
 *
 * Builds on `lib/struktur.php` plus the node «Platzbestand»; runs inside the modeller's no-write clamp: nothing survives the run.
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
$pruefe(is_array($befund) && count(array_filter($befund, static fn (array $d): bool => $d['lot'] === $lotA && $d['kind'] === 'missing')) === 1, 'a lot without its row is a finding «missing»');

// The migration: dry run counts and writes nothing; then it writes, and nothing differs any more.
$trocken = (new StockService())->buildPlaceStock(true);
$pruefe($trocken['missing'] >= 1 && $trocken['written'] === 0 && (new StockService())->storedPlaceStock([$lotA]) === [], 'dry run counts ' . $trocken['missing'] . ' missing and writes nothing');
$echt = (new StockService())->buildPlaceStock(false);
$pruefe($echt['written'] === $trocken['missing'] + $trocken['extra'] + $trocken['quantity'] && (new StockService())->placeStockDifferences() === [], 'the migration writes ' . $echt['written'] . ' rows; then stored = bookings');

// A booking writes its rows in its act: a count of 5 and a move of 2 to «Platz».
(new StockService())->bookInventory([new InventoryRow($neu, null, '__Platzbestand Teil', '5', null, '', null)], '2026-12-23', 'Inventur');
$lots = (new StockService())->ledger()->lotsOf($neu);
$lotB = (int) end($lots);
$home = (new StockService())->ledger()->homeOf($lotB);
(new StockService())->moveLots([$lotB], $home, (int) $r['platz'], '2', '2026-12-23', 'Umbuchung');
$rows = (new StockService())->storedPlaceStock([$lotB]);
$pruefe(count($rows) === 2 && abs(($rows[$lotB . ':' . $home]['quantity'] ?? 0) - 3.0) < 1e-9 && abs(($rows[$lotB . ':' . $r['platz']]['quantity'] ?? 0) - 2.0) < 1e-9,
    'count 5 and move 2: rows 3 at home and 2 at «Platz» (' . json_encode(array_values($rows)) . ')');
$pruefe((new StockService())->placeStockDifferences() === [], 'after the bookings stored = bookings');

// «read»: the place's book from the stored rows is the book from the bookings.
update_option(StockService::PLACE_STOCK_OPTION, 'read');
$gelesen = (new StockService())->ledgerAt([(int) $r['platz']]);
$pruefe(abs($gelesen->restAt($lotB, (int) $r['platz']) - 2.0) < 1e-9 && abs($gelesen->restOf($lotB) - 5.0) < 1e-9 && $gelesen->thingOf($lotB) === $neu,
    '«read»: the place reads 2 of lot ' . $lotB . ', its rest 5, from the stored rows');

// A row put wrong by hand is a finding, not corrected silently.
$row = (int) ($rows[$lotB . ':' . $r['platz']]['row'] ?? 0);
$apply([['op' => 'set_values', 'record' => $row, 'values' => [(string) $ps['ps_menge'] => '9']]]);
$falsch = array_values(array_filter((new StockService())->placeStockDifferences(), static fn (array $d): bool => $d['row'] === $row));
$pruefe(count($falsch) === 1 && $falsch[0]['kind'] === 'quantity' && abs($falsch[0]['stored'] - 9.0) < 1e-9 && abs($falsch[0]['computed'] - 2.0) < 1e-9, 'a row set to 9 by hand is a finding «quantity» (9 stored, 2 booked)');

// «off»: the bookings write no rows (way back without a release).
update_option(StockService::PLACE_STOCK_OPTION, 'off');
(new StockService())->bookInventory([new InventoryRow($neu, null, '__Platzbestand Teil', '1', null, '', null)], '2026-12-23', 'Inventur');
$lots = (new StockService())->ledger()->lotsOf($neu);
$pruefe((new StockService())->storedPlaceStock([(int) end($lots)]) === [], '«off»: a booking writes no row');
delete_option(StockService::PLACE_STOCK_OPTION);

echo $fehler === 0 ? "all ok\n" : "{$fehler} FAIL\n";
exit($fehler === 0 ? 0 : 1);
