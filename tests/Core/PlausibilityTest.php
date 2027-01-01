<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Plausibility;

final class PlausibilityTest extends TestCase
{
    private const TODAY = '2026-12-26';

    public function testCeramicAboveTheMostOfItsFormIsHinted(): void
    {
        $hints = Plausibility::hints([7 => ['form' => 'SMD 1206', 'values' => [['base' => 100e-6, 'symbol' => 'F'], ['base' => 16.0, 'symbol' => 'V']]]], Plausibility::DEFAULT_RULES, self::TODAY);

        self::assertSame(Plausibility::LIMIT, $hints[7][0]['kind']);
        self::assertSame('1206', $hints[7][0]['form']);
        self::assertCount(1, $hints[7]);
    }

    public function testAValueWithinItsFormOrAnotherFormIsQuiet(): void
    {
        $facts = [
            1 => ['form' => 'SMD 0805', 'values' => [['base' => 10e-6, 'symbol' => 'F']]],
            2 => ['form' => 'THT', 'values' => [['base' => 1000e-6, 'symbol' => 'F']]],
            3 => ['form' => '08050', 'values' => [['base' => 100e-6, 'symbol' => 'F']]],
            4 => ['form' => '1206', 'values' => [['base' => 1e6, 'symbol' => 'Ω']]],
        ];

        self::assertSame([], Plausibility::hints($facts, Plausibility::DEFAULT_RULES, self::TODAY));
    }

    public function testVoltageAboveTheFormIsHinted(): void
    {
        $hints = Plausibility::hints([5 => ['form' => '0402', 'values' => [['base' => 100.0, 'symbol' => 'V']]]], Plausibility::DEFAULT_RULES, self::TODAY);

        self::assertSame('V', $hints[5][0]['symbol']);
    }

    public function testTextNamingTheValueTimesAThousandIsHinted(): void
    {
        $hints = Plausibility::hints([3 => ['text' => '100 Stück Keramik 100nF 50V', 'values' => [['base' => 100e-6, 'symbol' => 'F']], 'quantity' => 100.0]], Plausibility::DEFAULT_RULES, self::TODAY);

        self::assertSame(Plausibility::TEXT_FACTOR, $hints[3][0]['kind']);
        self::assertEqualsWithDelta(100e-9, $hints[3][0]['text'], 1e-15);
    }

    public function testTextNamingTheSameValueInAnotherPrefixIsQuiet(): void
    {
        $facts = [
            1 => ['text' => 'Kondensator 0,1 µF', 'values' => [['base' => 100e-9, 'symbol' => 'F']]],
            2 => ['text' => 'Elko 4.7uF und 4700uF Set', 'values' => [['base' => 4.7e-6, 'symbol' => 'F']]],
            3 => ['text' => 'Widerstand 10k', 'values' => [['base' => 100e-9, 'symbol' => 'F']]],
        ];

        self::assertSame([], Plausibility::hints($facts, Plausibility::DEFAULT_RULES, self::TODAY));
    }

    public function testPiecesInTheTextWithoutAPackAreHinted(): void
    {
        $hints = Plausibility::hints([9 => ['text' => 'Widerstand 10k x 100 Stück', 'quantity' => 1.0, 'pack' => 1]], Plausibility::DEFAULT_RULES, self::TODAY);

        self::assertSame(['kind' => Plausibility::PACK, 'pieces' => 100, 'value' => 1.0], $hints[9][0]);
    }

    public function testPiecesInTheTextAreQuietWithAPackOrWhenBoughtAsPieces(): void
    {
        $facts = [
            1 => ['text' => 'x 100 Stück', 'quantity' => 1.0, 'pack' => 100],
            2 => ['text' => '100pcs', 'quantity' => 100.0, 'pack' => 1],
            3 => ['text' => '1 Stück', 'quantity' => 1.0],
            4 => ['text' => '10 Stück und 20 Stück', 'quantity' => 1.0],
        ];

        self::assertSame([], Plausibility::hints($facts, Plausibility::DEFAULT_RULES, self::TODAY));
    }

    public function testTextPiecesReadsTheCommonWordings(): void
    {
        self::assertSame(100, Plausibility::textPieces('LED rot 100pcs'));
        self::assertSame(50, Plausibility::textPieces('Diode ×50'));
        self::assertSame(25, Plausibility::textPieces('Schraube M3 25 St.'));
        self::assertSame(0, Plausibility::textPieces('Platine 5x7 cm'));
    }

