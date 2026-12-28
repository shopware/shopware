<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Dbal;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryTranslation\CategoryTranslationDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductCategory\ProductCategoryDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturerTranslation\ProductManufacturerTranslationDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductTranslation\ProductTranslationDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\FieldAccessorBuilder\CustomFieldsAccessorBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiCriteriaAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\CustomField\CustomFieldService;
use Shopware\Core\System\Unit\Aggregate\UnitTranslation\UnitTranslationDefinition;
use Shopware\Core\System\Unit\UnitDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\Doctrine\FakeConnection;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(EntityDefinitionQueryHelper::class)]
class EntityDefinitionQueryHelperTest extends TestCase
{
    /**
     * @param non-empty-list<string> $expected
     */
    #[DataProvider('translationChainProvider')]
    public function testTranslationChain(int $languageCount, bool $includeParent, array $expected): void
    {
        $context = Context::createDefaultContext();
        $context->assign(['languageIdChain' => array_fill(0, $languageCount, Defaults::LANGUAGE_SYSTEM)]);

        static::assertSame($expected, EntityDefinitionQueryHelper::buildTranslationChain('product', $context, $includeParent));
        static::assertSame($expected[0], EntityDefinitionQueryHelper::getTranslationRoot('product', $context));
    }

    /**
     * @return iterable<string, array{positive-int, bool, non-empty-list<string>}>
     */
    public static function translationChainProvider(): iterable
    {
        yield 'system language' => [1, false, ['product.translation']];
        yield 'system language with parent' => [1, true, ['product.translation', 'product.parent.translation']];
        yield 'one fallback' => [2, false, ['product.translation.override_1', 'product.translation']];
        yield 'one fallback with parent' => [2, true, [
            'product.translation.override_1', 'product.parent.translation.override_1',
            'product.translation', 'product.parent.translation',
        ]];
        yield 'two fallbacks' => [3, false, [
            'product.translation.override_2', 'product.translation.override_1', 'product.translation',
        ]];
        yield 'two fallbacks with parent' => [3, true, [
            'product.translation.override_2', 'product.parent.translation.override_2',
            'product.translation.override_1', 'product.parent.translation.override_1',
            'product.translation', 'product.parent.translation',
        ]];
    }

    public function testTranslationRootSupportsNestedAliases(): void
    {
        $context = Context::createDefaultContext();

        static::assertSame('product.manufacturer.translation', EntityDefinitionQueryHelper::getTranslationRoot('product.manufacturer', $context));
    }

    #[DataProvider('provideTestGetRoot')]
    public function testGetRoot(string $accessor, ?string $expectedRoot): void
    {
        $definition = $this->getRegistry()->getByEntityName('product');

        static::assertSame(
            $expectedRoot,
            EntityDefinitionQueryHelper::getRoot($accessor, $definition)
        );
    }

    #[DataProvider('provideTestGetField')]
    public function testGetField(string $fieldName, bool $resolveTranslated, ?Field $expectedField): void
    {
        $definition = $this->getRegistry()->getByEntityName(ProductDefinition::ENTITY_NAME);
        $actualField = EntityDefinitionQueryHelper::getField($fieldName, $definition, ProductDefinition::ENTITY_NAME, $resolveTranslated);

        if ($expectedField === null) {
            static::assertNull($actualField);

            return;
        }

        static::assertNotNull($actualField);
        static::assertSame(
            $expectedField::class,
            $actualField::class
        );

        static::assertSame(
            $expectedField->getPropertyName(),
            $actualField->getPropertyName()
        );
    }

    #[DataProvider('provideGetAssociatedDefinition')]
    public function testGetAssociatedDefinition(string $accessor, string $expectedEntity): void
    {
        $definition = $this->getRegistry()->getByEntityName('product');

        static::assertSame(
            $expectedEntity,
            EntityDefinitionQueryHelper::getAssociatedDefinition($definition, $accessor)->getEntityName()
        );
    }

    #[DataProvider('provideRemoveExtensionPathSegments')]
    public function testRemoveExtensionPathSegments(string $accessor, string $expected): void
    {
        $definition = $this->getRegistry()->getByEntityName('product');

        static::assertSame($expected, EntityDefinitionQueryHelper::removeExtensionPathSegments($accessor, $definition));
    }

