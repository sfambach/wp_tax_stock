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
// Earth r103 (F37): the mask asks the name parts of a group with a naming rule (loaded for the chosen group), its own maker
// script comes along (Einkauf draws no StockPage::script()), and «anlegen» after a group takes that group into the mask.
$pruefe(str_contains($buyer, 'data-parts="1"') && str_contains($buyer, 'data-name-field="newname"') && str_contains($buyer, 'Namensteile'),
    'Earth r103: the mask has the row «Namensteile» for the chosen group');
$pruefe(str_contains($buyer, 'window.taxmodStockMakers=makers') && str_contains($buyer, '"&parts=1"') && str_contains($buyer, 'lr.hidden=c'),
    'Earth r103: the maker script is on the page, asks the name parts and hides the designation where the group composes it');
$pruefe(str_contains($buyer, '.taxmod-browse-node.is-active') && str_contains($buyer, 'input[name="newgroup"][value="'),
    'Earth r103: the group marked in the tree is taken into the mask');
$typed = (new ReflectionMethod(StockPage::class, 'typedLine'))->invoke(null, "Spannungsregler 230V <-> 5V ↔ 3,3V\n<b>x</b>");
$pruefe($typed === 'Spannungsregler 230V <-> 5V ↔ 3,3V x', 'Earth r103: the typed designation keeps «<->» and «↔», drops tags and line breaks', $typed);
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
// Earth r110: a group of its own, really made (dry_run stated from modeller 1.9.17) — it need not carry every field of the seed's groups.
$made  = $under > 0 ? (array) wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'create_node', 'ref' => 'g', 'name' => '__pa group', 'parent' => (string) $under]]]
    + (version_compare(\Taxmod\WordPress\Plugin::VERSION, '1.9.17', '>=') ? ['dry_run' => false] : [])) : [];
$group = (int) ($made['refs']['g'] ?? 0);
$stock = new \TaxmodStock\WordPress\StockService();
// As material-from-part-check: without a group of its own, the first group that composes no designation.
$group = isset($stock->tree()[$group]) ? $group : (int) (array_keys(array_filter($stock->tree(), static fn ($row, $id): bool => ! $stock->labelComposedAt((int) $id), ARRAY_FILTER_USE_BOTH))[0] ?? 0);
$firms = array_replace([], ...array_values($stock->firms()));
$firm  = (string) (reset($firms) ?: 'Probe shop');
$firmId = (int) (array_key_first($firms) ?? 0);
add_filter('taxmod_supplier_offers', static function (array $answer, string $term) use ($firm, $firmId): array {
    if ($term === 'IRM-20-5') {
        // Stefan 01.01.2027 («nur den Shop auswählen»): another shop answers first — the chosen shop's offer must win.
        $answer['list'][] = $firmId < 1 ? null : ['merchant' => '__pa Mouser', 'datasheet' => 'https://example.org/__pa-irm-20-5.pdf', 'number' => 'OT-IRM-20-5', 'maker' => 'MEAN WELL', 'maker_number' => 'IRM-20-5', 'description' => '__pa other', 'price' => '9.99', 'currency' => 'EUR', 'breaks' => [[1, '9.99']]];
        $answer['list']   = array_values(array_filter($answer['list']));
        $answer['list'][] = ['merchant' => $firm, 'number' => 'IRM-20-5', 'maker' => 'MEAN WELL', 'maker_number' => 'IRM-20-5', 'description' => '__pa Converter AC/DC 20 W 5 V', 'price' => '8.93', 'currency' => 'EUR', 'breaks' => [[1, '8.93']]];
    }

    return $answer;
}, 10, 2);
$seedThing = $group > 0 ? $stock->createThing('__pa seed', $group) : 0;
$demandAnswer = $seedThing > 0 ? $stock->addToDemand([$seedThing => '1'], null, '__pa demand') : [];
$demand = (int) (array_values(array_filter((array) ($demandAnswer['refs'] ?? []), static fn (mixed $id, mixed $ref): bool => str_starts_with((string) $ref, 'b'), ARRAY_FILTER_USE_BOTH))[0] ?? 0);
$pruefe($group > 0 && $demand > 0, 'the test group and demand stand (group ' . $group . ', demand ' . $demand . ')', (string) wp_json_encode(['made' => $made, 'seed' => $seedThing, 'demand' => $demandAnswer['refs'] ?? null]));

