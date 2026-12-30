<?php declare(strict_types=1);
/**
 * Stefan 30.12.2026 («oben intern und unten Lieferant, dann ist eindeutig, für was der Link ist»): every table with order items names
 * order item and order through the one TwoWayCell — material › purchasing, material › stock (lots), the order's page, goods in.
 *
 *     php scripts/dev/two-way-cell-check.php
 *
 * Reads the sources only; the drawn cells are covered by inbound-check.php and stock-check.php on a WordPress.
 */

$root = dirname(__DIR__, 2);
$bad  = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$cell    = (string) file_get_contents($root . '/src/WordPress/Admin/TwoWayCell.php');
$stock   = (string) file_get_contents($root . '/src/WordPress/Admin/StockPage.php');
$inbound = (string) file_get_contents($root . '/src/WordPress/Admin/InboundPage.php');
$css     = (string) file_get_contents($root . '/assets/logistics-shell.css');

$pruefe(str_contains($cell, "__('internal', 'taxmod-stock')") && str_contains($cell, "__('Supplier', 'taxmod-stock')") && str_contains($cell, '\Taxmod\WordPress\Admin\Link::to('), 'the cell: «intern» above «Lieferant», each through Link::to (new tab for the supplier)');
$pruefe(str_contains($css, '.taxmod-stock-two-way{') && ! preg_match('/style="/', $cell), 'its look in the central CSS, no inline style');
$pruefe(preg_match('/function purchaseView\(int \$thing\).*?TwoWayCell::purchase\(.*?TwoWayCell::order\(/s', $stock) === 1 && ! str_contains($stock, "[__('Vendor', 'taxmod-stock')]"), 'material › purchasing: order item and order two-way, no shop column');
$pruefe(substr_count($stock, 'TwoWayCell::') >= 4, 'material › stock (lots) and the goods-in row use the cell too');
$pruefe(preg_match('/function purchaseCell\(.*?TwoWayCell::purchase\(/s', $inbound) === 1 && preg_match('/function orderCell\(.*?TwoWayCell::order\(/s', $inbound) === 1, 'the order\'s page and the goods-in order column use the cell');

echo $bad === 0 ? "All good.\n" : "{$bad} failed.\n";
exit($bad === 0 ? 0 : 1);
