<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\User\Recovery;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\User\Recovery\UserRecoveryRecipientStruct;
use Shopware\Core\System\User\Recovery\UserRecoveryRequestEvent;
use Shopware\Core\System\User\Recovery\UserRecoveryService;
use Shopware\Core\System\User\Recovery\UserRecoveryStorage;
use Shopware\Core\System\User\Recovery\UserRecoveryStruct;
use Shopware\Core\System\User\UserCollection;
use Shopware\Core\System\User\UserDefinition;
use Shopware\Core\System\User\UserException;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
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

    /**
     * The service generates the token itself, so a URL can only be matched by shape.
     */
    private const TOKEN_PATTERN = '#^(?P<base>.*)\#/login/user-recovery/(?P<token>[A-Za-z0-9]{32})$#';

    protected function setUp(): void
    {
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
        /** @var StaticEntityRepository<UserCollection> $userRepository */
        $userRepository = new StaticEntityRepository([
            [],
        ], new UserDefinition());

        $storage = $this->createMock(UserRecoveryStorage::class);
        $storage->expects($this->never())->method('issueToken');

        /** @var StaticEntityRepository<SalesChannelCollection> $salesChannelRepository */
        $salesChannelRepository = new StaticEntityRepository([
            new SalesChannelCollection([]),
        ], new SalesChannelDefinition());

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher
            ->expects($this->never())
            ->method('dispatch');

        $service = new UserRecoveryService(
            $storage,
            $userRepository,
            $router,
            $dispatcher,
            $salesChannelContextService,
            $salesChannelRepository,
        );

        $service->generateUserRecovery($userEmail, $context);
    }

    public function testGenerateUserRecoveryWithNoSalesChannel(): void
    {
        $router = static::createStub(RouterInterface::class);
        $salesChannelContextService = static::createStub(SalesChannelContextService::class);

        $this->expectExceptionObject(UserException::salesChannelNotFound());

        $userEmail = 'existing@example.com';
        $context = new Context(new SystemSource(), [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);

        $recoveryEntity = self::recovery();

        /** @var StaticEntityRepository<UserCollection> $userRepository */
        $userRepository = new StaticEntityRepository([
            [Uuid::randomHex()],
        ], new UserDefinition());

        $storage = $this->createMock(UserRecoveryStorage::class);
        $storage->expects($this->once())->method('issueToken')->willReturn($recoveryEntity);

        /** @var StaticEntityRepository<SalesChannelCollection> $salesChannelRepository */
        $salesChannelRepository = new StaticEntityRepository([
            new SalesChannelCollection([]),
        ], new SalesChannelDefinition());

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher
            ->expects($this->never())
            ->method('dispatch');

        $service = new UserRecoveryService(
            $storage,
            $userRepository,
            $router,
            $dispatcher,
            $salesChannelContextService,
            $salesChannelRepository,
        );

        $service->generateUserRecovery($userEmail, $context);
    }

    public function testGenerateUserRecoveryDispatchesRecoveryEvent(): void
    {
        $router = static::createStub(RouterInterface::class);
        $salesChannelContextService = $this->createMock(SalesChannelContextService::class);

        $userEmail = 'existing@example.com';
        $context = new Context(new SystemSource(), [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);
        $recoveryEntity = self::recovery();
        $salesChannelEntity = new SalesChannelEntity();
        $salesChannelEntity->setUniqueIdentifier(Uuid::randomHex());
        $salesChannelEntity->setId(Uuid::randomHex());
        $salesChannelEntity->setLanguageId(Uuid::randomHex());
        $salesChannelEntity->setCurrencyId(Uuid::randomHex());

        /** @var StaticEntityRepository<UserCollection> $userRepository */
        $userRepository = new StaticEntityRepository([
            [Uuid::randomHex()],
        ], new UserDefinition());

        $storage = $this->createMock(UserRecoveryStorage::class);
        $storage->expects($this->once())->method('issueToken')->willReturn($recoveryEntity);

        /** @var StaticEntityRepository<SalesChannelCollection> $salesChannelRepository */
        $salesChannelRepository = new StaticEntityRepository([
            static function (Criteria $criteria, Context $context) use ($salesChannelEntity) {
                static::assertCount(1, $criteria->getFilters());
                static::assertEquals([
                    new NotFilter(MultiFilter::CONNECTION_AND, [new EqualsFilter('typeId', Defaults::SALES_CHANNEL_TYPE_PRODUCT_COMPARISON)]),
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
            $storage,
            $userRepository,
            $router,
            $dispatcher,
            $salesChannelContextService,
            $salesChannelRepository,
        );

        $service->generateUserRecovery($userEmail, $context);
    }

    public function testRecoveryUrlIsGeneratedByRouterWhenTrustedHostsAreConfigured(): void
    {
        Request::setTrustedHosts(['shop.example.com']);

        $router = static::createStub(RouterInterface::class);
        $router->method('generate')->willReturn('https://shop.example.com/admin');

        static::assertSame(
            'https://shop.example.com/admin',
            $this->getRecoveryUrlBase($router)
        );
    }

    public function testRecoveryUrlFallsBackToAppUrlWhenAdministrationRouteIsNotRegistered(): void
    {
        Request::setTrustedHosts(['shop.example.com']);

        $router = static::createStub(RouterInterface::class);
        $router->method('generate')->willThrowException(new RouteNotFoundException());

        static::assertSame(
            'https://shop.example.com/admin',
            $this->getRecoveryUrlBase($router)
        );
    }

    public function testRouterIsNeverCalledWhenNoTrustedHostsAreConfigured(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $router->expects($this->never())->method('generate');

        static::assertSame(
            'https://shop.example.com/admin',
            $this->getRecoveryUrlBase($router)
        );
    }

    public function testAppUrlIsNotValidatedWhileTheRouterProvidesTheUrl(): void
    {
        Request::setTrustedHosts(['shop.example.com']);
        $this->setEnvVars(['APP_URL' => 'not-a-url']);

        $router = static::createStub(RouterInterface::class);
        $router->method('generate')->willReturn('https://shop.example.com/admin');

        static::assertSame(
            'https://shop.example.com/admin',
            $this->getRecoveryUrlBase($router)
        );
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

    public function testRecoveryUrlUsesConfiguredAdministrationPathName(): void
    {
        $this->setEnvVars([
            'APP_URL' => 'https://shop.example.com/',
            'SHOPWARE_ADMINISTRATION_PATH_NAME' => '/backoffice/',
        ]);

        static::assertSame(
            'https://shop.example.com/backoffice',
            $this->getRecoveryUrlBase(static::createStub(RouterInterface::class))
        );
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

    private static function recovery(): UserRecoveryStruct
    {
        return new UserRecoveryStruct(
            Uuid::randomHex(),
            Uuid::randomHex(),
            'admin',
            new \DateTimeImmutable('2026-09-17T12:00:00+00:00'),
            new UserRecoveryRecipientStruct('admin@example.com', 'Firstname', 'Lastname'),
        );
    }

    /**
     * Returns the recovery URL without its token, after asserting the token is a 32 character
     * alphanumeric string. The token is generated inside the service and is not stored anywhere.
     */
    private function getRecoveryUrlBase(RouterInterface $router): string
    {
        $url = $this->getGeneratedRecoveryUrl($router);

        static::assertMatchesRegularExpression(self::TOKEN_PATTERN, $url);
        static::assertSame(1, preg_match(self::TOKEN_PATTERN, $url, $matches));

        return $matches['base'];
    }

    private function getGeneratedRecoveryUrl(RouterInterface $router): string
    {
        $recoveryEntity = self::recovery();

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

        $storage = $this->createMock(UserRecoveryStorage::class);
        $storage->expects($this->once())->method('issueToken')->willReturn($recoveryEntity);

        /** @var StaticEntityRepository<UserCollection> $userRepository */
        $userRepository = new StaticEntityRepository([
            [Uuid::randomHex()],
        ], new UserDefinition());

        /** @var StaticEntityRepository<SalesChannelCollection> $salesChannelRepository */
        $salesChannelRepository = new StaticEntityRepository([
            new SalesChannelCollection([$salesChannelEntity]),
        ], new SalesChannelDefinition());

        $service = new UserRecoveryService(
            $storage,
            $userRepository,
            $router,
            $dispatcher,
            $salesChannelContextService,
            $salesChannelRepository,
        );

        $service->generateUserRecovery('existing@example.com', new Context(new SystemSource(), [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]));

        static::assertIsString($recoveryUrl);

        return $recoveryUrl;
    }
}
