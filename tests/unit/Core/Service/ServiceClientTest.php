<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Service\Requirement\ServiceConsentRequirement;
use Shopware\Core\Service\ServiceClient;
use Shopware\Core\Service\ServiceException;
use Shopware\Core\Service\ServiceRegistry\ServiceEntry;
use Shopware\Core\Service\ServiceRegistry\ServiceStatus;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ServiceClient::class)]
class ServiceClientTest extends TestCase
{
    public static function latestInfoProvider(): \Generator
    {
        yield 'app-version + app-hash' => [
            [
                'app-version' => '6.6.0.0',
                'app-hash' => 'a5b32',
            ],
            ['app-revision', 'app-zip-url', 'app-hash-algorithm', 'app-min-shop-supported-version'],
        ];

        yield 'only app-version' => [
            [
                'app-version' => '6.6.0.0',
            ],
            ['app-hash', 'app-revision', 'app-zip-url', 'app-hash-algorithm', 'app-min-shop-supported-version'],
        ];

        yield 'app-revision + app-hash' => [
            [
                'app-revision' => '6.6.0.0',
                'app-hash' => 'a5b32',
            ],
            ['app-version', 'app-zip-url', 'app-hash-algorithm', 'app-min-shop-supported-version'],
        ];

        yield 'app-revision + app-version' => [
            [
                'app-revision' => '6.6.0.0',
                'app-version' => '6.6.0.0',
            ],
            ['app-hash', 'app-zip-url', 'app-hash-algorithm', 'app-min-shop-supported-version'],
        ];

        yield 'empty' => [
            [],
            ['app-version', 'app-hash', 'app-revision', 'app-zip-url', 'app-hash-algorithm', 'app-min-shop-supported-version'],
        ];
    }

    /**
     * @param array<string, string> $response
     * @param non-empty-array<int, string> $missingFields
     */
    #[DataProvider('latestInfoProvider')]
    public function testLatestInfoThrowsExceptionWithInvalidResponse(array $response, array $missingFields): void
    {
        static::expectExceptionObject(ServiceException::missingAppVersionInformation(...$missingFields));

        $httpClient = new MockHttpClient([
            new JsonMockResponse($response),
        ]);

        $client = new ServiceClient(
            $httpClient,
            '6.6.0.0',
            new ServiceEntry('MyCoolService', 'MyCoolService', 'https://example.com', '/app-endpoint', true, ServiceStatus::ACTIVE)
        );
        $client->latestAppInfo();
    }

    public function testLatestInfoThrowsExceptionWhenRequestFails(): void
    {
        $response = static::createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(Response::HTTP_BAD_REQUEST);

        static::expectExceptionObject(ServiceException::requestFailed($response));

        $httpClient = new MockHttpClient([
            $response,
        ]);
        $client = new ServiceClient(
            $httpClient,
            '6.6.0.0',
            new ServiceEntry('MyCoolService', 'MyCoolService', 'https://example.com', '/app-endpoint', true, ServiceStatus::ACTIVE)
        );
        $client->latestAppInfo();
    }

    public function testLatestInfoThrowsExceptionWhenTransportErrorOccurs(): void
    {
        $this->expectExceptionObject(ServiceException::requestTransportError(new \Exception('host unreachable')));

        $httpClient = new MockHttpClient([
            new MockResponse('', ['error' => 'host unreachable']),
        ]);
        $client = new ServiceClient(
            $httpClient,
            '6.6.0.0',
            new ServiceEntry('MyCoolService', 'MyCoolService', 'https://example.com', '/app-endpoint', true, ServiceStatus::ACTIVE)
        );

        $client->latestAppInfo();
    }

    public function testLatestInfoThrowsServiceExceptionForUndecodableResponse(): void
    {
        $this->expectException(ServiceException::class);

        $httpClient = new MockHttpClient([
            new MockResponse('<html>gateway timeout</html>'),
        ]);
        $client = new ServiceClient(
            $httpClient,
            '6.6.0.0',
            new ServiceEntry('MyCoolService', 'MyCoolService', 'https://example.com', '/app-endpoint', true, ServiceStatus::ACTIVE)
        );

        $client->latestAppInfo();
    }

    public function testLatestInfoAsksForTheGivenShopwareVersion(): void
    {
        $response = new JsonMockResponse([
            'app-version' => '6.7.0.0',
            'app-hash' => 'a5b32',
            'app-revision' => '6.7.0.0-a5b32',
            'app-zip-url' => 'https://example.com/service/lifecycle/app-zip/6.7.0.0',
            'app-hash-algorithm' => 'sha256',
            'app-min-shop-supported-version' => '6.7.0.0',
        ]);
        $client = new ServiceClient(
            new MockHttpClient([$response]),
            '6.6.0.0',
            new ServiceEntry('MyCoolService', 'MyCoolService', 'https://example.com', '/app-endpoint', true, ServiceStatus::ACTIVE)
        );

        $client->latestAppInfo('6.7.0.0');

        static::assertStringContainsString('shopwareVersion=6.7.0.0', $response->getRequestUrl());
    }

    public function testLatestInfo(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse((string) json_encode([
                'app-version' => '6.6.0.0',
                'app-hash' => 'a5b32',
                'app-revision' => '6.6.0.0-a5b32',
                'app-zip-url' => 'https://example.com/service/lifecycle/app-zip/6.6.0.0',
                'app-hash-algorithm' => 'sha256',
                'app-min-shop-supported-version' => '6.6.0.0',
                'app-requirements' => ['service_consent'],
            ])),
        ]);
        $client = new ServiceClient(
            $httpClient,
            '6.6.0.0',
            new ServiceEntry('MyCoolService', 'MyCoolService', 'https://example.com', '/app-endpoint', true, ServiceStatus::ACTIVE)
        );

        $appInfo = $client->latestAppInfo();

        static::assertSame('MyCoolService', $appInfo->name);
        static::assertSame('6.6.0.0', $appInfo->version);
        static::assertSame('a5b32', $appInfo->hash);
        static::assertSame('6.6.0.0-a5b32', $appInfo->revision);
        static::assertSame('https://example.com/service/lifecycle/app-zip/6.6.0.0', $appInfo->zipUrl);
        static::assertSame(['service_consent'], $appInfo->requirements);
    }

    public function testLatestInfoUsesDefaultRequirementsWhenMissing(): void
    {
        $httpClient = new MockHttpClient([
            new MockResponse((string) json_encode([
                'app-version' => '6.6.0.0',
                'app-hash' => 'a5b32',
                'app-revision' => '6.6.0.0-a5b32',
                'app-zip-url' => 'https://example.com/service/lifecycle/app-zip/6.6.0.0',
                'app-hash-algorithm' => 'sha256',
                'app-min-shop-supported-version' => '6.6.0.0',
            ])),
        ]);
        $client = new ServiceClient(
            $httpClient,
            '6.6.0.0',
            new ServiceEntry('MyCoolService', 'MyCoolService', 'https://example.com', '/app-endpoint', true, ServiceStatus::ACTIVE)
        );

        $appInfo = $client->latestAppInfo();

        static::assertSame([ServiceConsentRequirement::NAME], $appInfo->requirements);
    }
}
