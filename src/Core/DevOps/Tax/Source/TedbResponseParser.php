<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax\Source;

use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;

/**
 * Reads the answer of the TEDB VAT retrieval service into the national rates of each member state.
 *
 * @internal
 *
 * @phpstan-type Candidates array{standard: list<int|float>, reduced: list<int|float>, parking: list<int|float>}
 */
#[Package('checkout')]
class TedbResponseParser
{
    private const SOURCE = 'TEDB';
    private const MAX_PERIOD_AGE_MONTHS = 24;

    /**
     * @throws TaxException if the answer cannot be trusted
     *
     * @return array<string, PublishedCountryRates> keyed by ISO code, Greece as GR
     */
    public function parse(string $xml, string $date): array
    {
        $xpath = new \DOMXPath($this->load($xml));

        $faults = $xpath->query('//*[local-name()=\'Fault\']');
        $fault = $faults === false ? null : $faults->item(0);
        if ($fault instanceof \DOMElement) {
            throw TaxException::publishedRatesUnusable(self::SOURCE, 'SOAP fault: ' . trim((string) $xpath->evaluate('string(.//*[local-name()=\'faultstring\'])', $fault)));
        }

        $results = $xpath->query('//*[local-name()=\'vatRateResults\']');
        if ($results === false || $results->length === 0) {
            throw TaxException::publishedRatesUnusable(self::SOURCE, 'the response contains no vatRateResults');
        }

        /** @var array<string, array<string, Candidates>> $candidates iso => period start => candidates */
        $candidates = [];
        $latestStartedPeriod = null;

        foreach ($results as $result) {
            if (!$result instanceof \DOMElement) {
                continue;
            }

            $memberState = strtoupper(trim((string) $xpath->evaluate('string(*[local-name()=\'memberState\'])', $result)));
            if ($memberState === '') {
                continue;
            }

            $periodStart = $this->readPeriodStart((string) $xpath->evaluate('string(*[local-name()=\'situationOn\'])', $result));
            if ($periodStart <= $date && ($latestStartedPeriod === null || $periodStart > $latestStartedPeriod)) {
                $latestStartedPeriod = $periodStart;
            }

            $value = trim((string) $xpath->evaluate('string(*[local-name()=\'rate\']/*[local-name()=\'value\'])', $result));
            if ($value === '') {
                continue;
            }

            $iso = $memberState === 'EL' ? 'GR' : $memberState;
            $candidates[$iso][$periodStart] ??= ['standard' => [], 'reduced' => [], 'parking' => []];

            $kind = $this->rateKind($xpath, $result);
            if ($kind !== null) {
                $candidates[$iso][$periodStart][$kind][] = PublishedRate::parse($value, self::SOURCE);
            }
        }

        $this->assertRecentPeriod($latestStartedPeriod, $date);

        $rates = [];
        foreach ($candidates as $iso => $periods) {
            $rates[$iso] = $this->resolveCountry((string) $iso, $periods, $date);
        }

        return $rates;
    }

