<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Service\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Store\Struct\ExtensionCollection;
use Shopware\Core\Framework\Update\Event\ExtensionCompatibilitiesResolvedEvent;
use Shopware\Core\Framework\Update\Services\ExtensionCompatibility;
use Shopware\Core\Framework\Update\Struct\Version;
use Shopware\Core\Service\LifecycleManager;
use Shopware\Core\Service\ServiceLifecycle;
use Shopware\Core\Service\ServiceRegistry\Client as ServiceRegistryClient;
use Shopware\Core\Service\ServiceRegistry\ServiceEntry;
use Shopware\Core\Service\ServiceRegistry\ServiceStatus;
use Shopware\Core\Service\Subscriber\ExtensionCompatibilitiesResolvedSubscriber;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ExtensionCompatibilitiesResolvedSubscriber::class)]
class ExtensionCompatibilitiesResolvedSubscriberTest extends TestCase
{
    private ServiceRegistryClient&MockObject $serviceRegistryClient;

    private ServiceLifecycle&MockObject $serviceLifecycle;

    private LifecycleManager&Stub $lifecycleManager;

    private Version $update;

    protected function setUp(): void
    {
        $this->update = new Version([
            'version' => '6.7.0.0',
            'title' => 'Shopware 6.7.0.0',
            'body' => 'Shopware 6.7.0.0',
            'date' => new \DateTimeImmutable(),
        ]);

        $this->serviceRegistryClient = $this->createMock(ServiceRegistryClient::class);
        $this->serviceLifecycle = $this->createMock(ServiceLifecycle::class);
        $this->lifecycleManager = static::createConfiguredStub(LifecycleManager::class, ['enabled' => true]);
    }

    public function testAppConvertedIntoServiceIsMarkedAsUpdatableFuture(): void
    {
        $entry = new ServiceEntry('TestApp', 'TestApp', 'https://www.testapp.com', '/', true, ServiceStatus::ACTIVE);
        $this->serviceRegistryClient->expects($this->once())->method('getActive')->willReturn([$entry]);
        $this->serviceLifecycle->expects($this->once())->method('convertsAppOnInstall')->with($entry, '6.7.0.0')->willReturn(true);

        $event = $this->dispatch();

        static::assertCount(1, $event->compatibilities);
        static::assertSame('updatableFuture', $event->compatibilities[0]['statusName']);
        static::assertSame('With new Shopware version', $event->compatibilities[0]['statusMessage']);
        static::assertSame('yellow', $event->compatibilities[0]['statusColor']);
        static::assertNull($event->compatibilities[0]['statusVariant']);
    }

    public function testAppNotConvertedIntoServiceKeepsItsCompatibility(): void
    {
        $entry = new ServiceEntry('TestApp', 'TestApp', 'https://www.testapp.com', '/', true, ServiceStatus::ACTIVE);
        $this->serviceRegistryClient->expects($this->once())->method('getActive')->willReturn([$entry]);
        $this->serviceLifecycle->expects($this->once())->method('convertsAppOnInstall')->with($entry, '6.7.0.0')->willReturn(false);

        $this->assertCompatibilityUnchanged($this->dispatch());
    }

    public function testAppWithoutServiceKeepsItsCompatibility(): void
    {
        $this->serviceRegistryClient->expects($this->once())->method('getActive')->willReturn([]);
        $this->serviceLifecycle->expects($this->never())->method('convertsAppOnInstall');

        $this->assertCompatibilityUnchanged($this->dispatch());
    }

    public function testNothingIsMarkedWhenServicesAreDisabled(): void
    {
        $this->lifecycleManager = static::createConfiguredStub(LifecycleManager::class, ['enabled' => false]);
        $this->serviceRegistryClient->expects($this->never())->method('getActive');
        $this->serviceLifecycle->expects($this->never())->method('convertsAppOnInstall');

        $this->assertCompatibilityUnchanged($this->dispatch());
    }

    private function dispatch(): ExtensionCompatibilitiesResolvedEvent
    {
        $event = new ExtensionCompatibilitiesResolvedEvent(
            $this->update,
            new ExtensionCollection([]),
            [
                [
                    'name' => 'TestApp',
                    'managedByComposer' => false,
                    'installedVersion' => '1.0.0',
                    'statusVariant' => 'error',
                    'statusColor' => null,
                    'statusMessage' => '',
                    'statusName' => ExtensionCompatibility::PLUGIN_COMPATIBILITY_NOT_IN_STORE,
                ],
            ],
            Context::createDefaultContext(),
        );

        (new ExtensionCompatibilitiesResolvedSubscriber($this->serviceRegistryClient, $this->serviceLifecycle, $this->lifecycleManager))->markAppsWithServiceAsCompatible($event);

        return $event;
    }

    private function assertCompatibilityUnchanged(ExtensionCompatibilitiesResolvedEvent $event): void
    {
        static::assertCount(1, $event->compatibilities);
        static::assertSame('notInStore', $event->compatibilities[0]['statusName']);
        static::assertSame('', $event->compatibilities[0]['statusMessage']);
        static::assertNull($event->compatibilities[0]['statusColor']);
        static::assertSame('error', $event->compatibilities[0]['statusVariant']);
    }
}
