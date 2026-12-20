<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Bookings;
use TaxmodStock\Core\Ledger;
use TaxmodStock\Core\LocationTree;
use TaxmodStock\Core\ReservationRow;
use TaxmodStock\Core\Reservations;
use TaxmodStock\Core\ReservedPlaces;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\Table;

/**
 * D-1083: a reservation is a Vorgang «Reservierung» per subject; it lowers the available stock, not the stock.
 *
 * Lot 60 (thing 30) holds 10 at place 3; reservation 90 for subject 500 names 4 of lot 60 (line 81) and 2 of thing 31
 * without a lot (line 82); Storno 91 takes 1 back from line 81.
 */
final class ReservationsTest extends TestCase
{
    #[Test]
    public function reservation_lines_move_no_stock(): void
    {
        self::assertSame(10.0, $this->ledger()->restOf(60));
        self::assertSame(13.0, (new Ledger(Fixture::structure(), $this->lots(), $this->lines()))->restOf(60), 'without the Vorgänge every line would count');
    }

    #[Test]
    public function a_position_counts_with_what_its_storno_left(): void
    {
        $list = $this->reservations();

        self::assertSame([30 => 3.0, 31 => 2.0], $list->reservedByThing());
        self::assertSame([60 => 3.0], $list->boundLots());
        self::assertSame(90, $list->forSubject(500));
        self::assertNull($list->forSubject(501));
        self::assertSame([90], array_keys($list->all()), 'the Storno is no reservation of its own');
        self::assertSame([90 => 3.0], $list->ofThing(30));
    }

    #[Test]
    public function a_reservation_taken_back_whole_stays_as_history_but_is_no_longer_open(): void
    {
        $s     = Fixture::structure();
        $lines = $this->lines();
        $deals = $this->deals();

        foreach ([84 => ['60', '-3', '30', '81'], 85 => ['', '-2', '31', '82']] as $line => [$lot, $quantity, $thing, $reverses]) {
            $lines = $lines->with($line, $s->field('line_lot'), $lot)->with($line, $s->field('line_quantity'), $quantity)
                ->with($line, $s->field('line_thing'), $thing)->with($line, $s->field('line_reverses'), $reverses);
        }

        foreach ([92 => '84', 93 => '85'] as $deal => $line) {
            $deals = $deals->with($deal, $s->field('transaction_kind'), '210')->with($deal, $s->field('transaction_reference'), '500')
                ->with($deal, $s->field('transaction_lines'), $line);
        }
        $list  = Reservations::from($s, $deals, $lines, new Ledger($s, $this->lots(), $lines, $deals));

        self::assertSame([90], array_keys($list->all()), 'D-1036: the head stays, its Stornos take it back');
        self::assertSame([], $list->all()[90]['positions']);
        self::assertSame([], $list->open(), 'a head with no position left is in no list');
        self::assertNull($list->forSubject(500), 'reserving again makes a new head');
        self::assertSame([], $list->reservedByThing());
    }

    #[Test]
    public function a_lot_gives_only_what_lies_free(): void
    {
        $list   = $this->reservations();
        $places = new ReservedPlaces(new LocationTree([3 => 'Regal'], [3 => 0]), []);

        $list->check([new ReservationRow(30, '7', 60), new ReservationRow(31, '99')], $this->ledger(), $places);
        self::assertTrue(true, '10 − 3 bound = 7 free; without a lot no limit');

        foreach ([[new ReservationRow(30, '8', 60)], [new ReservationRow(31, '1', 60)]] as $rows) {
            try {
                $list->check($rows, $this->ledger(), $places);
                self::fail('refused');
            } catch (StockError $e) {
                self::assertContains($e->reason, ['not_enough_free', 'no_lot']);
            }
        }

        $this->expectException(StockError::class);
        $list->check([new ReservationRow(30, '1', 60)], $this->ledger(), new ReservedPlaces(new LocationTree([3 => 'Regal'], [3 => 0]), [3 => true]));
    }

    #[Test]
    public function a_new_subject_gets_a_vorgang_with_its_reference_and_deadline(): void
    {
        $s       = Fixture::structure();
        $changes = (new Bookings($s, '2026-11-02'))->reserve(501, '2026-12-01', [new ReservationRow(31, '2')], null, $this->deals(), 'Reservierung');
        $line    = $changes[1]['values'];
        $deal    = end($changes)['values'];

        self::assertSame('31', $line[(string) $s->field('line_thing')]);
        self::assertArrayNotHasKey((string) $s->field('line_lot'), $line, 'no lot named');
        self::assertSame('210', $deal[(string) $s->field('transaction_kind')]);
        self::assertSame('501', $deal[(string) $s->field('transaction_reference')]);
        self::assertSame('2026-12-01', $deal[(string) $s->field('transaction_deadline')]);
    }

