<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stock on hand, computed from the movements: nothing about a quantity is stored (D-956, D-1030).
 *
 * A Pos line moves at a place: the place it names (D-1039, «Umbuchung»), else the place its lot came in. So the quantity
 * of a lot per place is the sum of its lines there, and a lot booked before lines had a place lies wholly where it came in.
 * Lines of a reservation (D-1083) move nothing: they lower what is available, not what is there.
 *
 * ```mermaid
 * flowchart LR
 *   P["Vorgänge Pos: Menge ±, Lagerort 0..1"] -->|sum per lot and place| O["Posten an einem Ort"]
 *   O -->|sum per lot| L["Bestandsposten: rest"]
 *   L -->|sum per thing| M["Ding: Bestand"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/lager/konzept.md §3.5a
 */
final class Ledger
{
    /** Below this a quantity counts as nothing; decimals from the model add up with float noise. */
    private const NOTHING = 0.0000001;

    /** @var array<int, float> lot id → rest */
    private array $rest = [];

    /** @var array<int, int> lot id → thing id (D-995: the thing is the material) */
    private array $thingOf = [];

    /** @var array<int, string> lot id → receipt date */
    private array $dateOf = [];

    /** @var array<int, list<int>>|null thing → its lots, oldest first; see {@see self::lotsByThing()} */
    private ?array $lotsByThing = null;

    /** @var array<int, string> lot id → the expiry date of its batch (2.0 item B5), only lots that have one */
    private array $expiryOf = [];

    /** @var array<int, int> lot id → the place it came in, 0 when it names none */
    private array $homeOf = [];

    /** @var array<int, true> lots a Storno took back whole ({@see Storno::takenBackLots()}) */
    private array $takenBack = [];

    /** @var array<int, array<int, float>> lot id → place id → quantity there */
    private array $at = [];

    /** @var array<int, array<int, float>>|null {@see self::stockByPlace()}, built once */
    private ?array $byPlace = null;

    /** @param Table|null $transactions the Vorgänge, to leave out the lines of reservations; without them every line counts */
    public function __construct(Structure $structure, Table $lots, Table $lines, ?Table $transactions = null)
    {
        foreach ($lots->ids() as $lot) {
            $this->thingOf[$lot]    = (int) $lots->first($lot, $structure->field('lot_thing'));
            $this->dateOf[$lot]     = (string) $lots->first($lot, $structure->field('lot_date'));
            $this->homeOf[$lot]     = (int) $lots->first($lot, $structure->field('lot_location'));
            $this->rest[$lot]       = 0.0;
            $this->at[$lot]         = [];
        }

        $skip     = $transactions === null ? [] : self::reservationLines($structure, $transactions);
        $place    = $structure->hasField('line_location') ? $structure->field('line_location') : null;
        $reverses = $structure->hasField('line_reverses') ? $structure->field('line_reverses') : null;
        $first    = [];
        $named    = [];

        foreach ($lines->ids() as $line) {
            $lot = (int) $lines->first($line, $structure->field('line_lot'));

            if (isset($this->rest[$lot]) && (! isset($first[$lot]) || $line < $first[$lot])) {
                $first[$lot] = $line;
            }

            if ($reverses !== null && (int) $lines->first($line, $reverses) > 0) {
                $named[(int) $lines->first($line, $reverses)] = true;
            }

            // A line on a lot that no longer exists counts nowhere rather than inventing a lot.
            if (! isset($this->rest[$lot]) || isset($skip[$line])) {
                continue;
            }

            $quantity          = (float) $lines->first($line, $structure->field('line_quantity'));
            $where             = $place === null ? 0 : (int) $lines->first($line, $place);
            $where             = $where > 0 ? $where : $this->homeOf[$lot];
            $this->rest[$lot] += $quantity;
            $this->at[$lot][$where] = ($this->at[$lot][$where] ?? 0.0) + $quantity;
        }

        // W1-01: a lot whose first line a Storno cancels was taken back whole; it stays in the book, not in the lists.
        $this->takenBack = array_fill_keys(array_keys(array_filter($first, static fn (int $line): bool => isset($named[$line]))), true);
    }

    /**
     * Stage 1.2 step 1: the book of these lots as the stored place stock says it — no line read. Used where the switch says
     * «read»; the rows are what the bookings said when they were written ({@see PlaceStock}), compared every night.
     *
     * @param iterable<array{lot: int, place: int, quantity: float}> $rows
     */
    public static function fromStored(Structure $structure, Table $lots, iterable $rows): self
    {
        $ledger = new self($structure, $lots, new Table([]));

        foreach ($rows as $row) {
            if (! isset($ledger->rest[$row['lot']])) {
                continue;
            }

            $ledger->at[$row['lot']][$row['place']] = ($ledger->at[$row['lot']][$row['place']] ?? 0.0) + $row['quantity'];
            $ledger->rest[$row['lot']] += $row['quantity'];
        }

        return $ledger;
    }

    /**
     * The lines of the Vorgänge of kind «Reservierung» (D-1083), which move no stock.
     *
     * @return array<int, true>
     */
    public static function reservationLines(Structure $s, Table $transactions): array
    {
        if (! $s->hasValue('kind_reservation')) {
            return [];
        }

        $out = [];

        foreach ($transactions->ids() as $deal) {
            if ((int) $transactions->first($deal, $s->field('transaction_kind')) === $s->value('kind_reservation')) {
                foreach ($transactions->all($deal, $s->field('transaction_lines')) as $line) {
                    $out[(int) $line] = true;
                }
            }
        }

        return $out;
    }

    /**
     * Where a lot lies and how much: every place where its lines leave something other than nothing.
     *
     * @return array<int, float> place id → quantity (0: the lot names no place)
     */
    public function placesOf(int $lot): array
    {
        return array_filter($this->at[$lot] ?? [], static fn (float $q): bool => abs($q) > self::NOTHING);
    }

    /**
     * A lot that lies nowhere any more — e.g. counted in and merged into another lot at once (his question 2026-11-30 «'Ne
     * Position mit Menge null»). A lot below nothing somewhere is not empty: it must stay in sight to be put right.
     */
    public function isEmpty(int $lot): bool
    {
        return $this->placesOf($lot) === [];
    }

    /**
     * Lots below nothing at some place — what an Umbuchung leaves when the lot's «Lagerort» was changed by hand afterwards
     * (his report 2026-11-08): the old place goes negative, the new one counts twice.
     *
     * @return list<int>
     */
    public function misplaced(): array
    {
        return array_keys(array_filter($this->at, static fn (array $places): bool => array_filter($places, static fn (float $q): bool => $q < -self::NOTHING) !== []));
    }

    public function restAt(int $lot, int $place): float
    {
        return $this->at[$lot][$place] ?? 0.0;
    }

    /** The place the lot came in; its lines without a place of their own lie there. */
    public function homeOf(int $lot): int
    {
        return $this->homeOf[$lot] ?? 0;
    }

    /**
     * Everything that lies somewhere, as lot → place → quantity, only what is more than nothing.
     *
     * @return array<int, array<int, float>>
     */
    public function stockByPlace(): array
    {
        // Profiled 11.12. (order page «Bereitstellung», 4 s): asked 821 times per request; the book does not change after it is built.
        if ($this->byPlace !== null) {
            return $this->byPlace;
        }

        $out = [];

        foreach (array_keys($this->at) as $lot) {
            foreach ($this->placesOf($lot) as $place => $quantity) {
                if ($quantity > 0.0) {
                    $out[$lot][$place] = $quantity;
                }
            }
        }

        return $this->byPlace = $out;
    }

    public function restOf(int $lot): float
    {
        return $this->rest[$lot] ?? 0.0;
    }

    public function stockOf(int $thing): float
    {
        $sum = 0.0;

        foreach ($this->lotsOf($thing) as $lot) {
            $sum += $this->rest[$lot];
        }

        return $sum;
    }

    /**
     * Umbuchung #140497 (Stefan 19.12. «er hat wohl die anderen beiden positionen storniert»): the other lots of the moved
     * lots' material that still lie at the place — what «Quelle danach leer» (D-1438) would book out besides the moved ones.
     *
     * @param list<int> $moved
     * @return array<int, float> lot → rest at the place, oldest first
     */
    public function otherLotsAt(array $moved, int $place): array
    {
        $others = [];

        foreach (array_unique(array_filter(array_map(fn (int $lot): ?int => $this->thingOf($lot), $moved))) as $thing) {
            foreach ($this->lotsOf($thing) as $lot) {
                $rest = $this->restAt($lot, $place);

                if (! in_array($lot, $moved, true) && $rest > 1e-9) {
                    $others[$lot] = $rest;
                }
            }
        }

        return $others;
    }

    /**
     * The lots of a thing, oldest first (receipt date, then id).
     *
     * @return list<int>
     */
    public function lotsOf(int $thing): array
    {
        return $this->lotsByThing()[$thing] ?? [];
    }

    /**
     * Every thing with its lots, oldest first — sorted once for the whole book. A lot taken back by a Storno is left out.
     *
     * Review 2026-11-17 (Befund 1): the material list asked this per row and each call filtered every lot; 3400 materials
     * and 3000 lots took 1357 ms. The book does not change after it is built, so one pass serves every row.
     *
     * @return array<int, list<int>>
     */
    private function lotsByThing(): array
    {
        if ($this->lotsByThing === null) {
            $lots = array_keys($this->thingOf);

            usort($lots, fn (int $a, int $b): int => [$this->dateOf[$a], $a] <=> [$this->dateOf[$b], $b]);

            $this->lotsByThing = [];

            foreach ($lots as $lot) {
                if (! isset($this->takenBack[$lot])) {
                    $this->lotsByThing[$this->thingOf[$lot]][] = $lot;
                }
            }
        }

        return $this->lotsByThing;
    }

    /**
     * 2.0 item B5 (provisional): the expiry dates of the lots' batches — given, taking goes «first expired, first out» (FEFO).
     *
     * @param array<int, string> $expiryOf lot → Y-m-d
     */
    public function expiring(array $expiryOf): self
    {
        $this->expiryOf = array_filter(array_map(static fn (mixed $d): string => substr(trim((string) $d), 0, 10), $expiryOf));

        return $this;
    }

    /**
     * The lots of a thing in the order they are taken: FEFO — a lot whose batch expires sooner first, lots without an expiry
     * after them — and within that oldest first (FIFO). Without any expiry exactly {@see self::lotsOf()}.
     *
     * @return list<int>
     */
    public function lotsToTake(int $thing): array
    {
        $lots = $this->lotsOf($thing);

        if ($this->expiryOf === [] || count($lots) < 2) {
            return $lots;
        }

        $rank = array_flip($lots);
        usort($lots, fn (int $a, int $b): int => [$this->expiryOf[$a] ?? '9999-99-99', $rank[$a]] <=> [$this->expiryOf[$b] ?? '9999-99-99', $rank[$b]]);

        return $lots;
    }

    /** 2.0 item B5: the expiry date of a lot's batch, '' without one. */
    public function expiryOf(int $lot): string
    {
        return $this->expiryOf[$lot] ?? '';
    }

    /**
     * The lot a consumption takes from unless the user picks another: the first to take with something left (FEFO, then FIFO).
     * Without any such lot the oldest lot overall — a consumption may push the stock below zero (concept §11).
     */
    public function proposedLot(int $thing): int
    {
        $lots = $this->lotsToTake($thing);

        foreach ($lots as $lot) {
            if ($this->rest[$lot] > 0) {
                return $lot;
            }
        }

        return $lots[0] ?? throw StockError::noLot($thing);
    }

    public function thingOf(int $lot): ?int
    {
        return $this->thingOf[$lot] ?? null;
    }

    /** @return list<int> */
    public function things(): array
    {
        return array_values(array_unique($this->thingOf));
    }

    /**
     * The purchases received already: those some lot names as its origin. With the lines, a lot whose receipt a Storno took
     * back ({@see Storno::takenBackLots()}) no longer counts — its purchase stands under «Angekommen» again.
     *
     * @return array<int, true>
     */
    public static function receivedPurchases(Structure $structure, Table $lots, ?Table $lines = null): array
    {
        $received = [];
        $back     = $lines === null ? [] : (new Storno($structure))->takenBackLots($lines);

        foreach ($lots->ids() as $lot) {
            if (isset($back[$lot])) {
                continue;
            }

            $purchase = (int) $lots->first($lot, $structure->field('lot_purchase'));

            if ($purchase > 0) {
                $received[$purchase] = true;
            }
        }

        return $received;
    }
}
