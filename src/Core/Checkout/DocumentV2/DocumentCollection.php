<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\DocumentV2;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Deprecation\BCChange\ClassMoved;
use Shopware\Core\Framework\Log\Package;

/**
 * @extends EntityCollection<DocumentEntity>
 */
#[Package('after-sales')]
#[ClassMoved(version: 'v6.9.0', previousClassName: 'Shopware\Core\Checkout\Document\DocumentCollection')]
class DocumentCollection extends EntityCollection
{
    public function sortByCreationDateDescending(): self
    {
        $this->sort(static fn (DocumentEntity $a, DocumentEntity $b): int => $b->getCreatedAt() <=> $a->getCreatedAt());

        return $this;
    }

    public function getApiAlias(): string
    {
        return 'document_collection';
    }

    protected function getExpectedClass(): string
    {
        return DocumentEntity::class;
    }
}
