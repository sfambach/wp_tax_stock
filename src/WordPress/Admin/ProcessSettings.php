<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\SettingsScreen;
use Taxmod\WordPress\Draw\SelectMarkup;

/**
 * Logistik › Einstellungen › Prozesse — Stefan 28.12.2026: «ein Menü mit Prozesse und darunter … zu jedem Prozess eine
 * Einstellungsseite … die ganzen Prozesseinstellungen landen dann dort» (card «Ja, 6 Seiten»).
 *
 * ```mermaid
 * flowchart LR
 *   T["taxmod_config_tabs: tab with `process`"] --> M["ModuleSettings: page einstellungen-<slug>, process"]
 *   S["taxmod_logistics_pages: page with `process` (Versand)"] --> N
 *   M --> N["LogisticsShell: Einstellungen › Prozesse, in ORDER"]
 *   L["taxmod_config_tab_lines"] -->|start page, manufacturing goods-in place| T
 * ```
 *
 * A module names its process on its tab (or its own settings page); the stock hangs it under «Prozesse». The stock's own
 * processes — purchasing, goods in, put-away — are tabs of the same kind. Every option keeps its name, every address stays.
 * Each process page also holds the start page of its menu area: where a click on the area lands (Stefan 28.12.: «Wenn ich auf
 * Fertigung klicke, dann möchte ich in der Bereitstellung landen … Kann man das einstellbar machen»).
 */
final class ProcessSettings
{
    /** The processes in the order of the logistics menu. */
    public const ORDER = ['purchasing', 'inbound', 'storage', 'production', 'sales', 'shipping'];

    /** The menu area whose start page a process page sets. */
    private const AREA_OF = ['purchasing' => 'purchasing', 'inbound' => 'inbound', 'storage' => 'stock', 'production' => 'production', 'sales' => 'outbound'];

    /** area key → item key chosen as the area's start page. */
    public const HOME_OPTION = 'taxmod_stock_area_home';

    public static function boot(): void
    {
        // D-1422: the gate is the modeller's version; before it the stock keeps its settings on Grundeinstellungen.
        if (! self::active()) {
            return;
        }

        add_filter(SettingsScreen::TABS_FILTER, self::tabs(...));
        add_filter(SettingsScreen::TAB_LINES_FILTER, self::lines(...), 10, 2);
    }

    public static function group(): string
    {
        return __('Processes', 'taxmod-stock');
    }

    /** Whether the stock's process tabs are there (otherwise the sections stay on Grundeinstellungen). */
    public static function active(): bool
    {
        return class_exists(\Taxmod\WordPress\Plugin::class) && version_compare(\Taxmod\WordPress\Plugin::VERSION, \TaxmodStock\WordPress\Plugin::PROCESS_MODELLER, '>=');
    }

    /**
     * taxmod_config_tabs: the stock's three processes.
     *
     * @param array<string, array<string, mixed>> $tabs
     * @return array<string, array<string, mixed>>
     */
    public static function tabs(mixed $tabs): array
    {
        $tabs    = is_array($tabs) ? $tabs : [];
        $page    = new SettingsPage();
        $save    = static function (array $post) use ($page): bool {
            $page->save($post);

            return true;
        };
        $version = defined('TAXMOD_STOCK_VERSION') ? (string) TAXMOD_STOCK_VERSION : '';

        return $tabs + [
            'purchasing' => ['title' => __('Purchasing', 'taxmod-stock'), 'process' => 'purchasing', 'render' => $page->purchaseSection(...), 'save' => $save, 'version' => $version],
            'inbound'    => ['title' => __('Goods in', 'taxmod-stock'), 'process' => 'inbound', 'render' => $page->inboundSection(...), 'save' => $save, 'version' => $version],
            'storage'    => ['title' => __('Warehouse', 'taxmod-stock'), 'process' => 'storage', 'render' => $page->placesSection(...), 'save' => $save, 'version' => $version],
        ];
    }

