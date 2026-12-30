<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Shared\MailFlow\DataProvider;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Shared\MailFlow\DataProvider\UserRecoveryProvider;
use Shopware\Core\Content\Shared\MailFlow\Event\MailFlowDataCriteriaEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryDefinition;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Standalone instead of extending AbstractProviderTestCase: the feature flag extension only honors
 * #[DisabledFeatures] on the class declaring the test method, and the base class declares them final.
 *
 * @internal
 *
 * @deprecated tag:v6.8.0 - Remove with UserRecoveryProvider.
 */
#[Package('after-sales')]
#[CoversClass(UserRecoveryProvider::class)]
#[DisabledFeatures(['v6.8.0.0'])]
class UserRecoveryProviderTest extends TestCase
{
    public function testCanGetRepository(): void
    {
        $repository = $this->createMock(EntityRepository::class);

        $container = $this->createMock(ContainerInterface::class);
        $container
            ->expects($this->once())
            ->method('get')
            ->with(UserRecoveryDefinition::ENTITY_NAME . '.repository')
            ->willReturn($repository);

        $provider = new UserRecoveryProvider(
            static::createStub(EventDispatcherInterface::class),
            $container,
        );

        $repository
            ->expects($this->once())
            ->method('search');

        $provider->getData('some-id', Context::createDefaultContext());
    }

    public function testDispatchesCriteriaEvent(): void
    {
        $repository = static::createStub(EntityRepository::class);

        $container = static::createStub(ContainerInterface::class);
        $container
            ->method('get')
            ->willReturn($repository);

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher
            ->expects($this->once())
            ->method('dispatch')
            ->with(
                static::callback(function ($event): bool {
                    return $event instanceof MailFlowDataCriteriaEvent
                        && $event->entityName === UserRecoveryDefinition::ENTITY_NAME;
                }),
                'mail-flow.data.' . UserRecoveryDefinition::ENTITY_NAME . '.criteria.event'
            );

        $provider = new UserRecoveryProvider($eventDispatcher, $container);

        $provider->getCriteria('some-id', Context::createDefaultContext());
    }

    public function testLoadsExpectedAssociations(): void
    {
        $provider = new UserRecoveryProvider(
            static::createStub(EventDispatcherInterface::class),
            static::createStub(ContainerInterface::class),
        );

        $criteria = $provider->getCriteria('some-id', Context::createDefaultContext());

        static::assertArrayHasKey('user', $criteria->getAssociations());
    }
}