wp_set_current_user($purchase);
$_POST = $_REQUEST = ['action' => PurchasePage::ACTION, '_wpnonce' => wp_create_nonce(PurchasePage::ACTION), 'op' => 'add', 'tab' => 'bedarf', 'order' => (string) $demand,
    'thing' => '', 'quantity' => '10', 'newgroup' => (string) $group, 'newname' => '', 'newpart' => ' IRM-20-5 ', 'newpartshop' => (string) $firmId];
$went = '';

try {
    (new PurchasePage())->handle();
} catch (PurchaseAddRedirect $redirect) {
    $went = $redirect->getMessage();
}

$_POST = $_REQUEST = [];
$saidPart = get_transient($notice);
parse_str((string) parse_url($went, PHP_URL_QUERY), $query);
$stock = new \TaxmodStock\WordPress\StockService();
$line  = (int) ($query['purchase'] ?? 0);
$new   = (int) ($stock->table('purchase')->first($line, $s->field('purchase_model')) ?? 0);
$pruefe(($query['tab'] ?? '') === 'angebote' && (int) ($query['order'] ?? 0) === $demand && ($query['q'] ?? '') === 'IRM-20-5' && ! empty($query['suchen']),
    'after «add» from a part number the quotes open, searched by the number (' . $went . ')');
$pruefe($line > 0 && in_array((string) $line, $stock->table('order')->all($demand, $s->field('order_lines')), true) && $new > 0 && $new !== $seedThing,
    'purchase= is the new position of the demand, its material the one just made');

// Earth r110: a group of its own may lack «Alternative Bezeichnungen» — then no alias, but number and source still, and no
// refusal swallowed: a refusal would stand as a warning.
$groupFields = (array) (new ReflectionMethod($stock, 'modelFields'))->invoke($stock, $group);
$hasAliases  = $s->hasField('thing_aliases') && isset($groupFields[$s->field('thing_aliases')]);
// Prüftor r124: a price left out is named in its own sentence — without a firm (the CI seed) that is expected, not a refusal.
$refusedText = is_array($saidPart) ? (string) preg_replace('/(The shop\'s price was not written|Der Preis des Shops wurde nicht geschrieben):[^.]*/u', '', (string) ($saidPart['text'] ?? '')) : '';
$pruefe($firmId > 0 || ! is_array($saidPart) || str_contains((string) ($saidPart['text'] ?? ''), 'keine Firma') || str_contains((string) ($saidPart['text'] ?? ''), 'no firm'),
    'Prüftor r124: without a firm the notice says why the price is missing', (string) wp_json_encode($saidPart));
$pruefe(! str_contains($refusedText, 'not written') && ! str_contains($refusedText, 'nicht geschrieben'),
    'Earth r110: nothing of the part number was refused (' . ($hasAliases ? 'group with' : 'group without') . ' «Alternative Bezeichnungen»)', (string) wp_json_encode($saidPart));

// Prüftor 01.01.: the notice names what really went missing — in words, no reason code; without the field, where the maker number went.
$partText = is_array($saidPart) ? (string) ($saidPart['text'] ?? '') : '';
$pruefe(! str_contains($partText, 'model_refused'), 'the part notice carries no reason code («model_refused:»)', $partText);

if ($new > 0 && ! $hasAliases) {
    $pruefe(str_contains($partText, 'IRM-20-5') && (str_contains($partText, 'Alternative') || str_contains($partText, 'alternative')),
        'a group without «Alternative Bezeichnungen» says the maker number is not kept at the material', $partText);
}

if ($new > 0 && $hasAliases) {
    $aliases = $stock->fieldWords([$new], ['thing_aliases'])['thing_aliases'] ?? [];
    $pruefe(in_array('IRM-20-5', $aliases, true), 'the new material carries the maker number', (string) wp_json_encode($aliases));
}


