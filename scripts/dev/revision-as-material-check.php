<?php declare(strict_types=1);

/**
 * Stefan 02.01.2027 «warum denn eine Revision?»: a board revision is no material. A new lot at a revision is refused with the
 * message «… ist eine Platinen-Revision, kein Material …»; a lot at the bare board goes through; an old lot at a revision can
 * still be booked out and moved to the bare board («Falsches Material»). Fields as live: node «Revision» (board_revision),
 * «Platine» with «für Revision» (bare_board, bare_board_revision).
 *
 *     php scripts/dev/revision-as-material-check.php [path/to/wordpress]
 *
 * Builds on `lib/struktur.php`; runs inside the modeller's no-write clamp.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\ModelDoor;
use TaxmodStock\Core\InventoryRow;
use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\Admin\Messages;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};
$refused = static function (callable $act): ?StockError {
    try {
        $act();

        return null;
    } catch (StockError $e) {
        return $e;
    }
};

require __DIR__ . '/lib/struktur.php';

// Revision and bare board under the things (live: «Revision» lies in the material tree, which let lots point at it).
$m = (array) ($apply([
    ['op' => 'create_node', 'ref' => 'rev', 'name' => '__Revision', 'parent' => (string) $r['teile']],
    ['op' => 'create_node', 'ref' => 'pl', 'name' => '__Platine', 'parent' => (string) $r['teile']],
    $field('pl_rev', '@pl', 'für Revision', '@rev', 'aggregation', '0..1'),
    ['op' => 'create_record', 'ref' => 'r1', 'node' => '@rev'],
])['refs'] ?? []);
$r1    = (int) ($m['r1'] ?? 0);
$board = (int) (((array) ($apply([
    ['op' => 'create_record', 'ref' => 'b', 'node' => (string) $m['pl'], 'values' => [(string) $m['pl_rev'] => (string) $r1]],
    ['op' => 'create_record', 'ref' => 'l', 'node' => (string) $r['mat'], 'values' => [(string) $r['m_ding'] => '@b', (string) $r['m_einz'] => '0']],
])['refs'] ?? []))['b'] ?? 0);
$pruefe($r1 > 0 && $board > 0, 'revision and bare board written');

$lotsOf = static fn (int $thing): array => array_map('intval', ModelDoor::shared()->referrers([$thing], (int) $r['l_mat']));
$today  = current_time('Y-m-d');

// An old case: a lot at the revision, written before the guard (no role «board_revision» yet).
$alt = $refused(static fn () => (new StockService())->bookInventory([new InventoryRow($r1, null, '__Altfall Revision', '3', null, '', null)], $today, '__Altfall'));
$altLots = $lotsOf($r1);
$pruefe($alt === null && count($altLots) === 1, 'without the role an old lot at the revision is written (the old case)');

$struktur = get_option(StockService::OPTION);
update_option(StockService::OPTION, array_replace_recursive((array) $struktur, [
    'nodes'  => ['bare_board' => (int) $m['pl'], 'board_revision' => (int) $m['rev']],
    'fields' => ['bare_board_revision' => (int) $m['pl_rev']],
]));

// A new lot at the revision: refused with the message.
$neu = $refused(static fn () => (new StockService())->bookInventory([new InventoryRow($r1, null, '__Neu an Revision', '2', null, '', null)], $today, '__Neu'));
$pruefe($neu !== null && $neu->reason === 'revision_as_material' && $neu->detail === (string) $r1, 'a new lot at the revision is refused (' . ($neu === null ? 'written' : $neu->reason) . ')');
$pruefe($neu !== null && str_contains(Messages::of($neu), (string) $r1) && (str_contains(Messages::of($neu), 'bare board') || str_contains(Messages::of($neu), 'Leerplatine')), 'the message names the revision and the bare board');
$pruefe(count($lotsOf($r1)) === 1, 'nothing was written at the revision');

// A lot at the bare board goes through.
$gut = $refused(static fn () => (new StockService())->bookInventory([new InventoryRow($board, null, '__Leerplatine', '2', null, '', null)], $today, '__Leer'));
$pruefe($gut === null && count($lotsOf($board)) === 1, 'a lot at the bare board goes through');

// The old lot can still be booked out …
$aus = $refused(static fn () => (new StockService())->bookConsumption($r1, $altLots[0], '1', \TaxmodStock\Core\Purpose::none(), $today, '__Ausbuchen'));
$pruefe($aus === null, 'the old lot at the revision can still be booked out (' . ($aus === null ? 'ok' : $aus->reason) . ')');

// … and moved to the bare board («Falsches Material»).
$um = $refused(static fn () => (new StockService())->changeLotMaterial([$altLots[0]], $board));
$pruefe($um === null && $lotsOf($r1) === [] && in_array($altLots[0], $lotsOf($board), true), 'the old lot moves to the bare board');

update_option(StockService::OPTION, $struktur);

echo $fehler === 0 ? "all ok\n" : "{$fehler} FAIL\n";
exit($fehler === 0 ? 0 : 1);
