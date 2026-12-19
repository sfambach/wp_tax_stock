<?php declare(strict_types=1);

/**
 * Stefan 19.12. «was gerade nicht umkehrbar ist, erscheint grau, mit dem Hinweis, welcher Status-Rücksprung nötig ist» against
 * a real database: in a material's movements a Vorgang cancelled elsewhere — here finished pieces booked in by a build order
 * (a receipt naming its order) — shows the ↶ greyed, its tooltip naming the step back; a count keeps its own Storno; only a
 * Vorgang cancellable here can be ticked for the bulk Storno.
 *
 *     php scripts/dev/grey-way-back-check.php [path/to/wordpress]
 *
 * Runs inside the modeller's no-write clamp: nothing survives the run. On main before #607 the first check is red.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\Core\InventoryRow;
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\Plugin;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$satz = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'karte', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@karte', 'values' => [(string) $r['label'] => '__W607 Riser bestückt']],
    ['op' => 'create_record', 'ref' => 'auftrag', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@auftrag', 'values' => [(string) $r['label'] => '__W607 Auftrag']],
]]);

if (is_wp_error($satz)) {
    echo 'setup: ', $satz->get_error_message(), "\n";
    exit(1);
}

$karte = (int) $satz['refs']['karte'];
$heute = '2026-12-19';
Plugin::booking(static fn () => (new StockService())->bookOutput((int) $satz['refs']['auftrag'], (int) $r['platz'], [$karte => 1.0], $heute, 'Fertig', true));
Plugin::booking(static fn () => (new StockService())->bookInventory([new InventoryRow($karte, null, '__W607', '2', null, '')], $heute, 'Inventur'));

$s    = (new StockService())->structure();
$lots = array_values(array_filter((new StockService())->table('lot')->ids(), static fn (int $l): bool => (int) (new StockService())->table('lot')->first($l, $s->field('lot_thing')) === $karte));
$page = new StockPage();
$draw = (new \ReflectionMethod($page, 'movements'))->invoke($page, $lots, $karte);
$html = implode('', $draw);

$pruefe(current_user_can(\TaxmodStock\WordPress\Admin\StockRights::CANCEL), 'the checking user may cancel');
$pruefe((bool) preg_match('/<button[^>]*disabled[^>]*title="[^"]*(Back to build|Zurück in Bau)[^"]*"/u', $html), 'the receipt of the build order shows ↶ greyed, naming «Back to build»');
$pruefe(str_contains($html, 'inventurstorno'), 'the count keeps its own Storno');
$pruefe(substr_count($html, 'stornos[]') === 1, 'only the count can be ticked for the bulk Storno');

echo $fehler === 0 ? "grey-way-back-check: green\n" : "grey-way-back-check: $fehler failed\n";
exit($fehler === 0 ? 0 : 1);
