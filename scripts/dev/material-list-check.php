<?php declare(strict_types=1);

/**
 * The material list (his screenshot 2026-11-21 17:14 «boar eh was für ne anzeige»): a narrow actions column of its own,
 * group and place a share each, and the Umbuchen square in every row with stock — locked where several lots lie, drawn by
 * the same building block as the active one (D-1511 rule 3). D-1568: the search also finds the other names of a material,
 * read once for the list; without the field in the structure the list runs as before.
 *
 * Reads the source; given a WordPress folder (argument or WP_ROOT) also renders the list to check what a search reads (#856).
 *
 *     php scripts/dev/material-list-check.php [path/to/wordpress]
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

// Prüftor 28.12. (#856): with a search the list reads only the materials that can match. On a real WordPress: a search by name
// reads the book lines of its candidates only, and the search still finds a material by its Bauform and a row by its quantity.
$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '');

if ($wordpress !== '' && is_readable(rtrim($wordpress, '/') . '/wp-load.php')) {
    define('WP_USE_THEMES', false);
    require rtrim($wordpress, '/') . '/wp-load.php';
    require (getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler') . '/scripts/dev/lib/no-write.php';
    require_once ABSPATH . 'wp-admin/includes/template.php';
    wp_set_current_user(1);

    $service = static fn (): \TaxmodStock\WordPress\StockService => new \TaxmodStock\WordPress\StockService();
    $s       = $service()->structure();
    $book    = [$s->node('line'), $s->node('transaction')];
    // What the book's lines and Vorgänge streamed so far — the node's whole read streams every value row of it.
    $streamed = static function () use ($book): int {
        $rows = 0;

        foreach (\Taxmod\WordPress\Persistence\Query::streamed() as $key => $read) {
            foreach ($book as $node) {
                $rows += preg_match('/#' . $node . '\b/', $key) === 1 ? $read['rows'] : 0;
            }
        }

        return $rows;
    };
    $page = static function (array $get): string {
        $_GET = ['page' => \TaxmodStock\WordPress\Admin\StockPage::PAGE, 'tab' => 'material'] + $get;

        return (new \TaxmodStock\WordPress\Admin\StockPage())->render();
    };
    $found = static fn (string $html, int $thing): bool => str_contains($html, '>' . $thing . '</a></td>') || str_contains($html, 'taxmod-stock-row-' . $thing . '"');
    $stockView = [\TaxmodStock\WordPress\Admin\StockPage::ASKS_STOCK => '1'];

    // First, before anything has read the book: a name that stands in no place path, searched in «Bestand».
    $places = implode("\n", $service()->places());
    $named  = 0;
    $word   = '';

    foreach ($service()->things()->all() as $id => $unused) {
        $word = (string) $service()->things()->word((int) $id);

        if (mb_strlen($word) >= 6 && ! preg_match('/^[\d.,\/*?+-]+$/u', $word) && stripos($places, $word) === false) {
            $named = (int) $id;
            break;
        }
    }

    $html   = $page(['s' => $word] + $stockView);
    $read   = $streamed();
    $wholly = (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM ' . \Taxmod\WordPress\Persistence\Schema::table('relation_records') . ' w JOIN '
        . \Taxmod\WordPress\Persistence\Schema::table('node_records') . ' r ON w.node_record_id = r.id WHERE r.relation_id = 0 AND r.node_id IN (' . implode(',', array_map('intval', $book)) . ')');

    // Then a material of its own: a Bauform of its own and a quantity no other row has.
    $apply  = static fn (array $changes): array => (array) wp_get_ability('taxmod/apply')->execute(['changes' => $changes]);
    $door   = new \Taxmod\WordPress\ModelDoor();
    $parts  = $door->targetOf($s->field('lot_thing'));
    $made   = $apply([
        ['op' => 'create_node', 'ref' => 'forms', 'name' => '__ml Bauformen', 'parent' => $parts],
        ['op' => 'create_node', 'ref' => 'form', 'name' => '__mlGehaeuse77', 'parent' => '@forms'],
    ])['refs'] ?? [];
    $field  = (int) ($apply([['op' => 'add_field', 'ref' => 'f', 'node' => (string) $parts, 'name' => '__ml Bauform', 'target' => (int) $made['forms'], 'kind' => 'aggregation', 'multiplicity' => '0..1']])['refs']['f'] ?? 0);
    $option = (array) get_option(\TaxmodStock\WordPress\StockService::OPTION);
    $option['fields']['thing_form'] = $field;
    update_option(\TaxmodStock\WordPress\StockService::OPTION, $option);
    $create = static fn (int $node, string $label): int => (int) ($door->write([['op' => 'create_record', 'node' => $node, 'values' => [(string) $s->field('label') => $label]]])['applied'][0]['id'] ?? 0);
    $place  = $create($s->node('location'), '__ml Fach A');
    $thing  = $create($parts, '__mlRegler93');
    $apply([['op' => 'set_values', 'record' => (string) $thing, 'values' => [(string) $field => (string) $made['form']]]]);
    $service()->bookCorrection([['thing' => $thing, 'place' => $place, 'quantity' => '9137']], '__ml in', '2026-12-28');

    foreach ([
        "a search for a name reads the whole book ({$read} of {$wholly} line and Vorgang values, «{$word}»)" => $named > 0 && $found($html, $named) && $read < $wholly,
        'a search for the Bauform does not find the material'  => $found($page(['s' => '__mlGehaeuse77']), $thing),
        'a search for the quantity does not find the row'      => $found($page(['s' => '9137'] + $stockView), $thing),
        'a search for the name does not find the material'     => $found($page(['s' => '__mlRegler93'] + $stockView), $thing),
    ] as $what => $green) {
        if (! $green) {
            echo "FAIL {$what}\n";
            $red++;
        }
    }
} else {
    echo "material-list-check: no WordPress given, the search claims are left out\n";
}

echo $red === 0 ? "material-list-check: green\n" : "material-list-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
