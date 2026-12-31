<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Flow;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Content\Flow\Dispatching\CachedFlowLoader;
use Shopware\Core\Content\Flow\FlowEvents;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\CallableClass;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;

/**
 * @internal
 */
#[Package('after-sales')]
class CacheFlowLoaderTest extends TestCase
{
    use IntegrationTestBehaviour;

    public function testGetSubscribedEvents(): void
    {
        static::assertSame([
            FlowEvents::FLOW_WRITTEN_EVENT => 'invalidate',
            FlowEvents::FLOW_DELETED_EVENT => 'invalidate',
        ], CachedFlowLoader::getSubscribedEvents());
    }

    public function testDeletedFlowIsRemovedFromTheCacheImmediately(): void
    {
        $context = Context::createDefaultContext();
        $repository = static::getContainer()->get('flow.repository');
        $loader = static::getContainer()->get(CachedFlowLoader::class);
        $id = Uuid::randomHex();
        $event = CheckoutOrderPlacedEvent::EVENT_NAME;

        $repository->create([[
            'id' => $id,
            'name' => 'Create Order',
            'eventName' => $event,
            'priority' => 1,
            'active' => true,
        ]], $context);
        static::assertContains($id, array_column($loader->load()[$event], 'id'));

        $repository->delete([['id' => $id]], $context);

        static::assertNotContains($id, array_column($loader->load()[$event] ?? [], 'id'));
    }

    public function testClearFlowCache(): void
    {
        $listener = $this->createMock(CallableClass::class);
        $listener->expects($this->once())->method('__invoke');
        EventHookDispatcher::fromContainer(static::getContainer())->on(FlowEvents::FLOW_WRITTEN_EVENT, $listener);

        $flowLoader = static::getContainer()->get(CachedFlowLoader::class);
        $class = new \ReflectionClass($flowLoader);
        $property = $class->getProperty('flows');
        $property->setValue(
            $flowLoader,
            ['abc']
        );

        static::getContainer()->get('flow.repository')->create([[
            'name' => 'Create Order',
            'eventName' => CheckoutOrderPlacedEvent::EVENT_NAME,
            'priority' => 1,
            'active' => true,
        ]], Context::createDefaultContext());

        static::assertNull($property->getValue($flowLoader));
    }
}
