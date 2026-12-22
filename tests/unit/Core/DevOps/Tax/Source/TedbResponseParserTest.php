<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax\Source;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\Source\PublishedCountryRates;
use Shopware\Core\DevOps\Tax\Source\TedbResponseParser;
use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TedbResponseParser::class)]
#[CoversClass(PublishedCountryRates::class)]
class TedbResponseParserTest extends TestCase
{
    private const DATE = '2026-12-22';

    private const PERIOD = '2026-07-01+02:00';

    private TedbResponseParser $parser;

    protected function setUp(): void
    {
        $this->parser = new TedbResponseParser();
    }

    public function testReadsTheNationalRatesFromARecordedResponse(): void
    {
        $rates = $this->parser->parse($this->readFixture(), self::DATE);

        static::assertSame(['AT', 'BE', 'DE', 'ES', 'FI', 'GR', 'LU', 'PT'], $this->sorted(array_keys($rates)));
        static::assertSame(20, $rates['AT']->standard);
        static::assertSame([4.9, 10, 13], $rates['AT']->reduced, 'the regional 19% of Jungholz is no reduced rate');
        static::assertSame(21, $rates['ES']->standard, 'the Canary Islands standard rate is not the national one');
        static::assertSame([4, 10], $rates['ES']->reduced, 'the 4% super reduced rate carries a category and no goods codes');
        static::assertSame(19, $rates['DE']->standard);
        static::assertSame([7], $rates['DE']->reduced);
        static::assertSame(21, $rates['BE']->standard, 'a standard rate annotated with a legal citation is kept');
        static::assertSame(25.5, $rates['FI']->standard);
        static::assertSame([10, 13.5], $rates['FI']->reduced);
        static::assertSame(24, $rates['GR']->standard, 'TEDB reports Greece as EL');
        static::assertArrayNotHasKey('EL', $rates);
    }

    public function testRecordedResponseCarriesTheParkingRates(): void
    {
        $rates = $this->parser->parse($this->readFixture(), self::DATE);

        static::assertSame([12], $rates['BE']->parking);
        static::assertSame([13], $rates['GR']->parking);
        static::assertSame([14], $rates['LU']->parking);
        static::assertSame([13], $rates['PT']->parking);
        static::assertSame([], $rates['AT']->parking);
        static::assertSame([], $rates['DE']->parking);
        static::assertSame([], $rates['ES']->parking);
        static::assertSame([], $rates['FI']->parking);
    }

    public function testRecordedResponseAnnouncesNoChangeOfTheStandardRate(): void
    {
        $rates = $this->parser->parse($this->readFixture(), self::DATE);

        static::assertSame([], $rates['FI']->upcomingStandard, 'the period starting 2027-01-01 repeats 25.5');
        static::assertSame([], $rates['DE']->upcomingStandard);
        static::assertSame(23, $rates['PT']->standard, 'Portugal has no newer period, so the one of 2026-01-01 is in force');
    }

    public function testTakesTheNationalStandardRateOverTheCanaryIslandsRate(): void
    {
        $rates = $this->parse(
            $this->createEntry('ES', 'DEFAULT', '7.0', comment: 'VAT - Canary Islands - ')
            . $this->createEntry('ES', 'DEFAULT', '21.0')
        );

        static::assertSame(21, $rates['ES']->standard);
    }

    public function testDropsTheDuplicateImportEntry(): void
    {
        $rates = $this->parse(
            $this->createEntry('DE', 'DEFAULT', '19.0', comment: 'VAT - Import - ')
            . $this->createEntry('DE', 'DEFAULT', '19.0')
            . $this->createEntry('DE', 'REDUCED_RATE', '7.0', codes: 'cn')
        );

        static::assertSame(19, $rates['DE']->standard);
        static::assertSame([7], $rates['DE']->reduced);
    }

    public function testKeepsAStandardRateAnnotatedWithALegalCitation(): void
    {
        $rates = $this->parse($this->createEntry('BE', 'DEFAULT', '21.0', comment: '&lt;p&gt;Article 1 of the Royal Decree n° 20&lt;/p&gt;'));

        static::assertSame(21, $rates['BE']->standard);
    }

