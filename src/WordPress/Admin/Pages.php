<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

/**
 * The address (`page=`) of every page of the stock interface, in one small class: the menu, the navigation and the module
 * list name all pages on every admin request, and naming them through the page classes compiled those whole classes —
 * about 400 KB — for every admin page view (D-1187).
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/gestaltung-und-architektur.md
 */
final class Pages
{
    public const COCKPIT  = 'taxmod-lager-cockpit';
    public const PURCHASE = 'taxmod-stock-einkauf';
    public const INBOUND  = 'taxmod-logistik';
    public const STOCK    = 'taxmod-stock';
    public const CONTACTS = 'taxmod-lager-kontakte';
    public const CHOICES  = 'taxmod-lager-auswahllisten';
    /** D-1771: Logistik › Einstellungen › Einheiten. */
    public const UNITS    = 'taxmod-lager-einheiten';
    public const SETTINGS = 'taxmod-lager-einstellungen';
    /** D-1541: Einstellungen › Testregeln. */
    public const TEST_RULES = 'taxmod-lager-testregeln';
    /** D-1558: the one rules page, the modeller's building block — the old test rules address leads there. */
    public const RULES = \Taxmod\WordPress\Admin\RulesPage::SLUG;
    /** D-1555: Einstellungen › Feldkatalog, the modeller's branch «Data Types» shown, no copy. */
    public const FIELD_CATALOGUE = 'taxmod-lager-feldkatalog';
    /** D-1574: Stammdaten › Materialgruppen, the modeller's node page scoped to a material branch. */
    public const MATERIAL_GROUPS = 'taxmod-lager-materialgruppen';
    /** D-1666 (Design-Crawl 09.12.): Stammdaten › Gesamtbaum, every data branch in the big tree, records on their Datensatz page. */
    public const WHOLE_TREE = 'taxmod-lager-gesamtbaum';
    /** D-1666: any record the eye opens that no page here keeps, read-only, no menu entry. */
    public const RECORD = 'taxmod-lager-datensatz';
    public const MODULE   = 'taxmod-lager-modul';
}
