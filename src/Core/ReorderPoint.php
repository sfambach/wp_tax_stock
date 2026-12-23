<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * N1 (2.0, Idealbild, provisional): when to reorder and how much — the minimum stock plus what is used while the order is on
 * its way (use per day × the source's lead time), and at least the source's minimum order quantity.
 */
final class ReorderPoint
{
    /** The point below which the material is reordered; the plain minimum where no lead time or use is known. */
    public static function point(float $minimum, float $perDay, int $leadDays): float
    {
        return $minimum <= 0.0 ? 0.0 : $minimum + ($leadDays > 0 && $perDay > 0.0 ? ceil($perDay * $leadDays) : 0.0);
    }

    /** What to order: up to the point, at least the minimum order quantity, at least one. */
    public static function quantity(float $point, float $stock, float $open, float $minimumOrder = 0.0): int
    {
        return max(1, (int) ceil($point - $stock - $open), (int) ceil($minimumOrder));
    }

    /**
     * The source whose terms count: the shortest lead time named, else the first source.
     *
     * @param list<array{lead: int, moq: float}> $sources in the material's order
     * @return array{lead: int, moq: float}
     */
    public static function terms(array $sources): array
    {
        $named = array_values(array_filter($sources, static fn (array $one): bool => $one['lead'] > 0));
        usort($named, static fn (array $a, array $b): int => $a['lead'] <=> $b['lead']);

        return $named[0] ?? $sources[0] ?? ['lead' => 0, 'moq' => 0.0];
    }
}
