<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\HierarchyAwareLoader;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\NamespaceHierarchyBuilder;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(HierarchyAwareLoader::class)]
class HierarchyAwareLoaderTest extends TestCase
{
    /**
     * @var array<string, int|string>
     */
    private array $hierarchy = ['Theme' => 1, 'Storefront' => 0];

    private RequestStack $requestStack;

    private CurrentNamespaceHierarchy $currentNamespaceHierarchy;

    private ArrayLoader $innerLoader;

    private HierarchyAwareLoader $loader;

    protected function setUp(): void
    {
        $hierarchyBuilder = static::createStub(NamespaceHierarchyBuilder::class);
        $hierarchyBuilder->method('buildHierarchy')->willReturnCallback(fn (): array => $this->hierarchy);
        $this->requestStack = new RequestStack();
        $this->currentNamespaceHierarchy = new CurrentNamespaceHierarchy($hierarchyBuilder, new TemplateScopeDetector($this->requestStack));
        $this->innerLoader = new ArrayLoader(['page.html.twig' => 'page', 'other.html.twig' => 'other']);
        $this->loader = new HierarchyAwareLoader($this->innerLoader, $this->currentNamespaceHierarchy);
    }

    public function testCacheKeyIsTheInnerCacheKeyFollowedByTheCompileKey(): void
    {
        static::assertSame(
            $this->innerLoader->getCacheKey('page.html.twig') . ':' . $this->currentNamespaceHierarchy->getCompileKey(),
            $this->loader->getCacheKey('page.html.twig'),
        );
    }

    public function testSameTemplateInTheSameContextKeepsItsCacheKey(): void
    {
        $cacheKey = $this->loader->getCacheKey('page.html.twig');
        $this->currentNamespaceHierarchy->reset();

        static::assertSame($cacheKey, $this->loader->getCacheKey('page.html.twig'));
        static::assertNotSame($cacheKey, $this->loader->getCacheKey('other.html.twig'));
    }

    public function testRepeatedLookupsResolveEachInnerKeyOnlyOnce(): void
    {
        $inner = $this->createMock(LoaderInterface::class);
        $inner->expects($this->exactly(2))->method('getCacheKey')->willReturnArgument(0);
        $loader = new HierarchyAwareLoader($inner, $this->currentNamespaceHierarchy);

        $first = $loader->getCacheKey('page.html.twig');
        static::assertSame($first, $loader->getCacheKey('page.html.twig'));
        $other = $loader->getCacheKey('other.html.twig');
        static::assertNotSame($first, $other);
        static::assertSame($other, $loader->getCacheKey('other.html.twig'));
    }

    public function testResetResolvesChangedInnerKeysAgain(): void
    {
        $first = $this->loader->getCacheKey('page.html.twig');
        $this->innerLoader->setTemplate('page.html.twig', 'changed');
        static::assertSame($first, $this->loader->getCacheKey('page.html.twig'));

        $this->loader->reset();

        static::assertNotSame($first, $this->loader->getCacheKey('page.html.twig'));
    }

    public function testScopeChangesAreVisibleWithoutResettingCachedInnerKeys(): void
    {
        $request = new Request();
        $this->requestStack->push($request);
        $first = $this->loader->getCacheKey('page.html.twig');

        $request->attributes->set(TemplateScopeDetector::SCOPES_ATTRIBUTE, ['document']);
        static::assertNotSame($first, $this->loader->getCacheKey('page.html.twig'));

        $request->attributes->set(TemplateScopeDetector::SCOPES_ATTRIBUTE, ['default']);
        static::assertSame($first, $this->loader->getCacheKey('page.html.twig'));
    }

    public function testAutoReloadBypassesAndClearsCachedInnerKeys(): void
    {
        $environment = new Environment($this->innerLoader, ['auto_reload' => false]);
        $loader = new HierarchyAwareLoader($this->innerLoader, $this->currentNamespaceHierarchy, static fn (): Environment => $environment);
        $first = $loader->getCacheKey('page.html.twig');

        $environment->enableAutoReload();
        $this->innerLoader->setTemplate('page.html.twig', 'changed');
        $second = $loader->getCacheKey('page.html.twig');
        static::assertNotSame($first, $second);

        $this->innerLoader->setTemplate('page.html.twig', 'changed again');
        $third = $loader->getCacheKey('page.html.twig');
        static::assertNotSame($second, $third);

        $environment->disableAutoReload();
        static::assertSame($third, $loader->getCacheKey('page.html.twig'));
    }

