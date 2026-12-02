<?php declare(strict_types=1);

/**
 * Redundanz-Befund R4 (02.12.): a number on a module page is drawn by `ListPage::number`, not by a page's own formatter, and
 * a price keeps the decimals it was stored with (0,492 €, never 0,49 €). Without WordPress.
 *
 *     php scripts/dev/number-format-check.php
 */

$root = dirname(__DIR__, 2) . '/src/WordPress';
$red  = 0;

// Admin pages show numbers; the services below write the stored form with a point, which is no display (as the PDF numbers).
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/Admin', FilesystemIterator::SKIP_DOTS));

foreach ($files as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }

    $code = (string) file_get_contents($file->getPathname());
    $name = substr($file->getPathname(), strlen($root) + 1);

    if (preg_match('/function\s+number\s*\(/', $code) === 1) {
        printf("  FAIL %s: own number formatter, use ListPage::number\n", $name);
        $red++;
    }

    if (preg_match('/number_format(?:_i18n)?\s*\(/', $code) === 1) {
        printf("  FAIL %s: number_format, use ListPage::number\n", $name);
        $red++;
    }
}

$prices = [
    'Admin/StockPage.php'   => ['ListPage::number((float) $amount, 4)', 'ListPage::number((float) $netEach * $count, 4)', "ListPage::number(\$p['price'], 4)"],
    'Admin/InboundPage.php' => ['ListPage::number($amount, 4)'],
];

foreach ($prices as $file => $needles) {
    $code = (string) file_get_contents("{$root}/{$file}");

    foreach ($needles as $needle) {
        if (! str_contains($code, $needle)) {
            printf("  FAIL %s: price not shown with 4 decimals (%s)\n", $file, $needle);
            $red++;
        }
    }
}

echo $red === 0 ? "green\n" : "{$red} red\n";
exit($red === 0 ? 0 : 1);
