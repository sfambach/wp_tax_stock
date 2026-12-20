<?php declare(strict_types=1);

/**
 * D-1794 against a local WordPress: «Zu Variantengruppe zusammenfassen» puts the ticked materials into a new group of their own
 * whose preset lives — what they hold alike is the group's, what differs stays at each — and «Gruppe auflösen» brings them back
 * with the group's values as their own. Row, bulk action and head carry the way back (D-1611).
 *
 *     php scripts/dev/variant-group-check.php [path/to/wordpress]
 *
 * Uses the modeller's no-write bracket: nothing survives the run. Needs a modeller that knows «Vorbelegung lebend».
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

$kind = 'aggregation';
require __DIR__ . '/lib/struktur.php';
$teile = (int) ($r['teile'] ?? 0);
$stock = new StockService();

if (! $stock->knowsLiveGroups()) {
    echo "  SKIP the modeller does not know «Vorbelegung lebend» (D-1794)\n";
    exit(0);
}

$text  = (new WpdbNodeRepository())->byImplementations([TextType::class])[TextType::class] ?? null;
$bau   = $apply([
    ['op' => 'create_node', 'ref' => 'm', 'name' => '__Sockel', 'parent' => $teile],
    ['op' => 'add_field', 'ref' => 'name', 'node' => '@m', 'target' => $text?->id ?? 0, 'name' => '__Bauart'],
    ['op' => 'add_field', 'ref' => 'pole', 'node' => '@m', 'target' => $text?->id ?? 0, 'name' => '__Polzahl'],
    ['op' => 'create_record', 'ref' => 'a', 'node' => '@m', 'values' => ['@name' => 'ZIF', '@pole' => '28']],
    ['op' => 'create_record', 'ref' => 'b', 'node' => '@m', 'values' => ['@name' => 'ZIF', '@pole' => '40']],
    ['op' => 'create_record', 'ref' => 'c', 'node' => '@m', 'values' => ['@name' => 'DIL', '@pole' => '40']],
]);
$r = $bau['refs'] ?? [];
[$a, $b, $c, $m] = [(int) ($r['a'] ?? 0), (int) ($r['b'] ?? 0), (int) ($r['c'] ?? 0), (int) ($r['m'] ?? 0)];
[$name, $pole]   = [(int) ($r['name'] ?? 0), (int) ($r['pole'] ?? 0)];
$pruefe($a > 0 && $b > 0 && $c > 0, 'three sockets, two alike in their kind');
$stock = new StockService();

try {
    $stock->groupAsVariants('', [$a, $b]);
    $pruefe(false, 'a group without a name is refused');
} catch (StockError $e) {
    $pruefe($e->reason === 'group_without_name', 'a group without a name is refused');
}

try {
    $stock->groupAsVariants('ZIF', [$a]);
    $pruefe(false, 'one material alone is refused');
} catch (StockError $e) {
    $pruefe($e->reason === 'variants_need_two', 'one material alone is refused');
}

$nodeOf = static fn (int $thing): int => (int) (ModelDoor::shared()->nodesOf([$thing])[$thing] ?? 0);
$stored = static fn (int $record, int $field): int => (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT COUNT(*) FROM ' . $GLOBALS['wpdb']->prefix . 'taxmod_relation_records WHERE node_record_id = %d AND relation_id = %d', $record, $field));

try {
    $answer = $stock->groupAsVariants('__ZIF-Sockel', [$a, $b]);
    $group  = $nodeOf($a);
    $shown  = (new ModelDoor())->records($group);
    $pruefe(! empty($answer['act']) && $group !== $m && $nodeOf($b) === $group, 'Zu Variantengruppe zusammenfassen: both move into a new group, one act');
    $pruefe(isset($stock->liveGroups([$group])[$group]), 'the new group has «Vorbelegung lebend» on');
    $pruefe(($shown[$a][$name] ?? []) === ['ZIF'] && $stored($a, $name) === 0, 'what both hold alike is the group\'s preset, not stored at the material');
    $pruefe(($shown[$a][$pole] ?? []) === ['28'] && ($shown[$b][$pole] ?? []) === ['40'], 'what differs stays at each material');
} catch (\Throwable $t) {
    $group = 0;
    $pruefe(false, 'Zu Variantengruppe zusammenfassen — ' . $t->getMessage());
}

// D-1611: the way back in the head, in the row and as a bulk action.
// The tree read before the group was made does not know it (a new request would).
$stock = new StockService();
$struktur = $stock->structure();
$apply(array_map(static fn (int $id): array => ['op' => 'create_record', 'node' => $struktur->node('lager'), 'values' => [(string) $struktur->field('lager_thing') => (string) $id]], [$a, $b, $c]));
$_GET  = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $a, 'view' => 'daten'];
$kopf  = (new StockPage())->render();
$pruefe(str_contains($kopf, 'taxmod-stock-group-dissolve-' . $a) && ! str_contains($kopf, 'Neue Variante'), 'the head of a material in a group: «Gruppe auflösen», no «Neue Variante»');
$_GET  = ['page' => StockPage::PAGE, 'tab' => 'material', 'group' => $group];
$liste = (new StockPage())->render();
$_GET  = ['page' => StockPage::PAGE, 'tab' => 'material', 'group' => $m];
$frei  = (new StockPage())->render();
$pruefe(str_contains($liste, 'taxmod-stock-group-dissolve-' . $a . '-list') && str_contains($frei, 'taxmod-stock-row-' . $c) && ! str_contains($frei, 'taxmod-stock-group-dissolve-' . $c . '-list'), 'the material list: a grouped material\'s row has «Gruppe auflösen», a free one none');
$pruefe(str_contains($liste, 'value="sammelgruppe"') && str_contains($liste, 'value="sammelgruppeaufloesen"') && str_contains($liste, 'value="sammelverschieben"'), 'the material list offers both bulk actions, beside «Material in andere Gruppe» (e2e 19.12.: one key hid the other)');

// e2e 19.12.: a `required` control of a closed dialog that belongs to the bulk form makes the browser refuse every bulk action
// (checkValidity() false, onsubmit never runs) — no control of the bulk form may be required.
preg_match_all('/<(?:input|select|textarea)\b[^>]*\bform="taxmod-stock-bulk"[^>]*>/', $liste, $teile);
$pflicht = array_filter($teile[0], static fn (string $tag): bool => preg_match('/\srequired(?:[\s=>\/])/', $tag) === 1);
$pruefe($teile[0] !== [] && $pflicht === [], 'the bulk form holds no required control, so every bulk action submits' . ($pflicht === [] ? '' : ' — ' . implode(' ', $pflicht)));

// e2e 19.12.: the bulk asks are joined by `+`, so two with the same key hide one another without a word — every key once.
preg_match_all("/return \\['(taxmod-stock-bulk-[a-z0-9-]+)' => \\[/", (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/StockPage.php'), $keys);
$doppelt = array_keys(array_filter(array_count_values($keys[1]), static fn (int $n): bool => $n > 1));
$pruefe($keys[1] !== [] && $doppelt === [], 'every bulk action has a key of its own' . ($doppelt === [] ? '' : ' — twice: ' . implode(', ', $doppelt)));

// Stefan 19.12. «bau die Einstellung auch im Lager»: the group page edits the switch and the preset itself.
$_GET   = ['page' => StockPage::PAGE, 'tab' => 'gruppenbestand', 'group' => $group];
$seite  = (new StockPage())->render();
$pruefe(str_contains($seite, 'id="taxmod-stock-group-live"') && str_contains($seite, '<option value="1" selected'), 'the group page shows «Vorbelegung lebend», set at the group');

if ($stock->knowsGroupPresets()) {
    $preset = $stock->presetRecord($group);
    $pruefe($preset > 0 && str_contains($seite, 'taxmod-stock-group-preset') && str_contains($seite, 'value="' . $preset . '"'), 'the group page opens the group\'s preset in the record editor');
    $_GET   = ['page' => StockPage::PAGE, 'tab' => 'gruppenbestand', 'group' => $m];
    $ohne   = (new StockPage())->render();
    $pruefe($stock->presetRecord($m) === 0 && str_contains($ohne, 'value="' . StockPage::GROUP_PRESET . '"'), 'a group without a preset offers «Vorbelegung anlegen»');
} else {
    echo "  SKIP the modeller does not open a group's preset (PRESET_MODELLER)\n";
}

try {
    $stock->dissolveGroups([$c]);
    $pruefe(false, 'Gruppe auflösen refuses a material outside a group');
} catch (StockError $e) {
    $pruefe($e->reason === 'not_in_a_live_group', 'Gruppe auflösen refuses a material outside a group');
}

try {
    $answer = $stock->dissolveGroups([$b]);
    $shown  = (new ModelDoor())->records($m);
    $pruefe(! empty($answer['act']) && $nodeOf($a) === $m && $nodeOf($b) === $m, 'Gruppe auflösen: every material of the group stands in the group above again');
    $pruefe(($shown[$a][$name] ?? []) === ['ZIF'] && $stored($a, $name) === 1 && ($shown[$b][$pole] ?? []) === ['40'], 'the group\'s values are the materials\' own again, the own ones stay');
    $pruefe($group > 0 && ! in_array($m, ModelDoor::shared()->pathsOf([$group])[$group] ?? [$m], true), 'the emptied group went to the trash');
} catch (\Throwable $t) {
    $pruefe(false, 'Gruppe auflösen — ' . $t->getMessage());
}

// One act: undo_act takes «Zu Variantengruppe zusammenfassen» back whole — with the right to change the model, as it made a node.
try {
    $stock  = new StockService();
    $answer = $stock->groupAsVariants('__ZIF nochmal', [$a, $b]);
    $undo   = wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'undo_act', 'act' => (int) ($answer['act'] ?? 0)]]]);
    $shown  = (new ModelDoor())->records($m);
    $pruefe(! is_wp_error($undo) && $nodeOf($a) === $m && ($shown[$a][$name] ?? []) === ['ZIF'] && $stored($a, $name) === 1, 'undo takes the grouping back as one act' . (is_wp_error($undo) ? ' — ' . $undo->get_error_message() : ''));
} catch (\Throwable $t) {
    $pruefe(false, 'undo of the grouping — ' . $t->getMessage());
}

echo $fehler === 0 ? "\nAll checks passed.\n" : "\n{$fehler} check(s) failed.\n";
exit($fehler === 0 ? 0 : 1);
