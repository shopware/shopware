<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Service\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Update\Event\UpdatePostFinishEvent;
use Shopware\Core\Service\AllServiceInstaller;
use Shopware\Core\Service\LifecycleManager;
use Shopware\Core\Service\Subscriber\SystemUpdateSubscriber;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SystemUpdateSubscriber::class)]
class SystemUpdateSubscriberTest extends TestCase
{
    public function testSyncDelegatesToLifecycleManagerAndSchedulesInstall(): void
    {
        $context = new Context(new SystemSource());
        $lifecycleManager = $this->createMock(LifecycleManager::class);
        $lifecycleManager->expects($this->once())
            ->method('sync')
            ->with($context);
        $serviceInstaller = $this->createMock(AllServiceInstaller::class);
        $serviceInstaller->expects($this->once())->method('scheduleInstall');

        $subscriber = new SystemUpdateSubscriber($lifecycleManager, $serviceInstaller, static::createStub(LoggerInterface::class));
        $subscriber->sync(new UpdatePostFinishEvent($context, '6.7.0.0', '6.7.1.0'));
    }

    public function testFailingSyncDoesNotFailTheUpdate(): void
    {
        $lifecycleManager = static::createStub(LifecycleManager::class);
        $lifecycleManager->method('sync')->willThrowException(new \RuntimeException('registry down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $subscriber = new SystemUpdateSubscriber($lifecycleManager, static::createStub(AllServiceInstaller::class), $logger);
        $subscriber->sync(new UpdatePostFinishEvent(Context::createDefaultContext(), '6.7.0.0', '6.7.1.0'));
    }
}
