<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\Extension\NodeExtension;
use Shopware\Core\Framework\Adapter\Twig\HierarchyAwareLoader;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\NamespaceHierarchyBuilder;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\Adapter\Twig\TwigEnvironment;
use Shopware\Core\Framework\Log\Package;
use Twig\Loader\ArrayLoader;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TemplateFinder::class)]
#[CoversClass(HierarchyAwareLoader::class)]
#[CoversClass(CurrentNamespaceHierarchy::class)]
class TemplateFinderTemplateClassTest extends TestCase
{
    /**
     * @param list<array<string, int>> $hierarchies
     * @param list<string> $expectedRenderings
     */
    #[DataProvider('hierarchySequenceProvider')]
    public function testTemplateCompiledForOneHierarchyIsNotReusedForAnotherAfterReset(array $hierarchies, array $expectedRenderings): void
    {
        $hierarchyBuilder = static::createStub(NamespaceHierarchyBuilder::class);
        $hierarchyBuilder->method('buildHierarchy')->willReturnOnConsecutiveCalls(...$hierarchies);
        $scopeDetector = static::createStub(TemplateScopeDetector::class);
        $scopeDetector->method('getScopes')->willReturn([TemplateScopeDetector::DEFAULT_SCOPE]);
        $currentNamespaceHierarchy = new CurrentNamespaceHierarchy($hierarchyBuilder, $scopeDetector);
        $loader = new HierarchyAwareLoader(new ArrayLoader([
            '@Storefront/page.html.twig' => '{% sw_include \'@Storefront/include.html.twig\' %}',
            '@Storefront/include.html.twig' => 'core',
            '@Theme/include.html.twig' => 'theme',
        ]), $currentNamespaceHierarchy);
        $twig = new TwigEnvironment($loader);
        $finder = new TemplateFinder($twig, $loader, '', $currentNamespaceHierarchy, $scopeDetector);
        $twig->addExtension(new NodeExtension($finder, $scopeDetector));

        $renderings = [];
        foreach ($hierarchies as $_) {
            $renderings[] = $twig->render('@Storefront/page.html.twig');
            $finder->reset();
        }

        static::assertSame($expectedRenderings, $renderings);
    }

    public function testResetMakesTheNextCompileKeyUseTheNewHierarchy(): void
    {
        $hierarchyBuilder = $this->createMock(NamespaceHierarchyBuilder::class);
        $hierarchyBuilder->expects($this->exactly(2))->method('buildHierarchy')->willReturnOnConsecutiveCalls(['Theme' => 1, 'Storefront' => 0], ['Storefront' => 0]);
        $scopeDetector = static::createStub(TemplateScopeDetector::class);
        $scopeDetector->method('getScopes')->willReturn([TemplateScopeDetector::DEFAULT_SCOPE]);
        $currentNamespaceHierarchy = new CurrentNamespaceHierarchy($hierarchyBuilder, $scopeDetector);
        $finder = new TemplateFinder(new TwigEnvironment(new ArrayLoader()), new ArrayLoader(), '', $currentNamespaceHierarchy, $scopeDetector);
        $themeCompileKey = $currentNamespaceHierarchy->getCompileKey();

        $finder->reset();

        static::assertNotSame($themeCompileKey, $currentNamespaceHierarchy->getCompileKey());
        static::assertSame(['Storefront' => 0], $currentNamespaceHierarchy->get());
    }

    /**
     * @return iterable<string, array{list<array<string, int>>, list<string>}>
     */
    public static function hierarchySequenceProvider(): iterable
    {
        $themeHierarchy = ['Theme' => 1, 'Storefront' => 0];
        $coreHierarchy = ['Storefront' => 0];

        yield 'theme hierarchy before core hierarchy' => [[$themeHierarchy, $coreHierarchy], ['theme', 'core']];

        yield 'core hierarchy before theme hierarchy' => [[$coreHierarchy, $themeHierarchy], ['core', 'theme']];
    }
}
