<?php declare(strict_types=1);

/**
 * D-1695 in the stock (Idealbild W1-06, item 4): the dialogs that make a material or a contact show the ones that look like it,
 * asked from the modeller's one rule; the hint is read only and its links stay in the Logistik module.
 *
 *     php scripts/dev/similar-hint-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$root    = dirname(__DIR__, 2);
$read    = static fn (string $file): string => (string) file_get_contents($root . '/' . $file);
$stock   = $read('src/WordPress/Admin/StockPage.php');
$hint    = $read('src/WordPress/Admin/SimilarHint.php');
$service = $read('src/WordPress/StockService.php');
$plugin  = $read('src/WordPress/Plugin.php');
$answer  = substr($hint, (int) strpos($hint, 'public function answer()'));
$red     = 0;

foreach ([
    'the receipt\'s «Neues Material» asks'                       => str_contains($stock, "SimilarHint::element('material', 'newname[' . \$purchase . ']', \$label, "),
    // Stefan 20.12.: the count's and the set's «Neues Material» are one dialog (newThingFields), asked as the name is typed.
    'the count\'s «+ Neues Material» asks as the name is typed' => str_contains($stock, "SimilarHint::element('material', \$name)") && str_contains($stock, "\$this->newThingFields('taxmod-stock-count-new-' . \$row, 'rows[' . \$row . '][group]', 'rows[' . \$row . '][name]'"),
    'no hint markup goes into an escaped hint (e2e 20261204-072647-s3)' => preg_match("/'hint'\\s*=>[^\\n]*SimilarHint::element/", $stock) !== 1,
    '«+ Neuer Kontakt» asks as the name is typed'               => str_contains($read('src/WordPress/Admin/ContactsPage.php'), "SimilarHint::element('contact', 'name')"),
    'the answer has its admin-post handler'                     => str_contains($plugin, "'admin_post_' . \\TaxmodStock\\WordPress\\Admin\\SimilarHint::ACTION"),
    'the answer asks the right before the nonce'                => strpos($answer, 'Rights::VIEW') < strpos($answer, 'Acts::ajaxNonce'),
    'one rule: the modeller\'s filter, no comparison here'      => str_contains($service, "apply_filters('taxmod_similar_records'") && ! str_contains($service, 'levenshtein') && ! str_contains($service, 'similar_text'),
    'the part-number fields are read in one ask'                => substr_count($service, "ModelGateway::ask('fields'") === 0 && substr_count($service, '->fieldsPointingAt(') === 1,
    // Design-Nachtcheck 20.12. (G6, D-1186): abilities only through the stock's ModelGateway.
    'no ability is asked outside the gateway'                   => ! str_contains($service, 'wp_get_ability(') && substr_count((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/ModelGateway.php'), 'wp_get_ability(') >= 1,
    'material links go to the Logistik module'                  => str_contains($answer, "StockPage::thingUrl(\$h['record'], 'bestand')") && ! str_contains($answer, "'page' => 'taxmod'"),
    'the hint writes nothing'                                   => ! str_contains($answer, 'modelWrite') && ! str_contains($answer, 'serially'),
    'the gate asks at least the modeller of D-1695'             => preg_match("/MIN_MODELLER = '([0-9A-Za-z.-]+)'/", $plugin, $gate) === 1 && version_compare($gate[1], '0.2.327', '>=') && str_contains($plugin, 'Plugin::VERSION, self::MIN_MODELLER, \'<\')'),
] as $what => $green) {
    echo ($green ? '  OK   ' : '  FAIL ') . $what . "\n";
    $red += $green ? 0 : 1;
}

echo $red === 0 ? "similar-hint-check: green\n" : "similar-hint-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
