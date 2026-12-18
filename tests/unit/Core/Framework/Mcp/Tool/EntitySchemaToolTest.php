<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\FieldConstraintResolver;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityTranslationDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Choice;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Immutable;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Inherited;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FloatField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslationsAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\FieldEnumProviderInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\FilterAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\EntitySchemaTool;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(EntitySchemaTool::class)]
class EntitySchemaToolTest extends TestCase
{
    public function testReturnsAllFieldTypesCorrectly(): void
    {
        $definition = new RichTestEntityDefinition();
        $definition->compile(static::createStub(DefinitionInstanceRegistry::class));

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getByEntityName')->willReturn($definition);

        $tool = $this->createTool($registry);
        $result = ($tool)('rich_test');

        static::assertFalse($result->isError());
        static::assertSame('rich_test', $result->data['entity']);

        $fields = $result->data['fields'];
        $fieldMap = [];
        foreach ($fields as $field) {
            $fieldMap[$field['name']] = $field;
        }

        static::assertSame('uuid', $fieldMap['id']['type']);
        static::assertTrue($fieldMap['id']['required']);
        static::assertSame('string', $fieldMap['name']['type']);
        static::assertSame('bool', $fieldMap['active']['type']);
        static::assertSame('int', $fieldMap['position']['type']);
        static::assertSame('float', $fieldMap['price']['type']);
        static::assertSame('datetime', $fieldMap['createdAt']['type']);
        static::assertSame('json', $fieldMap['config']['type']);
        static::assertSame('fk', $fieldMap['parentId']['type']);
    }

    public function testMarksInheritedFieldsAndAssociationsAsInheritable(): void
    {
        $definition = new InheritableTestEntityDefinition();
        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $definition->compile($registry);
        $registry->method('has')->willReturn(true);
        $registry->method('getByEntityName')->willReturn($definition);

        $result = $this->createTool($registry)('inheritable_test');

        static::assertFalse($result->isError());

        $fieldMap = array_column($result->data['fields'], null, 'name');
        static::assertTrue($fieldMap['active']['inheritable']);
        static::assertArrayNotHasKey('inheritable', $fieldMap['position']);
        static::assertSame(['name', 'type', 'required', 'inheritable'], array_keys($fieldMap['active']));

        $associationMap = array_column($result->data['associations'], null, 'name');
        static::assertTrue($associationMap['manufacturer']['inheritable']);
        static::assertArrayNotHasKey('inheritable', $associationMap['parent']);
    }

    public function testReturnsAssociationsCorrectly(): void
    {
        $definition = new RichTestEntityDefinition();
        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $definition->compile($registry);
        $registry->method('has')->willReturn(true);
        $registry->method('getByEntityName')->willReturn($definition);

        $tool = $this->createTool($registry);
        $result = ($tool)('rich_test');

        $associations = $result->data['associations'];
        $assocMap = [];
        foreach ($associations as $assoc) {
            $assocMap[$assoc['name']] = $assoc;
        }

        static::assertSame('many-to-one', $assocMap['parent']['type']);
        static::assertSame('one-to-many', $assocMap['children']['type']);
        static::assertSame('many-to-many', $assocMap['tags']['type']);
        static::assertSame('one-to-one', $assocMap['detail']['type']);

        static::assertArrayHasKey('mappingEntity', $assocMap['tags'], 'many-to-many associations name their mapping entity');
        static::assertArrayNotHasKey('mappingEntity', $assocMap['parent']);
        static::assertArrayNotHasKey('mappingEntity', $assocMap['children']);
    }

    public function testFieldWithoutRequiredFlagIsNotRequired(): void
    {
        $definition = new RichTestEntityDefinition();
        $definition->compile(static::createStub(DefinitionInstanceRegistry::class));

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getByEntityName')->willReturn($definition);

        $tool = $this->createTool($registry);
        $result = ($tool)('rich_test');

        $fields = $result->data['fields'];
        $activeField = null;
        foreach ($fields as $field) {
            if ($field['name'] === 'active') {
                $activeField = $field;
            }
        }

        static::assertNotNull($activeField);
        static::assertFalse($activeField['required']);
    }

