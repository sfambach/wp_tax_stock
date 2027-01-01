<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Purchasing;
use TaxmodStock\Core\QuantityParts;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\Structure;
use TaxmodStock\Core\Table;

/** D-1027: demand without a supplier → source per position → an order per supplier, each step with its way back. */
final class PurchasingTest extends TestCase
{
    private const DEMAND = 60;
    private const DRAFT  = 61;
    private const ORDER  = 62;

    #[Test]
    public function the_proposed_quantity_fills_up_to_the_minimum_and_is_at_least_one(): void
    {
        self::assertSame(1, Purchasing::proposedQuantity(null, 0.0, 0.0));
        self::assertSame(7, Purchasing::proposedQuantity(10.0, 2.0, 1.0));
        self::assertSame(1, Purchasing::proposedQuantity(5.0, 8.0, 0.0));
    }

    #[Test]
    public function reorder_into_a_new_demand_creates_a_draft_without_merchant_and_one_purchase_per_thing(): void
    {
        $s       = self::structure();
        $changes = (new Purchasing($s, '2026-10-30'))->reorder([3912 => ['label' => 'BC547C', 'quantity' => '5']], null, 'Kiselev-Backplane', $this->orders(), $this->purchases());

        self::assertSame(['op' => 'create_record', 'ref' => 'b1', 'node' => 6], $changes[0]);
        self::assertSame([(string) $s->field('label') => 'Kiselev-Backplane', (string) $s->field('order_status') => '209'], $changes[1]['values'], 'no merchant: a demand');
        self::assertSame('3912', $changes[3]['values'][(string) $s->field('purchase_model')]);
        self::assertSame('5', $changes[3]['values'][(string) $s->field('purchase_quantity')]);
        self::assertSame(['values' => ['@k2']], end($changes)['values'][(string) $s->field('order_lines')]);
    }

    #[Test]
    public function a_new_demand_starts_asked_at_the_standard_shops_and_a_draft_of_a_supplier_does_not(): void
    {
        $raw                     = self::structure()->toArray();
        $raw['fields']          += ['order_asked' => 7771];
        $s                       = Structure::fromArray($raw);
        $asked                   = 0;
        $shops                   = static function () use (&$asked): array { $asked++; return [301, 302]; };
        $demand                  = (new Purchasing($s, '2026-12-16', null, $shops))->reorder([3912 => ['label' => 'BC547C', 'quantity' => '5']], null, 'BOM', $this->orders(), $this->purchases());

        self::assertSame(['values' => ['301', '302']], $demand[1]['values']['7771'], 'Stefan 16.12.: the standard shops as «Angefragt bei»');
        self::assertSame(1, $asked);

        $into = (new Purchasing($s, '2026-12-16', null, $shops))->reorder([3912 => ['label' => 'BC547C', 'quantity' => '2']], self::DEMAND, '', $this->orders(), $this->purchases());
        self::assertSame(1, $asked, 'an existing demand keeps what it is asked at; the shops are not even looked up');
        self::assertNotContains('7771', array_merge(...array_map(static fn (array $c): array => array_map('strval', array_keys((array) ($c['values'] ?? []))), $into)));

        $none = (new Purchasing($s, '2026-12-16'))->reorder([3912 => ['label' => 'BC547C', 'quantity' => '5']], null, 'BOM', $this->orders(), $this->purchases());
        self::assertArrayNotHasKey('7771', $none[1]['values'], 'without standard shops nothing is set');
    }

    #[Test]
    public function a_new_demand_names_its_materials_to_the_shop_lookup(): void
    {
        $raw            = self::structure()->toArray();
        $raw['fields'] += ['order_asked' => 7771];
        $seen           = null;
        $shops          = static function (array $things) use (&$seen): array { $seen = $things; return [401]; };
        $demand         = (new Purchasing(Structure::fromArray($raw), '2027-01-01', null, $shops))->reorder([3912 => ['label' => 'Leiterplatte', 'quantity' => '5']], null, 'Platinen', $this->orders(), $this->purchases());

        self::assertSame([3912], $seen, 'Stefan 01.01.2027: bare boards start with the board makers — the lookup is told the materials');
        self::assertSame(['values' => ['401']], $demand[1]['values']['7771']);
    }

    #[Test]
    public function reorder_of_a_thing_already_in_the_demand_raises_its_quantity(): void
    {
        $s       = self::structure();
        $changes = (new Purchasing($s, '2026-10-30'))->reorder([3912 => ['label' => 'BC547C', 'quantity' => '2']], self::DEMAND, '', $this->orders(), $this->purchases());

        self::assertSame([['op' => 'set_values', 'record' => '70', 'values' => [(string) $s->field('purchase_quantity') => '5']]], $changes);
    }

    #[Test]
    public function with_unit_values_a_reorder_refills_the_held_part_and_writes_new_parts_in_pieces(): void
    {
        $s     = self::structure();
        $field = $s->field('purchase_quantity');
        $parts = new QuantityParts([$field => true], 4234, 4236, 4235, 4062, static fn (int $thing): array => ['unit' => 0, 'prefix' => 0]);
        $buy   = new Purchasing($s, '2026-12-03', $parts);

        $raised = $buy->reorder([3912 => ['label' => 'BC547C', 'quantity' => '2,5']], self::DEMAND, '', $this->orders(), $this->purchases());
        self::assertSame(['0' => ['4234' => '5.5']], $raised[0]['values'][(string) $field], 'D-1667: 3 + 2,5 — not cut to a whole number, unit kept');

        $added = $buy->reorder([4999 => ['label' => 'Kabel', 'quantity' => '1.5']], self::DEMAND, '', $this->orders(), $this->purchases());
        self::assertSame(['0' => ['4234' => '1.5', '4236' => '4062', '4235' => '']], $added[1]['values'][(string) $field]);

        $set = $buy->setQuantity(self::DEMAND, 70, '0,5', $this->orders(), $this->purchases());
        self::assertSame(['0' => ['4234' => '0.5']], $set[0]['values'][(string) $field]);
    }