if ($new > 0 && $s->hasNode('source') && $s->hasField('lager_sources')) {
    $rows = $stock->sourcesOf($stock->lagerRecordOf($new));
    $pruefe(count($rows) === 1 && $rows[0]->number === 'IRM-20-5', 'the shop and its number are the new material\'s first source of supply');

    if ($firmId > 0) {
        $pruefe(count($rows) === 1 && $rows[0]->firm === $firmId, 'Stefan 01.01.2027: the shop chosen in the mask is the source\'s firm', (string) wp_json_encode($rows));
        if ($s->hasField('source_price')) {
            $prices = $stock->storedPrices([$new])[$new] ?? [];
            $pruefe($prices !== [] && abs((float) $prices[0]['price'] - 8.93) < 0.001, 'Stefan 01.01.2027: the chosen shop\'s first price stays at the new source', (string) wp_json_encode($prices));
        } else {
            // Earth r126: the live «Bezugsquelle» has no price field — the notice says so instead of a price.
            $pruefe(str_contains($partText, 'kein Preisfeld') || str_contains($partText, 'no price field'), 'Earth r126: without a price field at the source the notice names it', $partText);
        }
    }
}

// Stefan 01.01.2027 («Shop auswählen … Artikelnummer … einfüllen, und der Benutzer kann es nochmal anpassen»): the mask's shop
// select and button, the chosen shop's offer, and the values read from a shop's text by the unit catalogue.
$pruefe(str_contains($buyer, 'name="newpartshop"') && str_contains($buyer, 'taxmod-stock-shop-fill'), 'the mask asks for the shop and offers «Take from shop»');
// Stefan 01.01.2027 20:01 («Shop Selector ist nicht mit Suche, ist nicht diese Baumansicht»): the shared record chooser, no own select.
// Earth r134: no lookahead loop over the page (JIT stack limit) — the nearest chooser before the field, by position.
$shopAt   = strpos($buyer, 'name="newpartshop"');
$shopPick = $shopAt === false ? false : strrpos(substr($buyer, 0, $shopAt), 'taxmod-record-pick');
$pruefe(! str_contains($buyer, '<select name="newpartshop"') && $shopPick !== false && ! str_contains(substr($buyer, $shopPick, $shopAt - $shopPick), '</form>'),
    'Stefan 01.01.2027: the shop is chosen in the shared record chooser (search and tree), not a plain select');
$fillCode = (string) implode('', (array) ($GLOBALS['wp_scripts']->registered['taxmod-stock-shop-fill']->extra['after'] ?? []));
$pruefe(str_contains($fillCode, StockPage::SHOP_FILL) && str_contains($fillCode, 'a.inner'), 'the fill script asks the shop and fills unit values', substr($fillCode, 0, 300));
// Prüftor r124: a text part (Typ) has no key of the field catalogue yet — it stays empty and the note names it; no guess by name.
$pruefe(str_contains($fillCode, 'taxmod-record-hit') && str_contains($fillCode, 'a.missing') && ! str_contains($fillCode, 'a.texts'),
    'Prüftor r124: the fill script picks the manufacturer and names what stays empty', substr($fillCode, 0, 300));

if ($firmId > 0) {
    $offer = $stock->partOffer('IRM-20-5', $firmId);
    $pruefe(($offer['merchant'] ?? '') === $firm && ($offer['number'] ?? '') === 'IRM-20-5', 'with a shop chosen only its offer counts', (string) wp_json_encode($offer));
    $pruefe(($offer['datasheet'] ?? '') === 'https://example.org/__pa-irm-20-5.pdf',
        'Stefan 01.01.2027: the datasheet another shop has for the same maker number comes along', (string) wp_json_encode($offer));
}

$catalogue = $stock->unitCatalogue();
$symbolOf  = static fn (array $list, string $symbol): int => (int) (array_keys(array_filter($list, static fn (array $x): bool => trim((string) $x['symbol']) === $symbol))[0] ?? 0);
$farad     = 0;

