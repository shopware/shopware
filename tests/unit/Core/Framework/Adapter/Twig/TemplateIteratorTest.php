<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\TemplateIterator;
use Shopware\Core\Framework\Bundle;
use Shopware\Core\Framework\Log\Package;
use Symfony\Bundle\TwigBundle\TemplateIterator as SymfonyTemplateIterator;
use Symfony\Component\HttpKernel\Bundle\Bundle as SymfonyBundle;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TemplateIterator::class)]
class TemplateIteratorTest extends TestCase
{
    private const FIXTURE_BUNDLE_NAME = 'TemplateIteratorShopwareFixture';

    private TemplateIterator $iterator;

    protected function setUp(): void
    {
        $fixtureBundlePath = __DIR__ . '/_fixtures/template-iterator/TemplateIteratorShopwareFixtureBundle';
        $fixtureBundle = new TemplateIteratorShopwareFixtureBundle($fixtureBundlePath);

        $kernel = static::createStub(KernelInterface::class);
        $kernel
            ->method('getBundles')
            ->willReturn([self::FIXTURE_BUNDLE_NAME => $fixtureBundle]);

        $this->iterator = new TemplateIterator(
            new SymfonyTemplateIterator($kernel, namePatterns: ['*.twig']),
            [self::FIXTURE_BUNDLE_NAME => TemplateIteratorShopwareFixtureBundle::class],
            [self::FIXTURE_BUNDLE_NAME => ['path' => $fixtureBundlePath]],
        );
    }

    public function testIteratorStripsShopwareBundleNamespacePrefix(): void
    {
        $templateList = iterator_to_array($this->iterator, false);

        static::assertContains('files/agentic/llms.txt.twig', $templateList);

        foreach ($templateList as $template) {
            static::assertStringNotContainsString('@' . self::FIXTURE_BUNDLE_NAME . '/', $template);
        }
    }

    public function testIteratorKeepsSymfonyDefaultDotFileBehavior(): void
    {
        $templateList = iterator_to_array($this->iterator, false);

        static::assertContains('files/agentic/llms.txt.twig', $templateList);

        foreach ($templateList as $template) {
            static::assertStringNotContainsString('/.', $template);
        }
    }

    public function testFilteredLookupIncludesHiddenTemplatePathsWhenRequested(): void
    {
        $templateList = iterator_to_array($this->iterator->getTemplatePathsForSubPath('files/agentic', true), false);
        sort($templateList);

        static::assertSame([
            'files/agentic/.well-known/ucp.json.twig',
            'files/agentic/llms.txt.twig',
        ], $templateList);
    }

    public function testFilteredLookupCanKeepDefaultDotFileBehavior(): void
    {
        $templateList = iterator_to_array($this->iterator->getTemplatePathsForSubPath('files/agentic'), false);

        static::assertSame(['files/agentic/llms.txt.twig'], $templateList);
    }

    public function testFilteredLookupExcludesNodeModules(): void
    {
        $templateList = iterator_to_array($this->iterator->getTemplatePathsForSubPath('components'), false);

        static::assertSame(['components/button.html.twig'], $templateList);
    }

    public function testDirectFilesystemScanExcludesNodeModulesAndStripsBundlePrefix(): void
    {
        $fixturesRoot = __DIR__ . '/_fixtures/template-iterator';
        $fixtureBundlePath = $fixturesRoot . '/TemplateIteratorShopwareFixtureBundle';
        $externalBundlePath = $fixturesRoot . '/ExternalFixtureBundle';
        $defaultViewsPath = $fixturesRoot . '/default-views';
        $extraViewsPath = $fixturesRoot . '/extra-views';

        $iterator = new TemplateIterator(
            null,
            [
                self::FIXTURE_BUNDLE_NAME => TemplateIteratorShopwareFixtureBundle::class,
                'ExternalFixtureBundle' => TemplateIteratorExternalFixtureBundle::class,
            ],
            [
                self::FIXTURE_BUNDLE_NAME => ['path' => $fixtureBundlePath],
                'ExternalFixtureBundle' => ['path' => $externalBundlePath],
            ],
            twigPaths: [
                $extraViewsPath => null,
                $fixtureBundlePath . '/Resources/views' => 'custom',
            ],
            defaultPath: $defaultViewsPath,
            namePatterns: ['*.twig'],
        );

        $templateList = iterator_to_array($iterator, false);

        static::assertContains('app-root.html.twig', $templateList);
        static::assertNotContains('bundles/ExternalFixtureBundle/override.html.twig', $templateList);
        static::assertContains('@ExternalFixture/override.html.twig', $templateList);
        static::assertContains('@ExternalFixture/external.html.twig', $templateList);
        static::assertContains('@!ExternalFixture/external.html.twig', $templateList);
        static::assertContains('form.html.twig', $templateList);
        static::assertContains('components/button.html.twig', $templateList);
        static::assertContains('files/agentic/llms.txt.twig', $templateList);
        static::assertContains('@!' . self::FIXTURE_BUNDLE_NAME . '/components/button.html.twig', $templateList);
        static::assertContains('@custom/components/button.html.twig', $templateList);

        foreach ($templateList as $template) {
            static::assertStringNotContainsString('node_modules', $template);
            static::assertStringNotContainsString('@' . self::FIXTURE_BUNDLE_NAME . '/', $template);
            static::assertStringNotContainsString('/.', $template);
        }

        // Second iteration reuses the cached template list
        static::assertSame($templateList, iterator_to_array($iterator, false));
    }
}

/**
 * @internal
 */
final class TemplateIteratorShopwareFixtureBundle extends Bundle
{
    public function __construct(private readonly string $fixturePath)
    {
    }

    public function getPath(): string
    {
        return $this->fixturePath;
    }
}

/**
 * @internal
 */
final class TemplateIteratorExternalFixtureBundle extends SymfonyBundle
{
}
