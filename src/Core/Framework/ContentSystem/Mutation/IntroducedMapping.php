<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mutation;

use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\Log\Package;

/**
 * A whole-field mapping a mutation set on a property, by `map-property` or by default mapping seeding, whose root
 * associations {@see MutationPipeline} adds to the layout's list.
 *
 * @internal
 */
#[Package('framework')]
final readonly class IntroducedMapping
{
    public function __construct(
        public string $elementId,
        public string $component,
        public string $propertyKey,
        public MappingSourceReference $source,
    ) {
    }
}
