<?php declare(strict_types=1);

/**
 * 2.0 item B1 (provisional): a purchase keeps its «Unterpositionen» in the model — the set form's rows — replaced as a whole,
 * cleared by an empty list, and the kept set form comes back from them when no transient is left. Writes nothing that stays
 * (lib/no-write.php).
 *
 *     php scripts/dev/sub-lines-check.php [path/to/wordpress]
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

if (! $stock->keepsSubLines()) {
    $check($stock->subLinesOf(1) === [], 'without «Unterpositionen» in the model a purchase has none');
    echo $bad === 0 ? "all green (model without sub-lines)\n" : "$bad FAIL\n";
    exit($bad === 0 ? 0 : 1);
}

$door     = new \Taxmod\WordPress\ModelDoor();
$thing    = (int) ($door->write([['op' => 'create_record', 'node' => (string) get_option('taxmod_branch_model_id'), 'values' => [(string) $s->field('label') => '__sub thing']]])['applied'][0]['id'] ?? 0);
$other    = (int) ($door->write([['op' => 'create_record', 'node' => (string) get_option('taxmod_branch_model_id'), 'values' => [(string) $s->field('label') => '__sub other']]])['applied'][0]['id'] ?? 0);
$purchase = (int) ($door->write([['op' => 'create_record', 'node' => $s->node('purchase'), 'values' => [(string) $s->field('label') => '__sub item']]])['applied'][0]['id'] ?? 0);
$check($thing > 0 && $other > 0 && $purchase > 0 && $stock->subLinesOf($purchase) === [], 'a new purchase has no sub-lines');

$lines = static fn (): array => array_map(static fn (array $l): array => [$l['thing'], $l['quantity']], (new StockService())->subLinesOf($purchase));

$stock->subLinesOf($purchase);
$stock->setSubLines($purchase, [['thing' => $thing, 'quantity' => 3.0], ['thing' => 0, 'quantity' => 1.0], ['thing' => $other, 'quantity' => 2.5]]);
$check(array_column($stock->subLinesOf($purchase), 'thing') === [$thing, $other], 'the same service reads the lines right after writing them', json_encode($stock->subLinesOf($purchase)));
$check($lines() === [[$thing, 3.0], [$other, 2.5]], 'two lines kept, the one without a material left out', json_encode($lines()));

(new StockService())->setSubLines($purchase, [['thing' => $other, 'quantity' => 1.0]]);
$check($lines() === [[$other, 1.0]], 'kept again: the lines are replaced, not added', json_encode($lines()));

delete_transient('taxmod_stock_set_draft_' . $purchase);
$draft = (new ReflectionMethod(\TaxmodStock\WordPress\Admin\StockPage::class, 'setDraft'))->invoke(null, $purchase);
$check(is_array($draft) && count($draft['rows']) === 1 && $draft['rows'][0]['thing'] === $other, 'without the transient the set form comes back from the model');

(new StockService())->setSubLines($purchase, []);
$check($lines() === [], 'an empty list clears them');
$check((new ReflectionMethod(\TaxmodStock\WordPress\Admin\StockPage::class, 'setDraft'))->invoke(null, $purchase) === null, 'and the set form opens as the first time');

// Zwischenlauf 5: live «Anzahl» is a unit value (149000111013) — the same field made one here (rolled back with the bracket), then
// the lines are written with the material's unit («Stück» where it names none) and read back as numbers.
$countField = $s->field('sub_line_count');
$piece      = $s->hasValue('unit_piece') ? $s->value('unit_piece') : 0;

// A site without «Stück» in the Lager structure gets a test unit (option and node rolled back with the bracket).
if ($piece === 0 && (int) get_option(\Taxmod\WordPress\Persistence\UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0) > 0) {
    $unit  = wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'create_node', 'ref' => 'st', 'name' => '__sub Stück', 'class' => 'Unit',
        'parent' => (int) get_option(\Taxmod\WordPress\Persistence\UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0)]]]);
    $piece = is_wp_error($unit) ? 0 : (int) ($unit['refs']['st'] ?? 0);
    $kept  = (array) get_option(StockService::OPTION, []);
    $kept['values']['unit_piece'] = $piece;
    update_option(StockService::OPTION, $kept);
}

if ($piece > 0 && $door->amountFields([$countField]) === []) {
    $made = wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'convert_to_unit_value', 'node' => (string) $s->node('sub_line'), 'field' => (string) $countField,
        'target' => (string) \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId(), 'unit' => (string) $piece]]]);
    $check(! is_wp_error($made), '«Anzahl» made a unit value as live', is_wp_error($made) ? $made->get_error_message() : '');
}

$door2 = new \Taxmod\WordPress\ModelDoor();

if ($piece > 0 && $door2->amountFields([$countField]) !== []) {
    (new StockService())->setSubLines($purchase, [['thing' => $thing, 'quantity' => 5.0], ['thing' => $other, 'quantity' => 2.5]]);
    $check($lines() === [[$thing, 5.0], [$other, 2.5]], 'unit value: the lines are written and read back with their count', json_encode($lines()));
    $sub   = (new StockService())->subLinesOf($purchase);
    $held  = (new \Taxmod\WordPress\ModelDoor())->unitValueParts(array_map('intval', (array) ((new \Taxmod\WordPress\ModelDoor())->records($s->node('sub_line'))[$sub[0]['part'] ?? 0][$countField] ?? [])));
    $first = array_values(array_filter($held))[0] ?? null;
    $check(is_array($first) && (int) $first['unit'] === $piece, 'unit value: the count says «Stück» where the material names no unit', json_encode($held));
    (new StockService())->setSubLines($purchase, []);
    $check($lines() === [], 'unit value: an empty list clears them');
} else {
    $check(false, 'unit value: «Anzahl» could not be made a unit value here — the live shape went unchecked');
}

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