    public function testExcludesAReducedRateOfOneRegion(): void
    {
        $rates = $this->parse(
            $this->createEntry('AT', 'DEFAULT', '20.0')
            . $this->createEntry('AT', 'REDUCED_RATE', '19.0', category: 'REGION', comment: 'Jungholz, Mittelberg')
            . $this->createEntry('AT', 'REDUCED_RATE', '13.0', codes: 'cn', category: 'PLANT')
            . $this->createEntry('AT', 'REDUCED_RATE', '10.0', codes: 'cn', category: 'FOODSTUFFS')
        );

        static::assertSame([10, 13], $rates['AT']->reduced);
    }

    public function testKeepsASuperReducedRateThatCarriesOnlyACategory(): void
    {
        $rates = $this->parse(
            $this->createEntry('ES', 'DEFAULT', '21.0')
            . $this->createEntry('ES', 'REDUCED_RATE', '10.0', codes: 'cn', category: 'FOODSTUFFS')
            . $this->createEntry('ES', 'SUPER_REDUCED_RATE', '4.0', category: 'EXEMPTION_SUPERREDUCED', comment: '-')
        );

        static::assertSame([4, 10], $rates['ES']->reduced);
    }

    public function testKeepsAParkingRateOutOfTheReducedSet(): void
    {
        $rates = $this->parse(
            $this->createEntry('LU', 'DEFAULT', '17.0')
            . $this->createEntry('LU', 'PARKING_RATE', '14.0', codes: 'cn', category: 'NEW_PARKING_RATE')
            . $this->createEntry('LU', 'SUPER_REDUCED_RATE', '3.0', codes: 'cn', category: 'FOODSTUFFS')
        );

        static::assertSame([3], $rates['LU']->reduced);
        static::assertSame([14], $rates['LU']->parking);
    }

    public function testKeepsAParkingRateThatIsAlsoAReducedRateInBothSets(): void
    {
        $rates = $this->parse(
            $this->createEntry('BE', 'DEFAULT', '21.0')
            . $this->createEntry('BE', 'PARKING_RATE', '12.0', codes: 'cn', category: 'NEW_PARKING_RATE')
            . $this->createEntry('BE', 'REDUCED_RATE', '12.0', codes: 'cn', category: 'COAL')
            . $this->createEntry('BE', 'REDUCED_RATE', '6.0', codes: 'cn', category: 'PLANT')
        );

        static::assertSame([6, 12], $rates['BE']->reduced, 'a genuine reduced rate stays in the reduced set');
        static::assertSame([12], $rates['BE']->parking);
    }

    public function testDropsAReducedRateAtOrAboveTheStandardRate(): void
    {
        $rates = $this->parse(
            $this->createEntry('DE', 'DEFAULT', '19.0')
            . $this->createEntry('DE', 'REDUCED_RATE', '19.0', codes: 'cn')
            . $this->createEntry('DE', 'REDUCED_RATE', '21.0', codes: 'cn')
            . $this->createEntry('DE', 'REDUCED_RATE', '7.0', codes: 'cn')
        );

        static::assertSame([7], $rates['DE']->reduced);
    }

    public function testSkipsEntriesWithoutARateValue(): void
    {
        $rates = $this->parse(
            $this->createEntry('DE', 'NOT_APPLICABLE')
            . $this->createEntry('DE', 'EXEMPTED')
            . $this->createEntry('DE', 'DEFAULT', '19.0')
        );

        static::assertSame(19, $rates['DE']->standard);
        static::assertSame([], $rates['DE']->reduced);
    }

    public function testNeverMistakesAGoodsCodeForTheRateValue(): void
    {
        $rates = $this->parse(
            $this->createEntry('DE', 'DEFAULT', '19.0')
            . $this->createEntry('DE', 'REDUCED_RATE', codes: 'cn', code: '0004')
        );

        static::assertSame([], $rates['DE']->reduced);
    }

    public function testRoundsToThreeDecimalsAndKeepsWholeRatesAsIntegers(): void
    {
        $rates = $this->parse(
            $this->createEntry('FI', 'DEFAULT', '25.5000')
            . $this->createEntry('FI', 'SUPER_REDUCED_RATE', '10.0')
            . $this->createEntry('FI', 'SUPER_REDUCED_RATE', '4.9004')
        );

        static::assertSame(25.5, $rates['FI']->standard);
        static::assertSame([4.9, 10], $rates['FI']->reduced);
    }

