<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Resource;

use Mcp\Capability\Attribute\McpResource;
use Mcp\Schema\Result\ReadResourceResult;
use Mcp\Server\RequestContext;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\System\Currency\CurrencyCollection;

/**
 * @experimental stableVersion:v6.8.0
 */
#[Package('framework')]
#[McpResource(
    uri: 'shopware://currencies',
    name: 'shopware-currencies',
    description: 'All configured currencies with ISO codes, symbols, and conversion factors.'
)]
class CurrencyListResource
{
    /**
     * @internal
     *
     * @param EntityRepository<CurrencyCollection> $currencyRepository
     */
    public function __construct(
        private readonly EntityRepository $currencyRepository,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(?RequestContext $requestContext = null): ReadResourceResult
    {
        $result = $this->currencyRepository->search(new Criteria(), $this->contextProvider->getContext());

        $currencies = [];
        foreach ($result->getEntities() as $currency) {
            $currencies[] = [
                'id' => $currency->getId(),
                'isoCode' => $currency->getIsoCode(),
                'symbol' => $currency->getSymbol(),
                'factor' => $currency->getFactor(),
                'name' => $currency->getName(),
            ];
        }

        return McpResourceCacheHint::read([
            'uri' => 'shopware://currencies',
            'mimeType' => 'application/json',
            'text' => Json::encode($currencies),
        ], $requestContext, McpResourceCacheHint::SHOP_CONFIGURATION_TTL_MS);
    }
}
