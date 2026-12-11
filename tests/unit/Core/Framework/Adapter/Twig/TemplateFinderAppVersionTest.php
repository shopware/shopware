<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\ConfigurableFilesystemCache;
use Shopware\Core\Framework\Adapter\Twig\HierarchyAwareLoader;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\NamespaceHierarchyBuilder;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\App\ActiveAppsLoader;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Cache\FilesystemCache;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TemplateFinder::class)]
class TemplateFinderAppVersionTest extends TestCase
{
    public function testAppUpdateChangesTheCompiledTemplateCacheKeyWithoutChangingTheHierarchy(): void
    {
        $hierarchy = static::createStub(NamespaceHierarchyBuilder::class);
        $hierarchy->method('buildHierarchy')->willReturn(['MyApp' => 0, 'Framework' => -1]);
        $app = ['name' => 'MyApp', 'path' => '', 'author' => null, 'selfManaged' => false, 'version' => '1.0.0'];
        $unrelatedApp = [...$app, 'name' => 'UnrelatedApp'];
        $apps = static::createStub(ActiveAppsLoader::class);
        $apps->method('getActiveApps')->willReturnOnConsecutiveCalls(
            [$app, $unrelatedApp],
            [[...$unrelatedApp, 'version' => '2.0.0'], $app],
            [[...$app, 'version' => '1.1.0'], $unrelatedApp],
        );
        $scopeDetector = new TemplateScopeDetector(new RequestStack());
        $currentHierarchy = new CurrentNamespaceHierarchy($hierarchy, $scopeDetector, $apps);
        $loader = new HierarchyAwareLoader(new ArrayLoader(['@Framework/base.html.twig' => 'base']), $currentHierarchy);
        $twig = new Environment($loader, ['cache' => new FilesystemCache('/tmp/template-app-version-test')]);
        $finder = new TemplateFinder($twig, $loader, '/tmp/template-app-version-test', $currentHierarchy, $scopeDetector);

        static::assertSame('@Framework/base.html.twig', $finder->find('@Framework/base.html.twig'));
        $cache = $twig->getCache(false);
        static::assertInstanceOf(ConfigurableFilesystemCache::class, $cache);
        $before = $cache->generateKey('@Framework/base.html.twig', 'CompiledTemplate');
        $classBefore = $twig->getTemplateClass('@Framework/base.html.twig');

        $finder->reset();
        static::assertSame('@Framework/base.html.twig', $finder->find('@Framework/base.html.twig'));
        $cache = $twig->getCache(false);
        static::assertInstanceOf(ConfigurableFilesystemCache::class, $cache);
        static::assertSame($before, $cache->generateKey('@Framework/base.html.twig', 'CompiledTemplate'));
        static::assertSame($classBefore, $twig->getTemplateClass('@Framework/base.html.twig'));

        $finder->reset();
        static::assertSame('@Framework/base.html.twig', $finder->find('@Framework/base.html.twig'));
        $cache = $twig->getCache(false);
        static::assertInstanceOf(ConfigurableFilesystemCache::class, $cache);
        static::assertNotSame($before, $cache->generateKey('@Framework/base.html.twig', 'CompiledTemplate'));
        static::assertNotSame($classBefore, $twig->getTemplateClass('@Framework/base.html.twig'));
    }
}
