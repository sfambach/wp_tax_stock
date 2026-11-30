<?php declare(strict_types=1);

/**
 * «Aus Bestand wählen» (Stefan 30.11.): the hits stay when the field loses focus or one is chosen, a chip alone shows its hits
 * at once and again on focus, and every hit says where it lies free.
 *
 *     php scripts/dev/picker-hits-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$root   = dirname(__DIR__, 2);
$picker = (string) file_get_contents($root . '/src/WordPress/Admin/MaterialPicker.php');
$page   = (string) file_get_contents($root . '/src/WordPress/Admin/StockPage.php');
$red    = 0;

foreach ([
    'the hits close when the picker\'s field loses focus' => str_contains($picker, 'f.addEventListener("blur",function(){if(d.mode!=="pick"){'),
    'choosing a hit closes the others'                   => ! str_contains($picker, 'show(false);chosen=h;'),
    'a chip alone shows no hits on focus'                 => str_contains($picker, 'if(rows.length&&(f.value.trim()!==""||chips.length)){show(true);}'),
    'a chip does not search when the picker opens'        => str_contains($picker, 'if(d.mode==="pick"&&chips.length){search();}}'),
    'a hit does not say where it lies'                    => str_contains($picker, 'el("span","m is-where",h.where||d.noPlace)') && str_contains($picker, "['where' => 1, 'except' =>"),
    'the search does not answer where a hit lies'         => str_contains($page, "\$this->freeWhere(\$ids,") && str_contains($page, '$this->stock->freeStockByPlace($things, $except, $within)'),
    // Stefan 30.11. «hier brauchen wir den Baum in der Bestandsübersicht … dann übernehme ich das Material».
    'the picker\'s hits stand in no tree'               => str_contains($picker, 'head=el("li","is-node")') && str_contains($page, '$this->stock->groupPaths($ids)'),
    'a picker cannot hand on the material alone'          => str_contains($picker, "\$materialOnly = ! empty(\$args['material_only']);") && str_contains($picker, 'if(d.only==="material"){material(h);return;}places(h);'),
    'a picker without place and quantity breaks its script' => str_contains($picker, 'var label=pick&&pick.querySelector(".taxmod-material-search-qty-label");if(label){'),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "picker-hits-check: green\n" : "picker-hits-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
