<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Places «reserviert für Produktion» (D-1082): everything on such a place or on a place below it is reserved. Nothing
 * about it is stored at a material or a lot — it is computed from where things lie, so a box hung elsewhere takes its
 * whole content with it at once.
 *
 * Strict, his word «wir bleiben bei streng»: the reservation is freed only by moving the goods out of the area or by
 * consuming them for exactly the area's Bezug (D-1088), and goods already reserved may not go into such an area.
 *
 * ```mermaid
 * flowchart TD
 *   P["Platz P (reserviert)"] --> K["Kiste K"]
 *   K --> X["Posten: reserviert, Bezug = Projekt von K oder P, sonst «Produktion»"]
 *   X -->|Umbuchung hinaus| F["frei"]
 *   X -->|Verbrauch für genau diesen Bezug| V["verbraucht"]
 *   S["Verkaufsbox (Platzfunktion «Verkauf»)"] --> Y["Posten: reserviert, Bezug = Verkauf"]
 *   Y -->|Verkauf oder Angebot| V
 * ```
 *
 * D-1721 (Stefan 06.12. «Eingang in die Verkaufsbox reserviert automatisch»): a place with the function «Verkauf» is such
 * an area too, its Bezug any sale — what comes in or is moved there is reserved, nothing booked for it.
 */
final class ReservedPlaces
{
    /** @var array<int, int|null> place → its reserving place, computed once per place */
    private array $reservingOf = [];

    /**
     * @param array<int, true> $flagged the places carrying the flag themselves
     * @param bool $locksBetweenAreas whether goods of one reserved area may not go straight into another — off by default, his word
     *                                2026-11-22: «nett gedacht, die Sperre, aber ich konnte es dann rausbuchen … und dann wieder aufs
     *                                Gebinde buchen … mach sie schaltbar und nimm sie standardmäßig raus»
     * @param array<int, true> $forSale D-1721: the places with the function «Verkauf» themselves — reserved areas whose Bezug is any sale
     */
    public function __construct(private readonly LocationTree $tree, array $flagged, private readonly bool $locksBetweenAreas = false, private readonly array $forSale = [])
    {
        // D-1721: a sales box is a reserved area itself.
        $this->marked  = $flagged;
        $this->flagged = $flagged + $forSale;
    }

    /** @var array<int, true> the places carrying the flag «reserviert für Produktion» themselves, sales boxes not counted */
    private readonly array $marked;

    /** @var array<int, true> the reserving places: flagged ones and sales boxes */
    private readonly array $flagged;

    /** @param array<int, true> $forSale the places carrying the function «Verkauf» themselves (D-1720) */
    public static function from(Structure $s, Table $places, LocationTree $tree, bool $locksBetweenAreas = false, array $forSale = []): self
    {
        $flagged = [];

        if ($s->hasField('location_reserved')) {
            foreach ($places->ids() as $id) {
                if ($places->first($id, $s->field('location_reserved')) === '1') {
                    $flagged[$id] = true;
                }
            }
        }

        return new self($tree, $flagged, $locksBetweenAreas, $forSale);
    }

    /** D-1721: whether what lies at `$place` is reserved by a sales box — for a sale, not for production. */
    public function isForSale(int $place): bool
    {
        $holder = $this->reservingPlaceOf($place);

        return $holder !== null && isset($this->forSale[$holder]);
    }

    /** D-1721: whether the reserving place `$area` is a sales box. */
    public function isSaleArea(int $area): bool
    {
        return isset($this->forSale[$area]);
    }

    public function isFlagged(int $place): bool
    {
        return isset($this->flagged[$place]);
    }

    /** Stefan 02.01.2027: whether `$place` carries the flag «reserviert für Produktion» itself — a sales box alone does not. */
    public function isMarkedForProduction(int $place): bool
    {
        return isset($this->marked[$place]);
    }

    /** @return list<int> */
    public function flagged(): array
    {
        return array_keys($this->flagged);
    }

    /** The nearest flagged place at or above `$place` — the one whose reservation holds what lies there; null when free. */
    public function reservingPlaceOf(int $place): ?int
    {
        if ($place <= 0 || $this->flagged === []) {
            return null;
        }

        if (! array_key_exists($place, $this->reservingOf)) {
            $this->reservingOf[$place] = null;

            foreach (array_reverse($this->tree->lineOf($place)) as $at) {
                if (isset($this->flagged[$at])) {
                    $this->reservingOf[$place] = $at;
                    break;
                }
            }
        }

        return $this->reservingOf[$place];
    }

    /**
     * Stefan 22.12. (bulk «Umbuchen nach …» on «Eingebucht»): no lot lying in a reserved area (project box, «Produktion», sale box)
     * and none a reservation names — moved out, it would end that reservation unasked (D-1582). The first such lot is refused.
     *
     * @param list<array{0: int, 1: int}> $lotsAt lot and the place it lies at
     * @param array<int, true>            $bound  lots a reservation names
     */
    public function checkBulkTransfer(array $lotsAt, array $bound): void
    {
        foreach ($lotsAt as [$lot, $from]) {
            if (isset($bound[$lot]) || $this->reservingPlaceOf($from) !== null) {
                throw StockError::lotInReservedArea($lot);
            }
        }
    }

