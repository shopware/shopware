<?php declare(strict_types=1);

namespace Shopware\Core\Content\Property\Aggregate\PropertyGroupOption;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityHydrator;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

#[Package('inventory')]
class PropertyGroupOptionHydrator extends EntityHydrator
{
    protected function assign(EntityDefinition $definition, Entity $entity, string $root, array $row, Context $context): Entity
    {
        if (isset($row[$root . '.id'])) {
            $entity->id = Uuid::fromBytesToHex($row[$root . '.id']);
        }
        if (isset($row[$root . '.groupId'])) {
            $entity->groupId = Uuid::fromBytesToHex($row[$root . '.groupId']);
        }
        if (isset($row[$root . '.colorHexCode'])) {
            $entity->colorHexCode = $row[$root . '.colorHexCode'];
        }
        if (isset($row[$root . '.mediaId'])) {
            $entity->mediaId = Uuid::fromBytesToHex($row[$root . '.mediaId']);
        }
        if (isset($row[$root . '.createdAt'])) {
            $entity->createdAt = new \DateTimeImmutable($row[$root . '.createdAt']);
        }
        if (isset($row[$root . '.updatedAt'])) {
            $entity->updatedAt = new \DateTimeImmutable($row[$root . '.updatedAt']);
        }
        $entity->media = $this->manyToOne($row, $root, $definition->getField('media'), $context);
        $entity->group = $this->manyToOne($row, $root, $definition->getField('group'), $context);

        $extensionFields = $definition->getExtensionFields();
        if (static::class === self::class && $entity::class === PropertyGroupOptionEntity::class && $extensionFields === []) {
            $this->translateWithoutCustomFields($definition, $entity, $row, $root, $context, $definition->getTranslatedFields(), ['customFields' => true]);
        } else {
            $this->translate($definition, $entity, $row, $root, $context, $definition->getTranslatedFields());
        }
        $this->hydrateFields($definition, $entity, $root, $row, $context, $extensionFields);
        $this->customFields($definition, $row, $root, $entity, $definition->getField('customFields'), $context);
        $this->manyToMany($row, $root, $entity, $definition->getField('productProperties'));
        $this->manyToMany($row, $root, $entity, $definition->getField('productOptions'));

        return $entity;
    }
}
