<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Adapter\Twig\NamespaceHierarchy;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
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

/**
 * @internal
 */
#[Package('framework')]
class CurrentNamespaceHierarchyTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private CurrentNamespaceHierarchy $currentNamespaceHierarchy;

    private ActiveAppsLoader $activeAppsLoader;

    /**
     * @var EntityRepository<AppCollection>
     */
    private EntityRepository $appRepository;

    /**
     * @var EntityRepository<TemplateCollection>
     */
    private EntityRepository $templateRepository;

    private Context $context;

    protected function setUp(): void
    {
        $this->currentNamespaceHierarchy = static::getContainer()->get(CurrentNamespaceHierarchy::class);
        $this->activeAppsLoader = static::getContainer()->get(ActiveAppsLoader::class);
        $this->appRepository = static::getContainer()->get('app.repository');
        $this->templateRepository = static::getContainer()->get('app_template.repository');
        $this->context = Context::createDefaultContext();
    }

    public function testDeletingAnAppTemplateChangesTheCacheKeyAfterAnAppUpdate(): void
    {
        $appId = Uuid::randomHex();
        $removedTemplateId = Uuid::randomHex();
        $retainedTemplateId = Uuid::randomHex();
        $inactiveTemplateId = Uuid::randomHex();
        $this->appRepository->create([[
            'id' => $appId,
            'name' => 'SwagTemplateCacheKeyTest',
            'active' => true,
            'path' => 'custom/apps/swag-template-cache-key-test',
            'version' => '1.0.0',
            'label' => 'Template cache key test',
            'accessToken' => 'template-cache-key-test',
            'integration' => [
                'label' => 'Template cache key test',
                'accessKey' => 'template-cache-key-test',
                'secretAccessKey' => 'template-cache-key-test',
            ],
            'aclRole' => [
                'name' => 'SwagTemplateCacheKeyTest',
            ],
            'templates' => [
                [
                    'id' => $retainedTemplateId,
                    'path' => 'storefront/retained.html.twig',
                    'template' => 'retained',
                    'active' => true,
                ],
                [
                    'id' => $removedTemplateId,
                    'path' => 'storefront/removed.html.twig',
                    'template' => 'removed',
                    'active' => true,
                ],
                [
                    'id' => $inactiveTemplateId,
                    'path' => 'storefront/inactive.html.twig',
                    'template' => 'inactive',
                    'active' => false,
                ],
            ],
        ]], $this->context);

        $initialHierarchy = $this->currentNamespaceHierarchy->get();
        $versionOneCacheKey = $this->currentNamespaceHierarchy->getCacheKey();
        $versionOneCompileKey = $this->currentNamespaceHierarchy->getCompileKey();
        $initialTemplatePathsByAppName = $this->activeAppsLoader->getTemplatePathsByAppName();
        $initialActiveApps = $this->activeAppsLoader->getActiveApps();

        $this->appRepository->update([['id' => $appId, 'version' => '1.0.1']], $this->context);
        $this->activeAppsLoader->reset();
        $this->currentNamespaceHierarchy->reset();

        $newVersionCacheKey = $this->currentNamespaceHierarchy->getCacheKey();
        $newVersionCompileKey = $this->currentNamespaceHierarchy->getCompileKey();
        static::assertSame($initialHierarchy, $this->currentNamespaceHierarchy->get());
        static::assertNotSame($versionOneCacheKey, $newVersionCacheKey);
        static::assertNotSame($versionOneCompileKey, $newVersionCompileKey);

        $this->templateRepository->delete([['id' => $removedTemplateId]], $this->context);
        $this->activeAppsLoader->reset();
        $this->currentNamespaceHierarchy->reset();

        $remainingTemplateCacheKey = $this->currentNamespaceHierarchy->getCacheKey();
        $remainingTemplateCompileKey = $this->currentNamespaceHierarchy->getCompileKey();
        static::assertSame($initialHierarchy, $this->currentNamespaceHierarchy->get());
        static::assertNotSame($newVersionCacheKey, $remainingTemplateCacheKey);
        static::assertNotSame($newVersionCompileKey, $remainingTemplateCompileKey);

        static::assertCount(1, $initialTemplatePathsByAppName);
        static::assertSame([
            'storefront/removed.html.twig',
            'storefront/retained.html.twig',
        ], $initialTemplatePathsByAppName['SwagTemplateCacheKeyTest']);
        static::assertSame([[
            'name' => 'SwagTemplateCacheKeyTest',
            'path' => 'custom/apps/swag-template-cache-key-test',
            'author' => null,
            'selfManaged' => false,
            'version' => '1.0.0',
        ]], $initialActiveApps);

        $this->templateRepository->update([['id' => $inactiveTemplateId, 'active' => true]], $this->context);
        $this->activeAppsLoader->reset();
        $this->currentNamespaceHierarchy->reset();

        $activatedTemplateCacheKey = $this->currentNamespaceHierarchy->getCacheKey();
        static::assertNotSame($remainingTemplateCacheKey, $activatedTemplateCacheKey);

        $this->templateRepository->update([['id' => $inactiveTemplateId, 'active' => false]], $this->context);
        $this->activeAppsLoader->reset();
        $this->currentNamespaceHierarchy->reset();

        static::assertSame($remainingTemplateCacheKey, $this->currentNamespaceHierarchy->getCacheKey());

        $this->templateRepository->update([[
            'id' => $retainedTemplateId,
            'template' => 'changed content',
            'hash' => Hasher::hash('changed content'),
        ]], $this->context);
        $this->activeAppsLoader->reset();
        $this->currentNamespaceHierarchy->reset();

        static::assertSame($remainingTemplateCacheKey, $this->currentNamespaceHierarchy->getCacheKey());
        static::assertSame($remainingTemplateCompileKey, $this->currentNamespaceHierarchy->getCompileKey());

        $this->templateRepository->delete([
            ['id' => $retainedTemplateId],
            ['id' => $inactiveTemplateId],
        ], $this->context);
        $this->activeAppsLoader->reset();

        static::assertArrayNotHasKey('SwagTemplateCacheKeyTest', $this->activeAppsLoader->getTemplatePathsByAppName());
    }
}
