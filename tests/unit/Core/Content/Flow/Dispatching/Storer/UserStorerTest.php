<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Flow\Dispatching\Storer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Event\CustomerRegisterEvent;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Content\Flow\Dispatching\Storer\ScalarValuesStorer;
use Shopware\Core\Content\Flow\Dispatching\Storer\UserStorer;
use Shopware\Core\Content\Flow\Events\BeforeLoadStorableFlowDataEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Event\UserAware;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryCollection;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryEntity;
use Shopware\Core\System\User\Recovery\UserRecoveryRecipientStruct;
use Shopware\Core\System\User\Recovery\UserRecoveryRequestEvent;
use Shopware\Core\System\User\Recovery\UserRecoveryStorage;
use Shopware\Core\System\User\Recovery\UserRecoveryStruct;
use Shopware\Core\System\User\UserEntity;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(UserStorer::class)]
class UserStorerTest extends TestCase
{
    private UserStorer $storer;

    protected function setUp(): void
    {
        $this->storer = $this->createStorer();
    }

    public function testStoreWithAware(): void
    {
        $event = static::createStub(UserRecoveryRequestEvent::class);
        $stored = [];
        $stored = $this->storer->store($event, $stored);
        static::assertArrayHasKey(UserAware::USER_RECOVERY_ID, $stored);
    }

    public function testStore(): void
    {
        $event = static::createStub(CustomerRegisterEvent::class);
        $stored = [];
        $stored = $this->storer->store($event, $stored);
        static::assertArrayNotHasKey(UserAware::USER_RECOVERY_ID, $stored);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testLegacyFlowRestoresRecoveryByRowIdForCustomMail(): void
    {
        $user = new UserEntity();
        $user->setId(Uuid::randomHex());
        $user->setFirstName('Max');
        $user->setLastName('Mustermann');
        $user->setUsername('admin');
        $recovery = new UserRecoveryEntity();
        $recovery->setId(Uuid::randomHex());
        $recovery->setUser($user);
        $context = Context::createDefaultContext();
        $event = new UserRecoveryRequestEvent(
            new UserRecoveryStruct(
                $recovery->getId(),
                $user->getId(),
                'admin',
                new \DateTimeImmutable('2026-09-17T12:00:00+00:00'),
                new UserRecoveryRecipientStruct('admin@example.com', 'Max', 'Mustermann'),
            ),
            'my-reset-url',
            $context
        );

        $repository = new StaticEntityRepository([new UserRecoveryCollection([$recovery])]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('flow.storer.user_recovery.criteria.event', static function (BeforeLoadStorableFlowDataEvent $event): void {
            $event->getCriteria()->addAssociation('user.locale');
        });
        $storer = new UserStorer($repository, $dispatcher, static::createStub(UserRecoveryStorage::class));
        $scalars = new ScalarValuesStorer();
        $stored = $storer->store($event, $scalars->store($event, []));
        static::assertSame($recovery->getId(), $stored['userRecoveryId']);

        $flow = new StorableFlow($event->getName(), $context, $stored);
        $storer->restore($flow);
        $scalars->restore($flow);
        $twig = new Environment(new ArrayLoader(['mail' => '{{ userRecovery.user.firstName }} {{ userRecovery.user.lastName }} ({{ userRecovery.user.username }}): {{ resetUrl }}']));
        static::assertSame('Max Mustermann (admin): my-reset-url', $twig->render('mail', $flow->data()));
        static::assertSame([$recovery->getId()], $repository->searchedCriteria[0]->getIds());
        static::assertTrue($repository->searchedCriteria[0]->getAssociation('user')->hasAssociation('locale'));
    }

    public function testRestoreEmptyStored(): void
    {
        $storable = new StorableFlow('name', Context::createDefaultContext());

        $this->storer->restore($storable);

        static::assertCount(0, $storable->data());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testLegacyFlowYieldsNothingWhenTheRowIsGone(): void
    {
        $dispatcher = new EventDispatcher();
        $storer = new UserStorer(
            new StaticEntityRepository([new UserRecoveryCollection([])]),
            $dispatcher,
            static::createStub(UserRecoveryStorage::class)
        );

        $storable = new StorableFlow('name', Context::createDefaultContext(), ['userRecoveryId' => Uuid::randomHex()]);
        $storer->restore($storable);

        static::assertNull($storable->getData('userRecovery'));
    }

    public function testLazyLoadResolvesTheRecoveryThroughStorageInMajorMode(): void
    {
        $recovery = new UserRecoveryStruct(
            'recovery-id',
            'user-id',
            'admin',
            new \DateTimeImmutable('2026-09-17T12:00:00+00:00'),
            new UserRecoveryRecipientStruct('admin@example.com', 'Max', 'Mustermann'),
        );

        $storage = $this->createMock(UserRecoveryStorage::class);
        $storage->expects($this->once())->method('findRecoveryById')->with('recovery-id')->willReturn($recovery);

        $storer = $this->createStorer($storage);
        $storable = new StorableFlow('name', Context::createDefaultContext(), ['userRecoveryId' => 'recovery-id']);
        $storer->restore($storable);

        static::assertSame($recovery, $storable->getData('userRecovery'));
    }

    public function testStockTemplateVariablesStillRenderInMajorMode(): void
    {
        $recovery = new UserRecoveryStruct(
            'recovery-id',
            'user-id',
            'admin',
            new \DateTimeImmutable('2026-09-17T12:00:00+00:00'),
            new UserRecoveryRecipientStruct('admin@example.com', 'Max', 'Mustermann'),
        );

        $storage = static::createStub(UserRecoveryStorage::class);
        $storage->method('findRecoveryById')->willReturn($recovery);

        $context = Context::createDefaultContext();
        $event = new UserRecoveryRequestEvent($recovery, 'my-reset-url', $context);

        $storer = $this->createStorer($storage);
        $scalars = new ScalarValuesStorer();
        $stored = $storer->store($event, $scalars->store($event, []));

        $flow = new StorableFlow($event->getName(), $context, $stored);
        $storer->restore($flow);
        $scalars->restore($flow);

        // The shape the stock templates have rendered since 6.3 must survive the entity removal.
        $twig = new Environment(new ArrayLoader(['mail' => '{{ userRecovery.user.firstName }} {{ userRecovery.user.lastName }}: {{ resetUrl }}']));
        static::assertSame('Max Mustermann: my-reset-url', $twig->render('mail', $flow->data()));
    }

    public function testAConsumedOrSupersededRecoveryIsNotDeliverableInMajorMode(): void
    {
        $storage = $this->createMock(UserRecoveryStorage::class);
        $storage->expects($this->once())->method('findRecoveryById')->willReturn(null);

        $storer = $this->createStorer($storage);
        $storable = new StorableFlow('name', Context::createDefaultContext(), ['userRecoveryId' => 'gone']);
        $storer->restore($storable);

        static::assertNull($storable->getData('userRecovery'));
    }

    public function testLazyLoadNullId(): void
    {
        $storable = new StorableFlow('name', Context::createDefaultContext(), ['userRecoveryId' => null], []);
        $this->storer->restore($storable);
        $customerGroup = $storable->getData('userRecovery');

        static::assertNull($customerGroup);
    }

    private function createStorer(?UserRecoveryStorage $storage = null): UserStorer
    {
        return new UserStorer(
            static::createStub(EntityRepository::class),
            static::createStub(EventDispatcherInterface::class),
            $storage ?? static::createStub(UserRecoveryStorage::class),
        );
    }
}
