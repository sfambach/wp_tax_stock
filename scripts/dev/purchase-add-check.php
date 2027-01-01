<?php declare(strict_types=1);
/**
 * Einkauf «Position hinzufügen» (Stefan 18.12.2026 «kann hinzufügen auswählen obwohl das material nicht gefunden wird … Material
 * anlegen geht auch nicht»): the dialog's material chooser offers the modeller's «+» (F26b) only to a person who may create a
 * material, its «Hinzufügen» is locked until a material is chosen, and the server refuses a position without material.
 * Stefan 01.01.2027 «anlegen von mat geht nicht»: «+» and the tree's «anlegen» open «Neues Material» (group, designation, part
 * number); the material is made with «Hinzufügen».
 *
 *     php scripts/dev/purchase-add-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller ab 0.2.410 active (WP_ROOT, TAXMOD_ROOT override the paths). Writes only inside the no-write bracket (rolled back).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);
define('WP_ADMIN', true);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\Rights;
use TaxmodStock\WordPress\Admin\PurchasePage;
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\Admin\StockRights;

$bad = 0;
$pruefe = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $bad += $ok ? 0 : 1;
};

Rights::ensureRoles();
$user     = static fn (string $login, string $role): int => (int) wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(), 'role' => $role]);
$purchase = $user('__pa_purchase', 'taxmod_purchase');
$reader   = $user('__pa_reader', 'taxmod_read_only');
$dialog   = static function (int $person): string {
    wp_set_current_user($person);
    $add = new ReflectionMethod(PurchasePage::class, 'addDialog');

    $html = (string) $add->invoke(new PurchasePage(), 4711, 'bedarf');
    // G3 (Stefan 21.12.): the page's scripts are handed to WordPress (PageAssets), not written into the page.
    foreach (wp_scripts()->queue as $handle) {
        $html .= str_starts_with((string) $handle, 'taxmod-stock-') ? implode("\n", (array) wp_scripts()->get_data($handle, 'after')) : '';
    }

    return $html;
};
$picker   = static function (string $html): string {
    $from = (int) strpos($html, 'taxmod-record-pick taxmod-record-remote');

    return substr($html, $from, (int) strpos($html, '>', $from) - $from);
};

$pruefe($purchase > 0 && $reader > 0 && user_can($purchase, StockRights::ofKind('materialanlegen')) && ! user_can($reader, StockRights::ofKind('materialanlegen')),
    'the test persons: Einkauf may create a material, reading may not');

// The reader first: the page's word carriers are drawn once, so the second dialog shows only what is its own.
$read  = $dialog($reader);
$buyer = $dialog($purchase);

$pruefe(str_contains($buyer, 'taxmod-record-browse-create') && str_contains($picker($buyer), 'data-browse-create="'),
    'with «materialanlegen» the chooser offers the «+» of F26b (browse.create)');
$pruefe(str_contains($buyer, 'data-record-create="'), 'the page carries where the tree dialog creates the record');
$pruefe(! str_contains($read, 'taxmod-record-browse-create') && ! str_contains($picker($read), 'data-browse-create'),
    'without «materialanlegen» no «+» and no browse.create');

foreach (['Einkauf' => $buyer, 'reading' => $read] as $who => $html) {
    $wrap   = strpos($html, 'class="taxmod-stock-needs-material"');
    $choice = strpos($html, 'name="thing"');
    $pruefe($wrap !== false && $choice !== false && $wrap < $choice && str_contains($html, 'name="op" value="add"'),
        "{$who}: «Hinzufügen» stands in a form whose material chooser is wrapped in taxmod-stock-needs-material");
}

$pruefe(str_contains($buyer . $read, '.taxmod-stock-needs-material') && str_contains($buyer . $read, 'b.disabled=!ok') && str_contains($buyer . $read, 'var ok=(r&&r.value)||g'),
    'the page\'s script locks the submit buttons of that form until a material (or the mask\'s group) is chosen');

// Stefan 01.01.2027 «anlegen von mat geht nicht»: the modeller's create in the tree refuses every group that composes its
// designation — the «+» and the tree's «anlegen» open the page's «Neues Material» instead (mask, as in receipt, set and count).
$pruefe(str_contains($picker($buyer), 'data-browse-mask="taxmod-stock-new-add-4711"') && str_contains($picker($buyer), 'data-browse-mask-name="newname"'),
    'Einkauf: the chooser\'s «+» opens the mask «Neues Material» (data-browse-mask)');
$pruefe(str_contains($buyer, 'id="taxmod-stock-new-add-4711"') && str_contains($buyer, 'name="newgroup"') && str_contains($buyer, 'name="newname"') && str_contains($buyer, 'name="newpart"'),
    'Einkauf: the mask asks group, designation and part number or shop link');
$pruefe(strpos($buyer, 'id="taxmod-stock-new-add-4711"') > strpos($buyer, 'name="op" value="add"') && strpos($buyer, 'id="taxmod-stock-new-add-4711"') < strpos($buyer, '</form>'),
    'Einkauf: the mask stands in the same form, beside the dialog (not nested in it)');
$pruefe(str_contains($buyer, 'data-new-group="newgroup"'), 'Einkauf: the required chooser counts the mask\'s group as a choice');
$pruefe(! str_contains($read, 'taxmod-stock-new-add-4711"') || ! str_contains($read, 'name="newgroup"'), 'reading: no mask');

// The server's side: «add» without a material is refused before anything is written — the real handler, its redirect caught.
final class PurchaseAddRedirect extends RuntimeException
{
}

wp_set_current_user($purchase);
$notice = StockPage::NOTICE . $purchase;
delete_transient($notice);
$_POST = $_REQUEST = ['action' => PurchasePage::ACTION, '_wpnonce' => wp_create_nonce(PurchasePage::ACTION), 'op' => 'add', 'tab' => 'bedarf', 'order' => '4711', 'thing' => '', 'quantity' => '10'];
add_filter('wp_redirect', static function (string $to): never {
    throw new PurchaseAddRedirect($to);
}, 1);
$went = '';

try {
    (new PurchasePage())->handle();
} catch (PurchaseAddRedirect $redirect) {
    $went = $redirect->getMessage();
}

$said = get_transient($notice);
$pruefe($went !== '' && is_array($said) && ($said['type'] ?? '') === 'error',
    'the server refuses «add» without a material: an error notice, back to the demand (' . ($went === '' ? 'no redirect' : 'redirect') . ')');
$pruefe(str_contains($went, 'bedarf=4711'), 'the refusal comes back to the demand it was pressed on');
$_POST = $_REQUEST = [];

// Stefan 01.01.2027 («material gibts aber nicht … suchfeld und dann material aus daten erstellen», Prüftor PR-9): the real handler
// — «add» with the mask's group and a part number; a fake shop answers. The material gets the maker number and its source, the
// position is added and the page opens that position's quotes, searched by the number. Rolled back by the no-write bracket.
wp_set_current_user(1);
$stock = new \TaxmodStock\WordPress\StockService();
$s     = $stock->structure();
$under = (int) ($stock->materialRoots()[0] ?? 0);
$made  = $under > 0 ? (array) wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'create_node', 'ref' => 'g', 'name' => '__pa group', 'parent' => $under]]]) : [];
$group = (int) ($made['refs']['g'] ?? 0);
$stock = new \TaxmodStock\WordPress\StockService();
// As material-from-part-check: without a group of its own, the first group that composes no designation.
$group = isset($stock->tree()[$group]) ? $group : (int) (array_keys(array_filter($stock->tree(), static fn ($row, $id): bool => ! $stock->labelComposedAt((int) $id), ARRAY_FILTER_USE_BOTH))[0] ?? 0);
$firms = array_replace([], ...array_values($stock->firms()));
$firm  = (string) (reset($firms) ?: 'Probe shop');
add_filter('taxmod_supplier_offers', static function (array $answer, string $term) use ($firm): array {
    if ($term === 'IRM-20-5') {
        $answer['list'][] = ['merchant' => $firm, 'number' => 'IRM-20-5', 'maker' => 'MEAN WELL', 'maker_number' => 'IRM-20-5', 'description' => '__pa Converter AC/DC 20 W 5 V', 'price' => '8.93', 'currency' => 'EUR'];
    }

    return $answer;
}, 10, 2);
$seedThing = $group > 0 ? $stock->createThing('__pa seed', $group) : 0;
$demandAnswer = $seedThing > 0 ? $stock->addToDemand([$seedThing => '1'], null, '__pa demand') : [];
$demand = (int) (array_values(array_filter((array) ($demandAnswer['refs'] ?? []), static fn (mixed $id, mixed $ref): bool => str_starts_with((string) $ref, 'b'), ARRAY_FILTER_USE_BOTH))[0] ?? 0);
$pruefe($group > 0 && $demand > 0, 'the test group and demand stand (group ' . $group . ', demand ' . $demand . ')', (string) wp_json_encode(['made' => $made, 'seed' => $seedThing, 'demand' => $demandAnswer['refs'] ?? null]));

wp_set_current_user($purchase);
$_POST = $_REQUEST = ['action' => PurchasePage::ACTION, '_wpnonce' => wp_create_nonce(PurchasePage::ACTION), 'op' => 'add', 'tab' => 'bedarf', 'order' => (string) $demand,
    'thing' => '', 'quantity' => '10', 'newgroup' => (string) $group, 'newname' => '', 'newpart' => ' IRM-20-5 '];
$went = '';

try {
    (new PurchasePage())->handle();
} catch (PurchaseAddRedirect $redirect) {
    $went = $redirect->getMessage();
}

$_POST = $_REQUEST = [];
parse_str((string) parse_url($went, PHP_URL_QUERY), $query);
$stock = new \TaxmodStock\WordPress\StockService();
$line  = (int) ($query['purchase'] ?? 0);
$new   = (int) ($stock->table('purchase')->first($line, $s->field('purchase_model')) ?? 0);
$pruefe(($query['tab'] ?? '') === 'angebote' && (int) ($query['order'] ?? 0) === $demand && ($query['q'] ?? '') === 'IRM-20-5' && ! empty($query['suchen']),
    'after «add» from a part number the quotes open, searched by the number (' . $went . ')');
$pruefe($line > 0 && in_array((string) $line, $stock->table('order')->all($demand, $s->field('order_lines')), true) && $new > 0 && $new !== $seedThing,
    'purchase= is the new position of the demand, its material the one just made');

if ($new > 0 && $s->hasField('thing_aliases')) {
    $aliases = $stock->fieldWords([$new], ['thing_aliases'])['thing_aliases'] ?? [];
    $pruefe(in_array('IRM-20-5', $aliases, true), 'the new material carries the maker number', (string) wp_json_encode($aliases));
}

if ($new > 0 && $s->hasNode('source') && $s->hasField('lager_sources')) {
    $rows = $stock->sourcesOf($stock->lagerRecordOf($new));
    $pruefe(count($rows) === 1 && $rows[0]->number === 'IRM-20-5', 'the shop and its number are the new material\'s first source of supply');
}

wp_set_current_user(0);
echo $bad === 0 ? "purchase-add-check: green\n" : "purchase-add-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
