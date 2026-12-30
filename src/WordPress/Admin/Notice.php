<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

/**
 * The one notice of the Lager's pages: an act remembers what it did for this user, the page it returns to shows it once.
 * Was five copies on the pages (code review 2026-11-16, plan-dubletten row 7).
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/gestaltung-und-architektur.md R3
 */
final class Notice
{
    private const TYPES = ['success', 'info', 'warning', 'error'];

    private const REPORT = 'report_';

    /**
     * @param int $undo Stefan 30.12.: the act the notice offers to take back («Rückgängig», the modeller's undo of «Änderungen»)
     */
    public static function remember(string $type, string $text, string $key = StockPage::NOTICE, int $undo = 0): void
    {
        set_transient($key . get_current_user_id(), ['type' => $type, 'text' => $text] + ($undo > 0 ? ['undo' => $undo] : []), 60);
    }

    /** F33: one more sentence to the notice already remembered (the booking's), the graver kind of the two winning. */
    public static function append(string $type, string $text, string $key = StockPage::NOTICE): void
    {
        $before = get_transient($key . get_current_user_id());

        if (! is_array($before) || ! isset($before['text'], $before['type'])) {
            self::remember($type, $text, $key);
            return;
        }

        $graver = array_search($type, self::TYPES, true) > array_search((string) $before['type'], self::TYPES, true) ? $type : (string) $before['type'];
        self::remember($graver, (string) $before['text'] . ' ' . $text, $key);
    }

    /**
     * Stefan 22.12.2026 «popup mit fehlerprotokoll bei massenaktion»: the rows a bulk action left behind, kept beside the notice and
     * shown once as the modeller's error log that stays open until he closes it (Modeller 1.0.1-beta1).
     *
     * @param list<array{label: string, url: string, reason: string}> $rows
     */
    public static function report(string $title, string $summary, array $rows, string $key = StockPage::NOTICE): void
    {
        if ($rows === []) {
            return;
        }

        set_transient($key . self::REPORT . get_current_user_id(), ['title' => $title, 'summary' => $summary, 'rows' => $rows], 60);
    }

    /** The remembered notice, once; without one, what the modeller said after saving here (D-1025) when `$said`. */
    public static function take(string $key = StockPage::NOTICE, bool $said = false): string
    {
        return self::takeNotice($key, $said) . self::takeReport($key);
    }

    private static function takeReport(string $key): string
    {
        $report = get_transient($key . self::REPORT . get_current_user_id());

        if (! is_array($report) || ! isset($report['title'], $report['summary'], $report['rows']) || ! is_array($report['rows'])) {
            return '';
        }

        delete_transient($key . self::REPORT . get_current_user_id());
        $rows = array_values(array_map(static fn (array $row): array => ['label' => (string) ($row['label'] ?? ''), 'url' => (string) ($row['url'] ?? ''), 'reason' => (string) ($row['reason'] ?? '')], array_filter($report['rows'], 'is_array')));

        return \Taxmod\WordPress\Admin\ListPage::reportDialog((string) $report['title'], (string) $report['summary'], $rows);
    }

    private static function takeNotice(string $key, bool $said): string
    {
        $notice = get_transient($key . get_current_user_id());

        if (! is_array($notice)) {
            $word = $said && isset($_GET['taxmod_message']) ? sanitize_text_field(rawurldecode(wp_unslash((string) $_GET['taxmod_message']))) : '';

            return $word === '' ? '' : self::box($word === 'ok' ? 'success' : 'info', $word === 'ok' ? __('Saved.', 'taxmod-stock') : $word);
        }

        delete_transient($key . get_current_user_id());

        return self::box((string) $notice['type'], (string) $notice['text'], (int) ($notice['undo'] ?? 0));
    }

    /** An error on the page, whole (D-1916) — for a refusal a page reads itself, not from the remembered notice. */
    public static function error(string $text): string
    {
        return self::box('error', $text);
    }

    private static function box(string $type, string $text, int $undo = 0): string
    {
        $type = in_array($type, self::TYPES, true) ? $type : 'error';
        // The modeller's «Änderungen» takes the act back and returns here; only for who may undo there.
        $back = $undo > 0 && current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)
            ? ' <form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
                . '<input type="hidden" name="action" value="' . esc_attr(\Taxmod\WordPress\Admin\ChangesScreen::ACTION) . '">'
                . '<input type="hidden" name="act" value="' . esc_attr((string) $undo) . '">' . wp_nonce_field(\Taxmod\WordPress\Admin\ChangesScreen::ACTION, '_wpnonce', true, false)
                . \Taxmod\WordPress\Admin\ListPage::button(__('Undo', 'taxmod-stock')) . '</form>'
            : '';

        // Earth r83: an error stays on the page, whole — the message field beside the heading (D-1203) takes only notices
        // without `inline`, and there a refusal stood red and cut off.
        return '<div class="notice notice-' . esc_attr($type) . ($type === 'error' ? ' inline' : '') . ' is-dismissible"><p>' . esc_html($text) . $back . '</p></div>';
    }
}
