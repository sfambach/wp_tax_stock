<?php declare(strict_types=1);

/**
 * Fahrplan 1.0, wave 1 (Abnahme 18.12.) against a real database:
 * - F37 (Stefan 18.12. «Namensregel gewinnt»): in a group whose «Bezeichnung» is composed the dialog «Neues Material» asks
 *   none and the material is created without one; elsewhere a name stays required. `labelRule` answers only with nonce and right.
 * - F43: «M-…» found from the module opens the material page, not the record page; in the modeller it stays the modeller's.
 * - F44: an area's own overview marks the area in the menu.
 * - Ü1, E46: one line each (their logic is in PHPUnit: ConsistencyTest, CartFileTest, PurchasingTest).
 *
 *     php scripts/dev/fahrplan-1-0-check.php [path/to/wordpress]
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

use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\Admin\CockpitPage;
use TaxmodStock\WordPress\Admin\LogisticsShell;
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

echo "F37 Namensregel\n";
$g = (array) ($apply([
    ['op' => 'create_node', 'ref' => 'g', 'name' => '__F37 Netzwerke', 'parent' => (string) $r['teile']],
    $field('wert', '@g', '__F37 Wert', $text, 'composition', '0..1'),
    ['op' => 'set_list', 'node' => '@g', 'field' => (string) $r['label'], 'attribute' => 'summary_fields', 'members' => ['@wert']],
])['refs'] ?? []);
$gruppe = (int) ($g['g'] ?? 0);
$pruefe($gruppe > 0 && (new StockService())->labelComposedAt($gruppe), 'the modeller\'s door says the group composes the «Bezeichnung»');
$pruefe(! (new StockService())->labelComposedAt((int) $r['teile']), 'a group without a naming rule does not');
$neu = 0;
try {
    $neu = (new StockService())->createThing('', $gruppe);
} catch (StockError $e) {
    $neu = 0;
}
$pruefe($neu > 0 && (new StockService())->lagerRecordOf($neu) !== null, 'in the composed group a material is created without a typed name (with its stock view)');
// 1.0.1 list (22.12., #141531): a copy whose naming-rule field changes after copying keeps the original's stored «Bezeichnung»?
$stored = static fn (int $thing): string => (string) (\Taxmod\WordPress\ModelDoor::shared()->storedValuesOf([$thing])[$thing][(int) $r['label']][0] ?? '');
$wertFeld = (int) ($g['wert'] ?? 0);
$apply([['op' => 'set_values', 'record' => (string) $neu, 'values' => [(string) $wertFeld => '5 V']]]);
$pruefe($stored($neu) === '5 V', 'F37: the naming rule writes the stored «Bezeichnung» of the original (' . $stored($neu) . ')');
$kopie = $neu > 0 ? (new StockService())->copyThing($neu) : 0;
$pruefe($kopie > 0 && $stored($kopie) === '5 V', 'copy: the copy starts with the original\'s name (' . $stored($kopie) . ')');
$apply([['op' => 'set_values', 'record' => (string) $kopie, 'values' => [(string) $wertFeld => '3 V']]]);
$pruefe($stored($kopie) === '3 V', '1.0.1 list: the copy\'s stored «Bezeichnung» follows its naming-rule field changed after copying (' . $stored($kopie) . ')');
$daten = wp_get_ability('taxmod/write-data')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $kopie, 'values' => [(string) $wertFeld => '3,3 V']]]]);
$pruefe(! is_wp_error($daten) && $stored($kopie) === '3,3 V', '1.0.1 list: the same through taxmod/write-data, as MCP and the modules write (' . $stored($kopie) . ')');
$eins = $apply([['op' => 'duplicate_record', 'ref' => 'k', 'record' => (string) $neu], ['op' => 'set_values', 'record' => '@k', 'values' => [(string) $wertFeld => '12 V']]]);
$pruefe($stored((int) ($eins['refs']['k'] ?? 0)) === '12 V', '1.0.1 list: duplicate and change in one act name the copy anew (' . $stored((int) ($eins['refs']['k'] ?? 0)) . ')');

// #141531 as it was written (act #889815): a new target record, the duplicate and its values pointing at that new record, one act.
$laut = static function (array $changes): array {
    $a = wp_get_ability('taxmod/apply')->execute(['changes' => $changes]);
    if (is_wp_error($a)) {
        echo '  note ' . $a->get_error_message() . "\n";
        return [];
    }
    return (array) $a;
};
$b = (array) ($laut([
    ['op' => 'create_node', 'ref' => 'bf', 'name' => '__F37 Bauformen', 'parent' => 402],
    $field('bauform', (string) $gruppe, '__F37 Bauform', '@bf', 'aggregation', '0..1'),
    ['op' => 'set_list', 'node' => (string) $gruppe, 'field' => (string) $r['label'], 'attribute' => 'summary_fields', 'members' => [(string) $wertFeld, '@bauform']],
    ['op' => 'create_record', 'ref' => 'alt', 'node' => '@bf', 'values' => [(string) $r['label'] => 'TQFP-32']],
])['refs'] ?? []);
$bauform = (int) ($b['bauform'] ?? 0);
$laut([['op' => 'set_values', 'record' => (string) $neu, 'values' => [(string) $wertFeld => 'ATmega8A', (string) $bauform => (string) (int) ($b['alt'] ?? 0)]]]);
$vorlage = $stored($neu);
$neuBf   = $laut([
    ['op' => 'create_record', 'ref' => 'nbf', 'node' => (string) (int) ($b['bf'] ?? 0), 'values' => [(string) $r['label'] => 'TQFP-100']],
    ['op' => 'duplicate_record', 'ref' => 'k2', 'record' => (string) $neu],
    ['op' => 'set_values', 'record' => '@k2', 'values' => [(string) $wertFeld => 'ATmega2560', (string) $bauform => '@nbf']],
]);
$k2 = (int) ($neuBf['refs']['k2'] ?? 0);
$pruefe(str_contains($vorlage, 'TQFP-32') && $k2 > 0 && $stored($k2) !== $vorlage && str_contains($stored($k2), 'TQFP-100'),
    '1.0.1 list (#141531): a new target record, duplicate and values pointing at it in one act name the copy anew (template «' . $vorlage . '», copy «' . $stored($k2) . '»)');
$k3 = (int) (($laut([
    ['op' => 'duplicate_record', 'ref' => 'k3', 'record' => (string) $neu],
    ['op' => 'set_values', 'record' => '@k3', 'values' => [(string) $wertFeld => 'ATmega2560', (string) $bauform => (string) (int) ($b['alt'] ?? 0)]],
])['refs']['k3'] ?? 0));
$pruefe($k3 > 0 && str_contains($stored($k3), 'ATmega2560'), '1.0.1 list: the same without a new target record (copy «' . $stored($k3) . '»)');

$ohne = '';
try {
    (new StockService())->createThing('', (int) $r['teile']);
} catch (StockError $e) {
    $ohne = $e->reason;
}
$pruefe($ohne !== '', 'without a naming rule a name stays required (' . $ohne . ')');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'group' => $gruppe];
$html = (new StockPage())->render();
$pruefe(str_contains($html, 'id="taxmod-stock-label-rule"') && str_contains($html, 'data-composed="1"'), 'the dialog opened in the composed group hides the name row from the start');
// Design check 19.12.: the script is an asset file, not inline in the page; a failed answer is reported, never swallowed.
$js     = (string) file_get_contents(__DIR__ . '/../../assets/label-rule.js');
$inline = (string) (wp_scripts()->get_data('taxmod-stock-label-rule', 'after') ? implode('', (array) wp_scripts()->get_data('taxmod-stock-label-rule', 'after')) : '');
$pruefe(str_contains($html, 'data-url="') && str_contains($html, 'data-failed="') && $inline === '' && str_contains((string) (wp_scripts()->registered['taxmod-stock-label-rule']->src ?? ''), 'assets/label-rule.js')
    && str_contains($js, '.catch( failed )') && str_contains($js, 'taxmodMessage') && ! preg_match('/catch\(\s*function\s*\(\)\s*\{\s*\}\s*\)/', $js), 'the naming-rule script is the asset assets/label-rule.js, no inline script; a failure goes to taxmodMessage');

// labelRule: the answer to the group chosen in the dialog — only with the nonce and the right to see.
add_filter('wp_doing_ajax', '__return_true');
add_filter('wp_die_ajax_handler', static fn (): callable => static function (): never {
    throw new RuntimeException('json sent');
});
$frage = static function (array $get): array {
    $_GET = $_REQUEST = $get;
    ob_start();
    try {
        (new StockPage())->labelRule();
    } catch (RuntimeException) {
    }

    return (array) json_decode((string) ob_get_clean(), true);
};
$antwort = $frage(['group' => $gruppe, '_ajax_nonce' => wp_create_nonce(StockPage::LABEL_RULE)]);
$pruefe(($antwort['success'] ?? false) === true && ($antwort['data']['composed'] ?? null) === true, 'labelRule with nonce: composed');
$antwort = $frage(['group' => (int) $r['teile'], '_ajax_nonce' => wp_create_nonce(StockPage::LABEL_RULE)]);
$pruefe(($antwort['success'] ?? false) === true && ($antwort['data']['composed'] ?? null) === false, 'labelRule with nonce: not composed elsewhere');
$antwort = $frage(['group' => $gruppe, '_ajax_nonce' => 'falsch']);
$pruefe(($antwort['success'] ?? true) === false, 'labelRule without a valid nonce is refused');
$sehen = static fn (array $all): array => [\Taxmod\WordPress\Rights::VIEW => false] + $all;
add_filter('user_has_cap', $sehen, PHP_INT_MAX);
$antwort = $frage(['group' => $gruppe, '_ajax_nonce' => wp_create_nonce(StockPage::LABEL_RULE)]);
remove_filter('user_has_cap', $sehen, PHP_INT_MAX);
$pruefe(($antwort['success'] ?? true) === false, 'labelRule without the right to see is refused');
remove_all_filters('wp_doing_ajax');
remove_all_filters('wp_die_ajax_handler');

echo "F43 M-Suche\n";
update_option(StockService::MATERIAL_IN, [(int) $r['teile']]);
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material'];
$ziel = (string) apply_filters('taxmod_record_home', null, (int) $r['t1'], (int) $r['teile'], (int) $r['teile']);
$pruefe(str_contains($ziel, 'thing=' . $r['t1']) && str_contains($ziel, 'view=daten'), 'from the module a material opens on its material page (' . $ziel . ')');
$_GET = ['page' => 'taxmod'];
$ziel = apply_filters('taxmod_record_home', null, (int) $r['t1'], (int) $r['teile'], (int) $r['teile']);
$pruefe($ziel === null || $ziel === '', 'in the modeller it stays the modeller\'s (D-1666)');
delete_option(StockService::MATERIAL_IN);

echo "F44 Menü\n";
$_GET = ['page' => CockpitPage::PAGE, CockpitPage::AREA => 'stock'];
$pruefe(str_contains(LogisticsShell::wrap(CockpitPage::PAGE, '<p>x</p>'), 'aria-current="page">Bestand</a>'), 'the overview of «Bestand» marks «Bestand»');

echo "F50 Akte je Platz im Baum\n";
// Stefan 19.12. «Unterort anlegen und so weiter als Button hinter jedem Knoten»: the tree asks the modeller for acts per row.
$akte = (new \ReflectionMethod(StockPage::class, 'placeRowActions'))->invoke(new StockPage());
$urls = implode(' ', array_column($akte, 'url'));
$pruefe(count($akte) === 3 && str_contains($urls, 'taxmod_dialog=taxmod-stock-new-place-{id}') && str_contains($urls, 'taxmod-stock-move-place-{id}') && str_contains($urls, 'taxmod-stock-delete-place-{id}'), 'behind every place: new sub-place, move, delete — each opens its dialog on the place\'s page');
$pruefe(str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php'), '\'row_actions\'  => $tab === \'lagerstruktur\' ? $this->placeRowActions()'), 'the place tree hands them to the modeller (row_actions), only in the layout, not in «Lagerorte» (F21)');
wp_set_current_user(0);
$pruefe((new \ReflectionMethod(StockPage::class, 'placeRowActions'))->invoke(new StockPage()) === [], 'without the rights no act');
wp_set_current_user(1);

echo "Ü1, E46\n";
$quelle = static fn (string $datei): string => (string) file_get_contents(dirname(__DIR__, 2) . '/' . $datei);
$pruefe(str_contains($quelle('src/Core/Consistency.php'), 'kind_count'), 'Ü1: «overbooked» counts the minus lines of a stocktaking against the purchase they move away from');
$pruefe(str_contains($quelle('src/WordPress/StockService.php'), '->earlierNumbers(') && str_contains($quelle('src/WordPress/Admin/PurchasePage.php'), 'byMakerNotice('), 'E46: the cart file takes the supplier\'s earlier number and names the positions that went with the maker\'s');

echo $fehler === 0 ? "fahrplan-1-0-check: green\n" : "fahrplan-1-0-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