    #[Test]
    public function reorder_into_an_order_already_placed_or_without_a_name_is_refused(): void
    {
        $p = new Purchasing(self::structure(), '2026-10-30');

        // His word 2026-11-14 «wenn ich in der Bestellung bin … eine Position hinzufügen»: a supplier's draft takes a position
        // (D-1320, ergänzt); what is ordered already does not.
        self::assertNotSame([], $p->reorder([1 => ['label' => 'x', 'quantity' => '1']], self::DRAFT, '', $this->orders(), $this->purchases()));
        $p = new Purchasing(self::structure(), '2026-10-30');

        try {
            $p->reorder([1 => ['label' => 'x', 'quantity' => '1']], self::ORDER, '', $this->orders(), $this->purchases());
            self::fail('an order placed takes no position');
        } catch (StockError $e) {
            self::assertSame('not_a_demand', $e->reason);
        }

        $this->expectException(StockError::class);
        $p->reorder([1 => ['label' => 'x', 'quantity' => '1']], null, '  ', $this->orders(), $this->purchases());
    }

    #[Test]
    public function choosing_a_source_moves_the_position_into_the_suppliers_open_draft_and_keeps_the_demand(): void
    {
        $s       = self::structure();
        $changes = (new Purchasing($s, '2026-10-30'))->source(self::DEMAND, 70, 'lcsc', 'C8550', '0,02', $this->orders(), $this->purchases());

        self::assertSame((string) self::DEMAND, $changes[0]['values'][(string) $s->field('purchase_demand')]);
        self::assertSame('C8550', $changes[0]['values'][(string) $s->field('purchase_number')]);
        self::assertSame(['neu' => [(string) $s->field('money_amount') => '0.02', (string) $s->field('money_unit') => '208']], $changes[0]['values'][(string) $s->field('purchase_unit_price')]);
        self::assertSame(['values' => ['71']], $changes[1]['values'][(string) $s->field('order_lines')], 'the demand keeps the rest');
        self::assertSame((string) self::DRAFT, $changes[2]['record'], 'the open LCSC draft, matched without case');
        self::assertSame(['values' => ['72', '70']], $changes[2]['values'][(string) $s->field('order_lines')]);
    }

    #[Test]
    public function a_source_without_an_open_draft_creates_one_named_after_supplier_and_demand(): void
    {
        $s       = self::structure();
        $changes = (new Purchasing($s, '2026-10-30'))->source(self::DEMAND, 71, 'Reichelt', '', null, $this->orders(), $this->purchases());

        self::assertSame('create_record', $changes[0]['op']);
        self::assertSame('Reichelt · Kiselev', $changes[1]['values'][(string) $s->field('label')]);
        self::assertSame('Reichelt', $changes[1]['values'][(string) $s->field('order_merchant')]);
        self::assertSame(['values' => ['71']], end($changes)['values'][(string) $s->field('order_lines')]);
    }

    #[Test]
    public function unsource_brings_the_position_back_and_cancels_an_emptied_draft(): void
    {
        $s       = self::structure();
        $changes = (new Purchasing($s, '2026-10-30'))->unsource(self::DRAFT, 72, $this->orders(), $this->purchases());

        self::assertSame(['values' => ['70', '71', '72']], $changes[0]['values'][(string) $s->field('order_lines')]);
        self::assertSame(['values' => []], $changes[1]['values'][(string) $s->field('order_lines')]);
        self::assertSame('211', $changes[1]['values'][(string) $s->field('order_status')]);
    }

    #[Test]
    public function at_the_supplier_counts_neither_positions_back_in_the_demand_nor_cancelled_orders(): void
    {
        $s     = self::structure();
        $p     = new Purchasing($s, '2026-12-08');
        $field = [$s->field('label'), $s->field('order_status'), $s->field('order_merchant'), $s->field('order_lines')];

        self::assertSame([72], $p->sourcedFrom(self::DEMAND, $this->orders(), $this->purchases()));

        // e2e 0.64.345: after «Zurück in den Bedarf» 72 stands in the demand again (pointer kept), the draft is cancelled.
        $back = new Table([
            self::DEMAND => [$field[0] => ['Kiselev'], $field[1] => ['209'], $field[3] => ['70', '71', '72']],
            self::DRAFT  => [$field[0] => ['LCSC · Kiselev'], $field[1] => ['211'], $field[2] => ['LCSC'], $field[3] => []],
        ]);
        self::assertSame([], $p->sourcedFrom(self::DEMAND, $back, $this->purchases()));

        $dropped = new Table([
            self::DEMAND => [$field[0] => ['Kiselev'], $field[1] => ['209'], $field[3] => ['70', '71']],
            self::DRAFT  => [$field[0] => ['LCSC · Kiselev'], $field[1] => ['211'], $field[2] => ['LCSC'], $field[3] => ['72']],
        ]);
        self::assertSame([], $p->sourcedFrom(self::DEMAND, $dropped, $this->purchases()), 'a verworfen draft is not at the supplier');
    }

