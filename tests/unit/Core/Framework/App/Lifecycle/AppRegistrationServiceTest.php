<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\Lifecycle;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Exception\ShopIdChangeSuggestedException;
use Shopware\Core\Framework\App\Lifecycle\Registration\AppRegistrationService;
use Shopware\Core\Framework\App\Lifecycle\Registration\HandshakeFactory;
use Shopware\Core\Framework\App\Lifecycle\Registration\PrivateHandshake;
use Shopware\Core\Framework\App\Lifecycle\Registration\StoreHandshake;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\App\Recovery\AppSecret;
use Shopware\Core\Framework\App\Recovery\AppSecretStore;
use Shopware\Core\Framework\App\ShopId\FingerprintComparisonResult;
use Shopware\Core\Framework\App\ShopId\ShopId;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\App\Url\AppUrlVerifier;
use Shopware\Core\Framework\App\Url\VerificationState;
use Shopware\Core\Framework\App\Url\VerificationStatus;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Store\Services\StoreClient;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Integration\IntegrationEntity;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AppRegistrationService::class)]
class AppRegistrationServiceTest extends TestCase
{
    private HandshakeFactory&MockObject $handshakeFactoryMock;

    private MockHandler $mockHandler;

    /**
     * @var EntityRepository<AppCollection>&Stub
     */
    private EntityRepository&Stub $appRepositoryMock;

    private AppRegistrationService $appRegistrationService;

    private AppEntity $testApp;

    private AppUrlVerifier&Stub $appUrlVerifier;

