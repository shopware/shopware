<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Adapter\Twig;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\EntityTemplateLoader;
use Shopware\Core\Framework\Adapter\Twig\Extension\NodeExtension;
use Shopware\Core\Framework\Adapter\Twig\HierarchyAwareLoader;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\BundleHierarchyBuilder;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\NamespaceHierarchyBuilder;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\App\ActiveAppsLoader;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\Lifecycle\AppLoader;
use Shopware\Core\Framework\App\Template\TemplateCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Kernel;
use Shopware\Core\Test\Stub\Framework\BundleFixture;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Cache\FilesystemCache;
use Twig\Environment;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

/**
 * @internal
 */
#[Package('framework')]
class TwigCacheAppUpdateTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private string $cacheDir;

    /**
     * @var EntityRepository<AppCollection>
     */
    private EntityRepository $appRepository;

    /**
     * @var EntityRepository<TemplateCollection>
     */
    private EntityRepository $templateRepository;

    protected function setUp(): void
    {
        $this->cacheDir = $this->getKernel()->getCacheDir() . '/twig_test_' . Uuid::randomHex();
        $this->appRepository = static::getContainer()->get('app.repository');
        $this->templateRepository = static::getContainer()->get('app_template.repository');
    }

    protected function tearDown(): void
    {
        static::getContainer()->get(Filesystem::class)->remove($this->cacheDir);
    }

    #[DataProvider('loaderLifetimeProvider')]
    public function testRenderingSkipsATemplateRemovedByAnAppUpdate(bool $keepsLoadersAcrossRequests): void
    {
        $renderStorefrontBase = $this->createStorefrontBaseRenderer($keepsLoadersAcrossRequests);
        $untouchedAppId = $this->createApp('AppA', '2.0.0', templateLoadPriority: 1);
        $updatedAppId = $this->createApp('AppB', '1.0.0', templateLoadPriority: 2);
        $this->createBaseTemplateOverride($untouchedAppId, marker: 'AppA');
        $removedTemplateId = $this->createBaseTemplateOverride($updatedAppId, marker: 'AppB');
        // keeps AppB in the hierarchy after its base template is deleted
        $this->createTemplate($updatedAppId, 'storefront/frontend/index.html.twig', template: 'AppB index');

        static::assertSame('AppA/AppB/Base', $renderStorefrontBase());

        $this->appRepository->update([['id' => $updatedAppId, 'version' => '1.0.1']], Context::createDefaultContext());

        static::assertSame('AppA/AppB/Base', $renderStorefrontBase());

        $this->templateRepository->delete([['id' => $removedTemplateId]], Context::createDefaultContext());

        static::assertSame('AppA/Base', $renderStorefrontBase());
    }

    #[DataProvider('loaderLifetimeProvider')]
    public function testRenderingIncludesATemplateAddedByAnAppUpdate(bool $keepsLoadersAcrossRequests): void
    {
        $renderStorefrontBase = $this->createStorefrontBaseRenderer($keepsLoadersAcrossRequests);
        $untouchedAppId = $this->createApp('AppA', '2.0.0', templateLoadPriority: 1);
        $updatedAppId = $this->createApp('AppB', '1.0.0', templateLoadPriority: 2);
        $this->createBaseTemplateOverride($untouchedAppId, marker: 'AppA');
        // keeps AppB in the hierarchy before its base template is added
        $this->createTemplate($updatedAppId, 'storefront/frontend/index.html.twig', template: 'AppB index');

        $this->appRepository->update([['id' => $updatedAppId, 'version' => '1.1.0']], Context::createDefaultContext());

        static::assertSame('AppA/Base', $renderStorefrontBase());

        $this->createBaseTemplateOverride($updatedAppId, marker: 'AppB');

        static::assertSame('AppA/AppB/Base', $renderStorefrontBase());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function loaderLifetimeProvider(): iterable
    {
        yield 'PHP-FPM builds new loaders for every request' => [false];

        yield 'a long-running process keeps its loaders and resets them between requests' => [true];
    }

    /**
     * @return \Closure(): string
     */
    private function createStorefrontBaseRenderer(bool $keepsLoadersAcrossRequests): \Closure
    {
        if ($keepsLoadersAcrossRequests) {
            return $this->createLoaderStackRenderer();
        }

        return fn (): string => $this->createLoaderStackRenderer()();
    }

    /**
     * @return \Closure(): string
     */
    private function createLoaderStackRenderer(): \Closure
    {
        $connection = static::getContainer()->get(Connection::class);
        $kernel = static::createStub(Kernel::class);
        $kernel->method('getBundles')->willReturn([new BundleFixture('Storefront', __DIR__ . '/fixtures/Storefront/')]);

        $viewsDirectory = __DIR__ . '/fixtures/Storefront/Resources/views';
        $filesystemLoader = new FilesystemLoader($viewsDirectory);
        $filesystemLoader->addPath($viewsDirectory, 'Storefront');
        $entityTemplateLoader = new EntityTemplateLoader($connection, 'test');
        $activeAppsLoader = new ActiveAppsLoader($connection, static::getContainer()->get(AppLoader::class), $this->getKernel()->getProjectDir());

        $scopeDetector = new TemplateScopeDetector(new RequestStack());
        $currentNamespaceHierarchy = new CurrentNamespaceHierarchy(
            new NamespaceHierarchyBuilder([new BundleHierarchyBuilder($kernel, $connection)]),
            $scopeDetector,
            $activeAppsLoader,
            $entityTemplateLoader,
        );
        $hierarchyAwareLoader = new HierarchyAwareLoader(new ChainLoader([$entityTemplateLoader, $filesystemLoader]), $currentNamespaceHierarchy);
        $twig = new Environment($hierarchyAwareLoader, ['cache' => new FilesystemCache($this->cacheDir)]);
        $templateFinder = new TemplateFinder($twig, $hierarchyAwareLoader, $this->cacheDir, $currentNamespaceHierarchy, $scopeDetector);
        $twig->addExtension(new NodeExtension($templateFinder, $scopeDetector));

        return static function () use ($entityTemplateLoader, $activeAppsLoader, $templateFinder, $hierarchyAwareLoader, $twig): string {
            // the services `kernel.reset` resets between requests; Twig's ChainLoader has no reset
            $entityTemplateLoader->reset();
            $activeAppsLoader->reset();
            $templateFinder->reset();
            $hierarchyAwareLoader->reset();

            return $twig->render($templateFinder->find('@Storefront/storefront/frontend/base.html.twig'));
        };
    }

    private function createApp(string $name, string $version, int $templateLoadPriority): string
    {
        $appId = Uuid::randomHex();

        $this->appRepository->create([
            [
                'id' => $appId,
                'name' => $name,
                'path' => 'custom/apps/' . $name,
                'version' => $version,
                'label' => $name,
                'active' => true,
                'templateLoadPriority' => $templateLoadPriority,
                'integration' => [
                    'label' => $name,
                    'accessKey' => $name,
                    'secretAccessKey' => $name,
                ],
                'aclRole' => [
                    'name' => $name,
                ],
            ],
        ], Context::createDefaultContext());

        return $appId;
    }

    private function createBaseTemplateOverride(string $appId, string $marker): string
    {
        return $this->createTemplate(
            $appId,
            'storefront/frontend/base.html.twig',
            // unique per test, because Twig reuses a template class an earlier test declared for the same cache key
            '{# ' . Uuid::randomHex() . ' #}{% sw_extends \'@Storefront/storefront/frontend/base.html.twig\' %}{% block foo %}' . $marker . '/{{ parent() }}{% endblock %}',
        );
    }

    private function createTemplate(string $appId, string $path, string $template): string
    {
        $templateId = Uuid::randomHex();

        $this->templateRepository->create([
            [
                'id' => $templateId,
                'appId' => $appId,
                'path' => $path,
                'template' => $template,
                'hash' => Hasher::hash($template),
                'active' => true,
            ],
        ], Context::createDefaultContext());

        return $templateId;
    }
}
