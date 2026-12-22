<?php declare(strict_types=1);

/**
 * Load time 22.12.: the material list keeps the list «← Zur Liste» returns to; the same list again writes nothing, another list
 * (or one kept more than half a day ago) is written as before.
 *
 *     php scripts/dev/last-list-check.php [path/to/wordpress]
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

use TaxmodStock\WordPress\Admin\StockPage;

$bad = 0;
$say = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

wp_set_current_user(1);
$keep  = new ReflectionMethod(StockPage::class, 'keepLastList');
$key   = (new ReflectionClassConstant(StockPage::class, 'LAST_LIST'))->getValue() . '1';
$writes = 0;
$count = static function (string $sql) use (&$writes): string {
    if (preg_match('/^\s*(UPDATE|INSERT|DELETE|REPLACE)\b/i', $sql) === 1) {
        $writes++;
    }

    return $sql;
};
add_filter('query', $count);

delete_transient($key);
$a = admin_url('admin.php?page=taxmod-lager-modul&tab=material&check=a');
$b = admin_url('admin.php?page=taxmod-lager-modul&tab=material&check=b');

$writes = 0;
$keep->invoke(null, $a);
$say($writes > 0 && get_transient($key) === $a, 'a first list is kept');

wp_cache_flush();
$writes = 0;
$keep->invoke(null, $a);
$say($writes === 0, 'the same list again writes nothing');

wp_cache_flush();
$writes = 0;
$keep->invoke(null, $b);
$say($writes > 0 && get_transient($key) === $b, 'another list is written');

update_option('_transient_timeout_' . $key, time() + 3600, false);
wp_cache_flush();
$writes = 0;
$keep->invoke(null, $b);
$say($writes > 0 && (int) get_option('_transient_timeout_' . $key) > time() + DAY_IN_SECONDS / 2, 'a list kept long ago gets its day again');

remove_filter('query', $count);
delete_transient($key);
echo $bad === 0 ? "last-list-check: all green\n" : "last-list-check: {$bad} FAILED\n";
exit($bad === 0 ? 0 : 1);
