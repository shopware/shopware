<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax\Source;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\Source\TedbClient;
use Shopware\Core\DevOps\Tax\Source\TedbResponseParser;
use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TedbClient::class)]
class TedbClientTest extends TestCase
{
    public function testAsksForTheDateAndTheYearAfterIt(): void
    {
        $requests = [];
        $client = new TedbClient(
            new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
                $requests[] = [$method, $url, $options];

                return new MockResponse($this->readFixture());
            }),
            new TedbResponseParser()
        );

        $rates = $client->fetch(['DE', 'GR', 'FI'], '2026-12-22');

        static::assertSame(24, $rates['GR']->standard);
        static::assertCount(1, $requests);
        [$method, $url, $options] = $requests[0];
        static::assertSame('POST', $method);
        static::assertSame('https://ec.europa.eu/taxation_customs/tedb/ws/', $url);
        static::assertContains('SOAPAction: urn:ec.europa.eu:taxud:tedb:services:v1:VatRetrievalService/RetrieveVatRates', $options['headers']);
        static::assertStringContainsString('<t:memberStates><t:isoCode>DE</t:isoCode><t:isoCode>EL</t:isoCode><t:isoCode>FI</t:isoCode></t:memberStates>', $options['body'], 'TEDB knows Greece as EL');
        static::assertStringContainsString('<t:from>2026-12-22</t:from><t:to>2027-12-22</t:to>', $options['body']);
    }

    public function testSupportsTheMemberStatesOnly(): void
    {
        static::assertCount(27, TedbClient::MEMBER_STATES);
        static::assertTrue(TedbClient::supports('GR'));
        static::assertTrue(TedbClient::supports('DE'));
        static::assertFalse(TedbClient::supports('GB'));
        static::assertFalse(TedbClient::supports('EL'));
        static::assertFalse(TedbClient::supports('CH'));
    }

    public function testRejectsAResponseWithoutARequestedCountry(): void
    {
        $client = new TedbClient(new MockHttpClient(new MockResponse($this->readFixture())), new TedbResponseParser());

        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'no rates for DK, SE'));

        $client->fetch(['DE', 'DK', 'SE'], '2026-12-22');
    }

    public function testRejectsAnHttpError(): void
    {
        $client = new TedbClient(new MockHttpClient(new MockResponse('', ['http_code' => 503])), new TedbResponseParser());

        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'it answered with HTTP 503'));

        $client->fetch(['DE'], '2026-12-22');
    }

    public function testRejectsANetworkError(): void
    {
        $client = new TedbClient(new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host'])), new TedbResponseParser());

        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'Could not resolve host'));

        $client->fetch(['DE'], '2026-12-22');
    }

    private function readFixture(): string
    {
        $xml = file_get_contents(__DIR__ . '/../_fixtures/tedb-rates-2026-12-22.xml');
        static::assertIsString($xml);

        return $xml;
    }
}
