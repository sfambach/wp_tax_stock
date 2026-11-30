<?php declare(strict_types=1);

namespace TaxmodStock\WordPress;

/**
 * A booking answered with a refusal after it may have written: carries the refusal out of the act, so the act rolls back.
 *
 * @see Plugin::booking()
 */
final class BookingRefused extends \RuntimeException
{
    public function __construct(public readonly \WP_Error $error)
    {
        parent::__construct($error->get_error_message());
    }
}
