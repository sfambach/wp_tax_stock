<?php declare(strict_types=1);

/**
 * B25/N6 (2.0, provisional): on a real site with probe roles — each test result adds a protocol of its own at the lot, a second
 * test does not overwrite the first; the first article is the lot tested first; Material › Bestand shows «Lebenslauf» and
 * «Messreihen» with smallest, largest and mean; without the roles nothing changes. Builds the protocol nodes next to the lot
 * node and writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/test-protocol-check.php [path/to/wordpress]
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

use TaxmodStock\Core\ProtocolStep;
use TaxmodStock\Core\TestProtocol;
use TaxmodStock\Core\TestQueue;
use TaxmodStock\Core\TestResult;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

$stock = new StockService();
$s     = $stock->structure();

$saved = (array) get_option(StockService::OPTION, []);

// A test site whose lot has no test fields gets probe ones first (CI 26.12.: the check ended early without them).
if (! (new TestQueue($s))->isConfigured()) {
    $made = wp_get_ability('taxmod/apply')->execute(['changes' => [
        ['op' => 'create_node', 'ref' => 'z', 'name' => '__tp Zustände', 'parent' => 410, 'class' => 'Choice'],
        ['op' => 'create_node', 'ref' => 'ok', 'name' => 'funktioniert', 'parent' => '@z'],
        ['op' => 'create_node', 'ref' => 'pa', 'name' => 'teilweise OK', 'parent' => '@z'],
        ['op' => 'create_node', 'ref' => 'ma', 'name' => 'Wartung nötig', 'parent' => '@z'],
        ['op' => 'create_node', 'ref' => 'de', 'name' => 'defekt', 'parent' => '@z'],
        ['op' => 'add_field', 'ref' => 'lc', 'node' => (string) $s->node('lot'), 'target' => '@z', 'name' => '__tp Zustand', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
        ['op' => 'add_field', 'ref' => 'lt', 'node' => (string) $s->node('lot'), 'target' => 1183, 'name' => '__tp Getestet am', 'kind' => 'composition', 'multiplicity' => '0..1'],
        ['op' => 'add_field', 'ref' => 'ln', 'node' => (string) $s->node('lot'), 'target' => 1175, 'name' => '__tp Testbefund', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ]]);
    $q = is_array($made) ? (array) $made['refs'] : [];
    $check(count(array_filter($q)) === 8, 'probe test fields at the lot', is_wp_error($made) ? $made->get_error_message() : wp_json_encode($q));
    $option = $saved;
    $option['fields'] = ['lot_condition' => (int) $q['lc'], 'lot_tested_on' => (int) $q['lt'], 'lot_test_note' => (int) $q['ln']] + (array) ($option['fields'] ?? []);
    $option['values'] = ['test_ok' => (int) $q['ok'], 'test_partial' => (int) $q['pa'], 'test_maintenance' => (int) $q['ma'], 'test_defect' => (int) $q['de']] + (array) ($option['values'] ?? []);
    update_option(StockService::OPTION, $option);
    $stock = new StockService();
    $s     = $stock->structure();
    $check((new TestQueue($s))->isConfigured(), 'the probe test fields configure the test queue');
}

$door   = new \Taxmod\WordPress\ModelDoor();
$place  = (int) ($door->write([['op' => 'create_record', 'node' => $s->node('location'), 'values' => [(string) $s->field('label') => '__tp place']]])['applied'][0]['id'] ?? 0);
$thing  = (int) ($door->write([['op' => 'create_record', 'node' => $door->targetOf($s->field('lot_thing'))]])['applied'][0]['id'] ?? 0);
$stock  = new StockService();
$stock->bookCorrection([['thing' => $thing, 'place' => $place, 'quantity' => '1'], ['thing' => $thing, 'place' => $place, 'quantity' => '1']], '__tp two boards', '2026-12-20');
$stock  = new StockService();
$lots   = $stock->ledger()->lotsOf($thing);
sort($lots);
[$first, $second] = $lots + [0, 0];
$check($first > 0 && $second > 0 && $first !== $second, 'two lots of one material', wp_json_encode($lots));

// Without the roles: a test writes the lot's state only, no protocol, and the page shows no life history.
$step = (new ProtocolStep('__tp 5 V an J1', ProtocolStep::POINT, 5.0, 0.25))->found(null, 5.1, '');
$stock->recordTests([$first], TestResult::Ok, '', '2026-12-21', [$first => [$step]]);
$stock = new StockService();
$check($stock->protocolsOf([$first]) === [$first => []], 'without the roles: no protocol');
$page  = new \TaxmodStock\WordPress\Admin\StockPage();
$life  = new ReflectionMethod(\TaxmodStock\WordPress\Admin\StockPage::class, 'lifeSection');
$check($life->invoke($page, $thing, $lots) === '', 'without the roles: no «Lebenslauf» section');

// The probe model, beside the lot node (never below it: records there would count as lots).
$repo    = new \Taxmod\WordPress\Persistence\WpdbNodeRepository();
$types   = $repo->byImplementations([\Taxmod\Core\Model\Type\TextType::class, \Taxmod\Core\Model\Type\DecimalType::class]);
$text    = (int) ($types[\Taxmod\Core\Model\Type\TextType::class]->id ?? 0);
$decimal = (int) ($types[\Taxmod\Core\Model\Type\DecimalType::class]->id ?? 0);
$parent  = (int) $repo->byId($s->node('lot'))->parentNodeId;
$results = $door->targetOf($s->field('lot_condition'));
$built   = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'pp', 'parent' => (string) $parent, 'name' => '__tp Prüfprotokolle'],
    ['op' => 'add_field', 'ref' => 'pd', 'node' => '@pp', 'target' => (string) $door->targetOf($s->field('lot_tested_on')), 'name' => '__tp Prüfdatum', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'pr', 'node' => '@pp', 'target' => (string) $results, 'name' => '__tp Ergebnis', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'pn', 'node' => '@pp', 'target' => (string) $text, 'name' => '__tp Befund', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'create_node', 'ref' => 'ps', 'parent' => (string) $parent, 'name' => '__tp Prüfergebnisse'],
    ['op' => 'add_field', 'ref' => 'si', 'node' => '@ps', 'target' => (string) $text, 'name' => '__tp Anweisung', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'so', 'node' => '@ps', 'target' => (string) $results, 'name' => '__tp Ergebnis', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'sv', 'node' => '@ps', 'target' => (string) $decimal, 'name' => '__tp Messwert', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'pst', 'node' => '@pp', 'target' => '@ps', 'name' => '__tp Prüfergebnisse', 'kind' => 'composition', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'lp', 'node' => (string) $s->node('lot'), 'target' => '@pp', 'name' => '__tp Prüfprotokolle', 'kind' => 'composition', 'multiplicity' => '0..*'],
]]);
$r = is_array($built) ? (array) $built['refs'] : [];
$check(count(array_filter($r)) === 10, 'the probe model: protocol and step nodes with their fields', is_wp_error($built) ? $built->get_error_message() : wp_json_encode($r));
$option = (array) get_option(StockService::OPTION, []);
$option['nodes']  = (array) ($option['nodes'] ?? []) + ['test_protocol' => (int) $r['pp'], 'test_protocol_step' => (int) $r['ps']];
$option['fields'] = (array) ($option['fields'] ?? []) + ['lot_protocols' => (int) $r['lp'], 'protocol_date' => (int) $r['pd'], 'protocol_result' => (int) $r['pr'],
    'protocol_note' => (int) $r['pn'], 'protocol_steps' => (int) $r['pst'], 'step_instruction' => (int) $r['si'], 'step_ok' => (int) $r['so'], 'step_value' => (int) $r['sv']];
update_option(StockService::OPTION, $option);

$stock = new StockService();
$stock->recordTests([$first], TestResult::Defect, '__tp kein Ton', '2026-12-22', [$first => [(new ProtocolStep('__tp 5 V an J1', ProtocolStep::POINT, 5.0, 0.25))->found(null, 5.6, '')]]);
$stock = new StockService();
$stock->recordTests([$first], TestResult::Ok, '', '2026-12-23', [$first => [(new ProtocolStep('__tp 5 V an J1', ProtocolStep::POINT, 5.0, 0.25))->found(null, 5.1, '')]]);
$stock = new StockService();
$stock->recordTests([$second], TestResult::Ok, '', '2026-12-24', [$second => [(new ProtocolStep('__tp 5 V an J1', ProtocolStep::POINT, 5.0, 0.25))->found(null, 4.9, '')]]);
$stock = new StockService();
$read  = $stock->protocolsOf([$first, $second]);
$check(array_column($read[$first] ?? [], 'date') === ['2026-12-22', '2026-12-23'], 'two tests of one lot: two protocols, the first kept', wp_json_encode($read[$first] ?? []));
$check(($read[$first][0]['result'] ?? null) === TestResult::Defect && ($read[$first][0]['note'] ?? '') === '__tp kein Ton', 'the first protocol keeps its result and finding');
$check(($read[$first][1]['steps'][0]['value'] ?? null) === 5.1 && ($read[$first][1]['steps'][0]['ok'] ?? null) === true, 'the second protocol holds its step result', wp_json_encode($read[$first][1]['steps'] ?? []));
$check(($read[$first][0]['steps'][0]['ok'] ?? null) === false, 'a value outside the tolerance is stored as not passed');
$check(($stock->firstArticles([$thing])[$thing] ?? 0) === $first, 'the first article is the lot tested first');

$series = $stock->measureSeriesOf($thing);
$col    = $series['columns'][0] ?? [];
$check(count($series['columns']) === 1 && ($col['min'] ?? 0) === 4.9 && ($col['max'] ?? 0) === 5.1 && abs(($col['mean'] ?? 0) - 5.0) < 1e-9, 'Messreihen: latest value per lot, smallest, largest, mean', wp_json_encode($col));

$page    = new \TaxmodStock\WordPress\Admin\StockPage();
$lifeOut = (string) $life->invoke($page, $thing, $lots);
$measure = (string) (new ReflectionMethod(\TaxmodStock\WordPress\Admin\StockPage::class, 'measureSection'))->invoke($page, $thing);
$check(str_contains($lifeOut, esc_html__('Life history per piece', 'taxmod-stock')) && str_contains($lifeOut, esc_html__('First article', 'taxmod-stock')), 'Material › Bestand shows «Lebenslauf» with the first article');
$check(str_contains($measure, esc_html__('Measurement series', 'taxmod-stock')) && str_contains($measure, esc_html__('Mean', 'taxmod-stock')), 'Material › Bestand shows «Messreihen» with the mean');
$check(count($stock->lifeOfLots([$first])[$first] ?? []) >= 3, 'the life history of a lot: its booking and its two recorded tests', wp_json_encode(array_column($stock->lifeOfLots([$first])[$first] ?? [], 'what')));

update_option(StockService::OPTION, $saved);
echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
