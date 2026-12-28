<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\PartNumberSuggestion;

final class PartNumberSuggestionTest extends TestCase
{
    #[Test]
    public function a_proposal_keeps_a_maker_number_and_a_well_formed_c_number(): void
    {
        $p = PartNumberSuggestion::fromAnswer(['maker' => ' Yageo ', 'mpn' => 'RC0805FR-0710KL', 'lcsc' => 'c17414', 'confidence' => 'high', 'note' => '1 % angenommen'], 'Widerstand 10 kΩ 0805');

        self::assertSame(['maker' => 'Yageo', 'mpn' => 'RC0805FR-0710KL', 'lcsc' => 'C17414', 'confidence' => 'high', 'note' => '1 % angenommen'], $p);
    }

    #[Test]
    public function a_malformed_c_number_or_the_name_again_is_no_proposal(): void
    {
        self::assertNull(PartNumberSuggestion::fromAnswer(['mpn' => 'Widerstand 10k', 'lcsc' => 'LCSC-17414', 'confidence' => 'low', 'note' => ''], 'widerstand 10k'));
        self::assertSame('', PartNumberSuggestion::fromAnswer(['mpn' => 'RC0805FR-0710KL', 'lcsc' => '17414', 'confidence' => 'x', 'note' => ''])['lcsc'] ?? null);
        self::assertSame('low', PartNumberSuggestion::fromAnswer(['mpn' => 'RC0805FR-0710KL', 'lcsc' => '', 'confidence' => 'x', 'note' => ''])['confidence'] ?? null);
        self::assertNull(PartNumberSuggestion::fromAnswer(['mpn' => '', 'lcsc' => '', 'confidence' => 'high', 'note' => '']));
    }

    #[Test]
    public function only_a_shops_own_answer_with_exactly_the_number_confirms(): void
    {
        $offers = [
            ['merchant' => 'LCSC', 'number' => 'C17414', 'breaks' => [[1, 0.01]]],
            ['merchant' => 'Mouser', 'number' => '603-RC0805FR-0710KL', 'maker_number' => 'RC0805FR-0710KL', 'breaks' => [[1, 0.1]]],
            // A cart read back has no breaks: it is no answer of the shop.
            ['merchant' => 'Reichelt', 'number' => 'C17414'],
            ['merchant' => 'TME', 'number' => 'C174140', 'breaks' => [[1, 0.1]]],
        ];

        self::assertSame(['LCSC'], PartNumberSuggestion::confirmedBy($offers, 'c17414'));
        self::assertSame(['Mouser'], PartNumberSuggestion::confirmedBy($offers, 'RC0805FR-0710KL'));
        self::assertSame([], PartNumberSuggestion::confirmedBy($offers, ''));
    }

    #[Test]
    public function the_question_names_the_position_only_where_it_says_more(): void
    {
        self::assertSame('{"part":"Widerstand 10 kΩ 0805"}', PartNumberSuggestion::question('Widerstand 10 kΩ 0805', ' widerstand 10 kΩ 0805 '));
        self::assertSame('{"part":"Widerstand 10 kΩ","order_line":"10k 0805 1%"}', PartNumberSuggestion::question('Widerstand 10 kΩ', '10k 0805 1%'));
    }
}
