<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cookie\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cookie\DependencyInjection\CookieXmlCompilerPass;
use Shopware\Core\Content\Cookie\Service\CookieProvider;
use Shopware\Core\Content\Cookie\Xml\XmlCookieCollectListener;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CookieXmlCompilerPass::class)]
class CookieXmlCompilerPassTest extends TestCase
{
    public function testPassesTheCookiesOfAllBundlesToTheListener(): void
    {
        $container = new ContainerBuilder();
        $container->register(XmlCookieCollectListener::class);
        $container->setParameter('kernel.bundles_metadata', [
            'BundleWithoutCookies' => ['path' => __DIR__ . '/_fixtures/BundleWithoutCookies', 'namespace' => 'BundleWithoutCookies'],
            'BundleWithCookies' => ['path' => __DIR__ . '/_fixtures/BundleWithCookies', 'namespace' => 'BundleWithCookies'],
        ]);

        (new CookieXmlCompilerPass())->process($container);

        $cookies = $container->getDefinition(XmlCookieCollectListener::class)->getArgument('$cookies');

        static::assertSame([
            [
                'snippet_name' => CookieProvider::SNIPPET_NAME_COOKIE_GROUP_MARKETING,
                'entries' => [
                    [
                        'snippet_name' => 'myPlugin.cookie',
                        'cookie' => 'my-cookie',
                        'value' => '100%value%',
                    ],
                ],
            ],
        ], $container->getParameterBag()->unescapeValue($container->getParameterBag()->resolveValue($cookies)));
    }
}
