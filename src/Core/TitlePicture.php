<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Which picture is a record's title picture (D-1205): the first of its ordered picture list; the old single field
 * «Titelbild» wins while it is still filled, so the switch works before and after the migration.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/umbau-bildliste.md
 */
final class TitlePicture
{
    private const SCHEME = 'media:';

    /** @param list<string> $pictures the values of «Bilder», in their stored order */
    public static function of(?string $titleField, array $pictures): int
    {
        return self::all($titleField, $pictures)[0] ?? 0;
    }

    /**
     * Every picture of a record, the title picture first, each once — what a head shows side by side (his word 2026-12-12:
     * «da könnte man ja noch mehr Bilder hinpacken»).
     *
     * @param list<string> $pictures the values of «Bilder», in their stored order
     * @return list<int> attachment ids
     */
    public static function all(?string $titleField, array $pictures): array
    {
        $out = [];

        foreach ([(string) $titleField, ...$pictures] as $value) {
            $id = str_starts_with($value, self::SCHEME) ? (int) substr($value, strlen(self::SCHEME)) : 0;

            if ($id > 0 && ! in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return $out;
    }
}
