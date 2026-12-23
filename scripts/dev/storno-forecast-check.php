<?php declare(strict_types=1);

/**
 * Plan 1.2 «Prognose vor Storno» (provisional): taking back a booking that adds stock names the reservations it would leave
 * short; one that gives stock back hits nothing; the dry run of the Storno building block carries the forecast. Writes nothing
 * that stays (lib/no-write.php).
 *
 *     php scripts/dev/storno-forecast-check.php [path/to/wordpress]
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
$door  = new \Taxmod\WordPress\ModelDoor();
$place = (int) ($stock->table('location')->ids()[0] ?? 0);
$thing = (int) ($door->write([['op' => 'create_record', 'node' => $door->targetOf($s->field('lot_thing')), 'values' => [(string) $s->field('label') => '__sf Buzzer']]])['applied'][0]['id'] ?? 0);
$stock->bookCorrection([['thing' => $thing, 'place' => $place, 'quantity' => '10']], '__sf in', '2026-12-23');
$stock = new StockService();
$deals = array_map('intval', $stock->table('transaction')->ids());
$in    = $deals === [] ? 0 : max($deals);
$lot   = (int) ($stock->ledger()->lotsOf($thing)[0] ?? 0);
$check($in > 0 && $lot > 0 && abs($stock->ledger()->stockOf($thing) - 10.0) < 0.001, 'a material of its own with 10 in stock');

$quiet = $stock->cancelForecast($in);
$check(($quiet['changes'][$thing] ?? 0.0) === -10.0 && $quiet['short'] === [], 'without reservations taking it back hits nothing', wp_json_encode($quiet));

$stock->reserve($thing, '2026-12-31', $thing, '8', null, '2026-12-23', '__sf for the forecast');
$stock = new StockService();
$hit   = $stock->cancelForecast($in);
$check(abs(($hit['short'][$thing] ?? 0.0) - 8.0) < 0.001 && count($hit['hits']) === 1 && abs($hit['hits'][0]['quantity'] - 8.0) < 0.001, 'with 8 reserved, taking back the 10 leaves the reservation short by 8', wp_json_encode($hit));

$probe = $stock->cancelDeal($in, null, '2026-12-23 12:00:00', 'check', false);
$check(isset($probe['forecast']['hits']) && count($probe['forecast']['hits']) === 1, 'the dry run of the Storno carries the forecast');

$page = new \TaxmodStock\WordPress\Admin\StockPage($stock);
$note = (new ReflectionMethod($page, 'forecastNote'))->invoke($page, $in);
$check(str_contains($note, '__sf for the forecast') && str_contains($note, 'notice-warning'), 'the Storno dialog names the reservation it would hit', substr(wp_strip_all_tags($note), 0, 200));

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
