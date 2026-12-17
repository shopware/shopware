<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\EventListener\Authentication;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\EventListener\Authentication\UserCredentialsChangedSubscriber;
use Shopware\Core\Framework\Api\OAuth\AuthCodeRepository;
use Shopware\Core\Framework\Api\OAuth\RefreshTokenRepository;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeletedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\User\UserDefinition;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(UserCredentialsChangedSubscriber::class)]
class UserCredentialsChangedSubscriberTest extends TestCase
{
    private const USER_ID = '018d9dcce00a704ab034ec0694981ed5';

    public function testDeactivatingUserInvalidatesTokens(): void
    {
        $subscriber = new UserCredentialsChangedSubscriber(
            $this->refreshTokenRepositoryExpectingRevocation(),
            $this->authCodeRepositoryExpectingRevocation(),
            $this->connectionExpectingTimestampUpdateAndRecoveryInvalidation(),
            new MockClock('2026-06-30 12:00:00')
        );

        $subscriber->onUserWritten($this->event([
            'id' => self::USER_ID,
            'active' => false,
        ]));
    }

    public function testActivatingUserDoesNotInvalidateTokens(): void
    {
        $refreshTokenRepository = $this->createMock(RefreshTokenRepository::class);
        $refreshTokenRepository->expects($this->never())->method('revokeRefreshTokensForUser');
        $authCodeRepository = $this->createMock(AuthCodeRepository::class);
        $authCodeRepository->expects($this->never())->method('revokeAuthCodesForUser');

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('update');
        $connection->expects($this->never())->method('delete');

        $subscriber = new UserCredentialsChangedSubscriber(
            $refreshTokenRepository,
            $authCodeRepository,
            $connection,
            new MockClock('2026-06-30 12:00:00')
        );

        $subscriber->onUserWritten($this->event([
            'id' => self::USER_ID,
            'active' => true,
        ]));
    }

    public function testChangingPasswordStillInvalidatesTokens(): void
    {
        $subscriber = new UserCredentialsChangedSubscriber(
            $this->refreshTokenRepositoryExpectingRevocation(),
            $this->authCodeRepositoryExpectingRevocation(),
            $this->connectionExpectingTimestampUpdateAndRecoveryInvalidation(),
            new MockClock('2026-06-30 12:00:00')
        );

        $subscriber->onUserWritten($this->event([
            'id' => self::USER_ID,
            'password' => 'changed',
        ]));
    }

    public function testChangingEmailInvalidatesOutstandingRecoveryOnly(): void
    {
        $refreshTokenRepository = $this->createMock(RefreshTokenRepository::class);
        $refreshTokenRepository->expects($this->never())->method('revokeRefreshTokensForUser');
        $authCodeRepository = $this->createMock(AuthCodeRepository::class);
        $authCodeRepository->expects($this->never())->method('revokeAuthCodesForUser');

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('update');
        $connection
            ->expects($this->once())
            ->method('delete')
            ->with('user_recovery', ['user_id' => Uuid::fromHexToBytes(self::USER_ID)]);

        $subscriber = new UserCredentialsChangedSubscriber(
            $refreshTokenRepository,
            $authCodeRepository,
            $connection,
            new MockClock('2026-06-30 12:00:00')
        );

        $subscriber->onUserWritten($this->event([
            'id' => self::USER_ID,
            'email' => 'changed@example.com',
        ]));
    }

    public function testCreatingUserDoesNotInvalidateTokens(): void
    {
        $refreshTokenRepository = $this->createMock(RefreshTokenRepository::class);
        $refreshTokenRepository->expects($this->never())->method('revokeRefreshTokensForUser');
        $authCodeRepository = $this->createMock(AuthCodeRepository::class);
        $authCodeRepository->expects($this->never())->method('revokeAuthCodesForUser');

        $subscriber = new UserCredentialsChangedSubscriber(
            $refreshTokenRepository,
            $authCodeRepository,
            $this->connectionExpectingTimestampUpdate(),
            new MockClock('2026-06-30 12:00:00')
        );

        $subscriber->onUserWritten(new EntityWrittenEvent(
            UserDefinition::ENTITY_NAME,
            [new EntityWriteResult(self::USER_ID, [
                'id' => self::USER_ID,
                'password' => 'initial-password',
                'active' => true,
            ], UserDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT)],
            Context::createDefaultContext()
        ));
    }

    public function testDeletingUserInvalidatesTokens(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('update');
        $connection->expects($this->never())->method('delete');

        $subscriber = new UserCredentialsChangedSubscriber(
            $this->refreshTokenRepositoryExpectingRevocation(),
            $this->authCodeRepositoryExpectingRevocation(),
            $connection,
            new MockClock('2026-06-30 12:00:00')
        );

        $subscriber->onUserDeleted(new EntityDeletedEvent(
            UserDefinition::ENTITY_NAME,
            [new EntityWriteResult(self::USER_ID, [], UserDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_DELETE)],
            Context::createDefaultContext()
        ));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function event(array $payload): EntityWrittenEvent
    {
        return new EntityWrittenEvent(
            UserDefinition::ENTITY_NAME,
            [new EntityWriteResult(self::USER_ID, $payload, UserDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE)],
            Context::createDefaultContext()
        );
    }

    private function refreshTokenRepositoryExpectingRevocation(): RefreshTokenRepository
    {
        $refreshTokenRepository = $this->createMock(RefreshTokenRepository::class);
        $refreshTokenRepository
            ->expects($this->once())
            ->method('revokeRefreshTokensForUser')
            ->with(self::USER_ID);

        return $refreshTokenRepository;
    }

    private function authCodeRepositoryExpectingRevocation(): AuthCodeRepository
    {
        $authCodeRepository = $this->createMock(AuthCodeRepository::class);
        $authCodeRepository
            ->expects($this->once())
            ->method('revokeAuthCodesForUser')
            ->with(self::USER_ID);

        return $authCodeRepository;
    }

    private function connectionExpectingTimestampUpdate(): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('update')
            ->with(
                'user',
                ['last_updated_password_at' => '2026-06-30 12:00:00.000'],
                ['id' => Uuid::fromHexToBytes(self::USER_ID)]
            );
        $connection->expects($this->never())->method('delete');

        return $connection;
    }

    private function connectionExpectingTimestampUpdateAndRecoveryInvalidation(): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('update')
            ->with(
                'user',
                ['last_updated_password_at' => '2026-06-30 12:00:00.000'],
                ['id' => Uuid::fromHexToBytes(self::USER_ID)]
            );
        $connection
            ->expects($this->exactly(2))
            ->method('delete')
            ->with(static::logicalOr(static::equalTo('user_recovery'), static::equalTo('mfa_proof')), ['user_id' => Uuid::fromHexToBytes(self::USER_ID)]);

        return $connection;
    }
}
