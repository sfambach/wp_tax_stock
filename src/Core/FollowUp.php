<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * One Folgebuchung: a later Vorgang that builds on stock an earlier one put in, and so has to be cancelled first.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/lager/konzept.md §3.5a
 */
final class FollowUp
{
    /** @param list<int> $lots the lots its lines book on */
    public function __construct(
        public readonly int $deal,
        public readonly int $kind,
        public readonly string $date,
        public readonly string $title,
        public readonly int $parent,
        public readonly int $depth,
        public readonly array $lots,
    ) {
    }
}