    #[Test]
    public function as_a_composition_a_reorder_writes_the_purchase_as_a_part_of_the_demand(): void
    {
        $s       = self::structure(true);
        $changes = (new Purchasing($s, '2026-10-30'))->reorder([3912 => ['label' => 'BC547C', 'quantity' => '5'], 4300 => ['label' => 'LM317', 'quantity' => '1']], null, 'Kiselev-Backplane', $this->orders(), $this->purchases());

        self::assertSame([], array_filter($changes, static fn (array $c): bool => $c['op'] === 'create_record' && $c['node'] === $s->node('purchase')), 'D-1097: no purchase of its own');
        self::assertSame('@b1', end($changes)['record']);
        self::assertSame(['k2', 'k3'], array_keys(end($changes)['values'][(string) $s->field('order_lines')]), 'one part key per new purchase, never «0»');
        self::assertSame('5', end($changes)['values'][(string) $s->field('order_lines')]['k2'][(string) $s->field('purchase_quantity')]);
        self::assertSame('4300', end($changes)['values'][(string) $s->field('order_lines')]['k3'][(string) $s->field('purchase_model')]);
    }

    #[Test]
    public function as_a_composition_a_source_rehangs_the_part_and_keeps_its_id(): void
    {
        $s       = self::structure(true);
        $changes = (new Purchasing($s, '2026-10-30'))->source(self::DEMAND, 70, 'lcsc', 'C8550', null, $this->orders(), $this->purchases());

        self::assertCount(2, $changes, 'no list of the demand or the draft is rewritten');
        self::assertSame('70', $changes[0]['record']);
        self::assertSame(['op' => 'move_part', 'part' => '70', 'to' => (string) self::DRAFT, 'field' => (string) $s->field('order_lines')], $changes[1], 'D-1098: re-hung onto the open draft');

        $new = (new Purchasing($s, '2026-10-30'))->source(self::DEMAND, 71, 'Reichelt', '', null, $this->orders(), $this->purchases());
        self::assertSame(['op' => 'move_part', 'part' => '71', 'to' => '@e1', 'field' => (string) $s->field('order_lines')], end($new), 'onto a draft created in the same list');
    }

    #[Test]
    public function as_a_composition_unsource_rehangs_the_part_and_cancels_the_emptied_draft(): void
    {
        $s       = self::structure(true);
        $changes = (new Purchasing($s, '2026-10-30'))->unsource(self::DRAFT, 72, $this->orders(), $this->purchases());

        self::assertSame([
            ['op' => 'move_part', 'part' => '72', 'to' => (string) self::DEMAND, 'field' => (string) $s->field('order_lines')],
            ['op' => 'set_values', 'record' => (string) self::DRAFT, 'values' => [(string) $s->field('order_status') => '211']],
        ], $changes);
    }

    #[Test]
    public function the_whole_draft_goes_back_into_its_demand_as_one_act(): void
    {
        $s      = self::structure(true);
        $orders = $this->orders();
        $buys   = $this->purchases();
        $orders = new Table([self::DRAFT => [$s->field('label') => ['LCSC'], $s->field('order_status') => ['209'], $s->field('order_merchant') => ['LCSC'], $s->field('order_lines') => ['72', '74']]] + array_diff_key($this->rows($orders), [self::DRAFT => true]));
        $buys   = new Table($this->rows($buys) + [74 => [$s->field('label') => ['LED'], $s->field('purchase_demand') => ['60']]]);
        $p      = new Purchasing($s, '2026-12-08');

        self::assertTrue($p->hasDemandLines(self::DRAFT, $orders, $buys));
        self::assertFalse($p->hasDemandLines(self::ORDER, $orders, $buys), 'a placed order is no draft');
        self::assertSame([
            ['op' => 'move_part', 'part' => '72', 'to' => (string) self::DEMAND, 'field' => (string) $s->field('order_lines')],
            ['op' => 'move_part', 'part' => '74', 'to' => (string) self::DEMAND, 'field' => (string) $s->field('order_lines')],
            ['op' => 'set_values', 'record' => (string) self::DRAFT, 'values' => [(string) $s->field('order_status') => '211']],
        ], $p->unsourceMany(self::DRAFT, [], $orders, $buys), 'Stefan 08.12.: all at once, the emptied draft cancelled');

        $one = (new Purchasing($s, '2026-12-08'))->unsourceMany(self::DRAFT, [74], $orders, $buys);
        self::assertCount(1, $one, 'one ticked: the draft keeps the other and stays open');
    }

    #[Test]
    public function positions_move_together_into_a_new_demand_and_as_a_composition_each_part_is_rehung(): void
    {
        $s       = self::structure();
        $changes = (new Purchasing($s, '2026-10-30'))->moveLines(self::DEMAND, [70, 71], null, 'Rest', $this->orders());

        self::assertSame('create_record', $changes[0]['op']);
        self::assertSame(['values' => []], $changes[2]['values'][(string) $s->field('order_lines')]);
        self::assertSame(['values' => ['70', '71']], $changes[3]['values'][(string) $s->field('order_lines')]);

        $parts = (new Purchasing(self::structure(true), '2026-10-30'))->moveLines(self::DEMAND, [71], null, 'Rest', $this->orders());
        self::assertSame(['op' => 'move_part', 'part' => '71', 'to' => '@b1', 'field' => (string) $s->field('order_lines')], $parts[2]);
    }

    #[Test]
    public function moving_into_a_supplier_draft_or_a_position_of_another_order_is_refused(): void
    {
        $p = new Purchasing(self::structure(), '2026-10-30');

        try {
            $p->moveLines(self::DEMAND, [70], self::DRAFT, '', $this->orders());
            self::fail('a draft is no demand');
        } catch (StockError) {
        }

        $this->expectException(StockError::class);
        $p->moveLines(self::DEMAND, [72], null, 'Rest', $this->orders());
    }

