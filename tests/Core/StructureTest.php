<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Structure;

/** A stored structure that is the bundled one reads the ids a release added; another site's stays as pasted. */
final class StructureTest extends TestCase
{
    #[Test]
    public function the_bundled_ids_complete_only_the_same_structure(): void
    {
        $bundled = ['nodes' => ['order' => 6, 'lot' => 2], 'fields' => ['order_status' => 10, 'lot_tested_on' => 11], 'values' => ['test_ok' => 12]];
        $same    = ['nodes' => ['order' => 6, 'lot' => 2], 'fields' => ['order_status' => 10]];
        $other   = ['nodes' => ['order' => 7, 'lot' => 2], 'fields' => ['order_status' => 10]];

        self::assertSame(11, Structure::completed($same, $bundled)['fields']['lot_tested_on']);
        self::assertSame(12, Structure::completed($same, $bundled)['values']['test_ok']);
        self::assertSame($other, Structure::completed($other, $bundled), 'one id differs: another site');
        self::assertSame([], Structure::completed([], $bundled), 'nothing pasted yet: nothing guessed');
    }

    #[Test]
    public function a_copy_of_the_site_whose_newest_keys_got_other_ids_is_still_the_site(): void
    {
        $bundled = ['nodes' => [], 'fields' => ['firm_cart_head' => 9001, 'firm_cart_line' => 9002, 'inbound_only' => 77], 'values' => []];
        $stored  = ['nodes' => [], 'fields' => ['firm_cart_head' => 5001, 'firm_cart_line' => 5002], 'values' => []];

        for ($i = 0; $i < 30; ++$i) {
            $bundled['fields']['f' . $i] = 100 + $i;
            $stored['fields']['f' . $i]  = 100 + $i;
        }

        $read = Structure::completed($stored, $bundled);
        self::assertSame(77, $read['fields']['inbound_only'] ?? null, 'Prüftor 05.12.: the bundled roles stay, the check counts again');
        self::assertSame(5001, $read['fields']['firm_cart_head'], 'the copy keeps its own id');

        $stored['fields']['f0'] = 1;
        $stored['fields']['f1'] = 2;
        self::assertSame($stored, Structure::completed($stored, $bundled), '4 of 32 different: another site');
    }

    #[Test]
    public function the_shared_role_table_still_gives_its_roles_when_one_new_key_of_the_copy_differs(): void
    {
        // Earth slot 3, 05.12.: firm_cart_head set to the copy's own id → «Platzfunktion» from the role table fell away, 0 instead of 24.
        $roles  = ['nodes' => [], 'fields' => ['firm_cart_head' => 149000111755, 'place_function' => 4242], 'values' => []];
        $stored = ['nodes' => [], 'fields' => ['firm_cart_head' => 149000111722], 'values' => []];

        for ($i = 0; $i < 25; ++$i) {
            $roles['fields']['f' . $i]  = 100 + $i;
            $stored['fields']['f' . $i] = 100 + $i;
        }

        $read = Structure::completed($stored, $roles);
        self::assertSame(4242, $read['fields']['place_function'] ?? null);
        self::assertSame(149000111722, $read['fields']['firm_cart_head']);
    }

    #[Test]
    public function the_bundled_file_reuses_no_former_key(): void
    {
        $bundled = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/structure-live.json'), true);
        $former  = (new \ReflectionClassConstant(Structure::class, 'FORMER_KEYS'))->getValue();

        foreach ($former as $group => $keys) {
            self::assertSame([], array_values(array_intersect(array_keys($keys), array_keys($bundled[$group] ?? []))), 'a former key in ' . $group . ' makes an old pasted structure read as another site');
        }
    }

    #[Test]
    public function the_kind_of_a_position_list_is_told_not_stored(): void
    {
        $s = Fixture::structure();

        self::assertFalse($s->composes('order_lines'), 'before the switch every list is an aggregation');
        self::assertTrue($s->withComposed(['order_lines', 'label'])->composes('order_lines'));
        self::assertFalse($s->withComposed(['order_lines', 'label'])->composes('label'), 'only position lists');
        self::assertSame($s->toArray(), $s->withComposed(['order_lines'])->toArray(), 'D-1097: the kind is the model\'s, never pasted with the ids');
    }
}
