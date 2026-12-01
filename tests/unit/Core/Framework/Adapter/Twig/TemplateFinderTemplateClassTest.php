<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\Extension\NodeExtension;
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
        // WHY: Twig derives the class of an ArrayLoader template from its source, so the data set name keeps
        // classes declared by other data sets of this test out of the process-wide class table.
        $loader = new ArrayLoader([
            '@Storefront/page.html.twig' => '{# ' . $this->dataName() . ' #}{% sw_include \'@Storefront/include.html.twig\' %}',
            '@Storefront/include.html.twig' => 'core',
            '@Theme/include.html.twig' => 'theme',
        ]);
        $twig = new TwigEnvironment($loader);
        $finder = new TemplateFinder($twig, $loader, '', $hierarchyBuilder, $scopeDetector);
        $finder->bindTemplateClassSuffix();
        $twig->addExtension(new NodeExtension($finder, $scopeDetector));

        $renderings = [];
        foreach ($hierarchies as $_) {
            $renderings[] = $twig->render('@Storefront/page.html.twig');
            $finder->reset();
        }

        static::assertSame($expectedRenderings, $renderings);
    }

    public function testAnotherFinderOnTheSameEnvironmentDoesNotChangeItsTemplateClasses(): void
    {
        $hierarchyBuilder = $this->createMock(NamespaceHierarchyBuilder::class);
        $hierarchyBuilder->expects($this->once())->method('buildHierarchy')->willReturn(['Theme' => 1, 'Storefront' => 0]);
        $scopeDetector = $this->createMock(TemplateScopeDetector::class);
        $scopeDetector->expects($this->once())->method('getScopes')->willReturn([TemplateScopeDetector::DEFAULT_SCOPE]);
        $otherHierarchyBuilder = $this->createMock(NamespaceHierarchyBuilder::class);
        $otherHierarchyBuilder->expects($this->never())->method('buildHierarchy');
        $twig = new TwigEnvironment(new ArrayLoader(['page.html.twig' => 'page']));
        $finder = new TemplateFinder($twig, $twig->getLoader(), '', $hierarchyBuilder, $scopeDetector);
        $finder->bindTemplateClassSuffix();
        $templateClass = $twig->getTemplateClass('page.html.twig');

        $otherFinder = new TemplateFinder($twig, $twig->getLoader(), '', $otherHierarchyBuilder, static::createStub(TemplateScopeDetector::class));
        $otherFinder->reset();

        static::assertSame($templateClass, $twig->getTemplateClass('page.html.twig'));
    }

    /**
     * @param array<string, int|string> $firstHierarchy
     * @param list<string> $firstScopes
     * @param array<string, int|string> $secondHierarchy
     * @param list<string> $secondScopes
     */
    #[DataProvider('templateClassContextProvider')]
    public function testTemplateClassDependsOnHierarchyAndScopes(
        array $firstHierarchy,
        array $firstScopes,
        array $secondHierarchy,
        array $secondScopes,
        bool $expectSameClass,
    ): void {
        $hierarchyBuilder = $this->createMock(NamespaceHierarchyBuilder::class);
        $hierarchyBuilder->expects($this->exactly(2))->method('buildHierarchy')->willReturnOnConsecutiveCalls($firstHierarchy, $secondHierarchy);
        $scopeDetector = $this->createMock(TemplateScopeDetector::class);
        $scopeDetector->expects($this->exactly(2))->method('getScopes')->willReturnOnConsecutiveCalls($firstScopes, $secondScopes);
        $twig = new TwigEnvironment(new ArrayLoader(['page.html.twig' => 'page']));
        $finder = new TemplateFinder($twig, $twig->getLoader(), '', $hierarchyBuilder, $scopeDetector);
        $finder->bindTemplateClassSuffix();

        $firstClass = $twig->getTemplateClass('page.html.twig');
        static::assertSame($firstClass, $twig->getTemplateClass('page.html.twig'));
        $finder->reset();
        $secondClass = $twig->getTemplateClass('page.html.twig');
        static::assertSame($secondClass, $twig->getTemplateClass('page.html.twig'));

        static::assertSame($expectSameClass, $firstClass === $secondClass);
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

    /**
     * @return iterable<string, array{array<string, int|string>, list<string>, array<string, int|string>, list<string>, bool}>
     */
    public static function templateClassContextProvider(): iterable
    {
        $hierarchy = ['Theme' => 1, 'Storefront' => 0];

        yield 'same hierarchy and scopes reuse the class' => [$hierarchy, ['default'], $hierarchy, ['default'], true];

        yield 'another hierarchy gets another class' => [$hierarchy, ['default'], ['Storefront' => 0], ['default'], false];

        yield 'another hierarchy order gets another class' => [$hierarchy, ['default'], ['Storefront' => 0, 'Theme' => 1], ['default'], false];

        yield 'other scopes get another class' => [$hierarchy, ['default'], $hierarchy, ['subscope'], false];

        yield 'another app version gets another class' => [['App' => '1.0.0', 'Storefront' => 0], ['default'], ['App' => '1.0.1', 'Storefront' => 0], ['default'], false];
    }
}
