<?php declare(strict_types=1);

/**
 * Stage 1.2 «Sperren mit Grund» (provisional): a lot or a place blocked with a reason — the lot cannot be moved, the refusal
 * names the reason, «Verfügbar» leaves it out, and an empty reason releases it. Adds the two text fields to the site's own lot and
 * place nodes and writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/block-reason-check.php [path/to/wordpress]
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

use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

$stock = new StockService();
$s     = $stock->structure();
$text  = (int) ((new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->byImplementations([\Taxmod\Core\Model\Type\TextType::class])[\Taxmod\Core\Model\Type\TextType::class]->id ?? 0);
$built = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'add_field', 'ref' => 'lr', 'node' => (string) $s->node('lot'), 'target' => $text, 'name' => '__br Sperrgrund', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'pr', 'node' => (string) $s->node('location'), 'target' => $text, 'name' => '__br Sperrgrund', 'kind' => 'composition', 'multiplicity' => '0..1'],
]]);
$r = is_array($built) ? $built['refs'] : [];
$check(($r['lr'] ?? 0) > 0 && ($r['pr'] ?? 0) > 0, 'the two fields on lot and place', is_wp_error($built) ? $built->get_error_message() : '');
$option = (array) get_option(StockService::OPTION, []);
$option['fields'] = (array) ($option['fields'] ?? []) + ['lot_block_reason' => (int) $r['lr'], 'location_block_reason' => (int) $r['pr']];
update_option(StockService::OPTION, $option);

$stock  = new StockService();
$door  = new \Taxmod\WordPress\ModelDoor();
// Two places of its own: a test site may hold no place that reserves nothing, or only one place (CI 23.12.).
$made  = $door->write([
    ['op' => 'create_record', 'node' => $s->node('location'), 'values' => [(string) $s->field('label') => '__br place A']],
    ['op' => 'create_record', 'node' => $s->node('location'), 'values' => [(string) $s->field('label') => '__br place B']],
]);
$place = (int) ($made['applied'][0]['id'] ?? 0);
$other = (int) ($made['applied'][1]['id'] ?? 0);
$stock = new StockService();
$thing = (int) ($door->write([['op' => 'create_record', 'node' => $door->targetOf($s->field('lot_thing'))]])['applied'][0]['id'] ?? 0);
$stock->bookCorrection([['thing' => $thing, 'place' => $place, 'quantity' => '2']], '__br stock for the block check', '2026-12-23');
$stock  = new StockService();
$ledger = $stock->ledger();
$lot    = (int) ($ledger->lotsOf($thing)[0] ?? 0);
$check($lot > 0 && $other > 0, 'a lot of its own at a place that reserves nothing, and another place');
$before = (float) ($stock->blockedByThing()[$thing] ?? 0.0);

$stock->setBlock('lot', $lot, 'Gehäuse gebrochen');
$stock = new StockService();
$check(($stock->blockReasons([$lot])[$lot] ?? '') === 'Gehäuse gebrochen', 'the lot is blocked with its reason');
$refused = '';
try {
    $stock->moveLot($lot, $place, $other, '1', '2026-12-23', '__br move');
} catch (StockError $e) {
    $refused = $e->reason . ' ' . $e->detail;
}
$check(str_starts_with($refused, 'lot_blocked_for') && str_contains($refused, 'Gehäuse gebrochen'), 'moving it is refused, naming the reason', $refused);
$check((float) ($stock->blockedByThing()[$thing] ?? 0.0) > $before, '«Gesperrt» of its material counts it');
// Thread «gesperrt als frei» 23.12. (Lager #783): a lot blocked with a reason is never free at its place, but listed blocked with it.
$check(! isset($stock->freeStockByPlace([$thing])[$thing][$place]), 'blocked with a reason, it is not free at its place');
$listed = $stock->blockedStockByPlace([$thing])[$thing][$place][0] ?? [];
$check(($listed['reason'] ?? '') === 'blocked' && ($listed['note'] ?? '') === 'Gehäuse gebrochen', 'it is listed blocked with its reason', wp_json_encode($listed));

$stock->setBlock('lot', $lot, '');
$stock = new StockService();
$check($stock->blockReasons([$lot]) === [], 'an empty reason releases it');
$check(abs((float) ($stock->freeStockByPlace([$thing])[$thing][$place] ?? 0.0) - 2.0) < 0.001, 'released, it is free again');

$stock->setBlock('location', $place, 'Regal wird umgebaut');
$stock = new StockService();
$check(($stock->blockReasons([$lot])[$lot] ?? '') === 'Regal wird umgebaut', 'a blocked place blocks the lot lying there, with the place\'s reason');
$stock->setBlock('location', $place, '');
$check((new StockService())->blockReasons([$lot]) === [], 'and releasing the place frees it');

echo $bad === 0 ? "all green\n" : "$bad failed\n";
exit($bad === 0 ? 0 : 1);
