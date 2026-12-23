<?php declare(strict_types=1);

/**
 * 2.0 item N4 (provisional): an order item takes a complaint at the supplier («Reklamation»), its page offers «Reklamieren»,
 * the button names an open complaint, and an empty text closes it. Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/complaint-check.php [path/to/wordpress]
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

if (! $s->hasField('purchase_complaint')) {
    $check($stock->complaintOf(1) === '', 'without the field in the model no order item carries a complaint');
    echo $bad === 0 ? "all green (model without complaint field)\n" : "$bad FAIL\n";
    exit($bad === 0 ? 0 : 1);
}

$door     = new \Taxmod\WordPress\ModelDoor();
$purchase = (int) ($door->write([['op' => 'create_record', 'node' => $s->node('purchase'), 'values' => [(string) $s->field('label') => '__rek item']]])['applied'][0]['id'] ?? 0);
$check($purchase > 0 && $stock->complaintOf($purchase) === '', 'a new order item has no complaint');

$page   = new \TaxmodStock\WordPress\Admin\PurchasePage();
$dialog = static fn (): string => (string) (new ReflectionMethod(\TaxmodStock\WordPress\Admin\PurchasePage::class, 'complaintDialog'))->invoke(new \TaxmodStock\WordPress\Admin\PurchasePage(), $purchase);
$check(str_contains($dialog(), 'value="complain"') && str_contains($dialog(), 'name="complaint"'), 'its page offers «Reklamieren»');

$stock->setComplaint($purchase, '  3 of 10 broken, seller sends new ones  ');
$check((new StockService())->complaintOf($purchase) === '3 of 10 broken, seller sends new ones', 'the complaint is kept at the order item, trimmed');
$check(str_contains($dialog(), esc_html__('Complaint open', 'taxmod-stock')), 'the button names the open complaint');

$stock->setComplaint($purchase, '');
$check((new StockService())->complaintOf($purchase) === '', 'an empty text closes it');

try {
    $stock->setComplaint(999999999, 'x');
    $check(false, 'an unknown order item is refused');
} catch (\TaxmodStock\Core\StockError $e) {
    $check(true, 'an unknown order item is refused (' . $e->reason . ')');
}

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