    /** F58 (e2e 19.12.): a lot split over places — the reservation taken at one place names it. */
    #[Test]
    public function a_reservation_taken_at_a_place_names_it(): void
    {
        $s       = Fixture::structure();
        $changes = (new Bookings($s, '2026-11-02'))->reserve(501, '', [new ReservationRow(30, '1', 60, null, 3)], null, $this->deals(), 'Reservierung');

        self::assertSame('3', $changes[1]['values'][(string) $s->field('line_location')]);

        $changes = (new Bookings($s, '2026-11-02'))->reserve(501, '', [new ReservationRow(30, '1', 60)], null, $this->deals(), 'Reservierung');

        self::assertArrayNotHasKey((string) $s->field('line_location'), $changes[1]['values'], 'the lot as a whole names no place');
    }

    #[Test]
    public function a_further_position_joins_the_open_reservation_of_its_subject(): void
    {
        $s       = Fixture::structure();
        $changes = (new Bookings($s, '2026-11-02'))->reserve(500, '', [new ReservationRow(30, '1', 60)], 90, $this->deals(), 'Reservierung');
        $last    = end($changes);

        self::assertSame('90', $last['record']);
        self::assertSame(['values' => ['81', '82', '@p1']], $last['values'][(string) $s->field('transaction_lines')]);
        self::assertCount(0, array_filter($changes, static fn (array $c): bool => $c['op'] === 'create_record' && $c['node'] === $s->node('transaction')), 'no second reservation');
    }

    #[Test]
    public function as_a_composition_a_further_position_is_a_new_part_beside_those_the_reservation_holds(): void
    {
        $s       = Fixture::composed();
        $changes = (new Bookings($s, '2026-11-02'))->reserve(500, '', [new ReservationRow(30, '1', 60)], 90, $this->deals(), 'Reservierung');

        self::assertCount(1, $changes, 'D-1097: no line of its own');
        self::assertSame('90', $changes[0]['record']);
        self::assertSame(['p1'], array_keys($changes[0]['values'][(string) $s->field('transaction_lines')]), 'only the new part: the held ones stay as they are');
        self::assertSame('60', $changes[0]['values'][(string) $s->field('transaction_lines')]['p1'][(string) $s->field('line_lot')]);
        self::assertSame('30', $changes[0]['values'][(string) $s->field('transaction_lines')]['p1'][(string) $s->field('line_thing')]);
    }

    #[Test]
    public function a_reservation_without_subject_is_refused(): void
    {
        $this->expectException(StockError::class);
        (new Bookings(Fixture::structure(), '2026-11-02'))->reserve(0, '', [new ReservationRow(31, '2')], null, $this->deals(), 'R');
    }

    #[Test]
    public function the_storno_takes_back_what_is_left_and_names_the_position(): void
    {
        $s         = Fixture::structure();
        $positions = $this->reservations()->toCancel(90);
        $changes   = (new Bookings($s, '2026-11-02 10:00:00'))->cancelReservation(500, $positions, 'Storno', 'Stefan');
        $lines     = array_values(array_filter($changes, static fn (array $c): bool => $c['op'] === 'set_values' && isset($c['values'][(string) $s->field('line_reverses')])));

        self::assertSame([['81', '-3'], ['82', '-2']], array_map(static fn (array $c): array => [$c['values'][(string) $s->field('line_reverses')], $c['values'][(string) $s->field('line_quantity')]], $lines));
        self::assertSame([82], array_keys($this->reservations()->toCancel(90, 82)), 'one position');

        $this->expectException(StockError::class);
        $this->reservations()->toCancel(90, 999);
    }

    /**
     * Stefan 22.11. «der Auftrag, der kommt und dem ich das zuweise, der kriegt das auch … da ist nur noch einen frei»:
     * inside a box reserved for project 700, a reservation for one of its orders may name a lot lying there; the 3 left
     * free of lot 60 (10 − 4 − 3 bound) in box 3 go to it, any other subject still gets nothing out of the box.
     */
    #[Test]
    public function an_order_of_the_box_project_may_name_a_lot_lying_in_the_box(): void
    {
        $list   = $this->reservations();
        $places = new ReservedPlaces(new LocationTree([3 => 'Kiste'], [3 => 0], [], [], [3 => 700]), [3 => true]);

        $list->check([new ReservationRow(30, '7', 60)], $this->ledger(), $places, 700);
        self::assertTrue(true, '10 − 3 bound = 7 for an order of project 700');

        foreach ([700, 0, 701] as $within) {
            try {
                $list->check([new ReservationRow(30, $within === 700 ? '8' : '1', 60)], $this->ledger(), $places, $within);
                self::fail('refused for ' . $within);
            } catch (StockError $e) {
                self::assertSame('not_enough_free', $e->reason);
            }
        }
    }

