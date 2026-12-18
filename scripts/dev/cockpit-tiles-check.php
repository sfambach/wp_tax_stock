<?php declare(strict_types=1);

/**
 * The filter `taxmod_logistics_due_tiles` against a local WordPress (Prüftor PR-9 on Lager #567): a module's tile stands
 * in the cockpit among what is due, with label, count and link; a red one is red; a tile of the wrong shape is left out
 * and the page still renders; label and lines are escaped.
 *
 *     php scripts/dev/cockpit-tiles-check.php [path/to/wordpress]
 *
 * Uses the modeller's no-write bracket: nothing survives the run. Needs the Taxonomy Modeller active (WP_ROOT,
 * TAXMOD_ROOT override the paths).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\Admin\CockpitPage;
use TaxmodStock\WordPress\Admin\PeriodPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

// As navigation-check: on a database without a usable stored structure the check builds the small one; the bracket rolls it back.
global $wpdb;
$stored  = (array) get_option(StockService::OPTION, []);
$lagerId = (int) ($stored['nodes']['lager'] ?? 0);

if ($lagerId === 0 || empty($stored['nodes']['contact']) || empty($stored['fields']['lager_thing'])
    || (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}taxmod_nodes WHERE id = %d", $lagerId)) === 0
    || (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}taxmod_nodes WHERE id = %d", (int) $stored['nodes']['contact'])) === 0) {
    $kind = 'aggregation';
    require __DIR__ . '/lib/struktur.php';

    $contacts = $apply([
        ['op' => 'create_node', 'ref' => 'contact', 'name' => '__Kontakte', 'parent' => 402],
        ['op' => 'create_node', 'name' => '__Firmen', 'parent' => '@contact'],
    ]);
    $struktur['nodes']['contact'] = (int) $contacts['refs']['contact'];
    update_option(StockService::OPTION, $struktur);
}

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

/** The cockpit with the given module tiles; the part above the period heading is what is due. @return array{0: string, 1: string} */
$cockpit = static function (mixed $added): array {
    remove_all_filters(CockpitPage::DUE_TILES);
    add_filter(CockpitPage::DUE_TILES, static fn (): mixed => $added);
    $_GET = ['page' => CockpitPage::PAGE];

    try {
        $html = (new CockpitPage())->render();
    } catch (\Throwable $e) {
        return ['', get_class($e) . ': ' . $e->getMessage()];
    }

    $cut = strpos($html, 'id="' . PeriodPage::ANCHOR . '"');

    return [$cut === false ? '' : substr($html, 0, $cut), $html];
};
$labels = static fn (string $due): int => substr_count($due, 'class="taxmod-tile-label"');

[$plainDue, $plain] = $cockpit([]);
$pruefe($plainDue !== '', 'the cockpit renders with its own tiles above the period' . ($plainDue === '' ? ' (' . substr($plain, 0, 200) . ')' : ''));
$own = $labels($plainDue);

$red     = ['__Mails <b>fett</b>', 7, 'https://example.org/kachel-rot', ['Zeile <i>kursiv</i>', 'zweite & Zeile'], true];
$normal  = ['__Normal', 3, 'https://example.org/kachel-normal'];
$noCount = ['__Ohne Zahl', null, 'https://example.org/kachel-ohne'];
$wrong   = [
    'kein Array',
    [42, 1, 'https://example.org/a'],
    ['__FalschZahl', '3', 'https://example.org/b'],
    ['__OhneLink', 1],
    ['__LinkKeinText', 1, 5],
    ['__OhneZahlFeld'],
    ['__ZeilenText', 1, 'https://example.org/c', 'eine Zeile'],
    ['__ZeileZahl', 1, 'https://example.org/d', [5]],
    ['__RotText', 1, 'https://example.org/e', [], 'ja'],
    null,
];

[$due, $page] = $cockpit([$red, ...$wrong, $normal, $noCount]);
$pruefe($due !== '' && str_contains($page, 'id="' . PeriodPage::ANCHOR . '"'), 'with tiles of the wrong shape the page still renders in full' . ($due === '' ? ' (' . substr($page, 0, 200) . ')' : ''));

$tile = static function (string $due, string $label): ?array {
    $quoted = preg_quote(htmlspecialchars($label, ENT_QUOTES, 'UTF-8'), '~');

    return preg_match('~<a class="taxmod-tile([^"]*)" href="([^"]*)"><span class="taxmod-tile-label">' . $quoted . '</span>(.*?)</a>~s', $due, $m) === 1 ? $m : null;
};

$r = $tile($due, $red[0]);
$pruefe($r !== null, 'the module tile stands among what is due, as a link');
$pruefe($r !== null && $r[2] === 'https://example.org/kachel-rot', 'it links to the address the module gave');
$pruefe($r !== null && str_contains($r[3], '<span class="taxmod-tile-figure">7'), 'it shows the count');
$pruefe($r !== null && str_contains($r[1], 'is-alert'), 'a red tile is red');
$pruefe($r !== null && str_contains($r[3], '<span class="taxmod-tile-line">Zeile &lt;i&gt;kursiv&lt;/i&gt;</span>') && str_contains($r[3], 'zweite &amp; Zeile'), 'its lines stand as given, escaped');
$pruefe(! str_contains($page, '<b>fett</b>') && ! str_contains($page, '<i>kursiv</i>'), 'no HTML of the module reaches the page');

$n = $tile($due, $normal[0]);
$pruefe($n !== null && ! str_contains($n[1], 'is-alert') && str_contains($n[3], 'taxmod-tile-figure">3'), 'a tile without the red mark is not red');

$o = $tile($due, $noCount[0]);
$pruefe($o !== null && ! str_contains($o[3], 'taxmod-tile-figure'), 'a tile with count null stands without a figure');

$pruefe($labels($due) === $own + 3, 'exactly the three good tiles are added (' . ($labels($due) - $own) . ')');
$pruefe(array_filter(['__FalschZahl', '__OhneLink', '__LinkKeinText', '__OhneZahlFeld', '__ZeilenText', '__ZeileZahl', '__RotText'], static fn (string $l): bool => str_contains($page, $l)) === [], 'no tile of the wrong shape appears');

[$noArrayDue] = $cockpit('kein Array');
$pruefe($noArrayDue !== '' && $labels($noArrayDue) === $own, 'a filter answer that is no list adds nothing and breaks nothing');

remove_all_filters(CockpitPage::DUE_TILES);

printf("\n%s\n", $fehler === 0 ? 'cockpit-tiles-check: green' : "cockpit-tiles-check: {$fehler} FAIL");
exit($fehler === 0 ? 0 : 1);
