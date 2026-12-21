<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerRecovery\CustomerRecoveryCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerRecovery\CustomerRecoveryDefinition;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerRecovery\CustomerRecoveryEntity;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Checkout\Customer\Event\CustomerAccountRecoverRequestEvent;
use Shopware\Core\Checkout\Customer\Event\PasswordRecoveryUrlEvent;
use Shopware\Core\Checkout\Customer\Service\CustomerRecoveryService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\RecoveryTokenHasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CustomerRecoveryService::class)]
class CustomerRecoveryServiceTest extends TestCase
{
    private const STOREFRONT_URL = 'https://shop.example';

    private const TOKEN = 'Ynp1oKlXNlLRnjTHVCXBSLnFmQCLLbNe';

    private RecoveryTokenHasher $hasher;

    private EventDispatcher $dispatcher;

    private SystemConfigService&Stub $systemConfig;

    private MockClock $clock;

    private SalesChannelContext $context;

    protected function setUp(): void
    {
        $this->hasher = new RecoveryTokenHasher('secret', CustomerRecoveryDefinition::ENTITY_NAME);
        $this->dispatcher = new EventDispatcher();
        $this->systemConfig = static::createStub(SystemConfigService::class);
        $this->clock = new MockClock('2026-11-11 12:00:00');
        $this->context = Generator::generateSalesChannelContext();
        $this->context->getSalesChannel()->setTranslated(['name' => 'Example shop']);
    }

    public function testGenerateRecoveryStoresTheFingerprintAndMailsThePlaintextToken(): void
    {
        $recovery = $this->createRecovery();
        $customerRepository = $this->createCustomerRepository($recovery->getCustomerId());
        $repository = new StaticEntityRepository([
            ['existing-recovery-id'],
            new CustomerRecoveryCollection([$recovery]),
        ], new CustomerRecoveryDefinition());

        $urlEvent = null;
        $this->dispatcher->addListener(PasswordRecoveryUrlEvent::class, static function (PasswordRecoveryUrlEvent $event) use (&$urlEvent): void {
            $urlEvent = $event;
        });
        $requestEvent = null;
        $this->dispatcher->addListener(CustomerAccountRecoverRequestEvent::EVENT_NAME, static function (CustomerAccountRecoverRequestEvent $event) use (&$requestEvent): void {
            $requestEvent = $event;
        });

        $this->createService($repository, $customerRepository)->generateRecovery($recovery->getCustomerId(), $this->context, self::STOREFRONT_URL . '/');

        static::assertSame([[['id' => 'existing-recovery-id']]], $repository->deletes);

        static::assertInstanceOf(PasswordRecoveryUrlEvent::class, $urlEvent);
        $token = $urlEvent->getHash();
        static::assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', $token);
        static::assertSame(self::STOREFRONT_URL . '/', $urlEvent->getStorefrontUrl());
        static::assertSame($recovery, $urlEvent->getCustomerRecovery());

        static::assertCount(1, $repository->creates);
        $created = $repository->creates[0][0];
        static::assertSame($recovery->getCustomerId(), $created['customerId']);
        static::assertSame($this->hasher->fingerprint($token), $created['hash']);
        static::assertNotSame($token, $created['hash']);
        static::assertSame([$created['id']], $repository->searchedCriteria[1]->getIds());

        static::assertInstanceOf(CustomerAccountRecoverRequestEvent::class, $requestEvent);
        static::assertSame(self::STOREFRONT_URL . '/account/recover/password?hash=' . $token, $requestEvent->getResetUrl());
        static::assertSame($recovery, $requestEvent->getCustomerRecovery());
        static::assertSame($this->context, $requestEvent->getSalesChannelContext());
    }

    public function testGenerateRecoveryDeletesNothingWhenTheCustomerHasNoRecovery(): void
    {
        $recovery = $this->createRecovery();
        $repository = new StaticEntityRepository([
            [],
            new CustomerRecoveryCollection([$recovery]),
        ], new CustomerRecoveryDefinition());

        $this->createService($repository, $this->createCustomerRepository($recovery->getCustomerId()))
            ->generateRecovery($recovery->getCustomerId(), $this->context, self::STOREFRONT_URL);

        static::assertSame([], $repository->deletes);
        static::assertCount(1, $repository->creates);
    }

