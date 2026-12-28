<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\Screen;
use TaxmodStock\WordPress\Plugin;

/**
 * The pages of the connection modules (eBay, DHL, JLCPCB …) inside the stock interface (D-1085): «Nichts unter Logistik
 * springt mehr aus der Lager-Navigation heraus». A module page opens at `admin.php?page=taxmod-lager-modul&module=<slug>`,
 * framed by the logistics navigation.
 *
 * ```mermaid
 * flowchart LR
 *   M["submenu of the Taxmod menu"] -->|admin_menu, last| L["list of module pages"]
 *   F["filter taxmod_logistics_pages"] --> L
 *   L --> N["logistics navigation"]
 *   L -->|admin_head| H["entries leave the WP menu"]
 *   R["request page=taxmod-lager-modul&module=slug"] --> C{"render callback handed over?"}
 *   C -->|yes| S["its string"]
 *   C -->|no| O["the module's own page callback, captured"]
 * ```
 *
 * ⚠️ *INFERRED (kept from D-1059): a module is whatever hangs under the modeller's menu and is neither the modeller's own page
 * nor ours. A module may announce itself instead through the filter {@see FILTER} and hand over a render callback that
 * returns a string; until it does, its own page callback runs and its output is captured — the one place this plugin buffers
 * output (CD-8 exception: a third-party API that echoes).*
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1085
 */
final class ModulePage
{
    public const PAGE = Pages::MODULE;

    /**
     * Filter: `list<array{slug: string, label: string, area?: 'settings'|'purchasing'|'outbound'|'print'|'production'|'masterdata', path?: list<string>, capability?: string, render?: callable(): string}>`.
     * `path` puts the page under groups in the navigation, any depth (D-1121); area «print» stands under Einstellungen › Druck,
     * «masterdata» under Stammdaten after the stock structure (D-1502 Stufe 3: «ein Arbeitsplatz ist ein Stammdatum»).
     * `position` (optional, smaller first, default 100) orders the pages of area «print» (Stefan 2026-11-18, «Sortierungswunsch des Menüs»).
     * `process` (optional, area «settings»): the process the page sets — it then stands under Einstellungen › Prozesse (Stefan 28.12.2026).
     * An entry with the slug of a menu entry replaces what was read from the menu.
     */
    public const FILTER = 'taxmod_logistics_pages';

    /** The navigation areas a module page may stand in; «purchasing» since D-1825 (the purchasing mailbox of the mail module). */
    private const AREAS = ['settings', 'purchasing', 'outbound', 'print', 'production', 'masterdata'];

    /** Pages of the Taxmod menu that are not modules: the modeller's (D-1085 level 1) and ours. */
    private const NOT_MODULES = [Plugin::PARENT, 'taxmod-inbox', 'taxmod-cleanup', 'taxmod-backup', 'taxmod-settings', Pages::COCKPIT, Pages::INBOUND, Pages::STOCK, Pages::PURCHASE, Pages::SETTINGS, Pages::CONTACTS, Pages::CHOICES, Pages::UNITS, Pages::MATERIAL_GROUPS, Pages::TEST_RULES, Pages::RULES, Pages::FIELD_CATALOGUE, Pages::RECORD, Pages::MODULE, Pages::WHOLE_TREE];

    /** Kept from the D-1053 navigation: the eBay shipping page stands under «Warenausgang», the other modules under «Einstellungen». */
    private const OUTBOUND = ['taxebay-shipping'];

    /** @var array<string, array{slug: string, label: string, area: string, capability: string, render: ?callable, menu: bool, path: list<string>, opens_area: bool, position: int, hidden: bool, head: bool, process: string}>|null */
    private static ?array $captured = null;

    /** admin_menu, after every module has hung its page under the Taxmod menu: the list is kept before admin_head empties the menu. */
    public static function capture(): void
    {
        self::$captured = self::read();
    }

    /** @return array<string, array{slug: string, label: string, area: string, capability: string, render: ?callable, menu: bool, path: list<string>, opens_area: bool, position: int, hidden: bool, head: bool, process: string}> */
    public static function all(): array
    {
        return self::$captured ?? self::read();
    }

    /** @return list<string> the module entries of the Taxmod menu, which leave the WP menu (D-1085: Modeller, Logistik, Wartung, Configuration stay) */
    public static function menuEntries(): array
    {
        return array_values(array_map(static fn (array $module): string => $module['slug'], array_filter(self::all(), static fn (array $module): bool => $module['menu'])));
    }

    public static function url(string $slug): string
    {
        return add_query_arg(['page' => self::PAGE, 'module' => $slug], admin_url('admin.php'));
    }

    /** The module the request asks for; '' when none. */
    public static function requested(): string
    {
        return sanitize_text_field(wp_unslash((string) ($_GET['module'] ?? '')));
    }

    /** load-<our page>: a module that works on its own load hook (saving, redirecting) still gets it. */
    public static function load(): void
    {
        $module = self::all()[self::requested()] ?? null;

        if ($module === null || $module['render'] !== null || ! current_user_can($module['capability'])) {
            return;
        }

        do_action('load-' . self::hook($module['slug']));
    }

