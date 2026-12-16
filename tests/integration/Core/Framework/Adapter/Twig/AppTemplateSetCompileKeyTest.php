<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Adapter\Twig;

use Doctrine\DBAL\Connection;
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
use Twig\Cache\FilesystemCache;
use Twig\Environment;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

/**
 * @internal
 */
#[Package('framework')]
class AppTemplateSetCompileKeyTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const BASE_TEMPLATE = '@Storefront/storefront/frontend/base.html.twig';

    private const OVERRIDING_TEMPLATE_PATH = 'storefront/frontend/base.html.twig';

    /**
     * @var EntityRepository<AppCollection>
     */
    private EntityRepository $appRepository;

    /**
     * @var EntityRepository<TemplateCollection>
     */
    private EntityRepository $templateRepository;

    private Context $context;

    private string $cacheDir;

    private string $overridingAppId;

    private string $overridingAppTemplateId;

    protected function setUp(): void
    {
        $appRepository = static::getContainer()->get('app.repository');
        static::assertInstanceOf(EntityRepository::class, $appRepository);
        $this->appRepository = $appRepository;

        $templateRepository = static::getContainer()->get('app_template.repository');
        static::assertInstanceOf(EntityRepository::class, $templateRepository);
        $this->templateRepository = $templateRepository;

        $this->context = Context::createDefaultContext();
        $this->cacheDir = $this->getKernel()->getCacheDir() . '/twig_app_template_set_' . Uuid::randomHex();
        $this->overridingAppId = Uuid::randomHex();
        $this->overridingAppTemplateId = Uuid::randomHex();
    }

    protected function tearDown(): void
    {
        static::getContainer()->get(Filesystem::class)->remove($this->cacheDir);
    }

    public function testRendersWithoutTheRemovedTemplateAfterTheAppVersionChanged(): void
    {
        $this->createAppsExtendingTheBaseTemplate();

        static::assertSame('Base/SecondApp/FirstApp', $this->renderBaseTemplateInNewRequest());

        $this->appRepository->update([['id' => $this->overridingAppId, 'version' => '2.0.0']], $this->context);

        static::assertSame('Base/SecondApp/FirstApp', $this->renderBaseTemplateInNewRequest());

        $this->templateRepository->delete([['id' => $this->overridingAppTemplateId]], $this->context);

        static::assertSame(
            'Base/FirstApp',
            $this->renderBaseTemplateInNewRequest(),
            'The compiled template of the first app must not keep extending the template the second app no longer ships'
        );
    }

    public function testRendersWithoutTheRemovedTemplateWhenTheAppVersionStaysTheSame(): void
    {
        $this->createAppsExtendingTheBaseTemplate();

        static::assertSame('Base/SecondApp/FirstApp', $this->renderBaseTemplateInNewRequest());

        $this->templateRepository->delete([['id' => $this->overridingAppTemplateId]], $this->context);

        static::assertSame(
            'Base/FirstApp',
            $this->renderBaseTemplateInNewRequest(),
            'The compiled template of the first app must not keep extending the template the second app no longer ships'
        );
    }

    private function createAppsExtendingTheBaseTemplate(): void
    {
        $this->appRepository->create([
            $this->buildApp(
                id: Uuid::randomHex(),
                name: 'FirstApp',
                templateLoadPriority: 1,
                templates: [
                    [
                        'path' => self::OVERRIDING_TEMPLATE_PATH,
                        'template' => '{% sw_extends \'storefront/frontend/base.html.twig\' %}{% block foo %}{{ parent() }}/FirstApp{% endblock %}',
                    ],
                ],
            ),
            $this->buildApp(
                id: $this->overridingAppId,
                name: 'SecondApp',
                templateLoadPriority: 2,
                templates: [
                    [
                        'id' => $this->overridingAppTemplateId,
                        'path' => self::OVERRIDING_TEMPLATE_PATH,
                        'template' => '{% sw_extends \'storefront/frontend/base.html.twig\' %}{% block foo %}{{ parent() }}/SecondApp{% endblock %}',
                    ],
                    [
                        'path' => 'storefront/frontend/second_app_only.html.twig',
                        'template' => 'SecondAppOnly',
                    ],
                ],
            ),
        ], $this->context);
    }

    /**
     * @param list<array{id?: string, path: string, template: string}> $templates
     *
     * @return array<string, mixed>
     */
    private function buildApp(string $id, string $name, int $templateLoadPriority, array $templates): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'active' => true,
            'path' => __DIR__ . '/../../../Content/App/Manifest/_fixtures/test',
            'version' => '1.0.0',
            'label' => $name,
            'accessToken' => 'test',
            'templateLoadPriority' => $templateLoadPriority,
            'integration' => [
                'label' => $name,
                'accessKey' => Uuid::randomHex(),
                'secretAccessKey' => 'test',
            ],
            'aclRole' => [
                'name' => $name,
            ],
            'templates' => array_map(
                static fn (array $template): array => $template + ['active' => true, 'hash' => Hasher::hash($template['template'])],
                $templates,
            ),
        ];
    }

    private function renderBaseTemplateInNewRequest(): string
    {
        $entityTemplateLoader = static::getContainer()->get(EntityTemplateLoader::class);
        $entityTemplateLoader->reset();

        $activeAppsLoader = static::getContainer()->get(ActiveAppsLoader::class);
        $activeAppsLoader->reset();

        $storefrontViews = __DIR__ . '/fixtures/Storefront/Resources/views';
        $filesystemLoader = new FilesystemLoader($storefrontViews);
        $filesystemLoader->addPath($storefrontViews, 'Storefront');

        $scopeDetector = static::createStub(TemplateScopeDetector::class);
        $scopeDetector->method('getScopes')
            ->willReturn([TemplateScopeDetector::DEFAULT_SCOPE]);

        $kernel = static::createStub(Kernel::class);
        $kernel->method('getBundles')
            ->willReturn([new BundleFixture('Storefront', __DIR__ . '/fixtures/Storefront/')]);

        $currentNamespaceHierarchy = new CurrentNamespaceHierarchy(
            new NamespaceHierarchyBuilder([
                new BundleHierarchyBuilder($kernel, static::getContainer()->get(Connection::class)),
            ]),
            $scopeDetector,
            $activeAppsLoader,
            $entityTemplateLoader,
        );

        $loader = new HierarchyAwareLoader(new ChainLoader([$filesystemLoader, $entityTemplateLoader]), $currentNamespaceHierarchy);
        $twig = new Environment($loader, ['cache' => new FilesystemCache($this->cacheDir)]);
        $templateFinder = new TemplateFinder($twig, $loader, $this->cacheDir, $currentNamespaceHierarchy, $scopeDetector);
        $twig->addExtension(new NodeExtension($templateFinder, $scopeDetector));

        $templatePath = $templateFinder->find(self::BASE_TEMPLATE);

        return $twig->loadTemplate($twig->getTemplateClass($templatePath), $templatePath)->render([]);
    }
}