    public static function provideRemoveExtensionPathSegments(): \Generator
    {
        yield 'leading extensions segment is removed' => ['extensions.manufacturer.id', 'manufacturer.id'];
        yield 'nested extensions segment is removed' => ['categories.extensions.name', 'categories.name'];
        yield 'multiple entity extensions segments are removed' => ['extensions.manufacturer.extensions.name', 'manufacturer.name'];
        yield 'substring is kept' => ['customFields.barextensions.id', 'customFields.barextensions.id'];
        yield 'trailing JSON key is kept' => ['product.customFields.extensions', 'product.customFields.extensions'];
        yield 'JSON path is kept after an extension association' => [
            'product.extensions.categories.extensions.customFields.extensions.id',
            'product.categories.customFields.extensions.id',
        ];
        yield 'leading extensions segment before the entity name is removed' => ['extensions.product.customFields.extensions', 'product.customFields.extensions'];
        yield 'accessor without extensions is unchanged' => ['product.name', 'product.name'];
    }

    public static function provideTestGetField(): \Generator
    {
        yield 'unknown field' => [
            'unknown.field',
            true,
            null,
        ];

        yield 'non translated field' => [
            'manufacturerNumber',
            true,
            new StringField('manufacturer_number', 'manufacturerNumber'),
        ];

        yield 'resolve translated on non translated field' => [
            'manufacturerNumber',
            false,
            new StringField('manufacturer_number', 'manufacturerNumber'),
        ];

        yield 'int field' => [
            'manufacturerNumber',
            false,
            new StringField('manufacturer_number', 'manufacturerNumber'),
        ];

        yield 'translated field' => [
            'name',
            false,
            new TranslatedField('name'),
        ];

        yield 'resolve translated field' => [
            'name',
            true,
            new StringField('name', 'name'),
        ];

        yield 'association translated field' => [
            'manufacturer.name',
            false,
            new TranslatedField('name'),
        ];

        yield 'resolve association translated field' => [
            'manufacturer.name',
            true,
            new StringField('name', 'name'),
        ];
    }

    public static function provideTestGetRoot(): \Generator
    {
        yield 'no root' => ['name', null];
        yield 'with root' => ['categories.name', 'categories'];
        yield 'nested root' => ['product.categories.name', 'categories'];
        yield 'invalid root' => ['invalid.name', null];
    }

    public static function provideGetAssociatedDefinition(): \Generator
    {
        yield 'no root' => ['name', 'product'];
        yield 'with root' => ['categories.name', 'category'];
        yield 'many to many' => ['product.categories.name', 'category'];
        yield 'many to one' => ['product.manufacturer.name', 'product_manufacturer'];
        yield 'nested' => ['product.categories.translated.customFields.test', 'category'];
    }

