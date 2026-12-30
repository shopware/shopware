<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Shipping;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Shipping\ShippingMethodDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityWriteGateway;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(ShippingMethodDefinition::class)]
class ShippingMethodDefinitionTest extends TestCase
{
    private EntityDefinition $definition;

    protected function setUp(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [ShippingMethodDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGateway::class),
        );

        $this->definition = $registry->getByEntityName(ShippingMethodDefinition::ENTITY_NAME);
    }

    public function testActiveAndPositionAreRequiredWithTheMajor(): void
    {
        static::assertTrue($this->definition->getField('active')?->is(Required::class));
        static::assertTrue($this->definition->getField('position')?->is(Required::class));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testActiveAndPositionAreOptionalBeforeTheMajor(): void
    {
        static::assertFalse($this->definition->getField('active')?->is(Required::class));
        static::assertFalse($this->definition->getField('position')?->is(Required::class));
    }
}
