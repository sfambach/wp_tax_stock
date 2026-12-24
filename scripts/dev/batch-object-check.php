<?php declare(strict_types=1);

/**
 * 2.0 item B5 (provisional, live act 895659): a batch is a record of its own — number, material, expiry date — a lot names
 * it («Charge (Objekt)»), the same number of the same material is the same batch, and taking goes by the expiry date first
 * (FEFO) before the oldest lot (FIFO). Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/batch-object-check.php [path/to/wordpress]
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

if (! $stock->batchesKept()) {
    $check($stock->batchOf(1) === null, 'without «Chargen» in the model no lot has a batch record');
    echo $bad === 0 ? "all green (model without batch records)\n" : "$bad FAIL\n";
    exit($bad === 0 ? 0 : 1);
}

$s     = $stock->structure();
$door  = new \Taxmod\WordPress\ModelDoor();
$thing = (int) ($door->write([['op' => 'create_record', 'node' => $door->targetOf($s->field('lot_thing')), 'values' => [(string) $s->field('label') => '__bo Flux']]])['applied'][0]['id'] ?? 0);
$place = (int) ($stock->table('location')->ids()[0] ?? 0);
$stock->bookCorrection([['thing' => $thing, 'place' => $place, 'quantity' => '1', 'value' => '1']], '__bo old', '2026-01-10');
$stock->bookCorrection([['thing' => $thing, 'place' => $place, 'quantity' => '1', 'value' => '1']], '__bo new', '2026-06-10');
$stock = new StockService();
[$old, $new] = $stock->ledger()->lotsOf($thing) + [0, 0];
$check($old > 0 && $new > 0 && $stock->ledger()->proposedLot($thing) === $old, 'without batches the oldest lot is taken first (FIFO)');

$stock->setLotBatch($old, 'B-2026-A', '2027-12-31');
$stock = new StockService();
$stock->setLotBatch($new, 'B-2026-B', '2027-03-31');
$stock = new StockService();
$a = $stock->batchOf($old);
$b = $stock->batchOf($new);
$check(($a['number'] ?? '') === 'B-2026-A' && ($a['expiry'] ?? '') === '2027-12-31', 'the lot names its batch with number and expiry date', wp_json_encode($a));
$check($stock->ledger()->proposedLot($thing) === $new, 'the batch expiring first is taken first (FEFO), though its lot is younger');
$check($stock->ledger()->lotsToTake($thing) === [$new, $old] && $stock->ledger()->lotsOf($thing) === [$old, $new], 'lists keep oldest first; only taking goes by expiry');

$stock->setLotBatch($old, 'b-2026-b');
$stock = new StockService();
$check(($stock->batchOf($old)['id'] ?? 0) === ($b['id'] ?? -1) && ($stock->batchOf($old)['expiry'] ?? '') === '2027-03-31', 'the same number of the same material is the same batch, with its date');

$stock->setLotBatch($old, '');
$stock = new StockService();
$check($stock->batchOf($old) === null && $stock->batchOf($new) !== null, 'an empty number takes the batch off the lot; the batch stays for its other lots');

try {
    $stock->setLotBatch($new, 'B-X', '31.12.2027');
    $check(false, 'a date not as Y-m-d is refused');
} catch (\TaxmodStock\Core\StockError $e) {
    $check(true, 'a date not as Y-m-d is refused (' . $e->reason . ')');
}

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
