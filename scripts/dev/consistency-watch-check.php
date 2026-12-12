<?php declare(strict_types=1);

/**
 * W1-06 (Idealbild P0 «Datenqualität»): the check of the bookings runs every night and after an update, its last answer is
 * kept, the cockpit shows it as the tile «Konsistenz» and the findings list puts it right only by a person's Korrektur or Storno.
 *
 *     php scripts/dev/consistency-watch-check.php
 *
 * Runs ConsistencyWatch against stubbed WordPress functions and reads the wiring from the source; needs no WordPress.
 */

define('ABSPATH', __DIR__ . '/');
define('DAY_IN_SECONDS', 86400);
define('TAXMOD_STOCK_VERSION', '9.9.9');

$GLOBALS['hooks']     = [];
$GLOBALS['scheduled'] = [];
$GLOBALS['options']   = ['taxmod_schema_version' => '60'];
$GLOBALS['admin']     = true;

function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool { $GLOBALS['hooks'][$hook][] = $callback; return true; }
function is_admin(): bool { return $GLOBALS['admin']; }
function wp_doing_cron(): bool { return false; }
function wp_next_scheduled(string $hook): int|false { return $GLOBALS['scheduled'][$hook][0] ?? false; }
function wp_schedule_event(int $at, string $recurrence, string $hook): bool { $GLOBALS['scheduled'][$hook] = [$at, $recurrence]; return true; }
function wp_schedule_single_event(int $at, string $hook): bool { $GLOBALS['scheduled'][$hook] = [$at, 'once']; return true; }
function get_option(string $name, mixed $default = false): mixed { return $GLOBALS['options'][$name] ?? $default; }
function update_option(string $name, mixed $value, bool $autoload = true): bool { $GLOBALS['options'][$name] = $value; return true; }
function get_transient(string $name): mixed { return $GLOBALS['options']['_t_' . $name] ?? false; }
function set_transient(string $name, mixed $value, int $expires = 0): bool { $GLOBALS['options']['_t_' . $name] = $value; return true; }
function delete_transient(string $name): bool { unset($GLOBALS['options']['_t_' . $name]); return true; }
function wp_timezone(): DateTimeZone { return new DateTimeZone('Europe/Berlin'); }
function get_current_user_id(): int { return $GLOBALS['user'] ?? 0; }
function wp_set_current_user(int $id): void { $GLOBALS['user'] = $id; }

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

if (! class_exists(\Taxmod\WordPress\Plugin::class)) {
    eval('namespace Taxmod\WordPress; final class Plugin { public const VERSION = "0.2.999"; }');
}

use TaxmodStock\Core\Consistency;
use TaxmodStock\WordPress\ConsistencyWatch;

$red   = 0;
$check = static function (string $what, bool $green) use (&$red): void {
    echo ($green ? '  OK   ' : '  FAIL ') . $what . "\n";
    $red += $green ? 0 : 1;
};
$init = static function (): void {
    foreach ($GLOBALS['hooks']['init'] ?? [] as $callback) {
        $callback();
    }
};

ConsistencyWatch::boot();
$init();
$night = $GLOBALS['scheduled'][ConsistencyWatch::HOOK] ?? [0, ''];
$check('the check is scheduled daily', $night[1] === 'daily');
$check('the night run starts at 04:00 site time, after the backup', (new DateTimeImmutable('@' . $night[0]))->setTimezone(wp_timezone())->format('H:i') === '04:00');
$check('before any run, one run is asked for soon', isset($GLOBALS['scheduled'][ConsistencyWatch::HOOK_ONCE]));
$check('a visitor request schedules nothing', (static function () use ($init): bool {
    $GLOBALS['scheduled'] = [];
    $GLOBALS['admin']     = false;
    $init();
    $GLOBALS['admin'] = true;

    return $GLOBALS['scheduled'] === [];
})());

$versions = ['stock' => '9.9.9', 'modeller' => \Taxmod\WordPress\Plugin::VERSION, 'schema' => '60'];
$GLOBALS['options'][ConsistencyWatch::OPTION] = ['at' => time(), 'versions' => $versions, 'counts' => array_merge(array_fill_keys(Consistency::KINDS, 0), ['negative' => 2])];
$GLOBALS['scheduled'] = [];
$init();
$check('a kept answer of the same versions asks for no run', ! isset($GLOBALS['scheduled'][ConsistencyWatch::HOOK_ONCE]));
$check('the total counts every kind', ConsistencyWatch::total() === 2);

$GLOBALS['options']['taxmod_schema_version'] = '61';
$init();
$check('a new schema asks for one run soon', isset($GLOBALS['scheduled'][ConsistencyWatch::HOOK_ONCE]));

