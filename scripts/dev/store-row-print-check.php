<?php declare(strict_types=1);
/**
 * Stefan 30.12.2026 («beim Einlagern … nicht die Frage nach dem Druck», «in der Position … nicht die gleichen Optionen wie in der
 * Übersicht»): the row's «Put away» asks for the label as «Put away ticked …» does and prints the new lots when ticked; the order
 * item's own page draws the very goods-in row of «Angekommen»/«Eingebucht» and its bookings come back there.
 *
 *     php scripts/dev/store-row-print-check.php
 *
 * Reads the sources only — the drawn row and the booking are covered by inbound-check.php on a WordPress.
 */

$root = dirname(__DIR__, 2);
$bad  = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$stock    = (string) file_get_contents($root . '/src/WordPress/Admin/StockPage.php');
$inbound  = (string) file_get_contents($root . '/src/WordPress/Admin/InboundPage.php');
$purchase = (string) file_get_contents($root . '/src/WordPress/Admin/PurchasePage.php');

$pruefe(preg_match('/function storeAsk\(.*?storeAskId\(\$formId\)/s', $stock) === 1 && str_contains((string) file_get_contents($root . '/assets/store-ask.js'), "'taxmod-stock-store-ask-' + form.id") && preg_match('/function storeAsk\(.*?ListPage::dialogAction\(/s', $stock) === 1
    && ! preg_match('/function storeRowButton\(.*?ListPage::dialogAction\(.*?function storeAsk/s', $stock), 'the form\'s one «Put away» question, opened for the row by store-ask.js; no dialog per row');
$pruefe(substr_count($stock, '$this->storeRowButton(') === 1 && substr_count($stock, '$this->storeAsk($formId)') === 2, 'the row draws «Put away» through storeRowButton(), each receipt form its one question');
$pruefe(str_contains($stock, "\$kind === 'positioneinlagern' && \$rowPurchase > 0 && ! empty(\$_POST[self::STORE_PRINT])") && is_file($root . '/assets/store-ask.js'), 'ticked in the question only, the row\'s booking prints the new lots\' labels');
$pruefe(preg_match('/array \$only = \[\], string \$return = \'\'/', $stock) === 1 && str_contains($stock, 'array_intersect_key($plans[$order], array_flip($only))'), 'receiptTable draws chosen purchases only');
$pruefe(preg_match('/RECEIPT_KINDS, true\) && \(\$own = self::returnUrl\(\(string\) \(\$_POST\[self::PURCHASE_RETURN\]/', $stock) === 1, 'a booking from the order item\'s page goes back there');
$pruefe(preg_match('/function purchaseRow\(int \$purchase, string \$return\).*?POSITION_STAGES.*?receiptTable\(.*?only: \[\$purchase\]/s', $inbound) === 1, 'InboundPage::purchaseRow() reuses the overview\'s row');
$pruefe(str_contains($purchase, "->purchaseRow(\$purchase, self::url(['kauf' => (string) \$purchase]))") && str_contains($purchase, "'details'   => \$row ."), 'the order item\'s page shows that row');

echo $bad === 0 ? "All good.\n" : "{$bad} failed.\n";
exit($bad === 0 ? 0 : 1);
