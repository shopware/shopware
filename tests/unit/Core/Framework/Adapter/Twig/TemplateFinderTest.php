<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\ConfigurableFilesystemCache;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\NamespaceHierarchyBuilder;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\Log\Package;
use Twig\Cache\FilesystemCache;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TemplateFinder::class)]
class TemplateFinderTest extends TestCase
{
    private NamespaceHierarchyBuilder&MockObject $hierarchyBuilder;

    private LoaderInterface&Stub $loader;

    private TemplateFinder $finder;

    private TemplateScopeDetector&MockObject $templateScopeDetector;

    private Environment&MockObject $twig;

    protected function setUp(): void
    {
        $this->hierarchyBuilder = $this->createMock(NamespaceHierarchyBuilder::class);
        $this->loader = static::createStub(LoaderInterface::class);
        $this->templateScopeDetector = $this->createMock(TemplateScopeDetector::class);
        $this->twig = $this->createMock(Environment::class);
        $this->finder = new TemplateFinder(
            $this->twig,
            $this->loader,
            '',
            new CurrentNamespaceHierarchy($this->hierarchyBuilder, $this->templateScopeDetector),
            $this->templateScopeDetector
        );
    }

    #[DataProvider('templateNameProvider')]
    public function testGetTemplateName(string $input, string $expectation): void
    {
        $this->hierarchyBuilder->expects($this->never())->method('buildHierarchy');
        $this->templateScopeDetector->expects($this->never())->method('getScopes');
        $this->twig->expects($this->never())->method('getCache');

        static::assertSame($expectation, $this->finder->getTemplateName($input));
    }

    /**
     * @param array<int, string> $templateExists
     * @param array<string, bool> $bundles
     */
    #[DataProvider('bundleTemplatesMappingProvider')]
    public function testFind(string $template, bool $ignoreMissing, array $templateExists, array $bundles, ?string $source = null, ?string $expectedTemplate = null): void
    {
        if ($expectedTemplate === null && $ignoreMissing === false) {
            static::expectException(LoaderError::class);
        }

        $templatePath = $this->finder->getTemplateName($template);

        $map = [];

        foreach ($templateExists as $bundleName) {
            $map[] = '@' . $bundleName . '/' . $templatePath;
        }

        $this->loader->method('exists')->willReturnCallback(static fn (string $template): bool => \in_array($template, $map, true));

        $this->hierarchyBuilder->expects($this->once())->method('buildHierarchy')->willReturn($bundles);
        // find() checks the cache on the non-throwing path only; getScopes is reached solely when the cache is a FilesystemCache (not here).
        $this->twig->expects($this->atMost(1))->method('getCache');
        $this->templateScopeDetector->expects($this->never())->method('getScopes');

        $foundTemplate = $this->finder->find($template, $ignoreMissing, $source);

        static::assertSame($expectedTemplate, $foundTemplate);
    }

    public function testFindModifiesCache(): void
    {
        $this->hierarchyBuilder->expects($this->once())->method('buildHierarchy');
        $this->twig->expects($this->once())->method('getCache')->willReturn(static::createStub(FilesystemCache::class));
        $this->twig->expects($this->once())->method('setCache')->with(static::callback(static function (ConfigurableFilesystemCache $cache): bool {
            $hash = $cache->generateKey('foo', 'bar');
            $cache->setTemplateScopes(['foo']);

            // template scope has been set
            static::assertSame($hash, $cache->generateKey('foo', 'bar'));

            // config hash had been set as well
            $cache->setConfigHash('');

            return $hash !== $cache->generateKey('foo', 'bar');
        }));
        $this->templateScopeDetector->expects($this->once())->method('getScopes')->willReturn(['foo']);
        $this->finder->find('', true);
    }

    public function testFindMemoizesResultForRepeatedArguments(): void
    {
        // The namespace hierarchy (and thus the twig cache) is resolved once; the memoized second
        // find() call must not repeat it. getScopes is only reached for a FilesystemCache (not here).
        $this->hierarchyBuilder->expects($this->once())->method('buildHierarchy')->willReturn(['SwagTheme' => true, 'Framework' => true]);
        $this->twig->expects($this->once())->method('getCache');
        $this->templateScopeDetector->expects($this->never())->method('getScopes');

        $existsCalls = 0;
        $this->loader->method('exists')->willReturnCallback(static function (string $template) use (&$existsCalls): bool {
            ++$existsCalls;

            return $template === '@SwagTheme/documents/invoice.html.twig';
        });

        $first = $this->finder->find('@Framework/documents/invoice.html.twig');
        $callsAfterFirst = $existsCalls;

        $second = $this->finder->find('@Framework/documents/invoice.html.twig');

        static::assertSame('@SwagTheme/documents/invoice.html.twig', $first);
        static::assertSame($first, $second);
        // the second call is served from the per-request cache, so the loader is not consulted again
        static::assertSame($callsAfterFirst, $existsCalls);
    }

    public function testResetClearsTheResultCache(): void
    {
        // buildHierarchy (and the twig cache resolution) is only reached when neither the result cache
        // nor the namespace hierarchy is populated; expecting it exactly twice proves reset() cleared both.
        $this->hierarchyBuilder->expects($this->exactly(2))->method('buildHierarchy')->willReturn(['SwagTheme' => true, 'Framework' => true]);
        $this->twig->expects($this->exactly(2))->method('getCache');
        $this->templateScopeDetector->expects($this->never())->method('getScopes');
        $this->loader->method('exists')->willReturnCallback(static fn (string $template): bool => $template === '@SwagTheme/documents/invoice.html.twig');

        $first = $this->finder->find('@Framework/documents/invoice.html.twig');
        $this->finder->reset();
        $second = $this->finder->find('@Framework/documents/invoice.html.twig');

        static::assertSame('@SwagTheme/documents/invoice.html.twig', $first);
        static::assertSame($first, $second);
    }