foreach ($catalogue['quantities'] as $quantity) {
    $farad = $farad ?: $symbolOf($quantity['units'], 'F');
}

$nano = $symbolOf($catalogue['prefixes'], 'n');

if ($farad > 0 && $nano > 0) {
    $textRead = $stock->valuesInText('Capacitor: ceramic; MLCC; 47nF; 50V; X7R; ±10%; 1206');
    $pruefe(($textRead[0]['amount'] ?? '') === '47' && ($textRead[0]['prefix'] ?? 0) === $nano && ($textRead[0]['unit'] ?? 0) === $farad,
        'a shop text «47nF» is read as 47, nano, farad of the unit catalogue', (string) wp_json_encode($textRead));
} else {
    echo "  skip: the unit catalogue has no farad or nano (F {$farad}, n {$nano})\n";
}

// Earth r103: in a group with a naming rule the material is named by its parts — never «#97978». The real handler, rolled back.
wp_set_current_user(1);
$stock    = new \TaxmodStock\WordPress\StockService();
$s        = $stock->structure();

// A group with a naming rule of the check's own, as fahrplan-1-0-check builds it (F37) — a text field «Wert» and a unit value.
// Earth r105: also where the seed's group asks no manufacturer — the check must see the manufacturer reach the material.
// Stefan 01.01.2027 (47 nF · 1206 not made): always a group of the check's own, with a unit value among its parts as «Kapazität»
// — under the first material root (Earth r113: tree()[0] is 402, locked for new groups).
$unitValue = class_exists(\Taxmod\WordPress\Persistence\UnitScaffold::class) ? (int) \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId() : 0;
// The CI seed names no material root: there the first group of things.
$under    = (int) ($stock->materialRoots()[0] ?? array_keys($stock->tree())[0] ?? 0);
$stated   = version_compare(\Taxmod\WordPress\Plugin::VERSION, '1.9.17', '>=') ? ['dry_run' => false] : [];
$madeRule = $under > 0 ? wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'g', 'name' => '__pa Regler', 'parent' => (string) $under],
    ['op' => 'add_field', 'ref' => 'wert', 'node' => '@g', 'name' => '__pa Wert', 'target' => 1175, 'kind' => 'composition', 'multiplicity' => '0..1'],
    // Earth r105: and a manufacturer, a record field — the mask must bring it into the material, and a word there is a message.
    ...($s->hasNode('manufacturer') ? [['op' => 'add_field', 'ref' => 'hst', 'node' => '@g', 'name' => '__pa Hersteller', 'target' => $s->node('manufacturer'), 'kind' => 'aggregation', 'multiplicity' => '0..1']] : []),
    ['op' => 'add_field', 'ref' => 'kap', 'node' => '@g', 'name' => '__pa Kapazität', 'target' => $unitValue > 0 ? $unitValue : 4232, 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'set_list', 'node' => '@g', 'field' => (string) $s->field('label'), 'attribute' => 'summary_fields', 'members' => ['@wert', '@kap']],
]] + $stated) : null;
$stock    = new \TaxmodStock\WordPress\StockService();
$composed = (int) (is_array($madeRule) ? ($madeRule['refs']['g'] ?? 0) : 0);
$controls = $composed > 0 ? $stock->namePartControls($composed, '__probe') : '';

$pruefe($composed > 0 && $controls !== '', 'Earth r103: a group with a naming rule and its name parts to test with (' . $composed . ')',
    (string) wp_json_encode(is_wp_error($madeRule) ? $madeRule->get_error_message() : $madeRule));

