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
        if (\array_key_exists($root . '.internal', $row)) {
            $entity->internal = (bool) $row[$root . '.internal'];
        }
        if (\array_key_exists($root . '.displayAsGroup', $row)) {
            $entity->displayAsGroup = (bool) $row[$root . '.displayAsGroup'];
        }
        if (isset($row[$root . '.createdAt'])) {
            $entity->createdAt = new \DateTimeImmutable($row[$root . '.createdAt']);
        }
        if (isset($row[$root . '.updatedAt'])) {
            $entity->updatedAt = new \DateTimeImmutable($row[$root . '.updatedAt']);
        }

        $extensionFields = $definition->getExtensionFields();
        if (static::class === self::class && $entity::class === ProductStreamEntity::class && $extensionFields === []) {
            $this->translateWithoutCustomFields($definition, $entity, $row, $root, $context, $definition->getTranslatedFields(), ['customFields' => true]);
        } else {
            $this->translate($definition, $entity, $row, $root, $context, $definition->getTranslatedFields());
        }
        $this->hydrateFields($definition, $entity, $root, $row, $context, $extensionFields);
        $this->customFields($definition, $row, $root, $entity, $definition->getField('customFields'), $context);

        return $entity;
    }
}
