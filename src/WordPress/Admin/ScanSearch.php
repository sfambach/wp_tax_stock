<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

/**
 * The camera button for a search of the stock (Stefan 2026-12-18, list S5/S6): a scanned EAN, part, order or tracking number
 * lands in the search as if typed. The button is the modeller's ({@see \Taxmod\WordPress\Draw\ScanButton}); with an older modeller
 * that has none, the search stays as it was.
 */
final class ScanSearch
{
    /** @return array{scan?: string} the named argument for {@see \Taxmod\WordPress\Admin\ListPage::searchBox()} */
    public static function args(): array
    {
        return class_exists(\Taxmod\WordPress\Draw\ScanButton::class) ? ['scan' => 'text'] : [];
    }
}