    #[Test]
    public function a_draft_splits_into_a_new_draft_of_its_supplier_and_moves_only_within_that_supplier(): void
    {
        $s       = self::structure();
        $orders  = $this->ordersWithSecondDraft();
        $changes = (new Purchasing($s, '2026-12-08'))->moveLines(self::DRAFT, [72], null, 'LCSC Teil 2', $orders);

        self::assertSame([(string) $s->field('label') => 'LCSC Teil 2', (string) $s->field('order_status') => '209', (string) $s->field('order_merchant') => 'LCSC'], $changes[1]['values'], 'the new draft keeps the supplier');
        self::assertSame(['values' => ['72']], $changes[3]['values'][(string) $s->field('order_lines')]);

        $into = (new Purchasing(self::structure(true), '2026-12-08'))->moveLines(self::DRAFT, [72], 64, '', $orders);
        self::assertSame([['op' => 'move_part', 'part' => '72', 'to' => '64', 'field' => (string) $s->field('order_lines')]], $into, 'the position keeps its id, so demand and Bezug stay');

        foreach ([self::DEMAND, self::ORDER, 65] as $target) {
            try {
                (new Purchasing($s, '2026-12-08'))->moveLines(self::DRAFT, [72], $target, '', $orders);
                self::fail('no demand, no placed order, no other supplier: #' . $target);
            } catch (StockError) {
            }
        }
    }

    #[Test]
    public function drafts_of_one_supplier_merge_into_the_oldest_and_the_emptied_ones_are_dropped(): void
    {
        $s       = self::structure();
        $changes = (new Purchasing($s, '2026-12-08'))->merge([64, self::DRAFT], $this->ordersWithSecondDraft());

        self::assertSame([
            ['op' => 'set_values', 'record' => '64', 'values' => [(string) $s->field('order_lines') => ['values' => []]]],
            ['op' => 'set_values', 'record' => '64', 'values' => [(string) $s->field('order_status') => '211']],
            ['op' => 'set_values', 'record' => (string) self::DRAFT, 'values' => [(string) $s->field('order_lines') => ['values' => ['72', '74']]]],
        ], $changes);

        $parts = (new Purchasing(self::structure(true), '2026-12-08'))->merge([self::DRAFT, 64], $this->ordersWithSecondDraft());
        self::assertSame(['op' => 'move_part', 'part' => '74', 'to' => (string) self::DRAFT, 'field' => (string) $s->field('order_lines')], $parts[0]);
        self::assertSame('211', $parts[1]['values'][(string) $s->field('order_status')]);
    }

