<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Inherited;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FloatField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToOneAssociationField;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequiresNoPrivilege;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;

/**
 * @experimental stableVersion:v6.8.0
 */
#[Package('framework')]
#[McpTool(
    name: 'shopware-entity-schema',
    title: 'Entity Schema',
    annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    description: 'Get the field and association schema of a Shopware entity definition: field names, types, and associations for building shopware-entity-search criteria. Many-to-many associations name their mappingEntity (e.g. "product_category"), which shopware-entity-delete uses to remove a link. Fields and associations marked "inheritable": true can hold the parent\'s value on a variant, and reads return that inherited value. A variant can leave out required fields that are inheritable. On a variant, write only the fields you change: writing back an inherited value stops the variant from inheriting it, and deleting records of an inherited association, such as product_media, deletes them from the parent. Returns {success, data: {fields: [...], associations: [...]}}. See shopware://entities resource for all available entity names.'
)]
#[McpToolGroup('entity')]
#[McpToolRequiresNoPrivilege(reason: 'Reads entity definitions only, never a repository.', entityParam: 'entity')]
class EntitySchemaTool extends McpToolResponse
{
    /**
     * @internal
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
    ) {
    }

    public function __invoke(string $entity): McpToolResult
    {
        if (!$this->registry->has($entity)) {
            return $this->errorResult(\sprintf('Entity "%s" not found. Use the shopware://entities resource for available entity names.', $entity), McpToolError::INVALID_ARGUMENTS);
        }

        $definition = $this->registry->getByEntityName($entity);

        $fields = [];
        $associations = [];

        foreach ($definition->getFields() as $field) {
            if ($field instanceof AssociationField) {
                $association = [
                    'name' => $field->getPropertyName(),
                    'type' => match (true) {
                        $field instanceof ManyToManyAssociationField => 'many-to-many',
                        $field instanceof OneToManyAssociationField => 'one-to-many',
                        $field instanceof ManyToOneAssociationField => 'many-to-one',
                        $field instanceof OneToOneAssociationField => 'one-to-one',
                        default => 'association',
                    },
                    // For many-to-many the reference definition is the mapping entity, so name the
                    // target entity here and the mapping entity separately.
                    'entity' => $field instanceof ManyToManyAssociationField
                        ? $field->getToManyReferenceDefinition()->getEntityName()
                        : $field->getReferenceDefinition()->getEntityName(),
                ];

                if ($field instanceof ManyToManyAssociationField) {
                    $association['mappingEntity'] = $field->getMappingDefinition()->getEntityName();
                }

                if ($field->is(Inherited::class)) {
                    $association['inheritable'] = true;
                }

                $associations[] = $association;

                continue;
            }

            $fieldSchema = [
                'name' => $field->getPropertyName(),
                'type' => match (true) {
                    $field instanceof IdField => 'uuid',
                    $field instanceof FkField => 'fk',
                    $field instanceof BoolField => 'bool',
                    $field instanceof IntField => 'int',
                    $field instanceof FloatField => 'float',
                    $field instanceof DateTimeField => 'datetime',
                    $field instanceof JsonField => 'json',
                    default => 'string',
                },
                'required' => $field->is(Required::class),
            ];

            if ($field->is(Inherited::class)) {
                $fieldSchema['inheritable'] = true;
            }

            $fields[] = $fieldSchema;
        }

        return $this->successResult([
            'entity' => $entity,
            'fields' => $fields,
            'associations' => $associations,
        ]);
    }
}
