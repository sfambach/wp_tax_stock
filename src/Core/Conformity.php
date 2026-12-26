<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Plan 2.0 N7 (Idealbild «Partner und Dokumente»): a material's conformity documents — CE, RoHS, FCC with document, version and
 * date — picked from its sources («Quellen») by their category. Which constant is which kind comes from the structure's values
 * (`document_ce`, `document_rohs`, `document_fcc`), never from a constant's name.
 *
 * ```mermaid
 * flowchart LR
 *   M["Material › Quellen"] --> Q["Quelle: Kategorie, Webseite/Datei, Version, Ausgabedatum"]
 *   Q -->|"Kategorie = document_ce/rohs/fcc"| K["Abschnitt «Konformität»"]
 * ```
 */
final class Conformity
{
    /** The structure value of each kind, in the order the section lists them, with the word shown for it. */
    public const KINDS = ['document_ce' => 'CE', 'document_rohs' => 'RoHS', 'document_fcc' => 'FCC'];

    /**
     * The rows of the section: only the sources whose category is a conformity kind, CE before RoHS before FCC, then by name.
     *
     * @param list<array{id: int, category: int, label: string, url: string, version: string, issued: string}> $sources
     * @param array<int, string> $kindOf category constant id → its structure value key (a key of {@see self::KINDS})
     * @return list<array{id: int, kind: string, label: string, url: string, version: string, issued: string}>
     */
    public static function rows(array $sources, array $kindOf): array
    {
        $rank = array_flip(array_keys(self::KINDS));
        $rows = [];

        foreach ($sources as $source) {
            $key = $kindOf[$source['category']] ?? null;

            if ($key === null || ! isset(self::KINDS[$key])) {
                continue;
            }

            $rows[] = [
                'id'      => $source['id'],
                'kind'    => self::KINDS[$key],
                'label'   => trim($source['label']),
                'url'     => trim($source['url']),
                'version' => trim($source['version']),
                'issued'  => substr(trim($source['issued']), 0, 10),
                'rank'    => $rank[$key],
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank'] ?: strnatcasecmp($a['label'], $b['label']) ?: $a['id'] <=> $b['id']);

        return array_map(static function (array $row): array {
            unset($row['rank']);

            return $row;
        }, $rows);
    }
}
