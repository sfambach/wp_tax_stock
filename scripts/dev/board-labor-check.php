<?php declare(strict_types=1);

/**
 * Stefan 02.01.2027 (card «0,5 h je Bestellung», story S31) against a real database: the first goods receipt of bare boards of an order
 * spreads hours × wage over its board purchases by quantity into «Arbeit anteilig» (role purchase_labor_share) — once per order,
 * never over a share he set, nothing without a board, the filter or the role, and in a foreign currency with its rate (Prüftor PR-9).
 *
 *     php scripts/dev/board-labor-check.php [path/to/wordpress]
 *
 * Builds on `lib/struktur.php`; the manufacturing module's wage comes from a fake filter. Runs inside the modeller's no-write clamp.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\UnitScaffold;
use TaxmodStock\Core\BoardLabor;
use TaxmodStock\Core\ReceiptChoice;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$door       = ModelDoor::shared();
$waehrungen = array_keys($door->children($door->targetOf(4236)));
$rate       = UnitScaffold::rateFieldId();

if (count($waehrungen) < 2) {
    echo 'setup: fewer than two currencies below the unit field', "\n";
    exit(1);
}

[$eur, $usd] = [(int) $waehrungen[0], (int) $waehrungen[1]];

$mehr = $apply([
    ['op' => 'create_node', 'ref' => 'platinen', 'name' => '__Platinen', 'parent' => $r['teile']],
    $field('k_arbeit', $r['pur'], 'Arbeit anteilig', $money, 'composition', '0..1'),
    ...array_merge(...array_map(static fn (string $b): array => [
        ['op' => 'create_record', 'ref' => $b, 'node' => '@platinen'],
        ['op' => 'set_values', 'record' => '@' . $b, 'values' => [(string) $r['label'] => '__Platine ' . $b]],
        ['op' => 'create_record', 'ref' => $b . 'lager', 'node' => $r['mat']],
        ['op' => 'set_values', 'record' => '@' . $b . 'lager', 'values' => [(string) $r['m_ding'] => '@' . $b, (string) $r['m_einz'] => '0']],
    ], ['b1', 'b2', 'b3'])),
]);

if (! isset($mehr['refs'])) {
    echo 'setup: ', json_encode($mehr, JSON_UNESCAPED_UNICODE), "\n";
    exit(1);
}

$m = $mehr['refs'];
$struktur['nodes']['bare_board']        = (int) $m['platinen'];
$struktur['values']['currency_default'] = $eur;
// (e) runs first without the role: once a structure with it was read, the modeller's one role table keeps it (D-1394).
update_option(StockService::OPTION, $struktur);

$geld  = static function (string $betrag, int $unit, ?string $kurs = null) use ($rate): array {
    $part = ['4234' => $betrag, '4236' => (string) $unit];
    if ($kurs !== null && $rate !== null) {
        $part[(string) $rate] = $kurs;
    }

    return ['neu' => $part];
};
// What a check adds (a share set before, another currency) replaces the plain price in euros.
$kauf = static fn (string $nr, string $ding, string $anzahl, array $extra = []): array => $extra + [(string) $r['label'] => $nr, (string) $r['k_offen'] => '0',
    (string) $r['k_mod'] => $ding, (string) $r['k_anz'] => $anzahlWert($anzahl), (string) $r['k_ges'] => $geld('10', $eur)];
$bestellung = static fn (string $ref, array $kaeufe): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => $r['ord']],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [(string) $r['label'] => $ref, (string) $r['o_pos'] => $kaeufe]],
];
[$b1, $b2, $b3, $lm] = [(string) $m['b1'], (string) $m['b2'], (string) $m['b3'], (string) $r['lm']];

$d = $apply([
    ...$bestellung('oZwei', ['a1' => $kauf('A1', $b1, '10'), 'a2' => $kauf('A2', $b2, '20'), 'a3' => $kauf('A3', $lm, '5')]),
    ...$bestellung('oGesetzt', ['g1' => $kauf('G1', $b1, '4', [(string) $m['k_arbeit'] => $geld('1.00', $eur)])]),
    ...$bestellung('oOhne', ['n1' => $kauf('N1', $lm, '3')]),
    ...$bestellung('oFilter', ['f1' => $kauf('F1', $b3, '2')]),
    ...$bestellung('oRolle', ['r1' => $kauf('R1', $b3, '2')]),
    ...$bestellung('oDollar', ['d1' => $kauf('D1', $b2, '5', [(string) $r['k_ges'] => $geld('12', $usd, '1.2')])]),
    ...$bestellung('oKeinKurs', ['x1' => $kauf('X1', $b2, '5', [(string) $r['k_ges'] => $geld('12', $usd)])]),
])['refs'] ?? [];

$lese = new StockService();
$pos  = [];
foreach (['oZwei', 'oGesetzt', 'oOhne', 'oFilter', 'oRolle', 'oDollar', 'oKeinKurs'] as $o) {
    foreach ($lese->table('order')->all((int) ($d[$o] ?? 0), $r['o_pos']) as $p) {
        $pos[(string) $lese->table('purchase')->first((int) $p, $r['label'])] = (int) $p;
    }
}

if (count($pos) !== 9) {
    echo 'data: expected 9 purchases, got ', json_encode($pos), "\n";
    exit(1);
}

$fake = static fn (mixed $given): array => ['wage' => 15.0, 'hours' => 0.5];
add_filter(BoardLabor::FILTER, $fake);
$heute  = '2027-01-02';
$buche  = static fn (string $order, array $kaeufe): array => (new StockService())->bookReceipt((int) $d[$order], array_fill_keys(array_map(static fn (string $k): int => $pos[$k], $kaeufe), ReceiptChoice::keep()), $heute, 'Wareneingang ' . $heute);

// (e) Without the role purchase_labor_share (field there, role not): nothing. Then the role as it will be set live.
$buche('oRolle', ['R1']);
$pruefe($lese->table('purchase')->all($pos['R1'], (int) $m['k_arbeit']) === [] && (new StockService())->table('purchase')->all($pos['R1'], (int) $m['k_arbeit']) === [],
    '(e) without the role purchase_labor_share: no share');
$struktur['fields']['purchase_labor_share'] = (int) $m['k_arbeit'];
update_option(StockService::OPTION, $struktur);
$anteil = static function (string $k) use ($pos, $m, $rate): array {
    $s     = new StockService();
    $teile = $s->table('purchase')->all($pos[$k], (int) $m['k_arbeit']);
    $geld  = $s->moneyWith(array_map('intval', $teile));
    $erst  = (int) ($teile[0] ?? 0);

    return ['count' => count($teile), 'amount' => $erst > 0 ? $geld->first($erst, 4234) : null, 'unit' => $erst > 0 ? $geld->first($erst, 4236) : null,
        'rate' => $erst > 0 && $rate !== null ? $geld->first($erst, $rate) : null];
};
$betrag = static fn (array $a): ?float => $a['amount'] === null ? null : (float) $a['amount'];

// (a) The first receipt books one board of two: both board purchases get their part by quantity (10 : 20 of 7,50 €), the sum 7,50 €.
$buche('oZwei', ['A1']);
[$a1, $a2, $a3] = [$anteil('A1'), $anteil('A2'), $anteil('A3')];
$pruefe($betrag($a1) === 2.5 && $betrag($a2) === 5.0 && $a3['count'] === 0, '(a) first receipt: A1 2,50 €, A2 5,00 €, the part A3 none (' . json_encode([$a1, $a2, $a3]) . ')');
$pruefe(abs(($betrag($a1) ?? 0) + ($betrag($a2) ?? 0) - 7.5) < 1e-9 && $a1['unit'] === (string) $eur, '(a) the sum is 0,5 h × 15 € = 7,50 €, in the purchase\'s currency');

// (b) The second partial receipt of the same order adds nothing.
$buche('oZwei', ['A2', 'A3']);
[$b1a, $b2a] = [$anteil('A1'), $anteil('A2')];
$pruefe($b1a['count'] === 1 && $b2a['count'] === 1 && $betrag($b1a) === 2.5 && $betrag($b2a) === 5.0, '(b) second partial receipt: still one part each, 2,50 € and 5,00 €');

// (c) A share he set stays as it is.
$buche('oGesetzt', ['G1']);
$g1 = $anteil('G1');
$pruefe($g1['count'] === 1 && $betrag($g1) === 1.0, '(c) a share set before stays 1,00 € (' . json_encode($g1) . ')');

// (d) An order without a bare board gets nothing.
$buche('oOhne', ['N1']);
$pruefe($anteil('N1')['count'] === 0, '(d) an order without a bare board: no share');

// (e) Without the filter, and without the role: nothing.
remove_filter(BoardLabor::FILTER, $fake);
$buche('oFilter', ['F1']);
$pruefe($anteil('F1')['count'] === 0, '(e) without the manufacturing filter: no share');
add_filter(BoardLabor::FILTER, $fake);

// (f) A dollar purchase: 7,50 € × 1.2 = 9 $ with the rate kept; without a rate nothing is written.
$pruefe($rate !== null, '(f) the modeller has the rate field of money parts');
$buche('oDollar', ['D1']);
$d1 = $anteil('D1');
$pruefe($betrag($d1) !== null && abs($betrag($d1) - 9.0) < 1e-9 && $d1['unit'] === (string) $usd && (float) $d1['rate'] === 1.2, '(f) in dollars: 9 $ at rate 1.2 (' . json_encode($d1) . ')');
$buche('oKeinKurs', ['X1']);
$pruefe($anteil('X1')['count'] === 0, '(f) a foreign currency without a rate: no share');

echo $fehler === 0 ? "board-labor-check: all ok\n" : "board-labor-check: {$fehler} FAIL\n";
exit($fehler === 0 ? 0 : 1);
