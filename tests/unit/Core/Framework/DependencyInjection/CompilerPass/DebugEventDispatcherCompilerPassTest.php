<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DependencyInjection\CompilerPass;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\DebugEventDispatcherCompilerPass;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Event\NestedEventDispatcher;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\Debug\TraceableEventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\DataCollector\EventDataCollector;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(DebugEventDispatcherCompilerPass::class)]
class DebugEventDispatcherCompilerPassTest extends TestCase
{
    private ContainerBuilder $container;

    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
        $this->container->register('event_dispatcher', EventDispatcher::class)
            ->setPublic(true)
            ->addTag('event_dispatcher.dispatcher', ['name' => 'event_dispatcher']);
        $this->container->register(NestedEventDispatcher::class, NestedEventDispatcher::class)
            ->setDecoratedService('event_dispatcher')
            ->setArguments([new Reference(NestedEventDispatcher::class . '.inner')]);
        // the FrameworkBundle registers the debug dispatcher after the decorators of the bundles
        $this->container->register('debug.event_dispatcher', TraceableEventDispatcher::class)
            ->setDecoratedService('event_dispatcher')
            ->setArguments([new Reference('debug.event_dispatcher.inner'), new Definition(Stopwatch::class)]);
        $this->container->register('data_collector.events', EventDataCollector::class)
            ->setPublic(true)
            ->setArguments([new TaggedIteratorArgument('event_dispatcher.dispatcher', 'name')]);
        $this->container->addCompilerPass(new DebugEventDispatcherCompilerPass());
        $this->container->compile();
    }

    public function testTheListenersOfNestedEventsRunWithTheDebugEventDispatcher(): void
    {
        $dispatcher = $this->container->get('event_dispatcher');
        static::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $writtenEvents = 0;
        $dispatcher->addListener('product.written', static function () use (&$writtenEvents): void {
            ++$writtenEvents;
        });

        $dispatcher->dispatch($this->createProductWrittenContainerEvent());

        static::assertSame(1, $writtenEvents);
    }

    public function testTheProfilerCollectsTheEventsOfTheDebugEventDispatcher(): void
    {
        $dispatcher = $this->container->get('event_dispatcher');
        static::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(EntityWrittenContainerEvent::class, static function (): void {});

        $dispatcher->dispatch($this->createProductWrittenContainerEvent());

        $collector = $this->container->get('data_collector.events');
        static::assertInstanceOf(EventDataCollector::class, $collector);
        $collector->lateCollect();
        static::assertCount(1, $collector->getCalledListeners());
    }

    private function createProductWrittenContainerEvent(): EntityWrittenContainerEvent
    {
        $context = Context::createDefaultContext();

        return new EntityWrittenContainerEvent($context, new NestedEventCollection([new EntityWrittenEvent('product', [], $context)]), []);
    }
}
