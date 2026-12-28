<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\MyFakeNamespace;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * @deprecated tag:v6.9.0 - Will be removed
 */
class WrongVersionTwigExtension extends AbstractExtension
{
    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [new TwigFunction('sw_breadcrumb_full', static fn (): null => null)];
    }
}
