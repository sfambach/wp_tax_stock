<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The Folgebuchungen of a booking (Idealbild P0 «Buchungsprinzip und Storno», D-1036 «Unterprozesse werden vorher angezeigt»):
 * every later Vorgang that books on a lot the booking put stock into, and — recursively — on the lots those put stock into.
 * A Storno and the line it cancels count for nothing. The answer is in Storno order: latest first.
 *
 * Built once from the Vorgänge and their lines (CD-7); every question after that walks the index, no read.
 *
 * ```mermaid
 * flowchart LR
 *   B["booking: +n on lot P"] --> L["later lines on P, not cancelled"]
 *   L --> V["their Vorgänge = Folgebuchungen"]
 *   V -->|"+m on lot Q"| L2["later lines on Q"] --> V2["…"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/lager/konzept.md §3.5a
 */
final class FollowUpBookings
{
    /** @var array<int, int> line → its Vorgang */
    private array $owner = [];

    /** @var array<int, list<int>> lot → its lines, ascending */
    private array $byLot = [];

    /** @var array<int, true> lines a Storno pairs off */
    private array $paired;

    /** @var array<int, true> lines of reservations: they lower what is available, they put nothing in (D-1083) */
    private array $reserved;

    public function __construct(private readonly Structure $structure, private readonly Table $transactions, private readonly Table $lines)
    {
        $s = $structure;

        foreach ($transactions->ids() as $deal) {
            foreach ($transactions->all($deal, $s->field('transaction_lines')) as $line) {
                $this->owner[(int) $line] = $deal;
            }
        }

        foreach ($lines->ids() as $line) {
            $this->byLot[(int) $lines->first($line, $s->field('line_lot'))][] = $line;
        }

        foreach ($this->byLot as &$list) {
            sort($list);
        }
        unset($list);

        $this->paired   = (new Storno($structure))->pairedLines($lines);
        $this->reserved = Ledger::reservationLines($structure, $transactions);
    }

    /**
     * The Folgebuchungen of a Vorgang, or of one of its lines.
     *
     * @return list<FollowUp>
     */
    public function ofDeal(int $deal, ?int $line = null): array
    {
        $mine = $line !== null ? [$line] : array_map('intval', $this->transactions->all($deal, $this->structure->field('transaction_lines')));

        return $this->ofLines($mine, [$deal]);
    }

    /**
     * The Folgebuchungen of the given lines: what books later on the lots they put stock into. A Vorgang in `$own` is never
     * its own Folgebuchung.
     *
     * @param list<int> $lines
     * @param list<int> $own
     * @return list<FollowUp>
     */
    public function ofLines(array $lines, array $own = []): array
    {
        $s       = $this->structure;
        $seen    = array_fill_keys($own, true);
        $found   = [];
        $queue   = array_map(static fn (int $line): array => [$line, 0, 1], array_values(array_filter($lines, fn (int $line): bool => $this->putsIn($line))));

        while ($queue !== []) {
            [$line, $parent, $depth] = array_shift($queue);
            $lot = (int) $this->lines->first($line, $s->field('line_lot'));

            foreach ($this->byLot[$lot] ?? [] as $later) {
                $deal = $this->owner[$later] ?? 0;

                if ($later <= $line || isset($this->paired[$later]) || $deal === 0 || isset($seen[$deal])) {
                    continue;
                }

                $seen[$deal]  = true;
                $mine         = array_map('intval', $this->transactions->all($deal, $s->field('transaction_lines')));
                $found[$deal] = new FollowUp(
                    $deal,
                    (int) $this->transactions->first($deal, $s->field('transaction_kind')),
                    (string) ($this->transactions->first($deal, $s->field('transaction_date')) ?? ''),
                    (string) ($this->transactions->first($deal, $s->field('label')) ?? ''),
                    $parent > 0 ? $parent : ($this->owner[$line] ?? 0),
                    $depth,
                    array_values(array_unique(array_map(fn (int $one): int => (int) $this->lines->first($one, $s->field('line_lot')), $mine)))
                );

                foreach ($mine as $next) {
                    if ($this->putsIn($next) && ! isset($this->paired[$next])) {
                        $queue[] = [$next, $deal, $depth + 1];
                    }
                }
            }
        }

        // Storno order: whatever was booked last goes first — a Folgebuchung is always later than what it builds on.
        $last = fn (FollowUp $f): int => max([0, ...array_map('intval', $this->transactions->all($f->deal, $s->field('transaction_lines')))]);
        $out  = array_values($found);
        usort($out, static fn (FollowUp $a, FollowUp $b): int => $last($b) <=> $last($a));

        return $out;
    }

    /**
     * The Folgebuchungen that stand in the way: those whose kind is not one of `$neutral`.
     *
     * @param list<FollowUp> $followUps
     * @param list<int> $neutral kinds that do not keep a Storno, e.g. a move when the Storno takes out where the lot lies now
     * @return list<FollowUp>
     */
    public static function blocking(array $followUps, array $neutral): array
    {
        return array_values(array_filter($followUps, static fn (FollowUp $f): bool => ! in_array($f->kind, $neutral, true)));
    }

    /** @param list<FollowUp> $followUps @return list<int> */
    public static function deals(array $followUps): array
    {
        return array_map(static fn (FollowUp $f): int => $f->deal, $followUps);
    }

    /** A line puts stock in when it books a positive quantity on a lot. */
    private function putsIn(int $line): bool
    {
        $s = $this->structure;

        return ! isset($this->reserved[$line]) && (int) $this->lines->first($line, $s->field('line_lot')) > 0 && (float) $this->lines->first($line, $s->field('line_quantity')) > 0.0;
    }
}
