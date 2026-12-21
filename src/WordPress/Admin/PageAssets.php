<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

/**
 * A page's own script or style, handed to WordPress instead of written into the page as inline script or style tags (G3, D-1068;
 * Stefan 21.12. «gleiche Darstellung = gleicher Baustein»). The Lager's way since the split and set dialogs: a handle without a
 * file, the code added to it inline, each distinct piece printed once per page however often the part that needs it is drawn; parts drawn more than once with
 * their own ids (a field's own script) add their piece to the same handle. Returns '' so the
 * caller can keep it in the markup it concatenates.
 */
final class PageAssets
{
    /** @var array<string, true> handle + code hashes already added on this page */
    private static array $added = [];

    /** The script `$code` once per page under `$handle`, in the footer. */
    public static function script(string $handle, string $code): string
    {
        if (! wp_script_is($handle, 'registered')) {
            wp_register_script($handle, false, [], (string) TAXMOD_STOCK_VERSION, true);
        }
        wp_enqueue_script($handle);
        if (self::first('s' . $handle, $code)) {
            wp_add_inline_script($handle, $code);
        }

        return '';
    }

    /** The style `$css` once per page under `$handle`. */
    public static function style(string $handle, string $css): string
    {
        if (! wp_style_is($handle, 'registered')) {
            wp_register_style($handle, false, [], (string) TAXMOD_STOCK_VERSION);
        }
        wp_enqueue_style($handle);
        if (self::first('c' . $handle, $css)) {
            wp_add_inline_style($handle, $css);
        }

        return '';
    }

    private static function first(string $handle, string $code): bool
    {
        $key = $handle . ':' . md5($code);
        if (isset(self::$added[$key])) {
            return false;
        }
        self::$added[$key] = true;

        return true;
    }
}
