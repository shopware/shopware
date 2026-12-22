<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax\Source;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\Source\GovUkClient;
use Shopware\Core\DevOps\Tax\Source\GovUkResponseParser;
use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(GovUkClient::class)]
class GovUkClientTest extends TestCase
{
    public function testAsksForTheJsonPage(): void
    {
        $requests = [];
        $client = new GovUkClient(
            new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
                $requests[] = [$method, $url, $options];

                return new MockResponse((string) file_get_contents(__DIR__ . '/../_fixtures/govuk-vat-rates-2026-12-22.json'));
            }),
            new GovUkResponseParser()
        );

        $rates = $client->fetch();

        static::assertSame(20, $rates->standard);
        static::assertSame(['GET', 'https://www.gov.uk/api/content/vat-rates'], [$requests[0][0], $requests[0][1]]);
        static::assertContains('Accept: application/json', $requests[0][2]['headers']);
    }

    public function testRejectsAnHttpError(): void
    {
        $client = new GovUkClient(new MockHttpClient(new MockResponse('', ['http_code' => 404])), new GovUkResponseParser());

        $this->expectExceptionObject(TaxException::publishedRatesUnusable('GOV.UK', 'it answered with HTTP 404'));

        $client->fetch();
    }

    public function testRejectsANetworkError(): void
    {
        $client = new GovUkClient(
            new MockHttpClient(static fn (): never => throw new TransportException('timed out')),
            new GovUkResponseParser()
        );

        $this->expectExceptionObject(TaxException::publishedRatesUnusable('GOV.UK', 'timed out'));

        $client->fetch();
    }
}
