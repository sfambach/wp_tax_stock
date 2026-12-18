<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The fields of the tab «Lager» of one thing as its form sends them; null means not given (D-997).
 */
final class LagerInput
{
    public function __construct(
        public readonly bool $single,
        public readonly ?int $use,
        public readonly ?int $location,
        public readonly ?int $minimum,
        /** @var list<SourceRow>|null null when the form had no «Bezugsquellen» */
        public readonly ?array $sources = null,
        /** D-1019: the base unit and its prefix (node ids); none means «Stück». */
        public readonly ?int $unit = null,
        public readonly ?int $prefix = null,
        /** D-1360: the further Standard-Lagerorte after `$location`, in their order. @var list<int> */
        public readonly array $moreLocations = [],
    ) {
    }

    /** Nothing given: the Lager record of a material that is only known so far (F27) — no unit, place, minimum or source. */
    public static function none(): self
    {
        return new self(false, null, null, null);
    }
}
