<?php declare(strict_types=1);

/**
 * Stefan 20.12.2026 («Felder nur in den Gruppen, wo sie nötig sind … gezielt auf dieses Feldkatalogfeld checken»): «Teilbar nach»
 * and «Verlust je Schnitt» hang at the groups that need them, found through their Feldkatalog element. The group's value wins over
 * the Lager record; without one the Lager record still decides; the filter `taxmod_stock_cut_losses` answers the same; the tab
 * «Extras» shows only where the group carries such fields, and they leave «Technische Daten».
 *
 *     php scripts/dev/group-cut-fields-check.php [path/to/wordpress]
 *
 * Against a real WordPress; runs inside the modeller's no-write clamp: nothing survives the run.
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
    // The two Feldkatalog elements, data elements below «Integer».
    ['op' => 'create_node', 'ref' => 'e_split', 'name' => '__Teilbar nach', 'parent' => $int],
    ['op' => 'create_node', 'ref' => 'e_loss', 'name' => '__Verlust je Schnitt', 'parent' => $int],
    ['op' => 'create_node', 'ref' => 'grp', 'name' => '__Stiftleiste', 'parent' => $teile],
    $field('pole', $teile, '__Polzahl', 4232, 'composition', '0..1'),
    $field('raster', $teile, '__Raster', 4232, 'composition', '0..1'),
    $field('lage', $teile, '__Ausrichtung', 1175, 'composition', '0..1'),
    $field('g_split', '@grp', '__Teilbar nach', '@e_split', 'composition', '0..1'),
    $field('g_loss', '@grp', '__Verlust je Schnitt', '@e_loss', 'composition', '0..1'),
    // The former fields in the Lager record.
    $field('teilbar', $r['mat'], '__Teilbar nach (Lager)', '@e_split', 'composition', '0..1'),
    $field('schwund', $r['mat'], '__Schwund je Schnitt (Lager)', '@e_loss', 'composition', '0..1'),
]);
$f = (array) ($bau['refs'] ?? []);

if (($f['g_split'] ?? 0) === 0 || ($f['pole'] ?? 0) === 0) {
    echo 'setup: ', wp_json_encode($bau), "\n";
    exit(1);
}

$struktur['nodes'] += ['split_by_element' => (int) $f['e_split'], 'cut_loss_element' => (int) $f['e_loss']];
$struktur['fields'] += ['connector_poles' => (int) $f['pole'], 'connector_pitch' => (int) $f['raster'], 'connector_orientation' => (int) $f['lage'],
    'lager_split_by' => (int) $f['teilbar'], 'lager_cut_loss' => (int) $f['schwund']];
update_option(StockService::OPTION, $struktur);

$pole  = (string) $f['pole'];
$wert  = static fn (string $n): array => ['neu' => ['4234' => $n]];
$satz  = static fn (string $ref, string $node, string $name, array $more = []): array => ['op' => 'create_record', 'ref' => $ref, 'node' => $node, 'values' => [
    (string) $r['label'] => $name, (string) $f['pole'] => $wert('10'), (string) $f['raster'] => $wert('2.54'), (string) $f['lage'] => 'gerade',
] + $more];
$lager = static fn (string $ref, string $ding, array $more): array => ['op' => 'create_record', 'ref' => $ref, 'node' => (string) $r['mat'], 'values' => [
    (string) $r['m_ding'] => '@' . $ding, (string) $r['m_einz'] => '0',
] + $more];
$daten = $apply([
    // In the group: its own «Teilbar nach» and loss 2; its Lager record says «not splittable» and loss 5 — the group wins.
    $satz('g', (string) $f['grp'], '__Leiste Gruppe', [(string) $f['g_split'] => $pole, (string) $f['g_loss'] => '2']),
    $lager('glager', 'g', [(string) $f['schwund'] => '5']),
    // In the group, «nicht teilbar»: a value that is not the poles field.
    $satz('n', (string) $f['grp'], '__Leiste Gruppe nicht teilbar', [(string) $f['g_split'] => '0']),
    $lager('nlager', 'n', [(string) $f['teilbar'] => $pole]),
    // Outside the group: only the Lager record speaks.
    $satz('l', (string) $teile, '__Leiste ohne Gruppenfeld'),
    $lager('llager', 'l', [(string) $f['teilbar'] => $pole, (string) $f['schwund'] => '3']),
]);
[$g, $n, $l] = [(int) ($daten['refs']['g'] ?? 0), (int) ($daten['refs']['n'] ?? 0), (int) ($daten['refs']['l'] ?? 0)];

echo "The group's field wins\n";
$s = new StockService();
$pruefe($s->cutLossesOf([$g, $l]) === [$g => 2, $l => 3], '«Verlust je Schnitt»: the group\'s 2 over the Lager record\'s 5; without a group field the Lager record\'s 3');
$teilbar = $s->splittable([$g, $n, $l]);
$pruefe(isset($teilbar[$g]) && ($teilbar[$g]['loss'] ?? 0) === 2, '«Teilbar nach» at the group makes the strip splittable, though its Lager record says nothing');
$pruefe(! isset($teilbar[$n]), '«nicht teilbar» at the material wins over «Teilbar nach» in its Lager record');
$pruefe(isset($teilbar[$l]) && ($teilbar[$l]['loss'] ?? 0) === 3, 'without a group field the Lager record still decides');
$antwort = apply_filters('taxmod_stock_cut_losses', null, ['things' => [$g, $l]]);
$pruefe($antwort === [$g => 2, $l => 3], 'the filter taxmod_stock_cut_losses answers the same');

echo "Load time 22.12. (Earth profile, order 138338: every Fertigung page counted all values of the model for the cut losses)\n";
$gezaehlt = 0;
$zaehler  = static function (string $sql) use (&$gezaehlt): string {
    $gezaehlt += preg_match('/COUNT\(DISTINCT node_record_id\).*GROUP BY relation_id/s', $sql);

    return $sql;
};
add_filter('query', $zaehler);
$frisch = new StockService();
$pruefe($frisch->cutLossesOf([$g, $l]) === [$g => 2, $l => 3] && $gezaehlt === 0, "the cut losses count no values of the model (counted {$gezaehlt}×)");
remove_filter('query', $zaehler);
$liste  = wp_get_ability('taxmod/fields')->execute(['target' => (int) $f['e_loss'], 'limit' => 1000]);
$soll   = array_map(static fn (array $row): int => (int) $row[0], (array) ($liste['rows'] ?? []));
$pruefe($frisch->elementFieldsOf('cut_loss_element') === $soll && count($soll) === 2, 'the same fields of the element as the field list, in its order');

echo "The tab «Extras»\n";
$seite  = new StockPage();
$extras = new ReflectionMethod(StockPage::class, 'extrasFields');
$tech   = new ReflectionMethod(StockPage::class, 'technicalFields');
$inGrp  = array_keys((array) $extras->invoke($seite, (int) $f['grp']));
sort($inGrp);
$soll   = [(int) $f['g_split'], (int) $f['g_loss']];
sort($soll);
$pruefe($inGrp === $soll, 'the group\'s fields of both elements are its «Extras»');
$pruefe((array) $extras->invoke($seite, $teile) === [], 'a group without such fields has no «Extras»');
$daten = (array) $tech->invoke($seite, (int) $f['grp']);
$pruefe(! isset($daten[(int) $f['g_split']]) && ! isset($daten[(int) $f['g_loss']]) && isset($daten[(int) $f['pole']]), 'the «Extras» fields leave «Technische Daten», the others stay');
$record = new ReflectionMethod(StockPage::class, 'thingRecord');
$mitTab = (string) (((array) $record->invoke(new StockPage(), $g))['views'] ?? '');
$ohne   = (string) (((array) $record->invoke(new StockPage(), $l))['views'] ?? '');
$pruefe(str_contains($mitTab, 'view=extras') && ! str_contains($ohne, 'view=extras'), 'the tab «Extras» shows only where the group carries such fields');

echo "Editing «Extras» (Earth probe 20.12.: bare text boxes under «Technische Daten»)\n";
$claims = (array) apply_filters('taxmod_claimed_fields', [], $g, (int) $f['grp']);
$pruefe(isset($claims[(int) $f['g_split']], $claims[(int) $f['g_loss']]) && str_contains((string) ($claims[(int) $f['g_loss']]['url'] ?? ''), 'view=extras'),
    'the record editor leaves both fields to «Extras» (read only, button to the tab)');
$pruefe((array) apply_filters('taxmod_claimed_fields', [], $l, $teile) === [], 'a material without such fields has nothing claimed');
$steuer = (new StockService())->extrasControls($g, 'extras', 'taxmod-stock-extras-' . $g);
$pruefe(isset($steuer[(int) $f['g_split']], $steuer[(int) $f['g_loss']]) && str_contains((string) $steuer[(int) $f['g_loss']], 'extras['),
    'the tab «Extras» draws the modeller\'s controls for both fields');
(new StockService())->saveExtras($g, [(string) $f['g_split'] => $pole, (string) $f['g_loss'] => '7']);
$pruefe((new StockService())->cutLossesOf([$g]) === [$g => 7], 'saving «Extras» writes the material\'s own loss');
(new StockService())->saveExtras($g, [(string) $f['g_split'] => $pole]);
$pruefe((new StockService())->cutLossesOf([$g]) === [$g => 5], 'a loss left empty drops the own value; the Lager record speaks again');

echo $fehler === 0 ? "group-cut-fields-check: green\n" : "group-cut-fields-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
