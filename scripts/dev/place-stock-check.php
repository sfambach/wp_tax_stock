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
$pruefe(count($rows) === 2 && abs(($rows[$lotB . ':' . $home . ':0']['quantity'] ?? 0) - 3.0) < 1e-9 && abs(($rows[$lotB . ':' . $r['platz'] . ':0']['quantity'] ?? 0) - 2.0) < 1e-9,
    'count 5 and move 2: rows 3 at home and 2 at «Platz» (' . json_encode(array_values($rows)) . ')');
$pruefe((new StockService())->placeStockDifferences() === [], 'after the bookings stored = bookings');

// «read»: the place's book from the stored rows is the book from the bookings.
update_option(StockService::PLACE_STOCK_OPTION, 'read');
$gelesen = (new StockService())->ledgerAt([(int) $r['platz']]);
$pruefe(abs($gelesen->restAt($lotB, (int) $r['platz']) - 2.0) < 1e-9 && abs($gelesen->restOf($lotB) - 5.0) < 1e-9 && $gelesen->thingOf($lotB) === $neu,
    '«read»: the place reads 2 of lot ' . $lotB . ', its rest 5, from the stored rows');

// A row put wrong by hand is a finding, not corrected silently.
$row = (int) ($rows[$lotB . ':' . $r['platz'] . ':0']['row'] ?? 0);
$apply([['op' => 'set_values', 'record' => $row, 'values' => [(string) $ps['ps_menge'] => '9']]]);
$falsch = array_values(array_filter((new StockService())->placeStockDifferences(), static fn (array $d): bool => $d['row'] === $row));
$pruefe(count($falsch) === 1 && $falsch[0]['kind'] === 'quantity' && abs($falsch[0]['stored'] - 9.0) < 1e-9 && abs($falsch[0]['computed'] - 2.0) < 1e-9, 'a row set to 9 by hand is a finding «quantity» (9 stored, 2 booked)');

// Step 2 (Stefan 23.12. «Ja, am Platzbestand»): the field «Bezug» at the row; a reservation at a place is a row of its own.
$bez = (array) ($apply([$field('ps_bez', (int) $ps['ps'], 'Bezug', 402, 'aggregation', '0..1')])['refs'] ?? []);
update_option(StockService::OPTION, array_replace_recursive((array) get_option(StockService::OPTION), ['fields' => ['place_stock_reference' => (int) $bez['ps_bez']]]));
$apply([['op' => 'set_values', 'record' => $row, 'values' => [(string) $ps['ps_menge'] => '2']]]);
(new StockService())->buildPlaceStock(false);
(new StockService())->reserveRows((int) $r['t2'], '', [new \TaxmodStock\Core\ReservationRow($neu, '1', $lotB, null, (int) $r['platz'])], '2026-12-23', 'Reservierung am Platz');
$rows = (new StockService())->storedPlaceStock([$lotB]);
$pruefe(abs(($rows[$lotB . ':' . $r['platz'] . ':' . $r['t2']]['quantity'] ?? 0) - 1.0) < 1e-9 && abs(($rows[$lotB . ':' . $r['platz'] . ':0']['quantity'] ?? 0) - 1.0) < 1e-9,
    'step 2: 1 of the 2 at «Platz» reserved is a row with its Bezug, 1 stays free (' . json_encode(array_keys($rows)) . ')');

// An old reservation without lot: unplaced; the move proposes lot and place (dry run writes nothing), then moves it.
(new StockService())->reserve((int) $r['t2'], '', $neu, '2', null, '2026-12-23', 'Reservierung ohne Posten');
$probe = (new StockService())->moveReservationsToPlaces(true);
$ohne  = array_values(array_filter($probe['positions'], static fn (array $p): bool => $p['lot'] === null && $p['thing'] === $neu));
$pruefe(count($ohne) === 1 && abs(array_sum(array_column($ohne[0]['rows'], 'quantity')) - 2.0) < 1e-9 && $probe['moved'] === 0, 'dry run: the position without lot gets rows for its 2 (' . json_encode($ohne[0]['rows'] ?? []) . ')');
$umzug = (new StockService())->moveReservationsToPlaces(false, '2026-12-23 10:00:00', 'check');
$nach  = (new StockService())->reservations()->atPlaces((new StockService())->ledger());
$pruefe($umzug['moved'] >= 1 && array_filter($nach['unplaced'], static fn (array $u): bool => $u['thing'] === $neu) === [], 'moved: no reservation of the material without lot and place any more (' . $umzug['moved'] . ' moved)');
$pruefe((new StockService())->placeStockDifferences() === [], 'after the move stored = bookings');

