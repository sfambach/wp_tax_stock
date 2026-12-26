<?php declare(strict_types=1);

/**
 * Plan 2.0 N7 (D-1833) against a local WordPress: Logistik › Kontakte shows a contact's partner roles once the structure names the
 * field «Rollen» (contact_roles), in the order of the choice list, and the search finds a role; without the field the list is as before.
 *
 *     php scripts/dev/contact-roles-check.php [path/to/wordpress]
 *
 * Builds its own small structure and contact branch; uses the modeller's no-write bracket: nothing survives the run.
 * Needs the Taxonomy Modeller active (WP_ROOT, TAXMOD_ROOT override the paths).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\Admin\ContactsPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$kind = 'aggregation';
require __DIR__ . '/lib/struktur.php';

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

$ast = $apply([
    ['op' => 'create_node', 'ref' => 'contact', 'name' => '__Kontakte', 'parent' => 402],
    ['op' => 'create_node', 'ref' => 'firmen', 'name' => '__Firmen', 'parent' => '@contact'],
    ['op' => 'create_node', 'ref' => 'rollen', 'name' => '__Partnerrollen', 'parent' => 410, 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'lief', 'name' => '__Lieferant', 'parent' => '@rollen', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'herst', 'name' => '__Hersteller', 'parent' => '@rollen', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'kunde', 'name' => '__Kunde', 'parent' => '@rollen', 'class' => 'Constant'],
    $field('f_rollen', '@contact', '__Rollen', '@rollen', 'aggregation', '0..*'),
    // Chosen in the other order: the column follows the list, not the order of choosing.
    ['op' => 'create_record', 'ref' => 'acme', 'node' => '@firmen', 'values' => [(string) $r['label'] => '__Acme', '@f_rollen' => ['@herst', '@lief']]],
    ['op' => 'create_record', 'ref' => 'beta', 'node' => '@firmen', 'values' => [(string) $r['label'] => '__Beta']],
]);
$k = $ast['refs'] ?? [];
$pruefe(isset($k['contact'], $k['f_rollen'], $k['acme'], $k['beta']), 'a contact branch with the field «Rollen» and two firms is built');

$struktur['nodes']['contact'] = (int) $k['contact'];
unset($struktur['fields']['contact_roles']);
update_option(StockService::OPTION, $struktur);

$seite = static function (array $get): string {
    $_GET = ['page' => ContactsPage::PAGE] + $get;

    return (string) ((new ContactsPage(new StockService()))->render()['main'] ?? '');
};
$zeile = static function (string $html, string $name): string {
    return preg_match('~<tr[^>]*>(?:(?!</tr>).)*' . preg_quote($name, '~') . '(?:(?!</tr>).)*</tr>~s', $html, $m) === 1 ? $m[0] : '';
};
$tab   = (string) $k['firmen'];
$spalte = esc_html__('Roles', 'taxmod-stock');

// (a) Without contact_roles: no column, the search's hint as before.
$ohne = $seite(['tab' => $tab]);
$pruefe(str_contains($ohne, '__Acme') && str_contains($ohne, '__Beta'), '(a) the list shows both firms');
$pruefe(! str_contains($ohne, '>' . $spalte . '<'), '(a) without contact_roles there is no column «Rollen»');
$pruefe(str_contains($ohne, esc_attr__('Name, group, number …', 'taxmod-stock')) && ! str_contains($ohne, esc_attr__('Name, group, role, number …', 'taxmod-stock')), '(a) the search hint is the old one');
$pruefe(! str_contains($zeile($ohne, '__Acme'), '__Lieferant'), '(a) no role text in the row');

$struktur['fields']['contact_roles'] = (int) $k['f_rollen'];
update_option(StockService::OPTION, $struktur);

// (b) With the field: «Lieferant, Hersteller» in the order of the list.
$mit = $seite(['tab' => $tab]);
$pruefe(str_contains($mit, '>' . $spalte . '<'), '(b) with contact_roles the column «Rollen» is there');
$pruefe(str_contains($zeile($mit, '__Acme'), '__Lieferant, __Hersteller'), '(b) Acme shows «Lieferant, Hersteller» in the order of the list');
$pruefe(str_contains($mit, esc_attr__('Name, group, role, number …', 'taxmod-stock')), '(b) the search hint names the role');

// (c) The search finds a role; a contact without one shows «—».
$beta = $zeile($mit, '__Beta');
$pruefe($beta !== '' && str_contains($beta, '—') && ! str_contains($beta, '__Lieferant'), '(c) Beta without a role shows «—»');
$gesucht = $seite(['tab' => $tab, 's' => '__Hersteller']);
$pruefe(str_contains($gesucht, '__Acme') && ! str_contains($gesucht, '__Beta'), '(c) the search «Hersteller» finds Acme only');

echo $fehler === 0 ? "\nAll checks passed.\n" : "\n{$fehler} check(s) failed.\n";
exit($fehler === 0 ? 0 : 1);
