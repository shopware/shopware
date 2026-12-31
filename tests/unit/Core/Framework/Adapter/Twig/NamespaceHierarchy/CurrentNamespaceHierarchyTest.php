<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig\NamespaceHierarchy;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\EntityTemplateLoader;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\NamespaceHierarchyBuilder;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CurrentNamespaceHierarchy::class)]
class CurrentNamespaceHierarchyTest extends TestCase
{
    /**
     * @var array<string, int|string>
     */
    private array $hierarchy = [];

    private RequestStack $requestStack;

    private CurrentNamespaceHierarchy $currentNamespaceHierarchy;

    protected function setUp(): void
    {
        $hierarchyBuilder = static::createStub(NamespaceHierarchyBuilder::class);
        $hierarchyBuilder->method('buildHierarchy')->willReturnCallback(fn (): array => $this->hierarchy);
        $this->requestStack = new RequestStack();
        $this->currentNamespaceHierarchy = new CurrentNamespaceHierarchy($hierarchyBuilder, new TemplateScopeDetector($this->requestStack));
    }

    public function testBuildsTheHierarchyOncePerResetCycle(): void
    {
        $hierarchyBuilder = $this->createMock(NamespaceHierarchyBuilder::class);
        $hierarchyBuilder->expects($this->exactly(2))->method('buildHierarchy')->willReturnOnConsecutiveCalls(['Theme' => 1, 'Storefront' => 0], ['Storefront' => 0]);
        $currentNamespaceHierarchy = new CurrentNamespaceHierarchy($hierarchyBuilder, new TemplateScopeDetector($this->requestStack));

        $themeCompileKey = $currentNamespaceHierarchy->getCompileKey();
        static::assertSame(['Theme' => 1, 'Storefront' => 0], $currentNamespaceHierarchy->get());
        static::assertSame($themeCompileKey, $currentNamespaceHierarchy->getCompileKey());

        $currentNamespaceHierarchy->reset();

        static::assertSame(['Storefront' => 0], $currentNamespaceHierarchy->get());
        static::assertNotSame($themeCompileKey, $currentNamespaceHierarchy->getCompileKey());
    }

    /**
     * @param array<string, int|string> $firstHierarchy
     * @param list<string> $firstScopes
     * @param array<string, int|string> $secondHierarchy
     * @param list<string> $secondScopes
     */
    #[DataProvider('compileKeyContextProvider')]
    public function testCompileKeyDependsOnHierarchyAndScopes(
        array $firstHierarchy,
        array $firstScopes,
        array $secondHierarchy,
        array $secondScopes,
        bool $expectSameKey,
    ): void {
        $this->hierarchy = $firstHierarchy;
        $this->requestStack->push(new Request(attributes: [TemplateScopeDetector::SCOPES_ATTRIBUTE => $firstScopes]));
        $firstKey = $this->currentNamespaceHierarchy->getCompileKey();
        $this->currentNamespaceHierarchy->reset();
        $this->requestStack->pop();

        $this->hierarchy = $secondHierarchy;
        $this->requestStack->push(new Request(attributes: [TemplateScopeDetector::SCOPES_ATTRIBUTE => $secondScopes]));

        static::assertSame($expectSameKey, $firstKey === $this->currentNamespaceHierarchy->getCompileKey());
    }

    public function testCacheKeyChangesWhenAnActiveAppTemplateDisappears(): void
    {
        $this->hierarchy = ['FirstApp' => 1, 'SecondApp' => 2, 'Storefront' => 0];

        $keyWithBothTemplates = $this->createCurrentNamespaceHierarchyWithTemplates([
            ['path' => 'storefront/base.html.twig', 'namespace' => 'FirstApp', 'hash' => 'first'],
            ['path' => 'storefront/base.html.twig', 'namespace' => 'SecondApp', 'hash' => 'second'],
        ])->getCacheKey();
        $keyAfterAppTemplateDisappeared = $this->createCurrentNamespaceHierarchyWithTemplates([
            ['path' => 'storefront/base.html.twig', 'namespace' => 'FirstApp', 'hash' => 'first'],
        ])->getCacheKey();

        static::assertNotSame($keyWithBothTemplates, $keyAfterAppTemplateDisappeared, 'The compiled templates resolved against the removed template must not be reused');
    }

