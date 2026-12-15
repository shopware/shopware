<?php declare(strict_types=1);

namespace Shopware\Storefront\Framework\Twig;

use Shopware\Core\Framework\Adapter\Twig\TemplateFinderInterface;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Framework\Twig\NodeVisitor\IconOptimizerNodeVisitor;
use Shopware\Storefront\Framework\Twig\TokenParser\IconTokenParser;
use Twig\Extension\AbstractExtension;
use Twig\NodeVisitor\NodeVisitorInterface;

#[Package('discovery')]
class IconExtension extends AbstractExtension
{
    private const TWIG_COMPILE_TIME_OPTIMIZATION = 'TWIG_COMPILE_TIME_OPTIMIZATION';

    /**
     * @internal
     */
    public function __construct(
        private readonly ?TemplateFinderInterface $templateFinder = null,
    ) {
    }

    /**
     * @return list<IconTokenParser>
     */
    public function getTokenParsers(): array
    {
        return [
            new IconTokenParser(),
        ];
    }

    /**
     * @return list<NodeVisitorInterface>
     */
    public function getNodeVisitors(): array
    {
        if ($this->templateFinder === null || !Feature::isActive(self::TWIG_COMPILE_TIME_OPTIMIZATION)) {
            return [];
        }

        return [
            new IconOptimizerNodeVisitor($this->templateFinder),
        ];
    }
}
