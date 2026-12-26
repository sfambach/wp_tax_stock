<?php declare(strict_types=1);

/**
 * Plan 2.0 N7 against a real WordPress: the material page («Materialdaten») shows the conformity documents — CE, RoHS, FCC with
 * document, version and date of issue — from the material's sources, by the category values the structure names
 * (document_ce/rohs/fcc), and only when one is entered: no section for a material with a datasheet only, none without the roles.
 *
 *     php scripts/dev/conformity-section-check.php [path/to/wordpress]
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

use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$teile = (int) $r['teile'];
$bau   = $apply([
    ['op' => 'create_node', 'ref' => 'kat', 'name' => '__Kategorien', 'parent' => 410, 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'k_ds', 'name' => '__Datenblatt', 'parent' => '@kat', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'k_ce', 'name' => '__CE-Erklärung', 'parent' => '@kat', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'k_rohs', 'name' => '__RoHS-Erklärung', 'parent' => '@kat', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'docs', 'name' => '__Quellenverzeichnis', 'parent' => 402],
    $field('d_kat', '@docs', '__Kategorie', '@kat', 'aggregation', '0..1'),
    $field('d_web', '@docs', '__Webseite', $text, 'composition', '0..1'),
    $field('d_ver', '@docs', '__Version', $text, 'composition', '0..1'),
    $field('d_dat', '@docs', '__Ausgabedatum', $date, 'composition', '0..1'),
    $field('quellen', $teile, '__Quellen', '@docs', 'aggregation', '0..*'),
]);
$f = (array) ($bau['refs'] ?? []);

if (($f['quellen'] ?? 0) === 0 || ($f['d_kat'] ?? 0) === 0) {
    echo 'setup: ', wp_json_encode($bau), "\n";
    exit(1);
}

$daten = $apply([
    ['op' => 'create_record', 'ref' => 'ce', 'node' => (string) $f['docs'], 'values' => [
        (string) $r['label'] => '__CE Pico', (string) $f['d_kat'] => (string) $f['k_ce'], (string) $f['d_web'] => 'https://example.org/ce.pdf',
        (string) $f['d_ver'] => '__V1.2', (string) $f['d_dat'] => '2024-05-06',
    ]],
    ['op' => 'create_record', 'ref' => 'rohs', 'node' => (string) $f['docs'], 'values' => [
        (string) $r['label'] => '__RoHS Pico', (string) $f['d_kat'] => (string) $f['k_rohs'],
    ]],
    ['op' => 'create_record', 'ref' => 'ds', 'node' => (string) $f['docs'], 'values' => [
        (string) $r['label'] => '__Datenblatt Pico', (string) $f['d_kat'] => (string) $f['k_ds'], (string) $f['d_web'] => 'https://example.org/ds.pdf',
    ]],
    ['op' => 'create_record', 'ref' => 'mit', 'node' => (string) $teile, 'values' => [(string) $r['label'] => '__Pico mit CE', (string) $f['quellen'] => ['@ds', '@rohs', '@ce']]],
    ['op' => 'create_record', 'ref' => 'nur', 'node' => (string) $teile, 'values' => [(string) $r['label'] => '__Pico nur Datenblatt', (string) $f['quellen'] => ['@ds']]],
]);
[$mit, $nur] = [(int) ($daten['refs']['mit'] ?? 0), (int) ($daten['refs']['nur'] ?? 0)];

if ($mit === 0 || $nur === 0) {
    echo 'records: ', wp_json_encode($daten), "\n";
    exit(1);
}

$record  = new ReflectionMethod(StockPage::class, 'thingRecord');
$details = static function (int $thing) use ($record): string {
    $_GET['view'] = 'daten';

    return (string) ((array) $record->invoke(new StockPage(), $thing))['details'];
};
$titel   = '<h3>' . esc_html__('Conformity', 'taxmod-stock') . '</h3>';

echo "(a) Without the roles\n";
update_option(StockService::OPTION, $struktur);
$pruefe(! str_contains($details($mit), $titel), 'no section «Konformität» while the structure names no conformity value');

echo "(b) With the roles\n";
$struktur['fields'] += [
    'thing_documents' => (int) $f['quellen'], 'document_category' => (int) $f['d_kat'], 'document_web' => (int) $f['d_web'],
    'document_version' => (int) $f['d_ver'], 'document_issued' => (int) $f['d_dat'],
];
$struktur['values'] += ['document_ce' => (int) $f['k_ce'], 'document_rohs' => (int) $f['k_rohs']];
update_option(StockService::OPTION, $struktur);

$seite = $details($mit);
$teil  = (string) strstr($seite, $titel);
$pruefe($teil !== '', 'the material with a CE source shows «Konformität»');
$pruefe(str_contains($teil, 'href="https://example.org/ce.pdf"') && str_contains($teil, '__CE Pico'), 'the CE document links to its address, named by its label');
$pruefe(str_contains($teil, '__V1.2') && str_contains($teil, '2024'), 'version and date of issue stand in the row');
$pruefe(strpos($teil, '__CE Pico') < strpos($teil, '__RoHS Pico'), 'CE before RoHS, whatever order the sources have');
$pruefe(str_contains($teil, '__RoHS Pico') && str_contains($teil, '—'), 'RoHS without version and date shows «—»');
$pruefe(! str_contains($teil, '__Datenblatt Pico'), 'the datasheet is no conformity document');
$pruefe(! str_contains($details($nur), $titel), 'a material with only a datasheet has no section, no empty row');

echo $fehler === 0 ? "\nAll checks passed.\n" : "\n{$fehler} check(s) failed.\n";
exit($fehler === 0 ? 0 : 1);
