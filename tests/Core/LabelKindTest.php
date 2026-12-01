<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\LabelKind;

/**
 * The stock's label letters, moved here from the modeller (D-1632): one letter each, the code as the label prints it.
 */
final class LabelKindTest extends TestCase
{
    #[Test]
    public function everyKindMakesALabelCode(): void
    {
        // D-1223, his word 2026-11-08 «Die Vorschau lässt sich nicht zeichnen» on P-53221: the lot's letter was refused.
        foreach (LabelKind::cases() as $kind) {
            self::assertMatchesRegularExpression('/^[A-Z]-53221$/', $kind->code(53221));
        }
        self::assertSame(['O', 'M', 'E', 'K', 'P'], array_map(static fn (LabelKind $kind): string => $kind->value, LabelKind::cases()));
    }
}
