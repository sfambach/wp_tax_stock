<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Conformity;

/** Plan 2.0 N7: the conformity documents of a material, picked from its sources by the category the structure names. */
final class ConformityTest extends TestCase
{
    private static function source(int $id, int $category, string $label, string $version = '', string $issued = ''): array
    {
        return ['id' => $id, 'category' => $category, 'label' => $label, 'url' => 'https://example.org/' . $id, 'version' => $version, 'issued' => $issued];
    }

    #[Test]
    public function only_conformity_categories_count_ce_before_rohs_before_fcc(): void
    {
        $kindOf = [11 => 'document_ce', 12 => 'document_rohs', 13 => 'document_fcc'];
        $rows   = Conformity::rows([
            self::source(1, 13, 'FCC Grant', '2', '2025-03-01 00:00:00'),
            self::source(2, 99, 'Datenblatt'),
            self::source(3, 11, 'CE-Erklärung', '1.1', '2024-05-06'),
            self::source(4, 12, ' RoHS '),
        ], $kindOf);

        self::assertSame(['CE', 'RoHS', 'FCC'], array_column($rows, 'kind'), 'the datasheet is left out');
        self::assertSame('1.1', $rows[0]['version']);
        self::assertSame('2025-03-01', $rows[2]['issued'], 'the date without its time');
        self::assertSame('RoHS', $rows[1]['label']);
    }

    #[Test]
    public function without_conformity_values_or_sources_there_is_nothing(): void
    {
        self::assertSame([], Conformity::rows([self::source(1, 11, 'CE')], []));
        self::assertSame([], Conformity::rows([], [11 => 'document_ce']));
        self::assertSame([], Conformity::rows([self::source(1, 11, 'CE')], [11 => 'unknown_key']));
    }
}
