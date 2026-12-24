<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\PartNumber;

/** Stage 2.0 item 75 (provisional): the part number in a typed number or a shop link. */
final class PartNumberTest extends TestCase
{
    #[Test]
    public function a_typed_number_or_a_shop_link_names_its_part(): void
    {
        self::assertSame('74HCT125', PartNumber::of('  74HCT125 '));
        self::assertSame('C7593', PartNumber::of('https://www.lcsc.com/product-detail/Buffers_C7593.html'));
        self::assertSame('C7593', PartNumber::of('https://jlcpcb.com/partdetail/C7593'));
        self::assertSame('SN74HCT125N', PartNumber::of('https://www.mouser.de/ProductDetail/Texas-Instruments/SN74HCT125N?qs=abc'));
        self::assertSame('SN74HCT125N', PartNumber::of('https://www.digikey.de/de/products/detail/texas-instruments/SN74HCT125N/277233'));
        self::assertSame('74HCT125', PartNumber::of('https://www.reichelt.de/index.html?q=74HCT125'));
        self::assertSame('', PartNumber::of(''));
        // Zwischenlauf 4: Reichelt's article link and a bare LCSC number.
        self::assertSame('119117', PartNumber::of('https://www.reichelt.de/index.html?ACTION=3&ARTICLE=119117'));
        self::assertSame('C145837', PartNumber::of('C145837'));
    }
}
