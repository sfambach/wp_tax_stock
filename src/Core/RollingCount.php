<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * N5 (2.0, Idealbild): rolling stocktaking — every place that holds stock is counted once within a cycle; the places whose last
 * count is longest ago (never counted first) are due. A count without differences counts too.
 */
final class RollingCount
{
    public const DAYS_DEFAULT = 365;

    /**
     * @param array<int, ?string> $counted place → the day it was last counted (Y-m-d…), null: never
     * @return list<int> the due places, never counted first, then the oldest count first
     */
    public static function due(array $counted, string $today, int $days): array
    {
        $limit = (new \DateTimeImmutable(substr($today, 0, 10)))->modify('-' . max(1, $days) . ' days')->format('Y-m-d');
        $due   = array_filter($counted, static fn (?string $day): bool => $day === null || $day === '' || substr($day, 0, 10) <= $limit);
        uksort($due, static fn (int $a, int $b): int => [(string) $due[$a], $a] <=> [(string) $due[$b], $b]);

        return array_keys($due);
    }

    /**
     * N5b (2.0): a place that held stock at the last look and holds none now was booked empty — it should be counted once to
     * confirm it. Such places stay pending from the day they were seen empty until a count on or after that day; a place that
     * fills again drops out.
     *
     * @param list<int>             $before  places with stock at the last look
     * @param list<int>             $now     places with stock now
     * @param array<int, string>    $pending place → the day it was seen empty
     * @param array<int, ?string>   $counted place → the day it was last counted, null: never
     * @return array<int, string> the places still to be counted empty, place → day
     */
    public static function emptied(array $before, array $now, array $pending, array $counted, string $today): array
    {
        $day  = substr($today, 0, 10);
        $here = array_flip($now);

        foreach (array_diff($before, $now) as $place) {
            $pending[$place] ??= $day;
        }

        $out = [];

        foreach ($pending as $place => $since) {
            $last = substr((string) ($counted[$place] ?? ''), 0, 10);

            if (! isset($here[$place]) && ($last === '' || $last < $since)) {
                $out[(int) $place] = (string) $since;
            }
        }

        ksort($out);

        return $out;
    }
}
