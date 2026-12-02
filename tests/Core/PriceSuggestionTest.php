<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\PriceSuggestion;

/** Stefan 2026-12-02: a lot without a value takes the mean of the other lots of its material that have one. */
final class PriceSuggestionTest extends TestCase
{
    #[Test]
    public function the_mean_counts_only_lots_with_a_value(): void
    {
        $suggestion = PriceSuggestion::of([50591 => null, 95810 => 0.492, 1 => 0.0, 2 => 0.508]);

        self::assertNotNull($suggestion);
        self::assertSame(2, $suggestion->lots);
        self::assertSame('0.5', $suggestion->stored());
    }

    #[Test]
    public function one_priced_lot_is_its_own_suggestion(): void
    {
        self::assertSame('0.492', PriceSuggestion::of([50591 => null, 95810 => 0.492])?->stored());
    }

    #[Test]
    public function without_any_value_nothing_is_suggested(): void
    {
        self::assertNull(PriceSuggestion::of([50591 => null, 7 => 0.0]));
        self::assertNull(PriceSuggestion::of([]));
    }
}
