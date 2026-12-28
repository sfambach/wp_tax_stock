<?php declare(strict_types=1);

/**
 * A12 (28.12.): a record with neither «Bezeichnung» nor «Beschreibung» but a text field of its own («Name» of a «Projektart»)
 * is named by that field in {@see \TaxmodStock\WordPress\StockService::recordLabels()}, as the modeller's search names it —
 * the edit form showed «#145004». A typed «Bezeichnung» still wins; a record with no text at all stays empty.
 *
 *     php scripts/dev/own-name-check.php /path/to/wordpress
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_ADMIN', true);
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

$text  = (int) ((new \Taxmod\WordPress\Persistence\WpdbNodeRepository())->byImplementations([\Taxmod\Core\Model\Type\TextType::class])[\Taxmod\Core\Model\Type\TextType::class]->id ?? 0);
$top   = (int) (wp_get_ability('taxmod/read-tree')->execute(['depth' => 1])['root'] ?? 0);
$built = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'g', 'name' => '__on Projektarten', 'parent' => $top],
    ['op' => 'add_field', 'ref' => 'label', 'node' => '@g', 'target' => $text, 'name' => '__on Bezeichnung', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'about', 'node' => '@g', 'target' => $text, 'name' => '__on Beschreibung', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'name', 'node' => '@g', 'target' => $text, 'name' => '__on Name', 'kind' => 'composition', 'multiplicity' => '0..1'],
]]);
$r     = is_array($built) ? $built['refs'] : [];
$group = (int) ($r['g'] ?? 0);
$label = (int) ($r['label'] ?? 0);
$about = (int) ($r['about'] ?? 0);
$name  = (int) ($r['name'] ?? 0);
$check($group > 0 && $label > 0 && $about > 0 && $name > 0, 'a node with «Bezeichnung», «Beschreibung» and a field «Name» of its own', is_wp_error($built) ? $built->get_error_message() : '');

$option = get_option(StockService::OPTION);
$option = is_array($option) ? $option : [];
$option['fields'] = ['label' => $label, 'description' => $about] + (array) ($option['fields'] ?? []);
update_option(StockService::OPTION, $option);

$made = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'own', 'node' => (string) $group, 'values' => [(string) $name => '__on Hardware testen']],
    ['op' => 'create_record', 'ref' => 'both', 'node' => (string) $group, 'values' => [(string) $label => '__on Bezeichnung zuerst', (string) $name => '__on Name danach']],
    ['op' => 'create_record', 'ref' => 'none', 'node' => (string) $group],
]]);
$refs  = is_array($made) ? array_map('intval', $made['refs']) : [];
$check(count($refs) === 3, 'three records: only «Name», «Bezeichnung» and «Name», nothing', is_wp_error($made) ? $made->get_error_message() : '');
$names = (new StockService())->recordLabels(array_values($refs));

$check(($names[$refs['own'] ?? 0] ?? '') === '__on Hardware testen', 'a record named only by its own field reads that name', (string) ($names[$refs['own'] ?? 0] ?? ''));
$check(($names[$refs['both'] ?? 0] ?? '') === '__on Bezeichnung zuerst', '«Bezeichnung» still wins over the own field', (string) ($names[$refs['both'] ?? 0] ?? ''));
$check(($names[$refs['none'] ?? 0] ?? 'x') === '', 'a record without any text stays empty', (string) ($names[$refs['none'] ?? 0] ?? ''));

echo $bad === 0 ? "own-name-check: all green\n" : "own-name-check: {$bad} FAILED\n";
exit($bad === 0 ? 0 : 1);
