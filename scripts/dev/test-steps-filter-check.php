<?php declare(strict_types=1);
/**
 * Stefan 26.12.2026 (module «Entwicklung»): the test plan sits at the revision and at the hardware category. testStepsOf asks
 * `taxmod_stock_test_steps` once for all lots, so that module adds the category's steps — also to a lot without revision.
 * Without a filter nothing changes; a step without instruction is dropped, missing keys get their defaults.
 *
 *     php scripts/dev/test-steps-filter-check.php [path/to/wordpress]
 *
 * Inside the modeller's no-write bracket: the booking it makes is rolled back.
 */

$root = rtrim($argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress'), '/');

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require $modeller . '/scripts/dev/lib/no-write.php';

use TaxmodStock\Core\ProtocolStep;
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
$place = (int) ($door->write([['op' => 'create_record', 'node' => $s->node('location'), 'values' => [(string) $s->field('label') => '__ts place']]])['applied'][0]['id'] ?? 0);
$thing = (int) ($door->write([['op' => 'create_record', 'node' => $door->targetOf($s->field('lot_thing'))]])['applied'][0]['id'] ?? 0);
$stock->bookCorrection([['thing' => $thing, 'place' => $place, 'quantity' => '1']], '__ts one device', '2026-12-26');
$stock = new StockService();
$lot   = (int) ($stock->ledger()->lotsOf($thing)[0] ?? 0);
$check($lot > 0, 'a lot of a material without revision');

$check(($stock->testStepsOf([$lot])[$lot] ?? []) === [], 'without the filter the lot has no steps');

$asked = [];
$add   = static function (mixed $steps, mixed $args) use (&$asked, $lot): array {
    $asked   = (array) ($args['things'] ?? []);
    $steps   = is_array($steps) ? $steps : [];
    $steps[$lot] = [...($steps[$lot] ?? []), ['instruction' => 'FM-Klang (YM3812) hörbar'], ['instruction' => '  '], ['instruction' => '5 V', 'kind' => ProtocolStep::CHECK, 'target' => '5', 'tolerance' => '0.25'], ['instruction' => 'free kind', 'kind' => 'anything']];

    return $steps;
};
add_filter(StockService::TEST_STEPS_FILTER, $add, 10, 2);
$steps = (new StockService())->testStepsOf([$lot])[$lot] ?? [];
remove_filter(StockService::TEST_STEPS_FILTER, $add, 10);

$check(($asked[$lot] ?? 0) === $thing, 'the filter is told each lot\'s material');
$check(count($steps) === 3, 'the step without instruction is dropped', wp_json_encode($steps));
$check(($steps[0]['firmware'] ?? null) === '' && array_key_exists('target', $steps[0] ?? []) && $steps[0]['target'] === null && ($steps[0]['unit'] ?? null) === 0, 'missing keys get their defaults');
$check(($steps[0]['kind'] ?? null) === ProtocolStep::CHECK && ($steps[2]['kind'] ?? null) === ProtocolStep::CHECK, 'a missing or unknown kind becomes check');
$check(($steps[1]['target'] ?? null) === 5.0 && ($steps[1]['tolerance'] ?? null) === 0.25, 'target and tolerance come as numbers');

echo $bad === 0 ? "test-steps-filter-check: OK\n" : "test-steps-filter-check: FAIL ($bad)\n";
exit($bad === 0 ? 0 : 1);
