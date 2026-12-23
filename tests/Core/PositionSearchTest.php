<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\PositionSearch;

final class PositionSearchTest extends TestCase
{
    /** @return array<int, array{text: string, material: int, order: int, order_number: string, ordered_on: string}> */
    private function items(): array
    {
        return [
            11 => ['text' => '74HCT125 DIP-14 Logik-IC', 'material' => 500, 'order' => 1, 'order_number' => '8191234567', 'ordered_on' => '2026-11-01'],
            12 => ['text' => 'Stiftleiste 2,54 mm Größe 40', 'material' => 501, 'order' => 2, 'order_number' => 'W2026120602164027', 'ordered_on' => '2026-12-06'],
            13 => ['text' => '74HCT125 SOIC', 'material' => 502, 'order' => 2, 'order_number' => 'W2026120602164027', 'ordered_on' => '2026-12-06'],
            14 => ['text' => '74HCT125 DIP-14 Nachkauf', 'material' => 500, 'order' => 3, 'order_number' => '8199999999', 'ordered_on' => '2026-12-20'],
        ];
    }

    #[Test]
    public function every_word_and_every_criterion_must_hold(): void
    {
        self::assertSame([11, 13, 14], PositionSearch::matching($this->items(), '74hct125', 0, ''));
        self::assertSame([11, 14], PositionSearch::matching($this->items(), '74HCT125 dip', 0, ''));
        self::assertSame([11, 14], PositionSearch::matching($this->items(), '', 500, ''));
        self::assertSame([13], PositionSearch::matching($this->items(), '74HCT125', 0, '2164027'));
        self::assertSame([12], PositionSearch::matching($this->items(), 'groesse', 0, ''));
    }

    #[Test]
    public function open_items_come_first_then_the_newest_order(): void
    {
        $status = [11 => 'arrived', 13 => 'booked', 14 => 'ordered'];
        $on     = [11 => '2026-11-01', 13 => '2026-12-06', 14 => '2026-12-20'];

        self::assertSame([14, 11, 13], PositionSearch::ordered([11, 13, 14], $status, $on));
    }

    #[Test]
    public function a_search_without_any_criterion_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PositionSearch::matching($this->items(), '  ', 0, '');
    }
}
