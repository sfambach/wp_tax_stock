<?php declare(strict_types=1);

/**
 * B10 (2.0; concurrent bookings come with 3.0, Stefan 23.12.): a booking that waits in vain for the stock's lock says which
 * booking is running — kind, user, time — and that the page shows the place stock as it stands. A second connection holds the
 * lock as another booking would; this check waits the lock's 10 s once. Writes nothing.
 *
 *     php scripts/dev/busy-note-check.php [path/to/wordpress]
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

if (defined('DB_ENGINE') && DB_ENGINE === 'sqlite') {
    echo "skipped: SQLite knows no named locks\n";
    exit(0);
}

$inside = '';
$answer = \TaxmodStock\WordPress\Plugin::booking(static function () use (&$inside): string {
    $inside = (string) (get_transient('taxmod_stock_running_booking')['user'] ?? '');

    return 'done';
});
$check($answer === 'done' && $inside !== '' && get_transient('taxmod_stock_running_booking') === false, 'a booking names itself while it runs and clears the name after', $inside);

[$host, $port] = array_pad(explode(':', DB_HOST, 2), 2, null);
$other = new mysqli($host, DB_USER, DB_PASSWORD, DB_NAME, $port !== null && is_numeric($port) ? (int) $port : 3306);
$name  = \Taxmod\WordPress\Persistence\WriteLock::name('stock');
$other->query("SELECT GET_LOCK('" . $other->real_escape_string($name) . "', 1)");
set_transient('taxmod_stock_running_booking', ['kind' => 'umbuchen', 'user' => 'Picker 2', 'since' => '18:20:05'], 60);

$ran    = false;
$answer = \TaxmodStock\WordPress\Plugin::booking(static function () use (&$ran): string {
    $ran = true;

    return 'done';
});
$said = $answer instanceof WP_Error ? $answer->get_error_message() : '';
$check(! $ran && str_contains($said, 'umbuchen') && str_contains($said, 'Picker 2') && str_contains($said, '18:20:05'), 'the waiting booking books nothing and names the running one', $said);

$other->query("SELECT RELEASE_LOCK('" . $other->real_escape_string($name) . "')");
delete_transient('taxmod_stock_running_booking');

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