// Step 3 (question 4, provisional): available = free + ordered; option «0» counts only what lies here.
$pruefe(abs((new StockService())->availableOf(3.0, 2.0) - 5.0) < 1e-9, 'step 3: available = free 3 + ordered 2');
update_option(StockService::AVAILABLE_ORDERED_OPTION, '0');
$pruefe(abs((new StockService())->availableOf(3.0, 2.0) - 3.0) < 1e-9, 'step 3: option «0» → only the free 3');
delete_option(StockService::AVAILABLE_ORDERED_OPTION);

// One Storno building block: the reservation at «Platz» goes back by cancelDeal; its row with the Bezug goes with it.
$heads = (new StockService())->reservations()->all();
$deal  = (int) (array_keys(array_filter($heads, static fn (array $h): bool => $h['label'] === 'Reservierung am Platz'))[0] ?? 0);
$probe = $deal > 0 ? (new StockService())->cancelDeal($deal, null, '2026-12-23 11:00:00', 'check', false) : [];
$pruefe(($probe['kind'] ?? '') === 'reservation' && ! isset($probe['storno']), 'storno dry run: the kind is «reservation», nothing booked');
$done  = $deal > 0 ? (new StockService())->cancelDeal($deal, null, '2026-12-23 11:00:00', 'check') : [];
$rows  = (new StockService())->storedPlaceStock([$lotB]);
$pruefe(($done['storno'] ?? 0) > 0 && ! isset($rows[$lotB . ':' . $r['platz'] . ':' . $r['t2']]), 'storno: booked (#' . ($done['storno'] ?? 0) . '), the row with the Bezug is gone');
try {
    (new StockService())->cancelDeal(999999999, null, '', '', false);
    $pruefe(false, 'storno: an unknown Vorgang is refused');
} catch (\TaxmodStock\Core\StockError $e) {
    $pruefe($e->reason === 'not_cancellable', 'storno: an unknown Vorgang is refused (' . $e->reason . ')');
}

// Inventurseite: the Soll of «Platz», an Ist that differs books one correction; an empty Ist leaves the lot.
$sheet = (new StockService())->placeCountSheet((int) $r['platz']);
$mine  = array_values(array_filter($sheet, static fn (array $row): bool => $row['lot'] === $lotB));
$pruefe(count($mine) === 1 && abs($mine[0]['quantity'] - 2.0) < 1e-9, 'place count: Soll of lot B at «Platz» is 2 (' . json_encode($mine) . ')');
(new StockService())->bookPlaceCount((int) $r['platz'], [$lotB => '5'], '2026-12-23', 'check');
$pruefe(abs((new StockService())->ledger()->restAt($lotB, (int) $r['platz']) - 5.0) < 1e-9, 'place count: Ist 5 booked, 5 lie there');
try {
    (new StockService())->bookPlaceCount((int) $r['platz'], [$lotB => '5'], '2026-12-23', 'check');
    $pruefe(false, 'place count: nothing differs → nothing booked');
} catch (\TaxmodStock\Core\StockError $e) {
    $pruefe($e->reason === 'nothing_to_book', 'place count: nothing differs → nothing booked (' . $e->reason . ')');
}

// Stage 1.5 «Rücknahme»: a sale taken back comes onto the place to check, not where it was taken.
$vorher = (new StockService())->ledger()->restAt($lotB, (int) $r['platz']);
$quelle = array_key_first(array_filter((new StockService())->ledger()->placesOf($lotB), static fn (float $q, int $p): bool => $q >= 1.0 && $p !== (int) $r['platz'], ARRAY_FILTER_USE_BOTH));
update_option(StockService::OPTION, array_replace_recursive((array) get_option(StockService::OPTION, []), ['nodes' => ['sale' => $r['teile']]]));
(new StockService())->bookSale((int) $r['t2'], [$lotB => '1'], '2026-12-23', '__Verkauf Rücknahme');
$zurueck = (new StockService())->cancelSale((int) $r['t2'], '2026-12-23 12:00:00', 'check', (int) $r['platz']);
$pruefe($zurueck === 1 && abs((new StockService())->ledger()->restAt($lotB, (int) $r['platz']) - $vorher - 1.0) < 1e-9,
    'return: the sale (from place ' . $quelle . ') comes back onto «Platz» to be checked');

// «off»: the bookings write no rows (way back without a release).
update_option(StockService::PLACE_STOCK_OPTION, 'off');
(new StockService())->bookInventory([new InventoryRow($neu, null, '__Platzbestand Teil', '1', null, '', null)], '2026-12-23', 'Inventur');
$lots = (new StockService())->ledger()->lotsOf($neu);
$pruefe((new StockService())->storedPlaceStock([(int) end($lots)]) === [], '«off»: a booking writes no row');

