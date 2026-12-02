<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

use Shopware\Core\Framework\Log\Package;
use Twig\Loader\LoaderInterface;

/**
 * The Twig environment of Symfony's `debug:twig` command, which only lists template paths of a concrete chain loader.
 *
 * @internal
 */
#[Package('framework')]
class DebugTwigEnvironment extends TwigEnvironment
{
    public function getLoader(): LoaderInterface
    {
        $loader = parent::getLoader();

        return $loader instanceof HierarchyAwareLoader ? $loader->getInnerLoader() : $loader;
    }
}
