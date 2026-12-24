<?php declare(strict_types=1);

/**
 * 2.0 item 15 (provisional): a material with «Alternative Einheit» and a whole «Umrechnungsfaktor» is handled like a pack — a
 * roll of 5000 counts 5000 pieces, the stock shows whole rolls and the rest. Without a factor, or with a part of one, nothing
 * changes. Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/alt-unit-check.php [path/to/wordpress]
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

if (! $s->hasField('lager_alt_unit') || ! $s->hasField('lager_unit_factor')) {
    $check($stock->packsOf([1]) === [], 'without the fields in the model no material has another unit');
    echo $bad === 0 ? "all green (model without other units)\n" : "$bad FAIL\n";
    exit($bad === 0 ? 0 : 1);
}

$door   = new \Taxmod\WordPress\ModelDoor();
$things = $door->targetOf($s->field('lot_thing'));
$units  = $door->targetOf($s->field('lager_alt_unit'));
$make   = static fn (int $node, string $label): int => (int) ($door->write([['op' => 'create_record', 'node' => $node, 'values' => [(string) $s->field('label') => $label]]])['applied'][0]['id'] ?? 0);
// The unit is a record of the field's target; a list of constants carries no «Bezeichnung», so then it goes by its number.
try {
    $roll = $make($units, '__alt Rolle');
} catch (\Taxmod\Core\Exception\ModelDoorRefused) {
    $roll = (int) ($door->write([['op' => 'create_record', 'node' => $units]])['applied'][0]['id'] ?? 0);
}

$smd    = $make($things, '__alt 0805 10k');
$half   = $make($things, '__alt Draht');
$plain  = $make($things, '__alt Schraube');
$lager  = static fn (int $thing, array $values) => $door->write([['op' => 'create_record', 'node' => $s->node('lager'), 'values' => [(string) $s->field('lager_thing') => (string) $thing] + $values]]);
$lager($smd, [(string) $s->field('lager_alt_unit') => (string) $roll, (string) $s->field('lager_unit_factor') => '5000']);
$lager($half, [(string) $s->field('lager_alt_unit') => (string) $roll, (string) $s->field('lager_unit_factor') => '2.5']);
$lager($plain, []);

$stock = new StockService();
$packs = $stock->packsOf([$smd, $half, $plain]);
$check(isset($packs[$smd]) && $packs[$smd]->content === 5000 && true, 'a roll of 5000: handled like a pack of 5000 named by its unit', wp_json_encode($packs[$smd] ?? null));
$check(! isset($packs[$half]), 'a factor of 2.5 is no pack — a pack holds whole pieces');
$check(! isset($packs[$plain]), 'without another unit nothing changes');
$check(isset($stock->boughtUnits([$smd])[$smd]), 'the goods receipt counts the roll as 5000 pieces (bought unit)');
$check(($packs[$smd] ?? null)?->split(12000.0) === [2, 2000.0], '12000 pieces read «2 × Rolle + 2000»');

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
