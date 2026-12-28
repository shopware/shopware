<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\User\Recovery;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\Dispatching\Action\FlowMailVariables;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Content\Flow\Dispatching\Storer\ScalarValuesStorer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\EventData\ObjectType;
use Shopware\Core\Framework\Event\UserAware;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryDefinition;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryEntity;
use Shopware\Core\System\User\Recovery\UserRecoveryRecipientStruct;
use Shopware\Core\System\User\Recovery\UserRecoveryRequestEvent;
use Shopware\Core\System\User\Recovery\UserRecoveryStruct;
use Shopware\Core\System\User\UserEntity;
use Shopware\Core\Test\Annotation\DisabledFeatures;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
#[CoversClass(UserRecoveryRequestEvent::class)]
class UserRecoveryRequestEventTest extends TestCase
{
    public function testScalarValuesCorrectly(): void
    {
        $event = self::event();

        $storer = new ScalarValuesStorer();
        $stored = $storer->store($event, []);

        $flow = new StorableFlow('foo', Context::createDefaultContext(), $stored);

        $storer->restore($flow);

        static::assertArrayHasKey('resetUrl', $flow->data());
        static::assertSame('my-reset-url', $flow->data()['resetUrl']);
        static::assertTrue($flow->getData('sensitive'));
    }

    public function testGettersReturnTheConstructorArguments(): void
    {
        $context = Context::createDefaultContext();
        $recovery = self::recovery();

        $event = new UserRecoveryRequestEvent($recovery, 'my-reset-url', $context);

        static::assertSame(UserRecoveryRequestEvent::EVENT_NAME, $event->getName());
        static::assertSame($context, $event->getContext());
        static::assertSame('my-reset-url', $event->getResetUrl());
        static::assertSame($recovery, $event->getRecoveryData());
        static::assertSame('recovery-id', $event->getRecoveryId());
        static::assertNull($event->getSalesChannelId());
    }

    public function testGetUserIdReturnsTheUserIdInMajorMode(): void
    {
        static::assertSame('user-id', self::event()->getUserId());
    }

    /**
     * The original value never matched the UserAware contract, so it is corrected in 6.8 only.
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetUserIdStillReturnsTheRecoveryIdBeforeMajorMode(): void
    {
        static::assertSame('recovery-id', self::event()->getUserId());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testLegacyGetterRebuildsTheEntityWithoutAUsableToken(): void
    {
        $event = self::event();

        $recovery = Feature::silent('v6.8.0.0', $event->getUserRecovery(...));
        static::assertInstanceOf(UserRecoveryEntity::class, $recovery);

        static::assertSame('recovery-id', $recovery->getId());
        static::assertSame('user-id', $recovery->getUserId());
        // The token is never stored, so the legacy accessor cannot hand one out.
        static::assertSame('', $recovery->getHash());

        $user = $recovery->getUser();
        static::assertNotNull($user);
        static::assertSame('admin@example.com', $user->getEmail());
        static::assertSame('Max', $user->getFirstName());
        static::assertSame('Mustermann', $user->getLastName());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testLegacyGetterIsStableAcrossCalls(): void
    {
        $event = self::event();

        $first = Feature::silent('v6.8.0.0', $event->getUserRecovery(...));
        $second = Feature::silent('v6.8.0.0', $event->getUserRecovery(...));

        static::assertSame($first, $second);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testACallerMayStillSupplyTheLegacyEntity(): void
    {
        $user = new UserEntity();
        $user->setId('user-id');
        $user->setUsername('admin');
        $user->setEmail('admin@example.com');
        $user->setFirstName('Max');
        $user->setLastName('Mustermann');

        $entity = new UserRecoveryEntity();
        $entity->setId('recovery-id');
        $entity->setUserId('user-id');
        $entity->setUser($user);

        $event = new UserRecoveryRequestEvent($entity, 'my-reset-url', Context::createDefaultContext());

        static::assertSame($entity, Feature::silent('v6.8.0.0', $event->getUserRecovery(...)));
        static::assertSame('admin@example.com', $event->getRecoveryData()->getUser()->getEmail());
        static::assertSame('recovery-id', $event->getRecoveryId());
    }

    public function testGetAvailableDataDescribesSafeRecipientFieldsInMajorMode(): void
    {
        $data = UserRecoveryRequestEvent::getAvailableData()->toArray();

        static::assertArrayHasKey(UserAware::USER_RECOVERY, $data);
        static::assertSame(ObjectType::TYPE, $data[UserAware::USER_RECOVERY]['type']);

        $nested = $data[UserAware::USER_RECOVERY]['data']['user']['data'];
        static::assertSame(['firstName', 'lastName'], array_keys($nested));
        // The descriptor is a whitelist: the address must not leak into webhooks or mail previews.
        static::assertArrayNotHasKey('email', $nested);

        static::assertArrayHasKey(FlowMailVariables::RESET_URL, $data);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetAvailableDataStillDescribesTheEntityBeforeMajorMode(): void
    {
        $data = UserRecoveryRequestEvent::getAvailableData()->toArray();

        static::assertSame(UserRecoveryDefinition::class, $data[UserAware::USER_RECOVERY]['entityClass']);
        static::assertArrayHasKey(FlowMailVariables::RESET_URL, $data);
    }

    public function testGetMailStructBuildsTheRecipientFromTheUser(): void
    {
        static::assertSame(
            ['admin@example.com' => 'Max Mustermann'],
            self::event()->getMailStruct()->getRecipients()
        );
    }

    public function testGetMailStructKeepsTheRecipientBuiltOnTheFirstCall(): void
    {
        $event = self::event();
        $first = $event->getMailStruct();

        $first->setRecipients(['changed@example.com' => 'Changed']);

        static::assertSame($first, $event->getMailStruct());
    }

    private static function recovery(): UserRecoveryStruct
    {
        return new UserRecoveryStruct(
            'recovery-id',
            'user-id',
            'admin',
            new \DateTimeImmutable('2026-09-17T12:00:00+00:00'),
            new UserRecoveryRecipientStruct('admin@example.com', 'Max', 'Mustermann'),
        );
    }

    private static function event(): UserRecoveryRequestEvent
    {
        return new UserRecoveryRequestEvent(self::recovery(), 'my-reset-url', Context::createDefaultContext());
    }
}
