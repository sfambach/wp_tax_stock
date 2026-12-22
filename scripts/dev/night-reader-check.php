<?php declare(strict_types=1);
/**
 * D-1805 (INF-159): the night's consistency check runs in cron without a user and gets its answer, not «model_refused» — it
 * reads as the scheduled reader of its own hook. A user's «Jetzt prüfen» is not touched.
 *
 *     php scripts/dev/night-reader-check.php path/to/wordpress
 *
 * ```mermaid
 * flowchart LR
 *   C["cron, no user: taxmod_stock_consistency_night"] --> R["ModelDoor::asScheduledReader"] --> W["ConsistencyWatch::run"] --> O["counts, no error"]
 * ```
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

use TaxmodStock\WordPress\ConsistencyWatch;

$bad = 0;

function check(string $what, bool $passed, string $detail = ''): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
}

if (! class_exists(\Taxmod\WordPress\ScheduledReader::class)) {
    echo "  --   this modeller has no scheduled reader: nothing checked\n";
    exit(3);
}

$readers = \Taxmod\WordPress\ScheduledReader::registered();
check('both hooks of the check are registered as scheduled readers', isset($readers[ConsistencyWatch::HOOK], $readers[ConsistencyWatch::HOOK_ONCE]), json_encode($readers));

wp_set_current_user(0);
// First, while nothing of the model is held in this request: outside cron the door refuses as before.
delete_option(ConsistencyWatch::OPTION);
ConsistencyWatch::run();
$last = ConsistencyWatch::last();
check('outside cron without a user the model still refuses', isset($last['error']), json_encode(array_keys($last)));

add_filter('wp_doing_cron', '__return_true');

foreach ([ConsistencyWatch::HOOK, ConsistencyWatch::HOOK_ONCE] as $hook) {
    delete_option(ConsistencyWatch::OPTION);
    do_action($hook);
    $last = ConsistencyWatch::last();
    check("cron without a user ($hook): the check answers", isset($last['counts']) && ! isset($last['error']), (string) ($last['error'] ?? 'no answer kept'));
}


echo "\n" . ($bad === 0 ? 'ok' : 'FAIL') . " night reader: $bad failed\n";
exit($bad === 0 ? 0 : 1);
