<?php declare(strict_types=1);
/**
 * Stefan 22.12.2026 «bestell einzelposition detail kein button für einbuchen»: the page of one order item (Einkauf `kauf=<id>`)
 * carries «Book in at goods in», which jumps to the item's row in the goods receipt of its order (`#taxmod-stock-purchase-<id>`),
 * and is grey with the reason once the item is booked in.
 *
 *     php scripts/dev/purchase-bookin-check.php [path/to/wordpress]
 *
 * Builds its own order with a booked and an unbooked item; the modeller's no-write bracket undoes it all.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);
define('WP_ADMIN', true);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\Admin\PurchasePage;
use TaxmodStock\WordPress\StockService;

$bad = 0;
$pruefe = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — {$detail}") . "\n";
    $bad += $ok ? 0 : 1;
};

wp_set_current_user(1);

// An order of two items, one of them booked into a lot — on nodes of its own, pointed at through the stock option (as lazy-lot-label-check).
$text  = (int) ((new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->byImplementations([\Taxmod\Core\Model\Type\TextType::class])[\Taxmod\Core\Model\Type\TextType::class]->id ?? 0);
$top   = (int) (wp_get_ability('taxmod/read-tree')->execute(['depth' => 1])['root'] ?? 0);
$built = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'g', 'name' => '__pb Allerlei', 'parent' => $top],
    ['op' => 'add_field', 'ref' => 'label', 'node' => '@g', 'target' => $text, 'name' => '__pb Bezeichnung', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'create_node', 'ref' => 'p', 'name' => '__pb Bestellpositionen', 'parent' => $top],
    ['op' => 'create_node', 'ref' => 'o', 'name' => '__pb Bestellungen', 'parent' => $top],
    ['op' => 'add_field', 'ref' => 'lines', 'node' => '@o', 'target' => '@p', 'name' => '__pb Positionen', 'kind' => 'aggregation', 'multiplicity' => '0..*'],
    ['op' => 'create_node', 'ref' => 'l', 'name' => '__pb Posten', 'parent' => $top],
    ['op' => 'add_field', 'ref' => 'from', 'node' => '@l', 'target' => '@p', 'name' => '__pb Bestellposition', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
]]);
$r = is_array($built) ? $built['refs'] : [];
$pruefe(($r['lines'] ?? 0) > 0 && ($r['from'] ?? 0) > 0, 'order, order item and lot nodes of their own', is_wp_error($built) ? $built->get_error_message() : '');
$nodes = array_fill_keys(['lager', 'transaction', 'line', 'location', 'money', 'firm'], (int) $r['g']) + ['order' => (int) $r['o'], 'purchase' => (int) $r['p'], 'lot' => (int) $r['l']];
$keys  = ['lager_thing', 'lager_single', 'lager_min', 'lot_location', 'lot_value', 'line_counted', 'purchase_quantity', 'purchase_landed_price', 'purchase_unit_price',
    'lot_date', 'line_lot', 'line_quantity', 'line_reverses', 'transaction_date', 'transaction_source', 'transaction_kind', 'transaction_order', 'transaction_lines',
    'images', 'order_status', 'purchase_undetermined', 'purchase_model', 'money_amount', 'money_unit', 'lot_thing',
    'purchase_number', 'purchase_arrived_on', 'firm_name', 'firm_order_link', 'firm_product_link', 'order_platform', 'description'];
update_option(StockService::OPTION, ['nodes' => $nodes, 'fields' => array_fill_keys($keys, 1) + ['label' => (int) $r['label'], 'order_lines' => (int) $r['lines'], 'lot_purchase' => (int) $r['from']],
    'values' => array_fill_keys(['kind_receipt', 'kind_consumption', 'kind_count', 'source_manual', 'location_default', 'status_partial', 'status_received', 'status_draft'], 1)]);

$made = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'p1', 'node' => (string) $r['p'], 'values' => []],
    ['op' => 'create_record', 'ref' => 'p2', 'node' => (string) $r['p'], 'values' => []],
    ['op' => 'create_record', 'ref' => 'o1', 'node' => (string) $r['o'], 'values' => [(string) $r['lines'] => ['@p1', '@p2']]],
    ['op' => 'create_record', 'ref' => 'l1', 'node' => (string) $r['l'], 'values' => [(string) $r['from'] => '@p1']],
]]);
$refs    = is_array($made) ? $made['refs'] : [];
$booked  = (int) ($refs['p1'] ?? 0) ?: null;
$open    = (int) ($refs['p2'] ?? 0) ?: null;
$orderOf = [(int) $open => (int) ($refs['o1'] ?? 0)];
$pruefe($booked !== null && $open !== null && $orderOf[$open] > 0, 'an order with a booked and an unbooked item', is_wp_error($made) ? $made->get_error_message() : '');

$page   = new PurchasePage();
$button = new ReflectionMethod(PurchasePage::class, 'bookInGoodsIn');
$view   = new ReflectionMethod(PurchasePage::class, 'purchaseView');

if ($open !== null) {
    $html = (string) $button->invoke($page, $open);
    $pruefe(str_contains($html, '<a ') && str_contains($html, 'order=' . $orderOf[$open]) && str_contains($html, '#taxmod-stock-purchase-' . $open),
        "unbooked #{$open}: a link to its order's goods receipt, at its row");
    $pruefe(! str_contains($html, 'disabled'), "unbooked #{$open}: not grey");
    $pruefe(str_contains((string) ($view->invoke($page, $open)['bar'] ?? ''), 'taxmod-stock-purchase-' . $open), "the order item's page carries the button in its bar");
}

if ($booked !== null) {
    $html = (string) $button->invoke($page, $booked);
    $pruefe(str_contains($html, 'disabled') && ! str_contains($html, '<a ') && str_contains($html, 'title="'), "booked #{$booked}: grey, with its reason as tooltip");
}

$pruefe((string) $button->invoke($page, 999999999) !== '' && str_contains((string) $button->invoke($page, 999999999), 'disabled'), 'an item of no order: grey, never a dead link');

echo $bad === 0 ? "\nall green\n" : "\n{$bad} FAIL\n";
exit($bad === 0 ? 0 : 1);