    /** D-1582: only an order of the project — not the project itself, another project, a sale, or for no project. */
    #[Test]
    public function only_an_order_of_the_project_refines_the_box(): void
    {
        $projects = [700 => true, 702 => true];
        $sales    = [701 => true];
        Reservations::checkRefinement(500, 700, $projects, $sales);
        Reservations::checkRefinement(701, 0, $projects, $sales);
        self::assertTrue(true, 'an order of project 700; no box asked');

        foreach ([[700, 700], [702, 700], [701, 700], [500, 701], [500, 999], [0, 700]] as [$subject, $within]) {
            try {
                Reservations::checkRefinement($subject, $within, $projects, $sales);
                self::fail('refused: ' . $subject . ' in ' . $within);
            } catch (StockError $e) {
                self::assertSame('not_an_order_of_project', $e->reason);
            }
        }
    }

    /**
     * D-1582: moving out of the box ends what an order was given there — first the free part goes, then the given one.
     * Box 3 holds 10 of lot 60, 3 of it given to 500: moving 7 out ends nothing, moving 9 ends 2.
     */
    #[Test]
    public function moving_out_of_the_box_ends_the_assignment(): void
    {
        $list   = $this->reservations();
        $places = new ReservedPlaces(new LocationTree([3 => 'Kiste', 4 => 'Regal'], [3 => 0, 4 => 0], [], [], [3 => 700]), [3 => true]);
        $out    = static fn (string $q): array => [new \TaxmodStock\Core\TransferRow(60, 3, 4, $q)];

        self::assertSame([], $list->endedBy($out('7'), $this->ledger(), $places));
        self::assertSame([90 => [81 => ['quantity' => 2.0, 'thing' => 30, 'lot' => 60]]], $list->endedBy($out('9'), $this->ledger(), $places));
        self::assertSame([], $list->endedBy([new \TaxmodStock\Core\TransferRow(60, 3, 3, '9')], $this->ledger(), $places), 'within the box nothing ends');

        $changes = (new Bookings(Fixture::structure(), '2026-11-22'))->transfer($out('10'), 'U', $this->ledger(), '', $places, [60 => true], 0, $list);
        $kinds   = array_values(array_filter(array_map(static fn (array $c): ?string => $c['values'][(string) Fixture::structure()->field('transaction_kind')] ?? null, $changes)));
        self::assertSame([(string) Fixture::structure()->value('kind_transfer'), (string) Fixture::structure()->value('kind_reservation')], $kinds, 'the Umbuchung and its Storno in one write');
    }

    /** D-1582: hanging the whole box out of its area ends the assignment; hung within the area, or with the flag on the box itself, nothing ends. */
    #[Test]
    public function hanging_the_box_out_of_its_area_ends_the_assignment(): void
    {
        $list = $this->reservations();
        $tree = new LocationTree([2 => 'Bereich', 3 => 'Kiste', 4 => 'Regal', 5 => 'Platz'], [2 => 0, 3 => 2, 4 => 0, 5 => 2], [], [], [2 => 700]);

        self::assertSame([90 => [81 => ['quantity' => 3.0, 'thing' => 30, 'lot' => 60]]], $list->endedByHang([3], 4, $this->ledger(), new ReservedPlaces($tree, [2 => true])));
        self::assertSame([], $list->endedByHang([3], 5, $this->ledger(), new ReservedPlaces($tree, [2 => true])), 'within the area');
        self::assertSame([], $list->endedByHang([3], 4, $this->ledger(), new ReservedPlaces($tree, [3 => true])), 'the flag goes along with the box');
    }

    /** What lies in a box and is named by an order's reservation counts once, not twice. */
    #[Test]
    public function a_reservation_inside_a_reserved_box_counts_once(): void
    {
        $places = new ReservedPlaces(new LocationTree([3 => 'Kiste'], [3 => 0], [], [], [3 => 700]), [3 => true]);

        self::assertSame([30 => 7.0], $places->reservedByThing($this->ledger(), $this->reservations()->boundLots()));
        self::assertSame([30 => 10.0], $places->reservedByThing($this->ledger()));
    }

