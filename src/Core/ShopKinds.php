<?php

declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stefan 01.01.2027 («Bei Platinen … würde ich eher die Platinenhersteller erwarten»): a demand of bare boards is asked at the
 * board makers, a demand of parts at the standard shops; a board maker is never searched for a part, a shop never for a board.
 */
final class ShopKinds
{
    /**
     * @param list<int>          $things   the materials of the demand
     * @param array<int, true>   $boards   the bare board materials
     * @param list<int>          $standard the standard shops
     * @param list<int>          $makers   the board makers
     * @return list<int>
     */
    public static function shopsFor(array $things, array $boards, array $standard, array $makers): array
    {
        $things = array_values(array_filter($things, static fn (int $thing): bool => $thing > 0));
        $board  = array_filter($things, static fn (int $thing): bool => isset($boards[$thing])) !== [];
        $part   = $things === [] || array_filter($things, static fn (int $thing): bool => ! isset($boards[$thing])) !== [];

        if ($board && $makers === []) {
            return $standard;
        }

        return array_values(array_unique([...($part ? $standard : []), ...($board ? $makers : [])]));
    }

    /**
     * Whether `$firm` is searched for a position of `$thing`: a board only at a board maker, a part not at a firm that is only
     * a board maker.
     *
     * @param array<int, true> $boards
     * @param list<int>        $standard
     * @param list<int>        $makers
     */
    public static function asks(int $firm, int $thing, array $boards, array $standard, array $makers): bool
    {
        $maker = in_array($firm, $makers, true);

        return isset($boards[$thing]) ? $maker : (! $maker || in_array($firm, $standard, true));
    }

    /**
     * The firms named like a known board maker, in the register's order.
     *
     * @param array<int, string> $firms firm → name
     * @param list<string>       $names lower case
     * @return list<int>
     */
    public static function boardMakersByName(array $firms, array $names): array
    {
        $out = [];

        foreach ($firms as $firm => $name) {
            $name = mb_strtolower(trim((string) $name));

            foreach ($names as $known) {
                if ($name === $known || str_starts_with($name, $known . ' ') || str_starts_with($name, $known . '.')) {
                    $out[] = (int) $firm;
                    break;
                }
            }
        }

        return $out;
    }
}
