<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem;

use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\Log\Package;

#[Package('framework')]
final readonly class RenderableLayout
{
    /**
     * @param list<StoredElement> $elements
     * @param list<string> $rootAssociations the associations the page entity is loaded with
     */
    private function __construct(
        public LayoutReference $reference,
        public array $elements,
        public array $rootAssociations,
    ) {
    }

    /**
     * @param list<StoredElement> $elements
     * @param list<string> $rootAssociations
     */
    public static function create(LayoutReference $reference, array $elements, array $rootAssociations): self
    {
        return new self($reference, $elements, $rootAssociations);
    }

    public static function fromEntity(ContentLayoutEntity $entity): self
    {
        return self::create(
            LayoutReference::fromEntity($entity),
            $entity->getLayout(),
            $entity->getRootAssociations(),
        );
    }
}
