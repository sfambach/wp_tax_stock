<?php declare(strict_types=1);

/**
 * D-1637 «Falsches Material» (Stefan 2026-12-02 «Ja, und bauen»): every lot row of «Bestand» and «Platzbestand» has the icon
 * button with its tooltip, both lists offer it as a bulk choice, the material comes from the one tree dialog (D-1619, materials
 * only), and the handler books both kinds through the one service method.
 *
 *     php scripts/dev/material-change-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$root    = dirname(__DIR__, 2);
$page    = (string) file_get_contents($root . '/src/WordPress/Admin/StockPage.php');
$service = (string) file_get_contents($root . '/src/WordPress/StockService.php');
$red     = 0;

foreach ([
    'a lot row of «Bestand» has no «Falsches Material»'      => str_contains($page, "' ' . \$this->materialChangeDialog(\$thing, \$lot) . ' ' . \$this->lotLabel("),
    'a lot row of «Platzbestand» has no «Falsches Material»' => str_contains($page, "' ' . \$this->materialChangeDialog(\$thing, \$lot, \$place)"),
    'the icon button has no tooltip'                          => str_contains($page, "ListPage::dialogAction(\$switch, __('Falsches Material', 'taxmod-stock'),"),
    '«Platzbestand» has no bulk «Falsches Material …»'        => str_contains($page, "\$this->lotActions(self::PLACE_FORM) + \$this->materialChangeAsk(self::PLACE_FORM)"), // Massenaktionen 02.12.: the place acts come from lotActions()
    '«Bestand» has no bulk «Falsches Material …»'             => str_contains($page, "\$this->materialChangeAsk(self::LOT_FORM)"),
    'the material is not chosen in the one tree dialog'       => str_contains($page, "RecordPick::remote('material', null, ''") && str_contains($page, "'search' => \$address(self::THING_SEARCH), 'branch' => \$address(self::THING_BRANCH)"),
    'the handler does not book one lot'                       => str_contains($page, "'materialwechsel' => \$this->stock->changeLotMaterial([absint(\$_POST['lot'] ?? 0)]"),
    'the handler does not book the ticked lots'               => str_contains($page, "'sammelmaterialwechsel' => \$this->stock->changeLotMaterial("),
    'the service does not write in one act'                   => str_contains($service, "return \$this->model->write(\\TaxmodStock\\Core\\MaterialChange::changes("),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "material-change-check: green\n" : "material-change-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
