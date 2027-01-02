<?php declare(strict_types=1);
/**
 * Stefan 02.01.2027 («Anlage neuer Fertigungsauftrag, sollte es möglich sein, das Gebinde anzulegen»): the stock's «Neue
 * Projektbox» for another module's form — its fields with the caller's prefix (label tick on when the print service is set up),
 * nothing without the right «ort»; its changes read from those fields, a WP_Error without the right; and written in one act
 * with the caller's own record, a movable box bound to the project that the caller's record refers to as «@ort».
 *
 *     php scripts/dev/new-box-fields-check.php [path/to/wordpress]
 *
 * Never prints. Writes inside the modeller's no-write bracket.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Printing\PrintService;
use TaxmodStock\WordPress\Plugin;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $bad += $ok ? 0 : 1;
};

add_filter('taxmod_label_render', static fn (): array => ['labels' => 0], 1);

$stock = new StockService();
$s     = $stock->structure();

if (! $s->hasNode('project') || ! $s->hasField('location_project')) {
    echo "new-box-fields-check: skipped, no project node or no places bound to projects\n";
    exit(0);
}

// A fresh test site has no project; one made here dies with the no-write bracket.
if ($stock->projects() === []) {
    ModelDoor::shared()->write([
        ['op' => 'create_record', 'ref' => 'p', 'node' => (string) $s->node('project')],
        ['op' => 'set_values', 'record' => '@p', 'values' => [(string) $s->field('label') => '__New box project']],
    ]);
    $stock = new StockService();
}

$project = (int) array_key_first($stock->projects());
$prefix  = 'newbox_' . $project . '_1';
$args    = ['project' => $project, 'name' => '__New box', 'prefix' => $prefix, 'form' => 'some-form'];

// Fields.
$html = (string) apply_filters(Plugin::NEW_BOX_FIELDS, '', $args);
$check(str_contains($html, 'name="' . $prefix . '_name"') && str_contains($html, 'value="__New box"'), 'the name field carries the prefix and the project\'s name');
$check(str_contains($html, $prefix . '_parent'), 'where it stands is asked, with the prefix');
// The place chooser opens its tree as every chooser does (as «Revision» in the same dialog); «Neue Projektbox» itself is no dialog.
$check(! str_contains($html, 'taxmod-stock-project-box-') && ! str_contains($html, 'name="booking"'), 'not the dialog «Neue Projektbox» (no dialog in a dialog)');

if (class_exists(PrintService::class) && PrintService::isSetUp()) {
    $check((bool) preg_match('/name="' . $prefix . '_print"[^>]*checked|checked[^>]*name="' . $prefix . '_print"/', $html), '«Etikett drucken» ticked');
} else {
    $check(! str_contains($html, $prefix . '_print'), 'without a print service no label tick');
}

// Changes: refused without a name.
$_POST = [$prefix . '_name' => '', $prefix . '_parent' => '0'];
$check(apply_filters(Plugin::NEW_BOX_CHANGES, null, ['project' => $project, 'prefix' => $prefix]) instanceof WP_Error, 'a box without a name: WP_Error');

// Changes written in one act with the caller's own record, which refers to the box as «@ort».
$_POST   = [$prefix . '_name' => '__New box one act', $prefix . '_parent' => '0', $prefix . '_print' => '1'];
$answer  = apply_filters(Plugin::NEW_BOX_CHANGES, null, ['project' => $project, 'prefix' => $prefix]);
$check(is_array($answer) && ($answer['changes'] ?? []) !== [] && $answer['print'] === true, 'the changes and the print tick come back');

if (is_array($answer) && ($answer['changes'] ?? []) !== []) {
    $written = ModelDoor::shared()->write([...$answer['changes'],
        ['op' => 'create_record', 'ref' => 'eigen', 'node' => (string) $s->node('location')],
        ['op' => 'set_values', 'record' => '@eigen', 'values' => [(string) $s->field('label') => '__Own record', (string) $s->field('location_parent') => '@ort']],
    ]);
    $box   = (int) ($written['refs']['ort'] ?? 0);
    $own   = (int) ($written['refs']['eigen'] ?? 0);
    $fresh = new StockService();
    $tree  = $fresh->locationTree();
    $check($box > 0 && $tree->isMovable($box), 'one act: the new box is movable');
    $check($box > 0 && (int) ($fresh->projectBoxes()[$box] ?? 0) === $project, 'one act: it is bound to the project');
    $check($own > 0 && $tree->parentOf($own) === $box, 'one act: the caller\'s own record refers to it as «@ort»');
    $label = apply_filters(Plugin::PRINT_PLACE_LABEL, null, $box);
    $check(is_array($label) && isset($label[0], $label[1]), 'its label is answered as [kind, text] (never printed here)');
}

// Without the right «ort»: no fields, WP_Error.
wp_set_current_user(0);
$check((string) apply_filters(Plugin::NEW_BOX_FIELDS, '', $args) === '', 'without the right «ort»: no fields');
$check(apply_filters(Plugin::NEW_BOX_CHANGES, null, ['project' => $project, 'prefix' => $prefix]) instanceof WP_Error, 'without the right «ort»: WP_Error');

echo $bad === 0 ? "new-box-fields-check: green\n" : "new-box-fields-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