    /**
     * @param array<string, int|string> $hierarchy
     * @param list<string> $scopes
     */
    #[DataProvider('otherContextProvider')]
    public function testCacheKeyChangesWithTheContext(array $hierarchy, array $scopes): void
    {
        $cacheKey = $this->loader->getCacheKey('page.html.twig');
        $this->currentNamespaceHierarchy->reset();

        $this->hierarchy = $hierarchy;
        $this->requestStack->push(new Request(attributes: [TemplateScopeDetector::SCOPES_ATTRIBUTE => $scopes]));

        static::assertNotSame($cacheKey, $this->loader->getCacheKey('page.html.twig'));
    }

    public function testDelegatesToTheInnerLoader(): void
    {
        $source = new Source('page', 'page.html.twig');
        $inner = $this->createMock(LoaderInterface::class);
        $inner->expects($this->once())->method('getSourceContext')->with('page.html.twig')->willReturn($source);
        $inner->expects($this->once())->method('isFresh')->with('page.html.twig', 42)->willReturn(false);
        $inner->expects($this->once())->method('exists')->with('missing.html.twig')->willReturn(false);
        $loader = new HierarchyAwareLoader($inner, $this->currentNamespaceHierarchy);

        static::assertSame($source, $loader->getSourceContext('page.html.twig'));
        static::assertFalse($loader->isFresh('page.html.twig', 42));
        static::assertFalse($loader->exists('missing.html.twig'));
        static::assertSame($inner, $loader->getInnerLoader());
    }

    public function testTemplateRemovedBehindAChainLoaderIsMissingAfterReset(): void
    {
        $chainedLoader = static::createStub(LoaderInterface::class);
        $chainedLoader->method('exists')->willReturnOnConsecutiveCalls(true, false);
        $loader = new HierarchyAwareLoader(new ChainLoader([$chainedLoader]), $this->currentNamespaceHierarchy);
        static::assertTrue($loader->exists('page.html.twig'));
        static::assertTrue($loader->exists('page.html.twig'), 'The answer is kept until the next reset');

        $loader->reset();

        static::assertFalse($loader->exists('page.html.twig'));
    }

    public function testTemplateAddedBehindAChainLoaderExistsAfterReset(): void
    {
        $chainedLoader = new ArrayLoader();
        $loader = new HierarchyAwareLoader(new ChainLoader([$chainedLoader]), $this->currentNamespaceHierarchy);
        static::assertFalse($loader->exists('page.html.twig'));

        $chainedLoader->setTemplate('page.html.twig', 'page');
        static::assertFalse($loader->exists('page.html.twig'), 'The answer is kept until the next reset');

        $loader->reset();

        static::assertTrue($loader->exists('page.html.twig'));
    }

    public function testAutoReloadBypassesAndClearsCachedExistsAnswers(): void
    {
        $chainedLoader = new ArrayLoader();
        $environment = new Environment($chainedLoader, ['auto_reload' => false]);
        $loader = new HierarchyAwareLoader(new ChainLoader([$chainedLoader]), $this->currentNamespaceHierarchy, static fn (): Environment => $environment);
        static::assertFalse($loader->exists('page.html.twig'));

        $environment->enableAutoReload();
        $chainedLoader->setTemplate('page.html.twig', 'page');
        static::assertTrue($loader->exists('page.html.twig'));

        $environment->disableAutoReload();
        static::assertTrue($loader->exists('page.html.twig'), 'The answer from before auto-reload was enabled must not come back');
    }

    public function testMissingTemplateThrowsWithoutBuildingTheHierarchy(): void
    {
        $hierarchyBuilder = $this->createMock(NamespaceHierarchyBuilder::class);
        $hierarchyBuilder->expects($this->never())->method('buildHierarchy');
        $loader = new HierarchyAwareLoader(
            new ArrayLoader(),
            new CurrentNamespaceHierarchy($hierarchyBuilder, new TemplateScopeDetector($this->requestStack)),
        );

        $this->expectException(LoaderError::class);

        $loader->getCacheKey('missing.html.twig');
    }

    /**
     * @return iterable<string, array{array<string, int|string>, list<string>}>
     */
    public static function otherContextProvider(): iterable
    {
        yield 'another hierarchy gets another cache key' => [['Storefront' => 0], ['default']];

        yield 'other template scopes get another cache key' => [['Theme' => 1, 'Storefront' => 0], ['subscope']];
    }
}