    /** Inside the box a consumption for the project takes only what no order was given (10 − 3 = 7). */
    #[Test]
    public function inside_the_box_what_an_order_was_given_is_not_consumed_for_another(): void
    {
        $list   = $this->reservations();
        $places = new ReservedPlaces(new LocationTree([3 => 'Kiste'], [3 => 0], [], [], [3 => 700]), [3 => true]);

        $list->checkConsumption(60, '7', 3, \TaxmodStock\Core\Purpose::subject(700), $this->ledger(), $places);
        $list->checkConsumption(60, '10', 3, \TaxmodStock\Core\Purpose::subject(500), $this->ledger(), $places);
        $this->expectException(StockError::class);
        $list->checkConsumption(60, '8', 3, \TaxmodStock\Core\Purpose::subject(700), $this->ledger(), $places);
    }

    /** D-1720: a sale from the quota takes positions naming the lot first, then those of the material without a lot. */
    #[Test]
    public function a_sale_from_the_quota_takes_back_what_it_sold(): void
    {
        $taken = $this->reservations()->quotaTaken(500, [60 => '2'], $this->ledger());
        self::assertSame([81 => ['thing' => 30, 'lot' => 60, 'quantity' => 2.0]], $taken, 'line 81 holds 3 after its Storno');

        self::assertSame([81 => ['thing' => 30, 'lot' => 60, 'quantity' => 3.0]], $this->reservations()->quotaTaken(500, [60 => '5'], $this->ledger()), 'beyond the quota nothing more');
        self::assertSame([], $this->reservations()->quotaTaken(501, [60 => '1'], $this->ledger()));
    }

    /** D-1720: the Storno of a Storno line gives the reservation back — the sale from a quota taken back as a whole act. */
    #[Test]
    public function the_storno_of_a_storno_line_opens_the_position_again(): void
    {
        $s     = Fixture::structure();
        $lines = $this->lines()->with(86, $s->field('line_lot'), '60')->with(86, $s->field('line_quantity'), '1')
            ->with(86, $s->field('line_thing'), '30')->with(86, $s->field('line_reverses'), '83');
        $deals = $this->deals()->with(94, $s->field('transaction_kind'), '210')->with(94, $s->field('transaction_lines'), '86');
        $list  = Reservations::from($s, $deals, $lines, new Ledger($s, $this->lots(), $lines, $deals));

        self::assertSame([30 => 4.0, 31 => 2.0], $list->reservedByThing());
    }

    /** D-1720 (e2e Earth 06.12.): a Storno line counts though its Vorgang (naming the sale) was not read with the subject's. */
    #[Test]
    public function a_storno_line_counts_without_its_vorgang(): void
    {
        $s     = Fixture::structure();
        $lines = $this->lines()->with(87, $s->field('line_lot'), '60')->with(87, $s->field('line_quantity'), '-2')
            ->with(87, $s->field('line_thing'), '30')->with(87, $s->field('line_reverses'), '81');
        $list  = Reservations::from($s, $this->deals(), $lines, new Ledger($s, $this->lots(), $lines, $this->deals()));

        self::assertSame([30 => 1.0, 31 => 2.0], $list->reservedByThing());
    }

    private function lots(): Table
    {
        $s = Fixture::structure();

        return new Table([60 => [$s->field('lot_thing') => ['30'], $s->field('lot_location') => ['3'], $s->field('lot_date') => ['2026-10-01']]]);
    }

    private function lines(): Table
    {
        $s = Fixture::structure();

        return new Table([
            80 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['10']],
            81 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['4'], $s->field('line_thing') => ['30']],
            82 => [$s->field('line_quantity') => ['2'], $s->field('line_thing') => ['31']],
            83 => [$s->field('line_lot') => ['60'], $s->field('line_quantity') => ['-1'], $s->field('line_thing') => ['30'], $s->field('line_reverses') => ['81']],
        ]);
    }

    private function deals(): Table
    {
        $s = Fixture::structure();

        return new Table([
            89 => [$s->field('transaction_kind') => ['201'], $s->field('transaction_lines') => ['80']],
            90 => [$s->field('transaction_kind') => ['210'], $s->field('transaction_lines') => ['81', '82'], $s->field('transaction_reference') => ['500'], $s->field('transaction_date') => ['2026-11-02']],
            91 => [$s->field('transaction_kind') => ['210'], $s->field('transaction_lines') => ['83'], $s->field('transaction_reference') => ['500']],
        ]);
    }

    private function ledger(): Ledger
    {
        return new Ledger(Fixture::structure(), $this->lots(), $this->lines(), $this->deals());
    }

    private function reservations(): Reservations
    {
        return Reservations::from(Fixture::structure(), $this->deals(), $this->lines(), $this->ledger());
    }
}
