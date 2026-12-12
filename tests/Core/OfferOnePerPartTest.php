<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\OfferComparison;

/** Stefan 12.12.: packagings of one part (cut tape, reel) at one shop are one row; other parts and shops stay. */
final class OfferOnePerPartTest extends TestCase
{
    public function testFoldsPackagingsOfOnePart(): void
    {
        $row = static fn (string $merchant, string $number, string $maker): array => ['merchant' => $merchant, 'number' => $number, 'maker' => 'Yageo', 'maker_number' => $maker];
        $out = OfferComparison::onePerPart([
            $row('Mouser', '603-A', 'MFR-25FBF52-8K06'),
            $row('Mouser', '603-A-REEL', 'MFR-25FBF52-8K06'),
            $row('Mouser', '603-A-AMMO', 'mfr-25fbf52-8k06 '),
            $row('Farnell', '123', 'MFR-25FBF52-8K06'),
            $row('Mouser', '603-B', 'MFR-25FBF52-10K'),
            $row('Mouser', 'X', ''),
            $row('Mouser', 'Y', ''),
        ]);

        self::assertSame(['603-A', '123', '603-B', 'X', 'Y'], array_column($out, 'number'));
        self::assertSame(2, $out[0]['variants']);
        self::assertArrayNotHasKey('variants', $out[1]);
    }
}
