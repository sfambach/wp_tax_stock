<?php declare(strict_types=1);

/**
 * Plan 2.0 item 80: a logistics page enqueues the scan listener with the scan page's address; the filter turns it off.
 * Usage: php scripts/dev/scan-listener-check.php /path/to/wordpress
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';
wp_set_current_user(1);
require_once ABSPATH . 'wp-admin/includes/admin.php';
set_current_screen('dashboard');
remove_action('admin_enqueue_scripts', 'wp_auth_check_load');
do_action('admin_menu');
$_GET['page'] = 'taxmod-lager';

do_action('admin_enqueue_scripts', 'toplevel_page_taxmod-lager');
$on   = wp_script_is('taxmod-stock-scan-listener', 'enqueued');
$data = (string) wp_scripts()->get_data('taxmod-stock-scan-listener', 'data');

wp_dequeue_script('taxmod-stock-scan-listener');
add_filter('taxmod_stock_scan_listener', '__return_false');
do_action('admin_enqueue_scripts', 'toplevel_page_taxmod-lager');
$off = ! wp_script_is('taxmod-stock-scan-listener', 'enqueued');

$ok = $on && str_contains($data, 'scannen=1') && str_contains($data, 'code=') && $off;
echo 'scan-listener-check: ' . ($ok ? 'green' : 'red (on ' . var_export($on, true) . ', off ' . var_export($off, true) . ', data ' . $data . ')') . "\n";
exit($ok ? 0 : 1);
