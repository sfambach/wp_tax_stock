<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\SettingsScreen;

/**
 * D-1741, Stefan 09.12.2026: «Sollen die API-Zugangsdaten (z. B. eBay) aus der Modeller-Konfiguration nach Logistik › Einstellungen
 * umziehen? → ja». Every module tab of the modeller's Configuration (eBay, DHL, JLCPCB, Mail, Lager …) stands under
 * Logistik › Einstellungen › Module, one item each, on the module page of this frame (D-1085).
 *
 * ```mermaid
 * flowchart LR
 *   T["SettingsScreen::movableTabs()"] --> P["taxmod_logistics_pages: einstellungen-<slug>"]
 *   P --> N["Einstellungen › Module › <title>"]
 *   U["taxmod_config_tab_url"] -->|ModulePage::url| N
 *   N --> R["SettingsScreen::moduleTab(<slug>) — the modeller draws, posts and saves"]
 * ```
 *
 * Only the address moves: the form, its save and every option stay the module's own, under their names. Without a modeller that
 * knows {@see SettingsScreen::moduleTab()} nothing is answered and the tabs stay on Configuration; leaving the answer out is the
 * way back.
 */
final class ModuleSettings
{
    /** The module page slug of a tab: `einstellungen-<tab>`. */
    private const PREFIX = 'einstellungen-';

    /** @var array<string, array{title: string, version: string, process?: string}>|null */
    private static ?array $tabs = null;

    public static function boot(): void
    {
        if (! method_exists(SettingsScreen::class, 'moduleTab') || ! method_exists(SettingsScreen::class, 'movableTabs')) {
            return;
        }

        add_filter(SettingsScreen::TAB_URL_FILTER, self::url(...), 10, 2);
        add_filter(ModulePage::FILTER, self::pages(...));
    }

    /** taxmod_config_tab_url: the module page of a tab the modeller may give away. */
    public static function url(mixed $url, mixed $tab = ''): string
    {
        $tab = sanitize_key((string) $tab);

        return $tab !== '' && isset(self::tabs()[$tab]) ? ModulePage::url(self::PREFIX . $tab) : (is_string($url) ? $url : '');
    }

    /**
     * taxmod_logistics_pages: one page per tab under Einstellungen › Module, in the order the modules registered.
     *
     * @return list<array<string, mixed>>
     */
    public static function pages(mixed $pages): array
    {
        $pages = is_array($pages) ? $pages : [];

        foreach (self::tabs() as $slug => $tab) {
            // Stefan 28.12.2026: a tab that sets a process stands under Einstellungen › Prozesse, the technical ones under Module.
            $process = (string) ($tab['process'] ?? '');
            $group   = $process === '' ? __('Modules', 'taxmod-stock') : ProcessSettings::group();
            $pages[] = [
                'slug'       => self::PREFIX . $slug,
                'label'      => $tab['title'],
                'area'       => 'settings',
                'path'       => $process === '' ? [$group] : [],
                'process'    => $process,
                'capability' => \Taxmod\WordPress\Rights::CONFIGURE,
                // D-1665 settings page; D-968: the module's own version stands in the head, so the tab leaves out its own version line
                // (e2e 12.12.: shown twice). The head names the path «Module › DHL», as the navigation does: «Versand» alone was also
                // the title of the shipping page. The 💾 stands in the modeller's form (D-1308).
                'render'     => static fn (): string => \Taxmod\WordPress\Admin\Screen::settings($group . ' › ' . $tab['title'], '', '', SettingsScreen::moduleTab($slug, false), $tab['version'] !== '' ? $tab['version'] : (string) TAXMOD_STOCK_VERSION, $tab['title']),
            ];
        }

        return $pages;
    }

    /**
     * The tabs; asked once per request after the menu is built (the menu and every link ask), before that each time.
     *
     * @return array<string, array{title: string, version: string}>
     */
    private static function tabs(): array
    {
        // Prüftor 09.12.: kept only once the menu is built — a module asking while plugins load would freeze a list
        // that later modules' tabs are missing from.
        if (self::$tabs !== null) {
            return self::$tabs;
        }

        $tabs = SettingsScreen::movableTabs();

        if (did_action('admin_menu') > 0) {
            self::$tabs = $tabs;
        }

        return $tabs;
    }
}
