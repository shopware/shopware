<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\_fixtures;

use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\StringFieldSerializer;

/**
 * @internal
 */
class NonStorageAwareField extends Field
{
    protected function getSerializerClass(): string
    {
        return StringFieldSerializer::class;
    }
}
