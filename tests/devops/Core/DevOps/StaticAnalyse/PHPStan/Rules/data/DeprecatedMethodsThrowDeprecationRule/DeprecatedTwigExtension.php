<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\MyFakeNamespace;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * @deprecated tag:v6.8.0 - Will be removed
 */
class DeprecatedTwigExtension extends AbstractExtension
{
    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('sw_breadcrumb_full', static fn (): null => null),
            new TwigFunction('missing_function', static fn (): null => null),
        ];
    }
}
