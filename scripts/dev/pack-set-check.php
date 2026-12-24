<?php declare(strict_types=1);

/**
 * Plan 2.0 B12 «Satz packen» (provisional): sets packed from their parts at one place in one Vorgang — the parts leave their
 * lots, the sets come in as a new lot worth what the parts were worth; too few parts are refused; the Storno brings the parts
 * back. Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/pack-set-check.php [path/to/wordpress]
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
$set   = $make('__pack Encoder set');
$knob  = $make('__pack Knob');
$enc   = $make('__pack Encoder');

// The set's content as the set form keeps it (D-1381): stubbed through the kit filter when the model has no «Set-Inhalt».
add_filter(StockService::KIT_FILTER, static fn (mixed $answer, int $thing): mixed => $thing === $set ? ['revision' => 0, 'content' => [$enc => 1, $knob => 2]] : $answer, 10, 2);
$place = (int) ($stock->table('location')->ids()[0] ?? 0);
$stock->bookCorrection([['thing' => $enc, 'place' => $place, 'quantity' => '3', 'value' => '2'], ['thing' => $knob, 'place' => $place, 'quantity' => '5', 'value' => '0.5']], '__pack in', '2026-12-23');
$stock = new StockService();
$check(abs($stock->ledger()->stockOf($enc) - 3.0) < 0.001 && abs($stock->ledger()->stockOf($knob) - 5.0) < 0.001, '3 encoders and 5 knobs lie at the place');

$deal  = $stock->packSet($set, 2, $place, '2026-12-23');
$stock = new StockService();
$led   = $stock->ledger();
$check($deal > 0 && abs($led->stockOf($set) - 2.0) < 0.001, 'two sets packed', (string) $led->stockOf($set));
$check(abs($led->stockOf($enc) - 1.0) < 0.001 && abs($led->stockOf($knob) - 1.0) < 0.001, 'one encoder and one knob left', $led->stockOf($enc) . ' / ' . $led->stockOf($knob));
$setLot = (int) ($led->lotsOf($set)[0] ?? 0);
$check(abs((float) ($led->placesOf($setLot)[$place] ?? 0.0) - 2.0) < 0.001, 'the sets lie where the parts lay');
$worth = (new ReflectionMethod(StockService::class, 'valuesPerPiece'))->invoke($stock, [$setLot])[$setLot]['amount'] ?? null;
$check($worth !== null && abs($worth - 3.0) < 0.001, 'a set is worth its parts: 2 + 2 × 0.50 = 3.00', var_export($worth, true));
$check(($stock->packedLots()[$setLot] ?? 0) === $deal, 'run 7: the set lot\'s origin is the packing, not a stocktaking');

try {
    $stock->packSet($set, 1, $place, '2026-12-23');
    $check(false, 'too few parts are refused');
} catch (\TaxmodStock\Core\StockError $e) {
    $check($e->reason === 'not_enough_to_pack' && str_contains($e->detail, '__pack') && ! str_contains($e->detail, '@'), 'too few parts are refused, naming the part (run 7)', $e->detail);
}

$stock->cancelDeal($deal, null, '2026-12-23 12:00:00', 'check');
$stock = new StockService();
$check(abs($stock->ledger()->stockOf($set)) < 0.001 && abs($stock->ledger()->stockOf($knob) - 5.0) < 0.001, 'the Storno brings the parts back');

$dialog = (string) (new ReflectionMethod(\TaxmodStock\WordPress\Admin\StockPage::class, 'packDialog'))->invoke(new \TaxmodStock\WordPress\Admin\StockPage(), $set, [$enc => 1.0, $knob => 2.0], [$enc => '__pack Encoder', $knob => '__pack Knob']);
$check(! str_contains($dialog, '(P-0)'), 'run 7: the dialog title names no lot «(P-0)»');
$check(str_contains($dialog, 'satzpacken') && str_contains($dialog, '__pack Knob') && str_contains($dialog, 'name="sets"'), 'the set material offers «Pack sets» with its parts');

echo $bad === 0 ? "pack-set-check: green\n" : "pack-set-check: $bad FAIL\n";
exit($bad === 0 ? 0 : 1);
