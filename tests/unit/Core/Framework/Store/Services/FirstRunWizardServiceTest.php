<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Store\Services;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\Exception\InvalidContextSourceException;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\PluginCollection;
use Shopware\Core\Framework\Plugin\PluginEntity;
use Shopware\Core\Framework\Store\Authentication\StoreRequestOptionsProvider;
use Shopware\Core\Framework\Store\Event\FirstRunWizardFinishedEvent;
use Shopware\Core\Framework\Store\Event\FirstRunWizardStartedEvent;
use Shopware\Core\Framework\Store\Event\ShopwareAccountLoginEvent;
use Shopware\Core\Framework\Store\Services\FirstRunWizardClient;
use Shopware\Core\Framework\Store\Services\FirstRunWizardService;
use Shopware\Core\Framework\Store\Services\StoreService;
use Shopware\Core\Framework\Store\Services\TrackingEventClient;
use Shopware\Core\Framework\Store\StoreException;
use Shopware\Core\Framework\Store\Struct\AccessTokenStruct;
use Shopware\Core\Framework\Store\Struct\DomainVerificationRequestStruct;
use Shopware\Core\Framework\Store\Struct\FrwState;
use Shopware\Core\Framework\Store\Struct\LicenseDomainStruct;
use Shopware\Core\Framework\Store\Struct\PluginRegionStruct;
use Shopware\Core\Framework\Store\Struct\ShopUserTokenStruct;
use Shopware\Core\Framework\Store\Struct\StorePluginStruct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\System\User\Aggregate\UserConfig\UserConfigCollection;
use Shopware\Core\Test\Stub\EventDispatcher\CollectingEventDispatcher;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(FirstRunWizardService::class)]
class FirstRunWizardServiceTest extends TestCase
{
    private Context $context;

    protected function setUp(): void
    {
        $this->context = new Context(new AdminApiSource(Uuid::randomHex()));
    }

    public function testTracksAndDispatchesEventWhenFrwIsStarted(): void
    {
        $firstRunWizardStartedEvent = new FirstRunWizardStartedEvent(FrwState::openState(), $this->context);

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->with($firstRunWizardStartedEvent);

        $trackingEventClient = $this->createMock(TrackingEventClient::class);
        $trackingEventClient->expects($this->once())
            ->method('fireTrackingEvent')
            ->with('First Run Wizard started');

        $frwService = $this->createFirstRunWizardService(
            eventDispatcher: $eventDispatcher,
            trackingEventClient: $trackingEventClient,
        );

        $frwService->startFrw($this->context);
    }

    public function testFrwLoginFailsIfContextSourceIsNotAdminApi(): void
    {
        $exception = new InvalidContextSourceException(AdminApiSource::class, SystemSource::class);

        $frwClient = static::createStub(FirstRunWizardClient::class);
        $frwClient->method('frwLogin')
            ->willThrowException($exception);

        $frwService = new FirstRunWizardService(
            static::createStub(StoreService::class),
            static::createStub(SystemConfigService::class),
            static::createStub(FilesystemOperator::class),
            true,
            static::createStub(EventDispatcherInterface::class),
            $frwClient,
            static::createStub(EntityRepository::class),
            static::createStub(TrackingEventClient::class),
        );

        $this->expectExceptionObject($exception);

        $frwService->frwLogin(
            'shopwareId',
            'password',
            Context::createDefaultContext(),
        );
    }

    public function testSuccessfulFrwLoginStoresFrwUserToken(): void
    {
        $firstRunWizardUserToken = [
            'firstRunWizardUserToken' => [
                'token' => 'frw-us3r-t0k3n',
                'expirationDate' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ],
        ];

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->once())
            ->method('frwLogin')
            ->with('shopwareId', 'password', $this->context)
            ->willReturn($firstRunWizardUserToken);

        $source = $this->context->getSource();
        static::assertInstanceOf(AdminApiSource::class, $source);

