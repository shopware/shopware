<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Field;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\AbstractFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The content_layout `root_associations` column's field serializer. A missing or null list and a list that is not
 * of association paths are constraint violations of the field; an entry violation points at
 * `/rootAssociations/{index}`. Both storage directions go through {@see StoredTreeCodec}, so the column and a
 * revision store the list in the same bytes.
 *
 * @internal
 */
#[Package('framework')]
class RootAssociationListFieldSerializer extends AbstractFieldSerializer
{
    public function __construct(
        ValidatorInterface $validator,
        DefinitionInstanceRegistry $definitionRegistry,
        private readonly StoredTreeCodec $treeCodec,
        private readonly RootAssociationPathRule $rule,
    ) {
        parent::__construct($validator, $definitionRegistry);
    }

    public function encode(
        Field $field,
        EntityExistence $existence,
        KeyValuePair $data,
        WriteParameterBag $parameters
    ): \Generator {
        if (!$field instanceof RootAssociationListField) {
            throw ContentSystemException::invalidFieldType(RootAssociationListField::class, $field::class);
        }

        $this->validateIfNeeded($field, $existence, $data, $parameters);

        $value = $data->getValue();

        if (!$this->rule->isValidList($value)) {
            throw ContentSystemException::invalidFieldValueType($field->getStorageName(), 'list of association paths', get_debug_type($value));
        }

        yield $field->getStorageName() => $this->treeCodec->encodeRootAssociationsToJson($value);
    }

    /**
     * @return list<string>|null
     */
    public function decode(Field $field, mixed $value): ?array
    {
        if (!$field instanceof RootAssociationListField) {
            throw ContentSystemException::invalidFieldType(RootAssociationListField::class, $field::class);
        }

        if ($value === null) {
            return null;
        }

        if (!\is_string($value)) {
            throw ContentSystemException::invalidFieldValueType($field->getStorageName(), 'string', get_debug_type($value));
        }

        return $this->treeCodec->decodeRootAssociationsJson($value);
    }

    protected function getConstraints(Field $field): array
    {
        return [new NotNull(), new RootAssociationList()];
    }
}