    /**
     * An Umbuchung into a reserved area takes no lot a reservation names. Goods of another area go straight in unless the
     * setting locks it ({@see self::__construct()}); within one area, and out of it, goods move freely.
     */
    public function checkTransfer(int $lot, int $from, int $to, bool $bound): void
    {
        $target = $this->reservingPlaceOf($to);

        if ($target === null) {
            return;
        }

        $source = $this->reservingPlaceOf($from);

        // D-1582: what an order of the box was given moves within the box like the rest; D-1583: between areas only with the lock on.
        if ($source !== $target && ($bound || ($this->locksBetweenAreas && $source !== null))) {
            throw StockError::alreadyReserved($lot);
        }
    }

    /**
     * The Bezug of what lies at `$place` in a reserved area: the project of the nearest place up the tree, 0 for
     * «Produktion» (D-1082).
     */
    public function subjectAt(int $place): int
    {
        return $this->tree->projectIdOf($place);
    }

    /**
     * Inside a reserved area only a consumption for exactly its Bezug (D-1088): the project of the nearest place up the
     * tree, or «Produktion» chosen explicitly where there is none. Any other purpose moves the goods out first (D-1082).
     */
    public function checkConsumption(int $place, ?Purpose $purpose = null): void
    {
        if ($this->reservingPlaceOf($place) === null) {
            return;
        }

        // D-1721: a sales box gives to a sale (or an offer of one) only.
        if ($this->isForSale($place)) {
            if (! ($purpose ?? Purpose::none())->sale) {
                throw StockError::reservedForSale($place);
            }

            return;
        }

        if (! ($purpose ?? Purpose::none())->matchesPlace($this->subjectAt($place))) {
            throw StockError::reservedForProduction($place);
        }
    }

    /**
     * Hanging a place under another moves everything in it: into a reserved area only what is not reserved by an area
     * outside the place, or by a reservation naming the lot.
     *
     * @param array<int, true> $bound lots a reservation names
     */
    public function checkHang(int $place, int $parent, Ledger $ledger, array $bound): void
    {
        $target = $parent > 0 ? $this->reservingPlaceOf($parent) : null;

        if ($target === null) {
            return;
        }

        $inside = array_flip($this->tree->withAllBelow($place));

        foreach ($ledger->stockByPlace() as $lot => $places) {
            foreach (array_keys($places) as $at) {
                if (! isset($inside[$at])) {
                    continue;
                }

                $holder = $this->reservingPlaceOf($at);

                if ((isset($bound[$lot]) && $holder !== $target) || ($holder !== null && ! isset($inside[$holder]) && $holder !== $target)) {
                    throw StockError::alreadyReserved($lot);
                }
            }
        }
    }

    /**
     * Setting the flag makes what lies there reserved: not over goods a reservation already names.
     *
     * @param array<int, true> $bound
     */
    public function checkFlag(int $place, Ledger $ledger, array $bound): void
    {
        $inside = array_flip($this->tree->withAllBelow($place));

        foreach ($ledger->stockByPlace() as $lot => $places) {
            if (isset($bound[$lot]) && array_intersect_key($places, $inside) !== []) {
                throw StockError::alreadyReserved($lot);
            }
        }
    }

    /**
     * What each reserved area holds — its reservation's positions, computed (D-1083: read-only).
     *
     * @return array<int, array<int, array<int, float>>> reserving place → lot → place → quantity
     */
    public function holdings(Ledger $ledger): array
    {
        $out = [];

        foreach ($ledger->stockByPlace() as $lot => $places) {
            foreach ($places as $place => $quantity) {
                $holder = $this->reservingPlaceOf($place);

                if ($holder !== null) {
                    $out[$holder][$lot][$place] = $quantity;
                }
            }
        }

        return $out;
    }

    /**
     * How much of each thing lies in reserved areas — D-1582 less what a reservation names there, which that reservation
     * already counts (one reservation per piece).
     *
     * D-1721: `$onlySale` true counts the sales boxes only.
     *
     * @param array<int, float> $bound lot → quantity a reservation names
     * @return array<int, float> thing → quantity
     */
    public function reservedByThing(Ledger $ledger, array $bound = [], bool $onlySale = false): array
    {
        $out = [];

        foreach ($this->holdings($ledger) as $area => $lots) {
            if ($onlySale && ! $this->isSaleArea($area)) {
                continue;
            }

            foreach ($lots as $lot => $places) {
                $here          = array_sum($places);
                $named         = min($here, $bound[$lot] ?? 0.0);
                $bound[$lot]   = ($bound[$lot] ?? 0.0) - $named;
                $thing         = (int) $ledger->thingOf($lot);
                $out[$thing]   = ($out[$thing] ?? 0.0) + $here - $named;
            }
        }

        return $out;
    }
}
