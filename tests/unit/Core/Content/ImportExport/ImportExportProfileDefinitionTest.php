<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ImportExport;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ImportExport\ImportExportProfileDefinition;
use Shopware\Core\Content\ImportExport\ImportExportProfileEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityWriteGateway;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(ImportExportProfileDefinition::class)]
class ImportExportProfileDefinitionTest extends TestCase
{
    public function testEntityConfiguration(): void
    {
        $definition = $this->createDefinition();

        static::assertSame(ImportExportProfileDefinition::ENTITY_NAME, $definition->getEntityName());
        static::assertSame(ImportExportProfileEntity::class, $definition->getEntityClass());
    }

    public function testDefaults(): void
    {
        static::assertSame([
            'systemDefault' => false,
            'type' => ImportExportProfileEntity::TYPE_IMPORT_EXPORT,
        ], $this->createDefinition()->getDefaults());
    }

    public function testSystemDefaultAndTypeAreRequired(): void
    {
        $fields = $this->createDefinition()->getFields();

        static::assertTrue($fields->get('systemDefault')?->is(Required::class));
        static::assertTrue($fields->get('type')?->is(Required::class));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testSystemDefaultAndTypeAreOptionalInLegacyMode(): void
    {
        $fields = $this->createDefinition()->getFields();

        static::assertFalse($fields->get('systemDefault')?->is(Required::class));
        static::assertFalse($fields->get('type')?->is(Required::class));
    }

    public function testDeprecatedTranslatedLabelIsGone(): void
    {
        static::assertNull($this->createDefinition()->getFields()->get('label'));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testDeprecatedTranslatedLabelStillExistsInTheLegacyMajor(): void
    {
        $field = $this->createDefinition()->getFields()->get('label');

        static::assertInstanceOf(TranslatedField::class, $field);
    }

    private function createDefinition(): ImportExportProfileDefinition
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [ImportExportProfileDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGateway::class),
        );

        $definition = $registry->getByEntityName(ImportExportProfileDefinition::ENTITY_NAME);
        static::assertInstanceOf(ImportExportProfileDefinition::class, $definition);

        return $definition;
    }
}
