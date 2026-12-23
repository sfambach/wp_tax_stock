<?php declare(strict_types=1);

/**
 * 2.0 item B6 (provisional): a material with «Seriennummernpflicht» shows «Seriennummer fehlt» on its lots; a lot of one
 * piece takes a serial number, a lot of more pieces does not, and no number is given twice.
 * Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/serial-check.php [path/to/wordpress]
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

if (! $s->hasField('lot_serial') || ! $s->hasField('lager_serial_required')) {
    $check(! $stock->serialRequired(1), 'without the fields in the model no material asks a serial number');
    echo $bad === 0 ? "all green (model without serial fields)\n" : "$bad FAIL\n";
    exit($bad === 0 ? 0 : 1);
}

$door  = new \Taxmod\WordPress\ModelDoor();
$node  = $door->targetOf($s->field('lot_thing'));
$make  = static fn (string $label): int => (int) ($door->write([['op' => 'create_record', 'node' => $node, 'values' => [(string) $s->field('label') => $label]]])['applied'][0]['id'] ?? 0);
$board = $make('__ser Own board');
$place = (int) ($stock->table('location')->ids()[0] ?? 0);
$stock->bookCorrection([['thing' => $board, 'place' => $place, 'quantity' => '1', 'value' => '5']], '__ser in', '2026-12-23');
$stock->bookCorrection([['thing' => $board, 'place' => $place, 'quantity' => '1', 'value' => '5']], '__ser in 2', '2026-12-23');
$stock->bookCorrection([['thing' => $board, 'place' => $place, 'quantity' => '3', 'value' => '5']], '__ser in 3', '2026-12-23');
$stock = new StockService();
[$one, $two, $three] = array_map('intval', array_slice($stock->ledger()->lotsOf($board), 0, 3));
$check(! $stock->serialRequired($board), 'the switch is off by default (Stefan 23.12. Q5)');

$lager = $stock->lagerRecordOf($board);
$door->write($lager === null
    ? [['op' => 'create_record', 'node' => $s->node('lager'), 'values' => [(string) $s->field('lager_thing') => (string) $board, (string) $s->field('lager_serial_required') => '1']]]
    : [['op' => 'set_values', 'record' => (string) $lager, 'values' => [(string) $s->field('lager_serial_required') => '1']]]);
$stock = new StockService();
$check($stock->serialRequired($board), 'switched on, the material asks a serial number of each piece');

$page   = new \TaxmodStock\WordPress\Admin\StockPage();
$dialog = (new ReflectionMethod(\TaxmodStock\WordPress\Admin\StockPage::class, 'serialDialog'))->invoke($page, $board, $one);
$check(str_contains($dialog, 'value="seriennummer"') && str_contains($dialog, 'name="serial"'), 'the lot row offers «Seriennummer fehlt»');

$stock->setLotSerial($one, 'ACR-26166-001');
$stock = new StockService();
$check($stock->serialOf($one) === 'ACR-26166-001', 'a lot of one piece takes its serial number');

foreach ([[$two, 'acr-26166-001', 'serial_taken', 'the same number is never given twice'], [$three, 'ACR-26166-003', 'serial_needs_one_piece', 'a lot of three takes no serial number']] as [$lot, $serial, $reason, $what]) {
    try {
        $stock->setLotSerial($lot, $serial);
        $check(false, $what);
    } catch (\TaxmodStock\Core\StockError $e) {
        $check($e->reason === $reason, $what . ' (' . $e->reason . ')');
    }
}

$stock->setLotSerial($one, '');
$check((new StockService())->serialOf($one) === '', 'an empty number takes it away');

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
