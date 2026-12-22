<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax\Source;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\Source\GovUkResponseParser;
use Shopware\Core\DevOps\Tax\Source\PublishedRate;
use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(GovUkResponseParser::class)]
#[CoversClass(PublishedRate::class)]
class GovUkResponseParserTest extends TestCase
{
    public function testReadsTheStandardAndReducedRateFromARecordedPage(): void
    {
        $payload = file_get_contents(__DIR__ . '/../_fixtures/govuk-vat-rates-2026-12-22.json');
        static::assertIsString($payload);

        $rates = (new GovUkResponseParser())->parse($payload);

        static::assertSame('GB', $rates->iso);
        static::assertSame(20, $rates->standard);
        static::assertSame([5], $rates->reduced, 'neither the zero rate nor the 17.5% of 2011 is a reduced rate');
        static::assertSame([], $rates->parking);
        static::assertNull($rates->upcomingStandard, 'GOV.UK reports no upcoming rates');
    }

    public function testRejectsAPageThatContradictsItself(): void
    {
        $page = (string) json_encode([
            'description' => 'Current VAT rates - standard 17.5%',
            'details' => ['body' => '<p>The standard VAT rate is <em>20%</em></p><tr><th>Reduced rate</th><td>5%</td></tr>'],
        ]);

        $this->expectExceptionObject(TaxException::publishedRatesUnusable('GOV.UK', 'the page reports the standard rate as both 20% and 17.5%'));

        (new GovUkResponseParser())->parse($page);
    }

    public function testRejectsAPageWithoutAReducedRate(): void
    {
        $page = (string) json_encode([
            'description' => 'Current VAT rates - standard 20%',
            'details' => ['body' => '<p>The standard VAT rate is <em>20%</em></p>'],
        ]);

        $this->expectExceptionObject(TaxException::publishedRatesUnusable('GOV.UK', 'the reduced rate could not be read from the page'));

        (new GovUkResponseParser())->parse($page);
    }

    public function testRejectsAnImplausibleRate(): void
    {
        $page = (string) json_encode([
            'description' => 'Current VAT rates - standard 200%',
            'details' => ['body' => '<p>The standard VAT rate is <em>200%</em></p><tr><th>Reduced rate</th><td>5%</td></tr>'],
        ]);

        $this->expectExceptionObject(TaxException::publishedRatesUnusable('GOV.UK', 'the rate 200 reported as the standard rate is outside the plausible range'));

        (new GovUkResponseParser())->parse($page);
    }

    public function testRejectsAResponseThatIsNotJson(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('GOV.UK', 'the response is not valid JSON'));

        (new GovUkResponseParser())->parse('<html>maintenance</html>');
    }

    public function testRejectsAResponseThatIsNotAnObject(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('GOV.UK', 'the response is not a JSON object'));

        (new GovUkResponseParser())->parse('[]');
    }

    public function testRejectsAResponseWithoutADescription(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('GOV.UK', 'the response carries no rate description'));

        (new GovUkResponseParser())->parse('{"description":"standard 20%"}');
    }
}