    public function testGenerateRecoveryUsesTheConfiguredUrlTemplateAndListenerChanges(): void
    {
        $recovery = $this->createRecovery();
        $repository = new StaticEntityRepository([
            [],
            new CustomerRecoveryCollection([$recovery]),
        ], new CustomerRecoveryDefinition());

        $this->systemConfig->method('get')->willReturn('/configured?hash=%%RECOVERHASH%%');

        $configuredTemplate = null;
        $this->dispatcher->addListener(PasswordRecoveryUrlEvent::class, static function (PasswordRecoveryUrlEvent $event) use (&$configuredTemplate): void {
            $configuredTemplate = $event->getRecoveryUrl();
            $event->setRecoveryUrl('/changed-by-listener?token=%%RECOVERHASH%%');
        });
        $resetUrl = null;
        $this->dispatcher->addListener(CustomerAccountRecoverRequestEvent::EVENT_NAME, static function (CustomerAccountRecoverRequestEvent $event) use (&$resetUrl): void {
            $resetUrl = $event->getResetUrl();
        });

        $this->createService($repository, $this->createCustomerRepository($recovery->getCustomerId()))
            ->generateRecovery($recovery->getCustomerId(), $this->context, self::STOREFRONT_URL);

        static::assertSame('/configured?hash=%%RECOVERHASH%%', $configuredTemplate);
        static::assertIsString($resetUrl);
        static::assertStringStartsWith(self::STOREFRONT_URL . '/changed-by-listener?token=', $resetUrl);
        static::assertStringNotContainsString('%%RECOVERHASH%%', $resetUrl);
    }

    public function testGenerateRecoveryRejectsAnUnknownCustomer(): void
    {
        $customerId = Uuid::randomHex();
        $repository = new StaticEntityRepository([], new CustomerRecoveryDefinition());
        $service = $this->createService($repository, new StaticEntityRepository([[]], new CustomerDefinition()));

        $this->expectExceptionObject(CustomerException::customerNotFoundByIdException($customerId));

        try {
            $service->generateRecovery($customerId, $this->context, self::STOREFRONT_URL);
        } finally {
            static::assertSame([], $repository->creates);
        }
    }

    public function testIsTokenExpiredLooksUpTheFingerprintOfTheSubmittedToken(): void
    {
        $recovery = $this->createRecovery();
        $recovery->setCreatedAt(new \DateTimeImmutable('2026-11-11 11:00:00'));
        $repository = new StaticEntityRepository([
            new CustomerRecoveryCollection([$recovery]),
        ], new CustomerRecoveryDefinition());

        static::assertFalse($this->createService($repository)->isTokenExpired(self::TOKEN, Context::createDefaultContext()));

        static::assertEquals([new EqualsFilter('hash', $this->hasher->fingerprint(self::TOKEN))], $repository->searchedCriteria[0]->getFilters());
    }

    public function testRejectsAnInexactMatchReturnedByTheRepository(): void
    {
        $recovery = $this->createRecovery();
        $recovery->setCreatedAt(new \DateTimeImmutable('2026-11-11 11:00:00'));
        $repository = new StaticEntityRepository([
            new CustomerRecoveryCollection([$recovery]),
        ], new CustomerRecoveryDefinition());

        $this->expectExceptionObject(CustomerException::customerNotFoundByHash());
        $this->createService($repository)->isTokenExpired(strtolower(self::TOKEN), Context::createDefaultContext());
    }

    public function testIsTokenExpiredThrowsForAnUnknownToken(): void
    {
        $repository = new StaticEntityRepository([
            new CustomerRecoveryCollection([]),
        ], new CustomerRecoveryDefinition());

        $this->expectExceptionObject(CustomerException::customerNotFoundByHash());

        $this->createService($repository)->isTokenExpired('unknown', Context::createDefaultContext());
    }

    /**
     * @return iterable<string, array{?\DateTimeImmutable, bool}>
     */
    public static function expiryProvider(): iterable
    {
        yield 'created just now is valid' => [new \DateTimeImmutable('2026-11-11 12:00:00'), false];
        yield 'created one second before the lifetime ends is valid' => [new \DateTimeImmutable('2026-11-11 10:00:01'), false];
        yield 'created exactly two hours ago is expired' => [new \DateTimeImmutable('2026-11-11 10:00:00'), true];
        yield 'unknown creation time counts as expired' => [null, true];
    }

    #[DataProvider('expiryProvider')]
    public function testIsTokenExpired(?\DateTimeImmutable $createdAt, bool $expected): void
    {
        $recovery = $this->createRecovery();
        if ($createdAt !== null) {
            $recovery->setCreatedAt($createdAt);
        }

        $repository = new StaticEntityRepository([
            new CustomerRecoveryCollection([$recovery]),
        ], new CustomerRecoveryDefinition());

        static::assertSame($expected, $this->createService($repository)->isTokenExpired(self::TOKEN, Context::createDefaultContext()));
    }

    public function testResetPasswordUpdatesTheCustomerAndDeletesTheRecovery(): void
    {
        $recovery = $this->createRecovery();
        $recovery->setCreatedAt(new \DateTimeImmutable('2026-11-11 11:00:00'));
        $customer = $recovery->getCustomer();
        static::assertNotNull($customer);
        $customer->setDoubleOptInRegistration(false);

        $recoveryRepository = new StaticEntityRepository([
            new CustomerRecoveryCollection([$recovery]),
        ], new CustomerRecoveryDefinition());
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());

        $result = $this->createService($recoveryRepository, $customerRepository)->resetPassword(self::TOKEN, 'newPass123!', Context::createDefaultContext());