    public function testFieldsCarryDescriptionConstraintsAndAllowedValues(): void
    {
        $fieldMap = $this->fieldMap(($this->createTool($this->registryFor(new ConstrainedTestEntityDefinition())))('constrained_test'));

        static::assertSame('Short label.', $fieldMap['label']['description']);
        static::assertSame(64, $fieldMap['label']['maxLength']);
        static::assertTrue($fieldMap['label']['requiredOnCreate']);
        static::assertArrayNotHasKey('readOnly', $fieldMap['label']);
        static::assertArrayNotHasKey('allowedValues', $fieldMap['label']);
        static::assertArrayNotHasKey('strict', $fieldMap['label']);

        static::assertSame(['page', 'link'], $fieldMap['kind']['allowedValues']);
        static::assertFalse($fieldMap['kind']['strict']);
        static::assertArrayNotHasKey('requiredOnCreate', $fieldMap['kind'], 'a field with a default is not required on create');

        static::assertSame(['a', 'b'], $fieldMap['mode']['allowedValues']);
        static::assertTrue($fieldMap['mode']['strict']);

        static::assertTrue($fieldMap['computed']['readOnly']);
        static::assertTrue($fieldMap['createdAt']['readOnly']);
        static::assertArrayNotHasKey('description', $fieldMap['computed'], 'the key is only set when a description exists');
    }

    public function testRequiredOnCreateSkipsGeneratedPrimaryKeyAndKeepsRequiredFlag(): void
    {
        $fieldMap = $this->fieldMap(($this->createTool($this->registryFor(new ConstrainedTestEntityDefinition())))('constrained_test'));

        static::assertTrue($fieldMap['id']['required']);
        static::assertArrayNotHasKey('requiredOnCreate', $fieldMap['id']);
    }

    public function testEnumProviderValuesAreMergedAndNeverStrict(): void
    {
        $provider = new class implements FieldEnumProviderInterface {
            public function isSupported(string $entity, string $fieldName): bool
            {
                return $entity === 'constrained_test' && $fieldName === 'mode';
            }

            public function getChoices(): array
            {
                return ['b', 'c'];
            }
        };

        $tool = new EntitySchemaTool(
            $this->registryFor(new ConstrainedTestEntityDefinition()),
            new FieldConstraintResolver([$provider]),
            $this->contextProvider(Context::createDefaultContext()),
        );

        $fieldMap = $this->fieldMap(($tool)('constrained_test'));

        static::assertSame(['a', 'b', 'c'], $fieldMap['mode']['allowedValues']);
        static::assertTrue($fieldMap['mode']['strict'], 'strictness comes from the Choice flag, providers only add values');
    }

    public function testTranslatedFieldReadsDescriptionAndChoicesFromTheTranslationDefinition(): void
    {
        $fieldMap = $this->fieldMap(($this->createTool($this->registryFor(new ConstrainedTestEntityDefinition())))('constrained_test'));

        static::assertSame('Link target.', $fieldMap['linkType']['description']);
        static::assertSame(['external', 'internal'], $fieldMap['linkType']['allowedValues']);
        static::assertFalse($fieldMap['linkType']['strict']);
        static::assertSame(120, $fieldMap['linkType']['maxLength']);
        static::assertTrue($fieldMap['linkType']['requiredOnCreate']);
    }

    public function testTranslatedFieldWithADefaultOnTheTranslationDefinitionIsNotRequiredOnCreate(): void
    {
        $fieldMap = $this->fieldMap(($this->createTool($this->registryFor(new ConstrainedTestEntityDefinition())))('constrained_test'));

        static::assertArrayNotHasKey('requiredOnCreate', $fieldMap['format'], 'the translation definition fills in the default');
    }

    public function testTranslatedFieldIsReadOnlyWhenTheTranslationDefinitionWriteProtectsIt(): void
    {
        $fieldMap = $this->fieldMap(($this->createTool($this->registryFor(new ConstrainedTestEntityDefinition())))('constrained_test'));

        static::assertTrue($fieldMap['teaser']['readOnly']);
        static::assertArrayNotHasKey('readOnly', $fieldMap['linkType']);
    }