    /** Stefan 01.01.2027: SPAX «3,5 x 20 mm, 360 Stück» was read as 20 pieces — a size is never a count, «360 Stück» wins. */
    public function testASizeIsNoCountAndANamedCountWins(): void
    {
        self::assertSame(360, Plausibility::textPieces('SPAX Universalschrauben 3,5 x 20 mm, 360 Stück - Senkkopfschrauben mit WIROX Beschichtung, Vollgewinde, Kreuzschlitz Z2, 4CUT Spitze - Holzschrauben 8000000287244'));
        self::assertSame(0, Plausibility::textPieces('SPAX Universalschrauben 3,5 x 20 mm'));
        // The live text from Amazon: «ü» as «u» + combining diaeresis.
        self::assertSame(360, Plausibility::textPieces("SPAX Universalschrauben 3,5 x 20 mm, 360 Stu\u{0308}ck - Senkkopfschrauben mit WIROX Beschichtung, Vollgewinde, Kreuzschlitz Z2, 4CUT Spitze - Holzschrauben 8000000287244"));
        self::assertSame(100, Plausibility::textPieces('Zylinderschraube M3 x 10 mm, 100 Stück'));
        self::assertSame(10, Plausibility::textPieces('Schraube M3 x 10 Stück'));
        self::assertSame(0, Plausibility::textPieces('Schraube M3 x 10'));
        self::assertSame(100, Plausibility::textPieces('Kabelbinder 2x 50 Stück'));
        self::assertSame(0, Plausibility::textPieces('Lochrasterplatine 10 x 20 cm'));
        self::assertSame(0, Plausibility::textPieces('Folie 10x20cm'));
        self::assertSame(0, Plausibility::textPieces('Rohr x 20 mm'));
        self::assertSame(200, Plausibility::textPieces('Holzschraube 4x40mm 200 St.'));
        self::assertSame(50, Plausibility::textPieces('Diode 1N4148 x50'));
    }

    public function testTheSpaxOrderItemIsQuietWhenBoughtAs360AndHintsTheRightCountWhenBoughtAsOne(): void
    {
        $text  = 'SPAX Universalschrauben 3,5 x 20 mm, 360 Stück - Holzschrauben';
        $hints = Plausibility::hints([
            1 => ['text' => $text, 'quantity' => 1.0, 'pack' => 1],
            2 => ['text' => $text, 'quantity' => 360.0, 'pack' => 1],
            3 => ['text' => $text, 'quantity' => 1.0, 'pack' => 360],
        ], Plausibility::DEFAULT_RULES, self::TODAY);

        self::assertSame([['kind' => Plausibility::PACK, 'pieces' => 360, 'value' => 1.0]], $hints[1] ?? null);
        self::assertArrayNotHasKey(2, $hints);
        self::assertArrayNotHasKey(3, $hints);
    }

    public function testArrivalBeforeTheOrderOrInTheFutureIsHinted(): void
    {
        $hints = Plausibility::hints([
            1 => ['ordered' => '2026-12-10', 'arrived' => '2026-12-01'],
            2 => ['ordered' => '2026-12-10', 'arrived' => '2027-01-05 00:00:00'],
            3 => ['ordered' => '2026-12-10', 'arrived' => '2026-12-20'],
            4 => ['ordered' => '2026-12-10', 'arrived' => null],
        ], Plausibility::DEFAULT_RULES, self::TODAY);

        self::assertSame('2026-12-10', $hints[1][0]['ordered']);
        self::assertSame('2027-01-05', $hints[2][0]['arrived']);
        self::assertArrayNotHasKey(3, $hints);
        self::assertArrayNotHasKey(4, $hints);
    }

    public function testRulesAreData(): void
    {
        $facts = [1 => ['form' => '0402', 'values' => [['base' => 25.0, 'symbol' => 'V']]]];

        self::assertSame([], Plausibility::hints($facts, Plausibility::DEFAULT_RULES, self::TODAY));
        self::assertCount(1, Plausibility::hints($facts, [['kind' => Plausibility::LIMIT, 'form' => '0402', 'symbol' => 'V', 'max' => 16.0]], self::TODAY)[1]);
        self::assertSame([], Plausibility::hints($facts, [['kind' => 'unknown']], self::TODAY));
    }
}