        static::assertSame($customer, $result);
        static::assertSame([[[
            'id' => $customer->getId(),
            'password' => 'newPass123!',
            'legacyPassword' => null,
            'legacyEncoder' => null,
        ]]], $customerRepository->updates);
        static::assertSame([[['id' => $recovery->getId()]]], $recoveryRepository->deletes);
    }

    public function testResetPasswordConfirmsAPendingDoubleOptInRegistration(): void
    {
        $recovery = $this->createRecovery();
        $recovery->setCreatedAt(new \DateTimeImmutable('2026-11-11 11:00:00'));
        $customer = $recovery->getCustomer();
        static::assertNotNull($customer);
        $customer->setDoubleOptInRegistration(true);

        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());

        $this->createService(new StaticEntityRepository([
            new CustomerRecoveryCollection([$recovery]),
        ], new CustomerRecoveryDefinition()), $customerRepository)->resetPassword(self::TOKEN, 'newPass123!', Context::createDefaultContext());

        static::assertEquals($this->clock->now(), $customerRepository->updates[0][0]['doubleOptInConfirmDate']);
    }

    public function testResetPasswordKeepsAnExistingDoubleOptInConfirmation(): void
    {
        $recovery = $this->createRecovery();
        $recovery->setCreatedAt(new \DateTimeImmutable('2026-11-11 11:00:00'));
        $customer = $recovery->getCustomer();
        static::assertNotNull($customer);
        $customer->setDoubleOptInRegistration(true);
        $customer->setDoubleOptInConfirmDate(new \DateTimeImmutable('2026-05-29 12:00:00'));

        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());

        $this->createService(new StaticEntityRepository([
            new CustomerRecoveryCollection([$recovery]),
        ], new CustomerRecoveryDefinition()), $customerRepository)->resetPassword(self::TOKEN, 'newPass123!', Context::createDefaultContext());

        static::assertArrayNotHasKey('doubleOptInConfirmDate', $customerRepository->updates[0][0]);
    }

    public function testResetPasswordRejectsAnUnknownToken(): void
    {
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        $service = $this->createService(new StaticEntityRepository([
            new CustomerRecoveryCollection([]),
        ], new CustomerRecoveryDefinition()), $customerRepository);

        $this->expectExceptionObject(CustomerException::customerRecoveryHashExpired());

        try {
            $service->resetPassword('unknown', 'newPass123!', Context::createDefaultContext());
        } finally {
            static::assertSame([], $customerRepository->updates);
        }
    }

    public function testResetPasswordRejectsAnExpiredToken(): void
    {
        $recovery = $this->createRecovery();
        $recovery->setCreatedAt(new \DateTimeImmutable('2026-11-11 09:00:00'));
        $customerRepository = new StaticEntityRepository([], new CustomerDefinition());
        $service = $this->createService(new StaticEntityRepository([
            new CustomerRecoveryCollection([$recovery]),
        ], new CustomerRecoveryDefinition()), $customerRepository);

        $this->expectExceptionObject(CustomerException::customerRecoveryHashExpired());

        try {
            $service->resetPassword(self::TOKEN, 'newPass123!', Context::createDefaultContext());
        } finally {
            static::assertSame([], $customerRepository->updates);
        }
    }

    public function testResetPasswordRejectsARecoveryWithoutCustomer(): void
    {
        $recovery = $this->createRecovery();
        $recovery->setCreatedAt(new \DateTimeImmutable('2026-11-11 11:00:00'));
        $recovery->assign(['customer' => null]);
        $service = $this->createService(new StaticEntityRepository([
            new CustomerRecoveryCollection([$recovery]),
        ], new CustomerRecoveryDefinition()));

        $this->expectExceptionObject(CustomerException::customerNotFoundByHash());

        $service->resetPassword(self::TOKEN, 'newPass123!', Context::createDefaultContext());
    }

    /**
     * @param StaticEntityRepository<CustomerRecoveryCollection> $repository
     * @param StaticEntityRepository<CustomerCollection>|null $customerRepository
     */
    private function createService(StaticEntityRepository $repository, ?StaticEntityRepository $customerRepository = null): CustomerRecoveryService
    {
        return new CustomerRecoveryService(
            $repository,
            $customerRepository ?? new StaticEntityRepository([], new CustomerDefinition()),
            $this->dispatcher,
            $this->systemConfig,
            $this->clock,
            $this->hasher,
        );
    }

    /**
     * @return StaticEntityRepository<CustomerCollection> a repository that knows the given customer
     */
    private function createCustomerRepository(string $customerId): StaticEntityRepository
    {
        return new StaticEntityRepository([[$customerId]], new CustomerDefinition());
    }

    private function createRecovery(): CustomerRecoveryEntity
    {
        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setUniqueIdentifier($customer->getId());
        $customer->setEmail('customer@example.com');
        $customer->setFirstName('Max');
        $customer->setLastName('Mustermann');

        $recovery = new CustomerRecoveryEntity();
        $recovery->setHash($this->hasher->fingerprint(self::TOKEN));
        $recovery->setId(Uuid::randomHex());
        $recovery->setUniqueIdentifier($recovery->getId());
        $recovery->setCustomerId($customer->getId());
        $recovery->setCustomer($customer);

        return $recovery;
    }
}