if ($composed > 0 && $controls !== '') {
    $seed      = array_values(array_filter(array_keys($stock->tree()), static fn ($n): bool => ! $stock->labelComposedAt((int) $n)))[0] ?? 0;
    $seedThing = $seed > 0 ? $stock->createThing('__pa seed', (int) $seed) : 0;
    $answer    = $seedThing > 0 ? $stock->addToDemand([$seedThing => '1'], null, '__pa demand') : [];
    $demand    = (int) (array_values(array_filter((array) ($answer['refs'] ?? []), static fn (mixed $id, mixed $ref): bool => str_starts_with((string) $ref, 'b'), ARRAY_FILTER_USE_BOTH))[0] ?? 0);
    $key       = 'add-' . $demand;

    // Earth r105: the names come from what the page draws and the maker answers — not from the reader's own key. #922 posted
    // «newfields_add-N» itself and stayed green while the real fields came as «newfields_addN» and were never read.
    wp_set_current_user($purchase);
    $mask   = (new StockPage($stock))->newThingMask($key);
    $drawn  = preg_match('/<span class="taxmod-stock-maker" data-parts="1"[^>]*data-prefix="([^"]*)"/', $mask, $m) === 1 ? html_entity_decode($m[1]) : '';
    $prefix = StockPage::fieldPrefix($drawn);
    $pruefe($prefix !== '' && $prefix === $drawn && $prefix === StockPage::maskFields($key),
        'Earth r105: the mask, the maker and the reader use one field prefix (' . $drawn . ' → ' . $prefix . ')', $drawn);

    $controls = $stock->namePartControls($composed, $prefix) . $stock->manufacturerControl($composed, $prefix);

    // What the modeller draws, filled with values of its type: a choice or a record its first offer, a plain text a word; a field
    // whose type the check cannot fill stays empty (Earth r105: a word in «Bauform», a record field, was a white page).
    $values = [];
    $q      = preg_quote($prefix, '/');
    preg_match_all('/<(input|select)\b([^>]*)name="' . $q . '\[(\d+)\]([^"]*)"([^>]*)>(.*?)(?:<\/select>|(?=<))/s', $controls, $found, PREG_SET_ORDER);

    foreach ($found as [, $tag, $before, $relation, $rest, $after, $inner]) {
        $attributes = $before . ' ' . $after;
        $type       = preg_match('/\btype="([^"]+)"/', $attributes, $t) === 1 ? strtolower($t[1]) : 'text';
        $value      = preg_match('/\bvalue="([^"]*)"/', $attributes, $v) === 1 ? html_entity_decode($v[1]) : '';

        if (isset($values[$relation]) || $rest !== '') {
            continue;
        }

        if ($tag === 'select') {
            preg_match_all('/<option[^>]*value="([^"]+)"/', $inner, $offers);
            $values[$relation] = (string) (array_values(array_filter($offers[1], static fn (string $o): bool => ctype_digit($o)))[0] ?? $offers[1][0] ?? '');
        } elseif (($type === 'radio' || $type === 'checkbox') && ctype_digit($value)) {
            $values[$relation] = $value;
        } elseif ($type === 'text' && ! str_contains($attributes, 'inputmode')) {
            $values[$relation] = '__pa ' . $relation;
        }
    }

    $values = array_filter($values, static fn (string $v): bool => $v !== '');
    $maker  = $stock->manufacturerField($composed);

    // Prüftor r124: the shop's «MEAN WELL» is the register's «Mean Well» — the fill answer names the record and the group's field.
    if ($maker > 0 && $s->hasNode('manufacturer')) {
        foreach (array_keys((array) (new ReflectionMethod($stock, 'modelTree'))->invoke($stock, $s->node('manufacturer'))) as $makerNode) {
            $probeMaker = $stock->tableOf((int) $makerNode)->ids()[0] ?? 0;
            $probeWord  = $probeMaker > 0 ? trim((string) ($stock->tableOf((int) $makerNode)->first($probeMaker, $s->field('label')) ?? '')) : '';

            if ($probeWord !== '') {
                $picked = $stock->manufacturerPick(mb_strtoupper($probeWord), $composed);
                $pruefe(($picked['id'] ?? 0) === $probeMaker && ($picked['field'] ?? 0) === $maker,
                    'Prüftor r124: a manufacturer in capitals is found in the register, for the group\'s field', (string) wp_json_encode([$probeWord, $picked]));
                break;
            }
        }
    }

    // Earth r118: the manufacturer chooser is a remote search (no options drawn) — the check takes a manufacturer of the register
    // as the search would offer it, and posts it under the drawn field name like the page.
    if ($maker > 0 && ! isset($values[(string) $maker]) && $s->hasNode('manufacturer') && str_contains($controls, $prefix . '[' . $maker . ']')) {
        foreach (array_keys((array) (new ReflectionMethod($stock, 'modelTree'))->invoke($stock, $s->node('manufacturer'))) as $makerNode) {
            $firstMaker = $stock->tableOf((int) $makerNode)->ids()[0] ?? 0;

            if ($firstMaker > 0) {
                $values[(string) $maker] = (string) $firstMaker;
                break;
            }
        }
    }

    // Stefan 01.01.2027: a part drawn one level deeper (a unit value: «47» and its unit) is posted as the page posts it — every
    // control of the parts filled by its type, the names as drawn, read back like PHP reads a form.
    $pairs = [];

    foreach ($found as [, $tag, $before, $relation, $rest, $after, $inner]) {
        $attributes = $before . ' ' . $after;
        $type       = preg_match('/\btype="([^"]+)"/', $attributes, $t) === 1 ? strtolower($t[1]) : 'text';
        $field      = $prefix . '[' . $relation . ']' . html_entity_decode($rest);

        if ($rest === '' || $type === 'hidden' || isset($pairs[$field])) {
            continue;
        }

        if ($tag === 'select') {
            preg_match_all('/<option[^>]*value="([^"]+)"/', $inner, $offers);
            $pairs[$field] = (string) ($offers[1][0] ?? '');
        } elseif ($type === 'text' || $type === 'number') {
            $pairs[$field] = '47';
        }
    }

    parse_str(http_build_query(array_filter($pairs, static fn (string $v): bool => $v !== '')), $deep);
    $posted = array_replace_recursive($values, (array) ($deep[$prefix] ?? []));

    // Refused without any part: no nameless material.
    $before = count((new \TaxmodStock\WordPress\StockService())->table('order')->all($demand, $s->field('order_lines')));
    $_POST = $_REQUEST = ['action' => PurchasePage::ACTION, '_wpnonce' => wp_create_nonce(PurchasePage::ACTION), 'op' => 'add', 'tab' => 'bedarf', 'order' => (string) $demand,
        'thing' => '', 'quantity' => '2', 'newgroup' => (string) $composed, 'newname' => 'ignored'];
    delete_transient($notice);

    $went = '';

    try {
        (new PurchasePage())->handle();
    } catch (PurchaseAddRedirect $redirect) {
        $went = $redirect->getMessage();
    }

    $stock = new \TaxmodStock\WordPress\StockService();
    $said  = get_transient($notice);
    $after = count($stock->table('order')->all($demand, $s->field('order_lines')));
    $pruefe($demand > 0 && is_array($said) && ($said['type'] ?? '') === 'error' && $after === $before,
        'Earth r103: a group with a naming rule and no name part filled is refused — no material «#…»', (string) wp_json_encode(['demand' => $demand, 'said' => $said, 'went' => $went, 'before' => $before, 'after' => $after]));

    // A word in a field that holds records is a message, not a white page (CD-10, D-1254).
    $record = array_key_first(array_filter($values, 'ctype_digit'));

    if ($record !== null) {
        $_POST = $_REQUEST = ['action' => PurchasePage::ACTION, '_wpnonce' => wp_create_nonce(PurchasePage::ACTION), 'op' => 'add', 'tab' => 'bedarf', 'order' => (string) $demand,
            'thing' => '', 'quantity' => '2', 'newgroup' => (string) $composed, 'newname' => 'ignored', $prefix => [$record => 'kein Satz']];
        delete_transient($notice);
        $fatal = '';

        try {
            (new PurchasePage())->handle();
        } catch (PurchaseAddRedirect $redirect) {
        } catch (\Throwable $e) {
            $fatal = get_class($e) . ': ' . $e->getMessage();
        }

        $said = get_transient($notice);
        $pruefe($fatal === '' && is_array($said) && ($said['type'] ?? '') === 'error', 'Earth r105: a word in a record field of the mask is a message, not a white page',
            (string) wp_json_encode(['fatal' => $fatal, 'said' => $said, 'relation' => $record]));
    }

    $_POST = $_REQUEST = ['action' => PurchasePage::ACTION, '_wpnonce' => wp_create_nonce(PurchasePage::ACTION), 'op' => 'add', 'tab' => 'bedarf', 'order' => (string) $demand,
        'thing' => '', 'quantity' => '2', 'newgroup' => (string) $composed, 'newname' => 'ignored', $prefix => $posted];
    delete_transient($notice);

    try {
        (new PurchasePage())->handle();
    } catch (PurchaseAddRedirect $redirect) {
    }

    $_POST = $_REQUEST = [];
    $stock = new \TaxmodStock\WordPress\StockService();
    $lines = $stock->table('order')->all($demand, $s->field('order_lines'));
    $new   = 0;

    foreach ($lines as $line) {
        $thing = (int) ($stock->table('purchase')->first((int) $line, $s->field('purchase_model')) ?? 0);
        $new   = $thing !== $seedThing && $thing > 0 ? $thing : $new;
    }

    $label = $new > 0 ? (string) ($stock->recordLabels([$new])[$new] ?? '') : '';
    $words = array_filter($values, static fn (string $v): bool => str_starts_with($v, '__pa '));
    $pruefe($new > 0 && trim($label) !== '' && ! str_starts_with($label, '#') && ! str_contains($label, 'ignored')
        && array_filter($words, static fn (string $w): bool => ! str_contains($label, $w)) === [],
        'Earth r103/r105: with its name parts the material in a group with a naming rule is named by them (' . $label . ')',
        (string) wp_json_encode(['group' => $composed, 'values' => $posted, 'new' => $new, 'said' => get_transient($notice)]));
    $pruefe($pairs === [] || str_contains($label, '47'), 'Stefan 01.01.2027: a unit value among the name parts («47 nF») reaches the material and its name (' . $label . ')',
        (string) wp_json_encode(['pairs' => $pairs, 'said' => get_transient($notice)]));
    $pruefe($madeRule === [] || $pairs !== [], 'the check\'s own group draws its unit value part one level deeper', (string) substr($controls, 0, 800));
    // The mask shows what the parts say after «Übernehmen»: its script fills the hidden designation (the chooser's «+ …»).
    $pruefe(str_contains(StockPage::makerScript() . (string) ($GLOBALS['wp_scripts']->registered['taxmod-stock-maker']->extra['after'][1] ?? ''), 'preview(')
        || str_contains((string) wp_json_encode($GLOBALS['wp_scripts']->registered['taxmod-stock-maker'] ?? null), 'preview('),
        'Stefan 01.01.2027: the maker script writes the parts into the hidden designation, so the chooser shows the new material');

    // Earth r113: in a real browser, the page's own maker script over the drawn parts — «47n» typed in the unit value's number
    // field is read as 47 and the prefix «n», and the hidden designation says «47 n…», not «47 n - nano».
    $code  = implode("\n", (array) ($GLOBALS['wp_scripts']->registered['taxmod-stock-maker']->extra['after'] ?? []));
    $parts = $stock->namePartControls($composed, $prefix);
    $nano  = preg_match('/<option[^>]*value="(\d+)"[^>]*>\s*n\s*[-–]/u', $parts, $n) === 1 ? $n[1] : '';

    if ($code !== '' && $pairs !== [] && $nano !== '' && trim((string) shell_exec('command -v node')) !== '') {
        $dir = sys_get_temp_dir() . '/taxmod-pa-' . getmypid();
        @mkdir($dir);
        file_put_contents($dir . '/parts.html', $parts);
        file_put_contents($dir . '/page.html', '<!doctype html><html><head><meta charset="utf-8"></head><body><div class="taxmod-dialog-panel"><form>'
            . '<label><input type="radio" name="newgroup" value="' . $composed . '" checked></label><div class="taxmod-form-row" hidden><input name="newname" value=""></div>'
            . '<span class="taxmod-stock-maker" data-parts="1" data-name-field="newname" data-group-field="newgroup" data-prefix="' . esc_attr($prefix) . '">' . $parts . '</span>'
            . '</form></div><script>' . $code . '</script></body></html>');
        file_put_contents($dir . '/run.js', <<<'JS'
const { chromium } = require('playwright');
const fs = require('fs');
const dir = process.argv[2];
(async () => {
  const out = { errors: [] };
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    page.on('pageerror', e => out.errors.push(String(e)));
    await page.route('**/*', route => {
      const url = route.request().url();
      if (url.includes('admin-post.php')) {
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, data: { html: fs.readFileSync(dir + '/parts.html', 'utf8'), composed: true } }) });
      }
      return route.fulfill({ contentType: 'text/html', body: fs.readFileSync(dir + '/page.html', 'utf8') });
    });
    await page.goto('http://taxmod.test/');
    await page.waitForTimeout(300);
    const amount = page.locator('.taxmod-stock-maker label input[pattern]').first();
    await amount.fill('47n');
    await amount.dispatchEvent('change');
    out.amount = await amount.inputValue();
    out.prefixes = await page.evaluate(() => [...document.querySelectorAll('.taxmod-stock-maker select')].map(s => s.value));
    out.name = await page.evaluate(() => document.querySelector('[name="newname"]').value);
    out.valid = await amount.evaluate(e => e.checkValidity());
  } catch (e) {
    out.error = String(e);
  }
  await browser.close();
  console.log(JSON.stringify(out));
})();
JS);
        $raw    = (string) shell_exec('cd ' . escapeshellarg($dir) . ' && node run.js ' . escapeshellarg($dir) . ' 2>&1');
        $ran    = json_decode($raw, true);
        array_map('unlink', glob($dir . '/*') ?: []);
        @rmdir($dir);
        $pruefe(is_array($ran) && ! isset($ran['error']) && ($ran['errors'] ?? []) === [] && ($ran['amount'] ?? '') === '47' && ! empty($ran['valid'])
            && in_array($nano, (array) ($ran['prefixes'] ?? []), true),
            'Earth r113: «47n» in the unit value is read as 47 and the prefix «n» — the field stays valid', substr($raw, 0, 600));
        $pruefe(is_array($ran) && str_contains((string) ($ran['name'] ?? ''), '47 n') && ! str_contains((string) ($ran['name'] ?? ''), ' - '),
            'Earth r113: the hidden designation reads «47 n…» by the symbols, not the choice texts («n - nano»)', substr($raw, 0, 600));
    } else {
        echo '  skip: no browser run of the unit value (script ' . strlen($code) . ' bytes, parts ' . count($pairs) . ', nano option ' . ($nano === '' ? 'none' : $nano) . ")\n";
    }

    if ($maker > 0 && isset($values[$maker])) {
        $held = $new > 0 ? (string) ($stock->tableOf((int) ($stock->things()->nodeOf($new) ?? 0))->first($new, $maker) ?? '') : '';
        $pruefe($held === $values[$maker], 'Earth r105: the manufacturer chosen in the mask is at the new material', (string) wp_json_encode(['maker' => $maker, 'chosen' => $values[$maker], 'held' => $held]));
    } elseif ($madeRule !== [] && $s->hasNode('manufacturer')) {
        $pruefe(false, 'Earth r105: the check\'s own group offers a manufacturer in the mask', (string) wp_json_encode(['group' => $composed, 'maker' => $maker, 'values' => $values]));
    } else {
        echo "  skip: the group has no manufacturer to choose in the mask ({$composed}, field {$maker}, manufacturer node " . ($s->hasNode('manufacturer') ? $s->node('manufacturer') : '-') . '): '
            . substr((string) preg_replace('/\s+/', ' ', $stock->manufacturerControl($composed, $prefix)), 0, 600) . "\n";
    }
}

wp_set_current_user(0);
echo $bad === 0 ? "purchase-add-check: green\n" : "purchase-add-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
