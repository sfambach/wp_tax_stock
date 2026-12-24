<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Rights;

/**
 * Which right each part of the stock asks for (D-1585 step 3, D-1586): the stock's pages, its tabs and the kinds of its
 * one booking form. The menu entry, the navigation item and the handler read the same right from here. The stock owns its
 * process rights «Lager buchen» and «Einkauf» and the roles Lager and Einkauf; the modeller holds only the data rights (D-1632).
 *
 * ```mermaid
 * flowchart LR
 *   K["booking kind / tab / page"] --> R["StockRights::of…()"]
 *   R --> N["navigation item shown?"]
 *   R --> H["handler allows?"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/rechte/stufe-3.md
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/rechte/storno-massen.md
 */
final class StockRights
{
    /** Book stock: take out, move, count — the stock's own right (D-1632, before in the modeller's table). */
    public const BOOK = 'taxmod_stock_book';

    /** Cancel a booking of the stock by its Gegenbuchung — Umbuchung, Verbrauch, Inventur, Reservierung (D-1693 (1)). */
    public const CANCEL = 'taxmod_stock_cancel';

    /**
     * The modeller's right to change many records at once (D-1693 (2)); named as a string and offered through the filter too,
     * so the stock — played in before the modeller — runs and its administrator holds it on a modeller that has it not yet.
     */
    public const BULK = 'taxmod_bulk';

    /** Purchasing and goods arrival; the modeller's inbox asks it too, until the goods arrival moves (D-952). */
    public const PURCHASE = 'taxmod_purchase';

    /** Rights of other modules the stock lets in where they take or give material; named as the filter names are. */
    public const MANUFACTURE = 'taxmod_manufacture';
    public const SELL        = 'taxmod_sell';
    public const SHIP        = 'taxmod_ship';

    /** Goods arrival belongs to purchasing and to the stock: whoever holds either may open «Wareneingang» (assumption C1). */
    public const INBOUND = 'taxmod_stock_inbound';

    /** The tabs of «Lager» that shape the store itself, not its stock (assumption C2). */
    private const STRUCTURE_TABS = ['lagerstruktur', 'platzarten'];

    /** D-1650, his word 2026-12-02 «die massen buchen den admin überlassen»: the mass forms under «Massenbuchungen». */
    private const MASS_TABS = ['inventur'];

    /** Kinds of the booking form by right; every kind not named books stock (assumption C3). */
    private const KINDS = [
        self::CANCEL => ['storno', 'verbrauchstorno', 'inventurstorno', 'reservierungstorno', 'reservierungensammelstorno'],
        Rights::CONFIGURE => ['inventur', 'platzinventur', 'ort', 'platzart', 'ortloeschen', 'unterplaetze', 'kurzzeichen', 'reihenfolge', 'artwechsel', 'artkopieren', 'artloeschen', 'ortkopieren', 'orteverschieben', 'gruppeanlegen', 'ortarchivieren', 'ortaktivieren', 'artarchivieren', 'artaktivieren'],
        Rights::WRITE_DATA => ['lager', 'extras', 'verschieben', 'sammelverschieben', 'sammelvarianten', 'neuevariante', 'variantegruppe', 'varianteloesen', 'sammelvariantenloesen', 'sammelgruppe', 'sammelgruppeaufloesen', 'gruppeaufloesen', 'uebernehmen', 'kopieren', 'materialloeschen', 'materialstilllegen', 'materialaktivieren', 'sammelstilllegen', 'sammelaktivieren', 'sammelfeld', 'sammelfeldsetzen', 'materialanlegen', 'bilduebernehmen', 'quellen', 'kopiezuweisen'],
        self::INBOUND => ['positioneinlagern', 'wareneingang', 'aufteilen', 'seteinlagern', 'setaendern', 'bestellungprivat', 'nichteinlagern', 'einlagern', 'sammelnichteinlagern', 'wareneingangzurueck', 'angekommen', 'nichtangekommen', 'umhaengen', 'eingangetiketten'],
    ];

