<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Field;

use Shopware\Core\Framework\DataAbstractionLayer\Field\ListField;
use Shopware\Core\Framework\Log\Package;

/**
 * The `content_layout` root associations column's field: a list of association paths. It has its own serializer,
 * because the inherited list serializer constrains only the type, which admits a missing value that the
 * non-nullable column would then reject as a database error instead of a constraint violation.
 *
 * @internal
 */
#[Package('framework')]
class RootAssociationListField extends ListField
{
    public function __construct(
        string $storageName,
        string $propertyName
    ) {
        parent::__construct($storageName, $propertyName, null);
    }

    protected function getSerializerClass(): string
    {
        return RootAssociationListFieldSerializer::class;
    }
}