    public function testTranslatedFieldIsReadOnlyWhenTheTranslatedFieldItselfIsWriteProtected(): void
    {
        $fieldMap = $this->fieldMap(($this->createTool($this->registryFor(new ConstrainedTestEntityDefinition())))('constrained_test'));

        static::assertTrue($fieldMap['headline']['readOnly'], 'the write protection of the parent field is kept, the translation field has none');
    }

    public function testImmutableFieldIsMarkedAndStaysWritable(): void
    {
        $fieldMap = $this->fieldMap(($this->createTool($this->registryFor(new ConstrainedTestEntityDefinition())))('constrained_test'));

        static::assertTrue($fieldMap['origin']['immutable']);
        static::assertArrayNotHasKey('readOnly', $fieldMap['origin'], 'an immutable field is set on create');
        static::assertArrayNotHasKey('immutable', $fieldMap['label']);
    }

    public function testAssociationCarriesItsDescription(): void
    {
        $result = ($this->createTool($this->registryFor(new ConstrainedTestEntityDefinition())))('constrained_test');

        $associations = array_column($result->data['associations'], null, 'name');

        static::assertSame('The parent.', $associations['parent']['description']);
        static::assertArrayNotHasKey('description', $associations['translations']);
    }

    public function testStoredValuesAreNotReadByDefault(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('aggregate');

        $registry = $this->registryFor(new ConstrainedTestEntityDefinition(), $repository);

        $fieldMap = $this->fieldMap(($this->createTool($registry))('constrained_test'));

        static::assertArrayNotHasKey('storedValues', $fieldMap['kind']);
    }

    public function testStoredValuesListOnlyValuesTheDeclaredListDoesNotName(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())
            ->method('aggregate')
            ->with(static::callback(static function (Criteria $criteria): bool {
                // one terms aggregation per non-strict list, strict lists are skipped
                if ($criteria->getLimit() !== 0 || array_keys($criteria->getAggregations()) !== ['kind-undeclared', 'linkType-undeclared']) {
                    return false;
                }

                // the declared values and empty values are filtered out, so they do not count towards the limit
                $kind = $criteria->getAggregation('kind-undeclared');
                static::assertInstanceOf(FilterAggregation::class, $kind);
                static::assertInstanceOf(TermsAggregation::class, $kind->getAggregation());
                static::assertSame('kind', $kind->getAggregation()->getName());
                static::assertSame(50, $kind->getAggregation()->getLimit());
                static::assertEquals(
                    [new NotFilter(MultiFilter::CONNECTION_OR, [new EqualsFilter('kind', null), new EqualsAnyFilter('kind', ['page', 'link'])])],
                    $kind->getFilter()
                );

                return true;
            }))
            ->willReturn(new AggregationResultCollection([
                new TermsResult('kind', [new Bucket('page', 3, null), new Bucket('landing', 1, null), new Bucket(null, 1, null)]),
            ]));

        $registry = $this->registryFor(new ConstrainedTestEntityDefinition(), $repository);

        $fieldMap = $this->fieldMap(($this->createTool($registry))('constrained_test', true));

