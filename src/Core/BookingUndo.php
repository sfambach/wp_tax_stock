<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Whether an undo would take a booking away (D-1701, Idealbild «nie Löschen», D-1036): an act that created Vorgänge or their
 * lines is a booking, and a booking goes back by Storno — a counter-booking — never by removing its rows.
 *
 * ```mermaid
 * flowchart LR
 *   U["undo_act N: records it would remove"] --> B{"Vorgänge or lines among them?"}
 *   B -- no --> P["let it through"]
 *   B -- yes --> F{"Folgebuchungen?"}
 *   F -- yes --> R1["refuse: cancel these first, in this order"]
 *   F -- no --> R2["refuse: cancel the Vorgang"]
 * ```
 *
 * An act that only changed lines (a data job such as D-1656) removes none and is let through: its undo gives values back.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/lager/konzept.md §3.5a
 */
final class BookingUndo
{
    public function __construct(private readonly Structure $structure, private readonly Table $transactions, private readonly Table $lines)
    {
    }

    /**
     * The refusal for an undo that would remove these records, or null when none of them is a booking.
     *
     * @param list<int> $removed records the undo would remove
     */
    public function refusal(array $removed): ?StockError
    {
        $deals = array_values(array_filter($removed, fn (int $id): bool => $this->transactions->has($id)));
        $lines = array_values(array_filter($removed, fn (int $id): bool => $this->lines->has($id)));

        if ($deals === [] && $lines === []) {
            return null;
        }

        $s = $this->structure;

        foreach ($this->transactions->ids() as $deal) {
            if (in_array($deal, $deals, true)) {
                continue;
            }

            foreach ($this->transactions->all($deal, $s->field('transaction_lines')) as $line) {
                if (in_array((int) $line, $lines, true)) {
                    $deals[] = $deal;
                    break;
                }
            }
        }

        $followUps = (new FollowUpBookings($s, $this->transactions, $this->lines))->ofLines($lines, $deals);

        if ($followUps !== []) {
            $mine = array_map(fn (int $line): int => (int) $this->lines->first($line, $s->field('line_lot')), $lines);
            $lot  = array_values(array_intersect($followUps[count($followUps) - 1]->lots, $mine))[0] ?? ($mine[0] ?? 0);

            return StockError::followUpBookings($lot, FollowUpBookings::deals($followUps));
        }

        sort($deals);

        return StockError::bookingIsNotUndone(array_values(array_unique($deals)));
    }
}
