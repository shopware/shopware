<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax\Source;

use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
class GovUkResponseParser
{
    private const SOURCE = 'GOV.UK';
    private const STANDARD_RATE_IN_BODY = '/standard\s+VAT\s+rate\s+is\s*(?:<[^>]+>\s*)*(\d+(?:\.\d+)?)\s*%/iu';
    private const STANDARD_RATE_IN_SUMMARY = '/standard\s+(\d+(?:\.\d+)?)\s*%/iu';
    private const REDUCED_RATE_IN_BODY = '/Reduced\s+rate[\s\S]*?(\d+(?:\.\d+)?)\s*%/iu';

    /**
     * @throws TaxException if the page cannot be trusted
     */
    public function parse(string $payload): PublishedCountryRates
    {
        [$body, $summary] = $this->readPage($payload);

        $standardFromBody = $this->readRate(preg_match(self::STANDARD_RATE_IN_BODY, $body, $inBody) === 1 ? $inBody[1] : null, 'the standard rate');
        $standardFromSummary = $this->readRate(preg_match(self::STANDARD_RATE_IN_SUMMARY, $summary, $inSummary) === 1 ? $inSummary[1] : null, 'the standard rate summary');

        if ($standardFromBody !== $standardFromSummary) {
            throw TaxException::publishedRatesUnusable(self::SOURCE, \sprintf('the page reports the standard rate as both %s%% and %s%%', $standardFromBody, $standardFromSummary));
        }

        $reduced = $this->readRate(preg_match(self::REDUCED_RATE_IN_BODY, $body, $reducedInBody) === 1 ? $reducedInBody[1] : null, 'the reduced rate');

        return new PublishedCountryRates('GB', $standardFromBody, [$reduced], upcomingStandard: null);
    }

    /**
     * @return array{string, string} the body and the summary of the page
     */
    private function readPage(string $payload): array
    {
        try {
            $page = json_decode($payload, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw TaxException::publishedRatesUnusable(self::SOURCE, 'the response is not valid JSON');
        }

        if (!\is_array($page) || array_is_list($page)) {
            throw TaxException::publishedRatesUnusable(self::SOURCE, 'the response is not a JSON object');
        }

        $body = $page['details']['body'] ?? null;
        $description = $page['description'] ?? null;
        if (!\is_string($body) || !\is_string($description)) {
            throw TaxException::publishedRatesUnusable(self::SOURCE, 'the response carries no rate description');
        }

        return [$body, $description];
    }

    private function readRate(?string $matched, string $label): int|float
    {
        if ($matched === null) {
            throw TaxException::publishedRatesUnusable(self::SOURCE, \sprintf('%s could not be read from the page', $label));
        }

        return PublishedRate::assertPlausible(PublishedRate::parse($matched, self::SOURCE), self::SOURCE, \sprintf('reported as %s', $label));
    }
}