    public function testEscapeQuotesAValidIdentifier(): void
    {
        static::assertSame('`product`', EntityDefinitionQueryHelper::escape('product'));
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function provideDisallowedIdentifiers(): \Generator
    {
        yield 'backtick' => ['pro`duct'];
        yield 'question mark' => ['pro?duct'];
        yield 'colon' => ['pro:duct'];
        yield 'control character' => ["pro\nduct"];
        yield 'single quote' => ['pro\'duct'];
        yield 'double quote' => ['pro"duct'];
        yield 'double dash comment' => ['pro--duct'];
        yield 'backslash' => ['pro\\duct'];
        yield 'semicolon' => ['pro;duct'];
        yield 'block comment alias t/*' => ['t/*'];
        yield 'block comment close */' => ['a*/b'];
        // malformed UTF-8 makes preg_match('/\p{Cc}/u') return false; the NUL must still be rejected
        yield 'control character behind invalid byte' => ["a\xff\x00b"];
        yield 'embedded nul byte' => ["pro\x00duct"];
        yield 'unicode c1 control character' => ["pro\u{0085}duct"];
        yield 'delete control character' => ["pro\x7fduct"];
    }

    #[DataProvider('provideDisallowedIdentifiers')]
    public function testEscapeRejectsDisallowedIdentifierChars(string $identifier): void
    {
        $this->expectExceptionObject(DataAbstractionLayerException::invalidIdentifier($identifier));

        EntityDefinitionQueryHelper::escape($identifier);
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function provideAllowedIdentifiers(): \Generator
    {
        yield 'plain' => ['product'];
        yield 'snake case storage name' => ['customer_tax'];
        yield 'dashed aggregation name' => ['price-count'];
        yield 'dotted key suffix' => ['my_agg.key'];
        yield 'nested root alias' => ['product.translation.override_1'];
        yield 'single dash is allowed' => ['a-b'];
        // lone slash/star cannot form a comment marker, so API-supplied labels keep working
        yield 'lone slash in label' => ['price/range'];
        yield 'lone star in label' => ['col*'];
        yield 'hash placeholder delimiter' => ['#root#.#field#'];
        yield 'unicode letter label' => ['größe'];
        yield 'numeric identifier' => ['123'];
        yield 'leading zero numeric identifier' => ['0123'];
        yield 'empty string' => [''];
    }

    #[DataProvider('provideAllowedIdentifiers')]
    public function testEscapeAcceptsValidIdentifiers(string $identifier): void
    {
        static::assertSame('`' . $identifier . '`', EntityDefinitionQueryHelper::escape($identifier));
        // Repeated call hits the static cache and returns the identical escaped identifier
        static::assertSame('`' . $identifier . '`', EntityDefinitionQueryHelper::escape($identifier));
    }

    public function testEscapeCacheEvictsWhenMaxSizeExceeded(): void
    {
        for ($i = 0; $i < 4100; ++$i) {
            $identifier = 'cache_test_col_' . $i;
            static::assertSame('`' . $identifier . '`', EntityDefinitionQueryHelper::escape($identifier));
        }

        // Still rejects invalid identifiers after cache rollover
        $this->expectExceptionObject(DataAbstractionLayerException::invalidIdentifier('bad;col'));
        EntityDefinitionQueryHelper::escape('bad;col');
    }

    public function testEscapeDoesNotCacheOversizedIdentifiers(): void
    {
        $padding = str_repeat('a', 65536);
        $before = memory_get_usage();

        for ($i = 0; $i < 200; ++$i) {
            $identifier = $padding . '_' . $i;
            static::assertSame('`' . $identifier . '`', EntityDefinitionQueryHelper::escape($identifier));
        }

        // 200 * 64 KiB * 2 (key + escaped value) would retain > 25 MiB if cached
        static::assertLessThan(2 * 1024 * 1024, memory_get_usage() - $before);
    }

    /**
     * @return \Generator<string, array{string, bool}>
     */
    public static function provideJsonPaths(): \Generator
    {
        yield 'simple segment' => ['.foo', true];
        yield 'nested segments' => ['.foo.bar', true];
        yield 'hyphenated key' => ['.foo-bar', true];
        yield 'quoted dotted key' => ['."foo.bar"', true];
        // lone slash/star are inert inside the quote()-wrapped path, so JSON keys keep working
        yield 'allows lone slash' => ['.a/b', true];
        yield 'allows lone star' => ['.a*b', true];
        // the filter-side half of the advisory chain: */ closes the comment the alias opened
        yield 'rejects comment close */' => ['.a*/b', false];
        yield 'rejects comment open /*' => ['.a/*b', false];
        yield 'rejects control character' => [".a\nb", false];
        // malformed UTF-8 makes preg_match('/\p{Cc}/u') return false; must fail safe to rejected
        yield 'rejects control character behind invalid byte' => [".a\xff\x00b", false];
        yield 'allows unicode key' => ['.größe', true];
        yield 'rejects unicode c1 control character' => [".a\u{0085}b", false];
    }

    #[DataProvider('provideJsonPaths')]
    public function testIsValidJsonPath(string $path, bool $expected): void
    {
        static::assertSame($expected, EntityDefinitionQueryHelper::isValidJsonPath($path));
    }

    public function testFieldRestrictedToAdminApiIsRejectedForStoreApi(): void
    {
        $field = new StringField('name', 'name');

        $this->expectExceptionObject(DataAbstractionLayerException::accessorNotAllowedInApiScope('reference.name'));

        EntityDefinitionQueryHelper::validateFieldIsApiAware($field, 'reference.name', new Context(new SalesChannelApiSource('test')));
    }

    public function testExplicitlyProtectedFieldIsRejectedInSystemScope(): void
    {
        $field = (new StringField('name', 'name'))->removeFlag(ApiAware::class);

        $this->expectExceptionObject(DataAbstractionLayerException::accessorNotAllowedInApiScope('name'));

        EntityDefinitionQueryHelper::validateFieldIsApiAware($field, 'name', Context::createDefaultContext());
    }

    #[DoesNotPerformAssertions]
    public function testCriteriaAwareFieldCanBeUsedWithoutApiAware(): void
    {
        $field = (new StringField('name', 'name'))->removeFlag(ApiAware::class)->addFlags(new ApiCriteriaAware());

        EntityDefinitionQueryHelper::validateFieldIsApiAware($field, 'name', new Context(new SalesChannelApiSource('test')));
    }

    #[DoesNotPerformAssertions]
    public function testAdminApiCanUseItsExposedFields(): void
    {
        EntityDefinitionQueryHelper::validateFieldIsApiAware(new StringField('name', 'name'), 'name', new Context(new AdminApiSource('test')));
    }

    public function testPartialFieldSelectionRejectsProtectedAssociation(): void
    {
        $definition = $this->getRegistry()->getByEntityName('product');
        $field = $definition->getField('manufacturer');
        static::assertInstanceOf(Field::class, $field);
        $field->removeFlag(ApiAware::class);

        $this->expectExceptionObject(DataAbstractionLayerException::accessorNotAllowedInApiScope('manufacturer'));

        EntityDefinitionQueryHelper::validateFieldsAccessorIsApiAware($definition, 'manufacturer.name', new Context(new SalesChannelApiSource('test')));
    }

    public function testPartialFieldSelectionLeavesScalarVisibilityToEncoder(): void
    {
        $registry = $this->getRegistry();
        $definition = $registry->getByEntityName('product');
        $field = $registry->getByEntityName('product_manufacturer')->getField('link');
        static::assertInstanceOf(Field::class, $field);
        $field->removeFlag(ApiAware::class);

        EntityDefinitionQueryHelper::validateFieldsAccessorIsApiAware($definition, 'manufacturer.link', new Context(new SalesChannelApiSource('test')));
    }

    #[DataProvider('provideComparisonAccessors')]
    public function testGetFieldAccessorForComparisonDetectsJsonDateTimes(string $entityName, string $fieldName, bool $expectedJsonDateTime): void
    {
        $helper = new EntityDefinitionQueryHelper();
        $definition = $this->getCustomFieldRegistry()->getByEntityName($entityName);
        $context = Context::createDefaultContext();

        [$accessor, $isJsonDateTime] = $helper->getFieldAccessorForComparison($fieldName, $definition, $entityName, $context);

        static::assertSame($helper->getFieldAccessor($fieldName, $definition, $entityName, $context), $accessor);
        static::assertSame($expectedJsonDateTime, $isJsonDateTime);
    }

    public static function provideComparisonAccessors(): \Generator
    {
        yield 'datetime custom field' => [UnitDefinition::ENTITY_NAME, 'customFields.my_date', true];
        yield 'text custom field' => [UnitDefinition::ENTITY_NAME, 'customFields.my_text', false];
        yield 'datetime custom field behind an association' => [UnitTranslationDefinition::ENTITY_NAME, 'unit_translation.unit.customFields.my_date', true];
        yield 'translated string field' => [UnitDefinition::ENTITY_NAME, 'shortCode', false];
    }

    public function testGetFieldAccessorForComparisonRejectsAnUnmappedField(): void
    {
        $definition = $this->getCustomFieldRegistry()->getByEntityName(UnitDefinition::ENTITY_NAME);

        $this->expectExceptionObject(DataAbstractionLayerException::unmappedField('unit.unknown.name', $definition));

        (new EntityDefinitionQueryHelper())->getFieldAccessorForComparison('unknown.name', $definition, UnitDefinition::ENTITY_NAME, Context::createDefaultContext());
    }

    private function getCustomFieldRegistry(): DefinitionInstanceRegistry
    {
        $connection = static::createStub(Connection::class);
        $connection->method('quote')->willReturnCallback(static fn (string $value): string => '\'' . $value . '\'');

        $customFieldService = new CustomFieldService(new FakeConnection([['my_date', 'datetime'], ['my_text', 'text']]));

        return new StaticDefinitionInstanceRegistry(
            [UnitDefinition::class, UnitTranslationDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
            accessorBuilders: [
                CustomFieldsAccessorBuilder::class => new CustomFieldsAccessorBuilder($customFieldService, $connection),
            ],
        );
    }

    private function getRegistry(): DefinitionInstanceRegistry
    {
        return new StaticDefinitionInstanceRegistry(
            [
                ProductDefinition::class,
                ProductCategoryDefinition::class,
                CategoryTranslationDefinition::class,
                CategoryDefinition::class,
                ProductManufacturerDefinition::class,
                ProductManufacturerTranslationDefinition::class,
                ProductTranslationDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
    }
}
