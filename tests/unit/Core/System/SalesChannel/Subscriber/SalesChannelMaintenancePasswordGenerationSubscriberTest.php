<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SalesChannel\Subscriber\SalesChannelMaintenancePasswordGenerationSubscriber;
use Shopware\Core\System\Tax\TaxDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(SalesChannelMaintenancePasswordGenerationSubscriber::class)]
class SalesChannelMaintenancePasswordGenerationSubscriberTest extends TestCase
{
    private StaticDefinitionInstanceRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new StaticDefinitionInstanceRegistry(
            [SalesChannelDefinition::class, TaxDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('revokingPayloadProvider')]
    public function testRotatesGenerationWhenARevokingFieldIsWritten(array $payload): void
    {
        $command = $this->createUpdateCommand($this->registry->get(SalesChannelDefinition::class), $payload);

        $this->dispatch($command);

        $generation = $command->getPayload()['maintenance_password_generation'] ?? null;
        static::assertIsString($generation);
        static::assertTrue(Uuid::isValid($generation));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function revokingPayloadProvider(): iterable
    {
        yield 'toggling the maintenance mode revokes all grants' => [['maintenance' => 1]];
        yield 'changing the maintenance password revokes all grants' => [['maintenance_password' => 'hash']];
        yield 'removing the maintenance password revokes all grants' => [['maintenance_password' => null]];
    }

    public function testDoesNotChangeGenerationForOtherSalesChannelWrites(): void
    {
        $command = $this->createUpdateCommand($this->registry->get(SalesChannelDefinition::class), ['name' => 'Storefront']);

        $this->dispatch($command);

        static::assertArrayNotHasKey('maintenance_password_generation', $command->getPayload());
    }

    public function testIgnoresMaintenanceFieldsOfOtherEntities(): void
    {
        $command = $this->createUpdateCommand($this->registry->get(TaxDefinition::class), ['maintenance' => 1]);

        $this->dispatch($command);

        static::assertArrayNotHasKey('maintenance_password_generation', $command->getPayload());
    }

    public function testSkipsDeleteCommands(): void
    {
        $id = Uuid::randomBytes();
        $command = new DeleteCommand(
            $this->registry->get(SalesChannelDefinition::class),
            ['id' => $id],
            static::createStub(EntityExistence::class)
        );

        $this->dispatch($command);

        static::assertSame([], $command->getPayload());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createUpdateCommand(EntityDefinition $definition, array $payload): UpdateCommand
    {
        $id = Uuid::randomBytes();

        return new UpdateCommand(
            $definition,
            $payload,
            ['id' => $id],
            static::createStub(EntityExistence::class),
            '/' . Uuid::fromBytesToHex($id)
        );
    }

    private function dispatch(WriteCommand $command): void
    {
        $event = EntityWriteEvent::create(
            WriteContext::createFromContext(Context::createDefaultContext()),
            [$command]
        );

        (new SalesChannelMaintenancePasswordGenerationSubscriber())->rotateGeneration($event);
    }
}
