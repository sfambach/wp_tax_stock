<?php declare(strict_types=1);

/**
 * 2.0 item B5 (provisional): a material with «Chargenpflicht» shows «Charge fehlt» on a lot without an order number behind
 * it; the switch is off by default.
 * Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/batch-check.php [path/to/wordpress]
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

if (! $s->hasField('lager_batch_required')) {
    $check(! $stock->batchRequired(1), 'without the field in the model no material asks a batch');
    echo $bad === 0 ? "all green (model without batch field)\n" : "$bad FAIL\n";
    exit($bad === 0 ? 0 : 1);
}

$door  = new \Taxmod\WordPress\ModelDoor();
$node  = $door->targetOf($s->field('lot_thing'));
$board = (int) ($door->write([['op' => 'create_record', 'node' => $node, 'values' => [(string) $s->field('label') => '__bat Own board']]])['applied'][0]['id'] ?? 0);
$place = (int) ($stock->table('location')->ids()[0] ?? 0);
$stock->bookCorrection([['thing' => $board, 'place' => $place, 'quantity' => '2', 'value' => '5']], '__bat in', '2026-12-23');
$stock = new StockService();
$lot   = (int) ($stock->ledger()->lotsOf($board)[0] ?? 0);
$page  = new \TaxmodStock\WordPress\Admin\StockPage();
$mark  = new ReflectionMethod(\TaxmodStock\WordPress\Admin\StockPage::class, 'batchMissing');
$check(! $stock->batchRequired($board) && $mark->invoke($page, $board, $lot, '') === '', 'the switch is off by default: no mark');

$door->write([['op' => 'create_record', 'node' => $s->node('lager'), 'values' => [(string) $s->field('lager_thing') => (string) $board, (string) $s->field('lager_batch_required') => '1']]]);
$stock = new StockService();
$page  = new \TaxmodStock\WordPress\Admin\StockPage();
$check($stock->batchRequired($board), 'switched on, the material asks a batch of each lot');
if ($stock->batchesKept()) {
    // Stage 2.0 item B5 (act 895659): with batches as records the mark is the batch dialog, offering the order number.
    $without = (string) $mark->invoke($page, $board, $lot, \TaxmodStock\Core\LabelKind::Lot->code($lot));
    $check(str_contains($without, 'value="charge"') && str_contains($without, esc_html__('Batch missing', 'taxmod-stock')), 'a lot without a batch offers «Charge fehlt» as its batch dialog');
    $check(str_contains((string) $mark->invoke($page, $board, $lot, 'JLC-2412-0815'), 'value="JLC-2412-0815"'), 'the dialog offers the order number as batch number');
} else {
    $check(str_contains($mark->invoke($page, $board, $lot, \TaxmodStock\Core\LabelKind::Lot->code($lot)), 'taxmod-stock-batch-missing'), 'a lot without an order number says «Charge fehlt»');
    $check($mark->invoke($page, $board, $lot, 'JLC-2412-0815') === '', 'a lot with its order number as batch says nothing');
}

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
