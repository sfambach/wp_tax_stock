<?php declare(strict_types=1);

/**
 * D-933, D-1022 (check 105, 02.12.): the material's «Käufe» show «Preis je Stück» and «Einstandspreis je Stück» each under
 * its own name, as the Wareneingang does, and a missing total is Menge × Preis je Stück — never × the landed price, which
 * holds the shares of shipping and fees. Without WordPress.
 *
 *     php scripts/dev/purchase-prices-check.php
 */

$code = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php');
$red  = 0;

$needles = [
    "[__('Preis je Stück', 'taxmod-stock'), GridMarkup::NUMBER], [__('Einstandspreis je Stück', 'taxmod-stock'), GridMarkup::NUMBER], [__('Gesamtpreis', 'taxmod-stock'), GridMarkup::NUMBER]]" => 'columns «Preis je Stück | Einstandspreis je Stück | Gesamtpreis»',
    "\$net      = \$purchases->first(\$id, \$s->field('purchase_unit_price'));"                                                                                                  => '«Preis je Stück» read from the purchase unit price',
    "esc_html(\$amountOf(\$net)),\n                esc_html(\$amountOf(\$unit)),"                                                                                              => 'net before landed in the row',
    'ListPage::number((float) $netEach * $count, 4)'                                                                                                                       => 'total without its own = Menge × Preis je Stück',
];

foreach ($needles as $needle => $what) {
    if (! str_contains($code, $needle)) {
        printf("  FAIL StockPage.php: %s\n", $what);
        $red++;
    }
}

echo $red === 0 ? "green\n" : "{$red} red\n";
exit($red === 0 ? 0 : 1);
