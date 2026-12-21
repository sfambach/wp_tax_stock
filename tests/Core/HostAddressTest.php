<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\HostAddress;

final class HostAddressTest extends TestCase
{
    #[Test]
    public function the_short_address_is_found_with_or_without_host_slash_or_query(): void
    {
        foreach (['https://www.fambach.net/log', 'https://fambach.net/log/', '/log', 'log', 'https://www.fambach.net/log/?x=1#a'] as $url) {
            self::assertTrue(HostAddress::isLogistics($url, 'https://www.fambach.net/'), $url);
        }
    }

    #[Test]
    public function other_paths_and_other_sites_are_not_the_logistics(): void
    {
        foreach (['https://www.fambach.net/shop/', 'https://www.fambach.net/logic-analyzer-kurz/', 'https://example.com/log', 'https://www.fambach.net/a/log', ''] as $url) {
            self::assertFalse(HostAddress::isLogistics($url, 'https://www.fambach.net/'), $url);
        }
    }

    #[Test]
    public function a_site_below_a_folder_has_the_address_below_it(): void
    {
        self::assertTrue(HostAddress::isLogistics('https://example.com/blog/log', 'https://example.com/blog/'));
        self::assertFalse(HostAddress::isLogistics('https://example.com/log', 'https://example.com/blog/'));
    }
}
