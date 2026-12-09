<?php declare(strict_types=1);

/**
 * D-1741 (Stefan 09.12.2026: «Sollen die API-Zugangsdaten … nach Logistik › Einstellungen umziehen? → ja»): every module tab of the
 * modeller's Configuration stands under Logistik › Einstellungen › Module, drawn by the modeller, with its old options; the
 * modeller's own tabs stay.
 *
 *     php scripts/dev/module-settings-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller active (WP_ROOT, TAXMOD_ROOT override the paths); the no-write bracket rolls everything back.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\Admin\SettingsScreen;
use TaxmodStock\WordPress\Admin\ModulePage;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

if (! method_exists(SettingsScreen::class, 'moduleTab')) {
    $pruefe(false, 'the modeller draws a module tab for another page (SettingsScreen::moduleTab) — modeller too old');
    exit(1);
}

add_filter(SettingsScreen::TABS_FILTER, static fn (array $tabs): array => $tabs + [
    '__ms' => ['title' => 'Testanbindung', 'render' => static fn (): string => '<p id="__ms-form">fields</p>', 'save' => static function (array $post): void {}, 'version' => '1.2.3'],
], 99);

$url = SettingsScreen::tabUrl('__ms', ['taxmod_saved' => '1']);
$pruefe(str_contains($url, 'page=' . ModulePage::PAGE) && str_contains($url, 'module=einstellungen-__ms') && str_contains($url, 'taxmod_saved=1'), 'a module tab\'s address is its page under Logistik, and the save comes back there');
$pruefe(str_contains(SettingsScreen::tabUrl('printing'), 'page=taxmod-settings') && str_contains(SettingsScreen::tabUrl('data-key'), 'page=taxmod-settings'), 'the modeller\'s own tabs (print, data key) stay on Configuration');

$seite = ModulePage::all()['einstellungen-__ms'] ?? null;
$pruefe($seite !== null && $seite['area'] === 'settings' && $seite['path'] === ['Module'] && $seite['label'] === 'Testanbindung', 'the tab stands under Einstellungen › Module with its title');
$pruefe(($seite['capability'] ?? '') === \Taxmod\WordPress\Rights::CONFIGURE, 'only who may configure opens it, as on Configuration');
$pruefe(! isset(ModulePage::all()['einstellungen-printing']) && ! isset(ModulePage::all()['einstellungen-import']), 'the modeller\'s own tabs get no page here');

// Prüftor 09.12.: with every module active (as live) one asks while plugins load; no tab may be missing from the menu then.
$fehlend = array_diff(array_keys(SettingsScreen::movableTabs()), array_map(static fn (string $slug): string => substr($slug, strlen('einstellungen-')), array_filter(array_keys(ModulePage::all()), static fn (string $slug): bool => str_starts_with($slug, 'einstellungen-'))));
$pruefe($fehlend === [], 'every module tab has its page, also those registered after a module asked early: ' . (implode(', ', $fehlend) ?: 'none missing'));

$html = (new ModulePage())->render('einstellungen-__ms');
$pruefe(str_contains($html, '__ms-form') && str_contains($html, 'name="tab" value="__ms"') && str_contains($html, 'name="action" value="' . SettingsScreen::ACTION . '"'), 'the page draws the modeller\'s form, posting to the same save — the options stay the module\'s');
$pruefe(SettingsScreen::shows('__ms'), 'a module\'s forms after the page know their tab is shown');
$pruefe(! str_contains($html, 'page=taxmod-settings'), 'nothing on the page leads back out of the logistics');

exit($fehler === 0 ? 0 : 1);
