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
class TedbClient
{
    final public const ENDPOINT = 'https://ec.europa.eu/taxation_customs/tedb/ws/';

    /**
     * The ISO codes of the 27 member states TEDB publishes national rates for.
     */
    final public const MEMBER_STATES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];

    private const SERVICE_NAMESPACE = 'urn:ec.europa.eu:taxud:tedb:services:v1:IVatRetrievalService';
    private const SOAP_ACTION = 'urn:ec.europa.eu:taxud:tedb:services:v1:VatRetrievalService/RetrieveVatRates';
    private const UPCOMING_MONTHS = 12;

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly TedbResponseParser $parser,
    ) {
    }

    public static function supports(string $iso): bool
    {
        return \in_array($iso, self::MEMBER_STATES, true);
    }

    /**
     * Asks for the period from the date to a year after it, so that announced changes come along.
     *
     * @param list<string> $isoCodes
     *
     * @throws TaxException
     *
     * @return array<string, PublishedCountryRates> keyed by ISO code
     */
    public function fetch(array $isoCodes, string $date): array
    {
        $until = (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))
            ->modify(\sprintf('+%d months', self::UPCOMING_MONTHS))
            ->format('Y-m-d');

        try {
            $response = $this->client->request('POST', self::ENDPOINT, [
                'headers' => ['Content-Type' => 'text/xml; charset=utf-8', 'SOAPAction' => self::SOAP_ACTION],
                'body' => $this->buildEnvelope($isoCodes, $date, $until),
                'timeout' => 30,
                'max_duration' => 180,
            ]);

            if ($response->getStatusCode() !== 200) {
                throw TaxException::publishedRatesUnusable('TEDB', \sprintf('it answered with HTTP %d', $response->getStatusCode()));
            }

            $xml = $response->getContent();
        } catch (ExceptionInterface $e) {
            throw TaxException::publishedRatesUnusable('TEDB', $e->getMessage());
        }

        $rates = $this->parser->parse($xml, $date);

        $missing = array_values(array_diff($isoCodes, array_keys($rates)));
        if ($missing !== []) {
            throw TaxException::publishedRatesUnusable('TEDB', \sprintf('no rates for %s', implode(', ', $missing)));
        }

        return $rates;
    }

    /**
     * @param list<string> $isoCodes
     */
    private function buildEnvelope(array $isoCodes, string $from, string $to): string
    {
        $memberStates = '';
        foreach ($isoCodes as $iso) {
            // TEDB knows Greece as EL
            $memberStates .= \sprintf('<t:isoCode>%s</t:isoCode>', $iso === 'GR' ? 'EL' : $iso);
        }

        return \sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:svc="%1$s" xmlns:t="%1$s:types">'
            . '<soapenv:Body><svc:retrieveVatRatesReqMsg>'
            . '<t:memberStates>%2$s</t:memberStates><t:from>%3$s</t:from><t:to>%4$s</t:to>'
            . '</svc:retrieveVatRatesReqMsg></soapenv:Body></soapenv:Envelope>',
            self::SERVICE_NAMESPACE,
            $memberStates,
            $from,
            $to
        );
    }
}
