<?php declare(strict_types=1);

/**
 * Stefan 21.12.2026: fambach.net/log opens the logistics, its menu link only for whoever is logged in and may see the
 * logistics. Against a real WordPress: the rewrite rule, the menu filter, the navigation-block filter and the 404 of route().
 *
 *     php scripts/dev/log-address-check.php [path/to/wordpress]
 *
 * Uses the modeller's no-write bracket: nothing survives the run. Needs the Taxonomy Modeller and this module active
 * (WP_ROOT, TAXMOD_ROOT). The person without the right lives only in memory.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);
// wp-admin, so the modules hang their pages under the taxmod menu when admin_menu fires below.
define('WP_ADMIN', true);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use TaxmodStock\WordPress\Front\LogisticsAddress;

$red   = 0;
$claim = static function (bool $holds, string $what) use (&$red): void {
    printf("  %s %s\n", $holds ? 'ok  ' : 'FAIL', $what);
    $red += $holds ? 0 : 1;
};

// /log resolves to taxmod_log=1: the rules added on init, asked first because they stand on «top» — read from the added
// rules, as a test site may run without pretty permalinks, where WordPress keeps no rewrite rules at all.
global $wp_rewrite, $wp_query;
$resolved = null;
foreach ((array) $wp_rewrite->extra_rules_top as $match => $query) {
    if (preg_match('#^' . $match . '#', 'log')) {
        $resolved = $query;
        break;
    }
}
$claim($resolved === 'index.php?taxmod_log=1', '/log resolves to taxmod_log=1 (got ' . var_export($resolved, true) . ')');
$claim(in_array('taxmod_log', (array) apply_filters('query_vars', []), true), 'taxmod_log is a public query var');
$claim(has_action('wp_loaded', [LogisticsAddress::class, 'flushOnce']) !== false, 'the flush waits for wp_loaded');

$item  = static fn (int $id, string $url, int $parent = 0): object => (object) ['ID' => $id, 'url' => $url, 'menu_item_parent' => $parent];
// Not named $menu: that is the global admin menu admin_menu fills below.
$links = [$item(1, home_url('/')), $item(2, home_url('/log/')), $item(3, home_url('/shop/'), 2), $item(4, 'https://www.ebay.de/')];
$ids   = static fn (array $items): array => array_map(static fn (object $i): int => (int) $i->ID, $items);
$block = ['blockName' => 'core/navigation-link', 'attrs' => ['url' => home_url('/log')]];
$html  = '<li><a href="/log">Logistik</a></li>';

// With the right: the administrator of the test site.
wp_set_current_user(1);
$claim(current_user_can('taxmod_view'), 'the administrator holds taxmod_view');
$claim($ids(apply_filters('wp_nav_menu_objects', $links, (object) [])) === [1, 2, 3, 4], 'with the right the menu keeps the link to /log');
$claim(apply_filters('render_block_core/navigation-link', $html, $block) === $html, 'with the right the navigation link stays');

// Logged in without the right: a person that exists only in memory and holds no capability.
$nobody     = new WP_User(0);
$nobody->ID = PHP_INT_MAX;
wp_set_current_user(0);
$GLOBALS['current_user'] = $nobody;
$claim(is_user_logged_in() && ! current_user_can('taxmod_view'), 'the person is logged in without taxmod_view');
$claim($ids(apply_filters('wp_nav_menu_objects', $links, (object) [])) === [1, 4], 'without the right the link to /log and the item beneath it leave the menu');
$claim(apply_filters('render_block_core/navigation-link', $html, $block) === '', 'without the right the navigation link is empty');
$claim(apply_filters('render_block_core/navigation-link', '<a href="/shop">Shop</a>', ['attrs' => ['url' => home_url('/shop/')]]) !== '', 'other navigation links stay');

$wp_query = new WP_Query();
set_query_var('taxmod_log', '1');
LogisticsAddress::route();
$claim($wp_query->is_404(), 'route() answers 404 to a person without the right');

$sub = ['blockName' => 'core/navigation-submenu', 'attrs' => ['url' => home_url('/log/')]];
$claim(apply_filters('render_block_core/navigation-submenu', '<li>Logistik<ul></ul></li>', $sub) === '', 'without the right a navigation submenu on /log is empty');

// Where the redirects lead, caught before they exit (Earth-e2e 21.12.: the start page fell back to the profile).
final class RedirectCaught extends RuntimeException
{
}
add_filter('wp_redirect', static function (string $to): string {
    throw new RedirectCaught($to);
}, PHP_INT_MAX);
$redirect = static function (callable $run): string {
    try {
        $run();
    } catch (RedirectCaught $caught) {
        return $caught->getMessage();
    }

    return '';
};

wp_set_current_user(1);
$wp_query = new WP_Query();
set_query_var('taxmod_log', '1');
$to = $redirect([LogisticsAddress::class, 'route']);
$claim($to === LogisticsAddress::dashboard(), '/log with the right goes on to wp-admin (got ' . $to . ')');

// In wp-admin as WordPress runs it: admin_menu fires (the real menus of the active modules), then load-index.php hands the
// dashboard on to the start page of the role — a taxmod page, never the profile.
global $menu, $submenu;
$menu = $submenu = [];
remove_action('admin_menu', [\Taxmod\WordPress\Admin\TaxmodUser::class, 'guard'], PHP_INT_MAX);
do_action('admin_menu', '');
$claim(\Taxmod\WordPress\Admin\FullScreen::pages() !== [], 'after admin_menu the taxmod pages are known');
$claim(has_action('load-index.php', [LogisticsAddress::class, 'onward']) !== false, 'the start page is chosen on load-index.php');
$_GET['taxmod_log'] = '1';
$to = $redirect(static fn () => do_action('load-index.php'));
$claim(str_contains($to, 'admin.php?page=taxmod') && ! str_contains($to, 'profile.php'), 'load-index.php hands on to a taxmod start page, not the profile (got ' . $to . ')');
unset($_GET['taxmod_log']);
$claim($redirect(static fn () => do_action('load-index.php')) === '', 'the dashboard without taxmod_log stays');

// Not logged in: the menu loses the link too (route() would ask for the login and exit, so it is not called here).
$GLOBALS['current_user'] = new WP_User(0);
$claim(! is_user_logged_in() && $ids(apply_filters('wp_nav_menu_objects', $links, (object) [])) === [1, 4], 'not logged in the link to /log leaves the menu');

echo $red === 0 ? "log-address-check: green\n" : "log-address-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
