<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent;
use Shopware\Core\Content\Cookie\Struct\CookieGroupCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\Storefront\DependencyInjection\LegacyCookieProviderBridgePass;
use Shopware\Storefront\Framework\Cookie\AppCookieProvider;
use Shopware\Storefront\Framework\Cookie\CookieProvider;
use Shopware\Storefront\Framework\Cookie\CookieProviderInterface;
use Shopware\Storefront\Framework\Cookie\LegacyCookieProviderBridge;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(LegacyCookieProviderBridgePass::class)]
class LegacyCookieProviderBridgePassTest extends TestCase
{
    public function testNothingIsReportedAndTheBridgeIsKeptWithoutThirdPartyDecorators(): void
    {
        $container = $this->createContainer();

        static::assertSame([], $this->collectDeprecations(static fn () => (new LegacyCookieProviderBridgePass())->process($container)));
        static::assertTrue($container->hasDefinition(LegacyCookieProviderBridge::class));
    }

    public function testNothingIsReportedWhenTheBridgeIsAlreadyRemoved(): void
    {
        $container = $this->createContainer();
        $container->removeDefinition(LegacyCookieProviderBridge::class);
        $container->register('extension.cookie_provider', 'Extension\CookieProvider')
            ->setDecoratedService(CookieProviderInterface::class);

        static::assertSame([], $this->collectDeprecations(static fn () => (new LegacyCookieProviderBridgePass())->process($container)));
        static::assertFalse($container->hasDefinition(LegacyCookieProviderBridge::class));
    }

    #[IgnoreDeprecations]
    public function testBridgeIsKeptAndDecoratorReportedAsDeprecation(): void
    {
        $container = $this->createContainer();
        $container->register('extension.cookie_provider', 'Extension\CookieProvider')
            ->setDecoratedService(CookieProviderInterface::class);

        $this->expectUserDeprecationMessageMatches('/The service "extension\.cookie_provider" \(Extension\\\\CookieProvider\) decorates or replaces/');

        (new LegacyCookieProviderBridgePass())->process($container);

        static::assertTrue($container->hasDefinition(LegacyCookieProviderBridge::class));
    }

    #[IgnoreDeprecations]
    public function testReplacedProviderIsReportedAsDeprecation(): void
    {
        $container = $this->createContainer();
        $container->getDefinition(CookieProviderInterface::class)->setClass('Extension\CookieProvider');

        $this->expectUserDeprecationMessageMatches('/The service "' . preg_quote(CookieProviderInterface::class, '/') . '" \(Extension\\\\CookieProvider\)/');

        (new LegacyCookieProviderBridgePass())->process($container);

        static::assertTrue($container->hasDefinition(LegacyCookieProviderBridge::class));
    }

    #[IgnoreDeprecations]
    public function testProviderReplacedByAnAliasIsReportedAsDeprecation(): void
    {
        $container = $this->createContainer();
        $container->register('extension.cookie_provider', 'Extension\CookieProvider');
        $container->setAlias(CookieProviderInterface::class, 'extension.cookie_provider');

        $this->expectUserDeprecationMessageMatches('/The service "' . preg_quote(CookieProviderInterface::class, '/') . '" \(Extension\\\\CookieProvider\)/');

        (new LegacyCookieProviderBridgePass())->process($container);

        static::assertTrue($container->hasDefinition(LegacyCookieProviderBridge::class));
    }

    #[IgnoreDeprecations]
    public function testDecoratorOfAppCookieProviderIsReportedAsDeprecation(): void
    {
        $container = $this->createContainer();
        $container->register('extension.cookie_provider', 'Extension\CookieProvider')
            ->setDecoratedService(AppCookieProvider::class);

        $this->expectUserDeprecationMessageMatches('/The service "extension\.cookie_provider" \(Extension\\\\CookieProvider\) decorates or replaces/');

        (new LegacyCookieProviderBridgePass())->process($container);

        static::assertTrue($container->hasDefinition(LegacyCookieProviderBridge::class));
    }

    #[IgnoreDeprecations]
    public function testTransitiveDecoratorRegisteredBeforeTargetIsReportedAsDeprecation(): void
    {
        $container = $this->createContainer();
        $container->register('extension.outer_cookie_provider', 'Extension\OuterCookieProvider')
            ->setDecoratedService('extension.inner_cookie_provider');
        $container->register('extension.inner_cookie_provider', 'Extension\InnerCookieProvider')
            ->setDecoratedService(AppCookieProvider::class);

        $this->expectUserDeprecationMessageMatches('/The service "extension\.outer_cookie_provider" \(Extension\\\\OuterCookieProvider\) decorates or replaces/');

        (new LegacyCookieProviderBridgePass())->process($container);

        static::assertTrue($container->hasDefinition(LegacyCookieProviderBridge::class));
    }

    public function testDecoratorOfTheInnerAppCookieProviderIsAppliedAlthoughItIsNotReported(): void
    {
        $container = new ContainerBuilder();
        $container->register(CookieProviderInterface::class, CookieProvider::class)->addArgument([]);
        $container->register(AppCookieProvider::class, AppCookieProvider::class)
            ->setDecoratedService(CookieProviderInterface::class)
            ->addArgument(new Reference('.inner'));
        // Decorating the renamed inner service is only resolved after this pass ran, so the pass cannot report it
        $container->register(InnerAppCookieProviderDecoratorForTesting::class, InnerAppCookieProviderDecoratorForTesting::class)
            ->setDecoratedService(AppCookieProvider::class . '.inner')
            ->addArgument(new Reference('.inner'));
        $container->register(SystemConfigService::class, StaticSystemConfigService::class);
        $container->register(LegacyCookieProviderBridge::class, LegacyCookieProviderBridge::class)
            ->setPublic(true)
            ->setArguments([new Reference(CookieProviderInterface::class), new Reference(SystemConfigService::class)]);
        $container->addCompilerPass(new LegacyCookieProviderBridgePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -100);

        static::assertSame([], $this->collectDeprecations(static fn () => $container->compile()));

        $bridge = $container->get(LegacyCookieProviderBridge::class);
        static::assertInstanceOf(LegacyCookieProviderBridge::class, $bridge);
        $event = new CookieGroupCollectEvent(new CookieGroupCollection(), new Request(), Generator::generateSalesChannelContext());
        $bridge($event);

        static::assertNotNull($event->cookieGroupCollection->get('extension.group')?->getEntries()?->get('extension-cookie'));
    }

    /**
     * @return list<string>
     */
    private function collectDeprecations(\Closure $closure): array
    {
        $deprecations = [];
        set_error_handler(static function (int $errno, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            $closure();
        } finally {
            restore_error_handler();
        }

        return $deprecations;
    }

    private function createContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(CookieProviderInterface::class, CookieProvider::class);
        $container->register(AppCookieProvider::class, AppCookieProvider::class)
            ->setDecoratedService(CookieProviderInterface::class)
            ->addArgument(new Reference('.inner'));
        $container->setDefinition(
            LegacyCookieProviderBridge::class,
            (new Definition(LegacyCookieProviderBridge::class))->addArgument(new Reference(CookieProviderInterface::class)),
        );

        return $container;
    }
}

/**
 * @internal
 */
class InnerAppCookieProviderDecoratorForTesting implements CookieProviderInterface
{
    public function __construct(private readonly CookieProviderInterface $inner)
    {
    }

    public function getCookieGroups(): array
    {
        $groups = $this->inner->getCookieGroups();
        $groups[] = ['snippet_name' => 'extension.group', 'entries' => [['cookie' => 'extension-cookie']]];

        return $groups;
    }
}
