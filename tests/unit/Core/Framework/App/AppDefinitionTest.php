<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppDefinition;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityWriteGateway;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AppDefinition::class)]
class AppDefinitionTest extends TestCase
{
    public function testEntityConfiguration(): void
    {
        $definition = $this->createDefinition();

        static::assertSame(AppDefinition::ENTITY_NAME, $definition->getEntityName());
        static::assertSame(AppEntity::class, $definition->getEntityClass());
        static::assertSame(AppCollection::class, $definition->getCollectionClass());
        static::assertSame('6.3.1.0', $definition->since());
        static::assertNotSame([], $definition->getDefaults());
    }

    public function testFieldsAreDefined(): void
    {
        static::assertNotNull($this->createDefinition()->getFields()->get('id'));
    }

    public function testAppSettingsAreRequiredIn68(): void
    {
        $fields = $this->createDefinition()->getFields();

        static::assertTrue($fields->get('sourceType')?->is(Required::class));
        static::assertTrue($fields->get('selfManaged')?->is(Required::class));
        static::assertTrue($fields->get('templateLoadPriority')?->is(Required::class));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testAppSettingsAreOptionalBefore68(): void
    {
        $fields = $this->createDefinition()->getFields();

        static::assertFalse($fields->get('sourceType')?->is(Required::class));
        static::assertFalse($fields->get('selfManaged')?->is(Required::class));
        static::assertFalse($fields->get('templateLoadPriority')?->is(Required::class));
    }

    private function createDefinition(): AppDefinition
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [AppDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGateway::class),
        );

        $definition = $registry->getByEntityName(AppDefinition::ENTITY_NAME);
        static::assertInstanceOf(AppDefinition::class, $definition);

        return $definition;
    }
}
