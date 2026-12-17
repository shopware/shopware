<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\EventListener\Authentication;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\OAuth\AuthCodeRepository;
use Shopware\Core\Framework\Api\OAuth\RefreshTokenRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeletedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\User\UserEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 */
#[Package('framework')]
class UserCredentialsChangedSubscriber implements EventSubscriberInterface
{
    /**
     * @internal
     */
    public function __construct(
        private readonly RefreshTokenRepository $refreshTokenRepository,
        private readonly AuthCodeRepository $authCodeRepository,
        private readonly Connection $connection,
        private readonly ClockInterface $clock
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            UserEvents::USER_WRITTEN_EVENT => 'onUserWritten',
            UserEvents::USER_DELETED_EVENT => 'onUserDeleted',
        ];
    }

    public function onUserWritten(EntityWrittenEvent $event): void
    {
        foreach ($event->getWriteResults() as $writeResult) {
            $payload = $writeResult->getPayload();

            if ($writeResult->getOperation() !== EntityWriteResult::OPERATION_INSERT
                && $this->outstandingRecoveryBecameUnsafe($payload)
            ) {
                $this->invalidateRecoveries($payload['id']);
            }

            if ($this->userCredentialsChanged($payload)) {
                if ($writeResult->getOperation() !== EntityWriteResult::OPERATION_INSERT) {
                    $this->revokeUserTokens($payload['id']);
                    $this->connection->delete('mfa_proof', ['user_id' => Uuid::fromHexToBytes($payload['id'])]);
                }
                $this->updateLastUpdatedPasswordTimestamp($payload['id']);
            }
        }
    }

    public function onUserDeleted(EntityDeletedEvent $event): void
    {
        $ids = $event->getIds();

        foreach ($ids as $id) {
            $this->revokeUserTokens($id);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function userCredentialsChanged(array $payload): bool
    {
        return isset($payload['password']) || (\array_key_exists('active', $payload) && $payload['active'] === false);
    }

    /**
     * An outstanding recovery link must not survive a change that alters who may use it.
     *
     * @param array<string, mixed> $payload
     */
    private function outstandingRecoveryBecameUnsafe(array $payload): bool
    {
        return $this->userCredentialsChanged($payload) || isset($payload['email']);
    }

    private function invalidateRecoveries(string $userId): void
    {
        $this->connection->delete('user_recovery', ['user_id' => Uuid::fromHexToBytes($userId)]);
    }

    private function updateLastUpdatedPasswordTimestamp(string $userId): void
    {
        $this->connection->update('user', [
            'last_updated_password_at' => $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ], [
            'id' => Uuid::fromHexToBytes($userId),
        ]);
    }

    private function revokeUserTokens(string $userId): void
    {
        $this->refreshTokenRepository->revokeRefreshTokensForUser($userId);
        $this->authCodeRepository->revokeAuthCodesForUser($userId);
    }
}
