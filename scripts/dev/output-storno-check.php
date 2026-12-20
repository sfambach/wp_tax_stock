<?php declare(strict_types=1);

/**
 * D-1701 «Buchungen nur per Storno» (Stefan 19.12., Rückweg-Liste) against a real database: finished pieces taken back through
 * `taxmod_stock_book_output` with a negative count — the manufacturing's «Zurück in Bau» or fewer finished — are the Storno of
 * the receipt line that brought each piece in (line_reverses), not a plain counter-line; the pair is hidden as a Storno, the lot
 * counts as taken back, no further lot appears and the stock of the finished material is what is left. A part of a larger lot
 * stays a plain line (no half Storno).
 *
 *     php scripts/dev/output-storno-check.php [path/to/wordpress]
 *
 * Runs inside the modeller's no-write clamp: nothing survives the run. On main before #606 the first block is red.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\Core\Storno;
use TaxmodStock\WordPress\Plugin;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$satz = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'karte', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@karte', 'values' => [(string) $r['label'] => '__W606 Riser bestückt']],
    ['op' => 'create_record', 'ref' => 'auftrag', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@auftrag', 'values' => [(string) $r['label'] => '__W606 Auftrag']],
    ['op' => 'create_record', 'ref' => 'karte2', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@karte2', 'values' => [(string) $r['label'] => '__W606 Satz geprüft']],
    ['op' => 'create_record', 'ref' => 'auftrag2', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@auftrag2', 'values' => [(string) $r['label'] => '__W606 Auftrag geprüft']],
]]);

if (is_wp_error($satz)) {
    echo 'setup: ', $satz->get_error_message(), "\n";
    exit(1);
}

$heute   = '2026-12-19';
$platz   = (int) $r['platz'];
$karte   = (int) $satz['refs']['karte'];
$auftrag = (int) $satz['refs']['auftrag'];
$s       = (new StockService())->structure();
$f       = static fn (string $key): int => $s->field($key);
$lotsOf  = static function (int $thing) use ($f): array {
    $t = (new StockService())->table('lot');

    return array_values(array_filter($t->ids(), static fn (int $l): bool => (int) $t->first($l, $f('lot_thing')) === $thing));
};
$bestand = static fn (int $thing): float => (new StockService())->ledger()->stockOf($thing);
$lines   = static fn (int $deal): array => array_map('intval', (new StockService())->table('transaction')->all($deal, $f('transaction_lines')));

// 1. Two pieces finished (untested: a lot each, D-1342), one taken back.
Plugin::booking(static fn () => Plugin::bookOutput(null, ['reference' => $auftrag, 'place' => $platz, 'lines' => [$karte => 2], 'title' => 'Fertig', 'date' => $heute]));
$lose = $lotsOf($karte);
$pruefe(count($lose) === 2 && $bestand($karte) === 2.0, 'two pieces in, a lot each: 2 in stock');

$zurueck = Plugin::booking(static fn () => Plugin::bookOutput(null, ['reference' => $auftrag, 'place' => $platz, 'lines' => [$karte => -1], 'title' => 'Zurück in Bau', 'date' => $heute]));
$pruefe(is_int($zurueck) && $zurueck > 0, 'the take-back is booked (' . (is_wp_error($zurueck) ? $zurueck->get_error_message() : (string) $zurueck) . ')');

$t        = (new StockService())->table('line');
$storno   = is_int($zurueck) ? $lines($zurueck) : [];
$genannt  = array_values(array_filter(array_map(static fn (int $l): int => (int) $t->first($l, $f('line_reverses')), $storno)));
$lot      = $storno === [] ? 0 : (int) $t->first($storno[0], $f('line_lot'));
$eingang  = array_values(array_filter($t->ids(), static fn (int $l): bool => (int) $t->first($l, $f('line_lot')) === $lot && (float) $t->first($l, $f('line_quantity')) > 0));
$pruefe(count($storno) === 1 && $genannt === [$eingang[0] ?? -1], 'its line is the Storno of the receipt line that brought the piece in (line_reverses ' . implode(',', $genannt) . ')');

$paired = (new Storno($s))->pairedLines($t);
$pruefe(isset($paired[$storno[0] ?? 0], $paired[$eingang[0] ?? 0]), 'the pair is hidden as a Storno in the lists');
$pruefe(isset((new Storno($s))->takenBackLots($t)[$lot]), 'the lot counts as taken back, not as a receipt');
$pruefe($lotsOf($karte) === $lose && $bestand($karte) === 1.0, 'no further lot, one piece left in stock');

// 2. A tested completion of 3 in one lot, one taken back: a part of the lot stays a plain line.
$karte2   = (int) $satz['refs']['karte2'];
$auftrag2 = (int) $satz['refs']['auftrag2'];
Plugin::booking(static fn () => (new StockService())->bookOutput($auftrag2, $platz, [$karte2 => 3.0], $heute, 'Fertig', true));
$teil  = Plugin::booking(static fn () => Plugin::bookOutput(null, ['reference' => $auftrag2, 'place' => $platz, 'lines' => [$karte2 => -1], 'title' => 'Weniger fertig', 'date' => $heute]));
$t     = (new StockService())->table('line');
$named = is_int($teil) ? array_filter(array_map(static fn (int $l): int => (int) $t->first($l, $f('line_reverses')), $lines($teil))) : [1];
$pruefe(is_int($teil) && $named === [] && $bestand($karte2) === 2.0, 'one of a lot of 3 back: a plain line, no half Storno; 2 left');

echo $fehler === 0 ? "output-storno-check: green\n" : "output-storno-check: $fehler failed\n";
exit($fehler === 0 ? 0 : 1);