        $userRepository = $this->createMock(EntityRepository::class);
        $userRepository->expects($this->once())
            ->method('upsert')
            ->with([
                [
                    'id' => null,
                    'userId' => $source->getUserId(),
                    'key' => FirstRunWizardService::USER_CONFIG_KEY_FRW_USER_TOKEN,
                    'value' => [
                        FirstRunWizardService::USER_CONFIG_VALUE_FRW_USER_TOKEN => $firstRunWizardUserToken['firstRunWizardUserToken']['token'],
                    ],
                ],
            ]);

        $frwService = $this->createFirstRunWizardService(
            frwClient: $frwClient,
            userConfigRepository: $userRepository,
        );

        $frwService->frwLogin(
            'shopwareId',
            'password',
            $this->context,
        );
    }

    public function testUpgradeAccessTokenFailsIfContextSourceIsNotAdminApi(): void
    {
        $exception = new \RuntimeException();

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->once())
            ->method('upgradeAccessToken')
            ->willThrowException($exception);

        $frwService = $this->createFirstRunWizardService(
            frwClient: $frwClient,
        );

        $this->expectExceptionObject($exception);

        $frwService->upgradeAccessToken(Context::createDefaultContext());
    }

    public function testSuccessfulUpgradeAccessTokenDeletesFrwTokenAndStoresStoreToken(): void
    {
        $shopUserTokenStruct = new ShopUserTokenStruct(
            'shop-us3r-t0k3n',
            new \DateTimeImmutable('2022-12-15'),
        );

        $shopUserTokenResponse = [
            'shopUserToken' => [
                'token' => $shopUserTokenStruct->getToken(),
                'expirationDate' => $shopUserTokenStruct->getExpirationDate()->format(Defaults::STORAGE_DATE_FORMAT),
            ],
            'shopSecret' => 'shop-s3cr3t',
        ];

        $accessTokenStruct = new AccessTokenStruct(
            $shopUserTokenStruct,
            $shopUserTokenResponse['shopSecret']
        );

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->once())
            ->method('upgradeAccessToken')
            ->willReturn($shopUserTokenResponse);

        $storeService = $this->createMock(StoreService::class);
        $storeService->expects($this->once())
            ->method('updateStoreToken')
            ->with($this->context, $accessTokenStruct);

        $source = $this->context->getSource();
        static::assertInstanceOf(AdminApiSource::class, $source);
        $userId = $source->getUserId();
        static::assertNotNull($userId);

        $userConfigRepository = $this->createMock(EntityRepository::class);
        $userConfigRepository->expects($this->once())
            ->method('searchIds')
            ->willReturn(
                new IdSearchResult(
                    1,
                    [$userId => ['primaryKey' => $userId, 'data' => []]],
                    new Criteria(),
                    $this->context,
                ),
            );
        $userConfigRepository->expects($this->once())
            ->method('delete');

        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($this->once())
            ->method('set')
            ->with(StoreRequestOptionsProvider::CONFIG_KEY_STORE_SHOP_SECRET, $accessTokenStruct->getShopSecret());

        $frwService = $this->createFirstRunWizardService(
            storeService: $storeService,
            systemConfigService: $systemConfigService,
            frwClient: $frwClient,
            userConfigRepository: $userConfigRepository,
        );

        $frwService->upgradeAccessToken($this->context);
    }

    public function testUpgradeAccessTokenDispatchesShopwareAccountLoginEvent(): void
    {
        $shopUserTokenResponse = [
            'shopUserToken' => [
                'token' => 'shop-us3r-t0k3n',
                'expirationDate' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_FORMAT),
            ],
            'shopSecret' => 'shop-s3cr3t',
        ];

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->once())
            ->method('upgradeAccessToken')
            ->willReturn($shopUserTokenResponse);

        $eventDispatcher = new CollectingEventDispatcher();

        $frwService = $this->createFirstRunWizardService(
            eventDispatcher: $eventDispatcher,
            frwClient: $frwClient,
        );

        $frwService->upgradeAccessToken($this->context);

        static::assertCount(1, $eventDispatcher->getEvents());
        static::assertInstanceOf(ShopwareAccountLoginEvent::class, $eventDispatcher->getEvents()[0]);
    }

    public function testFrwShouldNotRunIfAutoRunIsDisabled(): void
    {
        $frwService = $this->createFirstRunWizardService(
            autoRun: false,
        );

        static::assertFalse($frwService->frwShouldRun());
    }

    public function testFrwShouldNotRunIfStatusIsCompleted(): void
    {
        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($this->once())
            ->method('getString')
            ->with('core.frw.completedAt')
            ->willReturn((new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT));

        $frwService = $this->createFirstRunWizardService(
            systemConfigService: $systemConfigService,
        );

        static::assertFalse($frwService->frwShouldRun());
    }

    public function testFrwShouldNotRunIfStatusIsFailedAndFailureCountIsAboveThreshold(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            'core.frw.failureCount' => 4,
            'core.frw.completedAt' => '',
            'core.frw.failedAt' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        $frwService = $this->createFirstRunWizardService(
            systemConfigService: $systemConfigService,
        );

        static::assertFalse($frwService->frwShouldRun());
    }

    public function testFrwShouldRunIfStatusIsFailedAndFailureCountIsUnderThreshold(): void
    {
        $systemConfigService = new StaticSystemConfigService([
            'core.frw.failureCount' => 3,
            'core.frw.completedAt' => '',
            'core.frw.failedAt' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        $frwService = $this->createFirstRunWizardService(
            systemConfigService: $systemConfigService,
        );

        static::assertTrue($frwService->frwShouldRun());
    }

    public function testVerifiesNewLicenseDomain(): void
    {
        $domain = 'shopware.swag';
        $edition = 'Community Edition';

        $domainVerificationRequestStruct = new DomainVerificationRequestStruct(
            'v3r1f1c4t10ns3cr3t',
            'sw-domain-hash.html'
        );

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->exactly(2))
            ->method('getLicenseDomains')
            ->willReturnOnConsecutiveCalls(
                // The first request will return an empty collection
                [],
                // The second request will return the newly created license domain
                [
                    [
                        'domain' => $domain,
                        'edition' => [
                            'label' => $edition,
                        ],
                        'verified' => true,
                    ],
                ],
            );
        $frwClient->expects($this->once())
            ->method('fetchVerificationInfo')
            ->willReturn([
                'content' => $domainVerificationRequestStruct->getContent(),
                'fileName' => $domainVerificationRequestStruct->getFileName(),
            ]);
        $frwClient->expects($this->once())
            ->method('checkVerificationSecret')
            ->with($domain, $this->context);

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects($this->once())
            ->method('write')
            ->with(
                $domainVerificationRequestStruct->getFileName(),
                $domainVerificationRequestStruct->getContent(),
            );

        $systemConfigService = new StaticSystemConfigService([]);
        $frwService = $this->createFirstRunWizardService(
            systemConfigService: $systemConfigService,
            filesystemOperator: $filesystem,
            frwClient: $frwClient,
        );

        $frwService->verifyLicenseDomain($domain, $this->context);

        static::assertSame($domain, $systemConfigService->getString(StoreService::CONFIG_KEY_STORE_LICENSE_DOMAIN));
        static::assertSame($edition, $systemConfigService->getString(StoreService::CONFIG_KEY_STORE_LICENSE_EDITION));
    }

    public function testThrowsExceptionIfNewLicenseDomainIsNotVerified(): void
    {
        $domain = 'shopware.swag';
        $edition = 'Community Edition';

        $domainVerificationRequestStruct = new DomainVerificationRequestStruct(
            'v3r1f1c4t10ns3cr3t',
            'sw-domain-hash.html'
        );

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->exactly(2))
            ->method('getLicenseDomains')
            ->willReturnOnConsecutiveCalls(
                // The first request will return an empty collection
                [],
                // The second request will return the newly created license domain
                [
                    [
                        'domain' => $domain,
                        'edition' => [
                            'label' => $edition,
                        ],
                        'verified' => false,
                    ],
                ],
            );
        $frwClient->expects($this->once())
            ->method('fetchVerificationInfo')
            ->willReturn([
                'content' => $domainVerificationRequestStruct->getContent(),
                'fileName' => $domainVerificationRequestStruct->getFileName(),
            ]);
        $frwClient->expects($this->once())
            ->method('checkVerificationSecret')
            ->with($domain, $this->context);

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects($this->once())
            ->method('write')
            ->with(
                $domainVerificationRequestStruct->getFileName(),
                $domainVerificationRequestStruct->getContent(),
            );

        $systemConfigService = new StaticSystemConfigService([]);

        $frwService = $this->createFirstRunWizardService(
            systemConfigService: $systemConfigService,
            filesystemOperator: $filesystem,
            frwClient: $frwClient,
        );

        $this->expectExceptionObject(StoreException::licenseDomainVerificationFailure($domain));

        try {
            $frwService->verifyLicenseDomain($domain, $this->context);
        } finally {
            static::assertNull($systemConfigService->get(StoreService::CONFIG_KEY_STORE_LICENSE_DOMAIN));
            static::assertNull($systemConfigService->get(StoreService::CONFIG_KEY_STORE_LICENSE_EDITION));
        }
    }

    public function testThrowsExceptionIfVerificationSecretCanNotBeStoredOnFilesystem(): void
    {
        $domain = 'shopware.swag';

        $domainVerificationRequestStruct = new DomainVerificationRequestStruct(
            'v3r1f1c4t10ns3cr3t',
            'sw-domain-hash.html'
        );

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->exactly(1))
            ->method('getLicenseDomains')
            ->willReturn([]);
        $frwClient->expects($this->once())
            ->method('fetchVerificationInfo')
            ->willReturn([
                'content' => $domainVerificationRequestStruct->getContent(),
                'fileName' => $domainVerificationRequestStruct->getFileName(),
            ]);
        $frwClient->expects($this->never())
            ->method('checkVerificationSecret');

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects($this->once())
            ->method('write')
            ->willThrowException(new UnableToWriteFile());

        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($this->never())
            ->method('set');

        $frwService = $this->createFirstRunWizardService(
            systemConfigService: $systemConfigService,
            filesystemOperator: $filesystem,
            frwClient: $frwClient,
        );

        $this->expectExceptionObject(StoreException::licenseDomainVerificationFailure($domain));

        $frwService->verifyLicenseDomain($domain, $this->context);
    }

    #[DataProvider('invalidVerificationFiles')]
    public function testRejectsInvalidVerificationFileWithoutWritingIt(string $fileName, string $content): void
    {
        $domain = 'shopware.swag';

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->once())
            ->method('getLicenseDomains')
            ->willReturn([]);
        $frwClient->expects($this->once())
            ->method('fetchVerificationInfo')
            ->willReturn([
                'content' => $content,
                'fileName' => $fileName,
            ]);
        $frwClient->expects($this->never())
            ->method('checkVerificationSecret');

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects($this->never())
            ->method('write');

        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($this->never())
            ->method('set');

        $frwService = $this->createFirstRunWizardService(
            systemConfigService: $systemConfigService,
            filesystemOperator: $filesystem,
            frwClient: $frwClient,
        );

        $this->expectExceptionObject(StoreException::licenseDomainVerificationFailure($domain));

        $frwService->verifyLicenseDomain($domain, $this->context);
    }

    public static function invalidVerificationFiles(): \Generator
    {
        yield 'file name with a directory separator' => ['fileName' => 'sub/sw-domain-hash.html', 'content' => 'abc123'];
        yield 'file name with a backslash separator' => ['fileName' => 'sub\\sw-domain-hash.html', 'content' => 'abc123'];
        yield 'file name pointing to the parent directory' => ['fileName' => '../sw-domain-hash.html', 'content' => 'abc123'];
        yield 'file name containing two dots' => ['fileName' => 'sw..domain-hash.html', 'content' => 'abc123'];
        yield 'absolute file name' => ['fileName' => '/sw-domain-hash.html', 'content' => 'abc123'];
        yield 'hidden file name' => ['fileName' => '.sw-domain-hash.html', 'content' => 'abc123'];
        yield 'php extension' => ['fileName' => 'sw-domain-hash.php', 'content' => 'abc123'];
        yield 'php extension after an allowed one' => ['fileName' => 'sw-domain-hash.html.php', 'content' => 'abc123'];
        yield 'allowed extension after another one' => ['fileName' => 'sw-domain-hash.php.txt', 'content' => 'abc123'];
        yield 'upper case extension' => ['fileName' => 'sw-domain-hash.HTML', 'content' => 'abc123'];
        yield 'file name without extension' => ['fileName' => 'sw-domain-hash', 'content' => 'abc123'];
        yield 'empty file name' => ['fileName' => '', 'content' => 'abc123'];
        yield 'file name with a null byte' => ['fileName' => "sw-domain-hash.html\0.txt", 'content' => 'abc123'];
        yield 'file name with a trailing new line' => ['fileName' => "sw-domain-hash.html\n", 'content' => 'abc123'];
        yield 'empty content' => ['fileName' => 'sw-domain-hash.html', 'content' => ''];
        yield 'content with markup' => ['fileName' => 'sw-domain-hash.html', 'content' => '<p>abc123</p>'];
        yield 'content with a trailing new line' => ['fileName' => 'sw-domain-hash.html', 'content' => "abc123\n"];
        yield 'content longer than 1 KiB' => ['fileName' => 'sw-domain-hash.html', 'content' => str_repeat('a', 1025)];
    }

    public function testWritesTxtVerificationFileWithContentOfExactly1KiB(): void
    {
        $domain = 'shopware.swag';
        $content = str_repeat('a', 1024);

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->exactly(2))
            ->method('getLicenseDomains')
            ->willReturnOnConsecutiveCalls([], [
                [
                    'domain' => $domain,
                    'edition' => ['label' => 'Community Edition'],
                    'verified' => true,
                ],
            ]);
        $frwClient->expects($this->once())
            ->method('fetchVerificationInfo')
            ->willReturn([
                'content' => $content,
                'fileName' => 'sw-domain-hash.txt',
            ]);

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects($this->once())
            ->method('write')
            ->with('sw-domain-hash.txt', $content);

        $frwService = $this->createFirstRunWizardService(
            systemConfigService: new StaticSystemConfigService([]),
            filesystemOperator: $filesystem,
            frwClient: $frwClient,
        );

        static::assertTrue($frwService->verifyLicenseDomain($domain, $this->context)->isVerified());
    }

    public function testIdentifiesAndConvertsCurrentLicenseDomains(): void
    {
        $licenseDomains = [
            [
                'id' => 1,
                'domain' => 'xn--tst-qla.de',
                'verified' => true,
                'edition' => [
                    'name' => 'Community Edition',
                    'label' => 'Community Edition',
                ],
            ],
            [
                'id' => 2,
                'domain' => 'shopware.swag',
                'verified' => true,
                'edition' => [
                    'name' => 'Community Edition',
                    'label' => 'Community Edition',
                ],
            ],
        ];

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->once())
            ->method('getLicenseDomains')
            ->willReturn($licenseDomains);

        $systemConfigService = $this->createMock(SystemConfigService::class);
        $systemConfigService->expects($this->once())
            ->method('getString')
            ->with(StoreService::CONFIG_KEY_STORE_LICENSE_DOMAIN)
            ->willReturn('täst.de');

        $frwService = $this->createFirstRunWizardService(
            systemConfigService: $systemConfigService,
            frwClient: $frwClient,
        );

        $licenseDomains = $frwService->getLicenseDomains($this->context);

        $currentLicenseDomain = $licenseDomains->first();
        static::assertInstanceOf(LicenseDomainStruct::class, $currentLicenseDomain);
        static::assertSame('täst.de', $currentLicenseDomain->getDomain());
        static::assertTrue($currentLicenseDomain->isActive());

        $otherLicenseDomain = $licenseDomains->last();
        static::assertInstanceOf(LicenseDomainStruct::class, $otherLicenseDomain);
        static::assertSame('shopware.swag', $otherLicenseDomain->getDomain());
        static::assertFalse($otherLicenseDomain->isActive());
    }

    public function testRecommendationRegions(): void
    {
        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->once())
            ->method('getRecommendationRegions')
            ->willReturn([
                [
                    'label' => 'Germany / Austria / Switzerland',
                    'name' => 'dach',
                    'categories' => [
                        [
                            'name' => 'payment',
                            'label' => 'Payment',
                        ],
                        [
                            'name' => 'ERP',
                            'label' => 'erp',
                        ],
                    ],
                ],
                [
                    'label' => 'United States',
                    'name' => 'us',
                    'categories' => [
                        [
                            'name' => 'Tools',
                            'label' => 'tools',
                        ],
                        [
                            'name' => 'Marketing Automation',
                            'label' => 'marketing_automation',
                        ],
                        [
                            'name' => 'Legal',
                            'label' => 'legal',
                        ],
                    ],
                ],
            ]);

        $frwService = $this->createFirstRunWizardService(
            frwClient: $frwClient,
        );

        $recommendationRegions = $frwService->getRecommendationRegions($this->context);
        static::assertCount(2, $recommendationRegions);

        $dachRegion = $recommendationRegions->first();
        static::assertInstanceOf(PluginRegionStruct::class, $dachRegion);
        static::assertCount(2, $dachRegion->getCategories());

        $usRegion = $recommendationRegions->last();
        static::assertInstanceOf(PluginRegionStruct::class, $usRegion);
        static::assertCount(3, $usRegion->getCategories());
    }

    public function testFiltersOutCategoriesWithMissingNameOrLabel(): void
    {
        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->once())
            ->method('getRecommendationRegions')
            ->willReturn([
                [
                    'label' => 'Germany / Austria / Switzerland',
                    'name' => 'dach',
                    'categories' => [
                        [
                            'name' => 'payment',
                            'label' => '',
                        ],
                        [
                            'name' => 'ERP',
                            'label' => 'erp',
                        ],
                    ],
                ],
                [
                    'label' => 'United States',
                    'name' => 'us',
                    'categories' => [
                        [
                            'name' => '',
                            'label' => 'tools',
                        ],
                        [
                            'name' => 'Marketing Automation',
                            'label' => 'marketing_automation',
                        ],
                        [
                            'name' => 'Legal',
                            'label' => 'legal',
                        ],
                    ],
                ],
            ]);

        $frwService = $this->createFirstRunWizardService(
            frwClient: $frwClient,
        );

        $recommendationRegions = $frwService->getRecommendationRegions($this->context);
        static::assertCount(2, $recommendationRegions);

        $dachRegion = $recommendationRegions->first();
        static::assertInstanceOf(PluginRegionStruct::class, $dachRegion);
        static::assertCount(1, $dachRegion->getCategories());

        $usRegion = $recommendationRegions->last();
        static::assertInstanceOf(PluginRegionStruct::class, $usRegion);
        static::assertCount(2, $usRegion->getCategories());
    }

    public function testFiltersOutRecommendationRegionWithMissingNameOrLabel(): void
    {
        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->once())
            ->method('getRecommendationRegions')
            ->willReturn([
                [
                    'label' => 'Germany / Austria / Switzerland',
                    'name' => '',
                    'categories' => [],
                ],
                [
                    'label' => '',
                    'name' => 'us',
                    'categories' => [],
                ],
            ]);

        $frwService = $this->createFirstRunWizardService(
            frwClient: $frwClient,
        );

        $recommendationRegions = $frwService->getRecommendationRegions($this->context);
        static::assertCount(0, $recommendationRegions);
    }

    public function testGetRecommendedPlugins(): void
    {
        $recommendations = [
            [
                'name' => 'SwagPaypal',
                'label' => 'PayPal',
                'localizedInfo' => [
                    'name' => 'PayPal',
                    'shortDescription' => 'PayPal plugin',
                ],
            ],
            [
                'name' => 'SwagMollie',
                'label' => 'Mollie',
                'localizedInfo' => [
                    'name' => 'Mollie',
                    'shortDescription' => 'Mollie plugin',
                ],
            ],
            [
                'name' => 'SwagKlarna',
                'label' => 'Klarna',
                'localizedInfo' => [
                    'name' => 'Klarna',
                    'shortDescription' => 'Klarna plugin',
                ],
            ],
        ];

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->once())
            ->method('getRecommendations')
            ->with('us', 'payment', $this->context)
            ->willReturn($recommendations);

        $frwService = $this->createFirstRunWizardService(
            frwClient: $frwClient,
        );

        $recommendations = $frwService->getRecommendations(
            new PluginCollection(),
            new AppCollection(),
            'us',
            'payment',
            $this->context
        );

        static::assertCount(3, $recommendations);
    }

    public function testFiltersOutRecommendedPluginsWithMissingName(): void
    {
        $recommendations = [
            [
                'name' => 'SwagPaypal',
                'label' => 'PayPal',
                'localizedInfo' => [
                    'name' => 'PayPal',
                    'shortDescription' => 'PayPal plugin',
                ],
            ],
            [
                'name' => '',
                'label' => 'SwagMollie',
                'localizedInfo' => [
                    'name' => 'Mollie',
                    'shortDescription' => 'Mollie plugin',
                ],
            ],
            [
                'name' => 'SwagKlarna',
                'label' => 'Klarna',
                'localizedInfo' => [
                    'name' => '',
                    'shortDescription' => 'Klarna plugin',
                ],
            ],
        ];

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->once())
            ->method('getRecommendations')
            ->with('us', 'payment', $this->context)
            ->willReturn($recommendations);

        $frwService = $this->createFirstRunWizardService(
            frwClient: $frwClient,
        );

        $recommendations = $frwService->getRecommendations(
            new PluginCollection(),
            new AppCollection(),
            'us',
            'payment',
            $this->context
        );

        static::assertCount(1, $recommendations);
    }

    public function testAddsInformationToAlreadyInstalledPlugin(): void
    {
        $recommendations = [
            [
                'name' => 'SwagPaypal',
                'type' => 'plugin',
                'label' => 'PayPal',
                'localizedInfo' => [
                    'name' => 'PayPal',
                    'shortDescription' => 'PayPal plugin',
                ],
            ],
            [
                'name' => 'SwagMollie',
                'type' => 'plugin',
                'label' => 'Mollie',
                'localizedInfo' => [
                    'name' => 'Mollie',
                    'shortDescription' => 'Mollie plugin',
                ],
            ],
            [
                'name' => 'SwagKlarna',
                'type' => 'app',
                'label' => 'Klarna',
                'localizedInfo' => [
                    'name' => 'Klarna',
                    'shortDescription' => 'Klarna plugin',
                ],
            ],
        ];

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->once())
            ->method('getRecommendations')
            ->with('us', 'payment', $this->context)
            ->willReturn($recommendations);

        $frwService = $this->createFirstRunWizardService(
            frwClient: $frwClient,
        );

        $installedPlugin = (new PluginEntity())->assign([
            'id' => Uuid::randomHex(),
            'name' => 'SwagPaypal',
            'active' => true,
            'installedAt' => new \DateTimeImmutable(),
        ]);

        $recommendations = $frwService->getRecommendations(
            new PluginCollection([$installedPlugin]),
            new AppCollection(),
            'us',
            'payment',
            $this->context
        );

        static::assertCount(3, $recommendations);

        $paypalPlugin = $recommendations->filter(static fn (StorePluginStruct $plugin): bool => $plugin->getName() === 'SwagPaypal')->first();
        static::assertInstanceOf(StorePluginStruct::class, $paypalPlugin);
        static::assertTrue($paypalPlugin->isActive());
    }

    public function testUpdatesFrwStateToFailedOnFrwFinishWithoutTrackingEvent(): void
    {
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->with(static::isInstanceOf(FirstRunWizardFinishedEvent::class));

        $trackingEventClient = $this->createMock(TrackingEventClient::class);
        $trackingEventClient->expects($this->never())
            ->method('fireTrackingEvent');

        $systemConfigService = new StaticSystemConfigService();
        $frwService = $this->createFirstRunWizardService(
            systemConfigService: $systemConfigService,
            eventDispatcher: $eventDispatcher,
            trackingEventClient: $trackingEventClient,
        );

        $frwService->finishFrw(true, $this->context);

        static::assertSame(1, $systemConfigService->get('core.frw.failureCount'));
    }

    public function testUpdatesFrwStateToCompletedOnFrwFinishWithTrackingEvent(): void
    {
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->with(static::isInstanceOf(FirstRunWizardFinishedEvent::class));

        $trackingEventClient = $this->createMock(TrackingEventClient::class);
        $trackingEventClient->expects($this->once())
            ->method('fireTrackingEvent');

        $systemConfigService = new StaticSystemConfigService();

        $frwService = $this->createFirstRunWizardService(
            systemConfigService: $systemConfigService,
            eventDispatcher: $eventDispatcher,
            trackingEventClient: $trackingEventClient,
        );

        $frwService->finishFrw(false, $this->context);

        static::assertNull($systemConfigService->get('core.frw.successCount'));
    }

    public function testGetLanguagePlugins(): void
    {
        $languagePlugins = [
            [
                'id' => 123456,
                'name' => 'SwagLanguagePack',
                'label' => 'Shopware Language Pack',
                'iconPath' => 'https://example.com/icon.png',
                'localizedInfo' => [
                    'name' => 'Shopware Language Pack',
                    'shortDescription' => 'Shopware Language Pack',
                ],
            ],
        ];

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->once())
            ->method('getLanguagePlugins')
            ->willReturn($languagePlugins);

        $frwService = $this->createFirstRunWizardService(
            frwClient: $frwClient,
        );

        $languagePlugins = $frwService->getLanguagePlugins(new PluginCollection(), new AppCollection(), $this->context);
        static::assertCount(1, $languagePlugins);
    }

    public function testGetDemodataPlugins(): void
    {
        $demodataPlugins = [
            [
                'id' => 123456,
                'name' => 'SwagDemodata',
                'label' => 'Shopware Demodata Plugin',
                'iconPath' => 'https://example.com/icon.png',
                'localizedInfo' => [
                    'name' => 'Shopware Demodata Plugin',
                    'shortDescription' => 'Shopware Demodata Plugin',
                ],
            ],
        ];

        $frwClient = $this->createMock(FirstRunWizardClient::class);
        $frwClient->expects($this->once())
            ->method('getDemoDataPlugins')
            ->willReturn($demodataPlugins);

        $frwService = $this->createFirstRunWizardService(
            frwClient: $frwClient,
        );

        $demodataPlugins = $frwService->getDemoDataPlugins(new PluginCollection(), new AppCollection(), $this->context);
        static::assertCount(1, $demodataPlugins);
    }

    /**
     * @param ?EntityRepository<UserConfigCollection> $userConfigRepository
     */
    private function createFirstRunWizardService(
        ?StoreService $storeService = null,
        ?SystemConfigService $systemConfigService = null,
        ?FilesystemOperator $filesystemOperator = null,
        ?bool $autoRun = true,
        ?EventDispatcherInterface $eventDispatcher = null,
        ?FirstRunWizardClient $frwClient = null,
        ?EntityRepository $userConfigRepository = null,
        ?TrackingEventClient $trackingEventClient = null,
    ): FirstRunWizardService {
        return new FirstRunWizardService(
            $storeService ?? static::createStub(StoreService::class),
            $systemConfigService ?? static::createStub(SystemConfigService::class),
            $filesystemOperator ?? static::createStub(FilesystemOperator::class),
            $autoRun ?? true,
            $eventDispatcher ?? static::createStub(EventDispatcherInterface::class),
            $frwClient ?? static::createStub(FirstRunWizardClient::class),
            $userConfigRepository ?? static::createStub(EntityRepository::class),
            $trackingEventClient ?? static::createStub(TrackingEventClient::class),
        );
    }
}
