<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Contacts;

/** D-1184: Logistik › Kontakte — the contacts of a node of the contact branch and every node below it. */
final class ContactsTest extends TestCase
{
    /** @return array<int, array{name: string, parent: int, hidden: bool}> */
    private static function tree(): array
    {
        return [
            3083 => ['name' => 'Kontakt', 'parent' => 1, 'hidden' => false],
            13   => ['name' => 'Organisation', 'parent' => 3083, 'hidden' => false],
            100  => ['name' => 'Lieferant', 'parent' => 13, 'hidden' => false],
            101  => ['name' => 'Alt', 'parent' => 13, 'hidden' => true],
            102  => ['name' => 'Unter Alt', 'parent' => 101, 'hidden' => false],
            14   => ['name' => 'Person', 'parent' => 3083, 'hidden' => false],
        ];
    }

    #[Test]
    public function a_node_holds_its_own_contacts_and_those_below_it_but_not_beside_or_hidden(): void
    {
        $records = [13 => [1 => 'Reichelt'], 100 => [2 => 'Mouser'], 102 => [3 => 'Versteckt'], 14 => [4 => 'Stefan Fambach']];
        $rows    = Contacts::rows(self::tree(), 3083, 13, $records, [2 => 3]);

        self::assertSame([2, 1], array_column($rows, 'id'), 'sorted by name, Person and the hidden branch left out');
        self::assertSame('Organisation ▸ Lieferant', $rows[0]['group']);
        self::assertSame(3, $rows[0]['sources']);
        self::assertSame(0, $rows[1]['sources']);
        self::assertSame([2, 1, 4], array_column(Contacts::rows(self::tree(), 3083, 3083, $records, []), 'id'), 'the root holds every visible contact');
    }

    #[Test]
    public function the_search_looks_at_name_group_and_number(): void
    {
        $records = [13 => [1 => 'Reichelt'], 100 => [2 => 'Mouser']];

        self::assertSame([2], array_column(Contacts::rows(self::tree(), 3083, 3083, $records, [], 'liefer', static fn (string $text, string $term): bool => mb_stripos($text, $term) !== false), 'id'));
        self::assertSame([1], array_column(Contacts::rows(self::tree(), 3083, 3083, $records, [], 'reich', static fn (string $text, string $term): bool => mb_stripos($text, $term) !== false), 'id'));
        self::assertSame([2], array_column(Contacts::rows(self::tree(), 3083, 3083, $records, [], '2', static fn (string $text, string $term): bool => mb_stripos($text, $term) !== false), 'id'));
    }

    #[Test]
    public function a_contact_shows_its_roles_and_the_search_finds_them(): void
    {
        $records = [13 => [1 => 'Reichelt'], 100 => [2 => 'Mouser']];
        $names   = [501 => 'Lieferant', 502 => 'Hersteller', 503 => 'Kunde'];
        $roles   = [1 => Contacts::roles(['502', '501', '999'], $names)];
        $rows    = Contacts::rows(self::tree(), 3083, 3083, $records, [], '', null, $roles);

        self::assertSame('Lieferant, Hersteller', $rows[1]['roles'], 'in the order of the choice list, an unknown constant left out');
        self::assertSame('', $rows[0]['roles']);
        self::assertSame([1], array_column(Contacts::rows(self::tree(), 3083, 3083, $records, [], 'herst', static fn (string $text, string $term): bool => mb_stripos($text, $term) !== false, $roles), 'id'));
        self::assertSame('', Contacts::roles([], $names));
    }

    #[Test]
    public function a_hidden_or_unknown_node_has_no_branch(): void
    {
        self::assertSame([], Contacts::branch(self::tree(), 101));
        self::assertSame([], Contacts::branch(self::tree(), 999));
    }

    #[Test]
    public function a_person_is_named_first_name_then_name_and_a_nameless_record_by_its_number(): void
    {
        self::assertSame('Stefan Fambach', Contacts::displayName('Fambach', 'Stefan', 4));
        self::assertSame('Reichelt', Contacts::displayName('Reichelt', '', 1));
        self::assertSame('#7', Contacts::displayName(' ', '', 7));
    }

    #[Test]
    public function the_menu_lists_the_nodes_below_the_root_and_a_node_with_children_heads_its_group(): void
    {
        $menu = Contacts::menu(self::tree(), 3083);

        self::assertSame([13, 100, 14], array_column($menu, 'node'), 'tree order, the hidden branch left out');
        self::assertSame(['node' => 13, 'label' => 'Organisation', 'path' => ['Organisation'], 'head' => true], $menu[0]);
        self::assertSame(['Organisation'], $menu[1]['path']);
        self::assertFalse($menu[1]['head']);
        self::assertSame([], $menu[2]['path']);
    }

    #[Test]
    public function a_count_holds_the_contacts_of_the_node_and_of_those_below_it(): void
    {
        $counts = Contacts::counts(self::tree(), [['node' => 13], ['node' => 100], ['node' => 100], ['node' => 14]]);

        self::assertSame(3, $counts[13]);
        self::assertSame(2, $counts[100]);
        self::assertSame(1, $counts[14]);
        self::assertSame(4, $counts[3083]);
        self::assertSame([13 => 'Organisation', 14 => 'Person'], Contacts::childrenOf(self::tree(), 3083));
    }
}