    public function render(string $slug): string
    {
        $module = self::all()[$slug] ?? null;

        if ($module === null) {
            return Screen::settings(__('Logistics', 'taxmod-stock'), '', '', '<div class="notice notice-error"><p>' . esc_html__('This page does not exist.', 'taxmod-stock') . '</p></div>', (string) TAXMOD_STOCK_VERSION);
        }

        if (! current_user_can($module['capability'])) {
            return Screen::settings(__('Logistics', 'taxmod-stock'), '', '', '<div class="notice notice-error"><p>' . esc_html__('No permission.', 'taxmod-stock') . '</p></div>', (string) TAXMOD_STOCK_VERSION);
        }

        if ($module['render'] !== null) {
            return (string) ($module['render'])();
        }

        $hook = self::hook($slug);

        if (! has_action($hook)) {
            return Screen::settings(__('Logistics', 'taxmod-stock'), '', '', '<div class="notice notice-error"><p>' . esc_html__('The module does not draw this page.', 'taxmod-stock') . '</p></div>', (string) TAXMOD_STOCK_VERSION);
        }

        // CD-8 exception: the module's page callback echoes; its output is taken as it is, the module escapes its own.
        ob_start();
        do_action($hook);

        return (string) ob_get_clean();
    }

    /** The action WordPress hung the module's page callback on. */
    private static function hook(string $slug): string
    {
        return (string) get_plugin_page_hookname($slug, Plugin::PARENT);
    }

    /** @return array<string, array{slug: string, label: string, area: string, capability: string, render: ?callable, menu: bool, path: list<string>, opens_area: bool, position: int, hidden: bool, head: bool, process: string}> */
    private static function read(): array
    {
        global $submenu;

        $modules = [];

        foreach ((array) ($submenu[Plugin::PARENT] ?? []) as $entry) {
            $slug = (string) ($entry[2] ?? '');

            // Stefan 22.11.: a page with an empty menu title is reached from a button only (Platinenmaterial, JLCPCB-Nachbestellung);
            // it is no module and gets no empty line under Einstellungen.
            if ($slug === '' || trim(wp_strip_all_tags((string) ($entry[0] ?? ''))) === '' || in_array($slug, self::NOT_MODULES, true) || str_contains($slug, 'cleanup') || str_contains($slug, 'backup') || str_contains($slug, 'inbox') || str_contains($slug, '.php')) {
                continue;
            }

            $modules[$slug] = [
                'slug'       => $slug,
                'label'      => wp_strip_all_tags((string) ($entry[0] ?? $slug)),
                'area'       => in_array($slug, self::OUTBOUND, true) ? 'outbound' : 'settings',
                'capability' => (string) ($entry[1] ?? \Taxmod\WordPress\Rights::MODEL),
                'render'     => null,
                'menu'       => true,
                'path'       => [],
                'opens_area' => false,
                'position'   => 100,
                'hidden'     => false,
                'process'    => '',
                'head'       => false,
            ];
        }

        foreach ((array) apply_filters(self::FILTER, []) as $page) {
            $slug = is_array($page) ? sanitize_text_field((string) ($page['slug'] ?? '')) : '';

            if ($slug === '' || in_array($slug, self::NOT_MODULES, true)) {
                continue;
            }

            $known          = $modules[$slug] ?? null;
            $modules[$slug] = [
                'slug'       => $slug,
                'label'      => wp_strip_all_tags((string) ($page['label'] ?? $known['label'] ?? $slug)),
                'area'       => in_array($page['area'] ?? null, self::AREAS, true) ? (string) $page['area'] : ($known['area'] ?? 'settings'),
                'capability' => is_string($page['capability'] ?? null) && $page['capability'] !== '' ? $page['capability'] : ($known['capability'] ?? \Taxmod\WordPress\Rights::MODEL),
                'render'     => is_callable($page['render'] ?? null) ? $page['render'] : null,
                'menu'       => $known !== null,
                // The groups above the page in the navigation, any depth (D-1121).
                'path'       => array_values(array_filter(array_map(static fn ($p): string => sanitize_text_field((string) $p), array_filter((array) ($page['path'] ?? []), 'is_scalar')), static fn (string $p): bool => $p !== '')),
                // His report 2026-11-14 «warum so und nicht so»: the page its area's head opens instead of the tile overview.
                'opens_area' => ($page['opens_area'] ?? false) === true,
                'position'   => is_int($page['position'] ?? null) ? $page['position'] : 100,
                // Design-Crawl 09.12.: a page reached from a button only (Platinenmaterial erzeugen) stays in its area without a menu line.
                'hidden'     => ($page['hidden'] ?? false) === true,
                // Stefan 28.12.2026: a settings page of a process stands under Einstellungen › Prozesse ({@see ProcessSettings::ORDER}).
                'process'    => sanitize_key((string) ($page['process'] ?? '')),
                // Stefan 28.12.2026: the page a group of its `path` opens (Fertigung › Endkontrolle shows test and rework together).
                'head'       => ($page['head'] ?? false) === true && ! empty($page['path']),
            ];
        }

        return $modules;
    }
}
