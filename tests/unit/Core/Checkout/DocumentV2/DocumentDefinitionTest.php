<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\DocumentV2;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\DocumentV2\DocumentDefinition;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityWriteGateway;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(DocumentDefinition::class)]
class DocumentDefinitionTest extends TestCase
{
    private EntityDefinition $definition;

    protected function setUp(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [DocumentDefinition::class, OrderDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGateway::class),
        );

        $this->definition = $registry->getByEntityName(DocumentDefinition::ENTITY_NAME);
    }

    public function testOrderIsTheParentDefinition(): void
    {
        static::assertInstanceOf(OrderDefinition::class, $this->definition->getParentDefinition());
    }

    public function testDocumentDefaults(): void
    {
        static::assertSame(['sent' => false, 'static' => false], $this->definition->getDefaults());
    }

    public function testDeepLinkCodeIsLimitedToTheColumnLength(): void
    {
        $field = $this->definition->getField('deepLinkCode');
        static::assertInstanceOf(StringField::class, $field);
        static::assertSame(32, $field->getMaxLength());
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK'])]
    public function testDocumentFieldsWithTheMajor(): void
    {
        static::assertTrue($this->definition->getField('sent')?->is(Required::class));
        static::assertTrue($this->definition->getField('static')?->is(Required::class));
        static::assertFalse($this->definition->getField('orderId')?->is(Required::class));
        static::assertFalse($this->definition->getField('orderVersionId')?->is(Required::class));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testOrderReferencesAreOptionalWithTheDocumentRework(): void
    {
        static::assertFalse($this->definition->getField('orderId')?->is(Required::class));
        static::assertFalse($this->definition->getField('orderVersionId')?->is(Required::class));
    }

    #[DisabledFeatures(['DOCUMENT_GENERATION_REWORK', 'v6.8.0.0'])]
    public function testDocumentFieldsWithLegacyDocumentGeneration(): void
    {
        static::assertFalse($this->definition->getField('sent')?->is(Required::class));
        static::assertFalse($this->definition->getField('static')?->is(Required::class));
        static::assertTrue($this->definition->getField('orderId')?->is(Required::class));
        static::assertTrue($this->definition->getField('orderVersionId')?->is(Required::class));
    }
}
