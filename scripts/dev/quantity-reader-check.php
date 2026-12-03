<?php declare(strict_types=1);

/**
 * D-1656: the Lager reads and writes every quantity through one reader and one writer — {@see \TaxmodStock\Core\QuantityParts}.
 * D-1667: the Käufe-«Anzahl» and the Stücklisten-«Anzahl» too; neither is cut to a whole number (2,5 m stays 2,5).
 *
 * ⚠️ *A table read past the reader hands out a part id where a count is meant: «Menge» holds a unit value since D-1656, and
 * `(float)` of a part id is a stock of 149000…. A booking past the writer writes a plain number into a field of parts, which the
 * modeller refuses. Needs no WordPress; reads the source.*
 *
 *     php scripts/dev/quantity-reader-check.php
 */

$src   = dirname(__DIR__, 2) . '/src';
$bad   = 0;
$check = static function (bool $passed, string $what, string $detail = '') use (&$bad): void {
    echo ($passed ? '  ok   ' : '  FAIL ') . $what . ($passed || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $passed ? 0 : 1;
};

$reads    = [];
$bookings = [];
$writes   = [];
$casts    = [];
$buyers   = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }

    $lines = file((string) $file) ?: [];

    foreach ($lines as $i => $line) {
        $where = substr((string) $file, strlen($src) + 1) . ':' . ($i + 1);

        if (preg_match('/ModelDoor::shared\(\)->(records|valuesOf|tableOf|table)\(/', $line) === 1 && ! str_contains($line, 'quantitiesFolded(')) {
            $reads[] = $where;
        }

        if (str_contains($line, 'new Bookings(') && ! str_contains($line, 'quantityParts()')) {
            $bookings[] = $where;
        }

        // The value may follow on the next lines (a choice between refilling the held part and a new one).
        $value = $line . ($lines[$i + 1] ?? '') . ($lines[$i + 2] ?? '');

        if (preg_match("/field\('(line_quantity|set_content_quantity|calc_scrap_quantity|purchase_quantity|position_count)'\)(\] = |\)?\s*=>)/", $line) === 1
            && preg_match('/quantit(ies|yParts\(\))->(re)?written\(/', $value) !== 1) {
            $writes[] = $where;
        }

        if (preg_match("/\(int\)[^;]*field\('(purchase_quantity|position_count)'\)/", $line) === 1 && preg_match("/\(int\) \\\$(line|purchase|position)\b/", $line) !== 1 && ! str_contains($line, '(int) ceil(')) {
            $casts[] = $where;
        }

        if (str_contains($line, 'new Purchasing(') && ! str_contains($line, 'quantityParts()')) {
            $buyers[] = $where;
        }
    }
}

$check($reads === [], 'every table of records goes through the quantity reader (quantitiesFolded)', implode(', ', $reads));
$check($bookings === [], 'every Bookings is given the quantity writer', implode(', ', $bookings));
$check(count($writes) === 0, 'a quantity is written only through QuantityParts::written() or rewritten()', implode(', ', $writes));
$check($buyers === [], 'every Purchasing is given the quantity writer (D-1667)', implode(', ', $buyers));
$check($casts === [], 'no purchase or parts-list quantity is cut to a whole number (D-1667)', implode(', ', $casts));

echo $bad === 0 ? "\nAll checks passed.\n" : "\n$bad check(s) FAILED.\n";
exit($bad === 0 ? 0 : 1);