    #[Test]
    public function demands_merge_into_the_oldest_and_one_still_named_as_bracket_is_kept(): void
    {
        $s      = self::structure();
        [$label, $status, $lines] = [$s->field('label'), $s->field('order_status'), $s->field('order_lines')];
        $orders = new Table([
            self::DEMAND => [$label => ['Kiselev'], $status => ['209'], $lines => ['70', '71']],
            66           => [$label => ['Sammelbestellung'], $status => ['209'], $lines => ['76']],
            self::DRAFT  => [$label => ['LCSC · Kiselev'], $status => ['209'], $s->field('order_merchant') => ['LCSC'], $lines => ['72']],
        ]);

        self::assertSame([
            ['op' => 'set_values', 'record' => '66', 'values' => [(string) $lines => ['values' => []]]],
            ['op' => 'set_values', 'record' => '66', 'values' => [(string) $status => '211']],
            ['op' => 'set_values', 'record' => (string) self::DEMAND, 'values' => [(string) $lines => ['values' => ['70', '71', '76']]]],
        ], (new Purchasing($s, '2026-12-11'))->merge([66, self::DEMAND], $orders, []));

        $kept = (new Purchasing($s, '2026-12-11'))->merge([66, self::DEMAND], $orders, [66 => true]);
        self::assertCount(2, $kept, 'a demand purchases still name stays as their bracket');

        foreach ([[self::DEMAND, self::DRAFT], [self::DEMAND]] as $demands) {
            try {
                (new Purchasing($s, '2026-12-11'))->merge($demands, $orders, []);
                self::fail('refused: ' . implode(',', $demands));
            } catch (StockError) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function merging_another_supplier_a_demand_or_a_single_draft_is_refused(): void
    {
        foreach ([[self::DRAFT, 65], [self::DRAFT, self::DEMAND], [self::DRAFT, self::ORDER], [self::DRAFT]] as $drafts) {
            try {
                (new Purchasing(self::structure(), '2026-12-08'))->merge($drafts, $this->ordersWithSecondDraft());
                self::fail('refused: ' . implode(',', $drafts));
            } catch (StockError) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function ticked_positions_of_a_draft_are_removed_in_one_act(): void
    {
        $s = self::structure();

        self::assertSame([
            ['op' => 'set_values', 'record' => (string) self::DEMAND, 'values' => [(string) $s->field('order_lines') => ['values' => []]]],
            ['op' => 'remove_record', 'record' => '70'],
            ['op' => 'remove_record', 'record' => '71'],
        ], (new Purchasing($s, '2026-12-08'))->removeLines(self::DEMAND, [70, 71], $this->orders()));

        $this->expectException(StockError::class);
        (new Purchasing($s, '2026-12-08'))->removeLines(self::ORDER, [73], $this->orders());
    }

    #[Test]
    public function a_supplier_draft_emptied_by_removing_is_discarded_and_a_demand_stays(): void
    {
        $s = self::structure();
        $cancel = ['op' => 'set_values', 'record' => (string) self::DRAFT, 'values' => [(string) $s->field('order_status') => (string) $s->value('status_cancelled')]];

        // D-1611: as «zurück in Bedarf» drops an emptied draft, so does «Angehakte entfernen» — «Wiederherstellen» is the way back.
        self::assertSame($cancel, (new Purchasing($s, '2026-12-09'))->removeLines(self::DRAFT, [72], $this->orders())[2] ?? null);
        self::assertSame($cancel, (new Purchasing($s, '2026-12-09'))->removeLine(self::DRAFT, 72, $this->orders())[2] ?? null);
        self::assertSame([['op' => 'remove_record', 'record' => '72'], $cancel], (new Purchasing(self::structure(true), '2026-12-09'))->removeLine(self::DRAFT, 72, $this->orders()));

        foreach ((new Purchasing($s, '2026-12-09'))->removeLines(self::DEMAND, [70, 71], $this->orders()) as $change) {
            self::assertArrayNotHasKey((string) $s->field('order_status'), $change['values'] ?? [], 'an emptied demand is not discarded');
        }
    }

    private function ordersWithSecondDraft(): Table
    {
        $s = self::structure();
        [$label, $status, $merchant, $lines] = [$s->field('label'), $s->field('order_status'), $s->field('order_merchant'), $s->field('order_lines')];

        return new Table([
            self::DEMAND => [$label => ['Kiselev'], $status => ['209'], $lines => ['70', '71']],
            self::DRAFT  => [$label => ['LCSC · Kiselev'], $status => ['209'], $merchant => ['LCSC'], $lines => ['72']],
            self::ORDER  => [$label => ['Mouser'], $status => ['210'], $merchant => ['Mouser'], $lines => ['73']],
            64           => [$label => ['LCSC · Mini-USB'], $status => ['209'], $merchant => ['lcsc'], $lines => ['74']],
            65           => [$label => ['Mouser · Rest'], $status => ['209'], $merchant => ['Mouser'], $lines => ['75']],
        ]);
    }

    #[Test]
    public function a_removed_line_leaves_the_list_and_as_a_composition_only_the_part_is_removed(): void
    {
        $s = self::structure();

        self::assertSame([
            ['op' => 'set_values', 'record' => (string) self::DEMAND, 'values' => [(string) $s->field('order_lines') => ['values' => ['71']]]],
            ['op' => 'remove_record', 'record' => '70'],
        ], (new Purchasing($s, '2026-10-30'))->removeLine(self::DEMAND, 70, $this->orders()));

        // D-1097: removing a part takes its holder's row with it; rewriting the list as well would write it twice.
        self::assertSame([['op' => 'remove_record', 'record' => '70']], (new Purchasing(self::structure(true), '2026-10-30'))->removeLine(self::DEMAND, 70, $this->orders()));
    }

    #[Test]
    public function marking_ordered_sets_status_number_and_date_and_back_to_draft_undoes_it(): void
    {
        $s = self::structure();
        $p = new Purchasing($s, '2026-10-30');

        self::assertSame([['op' => 'set_values', 'record' => '61', 'values' => [
            (string) $s->field('order_status') => '210',
            (string) $s->field('order_number') => 'WM2610300001',
        ]]], $p->markOrdered(self::DRAFT, ' WM2610300001 ', $this->orders()));

        self::assertSame([['op' => 'set_values', 'record' => '62', 'values' => [(string) $s->field('order_status') => '209']]], $p->backToDraft(self::ORDER, $this->orders(), ''));

        // D-1405: a merchant that is a platform is named as «Plattform» too, so the mail import finds the order.
        $raw = $s->toArray();
        $raw['fields']['order_platform'] = 990;
        $withPlatform = Structure::fromArray($raw);
        self::assertSame('LCSC', (new Purchasing($withPlatform, '2026-10-30'))->markOrdered(self::DRAFT, 'X1', $this->orders(), 'LCSC')[0]['values']['990'] ?? null);
        // D-1487: once «Plattform» is a reference, the firm's id is what it gets.
        self::assertSame('45968', (new Purchasing($withPlatform, '2026-10-30'))->markOrdered(self::DRAFT, 'X1', $this->orders(), '45968')[0]['values']['990'] ?? null);
        self::assertArrayNotHasKey('990', (new Purchasing($withPlatform, '2026-10-30'))->markOrdered(self::DRAFT, 'X1', $this->orders())[0]['values']);

        $this->expectException(StockError::class);
        $p->backToDraft(self::ORDER, $this->orders(), '2026-11-02');
    }

    #[Test]
    public function open_quantities_count_drafts_and_ordered_orders(): void
    {
        $open = (new Purchasing(self::structure(), '2026-10-30'))->openQuantities($this->orders(), $this->purchases());

        self::assertSame([3912 => 3.0, 4000 => 2.0, 4100 => 10.0, 4200 => 4.0], $open);
    }

    /** Earth-e2e 20.12.: an order stays «zugestellt» after its receipt; a line a lot already names is in stock, not coming. */
    #[Test]
    public function a_received_line_is_no_longer_open(): void
    {
        $open = (new Purchasing(self::structure(), '2026-10-30'))->openQuantities($this->orders(), $this->purchases(), [73 => true]);

        self::assertSame([3912 => 3.0, 4000 => 2.0, 4100 => 10.0], $open);
    }

    #[Test]
    public function the_cart_lists_article_number_and_quantity(): void
    {
        self::assertSame(['C1234 10'], (new Purchasing(self::structure(), '2026-10-30'))->cartLines(self::DRAFT, $this->orders(), $this->purchases()));
    }

    #[Test]
    public function a_demand_whose_positions_all_went_to_suppliers_has_passed_on(): void
    {
        $s        = self::structure();
        $p        = new Purchasing($s, '2026-10-30');
        $status   = $s->field('order_status');
        $orders   = new Table([
            self::DEMAND => [$s->field('label') => ['Kiselev'], $status => ['209']],
            63           => [$s->field('label') => ['Leer'], $status => ['209']],
        ]);
        $brackets = $p->brackets($this->purchases());

        self::assertSame([self::DEMAND => true], $brackets);
        self::assertTrue($p->hasPassedOn(self::DEMAND, $orders, $brackets), 'no position of its own, one at a supplier: passed on');
        self::assertFalse($p->hasPassedOn(63, $orders, $brackets), 'an empty demand nothing went from stays to be filled or dropped');
        self::assertFalse($p->hasPassedOn(self::DEMAND, $this->orders(), $brackets), 'a demand with positions of its own stays');
    }

    #[Test]
    public function a_finished_demand_is_ended_and_archived_a_while_after_its_newest_order(): void
    {
        $s        = self::structure();
        $p        = new Purchasing($s, '2026-10-30');
        $status   = $s->field('order_status');
        $orders   = new Table([
            self::DEMAND => [$s->field('label') => ['Kiselev'], $status => ['209']],
            self::ORDER  => [$s->field('label') => ['Mouser'], $status => ['210'], $s->field('order_merchant') => ['Mouser'], $s->field('order_lines') => ['72']],
        ]);
        $brackets = $p->brackets($this->purchases());
        $into     = $p->passedInto($orders, $this->purchases());

        self::assertSame([self::DEMAND => [self::ORDER]], $into);
        self::assertSame('beendet', $p->endState(self::DEMAND, $orders, $brackets, $into, [self::ORDER => '2026-11-01'], '2026-11-15', 30));
        self::assertSame('archiviert', $p->endState(self::DEMAND, $orders, $brackets, $into, [self::ORDER => '2026-10-01'], '2026-11-15', 30));
        self::assertSame('beendet', $p->endState(self::DEMAND, $orders, $brackets, $into, [], '2026-11-15', 30), 'without a date it stays ended');
        self::assertSame('', $p->endState(self::DEMAND, $this->orders(), $brackets, $into, [], '2026-11-15', 30), 'a demand with positions of its own is open');
    }

    #[Test]
    public function reorder_with_a_bezug_keeps_one_position_per_bezug(): void
    {
        $s       = self::structure();
        $ref     = (string) $s->field('purchase_reference');
        $changes = (new Purchasing($s, '2026-12-07'))->reorder([3912 => ['label' => 'BC547C', 'quantity' => '2', 'reference' => 900]], self::DEMAND, '', $this->orders(), $this->purchases());

        self::assertSame('create_record', $changes[0]['op'], 'the held BC547C is for stock, the order 900 gets its own position');
        self::assertSame('900', $changes[1]['values'][$ref]);

        $again = (new Purchasing($s, '2026-12-07'))->reorder([4000 => ['label' => 'L7805', 'quantity' => '1', 'reference' => 901]], self::DEMAND, '', $this->orders(), $this->purchases());
        self::assertSame([['op' => 'set_values', 'record' => '71', 'values' => [(string) $s->field('purchase_quantity') => '3']]], $again, 'same Bezug: the quantity grows');
    }

    #[Test]
    public function sourcing_part_of_a_position_splits_it_and_keeps_bezug_and_demand(): void
    {
        $s       = self::structure();
        $changes = (new Purchasing($s, '2026-12-07'))->source(self::DEMAND, 71, 'LCSC', 'C5', null, $this->orders(), $this->purchases(), '1,5');

        self::assertSame(['op' => 'set_values', 'record' => '71', 'values' => [(string) $s->field('purchase_quantity') => '0.5']], $changes[0], 'the rest stays in the demand');
        self::assertSame('create_record', $changes[1]['op']);
        $part = $changes[2]['values'];
        self::assertSame('1.5', $part[(string) $s->field('purchase_quantity')]);
        self::assertSame('901', $part[(string) $s->field('purchase_reference')]);
        self::assertSame('60', $part[(string) $s->field('purchase_demand')]);
        self::assertSame('C5', $part[(string) $s->field('purchase_number')]);
        self::assertSame(['values' => ['72', '@t1']], end($changes)['values'][(string) $s->field('order_lines')], 'into the open LCSC draft');

        $whole = (new Purchasing($s, '2026-12-07'))->source(self::DEMAND, 71, 'LCSC', 'C5', null, $this->orders(), $this->purchases(), '2');
        self::assertSame('71', $whole[0]['record'], 'the whole quantity moves the position itself');
    }

    #[Test]
    public function sourcing_more_than_a_bezug_wants_leaves_the_surplus_without_bezug(): void
    {
        $s       = self::structure();
        $q       = (string) $s->field('purchase_quantity');
        $changes = (new Purchasing($s, '2026-12-11'))->source(self::DEMAND, 71, 'LCSC', 'C5', null, $this->orders(), $this->purchases(), '10');

        self::assertSame('71', $changes[0]['record']);
        self::assertArrayNotHasKey($q, $changes[0]['values'], 'the Bezug keeps the 2 it wants');
        self::assertSame('create_record', $changes[1]['op']);
        $part = $changes[2]['values'];
        self::assertSame('8', $part[$q]);
        self::assertArrayNotHasKey((string) $s->field('purchase_reference'), $part, 'the surplus fills the stock');
        self::assertSame('60', $part[(string) $s->field('purchase_demand')], '«Zurück in Bedarf» takes it back');
        self::assertSame(['values' => ['72', '71', '@t1']], end($changes)['values'][(string) $s->field('order_lines')]);

        $orders = new Table([self::DRAFT => [$s->field('order_lines') => ['72', '71', '80']]]);
        $rows   = (new Purchasing($s, '2026-12-11'))->cartRows(self::DRAFT, $orders, $this->purchases()->with(71, $s->field('purchase_number'), 'C5')->with(80, $s->field('purchase_number'), 'C5')->with(80, (int) $q, '8'));
        self::assertSame(10.0, array_values(array_filter($rows, static fn (array $r): bool => $r['number'] === 'C5'))[0]['quantity'], 'one cart line per article');
    }

    #[Test]
    public function the_supply_of_a_bezug_counts_announced_drafted_and_ordered(): void
    {
        $s      = self::structure();
        $supply = (new Purchasing($s, '2026-12-07'))->supplyOf([901, 902], $this->orders(), $this->purchases());

        self::assertSame(['announced' => 2.0, 'drafted' => 0.0, 'ordered' => 0.0], $supply[901][4000]);
        self::assertSame(['announced' => 0.0, 'drafted' => 10.0, 'ordered' => 0.0], $supply[902][4100]);
        self::assertSame(['announced' => 0.0, 'drafted' => 0.0, 'ordered' => 4.0], $supply[902][4200]);
        self::assertSame([], (new Purchasing($s, '2026-12-07'))->supplyOf([902], $this->orders(), $this->purchases(), [72 => true, 73 => true]), 'received: no longer coming');
    }

    #[Test]
    public function a_demand_discarded_takes_its_positions_back_from_the_drafts(): void
    {
        $s       = self::structure();
        $p       = new Purchasing($s, '2026-12-10');
        $changes = $p->discard(self::DEMAND, $this->orders(), $this->purchases());

        self::assertSame((string) $s->value('status_cancelled'), end($changes)['values'][(string) $s->field('order_status')], 'demand cancelled last');
        self::assertContains(['op' => 'set_values', 'record' => (string) self::DEMAND, 'values' => [(string) $s->field('order_lines') => ['values' => ['70', '71', '72']]]], $changes, '72 back in the demand');
        self::assertCount(1, $p->discard(self::DRAFT, $this->orders(), $this->purchases()), 'a supplier draft only cancels');
    }

    #[Test]
    public function withdrawing_a_bezug_removes_its_announced_and_drafted_positions_but_not_the_ordered(): void
    {
        $s = self::structure();
        $p = new Purchasing($s, '2026-12-10');

        $changes = $p->withdraw(902, [4100, 4200], $this->orders(), $this->purchases());

        self::assertContains(['op' => 'remove_record', 'record' => '72'], $changes, 'drafted position removed');
        self::assertNotContains(['op' => 'remove_record', 'record' => '73'], $changes, 'ordered stays');
        self::assertContains($p->discard(self::DRAFT, $this->orders())[0], $changes, 'emptied draft dropped');
        self::assertContains(['op' => 'remove_record', 'record' => '71'], $p->withdraw(901, [4000], $this->orders(), $this->purchases()));

        $this->expectException(StockError::class);
        $p->withdraw(902, [4200], $this->orders(), $this->purchases());
    }

    #[Test]
    public function an_order_placed_takes_a_new_quantity_until_its_position_is_received(): void
    {
        $s       = self::structure();
        $changes = (new Purchasing($s, '2026-12-07'))->setQuantity(self::ORDER, 73, '6', $this->orders(), $this->purchases());

        self::assertSame([['op' => 'set_values', 'record' => '73', 'values' => [(string) $s->field('purchase_quantity') => '6']]], $changes, 'Überlieferung: 4 bestellt, 6 kommen');

        $this->expectException(StockError::class);
        (new Purchasing($s, '2026-12-07'))->setQuantity(self::ORDER, 73, '6', $this->orders(), $this->purchases(), [73 => true]);
    }

    #[Test]
    public function an_earlier_order_at_the_same_supplier_lends_its_article_number(): void
    {
        $s         = self::structure();
        $purchases = $this->purchases();
        $orders    = $this->orders();

        $numbers = (new Purchasing($s, '2026-12-18'))->earlierNumbers('lcsc', [4100, 3912], self::ORDER, $orders, $purchases);
        self::assertSame([4100 => 'C1234'], $numbers);

        self::assertSame([], (new Purchasing($s, '2026-12-18'))->earlierNumbers('LCSC', [4100], self::DRAFT, $orders, $purchases));
        self::assertSame([], (new Purchasing($s, '2026-12-18'))->earlierNumbers('Mouser', [4100], 0, $orders, $purchases));
    }

    /** P6 (E46): an order of the mail import names the shop as «Plattform» and its own seller wording as «Händler». */
    #[Test]
    public function an_imported_order_that_names_the_supplier_only_as_platform_lends_its_article_number(): void
    {
        $raw = self::structure()->toArray();
        $raw['fields']['order_platform'] = 990;
        $s = Structure::fromArray($raw);
        [$label, $status, $merchant, $lines, $model, $number] = [$s->field('label'), $s->field('order_status'), $s->field('order_merchant'), $s->field('order_lines'), $s->field('purchase_model'), $s->field('purchase_number')];

        $orders = new Table([
            self::DRAFT => [$label => ['Reichelt · Kiselev'], $status => ['209'], $merchant => ['Reichelt'], $lines => ['80']],
            // From the mail: «Händler» the shop's wording, «Plattform» the firm's id (D-1487) — the newer one by reference …
            70 => [$label => ['Reichelt I-222222'], $status => ['210'], $merchant => ['reichelt elektronik'], 990 => ['45968'], $lines => ['81']],
            // … the older one still as text.
            65 => [$label => ['Reichelt I-111111'], $status => ['210'], $merchant => ['reichelt elektronik'], 990 => ['Reichelt'], $lines => ['82']],
            // Another shop with a firm id that only begins like Reichelt's must not lend its number.
            75 => [$label => ['Conrad'], $status => ['210'], $merchant => ['Conrad'], 990 => ['459681'], $lines => ['83']],
        ]);
        $purchases = new Table([
            80 => [$label => ['100nF X7R'], $model => ['4300']],
            81 => [$label => ['Vielschicht-Keramikkondensator 100N'], $model => ['4300'], $number => ['X7R-5 100N']],
            82 => [$label => ['Elko 10µ'], $model => ['4400'], $number => ['RAD 10/50']],
            83 => [$label => ['Elko 10µ'], $model => ['4400'], $number => ['445886']],
        ]);
        $p = new Purchasing($s, '2026-12-22');

        self::assertSame([4300 => 'X7R-5 100N'], $p->earlierNumbers('Reichelt', [4300], self::DRAFT, $orders, $purchases, 45968), 'by the firm id in «Plattform»');
        self::assertSame([4400 => 'RAD 10/50'], $p->earlierNumbers('Reichelt', [4400], self::DRAFT, $orders, $purchases), '«Plattform» as text');
        self::assertSame([4300 => 'X7R-5 100N'], $p->earlierNumbers('', [4300], self::DRAFT, $orders, $purchases, 45968), 'the firm alone');
        self::assertSame([], $p->earlierNumbers('Mouser', [4300, 4400], self::DRAFT, $orders, $purchases, 4711), 'another supplier');
    }

    /** Stage 1.3 (Stefan 23.12. «Ja, Bestellposition»): the item's stage is read from where it stands. */
    #[Test]
    public function the_stage_of_an_order_item_is_read_from_where_it_stands(): void
    {
        $p = new Purchasing(self::structure(), '2026-12-23');
        [$orders, $purchases] = [$this->orders(), $this->purchases()];

        self::assertSame('demand', $p->stageOf(70, self::DEMAND, $orders, $purchases));
        self::assertSame('list', $p->stageOf(72, self::DRAFT, $orders, $purchases));
        self::assertSame('ordered', $p->stageOf(73, self::ORDER, $orders, $purchases));
        self::assertSame('received', $p->stageOf(73, self::ORDER, $orders, $purchases, [73 => true]));
        self::assertSame('', $p->stageOf(70, null, $orders, $purchases));
    }

    private function orders(): Table
    {
        $s = self::structure();
        [$label, $status, $merchant, $lines] = [$s->field('label'), $s->field('order_status'), $s->field('order_merchant'), $s->field('order_lines')];

        return new Table([
            self::DEMAND => [$label => ['Kiselev'], $status => ['209'], $lines => ['70', '71']],
            self::DRAFT  => [$label => ['LCSC · Kiselev'], $status => ['209'], $merchant => ['LCSC'], $lines => ['72']],
            self::ORDER  => [$label => ['Mouser'], $status => ['210'], $merchant => ['Mouser'], $lines => ['73']],
        ]);
    }

    private function purchases(): Table
    {
        $s = self::structure();
        [$label, $model, $quantity, $number, $demand, $ref] = [$s->field('label'), $s->field('purchase_model'), $s->field('purchase_quantity'), $s->field('purchase_number'), $s->field('purchase_demand'), $s->field('purchase_reference')];

        return new Table([
            70 => [$label => ['BC547C'], $model => ['3912'], $quantity => ['3']],
            71 => [$label => ['L7805'], $model => ['4000'], $quantity => ['2'], $ref => ['901']],
            72 => [$label => ['1N4148'], $model => ['4100'], $quantity => ['10'], $number => ['C1234'], $demand => ['60'], $ref => ['902']],
            73 => [$label => ['NE555'], $model => ['4200'], $quantity => ['4'], $ref => ['902']],
        ]);
    }

    /** The fixture with the order statuses purchasing needs; with `$composed` after the switch of D-1097. */
    private static function structure(bool $composed = false): Structure
    {
        $raw = Fixture::structure()->toArray();
        $raw['values'] += ['status_draft' => 209, 'status_ordered' => 210, 'status_cancelled' => 211];

        return Structure::fromArray($raw)->withComposed($composed ? ['order_lines'] : []);
    }

    #[Test]
    public function a_cart_read_back_goes_into_the_open_draft_of_its_firm_with_the_shops_numbers(): void
    {
        $s       = self::structure();
        $changes = (new Purchasing($s, '2026-12-05'))->cartImport('lcsc', 'Warenkorb', [4999 => ['label' => 'Kabel', 'quantity' => '3', 'number' => 'C99']], $this->orders(), $this->purchases());

        self::assertSame(['op' => 'create_record', 'ref' => 'k1', 'node' => $s->node('purchase')], $changes[0], 'the open LCSC draft takes it, no new draft');
        self::assertSame('C99', $changes[1]['values'][(string) $s->field('purchase_number')]);
        self::assertSame((string) self::DRAFT, end($changes)['record']);
    }

    #[Test]
    public function a_cart_of_a_firm_without_draft_opens_one(): void
    {
        $s       = self::structure();
        $changes = (new Purchasing($s, '2026-12-05'))->cartImport('Reichelt Elektronik', 'Warenkorb 05.12.2026', [3912 => ['label' => 'BC547C', 'quantity' => '10', 'number' => 'BC 547C']], $this->orders(), $this->purchases());

        self::assertSame(['op' => 'create_record', 'ref' => 'w1', 'node' => $s->node('order')], $changes[0]);
        self::assertSame('Reichelt Elektronik · Warenkorb 05.12.2026', $changes[1]['values'][(string) $s->field('label')]);
    }

    /** @return array<int, array<int, list<string>>> */
    private function rows(Table $table): array
    {
        $out = [];

        foreach ($table->ids() as $id) {
            $out[$id] = $table->valuesOf($id);
        }

        return $out;
    }
}