    protected function setUp(): void
    {
        $this->handshakeFactoryMock = $this->createMock(HandshakeFactory::class);
        $this->appUrlVerifier = static::createStub(AppUrlVerifier::class);

        $this->mockHandler = new MockHandler([]);
        $this->appRepositoryMock = static::createStub(EntityRepository::class);
        $this->testApp = $this->createAppEntity();
        $this->appRepositoryMock->method('search')->willReturn(
            new EntitySearchResult(
                'app',
                1,
                new AppCollection([$this->testApp]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );

        $this->appRegistrationService = $this->createService($this->appRepositoryMock);
    }

    public function testDoesNotRegisterAtAppServerIfManifestHasNoSetup(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest_no_setup.xml');

        $this->handshakeFactoryMock->expects($this->never())->method('create');

        $this->appRegistrationService->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    public function testThrowsAppRegistrationExceptionIfStoreHandshakeFails(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest.xml');

        $handshake = new StoreHandshake(
            'https://shopware.swag',
            'http://app.server/register',
            'test',
            'shop-id',
            static::createStub(StoreClient::class),
            '6.5.2.0',
            new NativeClock(),
        );

        $registrationRequest = $handshake->assembleRequest();

        $handshakeMock = static::createStub(StoreHandshake::class);
        $handshakeMock->method('assembleRequest')->willReturn($registrationRequest);

        $this->handshakeFactoryMock->expects($this->once())
            ->method('create')
            ->willReturn($handshakeMock);

        $this->mockHandler->append(
            new RequestException('Unknown app', $registrationRequest),
        );

        $this->expectExceptionObject(AppException::registrationFailed('test', 'Unknown app'));

        $this->appRegistrationService->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    public function testThrowsAppRegistrationExceptionIfPrivateHandshakeFails(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest.xml');

        $handshake = new PrivateHandshake(
            'https://shopware.swag',
            's3cr3t',
            'https://app.server/register',
            'test',
            'shop-id',
            '6.5.2.0',
            new NativeClock()
        );

        $registrationRequest = $handshake->assembleRequest();

        $handshakeMock = static::createStub(PrivateHandshake::class);
        $handshakeMock->method('assembleRequest')->willReturn($registrationRequest);

        $this->handshakeFactoryMock->expects($this->once())
            ->method('create')
            ->willReturn($handshakeMock);

        $this->mockHandler->append(
            new RequestException(
                '',
                $registrationRequest,
                new Response(
                    SymfonyResponse::HTTP_BAD_REQUEST,
                    body: json_encode(['error' => 'Database error on app server'], \JSON_THROW_ON_ERROR)
                )
            ),
        );

        $this->expectExceptionObject(AppException::registrationFailed('test', 'Database error on app server'));

        $this->appRegistrationService->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    public function testThrowsAppRegistrationExceptionIfAppServerProvidesError(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest.xml');

        $handshake = new PrivateHandshake(
            'https://shopware.swag',
            's3cr3t',
            'https://app.server/register',
            'test',
            'shop-id',
            '6.5.2.0',
            new NativeClock()
        );

        $registrationRequest = $handshake->assembleRequest();

        $handshakeMock = static::createStub(PrivateHandshake::class);
        $handshakeMock->method('assembleRequest')->willReturn($registrationRequest);

        $this->handshakeFactoryMock->expects($this->once())
            ->method('create')
            ->willReturn($handshakeMock);

        $this->mockHandler->append(
            new Response(
                SymfonyResponse::HTTP_BAD_REQUEST,
                body: json_encode(['error' => 'Database error on app server'], \JSON_THROW_ON_ERROR)
            ),
        );

        $this->expectExceptionObject(AppException::registrationFailed('test', 'Database error on app server'));

        $this->appRegistrationService->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    public function testThrowsAppRegistrationExceptionIfReturnedSecretMatchesTheOldOne(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest.xml');

        $handshake = new PrivateHandshake(
            'https://shopware.swag',
            's3cr3t',
            'https://app.server/register',
            'test',
            'shop-id',
            '6.5.2.0',
            new NativeClock()
        );

        $this->testApp->setAppSecret('4pp-s3cr3t');

        $registrationRequest = $handshake->assembleRequest();

        $handshakeMock = static::createStub(PrivateHandshake::class);
        $handshakeMock->method('assembleRequest')->willReturn($registrationRequest);
        $handshakeMock->method('fetchAppProof')->willReturn('proof');

        $this->handshakeFactoryMock->expects($this->once())
            ->method('create')
            ->willReturn($handshakeMock);

        $this->mockHandler->append(
            new Response(
                SymfonyResponse::HTTP_BAD_REQUEST,
                body: json_encode([
                    'proof' => 'proof',
                    'secret' => $this->testApp->getAppSecret(),
                    'confirmation_url' => 'https://app.server/confirm',
                ], \JSON_THROW_ON_ERROR)
            ),
        );

        $this->expectExceptionObject(AppException::registrationFailed('test', 'The new app secret returned from the App must be different from the current one.'));

        $this->appRegistrationService->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    public function testSuccessfullyRegisters(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest.xml');

        $handshake = new PrivateHandshake(
            'https://shopware.swag',
            's3cr3t',
            'https://app.server/register',
            'test',
            'shop-id',
            '6.5.2.0',
            new NativeClock()
        );

        $registrationRequest = $handshake->assembleRequest();

        $handshakeMock = static::createStub(PrivateHandshake::class);
        $handshakeMock->method('assembleRequest')->willReturn($registrationRequest);
        $handshakeMock->method('fetchAppProof')->willReturn('proof');

        $this->handshakeFactoryMock->expects($this->once())
            ->method('create')
            ->willReturn($handshakeMock);

        $this->mockHandler->append(
            new Response(
                SymfonyResponse::HTTP_BAD_REQUEST,
                body: json_encode([
                    'proof' => 'proof',
                    'secret' => '4pp-s3cr3t',
                    'confirmation_url' => 'https://app.server/confirm',
                ], \JSON_THROW_ON_ERROR)
            ),
        );
        $this->mockHandler->append(new Response());

        $appRepositoryMock = $this->createMock(EntityRepository::class);
        $appRepositoryMock->method('search')->willReturn(
            new EntitySearchResult(
                'app',
                1,
                new AppCollection([$this->testApp]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );
        // Two-phase commit: the new secret is saved as unconfirmed before the confirm call, then promoted
        // to app_secret and the unconfirmed secrets cleared once the app accepts it.
        $appRepositoryMock->expects($this->once())
            ->method('update')
            ->with([['id' => $this->testApp->getId(), 'appSecret' => '4pp-s3cr3t']]);

        $appSecretStore = $this->createMock(AppSecretStore::class);
        $appSecretStore->expects($this->once())
            ->method('add')
            ->with(AppRegistrationService::APP_SECRET_TYPE_UNCONFIRMED, new AppSecret('test', '4pp-s3cr3t'));
        $appSecretStore->expects($this->once())
            ->method('forget')
            ->with(AppRegistrationService::APP_SECRET_TYPE_UNCONFIRMED, 'test');

        $appRegistrationService = $this->createService($appRepositoryMock, appSecretStore: $appSecretStore);
        $appRegistrationService->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    public function testThrowsAppRegistrationExceptionIfAppServerProvidesInvalidJson(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest.xml');

        $handshake = new PrivateHandshake(
            'https://shopware.swag',
            's3cr3t',
            'https://app.server/register',
            'test',
            'shop-id',
            '6.5.2.0',
            new NativeClock()
        );

        $registrationRequest = $handshake->assembleRequest();

        $handshakeMock = static::createStub(PrivateHandshake::class);
        $handshakeMock->method('assembleRequest')->willReturn($registrationRequest);

        $this->handshakeFactoryMock->expects($this->once())
            ->method('create')
            ->willReturn($handshakeMock);

        $this->mockHandler->append(new Response(body: '{invalid-json: test,}'));

        $this->expectExceptionObject(AppException::registrationFailed('test', 'JSON response could not be decoded'));

        $this->appRegistrationService->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    public function testThrowsAppRegistrationExceptionWithStatusCodeAndResponseBody(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest.xml');

        $handshake = new PrivateHandshake(
            'https://shopware.swag',
            's3cr3t',
            'https://app.server/register',
            'test',
            'shop-id',
            '6.5.2.0',
            new NativeClock()
        );

        $registrationRequest = $handshake->assembleRequest();

        $handshakeMock = static::createStub(PrivateHandshake::class);
        $handshakeMock->method('assembleRequest')->willReturn($registrationRequest);

        $this->handshakeFactoryMock->expects($this->once())
            ->method('create')
            ->willReturn($handshakeMock);

        $responseBody = json_encode(['some' => 'data', 'without' => 'error field'], \JSON_THROW_ON_ERROR);

        $this->mockHandler->append(
            new RequestException('Unknown app', $registrationRequest, new Response(SymfonyResponse::HTTP_INTERNAL_SERVER_ERROR, body: $responseBody)),
        );

        $this->expectExceptionObject(AppException::registrationFailed('test', 'Got status code 500, with response: ' . $responseBody));

        $this->appRegistrationService->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    public function testThrowsAppRegistrationExceptionIfAppServerProvidesNoProof(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest.xml');

        $handshake = new PrivateHandshake(
            'https://shopware.swag',
            's3cr3t',
            'https://app.server/register',
            'test',
            'shop-id',
            '6.5.2.0',
            new NativeClock()
        );

        $registrationRequest = $handshake->assembleRequest();

        $handshakeMock = static::createStub(PrivateHandshake::class);
        $handshakeMock->method('assembleRequest')->willReturn($registrationRequest);
        $handshakeMock->method('fetchAppProof')->willReturn(Uuid::randomHex());

        $this->handshakeFactoryMock->expects($this->once())
            ->method('create')
            ->willReturn($handshakeMock);

        $this->mockHandler->append(
            new Response(
                SymfonyResponse::HTTP_BAD_REQUEST,
                body: json_encode([
                    'proof' => 1337,
                    'secret' => '4pp-s3cr3t',
                    'confirmation_url' => 'https://app.server/confirm',
                ], \JSON_THROW_ON_ERROR)
            ),
        );

        $this->expectExceptionObject(AppException::registrationFailed('test', 'The app server provided no proof'));

        $this->appRegistrationService->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    public function testThrowsAppRegistrationExceptionIfAppServerProvidesInvalidProof(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest.xml');

        $handshake = new PrivateHandshake(
            'https://shopware.swag',
            's3cr3t',
            'https://app.server/register',
            'test',
            'shop-id',
            '6.5.2.0',
            new NativeClock()
        );

        $registrationRequest = $handshake->assembleRequest();

        $handshakeMock = static::createStub(PrivateHandshake::class);
        $handshakeMock->method('assembleRequest')->willReturn($registrationRequest);
        $handshakeMock->method('fetchAppProof')->willReturn(Uuid::randomHex());

        $this->handshakeFactoryMock->expects($this->once())
            ->method('create')
            ->willReturn($handshakeMock);

        $this->mockHandler->append(
            new Response(
                SymfonyResponse::HTTP_BAD_REQUEST,
                body: json_encode([
                    'proof' => Uuid::randomHex(),
                    'secret' => '4pp-s3cr3t',
                    'confirmation_url' => 'https://app.server/confirm',
                ], \JSON_THROW_ON_ERROR)
            ),
        );

        $this->expectExceptionObject(AppException::registrationFailed('test', 'The app server provided an invalid proof'));

        $this->appRegistrationService->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    public function testRegistrationFailsWhenTheAppServerSendsNoSecret(): void
    {
        $this->expectExceptionObject(AppException::registrationFailed('test', 'The app server provided no secret'));

        $this->registerWithAppServerResponse(['proof' => 'proof', 'confirmation_url' => 'https://app.server/confirm']);
    }

    public function testRegistrationFailsWhenTheAppServerSendsASecretThatIsNotAString(): void
    {
        $this->expectExceptionObject(AppException::registrationFailed('test', 'The app server provided no secret'));

        $this->registerWithAppServerResponse(['proof' => 'proof', 'secret' => 1337, 'confirmation_url' => 'https://app.server/confirm']);
    }

    public function testRegistrationFailsWhenTheAppServerSendsNoConfirmationUrl(): void
    {
        $this->expectExceptionObject(AppException::registrationFailed('test', 'The app server provided no confirmation URL'));

        $this->registerWithAppServerResponse(['proof' => 'proof', 'secret' => '4pp-s3cr3t']);
    }

    public function testKeepsPendingSecretWhenHandshakeFailsWithClientError(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest.xml');

        $handshake = new PrivateHandshake(
            'https://shopware.swag',
            's3cr3t',
            'https://app.server/register',
            'test',
            'shop-id',
            '6.5.2.0',
            new NativeClock()
        );

        $registrationRequest = $handshake->assembleRequest();

        $handshakeMock = static::createStub(PrivateHandshake::class);
        $handshakeMock->method('assembleRequest')->willReturn($registrationRequest);

        $this->handshakeFactoryMock->expects($this->once())
            ->method('create')
            ->willReturn($handshakeMock);

        // A 4xx on the handshake is not the app rejecting a confirm: it must not drop a pending secret
        // left behind by an earlier rotation that ended without a clear answer.
        $this->mockHandler->append(
            new ClientException('app rejected the handshake', $registrationRequest, new Response(SymfonyResponse::HTTP_FORBIDDEN)),
        );

        $appRepositoryMock = $this->createMock(EntityRepository::class);
        $appRepositoryMock->method('search')->willReturn(
            new EntitySearchResult(
                'app',
                1,
                new AppCollection([$this->testApp]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );
        $appRepositoryMock->expects($this->never())->method('update');

        $this->expectException(AppException::class);

        $this->createService($appRepositoryMock)
            ->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    public function testMintingASixthUnconfirmedSecretEvictsTheNewestOldMintAndKeepsTheOldest(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest.xml');

        // old-1 is the newest previous mint, old-5 the oldest — the secret the app most likely still holds.
        $appSecretStore = $this->createMock(AppSecretStore::class);
        $appSecretStore->method('find')->willReturn([
            new AppSecret('test', 'new-secret'),
            new AppSecret('test', 'old-1'),
            new AppSecret('test', 'old-2'),
            new AppSecret('test', 'old-3'),
            new AppSecret('test', 'old-4'),
            new AppSecret('test', 'old-5'),
        ]);
        $appSecretStore->expects($this->once())
            ->method('forget')
            ->with(AppRegistrationService::APP_SECRET_TYPE_UNCONFIRMED, 'test', 'old-4');

        $handshake = new PrivateHandshake(
            'https://shopware.swag',
            's3cr3t',
            'https://app.server/register',
            'test',
            'shop-id',
            '6.5.2.0',
            new NativeClock()
        );

        $registrationRequest = $handshake->assembleRequest();

        $handshakeMock = static::createStub(PrivateHandshake::class);
        $handshakeMock->method('assembleRequest')->willReturn($registrationRequest);
        $handshakeMock->method('fetchAppProof')->willReturn('proof');

        $this->handshakeFactoryMock->expects($this->once())
            ->method('create')
            ->willReturn($handshakeMock);

        $this->mockHandler->append(
            new Response(
                SymfonyResponse::HTTP_OK,
                body: json_encode([
                    'proof' => 'proof',
                    'secret' => 'new-secret',
                    'confirmation_url' => 'https://app.server/confirm',
                ], \JSON_THROW_ON_ERROR)
            ),
        );
        // The confirm fails without a clear answer, so the capped unconfirmed list is the only write.
        $this->mockHandler->append(new RequestException('confirm timed out', $registrationRequest));

        $appRepositoryMock = $this->createMock(EntityRepository::class);
        $appRepositoryMock->method('search')->willReturn(
            new EntitySearchResult(
                'app',
                1,
                new AppCollection([$this->testApp]),
                null,
                new Criteria(),
                Context::createDefaultContext()
            )
        );
        $appRepositoryMock->expects($this->never())->method('update');

        $this->expectException(AppException::class);

        $this->createService($appRepositoryMock, appSecretStore: $appSecretStore)
            ->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    public function testFailsTheRegistrationWhenAppUrlReachesAnotherShop(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest.xml');

        $exception = AppException::appUrlFailedVerification(new VerificationState('https://shopware.swag', VerificationStatus::HARD_FAIL, 1, new \DateTimeImmutable(), info: null, statusCode: 409));
        $this->appUrlVerifier->method('verifyForRegistration')->willThrowException($exception);

        $this->handshakeFactoryMock->expects($this->never())->method('create');

        $this->expectExceptionObject($exception);

        $this->appRegistrationService
            ->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    public function testFailsTheRegistrationWhenTheShopIdChangeIsSuggested(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest.xml');

        $exception = new ShopIdChangeSuggestedException(ShopId::v2('shop-id'), new FingerprintComparisonResult([], [], 75));
        $shopIdProvider = static::createStub(ShopIdProvider::class);
        $shopIdProvider->method('getShopId')->willThrowException($exception);

        $this->handshakeFactoryMock->expects($this->never())->method('create');

        $this->expectExceptionObject(AppException::registrationFailed('test', $exception->getMessage()));

        $this->createService($this->appRepositoryMock, $shopIdProvider)
            ->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    /**
     * @param array<string, mixed> $responseBody
     */
    private function registerWithAppServerResponse(array $responseBody): void
    {
        $handshake = static::createStub(PrivateHandshake::class);
        $handshake->method('assembleRequest')->willReturn(new Request('POST', 'https://app.server/register'));
        $handshake->method('fetchAppProof')->willReturn('proof');
        $this->handshakeFactoryMock->expects($this->once())->method('create')->willReturn($handshake);

        $this->mockHandler->append(new Response(body: json_encode($responseBody, \JSON_THROW_ON_ERROR)));

        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../_fixtures/manifest.xml');
        $this->appRegistrationService->registerApp($manifest, $this->testApp->getId(), 's3cr3t-4cc3s-k3y', Context::createDefaultContext());
    }

    /**
     * @param EntityRepository<AppCollection> $appRepository
     */
    private function createService(EntityRepository $appRepository, ?ShopIdProvider $shopIdProvider = null, ?AppSecretStore $appSecretStore = null): AppRegistrationService
    {
        if ($shopIdProvider === null) {
            $shopIdProvider = static::createStub(ShopIdProvider::class);
            $shopIdProvider->method('getShopId')->willReturn(ShopId::v2('shop-id'));
        }

        return new AppRegistrationService(
            $this->handshakeFactoryMock,
            new Client(['handler' => $this->mockHandler]),
            $appRepository,
            'https://shopware.swag',
            $shopIdProvider,
            '6.5.2.0',
            new NativeClock(),
            new NullLogger(),
            $appSecretStore ?? static::createStub(AppSecretStore::class),
            $this->appUrlVerifier,
        );
    }

    private function createAppEntity(): AppEntity
    {
        $app = new AppEntity();
        $app->setId(Uuid::randomHex());
        $app->setName('test');

        $integration = new IntegrationEntity();
        $integration->setId(Uuid::randomHex());
        $integration->setLabel('test-integration');
        $integration->setAccessKey('test-access-key');
        $integration->setSecretAccessKey('test-secret-key');

        $app->setIntegration($integration);

        return $app;
    }
}
