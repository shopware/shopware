<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax\Source;

use Shopware\Core\DevOps\Tax\TaxException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @internal
 */
#[Package('checkout')]
class GovUkClient
{
    final public const ENDPOINT = 'https://www.gov.uk/api/content/vat-rates';

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly GovUkResponseParser $parser,
    ) {
    }

    /**
     * @throws TaxException
     */
    public function fetch(): PublishedCountryRates
    {
        try {
            $response = $this->client->request('GET', self::ENDPOINT, [
                'headers' => ['Accept' => 'application/json'],
                'timeout' => 30,
            ]);

            if ($response->getStatusCode() !== 200) {
                throw TaxException::publishedRatesUnusable('GOV.UK', \sprintf('it answered with HTTP %d', $response->getStatusCode()));
            }

            $payload = $response->getContent();
        } catch (ExceptionInterface $e) {
            throw TaxException::publishedRatesUnusable('GOV.UK', $e->getMessage());
        }

        return $this->parser->parse($payload);
    }
}