    private function load(string $xml): \DOMDocument
    {
        if (trim($xml) === '') {
            throw TaxException::publishedRatesUnusable(self::SOURCE, 'the response is empty');
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $document = new \DOMDocument();
            if (!$document->loadXML($xml, \LIBXML_NONET)) {
                throw TaxException::publishedRatesUnusable(self::SOURCE, 'the response is not valid XML');
            }

            if ($document->doctype !== null) {
                throw TaxException::publishedRatesUnusable(self::SOURCE, 'the response declares a DOCTYPE');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $document;
    }

    /**
     * @return 'standard'|'reduced'|'parking'|null null for everything that is not a national rate
     */
    private function rateKind(\DOMXPath $xpath, \DOMElement $result): ?string
    {
        if ($this->isTerritorialComment((string) $xpath->evaluate('string(*[local-name()=\'comment\'])', $result))) {
            return null;
        }

        $type = trim((string) $xpath->evaluate('string(*[local-name()=\'rate\']/*[local-name()=\'type\'])', $result));
        $hasGoodsCodes = (bool) $xpath->evaluate('boolean(*[local-name()=\'cnCodes\' or local-name()=\'cpaCodes\'])', $result);
        $hasCategory = (bool) $xpath->evaluate('boolean(*[local-name()=\'category\'])', $result);

        if ($type === 'DEFAULT' && !$hasGoodsCodes && !$hasCategory) {
            return 'standard';
        }

        if ($type === 'SUPER_REDUCED_RATE' || ($type === 'REDUCED_RATE' && $hasGoodsCodes)) {
            return 'reduced';
        }

        return $type === 'PARKING_RATE' ? 'parking' : null;
    }

    /**
     * A territorial marker such as "VAT - Canary Islands - ", not a legal citation that annotates a national rate.
     */
    private function isTerritorialComment(string $comment): bool
    {
        return preg_match('/^VAT\s+-\s+.+?-\s*$/uD', trim($comment)) === 1;
    }

    private function readPeriodStart(string $situationOn): string
    {
        $startDate = substr(trim($situationOn), 0, 10);
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $startDate, new \DateTimeZone('UTC'));

        if ($parsed === false || $parsed->format('Y-m-d') !== $startDate) {
            throw TaxException::publishedRatesUnusable(self::SOURCE, \sprintf('unreadable situationOn value "%s"', $startDate));
        }

        return $startDate;
    }

    private function assertRecentPeriod(?string $latestStartedPeriod, string $date): void
    {
        if ($latestStartedPeriod === null) {
            throw TaxException::publishedRatesUnusable(self::SOURCE, \sprintf('no rate period had started on %s', $date));
        }

        $oldestAllowedStart = (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))
            ->modify(\sprintf('-%d months', self::MAX_PERIOD_AGE_MONTHS))
            ->format('Y-m-d');

        if ($latestStartedPeriod < $oldestAllowedStart) {
            throw TaxException::publishedRatesUnusable(self::SOURCE, \sprintf(
                'the data looks frozen: its newest rate period starts %s, which is more than %d months before %s',
                $latestStartedPeriod,
                self::MAX_PERIOD_AGE_MONTHS,
                $date
            ));
        }
    }

    /**
     * @param array<string, Candidates> $periods
     */
    private function resolveCountry(string $iso, array $periods, string $date): PublishedCountryRates
    {
        ksort($periods);

        $inForce = null;
        foreach (array_keys($periods) as $periodStart) {
            if ($periodStart <= $date) {
                $inForce = $periodStart;
            }
        }

        if ($inForce === null) {
            throw TaxException::publishedRatesUnusable(self::SOURCE, \sprintf('no rate period of "%s" was in force on %s', $iso, $date));
        }

        $current = $periods[$inForce];
        $standard = $this->resolveStandard($iso, $current['standard']);
        if ($standard === null) {
            throw TaxException::publishedRatesUnusable(self::SOURCE, \sprintf('no standard VAT rate for "%s"', $iso));
        }

        $reduced = PublishedRate::sort(array_values(array_filter(
            $current['reduced'],
            static fn (int|float $rate): bool => $rate < $standard
        )));

        $upcoming = [];
        $previous = $standard;
        foreach ($periods as $periodStart => $candidates) {
            if ($periodStart <= $date) {
                continue;
            }

            $announced = $this->resolveStandard($iso, $candidates['standard']);
            if ($announced !== null && $announced !== $previous) {
                $upcoming[$periodStart] = $announced;
                $previous = $announced;
            }
        }

        return new PublishedCountryRates(
            $iso,
            $standard,
            $reduced,
            PublishedRate::sort($current['parking']),
            $upcoming,
        );
    }

    /**
     * @param list<int|float> $standardRates
     */
    private function resolveStandard(string $iso, array $standardRates): int|float|null
    {
        $standardRates = PublishedRate::sort($standardRates);
        if ($standardRates === []) {
            return null;
        }

        if (\count($standardRates) > 1) {
            throw TaxException::publishedRatesUnusable(self::SOURCE, \sprintf('more than one national standard VAT rate for "%s": %s', $iso, implode(', ', $standardRates)));
        }

        return PublishedRate::assertPlausible($standardRates[0], self::SOURCE, \sprintf('reported as the standard rate of "%s"', $iso));
    }
}
