<?php declare(strict_types=1);

/**
 * Plan 2.0 B3 «Zweistufig umbuchen» (provisional): a lot taken onto a resource (place function «Ressource») lies on «Unterwegs»
 * with its day; «Ablegen» puts it at the target place in one Umbuchung; a put down from a place that is no resource is refused;
 * a week on the resource is a consistency finding; the page lists the rows with their «Ablegen» form. Writes nothing that stays
 * (lib/no-write.php).
 *
 *     php scripts/dev/underway-check.php [path/to/wordpress]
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

use TaxmodStock\Core\PlaceFunctions;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

$stock  = new StockService();
$s      = $stock->structure();
$door   = new \Taxmod\WordPress\ModelDoor();
$node   = $door->targetOf($s->field('lot_thing'));
$thing  = (int) ($door->write([['op' => 'create_record', 'node' => $node, 'values' => [(string) $s->field('label') => '__underway Part']]])['applied'][0]['id'] ?? 0);
$where  = $door->targetOf($s->field('line_location'));
$place  = static fn (string $label): int => (int) ($door->write([['op' => 'create_record', 'node' => $where, 'values' => [(string) $s->field('label') => $label]]])['applied'][0]['id'] ?? 0);
[$shelf, $cart, $target] = [$place('__underway Shelf'), $place('__underway Cart'), $place('__underway Target')];
$check($thing > 0 && $shelf > 0 && $cart > 0 && $target > 0, 'a part and three places to work with');

// The model act «Ressource» may not be there yet: the cart is made a resource for this run.
$functions = static function (StockService $stock) use ($cart): StockService {
    (new ReflectionProperty(StockService::class, 'placeFunctions'))->setValue($stock, PlaceFunctions::from([$cart => [1]], [1 => PlaceFunctions::RESOURCE], static fn (int $id): array => [$id]));

    return $stock;
};

$stock = $functions(new StockService());
$check($stock->underway() === [], 'nothing is underway at first');
$stock->bookCorrection([['thing' => $thing, 'place' => $shelf, 'quantity' => '4', 'value' => '1']], '__underway in', '2026-12-23');
$stock = $functions(new StockService());
$lot   = (int) ($stock->ledger()->lotsOf($thing)[0] ?? 0);
$stock->moveLots([$lot], $shelf, $cart, '3', '2026-12-10', '__underway take');
$stock = $functions(new StockService());
$rows  = $stock->underway();
$check(count($rows) === 1 && $rows[0]['place'] === $cart && abs($rows[0]['quantity'] - 3.0) < 0.001 && $rows[0]['since'] === '2026-12-10', 'taken: 3 lie on the resource since 10.12.', wp_json_encode($rows));

$found = $stock->consistency('');
$check(count(array_filter($found['underway'] ?? [], static fn (array $row): bool => $row['lot'] === $lot)) === 1, 'on the resource longer than a week is a finding');

$html = (new \TaxmodStock\WordPress\Admin\UnderwayPage($stock))->render();
$check(str_contains($html, 'value="ablegen"') && str_contains($html, 'name="from" value="' . $cart . '"') && str_contains($html, '__underway Part'), 'the page lists the row with its «Ablegen» form');

try {
    $stock->putDown($lot, $shelf, $target, '1', '2026-12-23', '__underway wrong');
    $check(false, 'a put down from a place that is no resource is refused');
} catch (\TaxmodStock\Core\StockError $e) {
    $check(true, 'a put down from a place that is no resource is refused (' . $e->reason . ')');
}

$stock->putDown($lot, $cart, $target, '3', '2026-12-23', '__underway put down');
$stock = $functions(new StockService());
$at    = $stock->ledger()->placesOf($lot);
$check($stock->underway() === [] && abs((float) ($at[$target] ?? 0.0) - 3.0) < 0.001 && abs((float) ($at[$shelf] ?? 0.0) - 1.0) < 0.001, 'put down: 3 at the target, 1 still on the shelf, nothing underway', wp_json_encode($at));

echo $bad === 0 ? "underway-check: green\n" : "underway-check: $bad FAIL\n";
exit($bad === 0 ? 0 : 1);
