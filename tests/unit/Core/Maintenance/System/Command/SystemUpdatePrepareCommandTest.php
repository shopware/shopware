<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Maintenance\System\Command;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Mfa\TotpUpdateGuard;
use Shopware\Core\Framework\Update\Event\UpdatePostPrepareEvent;
use Shopware\Core\Framework\Update\Event\UpdatePrePrepareEvent;
use Shopware\Core\Maintenance\System\Command\SystemUpdatePrepareCommand;
use Shopware\Core\Test\Stub\EventDispatcher\CollectingEventDispatcher;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
#[CoversClass(SystemUpdatePrepareCommand::class)]
class SystemUpdatePrepareCommandTest extends TestCase
{
    public function testExecute(): void
    {
        $container = new ContainerBuilder();

        $eventDispatcher = new CollectingEventDispatcher();
        $container->set('event_dispatcher', $eventDispatcher);

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(1);
        $command = new SystemUpdatePrepareCommand($container, '6.5.0.0', new TotpUpdateGuard($connection));

        $tester = new CommandTester($command);

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        static::assertStringContainsString('Administration TOTP', $tester->getDisplay());

        $events = $eventDispatcher->getEvents();

        static::assertCount(2, $events);

        $preEvent = $events[0];

        static::assertInstanceOf(UpdatePrePrepareEvent::class, $preEvent);

        $postEvent = $events[1];

        static::assertInstanceOf(UpdatePostPrepareEvent::class, $postEvent);
    }
}
