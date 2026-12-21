<?php declare(strict_types=1);

/**
 * Stefan 21.12. «same look = same building block»: «New storage place» above the place tree opens its dialog through the
 * modeller's ListPage::dialogOpener, not through a hand-made <label class="button">.
 *
 *     php scripts/dev/place-opener-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$page   = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php');
$claims = [
    'the opener is ListPage::dialogOpener'      => str_contains($page, "ListPage::dialogOpener('taxmod-stock-new-place-0', __('New storage place', 'taxmod-stock'), ListPage::ICON_NEW)"),
    'no hand-made label opens the place dialog' => ! preg_match('/<label class="button[^"]*" for="taxmod-stock-new-place-/', $page),
];

$red = 0;
foreach ($claims as $what => $holds) {
    echo ($holds ? 'ok   ' : 'FAIL ') . $what . "\n";
    $red += $holds ? 0 : 1;
}

echo $red === 0 ? "place-opener-check: green\n" : "place-opener-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
