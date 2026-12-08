<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\OrderTitle;

final class OrderTitleTest extends TestCase
{
    #[Test]
    public function the_supplier_part_of_a_name_follows_the_supplier_and_the_title_stays(): void
    {
        $firms = ['Reichelt Elektronik', 'LCSC Electronics', 'Mouser Electronics'];

        self::assertSame('LCSC Electronics · Sammelbestellung', OrderTitle::of('Reichelt Elektronik · Sammelbestellung', 'LCSC Electronics', $firms));
        self::assertSame('LCSC Electronics · Sammelbestellung', OrderTitle::of('LCSC Electronics · Sammelbestellung', 'LCSC Electronics', $firms));
        self::assertSame('Kiselev · Rest', OrderTitle::of('Kiselev · Rest', 'LCSC Electronics', $firms), 'no firm in front: left as it is');
        self::assertSame('Sammelbestellung', OrderTitle::of('Sammelbestellung', 'LCSC Electronics', $firms));
        self::assertSame('Reichelt Elektronik · X', OrderTitle::of('Reichelt Elektronik · X', '', $firms), 'a demand has no supplier');
    }
}
