<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/** One position of a reservation (D-1083): a material, how much, and the lot it is taken from if one is named. */
final class ReservationRow
{
    public function __construct(
        public readonly int $thing,
        public readonly string $quantity,
        public readonly ?int $lot = null,
        // «Aus Bestand zuweisen» (his choice 2026-11-13): the bill-of-materials position this row stands in for.
        public readonly ?int $position = null,
        // F58 (e2e 19.12.): the place it was taken where it lies — a lot split over places says where the reservation stands.
        public readonly ?int $place = null,
    ) {
    }
}
