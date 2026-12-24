<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Notify;

/**
 * Stage 1.7 «Home-Assistant-Meldungen» (provisional, off until a webhook is set): a few events of the logistics go to one
 * Home Assistant webhook as JSON — `{event, title, message, url, site}` — and an automation there decides what to do (phone,
 * speaker, light). The webhook address is a secret (its id opens the hook), so it is sealed with the modeller's vault (D-951)
 * and never shown again. Sending never blocks or fails a booking: one short non-blocking POST. The web host must reach the
 * address: from a hosted site that is the Home Assistant cloud address (Nabu Casa) or another public one, not a LAN name.
 *
 * Any module may report through the action {@see self::ACTION} `(string $event, string $title, string $message, string $url)`;
 * only the events ticked in the settings are sent.
 *
 * ```mermaid
 * flowchart LR
 *   L["Lager: Befund · Fehlteile da"] --> A[taxmod_notify]
 *   M["other modules: Druckfehler · Paket zugestellt"] --> A
 *   A -->|ticked + webhook set| H["POST Home Assistant webhook"]
 * ```
 */
final class HomeAssistant
{
    public const ACTION = 'taxmod_notify';

    public const OPTION = 'taxmod_stock_notify';

    public const URL_OPTION = 'taxmod_stock_notify_url';

    private const VAULT = 'taxmod-stock-notify';

    /** The events the settings offer, key → English name (shown translated). */
    public const EVENTS = [
        'consistency_findings' => 'Findings of the stock check',
        'wanted_arrived'       => 'Missing parts arrived',
        'print_failed'         => 'Label print failed',
        'parcel_delivered'     => 'Parcel delivered',
    ];

    public static function boot(): void
    {
        add_action(self::ACTION, [self::class, 'send'], 10, 4);
    }

    /** @return list<string> the ticked events */
    public static function events(): array
    {
        $events = (array) (get_option(self::OPTION, [])['events'] ?? []);

        return array_values(array_intersect(array_keys(self::EVENTS), array_map('strval', $events)));
    }

    /**
     * @param list<string> $events
     * @param string|null  $url    a new webhook address; empty or null keeps the stored one
     */
    public static function save(array $events, ?string $url): void
    {
        update_option(self::OPTION, ['events' => array_values(array_intersect(array_keys(self::EVENTS), array_map('strval', $events)))], false);
        $url = trim((string) $url);

        if ($url !== '' && in_array(wp_parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) && class_exists(\Taxmod\WordPress\Import\Vault::class)) {
            update_option(self::URL_OPTION, \Taxmod\WordPress\Import\Vault::for(self::VAULT)->seal($url), false);
        }
    }

    public static function forget(): void
    {
        delete_option(self::URL_OPTION);
    }

    public static function hasUrl(): bool
    {
        return (string) get_option(self::URL_OPTION, '') !== '';
    }

    /** Sends one event when it is ticked and a webhook is set; true when it was handed to the network. */
    public static function send(string $event, string $title, string $message = '', string $url = ''): bool
    {
        if (! in_array($event, self::events(), true)) {
            return false;
        }

        $hook = self::url();

        if ($hook === '') {
            return false;
        }

        $answer = wp_remote_post($hook, [
            'blocking' => false,
            'timeout'  => 3,
            'headers'  => ['Content-Type' => 'application/json'],
            'body'     => (string) wp_json_encode(['event' => $event, 'title' => $title, 'message' => $message, 'url' => $url, 'site' => home_url()]),
        ]);

        return ! is_wp_error($answer);
    }

    private static function url(): string
    {
        $sealed = (string) get_option(self::URL_OPTION, '');

        if ($sealed === '' || ! class_exists(\Taxmod\WordPress\Import\Vault::class)) {
            return '';
        }

        try {
            return (string) \Taxmod\WordPress\Import\Vault::for(self::VAULT)->open($sealed);
        } catch (\Throwable) {
            return '';
        }
    }
}