        static::assertSame(['landing'], $fieldMap['kind']['storedValues']);
        static::assertArrayNotHasKey('storedValues', $fieldMap['mode'], 'strict lists are not aggregated');
    }

    public function testUnknownEntityReturnsError(): void
    {
        $registry = $this->createMock(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(false);
        $registry->expects($this->never())->method('getByEntityName');

        $tool = $this->createTool($registry);
        $result = ($tool)('unknown_entity');

        static::assertTrue($result->isError());
        static::assertStringContainsString('unknown_entity', $result->error->message);
        static::assertStringContainsString('shopware://entities', $result->error->message);
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
    }

    private function createTool(DefinitionInstanceRegistry $registry): EntitySchemaTool
    {
        return new EntitySchemaTool(
            $registry,
            new FieldConstraintResolver(),
            $this->contextProvider(Context::createDefaultContext()),
        );
    }

    private function contextProvider(Context $context): McpContextProvider
    {
        $provider = static::createStub(McpContextProvider::class);
        $provider->method('getContext')->willReturn($context);

        return $provider;
    }

    /**
     * @param EntityRepository<EntityCollection<Entity>>|null $repository
     */
    private function registryFor(EntityDefinition $definition, ?EntityRepository $repository = null): DefinitionInstanceRegistry
    {
        $compiled = new StaticDefinitionInstanceRegistry(
            [$definition::class, ConstrainedTestTranslationDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getByEntityName')->willReturn($compiled->get($definition::class));
        if ($repository !== null) {
            $registry->method('getRepository')->willReturn($repository);
        }

        return $registry;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function fieldMap(McpToolResult $result): array
    {
        static::assertFalse($result->isError(), (string) $result->error?->message);

        $map = [];
        foreach ($result->data['fields'] as $field) {
            $map[$field['name']] = $field;
        }

        return $map;
    }
}

/**
 * @internal
 */
class RichTestEntityDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'rich_test';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new StringField('name', 'name'))->addFlags(new Required()),
            new BoolField('active', 'active'),
            new IntField('position', 'position'),
            new FloatField('price', 'price'),
            new DateTimeField('created_at', 'createdAt'),
            new JsonField('config', 'config'),
            new FkField('parent_id', 'parentId', self::class),
            new ManyToOneAssociationField('parent', 'parent_id', self::class),
            new OneToManyAssociationField('children', self::class, 'parent_id'),
            new ManyToManyAssociationField('tags', self::class, self::class, 'source_id', 'target_id'),
            new OneToOneAssociationField('detail', 'detail_id', 'id', self::class),
        ]);
    }
}

/**
 * @internal
 */
class InheritableTestEntityDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'inheritable_test';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new BoolField('active', 'active'))->addFlags(new Inherited()),
            new IntField('position', 'position'),
            new FkField('manufacturer_id', 'manufacturerId', self::class),
            (new ManyToOneAssociationField('manufacturer', 'manufacturer_id', self::class))->addFlags(new Inherited()),
            new FkField('parent_id', 'parentId', self::class),
            new ManyToOneAssociationField('parent', 'parent_id', self::class),
        ]);
    }
}

/**
 * @internal
 */
class ConstrainedTestEntityDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'constrained_test';
    }

    public function getDefaults(): array
    {
        return ['kind' => 'page'];
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new StringField('label', 'label', 64))->addFlags(new Required())->setDescription('Short label.'),
            (new StringField('kind', 'kind'))->addFlags(new Required(), new Choice(['page', 'link'])),
            (new StringField('mode', 'mode'))->addFlags(new Choice(['a', 'b'], strict: true)),
            (new StringField('computed', 'computed'))->addFlags(new WriteProtected()),
            (new StringField('origin', 'origin'))->addFlags(new Immutable()),
            new CreatedAtField(),
            (new TranslatedField('linkType'))->addFlags(new Required()),
            new TranslatedField('teaser'),
            new TranslatedField('format'),
            (new TranslatedField('headline'))->addFlags(new WriteProtected()),
            new TranslationsAssociationField(ConstrainedTestTranslationDefinition::class, 'constrained_test_id'),
            new FkField('parent_id', 'parentId', self::class),
            (new ManyToOneAssociationField('parent', 'parent_id', self::class))->setDescription('The parent.'),
        ]);
    }
}

/**
 * @internal
 */
class ConstrainedTestTranslationDefinition extends EntityTranslationDefinition
{
    public function getEntityName(): string
    {
        return 'constrained_test_translation';
    }

    public function getDefaults(): array
    {
        return ['format' => 'plain'];
    }

    protected function getParentDefinitionClass(): string
    {
        return ConstrainedTestEntityDefinition::class;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new StringField('link_type', 'linkType', 120))->addFlags(new Required(), new Choice(['external', 'internal']))->setDescription('Link target.'),
            (new StringField('teaser', 'teaser'))->addFlags(new WriteProtected(Context::SYSTEM_SCOPE)),
            (new StringField('format', 'format'))->addFlags(new Required()),
            new StringField('headline', 'headline'),
        ]);
    }
}