// Lauf 8 (Gesamttest 2.0): more than 250 missing rows are more than 500 operations — the migration packs them by operations
// (the modeller refuses more than 500 per write), writes at most `limit` rows per call, and a second call goes on without doubles.
for ($n = 0; $n < 3; $n++) {
    (new StockService())->bookInventory(array_fill(0, 100, new InventoryRow($neu, null, '__Platzbestand Teil', '1', null, '', null)), '2026-12-23', 'Inventur ohne Zeilen');
}
delete_option(StockService::PLACE_STOCK_OPTION);
$vorher = (new StockService())->buildPlaceStock(true);
$erst   = (new StockService())->buildPlaceStock(false, 400, 280);
$pruefe($vorher['missing'] >= 300 && $erst['written'] === 280 && $erst['acts'] === 2 && $erst['left'] === $vorher['missing'] + $vorher['extra'] + $vorher['quantity'] - 280,
    'first call: 280 rows (560 operations) in ' . $erst['acts'] . ' acts, ' . $erst['left'] . ' left of ' . $vorher['missing'] . ' missing');
$dann = (new StockService())->buildPlaceStock(false, 400, 280);
$alle = (new StockService())->ledger()->lotsOf($neu);
$pruefe($dann['left'] === 0 && $dann['written'] === $erst['left'] && (new StockService())->placeStockDifferences() === [] && count((new StockService())->storedPlaceStock(array_slice($alle, -300))) === 300,
    'second call goes on: ' . $dann['written'] . ' rows, nothing left, no doubles');

// Lauf 8: after the way back of the model act the role may still stand — on a node the model no longer has. Nothing breaks:
// the stored place stock is not kept, the consistency names the role.
$struktur = get_option(StockService::OPTION);
update_option(StockService::OPTION, array_replace_recursive((array) $struktur, ['nodes' => ['place_stock' => 999999999]]));
$s = (new StockService())->structure();
try {
    $befund = (new StockService())->consistency('2026-12-01');
    $pruefe(! StockService::placeStockKept($s) && ! isset($befund['place_stock']) && in_array(['role' => 'place_stock', 'node' => 999999999, 'kind' => 'node'], $befund['stale_roles'] ?? [], true),
        'a role on a node no longer in the model is a finding, the consistency runs (' . json_encode($befund['stale_roles'] ?? null) . ')');
} catch (\Throwable $e) {
    $pruefe(false, 'a role on a missing node breaks the consistency: ' . $e->getMessage());
}
update_option(StockService::OPTION, $struktur);

// Nachtcheck 25.12.: a field role and a value role that went with the act are findings too, each named with its kind.
$feld = array_key_first((array) ($struktur['fields'] ?? []));
$wert = array_key_first((array) ($struktur['values'] ?? []));
update_option(StockService::OPTION, array_replace_recursive((array) $struktur, ['fields' => [$feld => 999999998], 'values' => [$wert => 999999997]]));
$alt = (new StockService())->staleRoles();
$pruefe(in_array(['role' => (string) $feld, 'node' => 999999998, 'kind' => 'field'], $alt, true) && in_array(['role' => (string) $wert, 'node' => 999999997, 'kind' => 'value'], $alt, true),
    'a field role and a value role no longer in the model are findings (' . json_encode($alt) . ')');
// Gesamttest 1.9.2: the page showed none of them — it went through the core's kinds only.
$vorher = get_option(\TaxmodStock\WordPress\ConsistencyWatch::OPTION, null);
\TaxmodStock\WordPress\ConsistencyWatch::run();
$seite = (new \TaxmodStock\WordPress\Admin\ConsistencyPage(new StockService()))->render();
// The rows stand page by page behind the other findings; the count line above the list names every kind found.
$pruefe(str_contains($seite, esc_html(\TaxmodStock\WordPress\Admin\ConsistencyPage::kindNames()['stale_roles']) . ': '),
    'the consistency page names the stale roles');
$vorher === null ? delete_option(\TaxmodStock\WordPress\ConsistencyWatch::OPTION) : update_option(\TaxmodStock\WordPress\ConsistencyWatch::OPTION, $vorher, false);
update_option(StockService::OPTION, $struktur);
$pruefe((new StockService())->staleRoles() === [], 'the structure as installed has no stale role (' . json_encode((new StockService())->staleRoles()) . ')');

echo $fehler === 0 ? "all ok\n" : "{$fehler} FAIL\n";
exit($fehler === 0 ? 0 : 1);
