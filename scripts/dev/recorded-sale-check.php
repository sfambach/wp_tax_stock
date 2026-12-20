<?php declare(strict_types=1);

/**
 * Stefan 20.12.2026 «der manuell angelegte Bestand wird storniert und der reelle Bestand wird zugewiesen … kapseln»: a sale
 * booked with a recording («Nacherfassung», D-1260) gets real stock in one act — the recording's receipt and goods out go back
 * by Storno, the same pieces leave the real lot as «Verkauf» of the same sale. Read and write through the stock's filters.
 *
 *     php scripts/dev/recorded-sale-check.php [path/to/wordpress]
 *
 * Runs inside the modeller's no-write clamp: nothing survives the run. On main the filters do not exist (red).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);
require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\Core\InventoryRow;
use TaxmodStock\WordPress\Plugin;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was, string $detail = '') use (&$fehler): void {
    printf("  %s %s%s\n", $gut ? 'ok  ' : 'FAIL', $was, $gut || $detail === '' ? '' : ' — ' . $detail);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$satz = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'teil', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@teil', 'values' => [(string) $r['label'] => '__RS Riser']],
    ['op' => 'create_record', 'ref' => 'verkauf', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@verkauf', 'values' => [(string) $r['label'] => '__RS Verkauf']],
]]);

if (is_wp_error($satz)) {
    echo 'setup: ', $satz->get_error_message(), "\n";
    exit(1);
}

// The sample's sales are its parts (rolled back with the rest).
update_option(StockService::OPTION, array_replace_recursive((array) get_option(StockService::OPTION, []), ['nodes' => ['sale' => $r['teile']]]));

$teil    = (int) $satz['refs']['teil'];
$verkauf = (int) $satz['refs']['verkauf'];
$heute   = '2026-12-20';
$stock   = static fn (): float => (new StockService())->ledger()->stockOf($teil);

$recorded = apply_filters(Plugin::BOOK_BACKFILL, null, ['material' => $teil, 'quantity' => '1', 'date' => '2026-11-01', 'reference' => $verkauf, 'place' => (int) $r['platz'], 'title' => '__RS Verkauf']);
$pruefe(is_int($recorded) && $recorded > 0, 'the sale is booked with a recording', is_wp_error($recorded) ? $recorded->get_error_message() : '');
$heard = [];
add_action(StockService::BOOKED_IN, static function (array $things) use (&$heard): void { $heard = [...$heard, ...$things]; });
Plugin::booking(static fn () => (new StockService())->bookInventory([new InventoryRow($teil, null, '__RS', '1', null, '')], $heute, 'Inventur'));
$pruefe(in_array($teil, $heard, true), 'booking in tells the modules which material came in (Stefan: ask at once)', json_encode($heard));
$real = (int) max(array_diff((new StockService())->table('lot')->ids(), [(int) $recorded]));
$pruefe(abs($stock() - 1.0) < 1e-9, 'one real piece lies in stock', (string) $stock());

$list = apply_filters(Plugin::RECORDED_LOTS, null);
$pruefe(is_array($list) && array_column($list, 'lot') === [(int) $recorded] && ($list[0]['sale'] ?? 0) === $verkauf, 'the recording is found with its sale', is_wp_error($list) ? $list->get_error_message() : wp_json_encode($list));

echo "\n== Bestand zuweisen: ein Akt ==\n";
$mark  = (int) $GLOBALS['wpdb']->get_var('SELECT MAX(id) FROM ' . \Taxmod\WordPress\Persistence\Schema::table('changelog'));
$issue = apply_filters(Plugin::REBOOK_RECORDED, null, ['lot' => (int) $recorded, 'to' => $real]);
$pruefe(is_int($issue) && $issue > 0, 'the real lot is assigned', is_wp_error($issue) ? $issue->get_error_message() : '');
$acts = $GLOBALS['wpdb']->get_col($GLOBALS['wpdb']->prepare('SELECT DISTINCT change_group_id FROM ' . \Taxmod\WordPress\Persistence\Schema::table('changelog') . ' WHERE id > %d', $mark));
$pruefe(count($acts) === 1, 'Stornos and goods out are one act', implode(',', $acts));
$pruefe(abs($stock()) < 1e-9, 'the real piece left as the sale', (string) $stock());
$pruefe(abs((new StockService())->ledger()->restOf((int) $recorded)) < 1e-9, 'the recorded lot stays at zero');
$pruefe(apply_filters(Plugin::RECORDED_LOTS, null) === [], 'no recording is left');

$s     = (new StockService())->structure();
$deals = (new StockService())->table('transaction');
$sold  = array_values(array_filter($deals->ids(), static fn (int $d): bool => (int) $deals->first($d, $s->field('transaction_kind')) === $s->value('kind_sale')
    && (int) $deals->first($d, $s->field('transaction_reference')) === $verkauf));
$pruefe(in_array((int) $issue, $sold, true), 'the new goods out names the sale');

echo "\n== zweimal geht nicht ==\n";
$again = apply_filters(Plugin::REBOOK_RECORDED, null, ['lot' => (int) $recorded, 'to' => $real]);
$pruefe(is_wp_error($again) && $again->get_error_code() === 'taxmod_stock_not_recorded', 'a recording given stock already is refused', is_wp_error($again) ? $again->get_error_code() : 'booked');

echo $fehler === 0 ? "recorded-sale-check: green\n" : "recorded-sale-check: $fehler failed\n";
exit($fehler === 0 ? 0 : 1);
