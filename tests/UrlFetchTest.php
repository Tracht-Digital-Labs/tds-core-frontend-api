<?php
declare(strict_types=1);

namespace Tds\CoreFrontendApi\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tds\CoreFrontendApi\Jobs\UrlFetch;

final class UrlFetchTest extends TestCase
{
    #[TestWith(['http://example.com/'])]
    #[TestWith(['file:///etc/passwd'])]
    #[TestWith(['https://user:pw@example.com/'])]
    #[TestWith(['https://example.com:8443/'])]
    #[TestWith(['https:///x'])]
    public function testRefusesTheAddress(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        UrlFetch::assertAllowed($url);
    }

    #[TestWith(['https://127.0.0.1/'])]
    #[TestWith(['https://localhost/'])]
    #[TestWith(['https://10.0.0.5/'])]
    #[TestWith(['https://169.254.169.254/latest/meta-data'])]
    #[TestWith(['https://[::1]/'])]
    #[TestWith(['https://[::ffff:127.0.0.1]/'])]
    #[TestWith(['https://2130706433/'])]
    public function testNeverReachesAnInternalNetwork(string $url): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/internes Netz|nicht auffindbar/');
        UrlFetch::get($url, 2);
    }

    public function testKnowsPublicAddresses(): void
    {
        self::assertTrue(UrlFetch::isPublicIp('93.184.215.14'));
        self::assertTrue(UrlFetch::isPublicIp('2606:4700::1111'));
        self::assertFalse(UrlFetch::isPublicIp('100.64.0.1'));
        self::assertFalse(UrlFetch::isPublicIp('64:ff9b::7f00:1'));
    }
}
