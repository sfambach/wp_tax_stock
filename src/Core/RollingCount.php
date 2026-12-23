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
}
