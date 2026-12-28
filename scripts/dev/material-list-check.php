<?php declare(strict_types=1);

/**
 * The material list (his screenshot 2026-11-21 17:14 «boar eh was für ne anzeige»): a narrow actions column of its own,
 * group and place a share each, and the Umbuchen square in every row with stock — locked where several lots lie, drawn by
 * the same building block as the active one (D-1511 rule 3). D-1568: the search also finds the other names of a material,
 * read once for the list; without the field in the structure the list runs as before.
 *
 *     php scripts/dev/material-list-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$root = dirname(__DIR__, 2);
$page = (string) file_get_contents($root . '/src/WordPress/Admin/StockPage.php');
$structure = (string) file_get_contents($root . '/src/Core/Structure.php');
$red  = 0;

foreach ([
    'the list does not name its narrow actions column'    => str_contains($page, 'ListView::onePage(count($units), self::PER_PAGE), self::MATERIAL_ACTIONS)'),
    // Live-Check 7 (706 px): name, group and place share the rest; the picture gives way when narrow.
    // Plan 2.0 (Stefan 23.12.): the group stands between number and name under Stammdaten; in «Bestand» (Stefan 28.12.) number,
    // picture, name, group. The place is shown from «Bestand» only.
    'group keeps a share of its own'                       => str_contains($page, "new ListColumn('group', __('Group', 'taxmod-stock'), ! (\$stockView && \$parts !== []));"),
    'Bestand orders number, picture, name, group'          => str_contains($page, '$stockView ? [$number, ...$image, $nameCol, $groupCol] : [...$image, $number, $groupCol, $nameCol]'),
    'place keeps a share of its own'                       => str_contains($page, "new ListColumn('places', __('Storage place', 'taxmod-stock'), \$stockView);"),
    'the picture does not give way when narrow'            => str_contains($page, "'width' => '56px', 'filterable' => false] + \$narrow)"),
    'the actions column is wider than four squares'        => str_contains($page, "private const MATERIAL_ACTIONS = '10.5em';"),
    // ⚠️ Changed with Stefan's word 03.12. «auch klappt die umbuchung bei mehreren positionen nicht»: the square of several lots is
    // no longer locked — it moves every lot to one place (was: locked, «unten je Posten umbuchen», D-1511 rule 3).
    'several lots leave the Umbuchen square out'           => str_contains($page, 'count($held) > 1 => $this->wholeTransferDialog($id, $held, $places)'),
    // D-1568: the other names come in one read for the whole list (CD-7), and only where the structure names the field.
    'the search does not read the other names once for the list' => str_contains($page, "\$this->stock->fieldWords(array_keys(\$all), ['thing_aliases'])['thing_aliases'] ?? []"),
    'a row does not carry its other names as search words'       => str_contains($page, "'words' => isset(\$aliases[\$id]) ? [\$aliases[\$id]] : []"),
    // F26 (Stefan 17.12.2026 22:31): «Neues Material» on every material list, not only «Kopieren».
    'F26: a material list offers no «Neues Material»'          => str_contains($page, "\$create = \$this->createDrawn ? '' : \$this->newMaterialDialog(\$group);") && str_contains($page, "'booking', 'materialanlegen'"),
    'F26: «Neues Material» does not open the new material'     => str_contains($page, "'materialanlegen' => ['material', ['thing' => \$copy, 'view' => 'bearbeiten']],"),
    'F26: Gruppenbestand has no «Neues Material» beside «Neue Untergruppe»' => str_contains($page, '$bar      = array_values(array_filter([$newGroup, $newThing]));'),
    'the other names are not an optional structure field'        => str_contains($structure, "        'thing_aliases',\n"),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "material-list-check: green\n" : "material-list-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
