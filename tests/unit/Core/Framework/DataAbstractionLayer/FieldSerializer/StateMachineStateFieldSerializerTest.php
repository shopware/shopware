<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\FieldSerializer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StateMachineStateField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\StateMachineStateFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommandQueue;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(StateMachineStateFieldSerializer::class)]
class StateMachineStateFieldSerializerTest extends TestCase
{
    private StateMachineStateFieldSerializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new StateMachineStateFieldSerializer(
            Validation::createValidator(),
            static::createStub(DefinitionInstanceRegistry::class)
        );
    }

    public function testEncodeAllowsAnyStateWhenCreatingEntity(): void
    {
        $stateId = Uuid::randomHex();

        $encoded = $this->withScope(Context::USER_SCOPE, fn (WriteParameterBag $parameters): array => iterator_to_array($this->serializer->encode(
            $this->createField(),
            new EntityExistence(null, [], false, false, false, []),
            new KeyValuePair('stateId', $stateId, true),
            $parameters
        )));

        static::assertSame(['state_id' => Uuid::fromHexToBytes($stateId)], $encoded);
    }

    public function testEncodeRejectsStateChangeWhenScopeIsNotAllowed(): void
    {
        $this->withScope(Context::USER_SCOPE, function (WriteParameterBag $parameters): void {
            try {
                iterator_to_array($this->serializer->encode(
                    $this->createField(),
                    new EntityExistence(null, [], true, false, false, []),
                    new KeyValuePair('stateId', Uuid::randomHex(), true),
                    $parameters
                ));

                static::fail(WriteConstraintViolationException::class . ' not thrown.');
            } catch (WriteConstraintViolationException $exception) {
                static::assertSame('/stateId', $exception->getViolations()->get(0)->getPropertyPath());
            }
        });
    }

    public function testEncodeAllowsStateChangeWhenScopeIsAllowed(): void
    {
        $stateId = Uuid::randomHex();

        $encoded = $this->withScope(Context::SYSTEM_SCOPE, fn (WriteParameterBag $parameters): array => iterator_to_array($this->serializer->encode(
            $this->createField(),
            new EntityExistence(null, [], true, false, false, []),
            new KeyValuePair('stateId', $stateId, true),
            $parameters
        )));

        static::assertSame(['state_id' => Uuid::fromHexToBytes($stateId)], $encoded);
    }

    public function testEncodeAllowsAnyStateWhenTheInsertOfTheEntityIsQueued(): void
    {
        $id = Uuid::randomHex();
        $stateId = Uuid::randomHex();

        $encoded = $this->withScope(Context::USER_SCOPE, fn (WriteParameterBag $parameters): array => iterator_to_array($this->serializer->encode(
            $this->createField(),
            $this->createExistence($id),
            new KeyValuePair('stateId', $stateId, true),
            $parameters
        )), $this->createQueueWith(InsertCommand::class, $id));

        static::assertSame(['state_id' => Uuid::fromHexToBytes($stateId)], $encoded);
    }

    /**
     * @param class-string<InsertCommand|UpdateCommand> $commandClass
     */
    #[DataProvider('queuedCommandsWithoutInsertOfTheEntity')]
    public function testEncodeRejectsStateChangeWithoutQueuedInsertOfTheEntity(string $commandClass, bool $sameEntity): void
    {
        $id = Uuid::randomHex();
        $queue = $this->createQueueWith($commandClass, $sameEntity ? $id : Uuid::randomHex());

        $this->expectException(WriteConstraintViolationException::class);

        $this->withScope(Context::USER_SCOPE, fn (WriteParameterBag $parameters): array => iterator_to_array($this->serializer->encode(
            $this->createField(),
            $this->createExistence($id),
            new KeyValuePair('stateId', Uuid::randomHex(), true),
            $parameters
        )), $queue);
    }

    public static function queuedCommandsWithoutInsertOfTheEntity(): \Generator
    {
        yield 'insert of another entity' => [InsertCommand::class, false];
        yield 'update of the entity' => [UpdateCommand::class, true];
    }

    private function createField(): StateMachineStateField
    {
        return new StateMachineStateField('state_id', 'stateId', OrderStates::STATE_MACHINE);
    }

    /**
     * @template TReturn
     *
     * @param \Closure(WriteParameterBag): TReturn $callback
     *
     * @return TReturn
     */
    private function withScope(string $scope, \Closure $callback, ?WriteCommandQueue $queue = null): mixed
    {
        $context = Context::createDefaultContext();

        return $context->scope($scope, fn (Context $scopedContext) => $callback(new WriteParameterBag(
            new ProductDefinition(),
            WriteContext::createFromContext($scopedContext),
            '',
            $queue ?? new WriteCommandQueue()
        )));
    }

    private function createExistence(string $id): EntityExistence
    {
        return new EntityExistence(ProductDefinition::ENTITY_NAME, ['id' => $id, 'version_id' => Defaults::LIVE_VERSION], true, false, false, []);
    }

    /**
     * @param class-string<InsertCommand|UpdateCommand> $commandClass
     */
    private function createQueueWith(string $commandClass, string $id): WriteCommandQueue
    {
        $definition = (new StaticDefinitionInstanceRegistry(
            [ProductDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        ))->get(ProductDefinition::class);

        $primaryKey = ['id' => Uuid::fromHexToBytes($id), 'version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)];

        $queue = new WriteCommandQueue();
        $queue->add(
            ProductDefinition::ENTITY_NAME,
            $id,
            new $commandClass($definition, $primaryKey, $primaryKey, $this->createExistence($id), '/0')
        );

        return $queue;
    }
}