    /** The right of each page of the stock interface; its menu entry and its navigation item both read it from here. */
    private const PAGES = [
        Pages::COCKPIT         => Rights::VIEW,
        Pages::PURCHASE        => self::PURCHASE,
        Pages::INBOUND         => self::INBOUND,
        Pages::STOCK           => self::BOOK,
        Pages::CONTACTS        => Rights::WRITE_DATA,
        Pages::CHOICES         => Rights::CONFIGURE,
        Pages::UNITS           => Rights::CONFIGURE,
        Pages::MATERIAL_GROUPS => Rights::MODEL,
        Pages::WHOLE_TREE      => Rights::MODEL,
        Pages::RULES           => Rights::CONFIGURE,
        Pages::FIELD_CATALOGUE => Rights::MODEL,
        Pages::RECORD          => Rights::VIEW,
        Pages::SETTINGS        => Rights::VIEW,
        Pages::MODULE          => Rights::VIEW,
        Pages::TEST_RULES      => Rights::CONFIGURE,
    ];

    public static function boot(): void
    {
        add_filter(Rights::FILTER, static fn (array $rights): array => $rights + [
            self::BOOK     => __('Book stock', 'taxmod-stock'),
            self::PURCHASE => __('Purchasing and goods in', 'taxmod-stock'),
            self::INBOUND  => __('Goods in', 'taxmod-stock'),
            self::CANCEL   => __('Cancel stock bookings', 'taxmod-stock'),
            self::BULK     => __('Change several records at once', 'taxmod-stock'),
        ]);
        add_filter('taxmod_user_roles', [self::class, 'roles']);
        add_filter('user_has_cap', [self::class, 'derive']);
    }

    /**
     * `taxmod_user_roles`: the roles of the stock, as D-1585 shipped them in the modeller (D-1632); the modeller keeps them.
     *
     * @param array<string, array{name: string, rights: list<string>}> $roles
     * @return array<string, array{name: string, rights: list<string>}>
     */
    public static function roles(array $roles): array
    {
        return $roles + [
            // D-1693 (1): the base role keeps cancelling, so nothing changes for whoever holds it.
            'taxmod_stock'    => ['name' => __('Taxmod: Stock', 'taxmod-stock'), 'rights' => [Rights::VIEW, Rights::WRITE_DATA, self::BOOK, self::CANCEL]],
            'taxmod_purchase' => ['name' => __('Taxmod: Purchasing', 'taxmod-stock'), 'rights' => [Rights::VIEW, Rights::WRITE_DATA, self::PURCHASE]],
        ];
    }

    /**
     * `user_has_cap`: «Wareneingang» follows from purchasing or booking stock — no role needs it of its own.
     *
     * @param array<string, bool> $allcaps
     * @return array<string, bool>
     */
    public static function derive(array $allcaps): array
    {
        if (! empty($allcaps[self::PURCHASE]) || ! empty($allcaps[self::BOOK])) {
            $allcaps[self::INBOUND] = true;
        }

        return $allcaps;
    }

    public static function ofKind(string $kind): string
    {
        foreach (self::KINDS as $right => $kinds) {
            if (in_array($kind, $kinds, true)) {
                return $right;
            }
        }

        return self::BOOK;
    }

    /** D-1693 (2): a Storno of many at once needs both rights, cancelling and changing many records. */
    public static function mayCancelMany(): bool
    {
        return current_user_can(self::CANCEL) && current_user_can(self::BULK);
    }

    /** A page of another module hung into the navigation asks for what its menu entry asks; one nobody listed, for the model's right. */
    public static function ofPage(string $page): string
    {
        return self::PAGES[$page] ?? \Taxmod\WordPress\Admin\FullScreen::pages()[$page] ?? Rights::MODEL;
    }

    public static function ofTab(string $tab): string
    {
        return in_array($tab, [...self::STRUCTURE_TABS, ...self::MASS_TABS], true) ? Rights::CONFIGURE : self::BOOK;
    }

    /**
     * D-1650: the same count booked from one material's head asks what booking stock asks; the way in, not the booking, sets
     * the right (the mass form of the same booking is configuration, {@see ofKind()}).
     */
    public static function ofHeadCount(): string
    {
        return self::BOOK;
    }
}