    public function testAnnouncesAChangedStandardRateFromItsPeriod(): void
    {
        $rates = $this->parse(
            $this->createEntry('FI', 'DEFAULT', '25.5')
            . $this->createEntry('FI', 'DEFAULT', '26.0', situationOn: '2027-01-01+01:00')
            . $this->createEntry('FI', 'DEFAULT', '26.0', situationOn: '2027-04-01+02:00')
            . $this->createEntry('FI', 'DEFAULT', '25.0', situationOn: '2027-07-01+02:00')
        );

        static::assertSame(25.5, $rates['FI']->standard);
        static::assertSame(['2027-01-01' => 26, '2027-07-01' => 25], $rates['FI']->upcomingStandard, 'a period that repeats the rate announces nothing');
    }

    public function testTheNewestStartedPeriodIsTheCurrentOne(): void
    {
        $rates = $this->parse(
            $this->createEntry('FI', 'DEFAULT', '24.0', situationOn: '2026-01-01+01:00')
            . $this->createEntry('FI', 'DEFAULT', '25.5', situationOn: self::DATE . '+01:00')
            . $this->createEntry('FI', 'SUPER_REDUCED_RATE', '10.0', situationOn: self::DATE . '+01:00')
            . $this->createEntry('FI', 'SUPER_REDUCED_RATE', '9.0', situationOn: '2026-01-01+01:00')
        );

        static::assertSame(25.5, $rates['FI']->standard, 'a period that starts on the date is in force');
        static::assertSame([10], $rates['FI']->reduced);
        static::assertSame([], $rates['FI']->upcomingStandard);
    }

    public function testAnAnnouncedPeriodWithoutAStandardRateAnnouncesNothing(): void
    {
        $rates = $this->parse(
            $this->createEntry('FI', 'DEFAULT', '25.5')
            . $this->createEntry('FI', 'SUPER_REDUCED_RATE', '10.0', situationOn: '2027-01-01+01:00')
        );

        static::assertSame([], $rates['FI']->upcomingStandard);
    }

