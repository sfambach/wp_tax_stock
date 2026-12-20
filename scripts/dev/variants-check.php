<?php declare(strict_types=1);

/**
 * D-1478/D-1479 against a local WordPress: «Als Varianten zusammenfassen» from the stock — one material is refused, two become
 * the variants of a new parent, and the modeller names each variant with its parent for the lists.
 *
 *     php scripts/dev/variants-check.php [path/to/wordpress]
 *
 * Uses the modeller's no-write bracket: nothing survives the run. Needs the Taxonomy Modeller 0.2.155 active (WP_ROOT, TAXMOD_ROOT).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Model\Type\TextType;
use Taxmod\WordPress\Persistence\WpdbNodeRepository;
use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

// The small Stock structure the other checks build (lib/struktur.php): its «__Teile» is a group the stock takes as material.
$kind = 'aggregation';
require __DIR__ . '/lib/struktur.php';
$teile = (int) ($r['teile'] ?? 0);
$pruefe($teile > 0, 'the check structure stands, with a group of materials');

$stock = new StockService();
$pruefe($stock->knowsVariants(), 'the modeller knows variants (0.2.154)');

if (! $stock->knowsVariants() || $teile === 0) {
    exit(1);
}

$text  = (new WpdbNodeRepository())->byImplementations([TextType::class])[TextType::class] ?? null;
$apply = static function (array $changes) use ($pruefe): array {
    $answer = wp_get_ability('taxmod/apply')->execute(['changes' => $changes]);

    if (is_wp_error($answer)) {
        $pruefe(false, 'apply — ' . $answer->get_error_message());

        return [];
    }

    return (array) $answer;
};
$bau   = $apply([
    ['op' => 'create_node', 'ref' => 'm', 'name' => '__Displays', 'parent' => $teile],
    ['op' => 'add_field', 'ref' => 'name', 'node' => '@m', 'target' => $text?->id ?? 0, 'name' => '__Controller'],
    ['op' => 'add_field', 'ref' => 'farbe', 'node' => '@m', 'target' => $text?->id ?? 0, 'name' => '__Farbe'],
    ['op' => 'add_field', 'ref' => 'von', 'node' => '@m', 'target' => '@m', 'name' => '__Variante von', 'kind' => 'aggregation'],
    ['op' => 'set_addons', 'node' => $text?->id ?? 0, 'field' => '@farbe', 'addons' => [['name' => 'variant']]],
    ['op' => 'set_addons', 'node' => '@m', 'field' => '@von', 'addons' => [['name' => 'variant_of']]],
    ['op' => 'create_record', 'ref' => 'a', 'node' => '@m', 'values' => ['@name' => 'SSD1306', '@farbe' => 'blau']],
    ['op' => 'create_record', 'ref' => 'b', 'node' => '@m', 'values' => ['@name' => 'SSD1306', '@farbe' => 'weiß']],
]);
$r = $bau['refs'] ?? [];
$pruefe(isset($r['a'], $r['b']), 'two displays that differ only in colour');
// The tree read before the build does not know the new group.
$stock = new StockService();

try {
    $stock->makeVariants([(int) ($r['a'] ?? 0)]);
    $pruefe(false, 'one material alone is refused');
} catch (StockError $e) {
    $pruefe($e->reason === 'variants_need_two', 'one material alone is refused');
}

try {
    $answer = $stock->makeVariants([(int) ($r['a'] ?? 0), (int) ($r['b'] ?? 0)]);
    $links  = \Taxmod\WordPress\ModelDoor::shared()->variantParents([(int) ($r['m'] ?? 0)]);
    $parent = (int) ($links[(int) $r['a']] ?? 0);
    $pruefe($parent > 0 && ($links[(int) $r['b']] ?? 0) === $parent && ! empty($answer['act']), 'both become variants of one new parent, one act');
} catch (\Throwable $e) {
    $pruefe(false, 'both become variants of one new parent, one act — ' . $e->getMessage());
}

// D-1765: «Neue Variante», «Zu Variantengruppe» (also through «Als Varianten zusammenfassen») and the way back.
if ($stock->knowsJoinVariants()) {
    $more = $apply([
        ['op' => 'create_record', 'ref' => 'c', 'node' => (int) ($r['m'] ?? 0), 'values' => [(string) ($r['name'] ?? '') => 'SSD1306', (string) ($r['farbe'] ?? '') => 'gelb']],
        ['op' => 'create_record', 'ref' => 'd', 'node' => (int) ($r['m'] ?? 0), 'values' => [(string) ($r['name'] ?? '') => 'SSD1306', (string) ($r['farbe'] ?? '') => 'grün']],
        ['op' => 'create_record', 'ref' => 'e', 'node' => (int) ($r['m'] ?? 0), 'values' => [(string) ($r['name'] ?? '') => 'SH1106']],
    ]);
    $c     = (int) ($more['refs']['c'] ?? 0);
    $d     = (int) ($more['refs']['d'] ?? 0);
    $e     = (int) ($more['refs']['e'] ?? 0);
    $stock = new StockService();
    $links = static fn (): array => \Taxmod\WordPress\ModelDoor::shared()->variantParents([(int) ($r['m'] ?? 0)]);

    try {
        $neu = $stock->addVariant((int) ($r['a'] ?? 0));
        $pruefe($neu > 0 && ($links()[$neu] ?? 0) === $parent, 'Neue Variante: a sibling under the same parent');
    } catch (\Throwable $t) {
        $pruefe(false, 'Neue Variante — ' . $t->getMessage());
    }

    $kopf = static function (int $thing): string {
        $_GET = ['page' => \TaxmodStock\WordPress\Admin\StockPage::PAGE, 'tab' => 'material', 'thing' => $thing, 'view' => 'daten'];

        return (new \TaxmodStock\WordPress\Admin\StockPage())->render();
    };
    $frei = $kopf($c);
    $var  = $kopf((int) ($r['a'] ?? 0));
    $elt  = $kopf($parent);

    if ($stock->knowsLiveGroups()) {
        // D-1794: groups replace variants — no new variant any more; an old variant keeps its way out until it is moved.
        $pruefe(! str_contains($frei, 'Neue Variante') && ! str_contains($frei, 'Zu Variantengruppe') && ! str_contains($frei, 'Aus Variantengruppe lösen'), 'D-1794: a free material\'s head has no variant acts');
        $pruefe(! str_contains($var, 'Neue Variante') && str_contains($var, 'Aus Variantengruppe lösen'), 'D-1794: a variant\'s head keeps only the way back «Aus Variantengruppe lösen»');
        $pruefe(! str_contains($elt, 'Neue Variante') && ! str_contains($elt, 'Aus Variantengruppe lösen'), 'D-1794: a parent\'s head has no variant acts');
    } else {
        $pruefe(str_contains($frei, 'Neue Variante') && str_contains($frei, 'Zu Variantengruppe') && ! str_contains($frei, 'Aus Variantengruppe lösen'), 'a free material\'s head: «Neue Variante» and «Zu Variantengruppe …»');
        $pruefe(str_contains($var, 'Neue Variante') && ! str_contains($var, 'Zu Variantengruppe') && str_contains($var, 'Aus Variantengruppe lösen'), 'a variant\'s head: «Neue Variante» and the way back «Aus Variantengruppe lösen»');
        $pruefe(str_contains($elt, 'Neue Variante') && ! str_contains($elt, 'Zu Variantengruppe') && ! str_contains($elt, 'Aus Variantengruppe lösen'), 'a parent\'s head: «Neue Variante» only');
    }

    try {
        $stock->joinVariants((int) ($r['b'] ?? 0), [$c]);
        $pruefe(($links()[$c] ?? 0) === $parent, 'Zu Variantengruppe: chosen by a variant, joins its parent');
    } catch (\Throwable $t) {
        $pruefe(false, 'Zu Variantengruppe — ' . $t->getMessage());
    }

    try {
        $stock->makeVariants([(int) ($r['a'] ?? 0), $d]);
        $pruefe(($links()[$d] ?? 0) === $parent, 'Als Varianten zusammenfassen with one ticked in a group: the other joins it');
    } catch (\Throwable $t) {
        $pruefe(false, 'zusammenfassen into a group — ' . $t->getMessage());
    }

    // Prüftor 13.12. (D-1611 «Zeile»): each variant's row in the material list carries «Aus Variantengruppe lösen», a free one none.
    // The list shows what the stock knows: each gets a Lager record of its own.
    $struktur = $stock->structure();
    $apply(array_map(static fn (int $id): array => ['op' => 'create_record', 'node' => $struktur->node('lager'), 'values' => [(string) $struktur->field('lager_thing') => (string) $id]], [$c, $d, $e, (int) ($r['a'] ?? 0)]));
    $_GET  = ['page' => \TaxmodStock\WordPress\Admin\StockPage::PAGE, 'tab' => 'material', 'group' => (int) ($r['m'] ?? 0)];
    $liste = (new \TaxmodStock\WordPress\Admin\StockPage())->render();
    $pruefe(str_contains($liste, 'taxmod-stock-variant-release-' . $c . '-list') && str_contains($liste, 'taxmod-stock-variant-release-' . $d . '-list')
        && ! str_contains($liste, 'taxmod-stock-variant-release-' . $e . '-list') && ! str_contains($liste, 'taxmod-stock-variant-release-' . $parent . '-list'),
        'the material list: a variant\'s row has «Aus Variantengruppe lösen», a free material and the parent have none');

    try {
        $stock->joinVariants((int) ($r['a'] ?? 0), [$e]);
        $pruefe(false, 'a material that differs outside «Je Variante» is refused');
    } catch (\Throwable $t) {
        $pruefe(str_contains($t->getMessage(), '__Controller'), 'a material that differs outside «Je Variante» is refused, naming the field');
    }

    try {
        $stock->releaseVariants([$e]);
        $pruefe(false, 'Aus Variantengruppe lösen refuses a free material');
    } catch (StockError $t) {
        $pruefe($t->reason === 'not_a_variant', 'Aus Variantengruppe lösen refuses a free material');
    }

    try {
        $stock->releaseVariants([$c, $d]);
        $now = $links();
        $pruefe(! isset($now[$c]) && ! isset($now[$d]) && ($now[(int) ($r['a'] ?? 0)] ?? 0) === $parent, 'Aus Variantengruppe lösen: the two stand free, the rest stays');
    } catch (\Throwable $t) {
        $pruefe(false, 'Aus Variantengruppe lösen — ' . $t->getMessage());
    }

    // Prüftor 13.12., never delete: the last variants released, the parent stays.
    try {
        $rest = array_keys(array_filter($links(), static fn (int $p): bool => $p === $parent));
        $stock->releaseVariants($rest);
        $bleibt = (new \Taxmod\WordPress\ModelDoor())->records((int) ($r['m'] ?? 0));
        $pruefe(isset($bleibt[$parent]) && ! in_array($parent, $links(), true), 'the last variants released: the parent stays, without variants');
    } catch (\Throwable $t) {
        $pruefe(false, 'the parent stays — ' . $t->getMessage());
    }
}

$lager = new \TaxmodStock\Core\LagerMerge($stock->structure());
$pruefe($lager->answer((int) ($r['a'] ?? 0), (int) ($r['b'] ?? 0), $stock->table('lager')) === [], 'D-1480: materials without a Lager record of their own — the stock has nothing to say');

echo $fehler === 0 ? "\nAll checks passed.\n" : "\n{$fehler} check(s) failed.\n";
exit($fehler === 0 ? 0 : 1);
