<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Flow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\FlowDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\CompiledFieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityWriteGateway;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(FlowDefinition::class)]
class FlowDefinitionTest extends TestCase
{
    public function testDefaults(): void
    {
        static::assertSame([
            'active' => false,
            'priority' => 1,
            'invalid' => false,
        ], (new FlowDefinition())->getDefaults());
    }

    public function testPriorityAndActiveAreRequired(): void
    {
        $fields = $this->getFlowFields();

        static::assertTrue($fields->get('priority')?->is(Required::class));
        static::assertTrue($fields->get('active')?->is(Required::class));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testPriorityAndActiveAreOptionalInLegacyMode(): void
    {
        $fields = $this->getFlowFields();

        static::assertFalse($fields->get('priority')?->is(Required::class));
        static::assertFalse($fields->get('active')?->is(Required::class));
    }

    private function getFlowFields(): CompiledFieldCollection
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [FlowDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGateway::class),
        );

        return $registry->getByEntityName(FlowDefinition::ENTITY_NAME)->getFields();
    }
}
