<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\DebugTwigEnvironment;
use Shopware\Core\Framework\Adapter\Twig\HierarchyAwareLoader;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Log\Package;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(DebugTwigEnvironment::class)]
class DebugTwigEnvironmentTest extends TestCase
{
    public function testReturnsTheInnerLoaderOfTheHierarchyAwareLoader(): void
    {
        $chainLoader = new ChainLoader([new ArrayLoader()]);

        $environment = new DebugTwigEnvironment(new HierarchyAwareLoader($chainLoader, static::createStub(CurrentNamespaceHierarchy::class)));

        static::assertSame($chainLoader, $environment->getLoader());
    }

    public function testReturnsAnyOtherLoaderUnchanged(): void
    {
        $chainLoader = new ChainLoader([new ArrayLoader()]);

        static::assertSame($chainLoader, (new DebugTwigEnvironment($chainLoader))->getLoader());
    }
}
