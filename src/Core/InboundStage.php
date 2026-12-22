<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Where an incoming order stands on the goods receipt cockpit (D-1001): one tab per case, «none» only under «Alle», «archived» only under its own tab (D-1008).
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/lager/cockpit-wareneingang.md WC1
 */
enum InboundStage: string
{
    case Ordered = 'ordered';
    case Shipped = 'shipped';
    case Arrived = 'arrived';
    case Booked  = 'booked';
    case Archived = 'archived';
    case None    = 'none';

    /** @return list<self> the stages that have a tab, in their order */
    public static function tabs(): array
    {
        return [self::Ordered, self::Shipped, self::Arrived, self::Booked];
    }

    /**
     * Shown under «Alle»: every stage but the archive, unless he searches there. Stefan 22.12. (Amazon 306-1001755-8609103,
     * ordered before the start day: «die ist nicht sichtbar wegen archiv fehler»): «Alle» is where an order is looked up (F46),
     * so a search finds an archived order too.
     */
    public function inAll(bool $searching): bool
    {
        return $searching || $this !== self::Archived;
    }
}
