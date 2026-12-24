<?php declare(strict_types=1);

/**
 * 2.0 item 50a (Stefan 2026-12-23): an order shows its later payments, each with day, amount and PayPal code, from the
 * Modeller's filter «taxmod_order_later_payments»; without a number or without rows nothing shows. The amount itself stays
 * in «Zoll / Gebühren» — this is display only.
 *
 *     php scripts/dev/later-payments-check.php [path/to/wordpress]
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);
define('WP_ADMIN', true);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\Admin\PurchasePage;

$fehler = 0;
$pruefe = static function (bool $gut, string $was, string $detail = '') use (&$fehler): void {
    printf("  %s %s%s\n", $gut ? 'ok  ' : 'FAIL', $was, $gut || $detail === '' ? '' : ' — ' . $detail);
    $fehler += $gut ? 0 : 1;
};

$asked = [];
add_filter('taxmod_order_later_payments', static function (mixed $rows, string $number) use (&$asked): array {
    $asked[] = $number;

    return $number === 'W123' ? [['day' => '2026-12-20', 'total' => '12.40', 'currency' => 'EUR', 'code' => '1AB23456CD7890123'],
        ['day' => '2026-12-22', 'total' => '3', 'currency' => 'USD', 'code' => '']] : [];
}, 20, 2);

$later = (new ReflectionMethod(PurchasePage::class, 'laterPayments'))->getClosure(new PurchasePage());
$shown = $later('W123');
$lines = explode('<br>', $shown);
$pruefe(count($lines) === 2, 'one line per later payment', $shown);
$pruefe(str_contains($lines[0], '1AB23456CD7890123') && str_contains($lines[0], '12') && str_contains($lines[0], wp_strip_all_tags(\Taxmod\WordPress\Admin\ListPage::date('2026-12-20'))), 'day, amount and PayPal code', $lines[0]);
$pruefe(! str_contains($lines[1] ?? '', 'PayPal'), 'no code, no «PayPal»', $lines[1] ?? '');
$pruefe($later('W999') === '', 'an order without later payments shows nothing');
$asked = [];
$pruefe($later('') === '' && $asked === [], 'no number, no question to the inbox');

$source = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/PurchasePage.php');
$pruefe(substr_count($source, '$this->laterPayments($number)') === 1 && str_contains($source, "['label' => __('Later payments', 'taxmod-stock'), 'control' => \$later]"), 'the order view shows them closed and open');

echo $fehler === 0 ? "later-payments-check: all green\n" : "later-payments-check: $fehler red\n";
exit($fehler === 0 ? 0 : 1);
