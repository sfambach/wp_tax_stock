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
    'the picker shows no hits on focus'                   => str_contains($picker, 'if(rows.length&&(d.mode==="pick"||f.value.trim()!==""||chips.length)){show(true);}'),
    'the picker does not search when it opens, or already as the page loads' => str_contains($picker, 'if(d.mode==="pick"&&window.IntersectionObserver){var seen=new IntersectionObserver(') && ! str_contains($picker, 'if(d.mode==="pick"){search();}}'),
    // Stefan 30.11. MF-R020: with the chips removed only the preferred stayed; now the wanted material's branch shows.
    'no chip and no word show nothing in the picker'      => str_contains($picker, '&&d.mode!=="pick"){show(false);return;}') && str_contains($page, '$this->stock->branchStock($preferred, $many)'),
    'a chip cannot name the group'                        => str_contains((string) file_get_contents($root . '/src/WordPress/StockService.php'), "\$rule->keeps(\$hit['word'] . \\Taxmod\\Core\\Renderer\\SummaryRenderer::SEPARATOR . \$hit['node'], \$chips)"),
    'the picker\'s hits stand in no tree'                 => str_contains($picker, 'head=el("li","is-node")') && str_contains($page, '$this->stock->groupPaths($ids)'),
    // Stefan 30.11. 19:34 «einen Bestand wählst du aus … ein Bestand besteht ja aus Material, Ort»; the amount is the module's.
    'stock reserved elsewhere shows in the picker'       => str_contains($page, "(\$where[(int) \$hit['id']] ?? []) !== []"),
    'a hit does not carry its stocks'                     => str_contains($page, "['places' => \$where[(int) \$hit['id']] ?? []]") && str_contains($page, '$this->stock->freeStockByPlace($things, $except, $within, $for)'),
    'a stock is not taken with one click'                 => str_contains($picker, 'b.addEventListener("click",function(e){e.preventDefault();e.stopPropagation();take(h,p);});'),
    // Stefan 30.12. «Da sollten wir eine Zahl angeben»: a quantity only where the use asks for one, from the modeller that sends it.
    'the picker hands on more than thing and place'       => str_contains($picker, 'var v={thing:h.id,place:p.place};') && str_contains($picker, "(\$amount === null ? '' : '<input type=\"hidden\" class=\"taxmod-material-search-out\" data-part=\"quantity\""),
    // Live-Check 66: every search went out twice (open + focus), and «16 elektrolyt» came in the database's order.
    'a search goes out twice when the picker opens'       => str_contains($picker, 'else if(d.mode==="pick"&&!ask){search();}'),
    'the material search is not ordered by its words'     => str_contains((string) file_get_contents($root . '/src/WordPress/StockService.php'), '\\Taxmod\\Core\\Listing\\SearchRank::ordered($ids, $labels, $words,'),
    // Stefan 01.12. 08:29/08:32: a search the server refused looked like an empty one, and a stock taken from a project place vanished.
    'a failed search looks like an empty one'             => ! str_contains($picker, 'if(d.failed)') && str_contains($picker, 'function failed(){') && str_contains($picker, 'else{failed();}') && str_contains($page, 'data-failed="'),
    'the places of a taken stock leave out the project'   => str_contains((string) file_get_contents($root . '/src/WordPress/Plugin.php'), "absint(\$args['except'] ?? 0), absint(\$args['within'] ?? 0));"),
    // Live-Check 02.12. («Falsches Material»): every entry of an opened group ended on «· 149000104424», the group's id.
    'an opened group shows the id of its group'           => str_contains($page, "['node' => (string) (\$tree[\$hit['node']]['name'] ?? '')] + \$hit"),
    // Stefan 03.12. «beim zweiten Mal taucht die Box nicht in der Suche auf»: the Umbuchen dialog names the place it leaves out.
    'the Umbuchen dialog hides its own place silently' => str_contains($page, "__('The place where the lot lies now cannot be chosen: %s.', 'taxmod-stock')"),
    // Stefan 03.12. «auch klappt die umbuchung bei mehreren positionen nicht»: a material held as several lots moves from its row.
    'a material with several lots cannot be moved from its row' => str_contains($page, 'count($held) > 1 => $this->wholeTransferDialog($id, $held, $places)')
        && str_contains($page, "'taxmod-stock-transfer-all-' . \$thing"),
    // Stefan 03.12. «Wählen: Bauteile»: the place dialog was named after the first place of the tree.
    'a place dialog is named after the first place' => str_contains((string) file_get_contents($root . '/src/WordPress/StockService.php'), "'title'        => \$title !== '' ? \$title : __('Storage place', 'taxmod-stock'),")
        && substr_count($page, "title: __('Target storage place', 'taxmod-stock')") === 5,
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "picker-hits-check: green\n" : "picker-hits-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
