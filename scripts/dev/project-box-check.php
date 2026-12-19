<?php declare(strict_types=1);
/**
 * F49 (Stefan 19.12. «bei Projekten … Button neue Projektbox anlegen») at the boundary: the stock's dialog «Neue Projektbox»
 * for a project's page — bound to the project, the name proposed, back to the page it came from — and a place created with
 * that project is a project box of it. Uses the modeller's no-write bracket.
 *
 *     php scripts/dev/project-box-check.php [path/to/wordpress]
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\Plugin;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$stock    = new StockService();
$projects = $stock->projects();

if ($projects === [] || ! $stock->structure()->hasField('location_project')) {
    echo "project-box-check: übersprungen, kein Projekt oder kein Feld «Projekt» am Lagerort\n";
    exit(0);
}

$project = (int) array_key_first($projects);
$origin  = admin_url('admin.php?page=taxmod-lager-modul&module=fertigung&projekt=' . $project);
$html    = (string) apply_filters(Plugin::PROJECT_BOX_DIALOG, '', ['project' => $project, 'name' => '__F49 Box', 'origin' => $origin]);

$pruefe(str_contains($html, 'name="booking" value="ort"') && str_contains($html, 'name="project" value="' . $project . '"'), 'the dialog books «ort» for the project');
$pruefe(str_contains($html, 'value="__F49 Box"') && str_contains($html, 'name="origin" value="' . esc_attr($origin) . '"'), 'the name is proposed and the way back is the project page');
$pruefe(str_contains($html, 'name="new_parent"'), 'where the box stands is chosen in the place tree');

wp_set_current_user(0);
$pruefe((string) apply_filters(Plugin::PROJECT_BOX_DIALOG, '', ['project' => $project, 'name' => 'x', 'origin' => $origin]) === '', 'without the right to set up places there is no dialog');
wp_set_current_user(1);

$before = array_keys((array) apply_filters(Plugin::PROJECT_BOXES, null, []));
(new StockService())->createPlace('__F49 Box', 0, true, $project);
$boxes  = (array) apply_filters(Plugin::PROJECT_BOXES, null, []);
$new    = array_values(array_diff(array_keys($boxes), $before));
$pruefe(count($new) === 1 && (int) ($boxes[$new[0]]['project'] ?? 0) === $project, 'the place created with the project is a project box of it');

echo $bad === 0 ? "project-box-check: green\n" : "project-box-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
