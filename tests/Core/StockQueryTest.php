<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\StockQuery;

final class StockQueryTest extends TestCase
{
    private const FIELDS = [
        1 => ['name' => 'Bauform', 'target' => 500, 'type' => 'node_ref', 'kind' => 'aggregation', 'records' => false],
        2 => ['name' => 'Bezeichnung', 'target' => 0, 'type' => 'text', 'kind' => 'composition', 'records' => false],
        3 => ['name' => 'Pins', 'target' => 0, 'type' => 'int', 'kind' => 'composition', 'records' => false],
        4 => ['name' => 'Hersteller', 'target' => 600, 'type' => 'node_ref', 'kind' => 'aggregation', 'records' => true],
        5 => ['name' => 'position', 'target' => 0, 'type' => 'int', 'kind' => 'setting', 'records' => false],
        6 => ['name' => 'Wert', 'target' => 700, 'type' => null, 'kind' => 'composition', 'records' => false],
    ];

    /** Stefan 19.12.: a choice matches below and above it, a text is contained, a number equal; settings and records are no condition. */
    #[Test]
    public function the_group_fields_become_conditions_of_the_modellers_query(): void
    {
        $fields = StockQuery::conditionFields(self::FIELDS);

        self::assertSame([1 => 'fits', 2 => 'contains', 3 => 'eq'], array_map(static fn (array $f): string => $f['op'], $fields));
        self::assertSame(
            [['field' => 1, 'op' => 'fits', 'value' => 512], ['field' => 3, 'op' => 'eq', 'value' => '8']],
            StockQuery::where($fields, [1 => '512', 2 => ' ', 3 => '8', 9 => 'x'])
        );
        self::assertSame([], StockQuery::where($fields, [1 => 'SOP']));
    }

    /** Stefan 19.12. «nicht was wir als Bestand haben, sondern in den Projekten»: the scopes keep what has something in one of them. */
    #[Test]
    public function the_scopes_keep_the_material_with_something_in_one_of_them(): void
    {
        $labels = [10 => 'NE555 SOP-8', 11 => 'LM358 SOP-8', 12 => 'MAX232 SOP-16'];
        $usage  = [11 => [['project' => 7, 'project_label' => 'P', 'revision' => 71, 'revision_label' => 'R1', 'count' => 2.0], ['project' => 8, 'project_label' => 'Q', 'revision' => 81, 'revision_label' => 'R1', 'count' => 1.0]]];
        $rows   = static fn (array $scopes): array => array_column(StockQuery::rows($labels, [10 => 5.0, 11 => 0.0], [10 => 2.0], [12 => 3.0], $usage, $scopes), 'thing');

        self::assertSame([11], $rows([StockQuery::SCOPE_PARTS]));
        self::assertSame([10], $rows([StockQuery::SCOPE_STOCK]));
        self::assertSame([11, 12], $rows([StockQuery::SCOPE_PARTS, StockQuery::SCOPE_ORDERED]));
        self::assertSame([11, 12, 10], array_column(StockQuery::rows($labels, [10 => 5.0], [10 => 2.0], [], $usage, []), 'thing'));

        $one = StockQuery::rows($labels, [10 => 5.0], [10 => 2.0], [], $usage, [])[2];
        self::assertSame([5.0, 3.0], [$one['stock'], $one['free']]);
        self::assertSame(3.0, StockQuery::rows($labels, [], [], [], $usage, [StockQuery::SCOPE_PARTS])[0]['needed']);
        self::assertSame([StockQuery::SCOPE_PARTS], StockQuery::scopes(['stuecklisten', 'x']));
    }
}
