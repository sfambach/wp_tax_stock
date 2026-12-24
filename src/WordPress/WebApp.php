<?php declare(strict_types=1);

namespace TaxmodStock\WordPress;

/**
 * Abhakliste 79 (2.0, provisional): the logistics as a web app on the phone's home screen — a manifest named in the head of
 * every logistics page; opened from the home screen it starts at «Scan», full screen. The pages stay the admin pages: putting
 * away, counting and goods in run as they do in the browser, signed in as there.
 */
final class WebApp
{
    public const ACTION = 'taxmod_stock_manifest';

    public static function boot(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'serve']);
        add_action('admin_head', static function (): void {
            if (! str_starts_with(sanitize_key((string) ($_GET['page'] ?? '')), 'taxmod')) {
                return;
            }

            echo '<link rel="manifest" href="' . esc_url(add_query_arg(['action' => self::ACTION], admin_url('admin-post.php'))) . '">'
                . '<meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-capable" content="yes">'
                . '<meta name="apple-mobile-web-app-title" content="' . esc_attr__('Logistics', 'taxmod-stock') . '">';
        });
    }

    /** admin-post (GET, signed in): the manifest; reads only, so it asks no nonce — a manifest is fetched without one. */
    public static function serve(): void
    {
        if (! current_user_can(\TaxmodStock\WordPress\Admin\StockRights::BOOK)) {
            // D-1254: the browser fetches the manifest, nobody reads a page here — a JSON answer, not an error page.
            wp_send_json(['error' => __('No permission.', 'taxmod-stock')], 403);
        }

        nocache_headers();
        header('Content-Type: application/manifest+json; charset=utf-8');
        echo wp_json_encode(self::manifest(\TaxmodStock\WordPress\Admin\ScanPage::url(), get_site_icon_url(192), get_site_icon_url(512)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    /** @return array<string, mixed> */
    public static function manifest(string $start, string $icon192, string $icon512): array
    {
        $icons = array_values(array_filter([
            $icon192 === '' ? null : ['src' => $icon192, 'sizes' => '192x192', 'type' => 'image/png'],
            $icon512 === '' ? null : ['src' => $icon512, 'sizes' => '512x512', 'type' => 'image/png'],
        ]));

        return [
            'name'             => __('Logistics', 'taxmod-stock'),
            'short_name'       => __('Logistics', 'taxmod-stock'),
            'start_url'        => $start,
            'scope'            => admin_url(),
            'display'          => 'standalone',
            'background_color' => '#ffffff',
            'theme_color'      => '#2271b1',
            'icons'            => $icons,
        ];
    }
}
