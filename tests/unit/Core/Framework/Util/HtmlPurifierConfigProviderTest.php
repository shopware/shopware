<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Util;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\HtmlPurifierConfigProvider;
use Shopware\Core\Test\Stub\Framework\Util\StaticHtmlPurifierConfigProvider;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(HtmlPurifierConfigProvider::class)]
class HtmlPurifierConfigProviderTest extends TestCase
{
    #[TestDox('Returns a fresh instance on each call so callers cannot share mutated state')]
    public function testReturnsFreshInstanceOnEachCall(): void
    {
        $provider = new HtmlPurifierConfigProvider();

        static::assertNotSame($provider->getConfig(), $provider->getConfig());
    }

    public function testOnlyTheDefaultProviderAllowsPlainTextBypass(): void
    {
        $provider = new HtmlPurifierConfigProvider();
        $customProvider = new StaticHtmlPurifierConfigProvider($provider->getConfig());

        static::assertTrue($provider->allowsPlainTextBypass());
        static::assertFalse($customProvider->allowsPlainTextBypass());
    }
}
