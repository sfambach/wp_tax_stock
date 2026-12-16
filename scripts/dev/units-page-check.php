<?php declare(strict_types=1);

/**
 * D-1771 against a local WordPress: Einstellungen › Einheiten adds a quantity and its units through the modeller's door, edits a
 * factor, switches the reference unit (the other factors are counted over, so 8 Bit = 1 Byte still holds), keeps a prefix, refuses
 * a factor of 0, and the page shows the table. «Rückgängig» takes a change back by its number.
 *
 *     php scripts/dev/units-page-check.php [path/to/wordpress]
 *
 * Uses the modeller's no-write bracket: nothing survives the run. Needs the Taxonomy Modeller 0.2.401 active (WP_ROOT, TAXMOD_ROOT).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\Admin\UnitsPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

$stock = new StockService();
$pruefe($stock->canKeepUnits(), 'the modeller offers the units door (0.2.401)');

if (! $stock->canKeepUnits()) {
    exit(1);
}

$finde = static function (StockService $stock, string $name): int {
    foreach ($stock->unitCatalogue()['quantities'] as $id => $menge) {
        if ($menge['name'] === $name) {
            return (int) $id;
        }
    }

    return 0;
};
$einheitIn = static fn (StockService $stock, int $menge, string $name): int => (int) (array_search($name, array_map(static fn (array $e): string => $e['name'], $stock->unitCatalogue()['quantities'][$menge]['units'] ?? []), true) ?: 0);

$stock->addQuantity('__Datenmenge');
$menge = $finde($stock, '__Datenmenge');
$pruefe($menge > 0, '«+ Größe» adds a quantity under the base units');

$stock->addUnit($menge, '__Byte', 'B', '', '', true);
$byte = $einheitIn($stock, $menge, '__Byte');
$pruefe($byte > 0 && $stock->unitCatalogue()['quantities'][$menge]['reference'] === $byte, 'the first unit of a quantity becomes its reference unit');

$stock->addUnit($menge, '__Bit', 'bit', '0,125', '', true);
$bit   = $einheitIn($stock, $menge, '__Bit');
$daten = $stock->unitCatalogue()['quantities'][$menge]['units'][$bit] ?? [];
$pruefe((float) ($daten['factor'] ?? 0) === 0.125 && ($daten['symbol'] ?? '') === 'bit' && ($daten['prefix'] ?? false) === true, '«+ Einheit» keeps factor «0,125» (comma typed), symbol and prefix');

try {
    $stock->addUnit($menge, '__Nibble', '', '0', '', false);
    $pruefe(false, 'a factor of 0 is refused');
} catch (StockError) {
    $pruefe(true, 'a factor of 0 is refused');
}

$act = $stock->editUnit($bit, '__Bit', 'b', '0,125', '', false, $menge);
$daten = $stock->unitCatalogue()['quantities'][$menge]['units'][$bit] ?? [];
$pruefe($act > 0 && ($daten['symbol'] ?? '') === 'b' && ($daten['prefix'] ?? true) === false, '«Bearbeiten» changes symbol and prefix in one act');
$stock->undoUnits($act);
$pruefe(($stock->unitCatalogue()['quantities'][$menge]['units'][$bit]['symbol'] ?? '') === 'bit', 'the edit is undone by its number');

$stock->makeReferenceUnit($bit);
$katalog = $stock->unitCatalogue()['quantities'][$menge];
$pruefe($katalog['reference'] === $bit && abs((float) $katalog['units'][$byte]['factor'] - 8.0) < 1e-9, '«Als Bezugseinheit»: Bit is the reference, Byte is counted over to × 8 (1 Byte = 8 Bit still)');

$stock->keepPrefix(0, '__kibi', 'Ki', '1024');
$praefix = array_search('__kibi', array_map(static fn (array $p): string => $p['name'], $stock->unitCatalogue()['prefixes']), true);
$pruefe($praefix !== false && (float) $stock->unitCatalogue()['prefixes'][$praefix]['factor'] === 1024.0, '«+ Präfix» keeps its factor');

$_GET = ['page' => UnitsPage::PAGE];
$seite = (new UnitsPage($stock))->render();
$pruefe(str_contains($seite, '__Datenmenge') && str_contains($seite, '__Bit') && str_contains($seite, 'Bezugseinheit') && str_contains($seite, '__kibi'), 'the page shows quantity, units, the reference unit and the prefixes');
$pruefe(str_contains($seite, 'name="booking" value="einheit"') && str_contains($seite, 'name="booking" value="groesse"'), 'the page offers «+ Größe» and «+ Einheit»');

// Stefan 16.12.: a factor reads as the converter chosen in the model says — the page formats nothing itself, and sorts by the number.
wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'set_setting', 'node' => (string) $stock->unitCatalogue()['prefixRoot'], 'attribute' => 'converter', 'value' => 'scientific'],
]]);
$seite = (new UnitsPage($stock))->render();
$pruefe(str_contains($seite, 'data-taxmod-sort="1024">2¹⁰<'), 'with converter «scientific» at the prefixes, kibi reads 2¹⁰ and sorts by 1024');

echo $fehler === 0 ? "\nAll checks passed.\n" : "\n{$fehler} check(s) failed.\n";
exit($fehler === 0 ? 0 : 1);