    /**
     * taxmod_config_tab_lines: the start page on every process page that has an area; the manufacturing goods-in place on Fertigung.
     *
     * @return list<array<string, mixed>>
     */
    public static function lines(mixed $lines, mixed $tab = ''): array
    {
        $lines   = is_array($lines) ? $lines : [];
        $process = (string) (SettingsScreen::moduleTabs()[sanitize_key((string) $tab)]['process'] ?? '');

        if ($process === 'production') {
            $lines[] = SettingsPage::productionInboundLine();
        }

        $area = self::AREA_OF[$process] ?? '';
        // Thread «Menü Einkauf und Wareneingang neu ordnen» (28.12.): Wareneingang may become part of the area «purchasing»; an area
        // that is not in the menu gets no line here — its start page then stands once, on the page of the area that holds it.
        $line = $area === '' ? null : self::homeLine($area);

        return $line === null ? $lines : [...$lines, $line];
    }

    /**
     * The items of a process page under «Prozesse», in {@see ORDER}, each with the group as its path.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public static function items(array $items): array
    {
        $rank  = array_flip(self::ORDER);
        $items = array_values(array_filter($items, static fn (array $item): bool => ($item['process'] ?? '') !== ''));
        usort($items, static fn (array $a, array $b): int => ($rank[$a['process']] ?? 99) <=> ($rank[$b['process']] ?? 99));

        return array_map(static fn (array $item): array => ['path' => [self::group()]] + $item, $items);
    }

    /**
     * The item an area's head opens: the chosen start page while it is still in the area and the person may open it
     * (the items are already those they may see), otherwise null — the area keeps its default.
     *
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>|null
     */
    public static function home(string $area, array $items): ?array
    {
        $chosen = (string) (self::chosen()[$area] ?? '');

        foreach ($chosen === '' ? [] : $items as $item) {
            if (($item['key'] ?? '') === $chosen && empty($item['hidden'])) {
                return $item;
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private static function chosen(): array
    {
        $stored = get_option(self::HOME_OPTION, []);

        return is_array($stored) ? array_filter(array_map('strval', $stored), static fn (string $key): bool => $key !== '') : [];
    }

    /** @return array<string, mixed>|null null when the menu has no such area */
    private static function homeLine(string $area): ?array
    {
        $choices = [];
        $default = '';
        $found   = false;

        foreach (LogisticsShell::navigation()->areas() as $each) {
            if ($each['key'] !== $area) {
                continue;
            }

            $found = true;

            foreach ($each['items'] as $item) {
                if (! empty($item['hidden'])) {
                    continue;
                }

                $choices[(string) $item['key']] = implode(' › ', [...((array) ($item['path'] ?? [])), (string) $item['label']]);
                $default = $default === '' && ! empty($item['opens_area']) ? $choices[(string) $item['key']] : $default;
            }
        }

        if (! $found) {
            return null;
        }

        $name = 'taxmod_stock_area_home';
        $id   = 'taxmod-stock-area-home-' . $area;

        return [
            'label'   => __('Start page', 'taxmod-stock'),
            'for'     => $id,
            'control' => SelectMarkup::of($name, ['' => $default === '' ? __('Default (overview)', 'taxmod-stock') : sprintf(/* translators: %s: page */ __('Default (%s)', 'taxmod-stock'), $default)] + $choices,
                (string) (self::chosen()[$area] ?? ''), false, '', ['id' => $id]),
            'hint'    => __('Where a click on this area of the menu lands. If the page is gone or someone may not open it, the default applies.', 'taxmod-stock'),
            'save'    => static function (array $post) use ($area, $choices, $name): void {
                if (! array_key_exists($name, $post)) {
                    return;
                }

                $key    = sanitize_key((string) $post[$name]);
                $stored = self::chosen();

                if ($key === '' || ! isset($choices[$key])) {
                    unset($stored[$area]);
                } else {
                    $stored[$area] = $key;
                }

                update_option(self::HOME_OPTION, $stored, false);
            },
        ];
    }
}
