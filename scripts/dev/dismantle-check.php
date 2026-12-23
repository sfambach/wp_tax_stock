<?php declare(strict_types=1);

/**
 * 2.0 item 36 «Demontage» (provisional): a device lot is taken apart at its place in one Vorgang of the kind «Demontage» —
 * the device lot loses the pieces taken, each part won gets a new lot without value; the Storno brings it back.
 * Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/dismantle-check.php [path/to/wordpress]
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
$s     = $stock->structureWithKinds();

if (! $s->hasValue('kind_dismantle')) {
    try {
        $stock->dismantleLot(1, 1, 1, [1 => 1.0], '2026-12-23');
        $check(false, 'without the kind «Demontage» in the model nothing is booked');
    } catch (\TaxmodStock\Core\StockError $e) {
        $check(true, 'without the kind «Demontage» in the model nothing is booked (' . $e->reason . ')');
    }

    echo $bad === 0 ? "all green (model without «Demontage»)\n" : "$bad FAIL\n";
    exit($bad === 0 ? 0 : 1);
}

$door  = new \Taxmod\WordPress\ModelDoor();
$node  = $door->targetOf($s->field('lot_thing'));
$make  = static fn (string $label): int => (int) ($door->write([['op' => 'create_record', 'node' => $node, 'values' => [(string) $s->field('label') => $label]]])['applied'][0]['id'] ?? 0);
$box   = $make('__dis Old drive');
$motor = $make('__dis Stepper motor');
$chip  = $make('__dis Driver IC');
$place = (int) ($stock->table('location')->ids()[0] ?? 0);
$stock->bookCorrection([['thing' => $box, 'place' => $place, 'quantity' => '2', 'value' => '10']], '__dis in', '2026-12-23');
$stock = new StockService();
$lot   = (int) ($stock->ledger()->lotsOf($box)[0] ?? 0);

$deal  = $stock->dismantleLot($lot, $place, 1, [$motor => 2.0, $chip => 1.0], '2026-12-23');
$stock = new StockService();
$led   = $stock->ledger();
$kind  = (int) $stock->table('transaction')->first($deal, $stock->structureWithKinds()->field('transaction_kind'));
$check($deal > 0 && $kind === $stock->structureWithKinds()->value('kind_dismantle'), 'one Vorgang of the kind «Demontage»', (string) $kind);
$check(abs($led->stockOf($box) - 1.0) < 0.001, 'one drive taken apart: one left', (string) $led->stockOf($box));
$check(abs($led->stockOf($motor) - 2.0) < 0.001 && abs($led->stockOf($chip) - 1.0) < 0.001, 'two motors and one IC at the place', $led->stockOf($motor) . ' / ' . $led->stockOf($chip));
$motorLot = (int) ($led->lotsOf($motor)[0] ?? 0);
$check(! $s->hasField('lot_value') || $stock->table('lot')->first($motorLot, $s->field('lot_value')) === null, 'a part won has no value');

try {
    $stock->dismantleLot($lot, $place, 2, [$motor => 1.0], '2026-12-23');
    $check(false, 'more devices than lie there are refused');
} catch (\TaxmodStock\Core\StockError $e) {
    $check(true, 'more devices than lie there are refused (' . $e->reason . ')');
}

try {
    $stock->dismantleLot($lot, $place, 1, [], '2026-12-23');
    $check(false, 'a device without parts named and without a parts list is refused');
} catch (\TaxmodStock\Core\StockError $e) {
    $check(true, 'a device without parts named and without a parts list is refused (' . $e->reason . ')');
}

$dialog = (new ReflectionMethod(\TaxmodStock\WordPress\Admin\StockPage::class, 'dismantleDialog'))->invoke(new \TaxmodStock\WordPress\Admin\StockPage(), $box, $lot, $place, 1.0);
$check(str_contains($dialog, 'value="demontieren"') && str_contains($dialog, 'name="part_quantity_5"') && str_contains($dialog, 'name="pieces"'), 'the row offers «Demontieren» with the devices and five parts won');

$stock->cancelDeal($deal, null, '2026-12-23 12:00:00', 'check');
$stock = new StockService();
$check(abs($stock->ledger()->stockOf($box) - 2.0) < 0.001 && abs($stock->ledger()->stockOf($motor)) < 0.001, 'the Storno brings the drive back and takes the parts');

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
