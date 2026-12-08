<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\Storno;
use TaxmodStock\Core\Table;

/** Prüftor 04.12.: «Zurück in Bau» takes a build's consumption back by Storno — which Vorgänge that are. */
final class StornoBuildTest extends TestCase
{
    // Fixture ids: transaction_kind 110, transaction_lines 115, line_lot 116, line_quantity 117, line_location 147,
    // line_reverses 148, transaction_reference 150; kind_consumption 202.

    #[Test]
    public function the_open_consumptions_of_the_reference_are_taken_back(): void
    {
        $deals = [
            1 => $this->deal(202, [10, 11], 900),
            2 => $this->deal(202, [12], 900),
            3 => $this->deal(202, [13], 900),
            4 => $this->deal(202, [14], 901),
            5 => $this->deal(201, [15], 900),
        ];
        $lines = [
            10 => $this->line(50, '-2'), 11 => $this->line(51, '-1'),
            12 => $this->line(50, '-3'), 13 => $this->line(50, '3') + [148 => ['12']],
            14 => $this->line(50, '-1'), 15 => $this->line(50, '4'),
        ];

        self::assertSame([1], (new Storno(Fixture::structure()))->buildDeals(900, 202, new Table($deals), new Table($lines)));
    }

    #[Test]
    public function a_consumption_given_back_the_old_way_refuses(): void
    {
        $deals = [1 => $this->deal(202, [10], 900), 2 => $this->deal(202, [11], 900)];
        $lines = [10 => $this->line(50, '-2'), 11 => $this->line(50, '2')];

        $this->expectException(StockError::class);
        (new Storno(Fixture::structure()))->buildDeals(900, 202, new Table($deals), new Table($lines));
    }

    /** @param list<int> $lines @return array<int, list<string>> */
    private function deal(int $kind, array $lines, int $reference): array
    {
        return [110 => [(string) $kind], 111 => ['2026-12-01'], 115 => array_map('strval', $lines), 150 => [(string) $reference]];
    }

    /** @return array<int, list<string>> */
    private function line(int $lot, string $quantity): array
    {
        return [116 => [(string) $lot], 117 => [$quantity], 147 => ['60']];
    }
}
