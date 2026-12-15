<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type;

use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\Log\Package;
use Twig\Extension\AbstractExtension;
use Twig\TwigTest;

/**
 * Lets a template ask whether a component names a registered element type, `component is content_element_type`, so
 * the preview can show an element of an unknown type as an error state instead of failing to render it.
 *
 * @internal
 */
#[Package('framework')]
final class ElementTypeTwigExtension extends AbstractExtension
{
    public function __construct(private readonly AbstractContentSystemElementTypeRegistry $types)
    {
    }

    public function getTests(): array
    {
        return [
            new TwigTest('content_element_type', $this->types->has(...)),
        ];
    }
}
