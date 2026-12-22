<?php declare(strict_types=1);

/**
 * Load time 22.12. (Slot 4: {@see \TaxmodStock\WordPress\StockService::things()} named ~2700 materials on every list page,
 * 80–122 ms): the names come from the modeller's kept first values. They must read exactly as when every value is read — a
 * typed name, a description standing in for a missing one (cut at 60), a name a naming rule composes — in this request and the
 * next one, and after the name changes.
 *
 *     php scripts/dev/kept-names-check.php /path/to/wordpress
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_ADMIN', true);
define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require $modeller . '/scripts/dev/lib/no-write.php';

use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\LivePresetReads;
use Taxmod\WordPress\Persistence\Query;
use Taxmod\WordPress\Persistence\ShapeSnapshots;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

if (! method_exists(ModelDoor::class, 'firstValuesOf') || version_compare(\Taxmod\WordPress\Plugin::VERSION, \TaxmodStock\WordPress\Plugin::KEPT_NAMES_MODELLER, '<')) {
    // Until the modeller of the load-time bundle is released the full read stays, which every other check covers.
    echo "  SKIP this modeller keeps no first values (needs 0.2.444): the names are read in full as before\n";
    exit(0);
}

$next = static function (): void {
    ShapeSnapshots::endOfRequest();
    (new ReflectionProperty(Query::class, 'modelWritten'))->setValue(null, 0);
    ShapeSnapshots::forgetRequest();
    LivePresetReads::forget();
    wp_cache_delete('alloptions', 'options');
};
// A node of its own with «Bezeichnung» and «Beschreibung»; the rest of the structure the reader requires points at unused fields.
$text  = (int) ((new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->byImplementations([\Taxmod\Core\Model\Type\TextType::class])[\Taxmod\Core\Model\Type\TextType::class]->id ?? 0);
$top   = (int) (wp_get_ability('taxmod/read-tree')->execute(['depth' => 1])['root'] ?? 0);
$built = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'g', 'name' => '__kn Widerstände', 'parent' => $top],
    ['op' => 'add_field', 'ref' => 'label', 'node' => '@g', 'target' => $text, 'name' => '__kn Bezeichnung', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'about', 'node' => '@g', 'target' => $text, 'name' => '__kn Beschreibung', 'kind' => 'composition', 'multiplicity' => '0..1'],
]]);
$r     = is_array($built) ? $built['refs'] : [];
$group = (int) ($r['g'] ?? 0);
$label = (int) ($r['label'] ?? 0);
$about = (int) ($r['about'] ?? 0);
$nodes = array_fill_keys(['lager', 'lot', 'transaction', 'line', 'location', 'order', 'purchase', 'money', 'firm'], $group);
$keys  = ['lager_thing', 'lager_single', 'lager_min', 'lot_location', 'lot_value', 'line_counted', 'purchase_quantity', 'purchase_landed_price', 'purchase_unit_price',
    'lot_date', 'line_lot', 'line_quantity', 'line_reverses', 'transaction_date', 'transaction_source', 'transaction_kind', 'transaction_order', 'transaction_lines',
    'images', 'lot_thing', 'lot_purchase', 'order_status', 'order_lines', 'purchase_undetermined', 'purchase_model', 'money_amount', 'money_unit',
    'purchase_number', 'purchase_arrived_on', 'firm_name', 'firm_order_link', 'firm_product_link', 'order_platform'];
update_option(StockService::OPTION, ['nodes' => $nodes, 'fields' => array_fill_keys($keys, 1) + ['label' => $label, 'description' => $about], 'values' => array_fill_keys(['kind_receipt', 'kind_consumption', 'kind_count', 'source_manual', 'location_default', 'status_partial', 'status_received', 'status_draft', 'test_ok', 'test_partial', 'test_maintenance', 'test_defect', 'condition_new', 'condition_untested'], 1)]);
$check($group > 0 && $label > 0 && $about > 0, 'a group of its own with «Bezeichnung» and «Beschreibung»', is_wp_error($built) ? $built->get_error_message() : '');
$long   = str_repeat('Widerstand Metallschicht ', 4);
$many   = ModelDoor::KEPT_FROM + 20;
$change = [];

foreach (range(1, $many) as $n) {
    $values   = $n % 3 === 0 ? [(string) $about => $n . ' ' . $long] : [(string) $label => '__kn Material ' . $n];
    $change[] = ['op' => 'create_record', 'ref' => 'm' . $n, 'node' => (string) $group] + ($values === [] ? [] : ['values' => $values]);
}

$made = wp_get_ability('taxmod/apply')->execute(['changes' => $change]);
$check(is_array($made), "{$many} materials, every third named only by its description", is_wp_error($made) ? $made->get_error_message() : '');
$ids  = array_values(array_map('intval', $made['refs'] ?? []));
$read = static function (string $switch) use ($ids): array {
    update_option(StockService::KEPT_NAMES, $switch, false);
    $names = (new StockService())->recordLabels($ids);
    ksort($names);

    return $names;
};

$next();
$all = $read('0');
$next();
$read('1');
$next();
$kept = $read('1');
$check(ShapeSnapshots::hits() > 0, 'the next request takes the names from the modeller\'s file', 'hits ' . ShapeSnapshots::hits());
$check($kept === $all && count($all) === $many, 'and they read as when every value is read (' . count($all) . ')');
$cut = (string) ($kept[$ids[2]] ?? '');
$check(str_ends_with($cut, '…') && mb_strlen($cut) === 60, 'a material without a name is named by its description, cut at 60: «' . $cut . '»');

wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $ids[0], 'values' => [(string) $label => '__kn umbenannt']]]]);
$next();
$check(($read('1')[$ids[0]] ?? '') === '__kn umbenannt' && $read('1') === $read('0'), 'a renamed material is read with its new name in the next request');
delete_option(StockService::KEPT_NAMES);

echo $bad === 0 ? "kept-names-check: all green\n" : "kept-names-check: {$bad} FAILED\n";
exit($bad === 0 ? 0 : 1);
