<?php declare(strict_types=1);

/**
 * 2.0 items 75/77 (provisional): «Neues Material» with a part number or shop link asks the shops; the found offer gives the
 * designation (where the number was typed as one), the maker number as alternative designation and the first source of
 * supply. Without an answer the material is made as typed. A fake shop answers here. Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/material-from-part-check.php [path/to/wordpress]
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require $modeller . '/scripts/dev/lib/no-write.php';

use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

$stock = new StockService();
$s     = $stock->structure();
// Gesamttest 2.0 run 7: on a copy of the live data the first group may carry a name rule or fields of its own — a group of the
// check's own, under the first material root, is plain.
$under = (int) ($stock->materialRoots()[0] ?? 0);
$made  = $under > 0 ? (array) wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'create_node', 'ref' => 'g', 'name' => '__mfp group', 'parent' => $under]]]) : [];
$group = (int) ($made['refs']['g'] ?? 0);
$stock = new StockService();
$group = isset($stock->tree()[$group]) ? $group : (int) (array_keys(array_filter($stock->tree(), static fn ($row, $id): bool => ! $stock->labelComposedAt((int) $id), ARRAY_FILTER_USE_BOTH))[0] ?? 0);
$firms = array_replace([], ...array_values($stock->firms()));
$firm  = (string) (reset($firms) ?: 'Probe shop');

add_filter('taxmod_supplier_offers', static function (array $answer, string $term) use ($firm): array {
    if ($term === 'SN74HCT125N') {
        $answer['list'][] = ['merchant' => $firm, 'number' => '595-SN74HCT125N', 'maker' => 'Texas Instruments', 'maker_number' => 'SN74HCT125N', 'description' => '__mfp Buffer 4x DIP-14', 'price' => '0.52', 'currency' => 'EUR',
            'image' => 'https://shop.example/images/__mfp-sn74hct125n.png', 'datasheet' => 'https://shop.example/datasheets/sn74hct125n.pdf'];
    }

    return $answer;
}, 10, 2);

// Plan 2.0 item 75: the shop's picture is fetched without the net — a small PNG answers its address.
add_filter('pre_http_request', static function ($pre, array $args, string $url) {
    if (! str_starts_with($url, 'https://shop.example/images/')) {
        return $pre;
    }

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

    if (! empty($args['filename'])) {
        file_put_contents((string) $args['filename'], $png);
    }

    return ['headers' => ['content-type' => 'image/png'], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => $args['filename'] ?? null];
}, 10, 3);

$made = $stock->createThingFromPart('SN74HCT125N', $group, 'https://www.mouser.de/ProductDetail/Texas-Instruments/SN74HCT125N?qs=x');
$thing = $made['thing'];
$stock = new StockService();
$check($thing > 0 && $made['number'] === 'SN74HCT125N', 'the link names the part and the material is made');
$check((string) ($stock->recordsOf('lager', [$thing])->first($thing, $s->field('label')) ?? '') === '__mfp Buffer 4x DIP-14' || $stock->labelComposedAt($group), 'the offer gives the designation where the number was typed as one');

if ($s->hasField('thing_aliases')) {
    // Zwischenlauf 4: live the field is a composition on «Alternative Bezeichnung» — the alias is a part with its text.
    $aliases = $stock->fieldWords([$thing], ['thing_aliases'])['thing_aliases'] ?? [];
    $check(in_array('SN74HCT125N', $aliases, true), 'the maker number is an alternative designation', wp_json_encode($aliases));
    $check(($made['refused'] ?? '') === '', 'the shop data is written in one act, not refused', (string) ($made['refused'] ?? ''));
}

$fetched = (int) (new ReflectionMethod(StockService::class, 'sideloadPicture'))->invoke($stock, 'https://shop.example/images/__mfp-probe.png', '__mfp probe');
$check($fetched > 0 && get_post_type($fetched) === 'attachment', 'a shop picture is fetched into the media library', (string) $fetched);
$check((int) (new ReflectionMethod(StockService::class, 'sideloadPicture'))->invoke($stock, 'not a link', '__mfp') === 0, 'no address, no picture');
// The clamp takes back the rows, not the file: it goes here.
wp_delete_file((string) get_attached_file($fetched));

if ($s->hasField('images')) {
    $pictures = $stock->picturesOf([$thing])[$thing]['pictures'] ?? [];
    $first    = (int) substr((string) ($pictures[0] ?? ''), strlen('media:'));
    $check($first > 0 && get_post_type($first) === 'attachment', 'the shop\'s picture is the material\'s first picture', wp_json_encode($pictures));
}

if ($s->hasNode('source') && $s->hasField('lager_sources')) {
    $rows = $stock->sourcesOf($stock->lagerRecordOf($thing));
    $check(count($rows) === 1 && $rows[0]->number === '595-SN74HCT125N', 'the shop and its number become the first source of supply', wp_json_encode($rows));
}

$plain = $stock->createThingFromPart('__mfp Own name', $group, 'XYZ-404');
$stock = new StockService();
$check((string) ($stock->recordsOf('lager', [$plain['thing']])->first($plain['thing'], $s->field('label')) ?? '') === '__mfp Own name' && $plain['offer'] === null, 'without an answer the material is made as typed');

// Zwischenlauf 4: a bare number stays a number (esc_url_raw made «C145837» into «http://C145837»); a link stays a link.
$posted = static function (string $typed): string {
    $_POST['part'] = $typed;

    return (string) (new ReflectionMethod(\TaxmodStock\WordPress\Admin\StockPage::class, 'postedPart'))->invoke(null);
};
$check($posted(' C145837 ') === 'C145837' && \TaxmodStock\Core\PartNumber::of($posted('C145837')) === 'C145837', 'a bare number is searched as typed', $posted('C145837'));
$check(\TaxmodStock\Core\PartNumber::of($posted('https://www.reichelt.de/index.html?ACTION=3&ARTICLE=119117')) === '119117', 'a Reichelt article link names its article, not «index»');

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
