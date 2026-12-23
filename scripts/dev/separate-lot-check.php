<?php declare(strict_types=1);

/**
 * Plan 1.2 «Vereinzeln» (provisional): a set lot with a «Set-Inhalt» comes apart into its content at the same place in one
 * Vorgang — the set lot loses the sets taken, each part gets a new lot with the set's order item and its share of the value;
 * the Storno brings it back. Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/separate-lot-check.php [path/to/wordpress]
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require $modeller . '/scripts/dev/lib/no-write.php';

use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

$stock = new StockService();
$s     = $stock->structure();
$door  = new \Taxmod\WordPress\ModelDoor();
$node  = $door->targetOf($s->field('lot_thing'));
$make  = static fn (string $label): int => (int) ($door->write([['op' => 'create_record', 'node' => $node, 'values' => [(string) $s->field('label') => $label]]])['applied'][0]['id'] ?? 0);
$set   = $make('__sep Encoder set');
$knob  = $make('__sep Knob');
$enc   = $make('__sep Encoder');

// The set's content as the set form keeps it (D-1381): stubbed through the kit filter when the model has no «Set-Inhalt».
add_filter(StockService::KIT_FILTER, static fn (mixed $answer, int $thing): mixed => $thing === $set ? ['revision' => 0, 'content' => [$enc => 1, $knob => 2]] : $answer, 10, 2);
$place = (int) ($stock->table('location')->ids()[0] ?? 0);
$stock->bookCorrection([['thing' => $set, 'place' => $place, 'quantity' => '3', 'value' => '6']], '__sep in', '2026-12-23');
$stock = new StockService();
$lot   = (int) ($stock->ledger()->lotsOf($set)[0] ?? 0);
$check($lot > 0 && $stock->kitOf($set) !== null, 'a set lot of 3 with a content of 1 encoder + 2 knobs');

$deal  = $stock->separateLot($lot, $place, 2, '2026-12-23');
$stock = new StockService();
$led   = $stock->ledger();
$check($deal > 0 && abs($led->stockOf($set) - 1.0) < 0.001, 'two sets taken apart: one set left', (string) $led->stockOf($set));
$check(abs($led->stockOf($enc) - 2.0) < 0.001 && abs($led->stockOf($knob) - 4.0) < 0.001, 'two encoders and four knobs at the place', $led->stockOf($enc) . ' / ' . $led->stockOf($knob));
$check(abs((float) ($led->placesOf((int) ($led->lotsOf($knob)[0] ?? 0))[$place] ?? 0.0) - 4.0) < 0.001, 'the knobs lie where the set lay');

try {
    $stock->separateLot($lot, $place, 2, '2026-12-23');
    $check(false, 'more sets than lie there are refused');
} catch (\TaxmodStock\Core\StockError $e) {
    $check(true, 'more sets than lie there are refused (' . $e->reason . ')');
}

$stock->cancelDeal($deal, null, '2026-12-23 12:00:00', 'check');
$stock = new StockService();
$check(abs($stock->ledger()->stockOf($set) - 3.0) < 0.001 && abs($stock->ledger()->stockOf($knob)) < 0.001, 'the Storno brings the three sets back');

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
