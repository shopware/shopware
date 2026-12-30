<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cookie\DependencyInjection;

use Shopware\Core\Content\Cookie\Xml\CookieXmlReader;
use Shopware\Core\Content\Cookie\Xml\XmlCookieCollectListener;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Reads the `Resources/config/cookies.xml` of all active bundles, so no XML is parsed at runtime.
 *
 * @internal
 */
#[Package('discovery')]
class CookieXmlCompilerPass implements CompilerPassInterface
{
    private const COOKIES_FILE = '/Resources/config/cookies.xml';

    public function process(ContainerBuilder $container): void
    {
        $reader = new CookieXmlReader();
        $cookies = [];

        foreach ($container->getParameter('kernel.bundles_metadata') as $bundle) {
            $file = $bundle['path'] . self::COOKIES_FILE;

            // also tracks the file, so the dev container is rebuilt when it is added, changed or removed
            if ($container->fileExists($file)) {
                $cookies = [...$cookies, ...$reader->read($file)];
            }
        }

        $container->getDefinition(XmlCookieCollectListener::class)
            // a "%" in a cookie value is not a container parameter
            ->setArgument('$cookies', $container->getParameterBag()->escapeValue($cookies));
    }
}
