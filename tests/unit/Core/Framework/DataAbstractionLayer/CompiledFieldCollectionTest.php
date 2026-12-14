<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\CompiledFieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityWriteGateway;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Extension;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CompiledFieldCollection::class)]
class CompiledFieldCollectionTest extends TestCase
{
    public function testAddNewFieldCompilesAndMapsTheField(): void
    {
        $collection = $this->createCollection();

        $field = (new StringField('short_name', 'shortName'))->addFlags(new ApiAware());
        $collection->addNewField($field);

        static::assertSame($field, $collection->get('shortName'));
        static::assertSame($field, $collection->getByStorageName('short_name'));
        static::assertNull($collection->get('unknown'));
        static::assertNull($collection->getByStorageName('unknown'));
    }

    public function testAddRejectsUncompiledFields(): void
    {
        $collection = $this->createCollection();

        $this->expectException(\BadMethodCallException::class);

        $collection->add(new StringField('short_name', 'shortName'));
    }

    public function testRemoveDropsTheStorageMapping(): void
    {
        $collection = $this->createCollection();
        $collection->addNewField(new StringField('short_name', 'shortName'));

        $collection->remove('short_name');

        static::assertNull($collection->getByStorageName('short_name'));
    }

    public function testFilterByFlagKeepsOnlyFlaggedFields(): void
    {
        $collection = $this->createCollection();
        $collection->addNewField((new StringField('short_name', 'shortName'))->addFlags(new Required()));
        $collection->addNewField(new BoolField('active', 'active'));

        $filtered = $collection->filterByFlag(Required::class);

        static::assertCount(1, $filtered);
        static::assertNotNull($filtered->get('shortName'));
    }

    public function testBasicFieldsAndTranslatedAndExtensionFieldsDefaults(): void
    {
        $collection = $this->createCollection();
        $collection->addNewField(new StringField('short_name', 'shortName'));

        static::assertCount(1, $collection->getBasicFields());
        static::assertSame([], $collection->getTranslatedFields());
        static::assertSame([], $collection->getExtensionFields());
        static::assertNull($collection->getChildrenAssociationField());
    }

    public function testGetApiAlias(): void
    {
        static::assertSame('dal_compiled_field_collection', $this->createCollection()->getApiAlias());
    }

    public function testMemoizedFiltersReturnIsolatedCopiesWithMetadata(): void
    {
        $collection = $this->createCollection();
        $stringField = (new StringField('short_name', 'shortName'))->addFlags(new Required(), new Extension());
        $translatedField = new TranslatedField('label');
        $boolField = new BoolField('active', 'active');

        $collection->addNewField($stringField);
        $collection->addNewField($translatedField);
        $collection->addNewField($boolField);

        $basicsA = $collection->getBasicFields();
        $basicsB = $collection->getBasicFields();

        static::assertNotSame($basicsA, $basicsB);
        static::assertSame($stringField, $basicsB->getByStorageName('short_name'));
        static::assertSame(['label' => $translatedField], $basicsB->getTranslatedFields());
        static::assertSame(['shortName' => $stringField], $basicsB->getExtensionFields());

        // Mutating a returned copy must not affect the source collection or future calls
        $extraField = (new IntField('position', 'position'))->addFlags(new Required());
        $basicsA->addNewField($extraField);
        $basicsA->remove('active');

        $basicsC = $collection->getBasicFields();
        static::assertNull($basicsC->get('position'));
        static::assertSame($boolField, $basicsC->get('active'));

        $requiredA = $collection->filterByFlag(Required::class);
        $requiredA->addNewField($extraField);
        static::assertCount(1, $collection->filterByFlag(Required::class));
        static::assertNull($collection->filterByFlag(Required::class)->get('position'));

        $stringsA = $collection->filterInstance(StringField::class);
        $stringsA->remove('shortName');
        static::assertCount(1, $collection->filterInstance(StringField::class));
        static::assertSame($stringField, $collection->filterInstance(StringField::class)->get('shortName'));
    }

    public function testMutationsInvalidateMemoizedFilterCaches(): void
    {
        $collection = $this->createCollection();
        $first = (new StringField('a_col', 'aField'))->addFlags(new Required(), new Extension());
        $second = new BoolField('b_col', 'bField');
        $translated = new TranslatedField('cField');

        $collection->addNewField($first);
        $collection->addNewField($second);
        $collection->addNewField($translated);

        // Prime all caches
        static::assertCount(3, $collection->getBasicFields());
        static::assertCount(1, $collection->filterByFlag(Required::class));
        static::assertCount(1, $collection->filterInstance(StringField::class));

        // addNewField invalidates caches
        $third = (new StringField('d_col', 'dField'))->addFlags(new Required());
        $collection->addNewField($third);
        static::assertCount(4, $collection->getBasicFields());
        static::assertCount(2, $collection->filterByFlag(Required::class));
        static::assertCount(2, $collection->filterInstance(StringField::class));

        // sort invalidates cached iteration order
        $collection->sort(static fn (Field $a, Field $b): int => $b->getPropertyName() <=> $a->getPropertyName());
        static::assertSame(['dField', 'cField', 'bField', 'aField'], $collection->getBasicFields()->getKeys());

        // sortBy invalidates cached iteration order
        $collection->sortBy(static fn (Field $field): string => $field->getPropertyName());
        static::assertSame(['aField', 'bField', 'cField', 'dField'], $collection->getBasicFields()->getKeys());

        // set invalidates caches
        $replacement = new IntField('d_int', 'dField');
        $collection->set('dField', $replacement);
        static::assertCount(1, $collection->filterByFlag(Required::class));
        static::assertCount(1, $collection->filterInstance(StringField::class));
        static::assertCount(1, $collection->filterInstance(IntField::class));

        // remove by property name drops indexes and invalidates caches
        $collection->remove('aField');
        $collection->remove('cField');
        static::assertNull($collection->getByStorageName('a_col'));
        static::assertSame([], $collection->getExtensionFields());
        static::assertSame([], $collection->getTranslatedFields());
        static::assertCount(2, $collection->getBasicFields());
        static::assertCount(0, $collection->filterByFlag(Required::class));
        static::assertCount(0, $collection->filterInstance(StringField::class));

        // clear resets all indexes and caches
        $collection->clear();
        static::assertCount(0, $collection->getBasicFields());
        static::assertCount(0, $collection->filterInstance(IntField::class));
        static::assertNull($collection->getByStorageName('b_col'));
    }

    public function testCloneDoesNotShareFilterCaches(): void
    {
        $collection = $this->createCollection();
        $collection->addNewField((new StringField('short_name', 'shortName'))->addFlags(new Required()));

        // Prime caches before cloning
        static::assertCount(1, $collection->getBasicFields());
        static::assertCount(1, $collection->filterByFlag(Required::class));

        $cloned = clone $collection;
        $cloned->addNewField((new StringField('other_name', 'otherName'))->addFlags(new Required()));

        static::assertCount(1, $collection->getBasicFields());
        static::assertCount(1, $collection->filterByFlag(Required::class));
        static::assertCount(2, $cloned->getBasicFields());
        static::assertCount(2, $cloned->filterByFlag(Required::class));
    }

    private function createCollection(): CompiledFieldCollection
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGateway::class),
        );

        return new CompiledFieldCollection($registry);
    }
}
