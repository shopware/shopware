<?php declare(strict_types=1);

namespace Shopware\Core\System\User\Recovery;

use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\Deprecation\BCChange\BecomesInternal;
use Shopware\Core\Framework\Deprecation\BCChange\ParameterNameChange;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Routing\TrustedOriginUrlGenerator;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\User\UserCollection;
use Shopware\Core\System\User\UserEntity;
use Shopware\Core\System\User\UserException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * @final
 */
#[Package('fundamentals@framework')]
#[BecomesInternal(version: 'v6.8.0')]
class UserRecoveryService
{
    private const TOKEN_LENGTH = 32;

    /**
     * @param EntityRepository<UserCollection> $userRepo
     * @param EntityRepository<SalesChannelCollection> $salesChannelRepository
     *
     * @internal
     */
    public function __construct(
        private readonly UserRecoveryStorage $storage,
        private readonly EntityRepository $userRepo,
        private readonly RouterInterface $router,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly SalesChannelContextServiceInterface $salesChannelContextService,
        private readonly EntityRepository $salesChannelRepository,
    ) {
    }

    public function generateUserRecovery(#[\SensitiveParameter] string $userEmail, Context $context): void
    {
        $userId = $this->getUserIdByEmail($userEmail, $context);

        if ($userId === null) {
            return;
        }

        $token = Random::getAlphanumericString(self::TOKEN_LENGTH);

        $recovery = $this->storage->issueToken($userId, $token);

        if ($recovery === null) {
            return;
        }

        try {
            $recoveryUrl = TrustedOriginUrlGenerator::generateAdministrationUrl($this->router, 'login/user-recovery/' . $token);
        } catch (RoutingException $e) {
            if ($e->getErrorCode() !== RoutingException::INVALID_APP_URL) {
                throw $e;
            }

            throw UserException::invalidAppUrl((string) $e->getParameter('appUrl'));
        }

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
     * @deprecated tag:v6.8.0 - Will be removed, use checkToken() instead
     */
    public function checkHash(#[\SensitiveParameter] string $hash, Context $context): bool
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0', 'checkToken()')
        );

        return $this->checkToken($hash, $context);
    }

    public function checkToken(#[\SensitiveParameter] string $token, Context $context): bool
    {
        return $this->storage->findRecovery($token) !== null;
    }

    #[ParameterNameChange(version: 'v6.8.0', parameterName: 'hash', newName: 'token')]
    public function updatePassword(#[\SensitiveParameter] string $hash, #[\SensitiveParameter] string $password, Context $context): bool
    {
        return $this->storage->claim($hash, function (string $userId) use ($password, $context): void {
            $this->userRepo->update([['id' => $userId, 'password' => $password]], $context);
        });
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed, use getRecoveryByToken() instead, which returns the recovery without loading the user entity
     */
    public function getUserByHash(#[\SensitiveParameter] string $hash, Context $context): ?UserEntity
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0', 'getRecoveryByToken()')
        );

        $recovery = $this->storage->findRecovery($hash);

        if ($recovery === null) {
            return null;
        }

        return $this->userRepo->search(new Criteria([$recovery->getUserId()]), $context)->getEntities()->first();
    }

    public function getRecoveryByToken(#[\SensitiveParameter] string $token): ?UserRecoveryStruct
    {
        return $this->storage->findRecovery($token);
    }

    private function getUserIdByEmail(#[\SensitiveParameter] string $userEmail, Context $context): ?string
    {
        $criteria = new Criteria();

        $criteria->addFilter(
            new EqualsFilter('email', $userEmail)
        );

        return $this->userRepo->searchIds($criteria, $context)->firstId();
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
