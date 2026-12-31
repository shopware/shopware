<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Validation\Fixtures;

use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\RestrictDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * Test fixture with a restricted one-to-many association.
 * Used to test the foreign-key OnDelete behaviour validation.
 */
#[Package('framework')]
class DefinitionWithRestrictedAssociationStub extends DefinitionStub
{
    protected function defineFields(): FieldCollection
    {
        $fields = parent::defineFields();

        $fields->add(
            (new FkField('parent_id', 'parentId', self::class))->addFlags(new Required())
        );
        $fields->add(
            (new OneToManyAssociationField('children', self::class, 'parent_id'))->addFlags(new RestrictDelete())
        );

        return $fields;
    }
}
