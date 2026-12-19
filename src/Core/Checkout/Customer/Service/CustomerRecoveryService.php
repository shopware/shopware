<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Customer\Service;

use Psr\Clock\ClockInterface;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerRecovery\CustomerRecoveryCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerRecovery\CustomerRecoveryEntity;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Checkout\Customer\Event\CustomerAccountRecoverRequestEvent;
use Shopware\Core\Checkout\Customer\Event\PasswordRecoveryUrlEvent;
use Shopware\Core\Checkout\Customer\Exception\CustomerNotFoundByHashException;
use Shopware\Core\Checkout\Customer\Exception\CustomerRecoveryHashExpiredException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Util\RecoveryTokenHasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Issues and redeems customer password recovery tokens.
 *
 * Call `generateRecovery()` when you have already resolved the customer yourself, for example after creating
 * one from an import, a point of sale, or a guest conversion. It replaces the customer's current recovery,
 * stores the new token, builds the reset URL and dispatches `CustomerAccountRecoverRequestEvent`, which sends
 * the mail. With `v6.8.0.0` active only a keyed fingerprint of the token is stored: the plaintext token then
 * exists only inside that URL and in `PasswordRecoveryUrlEvent`, and cannot be read back from the entity.
 *
 * Call `isTokenExpired()` to check a token a customer submits, and `resetPassword()` to redeem it.
 * The token is single use: a successful reset deletes the recovery.
 *
 * @final
 */
#[Package('checkout')]
class CustomerRecoveryService
{
    private const TOKEN_LENGTH = 32;

    private const TOKEN_LIFETIME = 'PT2H';

    private const DEFAULT_URL_TEMPLATE = '/account/recover/password?hash=%%RECOVERHASH%%';

    /**
     * @internal
     *
     * @param EntityRepository<CustomerRecoveryCollection> $customerRecoveryRepository
     * @param EntityRepository<CustomerCollection> $customerRepository
     */
    public function __construct(
        private readonly EntityRepository $customerRecoveryRepository,
        private readonly EntityRepository $customerRepository,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly SystemConfigService $systemConfigService,
        private readonly ClockInterface $clock,
        private readonly RecoveryTokenHasher $hasher,
    ) {
    }

    /**
     * @param string $customerId the id of an existing customer.
     * @param string $storefrontUrl the sales channel domain the reset URL is built on. The service trusts it;
     *                              the Store API route validates the one a client sends against the sales
     *                              channel domains before calling.
     *
     * @throws CustomerException when no customer with the given id exists
     */
    public function generateRecovery(string $customerId, SalesChannelContext $context, string $storefrontUrl): void
    {
        $repoContext = $context->getContext();

        if ($this->customerRepository->searchIds(new Criteria([$customerId]), $repoContext)->firstId() === null) {
            throw CustomerException::customerNotFoundByIdException($customerId);
        }

        $existingCriteria = (new Criteria())->addFilter(new EqualsFilter('customerId', $customerId));
        $existingRecoveryId = $this->customerRecoveryRepository->searchIds($existingCriteria, $repoContext)->firstId();
        if ($existingRecoveryId !== null) {
            $this->customerRecoveryRepository->delete([['id' => $existingRecoveryId]], $repoContext);
        }

        $token = Random::getAlphanumericString(self::TOKEN_LENGTH);
        $recoveryId = Uuid::randomHex();

        $this->customerRecoveryRepository->create([[
            'id' => $recoveryId,
            'customerId' => $customerId,
            'hash' => $this->hasher->fingerprint($token),
        ]], $repoContext);

        $criteria = (new Criteria([$recoveryId]))->addAssociation('customer.salutation');
        $recovery = $this->customerRecoveryRepository->search($criteria, $repoContext)->getEntities()->first();
        \assert($recovery !== null, 'the recovery was written in this request');

        $resetUrl = $this->buildResetUrl($context, $token, $storefrontUrl, $recovery);

        $this->eventDispatcher->dispatch(
            new CustomerAccountRecoverRequestEvent($context, $recovery, $resetUrl),
            CustomerAccountRecoverRequestEvent::EVENT_NAME
        );
    }

    /**
     * @throws CustomerNotFoundByHashException when no recovery matches the token
     */
    public function isTokenExpired(#[\SensitiveParameter] string $token, Context $context): bool
    {
        $recovery = $this->findByToken($token, $context);
        if (!$recovery) {
            throw CustomerException::customerNotFoundByHash();
        }

        return $this->isExpired($recovery);
    }

    /**
     * Sets the new password, clears a legacy password, confirms a pending double opt-in registration
     * and deletes the recovery, so the token cannot be used twice.
     *
     * A token that is unknown, already used or expired is reported as expired: the row of a used token
     * is deleted, so the service cannot tell it from one that never existed.
     *
     * @throws CustomerRecoveryHashExpiredException when the token is unknown, already used or expired
     * @throws CustomerNotFoundByHashException when the customer behind a valid token no longer exists
     *
     * @return CustomerEntity the customer whose password was reset
     */
    public function resetPassword(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $newPassword, Context $context): CustomerEntity
    {
        $recovery = $this->findByToken($token, $context);
        if (!$recovery || $this->isExpired($recovery)) {
            throw CustomerException::customerRecoveryHashExpired();
        }

        $customer = $recovery->getCustomer();
        if (!$customer) {
            throw CustomerException::customerNotFoundByHash();
        }

        $customerData = [
            'id' => $customer->getId(),
            'password' => $newPassword,
            'legacyPassword' => null,
            'legacyEncoder' => null,
        ];

        if ($customer->getDoubleOptInRegistration() && $customer->getDoubleOptInConfirmDate() === null) {
            $customerData['doubleOptInConfirmDate'] = $this->clock->now();
        }

        $this->customerRepository->update([$customerData], $context);
        $this->customerRecoveryRepository->delete([['id' => $recovery->getId()]], $context);

        return $customer;
    }

    private function findByToken(#[\SensitiveParameter] string $token, Context $context): ?CustomerRecoveryEntity
    {
        $fingerprint = $this->hasher->fingerprint($token);
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('hash', $fingerprint));
        $criteria->addAssociation('customer');

        $recovery = $this->customerRecoveryRepository->search($criteria, $context)->getEntities()->first();

        // The database collation can match a different spelling of the stored token.
        if ($recovery === null || !hash_equals($recovery->getHash(), $fingerprint)) {
            return null;
        }

        return $recovery;
    }

    private function isExpired(CustomerRecoveryEntity $recovery): bool
    {
        $createdAt = $recovery->getCreatedAt();
        if ($createdAt === null) {
            return true;
        }

        $validSince = $this->clock->now()->sub(new \DateInterval(self::TOKEN_LIFETIME));

        return $createdAt <= $validSince;
    }

    private function buildResetUrl(
        SalesChannelContext $context,
        #[\SensitiveParameter]
        string $token,
        string $storefrontUrl,
        CustomerRecoveryEntity $recovery
    ): string {
        $urlTemplate = $this->systemConfigService->get('core.loginRegistration.pwdRecoverUrl', $context->getSalesChannelId());
        if (!\is_string($urlTemplate)) {
            $urlTemplate = self::DEFAULT_URL_TEMPLATE;
        }

        $urlEvent = new PasswordRecoveryUrlEvent($context, $urlTemplate, $token, $storefrontUrl, $recovery);
        $this->eventDispatcher->dispatch($urlEvent);

        return rtrim($storefrontUrl, '/') . str_replace('%%RECOVERHASH%%', $token, $urlEvent->getRecoveryUrl());
    }
}
