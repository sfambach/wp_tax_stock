<?php declare(strict_types=1);

/**
 * Stefan 28.12.2026 («tme» created as manufacturer by mistake): Logistik › Kontakte deletes a contact nobody uses and archives one
 * in use — row button and bulk «Löschen / Archivieren»; archived contacts stand only under the filter «Archiviert», with
 * «Reaktivieren»; the firm chooser no longer offers an archived contact. A row opens its materials only when a source names it.
 *
 *     php scripts/dev/contact-archive-check.php [path/to/wordpress]
 *
 * Runs inside the modeller's no-write clamp: nothing survives the run.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'aggregation';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\Admin\ContactsPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$bool = (int) $GLOBALS['wpdb']->get_var("SELECT id FROM " . \Taxmod\WordPress\Persistence\Schema::table('nodes') . " WHERE klasse LIKE '%BoolType' ORDER BY id LIMIT 1");
$k    = $apply([
    ['op' => 'create_node', 'ref' => 'contact', 'name' => '__Kontakte', 'parent' => 402],
    ['op' => 'create_node', 'ref' => 'firmen', 'name' => '__Firmen', 'parent' => '@contact'],
    $field('lo_k', (string) $r['lo'], '__Kontakt', '@firmen', 'aggregation', '0..1'),
    ['op' => 'create_record', 'ref' => 'used', 'node' => '@firmen', 'values' => [(string) $r['label'] => '__Benutzt']],
    ['op' => 'create_record', 'ref' => 'free', 'node' => '@firmen', 'values' => [(string) $r['label'] => '__Frei']],
    ['op' => 'create_record', 'ref' => 'free2', 'node' => '@firmen', 'values' => [(string) $r['label'] => '__Frei2']],
    ['op' => 'create_node', 'ref' => 'st', 'name' => '__Archiviert', 'parent' => $bool, 'class' => 'BoolType'],
    // Earth 28.12.: «Archiviert» only at the firms' node, not at the persons' — as live, where it hangs only at the material model.
    $field('f', '@firmen', '__Archiviert', '@st', 'composition', '1..1'),
    ['op' => 'create_node', 'ref' => 'personen', 'name' => '__Personen', 'parent' => '@contact'],
    $field('lo_p', (string) $r['lo'], '__Person', '@personen', 'aggregation', '0..1'),
    ['op' => 'create_record', 'ref' => 'anna', 'node' => '@personen', 'values' => [(string) $r['label'] => '__Anna']],
])['refs'] ?? [];
$pruefe(isset($k['contact'], $k['used'], $k['free'], $k['f']), 'a contact branch with three firms and the field «Archiviert» is built');

$struktur = get_option(StockService::OPTION);
$struktur['nodes']['contact'] = (int) $k['contact'];
$struktur['fields']['retired'] = (int) $k['f'];
$struktur['nodes']['firm']     = (int) $k['contact'];
update_option(StockService::OPTION, $struktur);
wp_get_ability('taxmod/write-data')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['platz'], 'values' => [(string) $k['lo_k'] => (string) $k['used'], (string) $k['lo_p'] => (string) $k['anna']]]]]);
[$used, $free, $free2] = [(int) $k['used'], (int) $k['free'], (int) $k['free2']];

$seite = static function (array $get): string {
    $_GET = ['page' => ContactsPage::PAGE] + $get;

    return (string) ((new ContactsPage(new StockService()))->render()['main'] ?? '');
};
$zeile = static function (string $html, string $name): string {
    return preg_match('~<tr[^>]*>(?:(?!</tr>).)*>' . preg_quote($name, '~') . '<(?:(?!</tr>).)*</tr>~s', $html, $m) === 1 ? $m[0] : '';
};
$tab = (string) $k['firmen'];

$pruefe((new StockService())->contactUses([$used, $free]) === [$used => 1], 'one record uses «Benutzt», nothing uses «Frei»');

$liste = $seite(['tab' => $tab]);
$pruefe(str_contains($zeile($liste, '__Frei'), 'loeschen-' . $free) && str_contains($zeile($liste, '__Frei'), 'dashicons-trash'), '(a) an unused contact offers «Löschen»');
$pruefe(str_contains($zeile($liste, '__Benutzt'), 'loeschen-' . $used) && str_contains($zeile($liste, '__Benutzt'), 'dashicons-archive'), '(a) a contact in use offers «Archivieren»');
$pruefe(! str_contains($zeile($liste, '__Frei'), 'taxmod-list-toggle'), '(a) a contact no source names has no empty expand button');
$pruefe(str_contains($liste, 'value="loeschen"') && str_contains($liste, 'name="bulk" id="taxmod-stock-contacts-bulk-action"'), '(a) the bulk bar offers «Löschen / Archivieren»');

$done = (new StockService())->deleteOrRetireContacts([$used, $free]);
$s    = new StockService();
$ids  = array_column($s->contacts((int) $k['contact']), 'id');
$pruefe($done['deleted'] === 1 && $done['archived'] === 1 && (int) ($done['answer']['act'] ?? 0) > 0, '(b) one act: the unused one deleted, the used one archived');
$pruefe(! in_array($free, $ids, true) && in_array($used, $ids, true) && isset($s->retiredContacts([$used])[$used]), '(b) «Frei» is gone, «Benutzt» stays and is archived');
$pruefe((int) $s->table('location')->first((int) $r['platz'], (int) $k['lo_k']) === $used, '(b) the record pointing at it keeps it');

$liste = $seite(['tab' => $tab]);
$pruefe(! str_contains($liste, '>__Benutzt<') && str_contains($liste, '>__Frei2<'), '(c) the active list leaves the archived contact out');
$archiv = $seite(['tab' => $tab, 'status' => 'archiviert']);
$pruefe(str_contains($archiv, '>__Benutzt<') && ! str_contains($archiv, '>__Frei2<') && str_contains($zeile($archiv, '__Benutzt'), 'reaktivieren-' . $used), '(c) «Archiviert» shows only it, with «Reaktivieren»');

$baum = (new StockService())->firmTree();
$pruefe(! str_contains(\TaxmodStock\WordPress\Admin\FirmChoice::field('firm', $baum, null), '__Benutzt') && str_contains(\TaxmodStock\WordPress\Admin\FirmChoice::field('firm', $baum, null), '__Frei2'), '(c) the firm chooser leaves the archived contact out');
$pruefe(str_contains(\TaxmodStock\WordPress\Admin\FirmChoice::field('firm', $baum, $used), '__Benutzt'), '(c) … unless it is the one already chosen');

(new StockService())->deleteOrRetireContacts([$used], false);
$pruefe((new StockService())->retiredContacts([$used]) === [] && str_contains($seite(['tab' => $tab]), '>__Benutzt<'), '(d) «Reaktivieren» brings it back');

// Earth 28.12. (47837/87163): a contact in use whose node lacks «Archiviert» — a clear refusal, nothing written, no modeller refusal.
$anna = (int) $k['anna'];
$pruefe(! isset((new StockService())->contactNodesWithRetired()[(int) $k['personen']]) && isset((new StockService())->contactNodesWithRetired()[(int) $k['firmen']]), '(f) only the firms\' node carries «Archiviert»');
try {
    (new StockService())->deleteOrRetireContacts([$anna]);
    $grund = '';
} catch (StockError $e) {
    $grund = $e->reason . ': ' . $e->detail;
}
$pruefe(str_starts_with($grund, 'record_in_use') && str_contains($grund, '#' . $anna), '(f) a used person without the field is refused with its reason (' . $grund . ')');
$pruefe(in_array($anna, array_column((new StockService())->contacts((int) $k['contact']), 'id'), true), '(f) … and nothing was written');
$zeileAnna = $zeile($seite(['tab' => (string) $k['personen']]), '__Anna');
$pruefe(str_contains($zeileAnna, 'disabled') && ! str_contains($zeileAnna, 'loeschen-' . $anna), '(f) its row shows the button greyed, not sendable');

try {
    (new StockService())->deleteOrRetireContacts([(int) $r['platz']]);
    $grund = '';
} catch (StockError $e) {
    $grund = $e->reason;
}
$pruefe($grund !== '', '(e) a record outside the contact branch is refused (' . $grund . ')');

echo $fehler === 0 ? "contact-archive-check: all green\n" : "contact-archive-check: $fehler red\n";
exit($fehler === 0 ? 0 : 1);
