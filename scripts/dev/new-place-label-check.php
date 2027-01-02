<?php declare(strict_types=1);
/**
 * Stefan 02.01.2027 «bei der Projektbox … wenn ich da Plus drücke, dann würde ich ja auch gerne das Etikett drucken … ein
 * Häkchen … Etikett drucken, standardmäßig getickt»: «Neue Projektbox» and «Neuer Lagerort» carry the tick «Etikett drucken»,
 * ticked; after creating, the new place's label goes to the print service as its print button prints it (K box, O fixed place),
 * and a label that cannot print is said, the place standing either way.
 *
 *     php scripts/dev/new-place-label-check.php [path/to/wordpress]
 *
 * Never prints: the label module's render path is answered here before it. Writes inside the modeller's no-write bracket.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\Printing\PrintService;
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $bad += $ok ? 0 : 1;
};

$stock = new StockService();
$page  = new StockPage($stock);
$setUp = class_exists(PrintService::class) && PrintService::isSetUp();
$print = static fn (int $place): array => (new ReflectionMethod(StockPage::class, 'printNewPlaceLabel'))->invoke($page, $place);

// Never print: the render path is answered first, and what it was asked is kept.
$asked = [];
add_filter('taxmod_label_render', static function (mixed $answer, mixed $labels, mixed $way) use (&$asked): array {
    $asked[] = [$labels, $way];

    return ['labels' => is_array($labels) ? count($labels) : 0];
}, 1, 3);

$project = (int) array_key_first($stock->projects());
$dialog  = $project > 0 ? $page->projectBoxDialog($project, '__box', admin_url('admin.php')) : '';
$tick    = '/name="print_place_label"[^>]*checked|checked[^>]*name="print_place_label"/';

if ($dialog === '') {
    echo "  --   no project or no places bound to projects: the dialog «Neue Projektbox» is not checked\n";
} elseif ($setUp) {
    $check(preg_match($tick, $dialog) === 1, '«Neue Projektbox» has «Etikett drucken», ticked');
} else {
    $check(! str_contains($dialog, 'print_place_label'), 'without a print service «Neue Projektbox» offers no tick');
}

$tree    = $stock->locationTree();
$movable = 0;

foreach (array_keys($stock->places()) as $place) {
    if ($tree->isMovable((int) $place)) {
        $movable = (int) $place;
        break;
    }
}

if ($movable === 0) {
    echo "  --   no movable place: the label itself is not checked\n";
} elseif (! $setUp) {
    [$kind] = $print($movable);
    $check($kind === 'warning' && $asked === [], 'without a print service: a warning, nothing sent to print');
} else {
    [$kind, $text] = $print($movable);
    $label         = $asked[0][0][0] ?? [];

    if ($kind === 'warning') {
        echo "  --   no print rule for box {$movable}: only the warning checked\n";
        $check($asked === [], 'no rule: nothing sent to print');
    } else {
        $check($kind === 'success', 'the label is queued', $text);
        $check(($asked[0][1] ?? '') === 'service', 'it goes to the print service, not a PDF');
        $check(($label['code'] ?? '') === 'K-' . $movable, 'a box prints its K label, as the print button', (string) ($label['code'] ?? ''));
    }
}

// The handler ties both together: ticked + created → printed; the opener's page hears a failure as «err».
$source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php');
$check(str_contains($source, "\$kind === 'ort' && ! (\$failed ?? false) && ! empty(\$_POST[self::PLACE_PRINT])"), '«Anlegen» prints only when ticked and created');
$check(str_contains($source, "add_query_arg('err', rawurlencode(__('Project box created.', 'taxmod-stock')"), 'a label that did not print is said on the opener\'s page');
$check(substr_count($source, 'self::placePrintTick()') === 3, 'all three ways to create a place carry the tick');

echo $bad === 0 ? "new-place-label-check: green\n" : "new-place-label-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
