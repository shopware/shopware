<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer;

use Shopware\Core\Framework\Log\Package;

#[Package('framework')]
abstract class MappingEntityDefinition extends EntityDefinition
{
    public function getCollectionClass(): string
    {
        throw DataAbstractionLayerException::mappingEntityHasNoClasses($this->getEntityName());
    }

    public function getEntityClass(): string
    {
        throw DataAbstractionLayerException::mappingEntityHasNoClasses($this->getEntityName());
    }

    protected function getBaseFields(): array
    {
        return [];
    }

    protected function defaultFields(): array
    {
        return [];
    }
}
