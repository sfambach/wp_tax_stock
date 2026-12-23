<?php declare(strict_types=1);

/**
 * Plan 1.3 «Ähnliche Teile, wenn teuer oder nicht lieferbar» (provisional): when no shop has a part, the quotes view names
 * the materials of the same group that lie free in stock; with a deliverable, cheap quote it says nothing. Writes nothing
 * that stays (lib/no-write.php).
 *
 *     php scripts/dev/similar-parts-check.php [path/to/wordpress]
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
$node  = $door->targetOf($s->field('lot_thing'));
$make  = static fn (string $label): int => (int) ($door->write([['op' => 'create_record', 'node' => $node, 'values' => [(string) $s->field('label') => $label]]])['applied'][0]['id'] ?? 0);
$want  = $make('__sim BC547');
$other = $make('__sim BC548');
$place = (int) ($stock->table('location')->ids()[0] ?? 0);
$stock->bookCorrection([['thing' => $other, 'place' => $place, 'quantity' => '25']], '__sim stock', '2026-12-23');
$stock = new StockService();

$alt = $stock->alternativesInStock($want, 50);
$check(abs(($alt[$other] ?? 0.0) - 25.0) < 0.001 && ! isset($alt[$want]), 'the other material of the group with its 25 free pieces is an alternative', wp_json_encode(array_slice($alt, 0, 3, true)));

$page = new \TaxmodStock\WordPress\Admin\PurchasePage($stock);
$note = new ReflectionMethod($page, 'alternativesNote');
$none = $note->invoke($page, $want, [], 10);
$check(str_contains($none, '__sim BC548') && str_contains($none, 'notice-info'), 'without a quote the view names the part in stock', substr(wp_strip_all_tags($none), 0, 200));
$fine = $note->invoke($page, $want, [['stock' => 1000, 'each_ref' => 0.05]], 10);
$check($fine === '', 'with a deliverable quote and no own value it says nothing');

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
