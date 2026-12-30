<?php declare(strict_types=1);

namespace Shopware\Core\System\User\Recovery;

use Shopware\Core\Defaults;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\User\UserCollection;
use Shopware\Core\System\User\UserEntity;
use Shopware\Core\System\User\UserException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

#[Package('fundamentals@framework')]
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
        private readonly SalesChannelContextService $salesChannelContextService,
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

        $recoveryUrl = $this->buildAdministrationUrl() . '#/login/user-recovery/' . $token;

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

    public function checkHash(#[\SensitiveParameter] string $hash, Context $context): bool
    {
        return $this->checkToken($hash, $context);
    }

    public function checkToken(#[\SensitiveParameter] string $token, Context $context): bool
    {
        return $this->storage->findRecovery($token) !== null;
    }

    public function updatePassword(#[\SensitiveParameter] string $hash, #[\SensitiveParameter] string $password, Context $context): bool
    {
        return $this->storage->claim($hash, function (string $userId) use ($password, $context): void {
            $this->userRepo->update([['id' => $userId, 'password' => $password]], $context);
        });
    }

    public function getUserByHash(#[\SensitiveParameter] string $hash, Context $context): ?UserEntity
    {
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

    private function buildAdministrationUrl(): string
    {
        if (Request::getTrustedHosts() === []) {
            // The router takes the host from the incoming request, which Symfony only validates against
            // configured trusted hosts. Without them the host can't be trusted, because it's client provided,
            // therefore we fall back to use the APP_URL.
            return $this->buildAdministrationUrlFromAppUrl();
        }

        try {
            return $this->router->generate('administration.index', [], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (RouteNotFoundException) {
            // fallback if admin bundle is not installed, the url should work once the bundle is installed
            return $this->buildAdministrationUrlFromAppUrl();
        }
    }

    private function buildAdministrationUrlFromAppUrl(): string
    {
        $appUrl = rtrim((string) EnvironmentHelper::getVariable('APP_URL', ''), '/');

        if (!filter_var($appUrl, \FILTER_VALIDATE_URL) || !\in_array(parse_url($appUrl, \PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw UserException::invalidAppUrl($appUrl);
        }

        $pathName = trim((string) EnvironmentHelper::getVariable('SHOPWARE_ADMINISTRATION_PATH_NAME', 'admin'), '/');

        return $appUrl . '/' . $pathName;
    }

    /**
     * pick a random sales channel to form sales channel context as flow builder requires it
     */
    private function getSalesChannel(Context $context): SalesChannelEntity
    {
        $criteria = new Criteria();
        $criteria->setLimit(1);
        $criteria->addFilter(new NotFilter(MultiFilter::CONNECTION_AND, [new EqualsFilter('typeId', Defaults::SALES_CHANNEL_TYPE_PRODUCT_COMPARISON)]));

        $salesChannel = $this->salesChannelRepository->search($criteria, $context)->first();

        if (!$salesChannel instanceof SalesChannelEntity) {
            throw UserException::salesChannelNotFound();
        }

        return $salesChannel;
    }
}