    public function testRejectsAnImplausibleAnnouncedStandardRate(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'the rate 42 reported as the standard rate of "FI" is outside the plausible range'));

        $this->parse(
            $this->createEntry('FI', 'DEFAULT', '25.5')
            . $this->createEntry('FI', 'DEFAULT', '42.0', situationOn: '2027-01-01+01:00')
        );
    }

    public function testRejectsASoapFault(): void
    {
        $fault = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<env:Envelope xmlns:env="http://schemas.xmlsoap.org/soap/envelope/"><env:Body>'
            . '<env:Fault><faultstring>TEDB-ERR-2 - Request is not valid</faultstring></env:Fault>'
            . '</env:Body></env:Envelope>';

        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'SOAP fault: TEDB-ERR-2 - Request is not valid'));

        $this->parser->parse($fault, self::DATE);
    }

    public function testRejectsAResponseWithoutRateEntries(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'the response contains no vatRateResults'));

        $this->parse('');
    }

    public function testRejectsAnEmptyResponse(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'the response is empty'));

        $this->parser->parse('  ', self::DATE);
    }

    public function testRejectsAResponseThatIsNotXml(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'the response is not valid XML'));

        $this->parser->parse('<html><body>maintenance', self::DATE);
    }

    public function testRejectsADocumentWithADoctype(): void
    {
        $xml = '<?xml version="1.0"?><!DOCTYPE env [<!ENTITY rate "19.0">]>'
            . '<env:Envelope xmlns:env="http://schemas.xmlsoap.org/soap/envelope/"><env:Body>'
            . $this->createEntry('DE', 'DEFAULT', '&rate;')
            . '</env:Body></env:Envelope>';

        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'the response declares a DOCTYPE'));

        $this->parser->parse($xml, self::DATE);
    }

    public function testRejectsTwoUnqualifiedStandardRatesOfOneCountry(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'more than one national standard VAT rate for "ES": 7, 21'));

        $this->parse(
            $this->createEntry('ES', 'DEFAULT', '7.0')
            . $this->createEntry('ES', 'DEFAULT', '21.0')
        );
    }

    public function testRejectsACountryWithoutAStandardRate(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'no standard VAT rate for "DE"'));

        $this->parse($this->createEntry('DE', 'REDUCED_RATE', '7.0', codes: 'cn'));
    }

    public function testRejectsAStandardRateOutsideThePlausibleRange(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'the rate 42 reported as the standard rate of "DE" is outside the plausible range'));

        $this->parse($this->createEntry('DE', 'DEFAULT', '42.0'));
    }

    public function testRejectsAStandardRateOfZero(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'the rate 0 reported as the standard rate of "DE" is outside the plausible range'));

        $this->parse($this->createEntry('DE', 'DEFAULT', '0.0'));
    }

    public function testRejectsAnUnreadableRateValue(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'unreadable rate value "twenty"'));

        $this->parse($this->createEntry('DE', 'DEFAULT', 'twenty'));
    }

    public function testRejectsAFrozenRecord(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'the data looks frozen: its newest rate period starts 2020-01-01, which is more than 24 months before 2026-12-22'));

        $this->parse($this->createEntry('DE', 'DEFAULT', '19.0', situationOn: '2020-01-01+01:00'));
    }

    public function testAcceptsAPeriodThatStartedExactlyTwentyFourMonthsBefore(): void
    {
        $rates = $this->parse($this->createEntry('DE', 'DEFAULT', '19.0', situationOn: '2024-12-22+01:00'));

        static::assertSame(19, $rates['DE']->standard);
    }

    public function testAnAnnouncedPeriodDoesNotCountAsStarted(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'no rate period had started on 2026-12-22'));

        $this->parse($this->createEntry('DE', 'DEFAULT', '19.0', situationOn: '2027-01-01+01:00'));
    }

    public function testRejectsACountryWithoutAPeriodInForce(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'no rate period of "FI" was in force on 2026-12-22'));

        $this->parse(
            $this->createEntry('DE', 'DEFAULT', '19.0')
            . $this->createEntry('FI', 'DEFAULT', '25.5', situationOn: '2027-01-01+01:00')
        );
    }

    public function testRejectsAnUnreadablePeriodStart(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'unreadable situationOn value "not-a-date"'));

        $this->parse($this->createEntry('DE', 'DEFAULT', '19.0', situationOn: 'not-a-date'));
    }

    public function testRejectsAnImpossiblePeriodStart(): void
    {
        $this->expectExceptionObject(TaxException::publishedRatesUnusable('TEDB', 'unreadable situationOn value "2026-02-31"'));

        $this->parse($this->createEntry('DE', 'DEFAULT', '19.0', situationOn: '2026-02-31+01:00'));
    }

    /**
     * @return array<string, PublishedCountryRates>
     */
    private function parse(string $entries): array
    {
        return $this->parser->parse($this->wrapInEnvelope($entries), self::DATE);
    }

    private function readFixture(): string
    {
        $xml = file_get_contents(__DIR__ . '/../_fixtures/tedb-rates-2026-12-22.xml');
        static::assertIsString($xml);

        return $xml;
    }

    /**
     * @param list<string|int> $values
     *
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        $values = array_map('strval', $values);
        sort($values);

        return $values;
    }

    private function createEntry(
        string $memberState,
        string $type,
        ?string $value = null,
        ?string $comment = null,
        ?string $category = null,
        ?string $codes = null,
        string $code = '0201',
        string $situationOn = self::PERIOD,
    ): string {
        $valueXml = $value === null ? '' : '<value>' . $value . '</value>';
        $codesXml = $codes === null ? '' : \sprintf('<%1$sCodes><code><value>%2$s</value></code></%1$sCodes>', $codes, $code);
        $categoryXml = $category === null ? '' : '<category><identifier>' . $category . '</identifier></category>';
        $commentXml = $comment === null ? '' : '<comment>' . $comment . '</comment>';

        return '<vatRateResults><memberState>' . $memberState . '</memberState>'
            . '<rate><type>' . $type . '</type>' . $valueXml . '</rate>'
            . '<situationOn>' . $situationOn . '</situationOn>' . $codesXml . $categoryXml . $commentXml
            . '</vatRateResults>';
    }

    private function wrapInEnvelope(string $entries): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<env:Envelope xmlns:env="http://schemas.xmlsoap.org/soap/envelope/"><env:Body>'
            . '<ns0:retrieveVatRatesRespMsg xmlns="urn:ec.europa.eu:taxud:tedb:services:v1:IVatRetrievalService:types"'
            . ' xmlns:ns0="urn:ec.europa.eu:taxud:tedb:services:v1:IVatRetrievalService">'
            . $entries
            . '</ns0:retrieveVatRatesRespMsg></env:Body></env:Envelope>';
    }
}
