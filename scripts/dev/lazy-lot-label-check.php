<?php declare(strict_types=1);

/**
 * Load time 22.12.: «Eingebucht» draws a print dialog per lot whose inside comes when it opens. The inside asked then is the one
 * drawn with the page before — the same title, copies and template (label, printer) — and the switch '0' draws it as before.
 * Builds its own small structure (a material group and a lot node) and writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/lazy-lot-label-check.php [path/to/wordpress]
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

use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

if (version_compare(\Taxmod\WordPress\Plugin::VERSION, \TaxmodStock\WordPress\Plugin::LAZY_LABELS_MODELLER, '<') || ! has_filter('taxmod_label_inside')) {
    echo "  SKIP needs modeller " . \TaxmodStock\WordPress\Plugin::LAZY_LABELS_MODELLER . " and Etiketten with taxmod_label_inside: the dialogs are drawn with the page as before\n";
    exit(0);
}

$text  = (int) ((new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->byImplementations([\Taxmod\Core\Model\Type\TextType::class])[\Taxmod\Core\Model\Type\TextType::class]->id ?? 0);
$top   = (int) (wp_get_ability('taxmod/read-tree')->execute(['depth' => 1])['root'] ?? 0);
$built = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'g', 'name' => '__ll Widerstände', 'parent' => $top],
    ['op' => 'add_field', 'ref' => 'label', 'node' => '@g', 'target' => $text, 'name' => '__ll Bezeichnung', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'create_node', 'ref' => 'l', 'name' => '__ll Posten', 'parent' => $top],
    ['op' => 'add_field', 'ref' => 'thing', 'node' => '@l', 'target' => '@g', 'name' => '__ll Material', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
]]);
$r = is_array($built) ? $built['refs'] : [];
$check(($r['g'] ?? 0) > 0 && ($r['thing'] ?? 0) > 0, 'a material group and a lot node of its own', is_wp_error($built) ? $built->get_error_message() : '');
$nodes = array_fill_keys(['lager', 'transaction', 'line', 'location', 'order', 'purchase', 'money', 'firm'], (int) $r['g']) + ['lot' => (int) $r['l']];
$keys  = ['lager_thing', 'lager_single', 'lager_min', 'lot_location', 'lot_value', 'line_counted', 'purchase_quantity', 'purchase_landed_price', 'purchase_unit_price',
    'lot_date', 'line_lot', 'line_quantity', 'line_reverses', 'transaction_date', 'transaction_source', 'transaction_kind', 'transaction_order', 'transaction_lines',
    'images', 'lot_purchase', 'order_status', 'order_lines', 'purchase_undetermined', 'purchase_model', 'money_amount', 'money_unit',
    'purchase_number', 'purchase_arrived_on', 'firm_name', 'firm_order_link', 'firm_product_link', 'order_platform', 'description'];
update_option(StockService::OPTION, ['nodes' => $nodes, 'fields' => array_fill_keys($keys, 1) + ['label' => (int) $r['label'], 'lot_thing' => (int) $r['thing']], 'values' => array_fill_keys(['kind_receipt', 'kind_consumption', 'kind_count', 'source_manual', 'location_default', 'status_partial', 'status_received', 'status_draft', 'test_ok', 'test_partial', 'test_maintenance', 'test_defect', 'condition_new', 'condition_untested'], 1)]);

$change = [];
foreach (range(1, 3) as $n) {
    $change[] = ['op' => 'create_record', 'ref' => 'm' . $n, 'node' => (string) $r['g'], 'values' => [(string) $r['label'] => '__ll Widerstand ' . $n]];
    $change[] = ['op' => 'create_record', 'ref' => 'p' . $n, 'node' => (string) $r['l'], 'values' => [(string) $r['thing'] => '@m' . $n]];
}
$made = wp_get_ability('taxmod/apply')->execute(['changes' => $change]);
$refs = is_array($made) ? $made['refs'] : [];
$lots = array_map('intval', [$refs['p1'] ?? 0, $refs['p2'] ?? 0, $refs['p3'] ?? 0]);
$check(! in_array(0, $lots, true), 'three lots of three materials', is_wp_error($made) ? $made->get_error_message() : '');

$asked = [];
$take  = static function (string $as) use (&$asked): Closure {
    return static function (mixed $html, string $prefix = '', int $id = 0, string $title = '', string $subtitle = '', int $copies = 1, array $template = []) use (&$asked, $as): mixed {
        $asked[$as][$id] = [$title, $copies, $template];

        return $html;
    };
};
add_filter('taxmod_label_button', $take('button'), 1, 7);
add_filter('taxmod_label_inside', $take('inside'), 1, 7);
$page = new StockPage(new StockService());

$eager = $page->lotLabelButtons($lots);
$drawn = $asked['button'] ?? [];
$asked = [];
$lazy  = $page->lotLabelButtons($lots, true);
$shell = $asked['button'] ?? [];
$check(count($eager) === 3 && count($lazy) === 3 && count($drawn) === 3, 'every lot has its print button, with the page and lazy');
$check(array_map(static fn (array $a): array => $a[2], $shell) === array_combine($lots, array_map(static fn (int $lot): array => ['lazy' => ['source' => StockPage::DETAILS_LOT_LABEL, 'args' => ['lot' => (string) $lot]]], $lots)), 'lazy, each dialog only names its lot');
$check(array_map(static fn (array $a): string => $a[0], $shell) === array_map(static fn (array $a): string => $a[0], $drawn), 'with the same title');
$check(! str_contains(implode('', $lazy), '<option') && str_contains(implode('', $lazy), 'taxmod-list-lazy'), 'the page carries no choice, only the placeholder');

$inside = [];
foreach ($lots as $lot) {
    $inside[$lot] = (string) apply_filters('taxmod_list_details', null, StockPage::DETAILS_LOT_LABEL, ['lot' => (string) $lot]);
}
$check(($asked['inside'] ?? []) == $drawn, 'opened, each dialog asks the same title, copies and template as drawn with the page', json_encode([$asked['inside'] ?? [], $drawn]));
$check(count(array_filter($inside)) === 3, 'and Etiketten draws its inside');
$check(apply_filters('taxmod_list_details', null, StockPage::DETAILS_LOT_LABEL, ['lot' => '0']) === null, 'a lot that is not there gives nothing (the dialog says it could not be loaded)');

update_option(StockPage::LAZY_LABELS, '0', false);
$asked = [];
$page->lotLabelButtons($lots, true);
$check(($asked['button'] ?? []) == $drawn, "switch '0': drawn with the page as before");
delete_option(StockPage::LAZY_LABELS);

echo $bad === 0 ? "lazy-lot-label-check: all green\n" : "lazy-lot-label-check: {$bad} FAILED\n";
exit($bad === 0 ? 0 : 1);
