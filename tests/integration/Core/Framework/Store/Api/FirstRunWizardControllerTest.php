<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Store\Api;

use Doctrine\DBAL\Connection;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Store\Api\FirstRunWizardController;
use Shopware\Core\Framework\Store\Authentication\StoreRequestOptionsProvider;
use Shopware\Core\Framework\Store\Event\FirstRunWizardFinishedEvent;
use Shopware\Core\Framework\Store\Event\FirstRunWizardStartedEvent;
use Shopware\Core\Framework\Store\Services\FirstRunWizardService;
use Shopware\Core\Framework\Store\StoreException;
use Shopware\Core\Framework\Test\Store\StoreClientBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\QueryDataBag;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
class FirstRunWizardControllerTest extends TestCase
{
    use IntegrationTestBehaviour;
    use StoreClientBehaviour;

    private FirstRunWizardController $frwController;

    protected function setUp(): void
    {
        $this->frwController = static::getContainer()->get(FirstRunWizardController::class);
    }

    public function testFrwStartFiresTrackingEventAndDispatchesStartedEvent(): void
    {
        $dispatchedEvent = null;

        // Response for request of TrackingEventClient::fireTrackingEvent()
        $this->getStoreRequestHandler()->append(new Response());

        EventHookDispatcher::fromContainer(static::getContainer())->on(
            FirstRunWizardStartedEvent::class,
            static function (FirstRunWizardStartedEvent $event) use (&$dispatchedEvent): void {
                $dispatchedEvent = $event;
            }
        );

        $this->frwController->frwStart(Context::createDefaultContext());

        static::assertInstanceOf(FirstRunWizardStartedEvent::class, $dispatchedEvent);

        $lastRequest = $this->getStoreRequestHandler()->getLastRequest();
        static::assertInstanceOf(Request::class, $lastRequest);
        static::assertSame('POST', $lastRequest->getMethod());
        static::assertSame('/swplatform/tracking/events', $lastRequest->getUri()->getPath());
    }

    public function testFrwLoginStoresFrwUserToken(): void
    {
        $frwUserToken = 'frw-us3r-t0k3n';
        $expirationDate = new \DateTimeImmutable('2022-12-15');
        $context = $this->createAdminStoreContext();

        // Response for request of FirstRunWizardClient::frwLogin()
        $this->getFrwRequestHandler()->append(new Response(
            body: json_encode([
                'firstRunWizardUserToken' => [
                    'token' => $frwUserToken,
                    'expirationDate' => $expirationDate->format(Defaults::STORAGE_DATE_FORMAT),
                ],
            ], \JSON_THROW_ON_ERROR),
        ));

        $this->frwController->frwLogin(
            new RequestDataBag([
                'shopwareId' => 'shopware-id',
                'password' => 'p4ssw0rd',
            ]),
            $context
        );

        static::assertSame(
            $frwUserToken,
            $this->fetchUserConfig(FirstRunWizardService::USER_CONFIG_KEY_FRW_USER_TOKEN, FirstRunWizardService::USER_CONFIG_VALUE_FRW_USER_TOKEN)
        );
    }

    public function testUpgradesFrwTokenToStoreTokenOnSuccessfulFrwFinish(): void
    {
        $dispatchedEvent = null;
        $shopUserToken = 'sh0p-us3r-t0k3n';
        $shopSecret = 'sh0p-s3cr3t';
        $context = $this->createAdminStoreContext();

        $this->setFrwUserToken($context, 'frw-us3r-t0k3n');
        // an already completed FRW keeps the finished event from compiling the storefront theme
        static::getContainer()->get(SystemConfigService::class)->set('core.frw.completedAt', '2022-12-01T00:00:00+00:00');

        EventHookDispatcher::fromContainer(static::getContainer())->on(
            FirstRunWizardFinishedEvent::class,
            static function (FirstRunWizardFinishedEvent $event) use (&$dispatchedEvent): void {
                $dispatchedEvent = $event;
            }
        );

        // Response for request of TrackEventClient::fireTrackingEvent()
        $this->getStoreRequestHandler()->append(new Response());

        // Response for request of FirstRunWizardClient::upgradeAccessToken()
        $this->getFrwRequestHandler()->append(new Response(
            body: json_encode([
                'shopUserToken' => [
                    'token' => $shopUserToken,
                    'expirationDate' => (new \DateTimeImmutable('2022-12-15'))->format(Defaults::STORAGE_DATE_FORMAT),
                ],
                'shopSecret' => $shopSecret,
            ], \JSON_THROW_ON_ERROR),
        ));

        $this->frwController->frwFinish(
            new QueryDataBag([
                'failed' => false,
            ]),
            $context
        );

        static::assertInstanceOf(FirstRunWizardFinishedEvent::class, $dispatchedEvent);
        static::assertNull(
            $this->fetchUserConfig(FirstRunWizardService::USER_CONFIG_KEY_FRW_USER_TOKEN, FirstRunWizardService::USER_CONFIG_VALUE_FRW_USER_TOKEN)
        );
        static::assertSame(
            $shopUserToken,
            $this->fetchStoreToken($context)
        );
        static::assertSame(
            $shopSecret,
            static::getContainer()->get(SystemConfigService::class)->getString(StoreRequestOptionsProvider::CONFIG_KEY_STORE_SHOP_SECRET)
        );
    }

