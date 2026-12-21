<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Front;

use Taxmod\WordPress\Admin\TaxmodUser;
use Taxmod\WordPress\Rights;
use TaxmodStock\Core\HostAddress;

/**
 * fambach.net/log opens the logistics, and a menu link there is shown only to a person who is logged in and holds the right
 * to see the logistics (Stefan 21.12.2026). Without login /log asks for it; logged in without the right it is not found, so
 * the address gives nothing away. The person lands on the start page of its role (D-1585 step 2) — chosen in wp-admin on
 * admin_init, because the taxmod pages a person may open are known only after admin_menu (FullScreen::capture), never on the
 * front end (Earth-e2e 21.12.: chosen in template_redirect it fell back to the profile).
 *
 * ```mermaid
 * flowchart LR
 *   L["/log"] --> A{"logged in?"}
 *   A -- no --> W["login, then back to /log"]
 *   A -- yes --> R{"taxmod_view?"}
 *   R -- no --> N["404"]
 *   R -- yes --> S["start page of the role"]
 * ```
 */
final class LogisticsAddress
{
    private const VAR   = 'taxmod_log';
    private const BUILT = 'taxmod_stock_log_rewrite';

    public static function boot(): void
    {
        add_action('init', [self::class, 'register']);
        add_action('wp_loaded', [self::class, 'flushOnce']);
        add_filter('query_vars', static fn (array $vars): array => [...$vars, self::VAR]);
        add_action('template_redirect', [self::class, 'route'], 1);
        add_action('admin_init', [self::class, 'onward']);
        add_filter('wp_nav_menu_objects', [self::class, 'menuItems']);
        add_filter('render_block_core/navigation-link', [self::class, 'navigationLink'], 10, 2);
        add_filter('render_block_core/navigation-submenu', [self::class, 'navigationLink'], 10, 2);
    }

    public static function register(): void
    {
        add_rewrite_rule('^' . HostAddress::PATH . '/?$', 'index.php?' . self::VAR . '=1', 'top');
    }

    /**
     * The rules are written once per release, never on every request — on wp_loaded, after every plugin has added its rules on
     * init, so a flush here drops none of theirs.
     */
    public static function flushOnce(): void
    {
        if (get_option(self::BUILT) !== TAXMOD_STOCK_VERSION) {
            flush_rewrite_rules(false);
            update_option(self::BUILT, TAXMOD_STOCK_VERSION, true);
        }
    }

    public static function route(): void
    {
        if ((string) get_query_var(self::VAR) !== '1') {
            return;
        }

        nocache_headers();

        if (! is_user_logged_in()) {
            auth_redirect();
            exit;
        }

        if (! self::mayOpen()) {
            global $wp_query;
            $wp_query->set_404();
            status_header(404);

            return;
        }

        wp_safe_redirect(self::dashboard());
        exit;
    }

    /** The wp-admin address /log hands on to, where {@see self::onward()} knows the start page. */
    public static function dashboard(): string
    {
        return add_query_arg(self::VAR, '1', admin_url('index.php'));
    }

    /** admin_init, after admin_menu: from the dashboard /log handed on to, on to the start page of the role. */
    public static function onward(): void
    {
        global $pagenow;

        if ($pagenow !== 'index.php' || wp_doing_ajax() || (string) wp_unslash($_GET[self::VAR] ?? '') !== '1' || ! self::mayOpen()) {
            return;
        }

        wp_safe_redirect(TaxmodUser::start());
        exit;
    }

    /**
     * wp_nav_menu_objects: the links to /log leave the menu of whoever may not open the logistics, with the items beneath them.
     *
     * @param array<int, object> $items
     * @return array<int, object>
     */
    public static function menuItems(array $items): array
    {
        if (self::mayOpen()) {
            return $items;
        }

        $gone = [];

        foreach ($items as $item) {
            $parent = (int) ($item->menu_item_parent ?? 0);

            if (HostAddress::isLogistics((string) ($item->url ?? ''), home_url('/')) || isset($gone[$parent])) {
                $gone[(int) ($item->ID ?? 0)] = true;
            }
        }

        return array_values(array_filter($items, static fn (object $item): bool => ! isset($gone[(int) ($item->ID ?? 0)])));
    }

    /**
     * The same for a navigation link or submenu block of a block theme; a submenu that is the link goes with its items.
     *
     * @param array<string, mixed> $block
     */
    public static function navigationLink(string $html, array $block): string
    {
        $url = (string) ($block['attrs']['url'] ?? '');

        return HostAddress::isLogistics($url, home_url('/')) && ! self::mayOpen() ? '' : $html;
    }

    private static function mayOpen(): bool
    {
        return is_user_logged_in() && current_user_can(Rights::VIEW);
    }
}
