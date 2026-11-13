<?php declare(strict_types=1);

namespace Shopware\Core\System\User\Recovery;

use Psr\Clock\ClockInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Routing\TrustedOriginUrlGenerator;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Util\RecoveryTokenHasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryCollection;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryDefinition;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryEntity;
use Shopware\Core\System\User\UserCollection;
use Shopware\Core\System\User\UserEntity;
use Shopware\Core\System\User\UserException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\RouterInterface;

#[Package('fundamentals@framework')]
class UserRecoveryService
{
    private const TOKEN_LIFETIME = 'PT2H';

    /**
     * @param EntityRepository<UserRecoveryCollection> $userRecoveryRepo
     * @param EntityRepository<UserCollection> $userRepo
     * @param EntityRepository<SalesChannelCollection> $salesChannelRepository
     *
     * @internal
     */
    public function __construct(
        private readonly EntityRepository $userRecoveryRepo,
        private readonly EntityRepository $userRepo,
        private readonly RouterInterface $router,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly SalesChannelContextServiceInterface $salesChannelContextService,
        private readonly EntityRepository $salesChannelRepository,
        private readonly ClockInterface $clock,
        private readonly RecoveryTokenHasher $hasher,
    ) {
    }

    public function generateUserRecovery(string $userEmail, Context $context): void
    {
        $userId = $this->getUserIdByEmail($userEmail, $context);

        if ($userId === null) {
            return;
        }

        $userIdCriteria = new Criteria();
        $userIdCriteria->addFilter(new EqualsFilter('userId', $userId));
        $userIdCriteria->addAssociation('user');

        $existingRecoveryId = $this->userRecoveryRepo->searchIds($userIdCriteria, $context)->firstId();
        if ($existingRecoveryId !== null) {
            $this->userRecoveryRepo->delete([['id' => $existingRecoveryId]], $context);
        }

        $token = Random::getAlphanumericString(32);

        $recoveryData = [
            'userId' => $userId,
            'hash' => $this->toStoredValue($token),
        ];

        $this->userRecoveryRepo->create([$recoveryData], $context);

        $recovery = $this->getUserRecovery($userIdCriteria, $context);

        if (!$recovery) {
            return;
        }

        try {
            $url = TrustedOriginUrlGenerator::generateAdministrationUrl($this->router);
        } catch (RoutingException $e) {
            if ($e->getErrorCode() !== RoutingException::INVALID_APP_URL) {
                throw $e;
            }

            throw UserException::invalidAppUrl((string) $e->getParameter('appUrl'));
        }

        $recoveryUrl = $url . '#/login/user-recovery/' . $token;

        $salesChannel = $this->getSalesChannel($context);

        $salesChannelContext = $this->salesChannelContextService->get(
            new SalesChannelContextServiceParameters(
                $salesChannel->getId(),
                Uuid::randomHex(),
                $salesChannel->getLanguageId(),
                $salesChannel->getCurrencyId(),
                null,
                $context,
                null,
            )
        );

        $this->dispatcher->dispatch(
            new UserRecoveryRequestEvent($recovery, $recoveryUrl, $salesChannelContext->getContext()),
            UserRecoveryRequestEvent::EVENT_NAME
        );
    }

    /**
     * @return bool whether the token belongs to a recovery that has not expired
     */
    public function checkHash(#[\SensitiveParameter] string $hash, Context $context): bool
    {
        $recovery = $this->findRecovery($hash, $context);

        return $recovery !== null && !$this->isExpired($recovery);
    }

    public function updatePassword(#[\SensitiveParameter] string $hash, #[\SensitiveParameter] string $password, Context $context): bool
    {
        $recovery = $this->findRecovery($hash, $context);
        if ($recovery === null || $this->isExpired($recovery)) {
            return false;
        }

        $updateData = [
            'id' => $recovery->getUserId(),
            'password' => $password,
        ];

        $this->userRepo->update([$updateData], $context);

        $this->deleteRecoveryForUser($recovery, $context);

        return true;
    }

    /**
     * @return UserEntity|null the user the token belongs to, null when the token is unknown or expired
     */
    public function getUserByHash(#[\SensitiveParameter] string $hash, Context $context): ?UserEntity
    {
        $recovery = $this->findRecovery($hash, $context, withUser: true);
        if ($recovery === null || $this->isExpired($recovery)) {
            return null;
        }

        return $recovery->getUser();
    }

    private function getUserIdByEmail(string $userEmail, Context $context): ?string
    {
        $criteria = new Criteria();

        $criteria->addFilter(
            new EqualsFilter('email', $userEmail)
        );

        return $this->userRepo->searchIds($criteria, $context)->firstId();
    }

    private function getUserRecovery(Criteria $criteria, Context $context): ?UserRecoveryEntity
    {
        return $this->userRecoveryRepo->search($criteria, $context)->getEntities()->first();
    }

    /**
     * Resolves the recovery for a submitted token, so every lookup by token shares one rule.
     */
    private function findRecovery(#[\SensitiveParameter] string $hash, Context $context, bool $withUser = false): ?UserRecoveryEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('hash', $this->toStoredValue($hash)));
        if ($withUser) {
            $criteria->addAssociation('user');
        }

        return $this->getUserRecovery($criteria, $context);
    }

    private function isExpired(UserRecoveryEntity $recovery): bool
    {
        $validSince = $this->clock->now()->sub(new \DateInterval(self::TOKEN_LIFETIME));
        $createdAt = $recovery->getCreatedAt();

        return $createdAt === null || $createdAt <= $validSince;
    }

    /**
     * The value `user_recovery.hash` holds for a token: the keyed digest, or the token itself before 6.8.
     */
    private function toStoredValue(#[\SensitiveParameter] string $token): string
    {
        // @deprecated tag:v6.8.0 - remove the condition, the stored value is always the digest
        if (!Feature::isActive('v6.8.0.0')) {
            return $token;
        }

        return $this->hasher->hash(UserRecoveryDefinition::ENTITY_NAME, $token);
    }

    private function deleteRecoveryForUser(UserRecoveryEntity $userRecoveryEntity, Context $context): void
    {
        $recoveryData = [
            'id' => $userRecoveryEntity->getId(),
        ];

        $this->userRecoveryRepo->delete([$recoveryData], $context);
    }

    /**
     * pick a random sales channel to form sales channel context as flow builder requires it
     */
    private function getSalesChannel(Context $context): SalesChannelEntity
    {
        $criteria = new Criteria();
        $criteria->setLimit(1);
        $criteria->addFilter(new NotEqualsFilter('typeId', Defaults::SALES_CHANNEL_TYPE_PRODUCT_COMPARISON));

        $salesChannel = $this->salesChannelRepository->search($criteria, $context)->getEntities()->first();

        if (!$salesChannel instanceof SalesChannelEntity) {
            throw UserException::salesChannelNotFound();
        }

        return $salesChannel;
    }
}