    public function testSetsLicenseHostAndShopSecretONSuccessfulDomainVerification(): void
    {
        $context = $this->createAdminStoreContext();

        // Response for first request of FirstRunWizardClient::getLicenseDomains()
        $this->getFrwRequestHandler()->append(new Response(
            body: json_encode([], \JSON_THROW_ON_ERROR),
        ));

        // Response for request of FirstRunWizardClient::fetchVerificationInfo()
        $this->getFrwRequestHandler()->append(new Response(
            body: json_encode([
                'fileName' => 'sw-verification-hash.html',
                'content' => 'swv3rific4ti0nh4sh',
            ], \JSON_THROW_ON_ERROR),
        ));

        // Response for request of FirstRunWizardClient::checkVerificationSecret()
        $this->getFrwRequestHandler()->append(new Response());

        // Response for second request of FirstRunWizardClient::getLicenseDomains()
        $this->getFrwRequestHandler()->append(new Response(
            body: json_encode([
                [
                    'id' => 123456,
                    'domain' => 'shopware.swag',
                    'verified' => true,
                    'edition' => [
                        'name' => 'Community Edition',
                        'label' => 'Community Edition',
                    ],
                ],
            ], \JSON_THROW_ON_ERROR),
        ));

        $this->frwController->verifyDomain(
            new QueryDataBag([
                'domain' => 'shopware.swag',
                'testEnvironment' => true,
            ]),
            $context,
        );

        static::assertSame(
            'shopware.swag',
            static::getContainer()->get(SystemConfigService::class)->getString(StoreRequestOptionsProvider::CONFIG_KEY_STORE_LICENSE_DOMAIN)
        );
    }

    #[DataProvider('invalidVerificationFiles')]
    public function testInvalidVerificationFileIsNotWrittenToThePublicFilesystem(string $fileName, string $content, string $writtenPath): void
    {
        $context = $this->createAdminStoreContext();
        $publicFilesystem = static::getContainer()->get('shopware.filesystem.public');
        static::assertInstanceOf(FilesystemOperator::class, $publicFilesystem);
        $contentsBefore = $publicFilesystem->listContents('', true)->toArray();

        // Response for request of FirstRunWizardClient::getLicenseDomains()
        $this->getFrwRequestHandler()->append(new Response(
            body: json_encode([], \JSON_THROW_ON_ERROR),
        ));

        // Response for request of FirstRunWizardClient::fetchVerificationInfo()
        $this->getFrwRequestHandler()->append(new Response(
            body: json_encode([
                'fileName' => $fileName,
                'content' => $content,
            ], \JSON_THROW_ON_ERROR),
        ));

        try {
            $this->frwController->verifyDomain(
                new QueryDataBag([
                    'domain' => 'shopware.swag',
                    'testEnvironment' => true,
                ]),
                $context,
            );
            static::fail('The domain verification must fail for an invalid verification file');
        } catch (StoreException $exception) {
            static::assertSame(StoreException::STORE_LICENSE_DOMAIN_VALIDATION_FAILED, $exception->getErrorCode());
        }

        static::assertFalse($publicFilesystem->fileExists($writtenPath));
        static::assertEquals($contentsBefore, $publicFilesystem->listContents('', true)->toArray());
        // no verification check is requested from the store
        static::assertCount(0, $this->getFrwRequestHandler());
    }

    public static function invalidVerificationFiles(): \Generator
    {
        yield 'php file name' => [
            'fileName' => 'sw-domain-hash.php',
            'content' => 'swv3rific4ti0nh4sh',
            'writtenPath' => 'sw-domain-hash.php',
        ];
        yield 'file name in a sub directory' => [
            'fileName' => 'media/sw-domain-hash.html',
            'content' => 'swv3rific4ti0nh4sh',
            'writtenPath' => 'media/sw-domain-hash.html',
        ];
        yield 'content that is not alphanumeric' => [
            'fileName' => 'sw-domain-hash.html',
            'content' => '<b>swv3rific4ti0nh4sh</b>',
            'writtenPath' => 'sw-domain-hash.html',
        ];
    }

    private function fetchUserConfig(string $configKey, string $valueKey): ?string
    {
        $value = static::getContainer()->get(Connection::class)->executeQuery(
            'SELECT value FROM user_config WHERE `key` = :key',
            ['key' => $configKey]
        )->fetchOne();

        return $value ? json_decode($value, true, flags: \JSON_THROW_ON_ERROR)[$valueKey] : null;
    }

    private function fetchStoreToken(Context $context): ?string
    {
        $source = $context->getSource();
        static::assertInstanceOf(AdminApiSource::class, $source);

        $userId = $source->getUserId();
        static::assertIsString($userId);

        $storeToken = static::getContainer()->get(Connection::class)->executeQuery(
            'SELECT store_token FROM user WHERE `id` = :userId',
            ['userId' => Uuid::fromHexToBytes($userId)]
        )->fetchOne();

        return $storeToken ?: null;
    }
}
