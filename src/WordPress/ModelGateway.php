<?php declare(strict_types=1);

namespace TaxmodStock\WordPress;

/**
 * The one place the stock asks a modeller ability by name (D-1186, G6): the stock's query and field list go through here,
 * every other read and write through the modeller's door (ModelDoor).
 */
final class ModelGateway
{
    /**
     * What the ability `taxmod/<name>` answers to `$input`; `null` while the modeller does not offer it.
     *
     * `mixed` because an ability answers its own shape (an array per ability) or a `WP_Error`; each caller checks the one it asked.
     *
     * @param array<string, mixed> $input
     */
    public static function ask(string $name, array $input): mixed
    {
        $ability = function_exists('wp_get_ability') ? wp_get_ability('taxmod/' . $name) : null;

        return $ability === null ? null : $ability->execute($input);
    }

    /** Whether the modeller offers the ability `taxmod/<name>`. */
    public static function offers(string $name): bool
    {
        return function_exists('wp_get_ability') && wp_get_ability('taxmod/' . $name) !== null;
    }
}
