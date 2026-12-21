<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Flow\Dispatching\Action;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\Dispatching\Action\RemoveCustomerTagAction;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Event\CustomerAware;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(RemoveCustomerTagAction::class)]
class RemoveCustomerTagActionTest extends TestCase
{
    /**
     * @var Stub&EntityRepository<EntityCollection<Entity>>
     */
    private Stub&EntityRepository $repository;

    private RemoveCustomerTagAction $action;

    protected function setUp(): void
    {
        $this->repository = static::createStub(EntityRepository::class);
        $this->action = new RemoveCustomerTagAction($this->repository);
    }

    public function testRequirements(): void
    {
        static::assertSame(
            [CustomerAware::class],
            $this->action->requirements()
        );
    }

    public function testName(): void
    {
        static::assertSame('action.remove.customer.tag', RemoveCustomerTagAction::getName());
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $expected
     */
    #[DataProvider('actionExecutedProvider')]
    public function testActionExecuted(array $config, array $expected): void
    {
        $customerId = Uuid::randomHex();
        $flow = new StorableFlow('foo', Context::createDefaultContext(), [], [
            CustomerAware::CUSTOMER_ID => $customerId,
        ]);
        $flow->setConfig($config);

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())
            ->method('delete')
            ->with(array_map(static fn (array $id): array => [
                CustomerAware::CUSTOMER_ID => $customerId,
                'tagId' => $id['id'],
            ], $expected));

        $this->createAction($repository)->handleFlow($flow);
    }

    public function testActionWithNotAware(): void
    {
        $flow = new StorableFlow('foo', Context::createDefaultContext());

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('update');

        $this->createAction($repository)->handleFlow($flow);
    }

    public function testActionWithEmptyConfig(): void
    {
        $flow = new StorableFlow('foo', Context::createDefaultContext(), [], [
            CustomerAware::CUSTOMER_ID => Uuid::randomHex(),
        ]);

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('update');

        $this->createAction($repository)->handleFlow($flow);
    }

    public static function actionExecutedProvider(): \Generator
    {
        $ids = new IdsCollection();

        yield 'Test with single tag' => [
            ['tagIds' => self::keys([$ids->get('tag-1')])],
            $ids->getIdArray(['tag-1']),
        ];

        yield 'Test with multiple tags' => [
            ['tagIds' => self::keys($ids->getList(['tag-1', 'tag-2']))],
            $ids->getIdArray(['tag-1', 'tag-2']),
        ];
    }

    /**
     * @param EntityRepository<EntityCollection<Entity>>|null $repository
     */
    private function createAction(?EntityRepository $repository = null): RemoveCustomerTagAction
    {
        return new RemoveCustomerTagAction($repository ?? $this->repository);
    }

    /**
     * @param array<string> $ids
     *
     * @return array<string, true>
     */
    private static function keys(array $ids): array
    {
        return \array_combine($ids, \array_fill(0, \count($ids), true));
    }
}