    public function testOtherSpellingOfTheOwnFileResolvesToTheParent(): void
    {
        // A case-insensitive file system loads both spellings from the same file, here under two paths
        $file = __DIR__ . '/_fixtures/template-finder-case-variants/first.html.twig';
        $finder = $this->createFinderWithFiles([
            '@SwagPlugin/index.html.twig' => $file,
            '@SwagPlugin/Index.html.twig' => \dirname($file) . '/../template-finder-case-variants/first.html.twig',
            '@Framework/index.html.twig' => $file,
        ]);

        static::assertSame('@Framework/index.html.twig', $finder->find('index.html.twig', false, '@SwagPlugin/Index.html.twig'));
    }

    public function testOtherSpellingThatIsAnotherFileKeepsTheOverrideAbove(): void
    {
        // A case-sensitive file system can hold both spellings as two files
        $first = __DIR__ . '/_fixtures/template-finder-case-variants/first.html.twig';
        $second = __DIR__ . '/_fixtures/template-finder-case-variants/second.html.twig';
        $finder = $this->createFinderWithFiles([
            '@SwagTheme/index.html.twig' => $first,
            '@SwagPlugin/index.html.twig' => $first,
            '@SwagPlugin/Index.html.twig' => $second,
            '@Framework/index.html.twig' => $first,
        ]);

        static::assertSame('@SwagTheme/index.html.twig', $finder->find('index.html.twig', false, '@SwagPlugin/Index.html.twig'));
    }

    public function testOtherSpellingWithoutFileCountsAsTheOwnTemplate(): void
    {
        $finder = $this->createFinderWithFiles([
            '@SwagPlugin/index.html.twig' => '',
            '@SwagPlugin/Index.html.twig' => '',
            '@Framework/index.html.twig' => '',
        ]);

        static::assertSame('@Framework/index.html.twig', $finder->find('index.html.twig', false, '@SwagPlugin/Index.html.twig'));
    }

    /**
     * @return iterable<string, array<int, string>>
     */
    public static function templateNameProvider(): iterable
    {
        yield 'with @' => [
            '@Framework/documents/credit_note.html.twig',
            'documents/credit_note.html.twig',
        ];

        yield 'without @' => [
            'Framework/documents/invoice.html.twig',
            'Framework/documents/invoice.html.twig',
        ];
    }

    /**
     * @return iterable<string, array<mixed>>
     */
    public static function bundleTemplatesMappingProvider(): iterable
    {
        $coreBundles = [
            'Elasticsearch' => true,
            'Storefront' => true,
            'Administration' => true,
            'Profiling' => true,
            'SwagTheme' => true,
            'Framework' => true,
        ];

        yield 'template not found with ignoreMissing' => [
            '@Framework/documents/non_existing_template.html.twig',
            true,
            [],
            [],
            null,
            'documents/non_existing_template.html.twig',
        ];

        yield 'template not found without ignoreMissing' => [
            '@Framework/documents/non_existing_template.html.twig',
            false,
            [],
            [],
            null,
            null,
        ];

        yield 'find correct template with source' => [
            '@Framework/documents/base.html.twig',
            false,
            [
                'Framework',
                'SwagTheme',
            ],
            $coreBundles,
            '@SwagTheme/documents/invoice.html.twig',
            '@SwagTheme/documents/base.html.twig',
        ];

        yield 'find correct template without source' => [
            '@Framework/documents/invoice.html.twig',
            false,
            [
                'SwagTheme',
                'Framework',
            ],
            $coreBundles,
            null,
            '@SwagTheme/documents/invoice.html.twig',
        ];

        // @SwagTheme/documents/base.html.twig is found even when the source is @Framework/documents/invoice.html.twig
        yield 'find correct template with same source with input template' => [
            '@Framework/documents/base.html.twig',
            false,
            [
                'Framework',
                'SwagTheme',
            ],
            $coreBundles,
            '@Framework/documents/invoice.html.twig',
            '@SwagTheme/documents/base.html.twig',
        ];

        yield 'return original template if template not found' => [
            '@Framework/documents/custom.html.twig',
            true,
            [
            ],
            $coreBundles,
            '@Framework/documents/invoice.html.twig',
            'documents/custom.html.twig',
        ];

        yield 'throw error if template not found' => [
            '@Framework/documents/custom.html.twig',
            false,
            [
            ],
            $coreBundles,
            '@Framework/documents/invoice.html.twig',
            null,
        ];
    }

    /**
     * @param array<string, string> $files file path of each template, the namespaces from the highest to the lowest priority
     */
    private function createFinderWithFiles(array $files): TemplateFinder
    {
        $this->loader->method('exists')->willReturnCallback(static fn (string $name): bool => \array_key_exists($name, $files));
        $this->loader->method('getSourceContext')->willReturnCallback(static fn (string $name): Source => new Source('', $name, $files[$name]));

        $bundles = [];
        foreach (array_keys($files) as $name) {
            $bundles[mb_substr(explode('/', $name, 2)[0], 1)] = true;
        }

        $this->hierarchyBuilder->expects($this->once())->method('buildHierarchy')->willReturn($bundles);
        $this->twig->expects($this->once())->method('getCache');
        $this->templateScopeDetector->expects($this->never())->method('getScopes');

        return $this->finder;
    }
}
