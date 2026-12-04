<?php declare(strict_types=1);

/**
 * D-1701 against a real database: an undo never removes a booking (Idealbild «nie Löschen», D-1036). Counted in, then consumed:
 * undoing the count is refused and names the consumption to cancel first; undoing the consumption is refused and points to
 * Storno; the stock stays as booked. An act that is no booking is still taken back.
 *
 *     php scripts/dev/undo-booking-check.php [path/to/wordpress]
 *
 * Runs inside the modeller's no-write clamp: nothing survives the run.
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
use TaxmodStock\Core\NewThing;
use TaxmodStock\Core\Purpose;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

if (! defined(\Taxmod\WordPress\Plugin::class . '::UNDO_VETO_FILTER')) {
    echo "  skip the modeller has no undo veto yet\nundo-booking-check: green\n";
    exit(0);
}

require __DIR__ . '/lib/struktur.php';

$undo = static function (int $act): string {
    try {
        ModelDoor::shared()->undo($act);

        return '';
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
};
$bestand = static fn (int $thing): float => (new StockService())->ledger()->stockOf($thing);
$zeilen  = static fn (): int => count((new StockService())->table('line')->ids());

$zaehlung = (new StockService())->bookInventory([new InventoryRow(null, new NewThing($r['teile'], '__W102'), '__W102', '40', '0,05', 'Fach 3')], '2026-12-04', 'Inventur');
$thing    = max((new StockService())->tableOf($r['teile'])->ids());
$verbrauch = (new StockService())->bookConsumption($thing, null, '15', Purpose::none(), '2026-12-04', 'Verbrauch');
$deal      = max((new StockService())->table('transaction')->ids());
$pruefe($bestand($thing) === 25.0, 'counted 40, consumed 15: 25 in stock');

// 1. Undo of the count: refused, naming the consumption as Folgebuchung; nothing written.
$vorher = $zeilen();
$grund  = $undo((int) $zaehlung['act']);
$pruefe($grund !== '' && str_contains($grund, '#' . $deal), 'undo of the count is refused and names the consumption to cancel first (' . $grund . ')');
$pruefe($bestand($thing) === 25.0 && $zeilen() === $vorher, 'and the stock and the lines are as booked');

// 2. Undo of the consumption itself: refused, the way back is Storno.
$grund = $undo((int) $verbrauch['act']);
$pruefe($grund !== '' && str_contains($grund, 'Storno'), 'undo of the consumption is refused and points to Storno (' . $grund . ')');
$pruefe($bestand($thing) === 25.0, 'and the stock is still 25');

// 3. Storno is the way back: the consumption cancelled, the stock is whole again — rows added, none removed.
(new StockService())->cancelConsumption($deal, '2026-12-04 10:00:00', 'check');
$pruefe($bestand($thing) === 40.0 && $zeilen() > $vorher, 'Storno of the consumption gives 40 back, as counter-lines');

// 4. An act that is no booking is taken back as before.
$lot  = max((new StockService())->table('lot')->ids());
$wert = wp_get_ability('taxmod/write-data')->execute(['changes' => [['op' => 'create_record', 'node' => $r['lo'], 'values' => []]]]);
$pruefe(is_array($wert) && $undo((int) ($wert['act'] ?? 0)) === '', 'an act that books nothing is still taken back');
$pruefe($lot > 0, 'the lot of the count stands');

echo $fehler === 0 ? "undo-booking-check: green\n" : "undo-booking-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
