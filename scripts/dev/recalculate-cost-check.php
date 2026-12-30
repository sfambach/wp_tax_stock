<?php declare(strict_types=1);

/**
 * D-1609 «Preis neu berechnen» against a real database (Prüftor 01.12., auflage 4): a completion priced with a part
 * without price is priced again with today's value of the lots its build took — part prices and «Wert je Stück» of the
 * receipt's lots set, nothing booked; a second call writes nothing; a part still without price stays without (never 0);
 * no build, or two builds of the same day, is a WP_Error and nothing is written.
 *
 *     php scripts/dev/recalculate-cost-check.php [path/to/wordpress]
 *
 * Runs inside the modeller's no-write clamp: nothing survives the run.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\Plugin;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

// The calculation's records (D-1425), as the live model has them: one per receipt, parts and scrap as compositions.
$kalk = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'calc', 'name' => '__Kalkulation', 'parent' => $r['stock']],
    ['op' => 'create_node', 'ref' => 'cpart', 'name' => '__Kalkulation Teil', 'parent' => $r['stock']],
    ['op' => 'create_node', 'ref' => 'cscrap', 'name' => '__Kalkulation Ausschuss', 'parent' => $r['stock']],
    ['op' => 'create_node', 'ref' => 'pq', 'name' => '__Preisquellen', 'parent' => 410, 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'pq_lot', 'name' => 'Posten', 'parent' => '@pq', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'pq_last', 'name' => 'letzter Kauf', 'parent' => '@pq', 'class' => 'Constant'],
    $field('v_calc', $r['vg'], 'Kalkulation', '@calc', 'composition', '0..1'),
    $field('c_lohn', '@calc', 'Stundenlohn', $money, 'composition', '0..1'),
    $field('c_ruest', '@calc', 'Rüstzeit', $money, 'composition', '0..1'),
    $field('c_teiler', '@calc', 'Teiler', $decimal, 'composition', '0..1'),
    $field('c_min', '@calc', 'Zeit je Stück', $money, 'composition', '0..1'),
    $field('c_test', '@calc', 'Testzeit je Stück', $money, 'composition', '0..1'),
    $field('c_teile', '@calc', 'Teile', '@cpart', 'composition', '0..*'),
    $field('c_aus', '@calc', 'Ausschuss', '@cscrap', 'composition', '0..*'),
    $field('cp_mat', '@cpart', 'Material', 402, 'aggregation', '0..1'),
    $field('cp_lot', '@cpart', 'Posten', $r['lot'], 'aggregation', '0..1'),
    $field('cp_menge', '@cpart', 'Menge', $decimal, 'composition', '0..1'),
    $field('cp_preis', '@cpart', 'Preis je Stück', $money, 'composition', '0..1'),
    $field('cp_quelle', '@cpart', 'Preisquelle', '@pq', 'aggregation', '0..1'),
    $field('cs_mat', '@cscrap', 'Material', 402, 'aggregation', '0..1'),
    $field('cs_menge', '@cscrap', 'Menge', $decimal, 'composition', '0..1'),
    ['op' => 'create_record', 'ref' => 'karte', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@karte', 'values' => [(string) $r['label'] => 'Riser bestückt']],
    ['op' => 'create_record', 'ref' => 'auftrag', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@auftrag', 'values' => [(string) $r['label'] => 'Auftrag Riser']],
    ['op' => 'create_record', 'ref' => 'auftrag2', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@auftrag2', 'values' => [(string) $r['label'] => 'Auftrag ohne Verbrauch']],
    ['op' => 'create_record', 'ref' => 'auftrag3', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@auftrag3', 'values' => [(string) $r['label'] => 'Auftrag zwei Verbräuche']],
]]);

if (is_wp_error($kalk)) {
    echo 'setup: ', $kalk->get_error_message(), "\n";
    exit(1);
}

$k = $kalk['refs'];
$struktur['nodes']  += ['calculation' => $k['calc'], 'calculation_part' => $k['cpart'], 'calculation_scrap' => $k['cscrap']];
$struktur['fields'] += [
    'transaction_calculation' => $k['v_calc'], 'calc_wage' => $k['c_lohn'], 'calc_setup_hours' => $k['c_ruest'], 'calc_setup_divisor' => $k['c_teiler'],
    'calc_minutes' => $k['c_min'], 'calc_test_minutes' => $k['c_test'], 'calc_parts' => $k['c_teile'], 'calc_scrap' => $k['c_aus'], 'calc_part_thing' => $k['cp_mat'], 'calc_part_lot' => $k['cp_lot'],
    'calc_part_quantity' => $k['cp_menge'], 'calc_part_price' => $k['cp_preis'], 'calc_part_source' => $k['cp_quelle'],
    'calc_scrap_thing' => $k['cs_mat'], 'calc_scrap_quantity' => $k['cs_menge'],
];
$struktur['values'] += ['price_source_lot' => $k['pq_lot'], 'price_source_last_purchase' => $k['pq_last']];
update_option(StockService::OPTION, $struktur);

$heute   = '2026-12-01';
$platz   = (int) $r['platz'];
$pcb     = (int) $r['t1'];
$regler  = (int) $r['lm'];
$karte   = (int) $k['karte'];

// Stock to build from: the PCB without any value (the case of 01.12.), the regulator at 0.50 each.
(new StockService())->bookCorrection([
    ['thing' => $pcb, 'place' => $platz, 'quantity' => '6'],
    ['thing' => $regler, 'place' => $platz, 'quantity' => '20', 'value' => '0.50'],
], 'Grenzlauf D-1609', $heute);

$lotOf = static function (int $thing): int {
    $s = new StockService();

    return max(array_values(array_filter($s->table('lot')->ids(), static fn (int $l): bool => (int) $s->table('lot')->first($l, $s->structure()->field('lot_thing')) === $thing)) ?: [0]);
};
$pcbLot = $lotOf($pcb);

// As the production books a completion: the build, then the receipt with its frozen calculation (D-1425).
$cost = static fn (?float $pcbPrice): array => [
    'setup' => ['hours' => 0.5, 'wage' => 20, 'divisor' => 1],
    'work'  => ['minutes' => 30, 'wage' => 20],
    'parts' => [
        ['thing' => $pcb, 'quantity' => 1, 'unit_price' => $pcbPrice, 'source' => $pcbPrice === null ? 'none' : 'lot'],
        ['thing' => $regler, 'quantity' => 2, 'unit_price' => 0.5, 'source' => 'lot'],
    ],
    'total' => 21.0 + ($pcbPrice ?? 0.0),
];
$fertig = static function (int $auftrag, int $builds) use ($platz, $pcb, $regler, $karte, $heute, $cost, $lotOf): int {
    for ($i = 0; $i < $builds; $i++) {
        Plugin::bookBuild(null, ['reference' => $auftrag, 'place' => $platz, 'lines' => [$pcb => 1, $regler => 2], 'title' => 'Bau', 'date' => $heute]);
    }

    Plugin::bookOutput(null, ['reference' => $auftrag, 'place' => $platz, 'lines' => [$karte => 1], 'title' => 'Fertig', 'date' => $heute, 'cost' => $cost(null)]);

    return $lotOf($karte);
};
$neu       = static fn (int $lot): mixed => Plugin::booking(static fn (): mixed => Plugin::recalculateCost(null, ['lot' => $lot]));
$breakdown = static fn (int $lot): ?array => (new StockService())->costBreakdown([$lot])[$lot] ?? null;
$wert      = static function (int $lot): ?float {
    $s    = new StockService();
    $part = (int) ($s->table('lot')->first($lot, $s->structure()->field('lot_value')) ?? 0);
    $amt  = $part > 0 ? $s->recordsOf('money', [$part])->first($part, $s->structure()->field('money_amount')) : null;

    return is_numeric($amt) ? (float) $amt : null;
};
$vorgaenge = static fn (): int => count((new StockService())->table('transaction')->ids());

// Prüftor 12.12. (#481): an order with no Vorgang yet gives nothing back — refused by the stock, never a TypeError.
$leer = Plugin::bookBuild(null, ['reference' => (int) $k['auftrag'], 'place' => $platz, 'lines' => [$pcb => -1], 'title' => 'Rückgabe', 'date' => $heute]);
$pruefe($leer instanceof WP_Error && str_contains($leer->get_error_code(), 'not_taken_for_build'), 'an order without movements gives nothing back: «not taken», no TypeError');

$riser = $fertig((int) $k['auftrag'], 1);
$vorher = $breakdown($riser);
$pruefe(is_array($vorher) && $vorher['complete'] === false && $vorher['parts'][0]['unit_price'] === null, 'setup: the completion is frozen «unvollständig», the PCB without price');

// 1. Still no value at the PCB lot: the part stays without price — never 0 — and nothing is written.
$zahl   = $vorgaenge();
$antwort = $neu($riser);
$pruefe(is_array($antwort) && $antwort['complete'] === false && $antwort['parts'][0]['unit_price'] === null && $antwort['act'] === 0,
    'a lot still without value leaves the part «ohne Preis», the price «unvollständig», nothing written' . ($antwort instanceof WP_Error ? ': ' . $antwort->get_error_message() : ''));

// 2. The PCB lot gets its value: the recalculation sets the part's price and the board's «Wert je Stück».
$heuteSicht = static fn (int $lot): ?array => (Plugin::costBreakdown(null, ['lots' => [$lot]])[$lot] ?? null);
$sicht      = $heuteSicht($riser);
$pruefe(is_array($sicht) && array_key_exists('unit_price', $sicht['parts_today'][0] ?? []) && $sicht['parts_today'][0]['unit_price'] === null, 'D-1624 (Stefan 23.12.): without a value, today\'s parts still name the PCB without price');
$apply([['op' => 'set_values', 'record' => (string) $pcbLot, 'values' => [(string) $r['l_wert'] => ['neu' => ['4234' => '3.20']]]]]);
// Stefan 23.12. «der Fehler wurde beim Fertigstellen trotzdem angezeigt»: the value entered counts before any recalculation.
$sicht = $heuteSicht($riser);
$pruefe(is_array($sicht) && $sicht['complete'] === false && $sicht['parts'][0]['unit_price'] === null && abs((float) ($sicht['parts_today'][0]['unit_price'] ?? 0) - 3.2) < 1e-6,
    'D-1624: a value entered since the completion prices the part in parts_today; the frozen parts stay until recalculated');
$antwort = $neu($riser);
$nachher = $breakdown($riser);
$pruefe(is_array($antwort) && $antwort['complete'] === true && abs($antwort['total'] - 24.2) < 1e-6 && $antwort['act'] > 0,
    'today\'s value of the consumed lot prices the part: complete, 24.20' . ($antwort instanceof WP_Error ? ': ' . $antwort->get_error_message() : ''));
$pruefe(is_array($nachher) && $nachher['complete'] === true && abs((float) $nachher['parts'][0]['unit_price'] - 3.2) < 1e-6 && $nachher['parts'][0]['source'] === 'lot',
    'the calculation kept at the receipt holds the new price and its source');
$pruefe(abs((float) $wert($riser) - 24.2) < 1e-6, 'the board\'s «Wert je Stück» is the new total');
$pruefe(abs($nachher['work']['minutes'] - 30.0) < 1e-6 && abs($nachher['setup']['hours'] - 0.5) < 1e-6 && abs($nachher['setup']['wage'] - 20.0) < 1e-6,
    'time, set-up and wage stay as frozen');
$pruefe($vorgaenge() === $zahl, 'nothing booked: no new Vorgang');

// 3. A second press: nothing new to price, nothing written.
$antwort = $neu($riser);
$pruefe(is_array($antwort) && $antwort['act'] === 0 && abs($antwort['total'] - 24.2) < 1e-6, 'a second press writes nothing');

// D-1624: «Bestanden» adds the test time per board — its own line, in the total and the value.
$test    = static fn (int $lot, ?float $minutes): mixed => Plugin::booking(static fn (): mixed => Plugin::recalculateCost(null, ['lot' => $lot, 'test_minutes' => $minutes]));
$antwort = $test($riser, 6.0);
$nachher = $breakdown($riser);
$pruefe(is_array($antwort) && abs($antwort['total'] - 26.2) < 1e-6 && is_array($nachher) && abs((float) $nachher['test']['minutes'] - 6.0) < 1e-6 && abs($nachher['test']['amount'] - 2.0) < 1e-6,
    'D-1624: the test time (6 min × 20 €/h) stands on its own line and in the total' . ($antwort instanceof WP_Error ? ': ' . $antwort->get_error_message() : ''));
$pruefe(abs((float) $wert($riser) - 26.2) < 1e-6 && abs($nachher['work']['minutes'] - 30.0) < 1e-6, 'D-1624: the value per piece includes the test; the production time stays');
$antwort = $test($riser, 6.0);
$pruefe(is_array($antwort) && $antwort['act'] === 0, 'D-1624: the same test time again writes nothing');

// D-1611: back into test, the price is the one before the test.
$antwort = $test($riser, null);
$nachher = $breakdown($riser);
$pruefe(is_array($antwort) && is_array($nachher) && $nachher['test']['minutes'] === null && abs($nachher['total'] - 24.2) < 1e-6 && abs((float) $wert($riser) - 24.2) < 1e-6,
    'D-1611: «Zurück in Test» clears the test time; total and value are those before the test' . ($antwort instanceof WP_Error ? ': ' . $antwort->get_error_message() : ''));

// Stefan 30.12.2026 «löschen oder reduzieren wenn der preis zu hoch ist»: the production gives staging and work time anew.
$zeit    = static fn (int $lot, mixed $setup, mixed $work): mixed => Plugin::booking(static fn (): mixed => Plugin::recalculateCost(null, ['lot' => $lot, 'setup_hours' => $setup, 'work_minutes' => $work]));
$antwort = $zeit($riser, 0.25, 15.0);
$nachher = $breakdown($riser);
$pruefe(is_array($antwort) && $antwort['act'] > 0 && is_array($nachher) && abs($nachher['setup']['hours'] - 0.25) < 1e-6 && abs($nachher['work']['minutes'] - 15.0) < 1e-6
    && abs($nachher['total'] - 14.2) < 1e-6 && abs((float) $wert($riser) - 14.2) < 1e-6,
    '30.12.: setup_hours 0,25 + work_minutes 15 rewrite the calculation; total and value per piece follow (14,20)' . ($antwort instanceof WP_Error ? ': ' . $antwort->get_error_message() : ' ' . json_encode([$nachher['setup'] ?? null, $nachher['work'] ?? null, $nachher['total'] ?? null])));
if (is_array($antwort) && $antwort['act'] > 0) {
    (new \Taxmod\WordPress\ModelDoor())->undo((int) $antwort['act']);
}
$zurueck = $breakdown($riser);
$pruefe(is_array($zurueck) && abs($zurueck['setup']['hours'] - 0.5) < 1e-6 && abs($zurueck['work']['minutes'] - 30.0) < 1e-6 && abs($zurueck['total'] - 24.2) < 1e-6 && abs((float) $wert($riser) - 24.2) < 1e-6,
    '30.12.: one undo takes times, total and value back together — one act');
$antwort = $neu($riser);
$pruefe(is_array($antwort) && $antwort['act'] === 0 && abs($breakdown($riser)['work']['minutes'] - 30.0) < 1e-6 && abs($breakdown($riser)['setup']['hours'] - 0.5) < 1e-6,
    '30.12.: without the keys the frozen times stay and a press writes nothing (D-1609)');
$antwort = $zeit($riser, 0.5, 30.0);
$pruefe(is_array($antwort) && $antwort['act'] === 0, '30.12.: the same times again write nothing');
foreach ([[-1.0, 15.0], [0.5, 'viel'], [0.5, -3.0]] as [$setup, $work]) {
    $antwort = $zeit($riser, $setup, $work);
    $pruefe($antwort instanceof WP_Error && abs((float) $wert($riser) - 24.2) < 1e-6, '30.12.: setup_hours ' . json_encode($setup) . ' / work_minutes ' . json_encode($work) . ' refused, the value untouched');
}

// 4. No build for the receipt: refused, nothing written.
$ohne = (function () use ($platz, $karte, $heute, $cost, $lotOf, $k): int {
    Plugin::bookOutput(null, ['reference' => (int) $k['auftrag2'], 'place' => $platz, 'lines' => [$karte => 1], 'title' => 'Fertig', 'date' => $heute, 'cost' => $cost(null)]);

    return $lotOf($karte);
})();
$antwort = $neu($ohne);
$pruefe($antwort instanceof WP_Error && $antwort->get_error_code() === 'taxmod_stock_no_build_found' && $wert($ohne) === 21.0, 'no consumption for the receipt: WP_Error, the value untouched');

// 5. Two consumptions of the same day before the receipt: refused, not guessed.
$zwei    = $fertig((int) $k['auftrag3'], 2);
$antwort = $neu($zwei);
$pruefe($antwort instanceof WP_Error && $antwort->get_error_code() === 'taxmod_stock_build_ambiguous' && $wert($zwei) === 21.0, 'two consumptions could be the build: WP_Error, the value untouched');

// 6. D-1644 S3: the cost of a few lots follows the references and reads only their Vorgänge — the same answer as from the whole books.
$ganz     = (new ReflectionMethod(StockService::class, 'calculations'))->invoke(new StockService());
$gezielt  = (new StockService())->costBreakdown([$riser, $zwei]);
$pruefe($gezielt === [$riser => $ganz['byLot'][$riser] ?? null, $zwei => $ganz['byLot'][$zwei] ?? null] && $gezielt[$riser] !== null,
    'D-1644 S3: costBreakdown() of chosen lots = the same lots from the whole books');

$voll   = (new StockService())->ledger();
$teil   = (new StockService())->ledgerOf([$riser, $zwei]);
$pruefe(array_map(static fn (int $l): array => [$teil->restOf($l), $teil->placesOf($l), $teil->thingOf($l)], [$riser, $zwei])
    === array_map(static fn (int $l): array => [$voll->restOf($l), $voll->placesOf($l), $voll->thingOf($l)], [$riser, $zwei]),
    'D-1644 S3: ledgerOf() of chosen lots = the same lots in the whole ledger (rest, places, material)');

// D-1644 S3: what the order page asks of its lots — completions, «veraltet», places — read along the references equals the
// answer from the whole books (a service that read the books whole falls back to them).
$ganzerDienst = static function (): StockService {
    $s = new StockService();
    foreach (['lot', 'line', 'transaction', 'purchase', 'order'] as $node) {
        $s->table($node);
    }

    return $s;
};
$wenige = [$riser, $zwei, $ohne];
$pruefe((new StockService())->completionsOf($wenige) === $ganzerDienst()->completionsOf($wenige) && (new StockService())->completionsOf($wenige) !== [],
    'D-1644 S3: completionsOf() of chosen lots = the same from the whole books');
$pruefe((new \TaxmodStock\WordPress\InboundService(new StockService()))->outdatedOf($wenige) === (new \TaxmodStock\WordPress\InboundService($ganzerDienst()))->outdatedOf($wenige),
    'D-1644 S3: outdatedOf() (prices of the lots taken, last purchases) = the same from the whole books');
$pruefe((new StockService())->thingsOfLots($wenige) === array_map(static fn (int $l): int => (int) $ganzerDienst()->ledger()->thingOf($l), array_combine($wenige, $wenige)),
    'D-1644 S3: thingsOfLots() = the material the whole ledger names');

// 7. Stefan 18.12. «preise leer obwohl vorher vorhanden»: live, a calculation's «Stückpreis» is a data element of its own under
// the money node, so its price parts are records of that element. A service that read the money node whole before (the record
// head, the pack price …) must still show the frozen price, not «ohne Preis».
$apply([
    ['op' => 'create_node', 'ref' => 'stk', 'name' => '__Stückpreis', 'parent' => (string) $money],
    ['op' => 'retarget_field', 'node' => (string) $k['cpart'], 'field' => (string) $k['cp_preis'], 'target' => '@stk', 'drop_values' => true],
]);
$auftrag4 = $apply([
    ['op' => 'create_record', 'ref' => 'auftrag4', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@auftrag4', 'values' => [(string) $r['label'] => 'Auftrag Stückpreis am Datenelement']],
]);
Plugin::bookOutput(null, ['reference' => (int) ($auftrag4['refs']['auftrag4'] ?? 0), 'place' => $platz, 'lines' => [$karte => 1], 'title' => 'Fertig', 'date' => $heute, 'cost' => $cost(3.2)]);
$element = $lotOf($karte);
$warm    = new StockService();
$warm->table('money');
$gewaermt = $warm->costBreakdown([$element])[$element] ?? null;
$pruefe(is_array($gewaermt) && $gewaermt['complete'] === true && abs((float) $gewaermt['parts'][0]['unit_price'] - 3.2) < 1e-6 && $gewaermt['parts'][0]['source'] === 'lot'
    && abs((float) $gewaermt['setup']['wage'] - 20.0) < 1e-6,
    '18.12.: money node read whole before — the calculation still shows the part price at the data element (3.20, Posten), not «ohne Preis» (' . json_encode($gewaermt['parts'][0] ?? null) . ')');

// 8. The filter is registered through the Verbucher.
$pruefe(has_filter(Plugin::RECALCULATE_COST) !== false, 'the filter taxmod_stock_recalculate_cost is registered');

echo $fehler === 0 ? "recalculate-cost-check: green\n" : "recalculate-cost-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
