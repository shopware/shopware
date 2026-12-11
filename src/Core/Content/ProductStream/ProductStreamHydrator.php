<?php declare(strict_types=1);

namespace Shopware\Core\Content\ProductStream;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityHydrator;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

#[Package('inventory')]
class ProductStreamHydrator extends EntityHydrator
{
    protected function assign(EntityDefinition $definition, Entity $entity, string $root, array $row, Context $context): Entity
    {
        if (isset($row[$root . '.id'])) {
            $entity->id = Uuid::fromBytesToHex($row[$root . '.id']);
        }
        if (\array_key_exists($root . '.apiFilter', $row)) {
            $entity->apiFilter = $definition->decode('apiFilter', self::value($row, $root, 'apiFilter'));
        }
        if (isset($row[$root . '.invalid'])) {
            $entity->invalid = (bool) $row[$root . '.invalid'];
        }
        if (isset($row[$root . '.internal'])) {
            $entity->internal = (bool) $row[$root . '.internal'];
        }
        if (isset($row[$root . '.displayAsGroup'])) {
            $entity->displayAsGroup = (bool) $row[$root . '.displayAsGroup'];
        }
        if (isset($row[$root . '.createdAt'])) {
            $entity->createdAt = new \DateTimeImmutable($row[$root . '.createdAt']);
        }
        if (isset($row[$root . '.updatedAt'])) {
            $entity->updatedAt = new \DateTimeImmutable($row[$root . '.updatedAt']);
        }

        $this->hydrateTranslationsAndExtensions($definition, $entity, $root, $row, $context, ['customFields' => true]);
        $this->manyToMany($row, $root, $entity, $definition->getField('products'));

        return $entity;
    }
}