    public function testCacheKeyStaysTheSameWhenOnlyTheContentOfAnAppTemplateChanges(): void
    {
        $this->hierarchy = ['FirstApp' => 1, 'Storefront' => 0];

        $keyBeforeContentChange = $this->createCurrentNamespaceHierarchyWithTemplates([
            ['path' => 'storefront/base.html.twig', 'namespace' => 'FirstApp', 'hash' => 'before'],
        ])->getCacheKey();
        $keyAfterContentChange = $this->createCurrentNamespaceHierarchyWithTemplates([
            ['path' => 'storefront/base.html.twig', 'namespace' => 'FirstApp', 'hash' => 'after'],
        ])->getCacheKey();

        static::assertSame($keyBeforeContentChange, $keyAfterContentChange, 'The content of a template is covered by its own cache key');
    }

    public function testCacheKeyDoesNotDependOnTheOrderOfTheLoadedAppTemplates(): void
    {
        $this->hierarchy = ['FirstApp' => 1, 'SecondApp' => 2, 'Storefront' => 0];

        $keyInInsertionOrder = $this->createCurrentNamespaceHierarchyWithTemplates([
            ['path' => 'storefront/base.html.twig', 'namespace' => 'FirstApp', 'hash' => 'first'],
            ['path' => 'storefront/base.html.twig', 'namespace' => 'SecondApp', 'hash' => 'second'],
        ])->getCacheKey();
        $keyInReversedOrder = $this->createCurrentNamespaceHierarchyWithTemplates([
            ['path' => 'storefront/base.html.twig', 'namespace' => 'SecondApp', 'hash' => 'second'],
            ['path' => 'storefront/base.html.twig', 'namespace' => 'FirstApp', 'hash' => 'first'],
        ])->getCacheKey();

        static::assertSame($keyInInsertionOrder, $keyInReversedOrder, 'The query has no ORDER BY');
    }

    public function testReadsTheTemplateScopesForEveryCompileKey(): void
    {
        $this->hierarchy = ['Storefront' => 0];
        $defaultScopeKey = $this->currentNamespaceHierarchy->getCompileKey();

        $this->requestStack->push(new Request(attributes: [TemplateScopeDetector::SCOPES_ATTRIBUTE => 'subscope']));

        $subscopeKey = $this->currentNamespaceHierarchy->getCompileKey();
        $this->requestStack->pop();

        static::assertNotSame($defaultScopeKey, $subscopeKey);
        static::assertSame($defaultScopeKey, $this->currentNamespaceHierarchy->getCompileKey());
    }

    /**
     * @return iterable<string, array{array<string, int|string>, list<string>, array<string, int|string>, list<string>, bool}>
     */
    public static function compileKeyContextProvider(): iterable
    {
        $hierarchy = ['Theme' => 1, 'Storefront' => 0];

        yield 'same hierarchy and scopes share the key' => [$hierarchy, ['default'], $hierarchy, ['default'], true];

        yield 'another hierarchy gets another key' => [$hierarchy, ['default'], ['Storefront' => 0], ['default'], false];

        yield 'another hierarchy order gets another key' => [$hierarchy, ['default'], ['Storefront' => 0, 'Theme' => 1], ['default'], false];

        yield 'other scopes get another key' => [$hierarchy, ['default'], $hierarchy, ['subscope'], false];

        yield 'a scope containing a comma differs from two scopes' => [$hierarchy, ['a,b'], $hierarchy, ['a', 'b'], false];

        yield 'another app version gets another key' => [['App' => '1.0.0', 'Storefront' => 0], ['default'], ['App' => '1.0.1', 'Storefront' => 0], ['default'], false];
    }

    /**
     * @param list<array{path: string, namespace: string, hash: string}> $templates
     */
    private function createCurrentNamespaceHierarchyWithTemplates(array $templates): CurrentNamespaceHierarchy
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn(array_map(
            static fn (array $template): array => $template + ['template' => '', 'updatedAt' => null],
            $templates,
        ));

        $hierarchyBuilder = static::createStub(NamespaceHierarchyBuilder::class);
        $hierarchyBuilder->method('buildHierarchy')->willReturn($this->hierarchy);

        return new CurrentNamespaceHierarchy(
            $hierarchyBuilder,
            new TemplateScopeDetector($this->requestStack),
            entityTemplateLoader: new EntityTemplateLoader($connection, 'prod'),
        );
    }
}