$check('an update caught up while another view checks runs nothing twice', (static function (): bool {
    set_transient('taxmod_stock_consistency_running', 1);
    $before = $GLOBALS['options'][ConsistencyWatch::OPTION];
    ConsistencyWatch::catchUp();
    delete_transient('taxmod_stock_consistency_running');

    return $GLOBALS['options'][ConsistencyWatch::OPTION] === $before;
})());
$GLOBALS['options']['taxmod_schema_version'] = '60';
$check('a kept answer of the same versions is not checked again on view', (static function (): bool {
    ConsistencyWatch::catchUp();

    return get_transient('taxmod_stock_consistency_running') === false;
})());

// Nacht-Review 12.12., A4: the night run has no user, and the model door refuses a read without one.
$check('a run without a user and without a kept one keeps nothing (the first view catches up)', (static function (): bool {
    $before = $GLOBALS['options'][ConsistencyWatch::OPTION];

    return ConsistencyWatch::run() === $before && $GLOBALS['options'][ConsistencyWatch::OPTION] === $before;
})());
$watch = (string) file_get_contents($root . '/src/WordPress/ConsistencyWatch.php');
$check('a run without a user acts as the one who last checked, and steps back', str_contains($watch, "(int) (self::last()['user'] ?? 0)") && str_contains($watch, 'wp_set_current_user($user);') && str_contains($watch, 'wp_set_current_user(0);'));

$GLOBALS['options'][ConsistencyWatch::OPTION] += ['error' => 'x'];
$check('a failed run has no total', ConsistencyWatch::total() === null);

$plugin  = (string) file_get_contents($root . '/src/WordPress/Plugin.php');
$cockpit = (string) file_get_contents($root . '/src/WordPress/Admin/CockpitPage.php');
$page    = (string) file_get_contents($root . '/src/WordPress/Admin/ConsistencyPage.php');
$ability = (string) file_get_contents($root . '/src/WordPress/ConsistencyAbility.php');
$handle  = substr($page, (int) strpos($page, 'public function handle()'));

$check('the plugin boots the watch', str_contains($plugin, 'ConsistencyWatch::boot();'));
$check('the findings list has its admin-post handler', str_contains($plugin, "'admin_post_' . \\TaxmodStock\\WordPress\\Admin\\ConsistencyPage::ACTION"));
$check('the cockpit draws the tile «Konsistenz» from the kept answer', str_contains($cockpit, '$this->consistencyTile()') && ! str_contains($cockpit, '->consistency('));
$check('the findings list never checks in its page view', ! str_contains(substr($page, 0, (int) strpos($page, 'public function handle()')), 'ConsistencyWatch::run('));
$check('the handler asks capability, then nonce, then the booking right', strpos($handle, 'Rights::VIEW') < strpos($handle, 'Acts::nonce') && strpos($handle, 'Acts::nonce') < strpos($handle, 'StockRights::BOOK'));
$check('an update without cron is caught up by the first view (e2e 0.64.305)', str_contains($cockpit, 'ConsistencyWatch::catchUp();') && str_contains($page, 'ConsistencyWatch::catchUp();'));
$check('a refused booking is said, not passed for success (e2e 0.64.305)', substr_count($handle, '$this->refusedBy(') === 2 && str_contains($page, "Notice::remember('error', Messages::of(\$e))"));
$check('an Umbuchung that does not add up offers no Storno', str_contains(substr($page, (int) strpos($page, 'private function unbalancedRow'), 1200), "\$thing, '', ''];"));
$check('corrections and Stornos run serially', substr_count($handle, 'Plugin::serially(') === 2);
$check('every kind has a name in the list', preg_match_all("/^\\s+'(" . implode('|', Consistency::KINDS) . ")'\\s+=> __\\(/m", $page) === count(Consistency::KINDS));
$check('the list block draws tick and «Aktionen» itself, the page names no column of its own for them (live 04.12.)', ! str_contains($page, "[__('Aktion', 'taxmod-stock')") && ! str_contains($page, "[['', '2em']") && str_contains($page, 'class="check-column">\' . $pick'));
$service = (string) file_get_contents($root . '/src/WordPress/StockService.php');
$check('a purchase in packs received in pieces is no double (live 04.12.: 151 findings)', str_contains($service, "\$found['overbooked'] = \$this->withoutPacksInPieces(\$found['overbooked']);"));
$check('the ability names every kind', array_filter(Consistency::KINDS, static fn (string $k): bool => ! str_contains($ability, $k)) === []);

echo $red === 0 ? "consistency-watch-check: green\n" : "consistency-watch-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
