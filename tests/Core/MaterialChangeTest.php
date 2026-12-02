<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\MaterialChange;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\Structure;
use TaxmodStock\Core\Table;

/** D-NEU-FM «Falsches Material»: lots, their purchase and its other lots of the old material go to the right material in one write. */
final class MaterialChangeTest extends TestCase
{
    private Structure $s;
    private Table $lots;
    private Table $purchases;

    protected function setUp(): void
    {
        $this->s   = Fixture::structure();
        $lot       = fn (int $thing, int $purchase): array => array_filter([$this->s->field('lot_thing') => [(string) $thing], $this->s->field('lot_purchase') => $purchase > 0 ? [(string) $purchase] : []]);
        // 60 and 61 came from purchase 70 (material 7); 62 from purchase 71; 63 is a count; 64 of purchase 70, but another material.
        $this->lots = new Table([60 => $lot(7, 70), 61 => $lot(7, 70), 62 => $lot(7, 71), 63 => $lot(7, 0), 64 => $lot(9, 70)]);
        $this->purchases = new Table([70 => [$this->s->field('purchase_model') => ['7']], 71 => [$this->s->field('purchase_model') => ['7']]]);
    }

    /** @return array<int, array<int, string>> record → field → value */
    private function written(array $changes): array
    {
        $out = [];

        foreach ($changes as $change) {
            self::assertSame('set_values', $change['op']);
            $out[$change['record']] = $change['values'];
        }

        return $out;
    }

    #[Test]
    public function a_lot_takes_its_purchase_and_the_purchases_other_lots_of_the_same_material_along(): void
    {
        $written = $this->written(MaterialChange::changes($this->s, [60], 8, $this->lots, $this->purchases, [], []));
        $thing   = (string) $this->s->field('lot_thing');
        $model   = (string) $this->s->field('purchase_model');

        self::assertSame([60 => [$thing => '8'], 61 => [$thing => '8'], 70 => [$model => '8']], $written, '64 is of another material and stays; 62 and 63 were not chosen');
    }

    #[Test]
    public function a_counted_lot_has_no_purchase_and_moves_alone(): void
    {
        self::assertSame([63], array_keys($this->written(MaterialChange::changes($this->s, [63], 8, $this->lots, $this->purchases, [], []))));
    }

    #[Test]
    public function several_lots_are_one_write_each_record_once(): void
    {
        $written = $this->written(MaterialChange::changes($this->s, [61, 62, 60, 62], 8, $this->lots, $this->purchases, [], []));

        self::assertSame([60, 61, 62, 70, 71], array_keys($written));
    }

    #[Test]
    public function the_way_back_is_the_same_step_to_the_old_material(): void
    {
        $there = MaterialChange::changes($this->s, [60], 8, $this->lots, $this->purchases, [], []);
        $lots  = $this->lots;
        $buys  = $this->purchases;

        foreach ($there as $change) {
            foreach ($change['values'] as $field => $value) {
                $lots->has($change['record']) ? $lots = $lots->with($change['record'], (int) $field, $value) : $buys = $buys->with($change['record'], (int) $field, $value);
            }
        }

        $back = $this->written(MaterialChange::changes($this->s, [60], 7, $lots, $buys, [], []));

        self::assertSame([60, 61, 70], array_keys($back));
        self::assertSame(['7'], array_values($back[70]));
    }

    #[Test]
    public function it_is_refused_whole_naming_the_lot(): void
    {
        foreach ([
            'same_material'     => [[60], 7, [], []],
            'unknown_lot'       => [[99], 8, [], []],
            'material_of_build' => [[61], 8, [60 => 500], []],
            'material_reserved' => [[62, 60], 8, [], [61 => 2.0]],
            'nothing_to_book'   => [[], 8, [], []],
        ] as $reason => [$chosen, $to, $produced, $bound]) {
            try {
                MaterialChange::changes($this->s, $chosen, $to, $this->lots, $this->purchases, $produced, $bound);
                self::fail($reason . ' was not refused');
            } catch (StockError $e) {
                self::assertSame($reason, $e->reason);
            }
        }
    }
}
