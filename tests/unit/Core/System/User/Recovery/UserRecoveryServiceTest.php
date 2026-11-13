<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\User\Recovery;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Util\RecoveryTokenHasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryCollection;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryDefinition;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryEntity;
use Shopware\Core\System\User\Recovery\UserRecoveryRequestEvent;
use Shopware\Core\System\User\Recovery\UserRecoveryService;
use Shopware\Core\System\User\UserCollection;
use Shopware\Core\System\User\UserDefinition;
use Shopware\Core\System\User\UserEntity;
use Shopware\Core\System\User\UserException;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
#[CoversClass(UserRecoveryService::class)]
class UserRecoveryServiceTest extends TestCase
{
    use EnvTestBehaviour;

    private const HASH = 'Ynp1oKlXNlLRnjTHVCXBSLnFmQCLLbNe';

    private RecoveryTokenHasher $hasher;

    protected function setUp(): void
    {
        $this->hasher = new RecoveryTokenHasher('secret');
        Request::setTrustedHosts([]);
        $this->setEnvVars([
            'APP_URL' => 'https://shop.example.com',
            'SHOPWARE_ADMINISTRATION_PATH_NAME' => null,
        ]);
    }

    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
    }

    public function testGenerateUserRecoveryUserNotFound(): void
    {
        $router = static::createStub(RouterInterface::class);
        $salesChannelContextService = static::createStub(SalesChannelContextService::class);

        $userEmail = 'nonexistent@example.com';
        $context = new Context(new SystemSource(), [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);
        $recoveryEntity = new UserRecoveryEntity();
        $recoveryEntity->setUniqueIdentifier(Uuid::randomHex());

        $userRepository = new StaticEntityRepository([
            [],
        ], new UserDefinition());

        $recoveryRepository = new StaticEntityRepository([
            new UserRecoveryCollection([$recoveryEntity]),
            new UserRecoveryCollection([$recoveryEntity]),
        ], new UserRecoveryDefinition());

        $salesChannelRepository = new StaticEntityRepository([
            new SalesChannelCollection([]),
        ], new SalesChannelDefinition());

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher
            ->expects($this->never())
            ->method('dispatch');

        $service = new UserRecoveryService(
            $recoveryRepository,
            $userRepository,
            $router,
            $dispatcher,
            $salesChannelContextService,
            $salesChannelRepository,
            new NativeClock(),
            $this->hasher,
        );

        $service->generateUserRecovery($userEmail, $context);
        static::assertCount(0, $recoveryRepository->creates);
        static::assertCount(0, $recoveryRepository->deletes);
    }

    public function testGenerateUserRecoveryWithNoSalesChannel(): void
    {
        $router = static::createStub(RouterInterface::class);
        $salesChannelContextService = static::createStub(SalesChannelContextService::class);

        $this->expectExceptionObject(UserException::salesChannelNotFound());

        $userEmail = 'existing@example.com';
        $context = new Context(new SystemSource(), [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);

        $recoveryEntity = new UserRecoveryEntity();
        $recoveryEntity->setUniqueIdentifier(Uuid::randomHex());
        $recoveryEntity->setId(Uuid::randomHex());
        $recoveryEntity->setHash(Uuid::randomHex());

        $userRepository = new StaticEntityRepository([
            [Uuid::randomHex()],
        ], new UserDefinition());

        $recoveryRepository = new StaticEntityRepository([
            [$recoveryEntity->getId()],
            new UserRecoveryCollection([$recoveryEntity]),
        ], new UserRecoveryDefinition());

        $salesChannelRepository = new StaticEntityRepository([
            new SalesChannelCollection([]),
        ], new SalesChannelDefinition());

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher
            ->expects($this->never())
            ->method('dispatch');

        $service = new UserRecoveryService(
            $recoveryRepository,
            $userRepository,
            $router,
            $dispatcher,
            $salesChannelContextService,
            $salesChannelRepository,
            new NativeClock(),
            $this->hasher,
        );

        try {
            $service->generateUserRecovery($userEmail, $context);
        } finally {
            static::assertCount(1, $recoveryRepository->creates);
            static::assertCount(1, $recoveryRepository->deletes);
        }
    }

    public function testGenerateUserRecoveryWithExistingRecovery(): void
    {
        $router = static::createStub(RouterInterface::class);
        $salesChannelContextService = $this->createMock(SalesChannelContextService::class);

        $userEmail = 'existing@example.com';
        $context = new Context(new SystemSource(), [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);
        $recoveryEntity = new UserRecoveryEntity();
        $recoveryEntity->setUniqueIdentifier(Uuid::randomHex());
        $recoveryEntity->setId(Uuid::randomHex());
        $recoveryEntity->setHash(Uuid::randomHex());
        $salesChannelEntity = new SalesChannelEntity();
        $salesChannelEntity->setUniqueIdentifier(Uuid::randomHex());
        $salesChannelEntity->setId(Uuid::randomHex());
        $salesChannelEntity->setLanguageId(Uuid::randomHex());
        $salesChannelEntity->setCurrencyId(Uuid::randomHex());

        $userRepository = new StaticEntityRepository([
            [Uuid::randomHex()],
        ], new UserDefinition());

        $recoveryRepository = new StaticEntityRepository([
            [$recoveryEntity->getId()],
            new UserRecoveryCollection([$recoveryEntity]),
        ], new UserRecoveryDefinition());

        $salesChannelRepository = new StaticEntityRepository([
            new SalesChannelCollection([$salesChannelEntity]),
        ], new SalesChannelDefinition());

        $salesChannelContextService
            ->expects($this->once())
            ->method('get')
            ->willReturn(static::createStub(SalesChannelContext::class));

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher
            ->expects($this->once())
            ->method('dispatch')
            ->with(
                static::isInstanceOf(UserRecoveryRequestEvent::class),
                UserRecoveryRequestEvent::EVENT_NAME
            );

        $service = new UserRecoveryService(
            $recoveryRepository,
            $userRepository,
            $router,
            $dispatcher,
            $salesChannelContextService,
            $salesChannelRepository,
            new NativeClock(),
            $this->hasher,
        );

        $service->generateUserRecovery($userEmail, $context);
        static::assertCount(1, $recoveryRepository->deletes);
        static::assertCount(1, $recoveryRepository->creates);
    }

    public function testGenerateUserRecoveryWithoutExistingRecovery(): void
    {
        $router = static::createStub(RouterInterface::class);
        $salesChannelContextService = $this->createMock(SalesChannelContextService::class);

        $userEmail = 'existing@example.com';
        $context = new Context(new SystemSource(), [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);
        $recoveryEntity = new UserRecoveryEntity();
        $salesChannelEntity = new SalesChannelEntity();
        $salesChannelEntity->setUniqueIdentifier(Uuid::randomHex());
        $salesChannelEntity->setId(Uuid::randomHex());
        $salesChannelEntity->setLanguageId(Uuid::randomHex());
        $salesChannelEntity->setCurrencyId(Uuid::randomHex());
        $recoveryEntity->setUniqueIdentifier(Uuid::randomHex());
        $recoveryEntity->setHash(Uuid::randomHex());

        $userRepository = new StaticEntityRepository([
            [Uuid::randomHex()],
        ], new UserDefinition());

        $recoveryRepository = new StaticEntityRepository([
            [],
            new UserRecoveryCollection([$recoveryEntity]),
        ], new UserRecoveryDefinition());

        $salesChannelRepository = new StaticEntityRepository([
            static function (Criteria $criteria, Context $context) use ($salesChannelEntity) {
                static::assertCount(1, $criteria->getFilters());
                static::assertEquals([
                    new NotEqualsFilter('typeId', Defaults::SALES_CHANNEL_TYPE_PRODUCT_COMPARISON),
                ], $criteria->getFilters());

                return new SalesChannelCollection([$salesChannelEntity]);
            },
        ], new SalesChannelDefinition());

        $salesChannelContextService
            ->expects($this->once())
            ->method('get')
            ->willReturn(static::createStub(SalesChannelContext::class));

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher
            ->expects($this->once())
            ->method('dispatch')
            ->with(
                static::isInstanceOf(UserRecoveryRequestEvent::class),
                UserRecoveryRequestEvent::EVENT_NAME
            );

        $service = new UserRecoveryService(
            $recoveryRepository,
            $userRepository,
            $router,
            $dispatcher,
            $salesChannelContextService,
            $salesChannelRepository,
            new NativeClock(),
            $this->hasher,
        );

        $service->generateUserRecovery($userEmail, $context);
        static::assertCount(0, $recoveryRepository->deletes);
        static::assertCount(1, $recoveryRepository->creates);
    }

    public function testRecoveryUrlIsGeneratedByRouterWhenTrustedHostsAreConfigured(): void
    {
        Request::setTrustedHosts(['shop.example.com']);

        $router = static::createStub(RouterInterface::class);
        $router->method('generate')->willReturn('https://shop.example.com/admin');

        $this->assertRecoveryUrl('https://shop.example.com/admin', $this->getGeneratedRecoveryUrl($router));
    }

    public function testRecoveryUrlFallsBackToAppUrlWhenAdministrationRouteIsNotRegistered(): void
    {
        Request::setTrustedHosts(['shop.example.com']);

        $router = static::createStub(RouterInterface::class);
        $router->method('generate')->willThrowException(new RouteNotFoundException());

        $this->assertRecoveryUrl('https://shop.example.com/admin', $this->getGeneratedRecoveryUrl($router));
    }

    public function testRouterIsNeverCalledWhenNoTrustedHostsAreConfigured(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $router->expects($this->never())->method('generate');

        $this->assertRecoveryUrl('https://shop.example.com/admin', $this->getGeneratedRecoveryUrl($router));
    }

    public function testAppUrlIsNotValidatedWhileTheRouterProvidesTheUrl(): void
    {
        Request::setTrustedHosts(['shop.example.com']);
        $this->setEnvVars(['APP_URL' => 'not-a-url']);

        $router = static::createStub(RouterInterface::class);
        $router->method('generate')->willReturn('https://shop.example.com/admin');

        $this->assertRecoveryUrl('https://shop.example.com/admin', $this->getGeneratedRecoveryUrl($router));
    }

    public function testRecoveryUrlThrowsWhenAppUrlIsInvalidAndAdministrationRouteIsNotRegistered(): void
    {
        Request::setTrustedHosts(['shop.example.com']);
        $this->setEnvVars(['APP_URL' => 'not-a-url']);

        $router = static::createStub(RouterInterface::class);
        $router->method('generate')->willThrowException(new RouteNotFoundException());

        $this->expectExceptionObject(UserException::invalidAppUrl('not-a-url'));

        $this->getGeneratedRecoveryUrl($router);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testRecoveryUrlUsesConfiguredAdministrationPathName(): void
    {
        $this->setEnvVars([
            'APP_URL' => 'https://shop.example.com/',
            'SHOPWARE_ADMINISTRATION_PATH_NAME' => '/backoffice/',
        ]);

        $this->assertRecoveryUrl('https://shop.example.com/backoffice', $this->getGeneratedRecoveryUrl(static::createStub(RouterInterface::class)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidAppUrlProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'no scheme' => ['shop.example.com'];
        yield 'unsupported scheme' => ['ftp://shop.example.com'];
        yield 'javascript scheme' => ['javascript://shop.example.com/%0aalert(1)'];
    }

    #[DataProvider('invalidAppUrlProvider')]
    public function testRecoveryUrlThrowsWhenAppUrlIsNotAValidHttpUrl(string $appUrl): void
    {
        $this->setEnvVars(['APP_URL' => $appUrl]);

        $this->expectExceptionObject(UserException::invalidAppUrl(rtrim($appUrl, '/')));

        $this->getGeneratedRecoveryUrl(static::createStub(RouterInterface::class));
    }

    public function testGenerateUserRecoveryStoresTheDigestOfTheMailedToken(): void
    {
        $recoveryRepository = $this->createRecoveryRepositoryForGeneration();

        $recoveryUrl = $this->getGeneratedRecoveryUrl(static::createStub(RouterInterface::class), $recoveryRepository);
        $token = substr($recoveryUrl, \strlen('https://shop.example.com/admin#/login/user-recovery/'));

        static::assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', $token);
        static::assertCount(1, $recoveryRepository->creates);
        static::assertSame(
            $this->hasher->hash(UserRecoveryDefinition::ENTITY_NAME, $token),
            $recoveryRepository->creates[0][0]['hash']
        );
    }

    /**
     * @deprecated tag:v6.8.0 - Removed with the plaintext storage of user recovery tokens
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGenerateUserRecoveryStoresTheMailedTokenBeforeV68(): void
    {
        $recoveryRepository = $this->createRecoveryRepositoryForGeneration();

        $recoveryUrl = $this->getGeneratedRecoveryUrl(static::createStub(RouterInterface::class), $recoveryRepository);
        $token = substr($recoveryUrl, \strlen('https://shop.example.com/admin#/login/user-recovery/'));

        static::assertSame($token, $recoveryRepository->creates[0][0]['hash']);
    }

    /**
     * @deprecated tag:v6.8.0 - Removed with the plaintext storage of user recovery tokens
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testCheckHashLooksUpThePlaintextTokenBeforeV68(): void
    {
        $recoveryEntity = new UserRecoveryEntity();
        $recoveryEntity->setUniqueIdentifier(Uuid::randomHex());
        $recoveryEntity->setCreatedAt(new \DateTimeImmutable());

        $recoveryRepository = new StaticEntityRepository([
            new UserRecoveryCollection([$recoveryEntity]),
        ], new UserRecoveryDefinition());

        static::assertTrue($this->createLookupService($recoveryRepository)->checkHash(self::HASH, Context::createDefaultContext()));

        static::assertEquals([new EqualsFilter('hash', self::HASH)], $recoveryRepository->searchedCriteria[0]->getFilters());
    }

    public function testCheckHashLooksUpTheDigestOfTheSubmittedToken(): void
    {
        $recoveryEntity = new UserRecoveryEntity();
        $recoveryEntity->setUniqueIdentifier(Uuid::randomHex());
        $recoveryEntity->setCreatedAt(new \DateTimeImmutable());

        $recoveryRepository = new StaticEntityRepository([
            new UserRecoveryCollection([$recoveryEntity]),
        ], new UserRecoveryDefinition());

        static::assertTrue($this->createLookupService($recoveryRepository)->checkHash(self::HASH, Context::createDefaultContext()));

        static::assertEquals(
            [new EqualsFilter('hash', $this->hasher->hash(UserRecoveryDefinition::ENTITY_NAME, self::HASH))],
            $recoveryRepository->searchedCriteria[0]->getFilters()
        );
    }

    public function testCheckHashRejectsAnExpiredToken(): void
    {
        $recoveryEntity = new UserRecoveryEntity();
        $recoveryEntity->setUniqueIdentifier(Uuid::randomHex());
        $recoveryEntity->setCreatedAt(new \DateTimeImmutable('2026-11-11 10:00:00'));

        $service = $this->createLookupService(new StaticEntityRepository([
            new UserRecoveryCollection([$recoveryEntity]),
        ], new UserRecoveryDefinition()), new MockClock('2026-11-11 12:00:00'));

        static::assertFalse($service->checkHash(self::HASH, Context::createDefaultContext()));
    }

    public function testGetUserByHashLooksUpTheDigestOfTheSubmittedTokenWithTheUserLoaded(): void
    {
        $user = new UserEntity();
        $user->setUniqueIdentifier(Uuid::randomHex());

        $recoveryEntity = new UserRecoveryEntity();
        $recoveryEntity->setUniqueIdentifier(Uuid::randomHex());
        $recoveryEntity->setCreatedAt(new \DateTimeImmutable());
        $recoveryEntity->setUser($user);

        $recoveryRepository = new StaticEntityRepository([
            new UserRecoveryCollection([$recoveryEntity]),
        ], new UserRecoveryDefinition());

        static::assertSame($user, $this->createLookupService($recoveryRepository)->getUserByHash(self::HASH, Context::createDefaultContext()));

        $criteria = $recoveryRepository->searchedCriteria[0];
        static::assertEquals(
            [new EqualsFilter('hash', $this->hasher->hash(UserRecoveryDefinition::ENTITY_NAME, self::HASH))],
            $criteria->getFilters()
        );
        static::assertTrue($criteria->hasAssociation('user'));
    }

    public function testGetUserByHashReturnsNullForAnExpiredToken(): void
    {
        $recoveryEntity = new UserRecoveryEntity();
        $recoveryEntity->setUniqueIdentifier(Uuid::randomHex());
        $recoveryEntity->setCreatedAt(new \DateTimeImmutable('2026-11-11 10:00:00'));
        $recoveryEntity->setUser(new UserEntity());

        $service = $this->createLookupService(new StaticEntityRepository([
            new UserRecoveryCollection([$recoveryEntity]),
        ], new UserRecoveryDefinition()), new MockClock('2026-11-11 12:00:00'));

        static::assertNull($service->getUserByHash(self::HASH, Context::createDefaultContext()));
    }

    public function testUpdatePasswordSetsThePasswordAndDeletesTheRecovery(): void
    {
        $recoveryEntity = new UserRecoveryEntity();
        $recoveryEntity->setUniqueIdentifier(Uuid::randomHex());
        $recoveryEntity->setId(Uuid::randomHex());
        $recoveryEntity->setUserId(Uuid::randomHex());
        $recoveryEntity->setCreatedAt(new \DateTimeImmutable());

        $recoveryRepository = new StaticEntityRepository([
            new UserRecoveryCollection([$recoveryEntity]),
        ], new UserRecoveryDefinition());
        $userRepository = new StaticEntityRepository([], new UserDefinition());

        static::assertTrue($this->createLookupService($recoveryRepository, userRepository: $userRepository)->updatePassword(self::HASH, 'newPassword', Context::createDefaultContext()));

        static::assertSame([[['id' => $recoveryEntity->getUserId(), 'password' => 'newPassword']]], $userRepository->updates);
        static::assertSame([[['id' => $recoveryEntity->getId()]]], $recoveryRepository->deletes);
    }

    public function testUpdatePasswordRejectsAnUnknownToken(): void
    {
        $userRepository = new StaticEntityRepository([], new UserDefinition());
        $service = $this->createLookupService(new StaticEntityRepository([
            new UserRecoveryCollection([]),
        ], new UserRecoveryDefinition()), userRepository: $userRepository);

        static::assertFalse($service->updatePassword(self::HASH, 'newPassword', Context::createDefaultContext()));
        static::assertSame([], $userRepository->updates);
    }

    public function testUpdatePasswordRejectsAnExpiredToken(): void
    {
        $recoveryEntity = new UserRecoveryEntity();
        $recoveryEntity->setUniqueIdentifier(Uuid::randomHex());
        $recoveryEntity->setId(Uuid::randomHex());
        $recoveryEntity->setUserId(Uuid::randomHex());
        $recoveryEntity->setCreatedAt(new \DateTimeImmutable('2026-11-11 10:00:00'));

        $recoveryRepository = new StaticEntityRepository([
            new UserRecoveryCollection([$recoveryEntity]),
        ], new UserRecoveryDefinition());
        $userRepository = new StaticEntityRepository([], new UserDefinition());
        $service = $this->createLookupService($recoveryRepository, new MockClock('2026-11-11 12:00:00'), $userRepository);

        static::assertFalse($service->updatePassword(self::HASH, 'newPassword', Context::createDefaultContext()));

        static::assertSame([], $userRepository->updates);
        static::assertSame([], $recoveryRepository->deletes);
    }

    /**
     * @param StaticEntityRepository<UserRecoveryCollection> $recoveryRepository
     * @param StaticEntityRepository<UserCollection>|null $userRepository
     */
    private function createLookupService(StaticEntityRepository $recoveryRepository, ?ClockInterface $clock = null, ?StaticEntityRepository $userRepository = null): UserRecoveryService
    {
        return new UserRecoveryService(
            $recoveryRepository,
            $userRepository ?? new StaticEntityRepository([], new UserDefinition()),
            static::createStub(RouterInterface::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(SalesChannelContextService::class),
            new StaticEntityRepository([], new SalesChannelDefinition()),
            $clock ?? new NativeClock(),
            $this->hasher,
        );
    }

    private function assertRecoveryUrl(string $expectedAdministrationUrl, string $recoveryUrl): void
    {
        static::assertStringStartsWith($expectedAdministrationUrl . '#/login/user-recovery/', $recoveryUrl);
    }

    /**
     * @return StaticEntityRepository<UserRecoveryCollection> a repository that finds no existing recovery and loads the created one
     */
    private function createRecoveryRepositoryForGeneration(): StaticEntityRepository
    {
        $recoveryEntity = new UserRecoveryEntity();
        $recoveryEntity->setUniqueIdentifier(Uuid::randomHex());
        $recoveryEntity->setId(Uuid::randomHex());
        $recoveryEntity->setHash(self::HASH);

        return new StaticEntityRepository([
            [],
            new UserRecoveryCollection([$recoveryEntity]),
        ], new UserRecoveryDefinition());
    }

    /**
     * @param StaticEntityRepository<UserRecoveryCollection>|null $recoveryRepository
     */
    private function getGeneratedRecoveryUrl(RouterInterface $router, ?StaticEntityRepository $recoveryRepository = null): string
    {
        $salesChannelEntity = new SalesChannelEntity();
        $salesChannelEntity->setUniqueIdentifier(Uuid::randomHex());
        $salesChannelEntity->setId(Uuid::randomHex());
        $salesChannelEntity->setLanguageId(Uuid::randomHex());
        $salesChannelEntity->setCurrencyId(Uuid::randomHex());

        $salesChannelContextService = static::createStub(SalesChannelContextService::class);
        $salesChannelContextService
            ->method('get')
            ->willReturn(static::createStub(SalesChannelContext::class));

        $recoveryUrl = null;
        $dispatcher = static::createStub(EventDispatcherInterface::class);
        $dispatcher
            ->method('dispatch')
            ->willReturnCallback(function (UserRecoveryRequestEvent $event) use (&$recoveryUrl) {
                $recoveryUrl = $event->getResetUrl();

                return $event;
            });

        $userRepository = new StaticEntityRepository([
            [Uuid::randomHex()],
        ], new UserDefinition());

        $salesChannelRepository = new StaticEntityRepository([
            new SalesChannelCollection([$salesChannelEntity]),
        ], new SalesChannelDefinition());

        $service = new UserRecoveryService(
            $recoveryRepository ?? $this->createRecoveryRepositoryForGeneration(),
            $userRepository,
            $router,
            $dispatcher,
            $salesChannelContextService,
            $salesChannelRepository,
            new NativeClock(),
            $this->hasher,
        );

        $service->generateUserRecovery('existing@example.com', new Context(new SystemSource(), [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]));

        static::assertIsString($recoveryUrl);

        return $recoveryUrl;
    }
}
