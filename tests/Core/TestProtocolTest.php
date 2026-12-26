<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\LotLife;
use TaxmodStock\Core\MeasureSeries;
use TaxmodStock\Core\ProtocolStep;
use TaxmodStock\Core\Structure;
use TaxmodStock\Core\Table;
use TaxmodStock\Core\TestProtocol;
use TaxmodStock\Core\TestResult;

/** B25/INF-128, N6 (2.0): a protocol per test with its step results, the first article, the life history and measurement series. */
final class TestProtocolTest extends TestCase
{
    #[Test]
    public function a_measuring_point_passes_inside_its_tolerance_and_a_tick_not_ok_fails_every_kind(): void
    {
        $point = new ProtocolStep('5 V an J1', ProtocolStep::POINT, 5.0, 0.25, 7);

        self::assertNull($point->passes(), 'nothing entered yet');
        self::assertTrue($point->found(null, 5.2, '')->passes());
        self::assertTrue($point->found(null, 4.75, '')->passes(), 'the edge counts as inside');
        self::assertFalse($point->found(null, 5.3, '')->passes());
        self::assertFalse($point->found(false, 5.0, '')->passes(), 'a tick «not ok» wins over the number');
        self::assertTrue((new ProtocolStep('Benchmark', ProtocolStep::MEASURE))->found(null, 1234.5, '')->passes());
        self::assertNull((new ProtocolStep('Firmware', ProtocolStep::FIRMWARE))->found(null, null, '')->passes());
        self::assertTrue((new ProtocolStep('Firmware', ProtocolStep::FIRMWARE))->found(null, null, ' v1.2 ')->passes());
        self::assertSame(['5 V an J1'], ProtocolStep::failed([$point->found(null, 6.0, ''), (new ProtocolStep('Sicht'))->found(true, null, '')]));
        self::assertSame(['Sicht'], ProtocolStep::open([$point->found(null, 5.0, ''), new ProtocolStep('Sicht')]));
    }

    #[Test]
    public function each_test_adds_a_protocol_with_its_steps_and_nothing_is_written_without_the_model(): void
    {
        $s       = self::structure();
        $steps   = [(new ProtocolStep('5 V an J1', ProtocolStep::POINT, 5.0, 0.25, 7))->found(null, 5.1, ''), (new ProtocolStep('Firmware', ProtocolStep::FIRMWARE))->found(null, null, 'v1.2')];
        $changes = (new TestProtocol($s))->changes(42, TestResult::Ok, ' gut ', '2026-12-26 10:00', 900, $steps, [81]);

        self::assertSame(['op' => 'create_record', 'ref' => 'tp42_1', 'node' => 700], $changes[0]);
        self::assertSame(['701' => '2026-12-26', '702' => '301', '703' => 'gut', '704' => '900'], $changes[1]['values']);
        self::assertSame(['711' => '5 V an J1', '712' => '301', '713' => '5.1', '714' => '7'], $changes[3]['values']);
        self::assertSame(['711' => 'Firmware', '712' => '301', '715' => 'v1.2'], $changes[5]['values']);
        self::assertSame(['705' => ['values' => ['@tp42_1s0', '@tp42_1s1']]], $changes[6]['values']);
        self::assertSame(['op' => 'set_values', 'record' => '42', 'values' => ['720' => ['values' => ['81', '@tp42_1']]]], $changes[7], 'added to the lot, earlier ones stay');
        self::assertSame([], (new TestProtocol($s))->changes(42, null, '', '2026-12-26', 0), '«back to test» is no test');
        self::assertSame([], (new TestProtocol(Fixture::structure()))->changes(42, TestResult::Ok, '', '2026-12-26'), 'without the model: as before');
    }

    #[Test]
    public function protocols_are_read_oldest_first_and_the_first_tested_lot_is_the_first_article(): void
    {
        $s         = self::structure();
        $protocols = new Table([
            81 => [701 => ['2026-12-27'], 702 => ['304'], 703 => ['kein Ton']],
            82 => [701 => ['2026-12-28'], 702 => ['301'], 705 => ['91']],
            83 => [701 => ['2026-12-26'], 702 => ['301']],
        ]);
        $steps     = new Table([91 => [711 => ['5 V an J1'], 712 => ['301'], 713 => ['5.05'], 714 => ['7']]]);
        $read      = (new TestProtocol($s))->read([1 => [82, 81], 2 => [83]], $protocols, $steps);

        self::assertSame([81, 82], array_column($read[1], 'id'), 'oldest first');
        self::assertSame(TestResult::Defect, $read[1][0]['result']);
        self::assertSame([['instruction' => '5 V an J1', 'ok' => true, 'value' => 5.05, 'unit' => 7, 'firmware' => '']], $read[1][1]['steps']);
        self::assertSame(2, TestProtocol::firstArticle($read), 'lot 2 was tested first');
        self::assertNull(TestProtocol::firstArticle([1 => [], 2 => []]));

        $series = MeasureSeries::of($read);
        self::assertSame([['instruction' => '5 V an J1', 'unit' => 7, 'min' => 5.05, 'max' => 5.05, 'mean' => 5.05, 'count' => 1]], $series['columns']);
        self::assertSame(['value' => 5.05, 'date' => '2026-12-28', 'tests' => 1], $series['rows'][1][0]);
    }

    #[Test]
    public function the_life_history_puts_bookings_and_tests_in_the_order_they_happened(): void
    {
        $moves = [
            ['lot' => 1, 'deal' => 50, 'date' => '2026-12-26', 'kind' => 'build', 'reference' => 900, 'quantity' => 1.0, 'place' => 10],
            ['lot' => 1, 'deal' => 60, 'date' => '2026-12-26', 'kind' => 'transfer', 'reference' => 900, 'quantity' => -1.0, 'place' => 10],
            ['lot' => 9, 'deal' => 61, 'date' => '2026-12-26', 'kind' => 'transfer', 'reference' => 0, 'quantity' => 1.0, 'place' => 11],
        ];
        $tests = [1 => [['id' => 55, 'date' => '2026-12-26', 'result' => TestResult::Ok, 'note' => '', 'order' => 900, 'steps' => []]]];
        $life  = LotLife::of($moves, $tests, [1], 1);

        self::assertSame(['build', '', 'transfer'], array_column($life[1], 'kind'), 'built, tested, moved — by record order on one day');
        self::assertSame([false, true, false], array_column($life[1], 'first'), 'its first test is the first article');
        self::assertArrayNotHasKey(9, $life, 'other lots stay out');
    }

    private static function structure(): Structure
    {
        $raw = Fixture::structure()->toArray();
        $raw['nodes']  += ['test_protocol' => 700, 'test_protocol_step' => 710];
        $raw['fields'] += ['lot_condition' => 153, 'lot_tested_on' => 151, 'lot_test_note' => 152,
            'protocol_date' => 701, 'protocol_result' => 702, 'protocol_note' => 703, 'protocol_order' => 704, 'protocol_steps' => 705,
            'step_instruction' => 711, 'step_ok' => 712, 'step_value' => 713, 'step_unit' => 714, 'step_firmware' => 715, 'lot_protocols' => 720];
        $raw['values'] += ['test_ok' => 301, 'test_partial' => 302, 'test_maintenance' => 303, 'test_defect' => 304];

        return Structure::fromArray($raw);
    }
}
