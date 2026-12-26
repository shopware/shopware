<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\EntityTemplateLoader;
use Shopware\Core\Framework\Adapter\Twig\HierarchyAwareLoader;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\NamespaceHierarchyBuilder;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\App\ActiveAppsLoader;
use Shopware\Core\Framework\Log\Package;
use Symfony\Bundle\MonologBundle\DependencyInjection\MonologExtension;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @internal
 */
#[Package('framework')]
#[CoversNothing]
class TwigServiceConfigTest extends TestCase
{
    private ContainerBuilder $container;

    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
        $this->container->registerExtension(new MonologExtension());
        $loader = new PhpFileLoader($this->container, new FileLocator());
        $loader->load(__DIR__ . '/../../../../../src/Core/Framework/DependencyInjection/services.php');
    }

    public function testCurrentNamespaceHierarchyIsResetBetweenRequests(): void
    {
        static::assertSame(
            [['method' => 'reset']],
            $this->container->getDefinition(CurrentNamespaceHierarchy::class)->getTag('kernel.reset'),
        );
    }

    public function testCurrentNamespaceHierarchyGetsTheEntityTemplateLoader(): void
    {
        static::assertEquals(
            [
                new Reference(NamespaceHierarchyBuilder::class),
                new Reference(TemplateScopeDetector::class),
                new Reference(ActiveAppsLoader::class),
                new Reference(EntityTemplateLoader::class),
            ],
            $this->container->getDefinition(CurrentNamespaceHierarchy::class)->getArguments(),
        );
    }

    public function testTwigLoaderIsDecoratedWithTheHierarchyAwareLoader(): void
    {
        $decorator = $this->container->getDefinition(HierarchyAwareLoader::class);

        static::assertSame(['twig.loader', null, 0], $decorator->getDecoratedService());
        static::assertEquals(
            [
                new Reference(HierarchyAwareLoader::class . '.inner'),
                new Reference(CurrentNamespaceHierarchy::class),
                new ServiceClosureArgument(new Reference('twig')),
            ],
            $decorator->getArguments(),
        );
    }

    public function testHierarchyAwareLoaderIsResetBetweenRequests(): void
    {
        static::assertSame(
            [['method' => 'reset']],
            $this->container->getDefinition(HierarchyAwareLoader::class)->getTag('kernel.reset'),
        );
    }
}
