<?php declare(strict_types=1);

namespace Shopware\Core\System\Snippet\SalesChannel;

use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Adapter\Translation\Translator;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\Snippet\Extension\SnippetRouteExtension;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @experimental stableVersion:v6.8.0 feature:STORE_API_SNIPPETS
 */
#[Package('discovery')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]])]
class SnippetRoute extends AbstractSnippetRoute
{
    /**
     * @internal
     */
    public function __construct(
        private readonly SalesChannelSnippetLoader $snippetLoader,
        private readonly CacheTagCollector $cacheTagCollector,
        private readonly ExtensionDispatcher $extensions,
    ) {
    }

    #[Route(
        path: '/store-api/snippet',
        name: 'store-api.snippet',
        methods: [Request::METHOD_GET, Request::METHOD_QUERY],
        defaults: [PlatformRequest::ATTRIBUTE_HTTP_CACHE => true],
    )]
    public function load(Request $request, SalesChannelContext $context): SnippetRouteResponse
    {
        return $this->extensions->publish(
            name: SnippetRouteExtension::NAME,
            extension: new SnippetRouteExtension($request, $context),
            function: $this->_load(...),
        );
    }

    public function getDecorated(): AbstractSnippetRoute
    {
        throw new DecorationPatternException(self::class);
    }

    private function _load(Request $request, SalesChannelContext $context): SnippetRouteResponse
    {
        $parameters = $request->isMethod(Request::METHOD_QUERY) ? $request->request : $request->query;
        $results = $this->snippetLoader->load(
            $this->parseList($parameters->getString('languageIds')),
            $this->parseList($parameters->getString('prefixes')),
            $context
        );

        foreach ($results as $result) {
            $this->cacheTagCollector->addTag(Translator::tag($result->snippetSetId));
        }

        $response = new SnippetRouteResponse(new SnippetSetResultList(...$results));

        $hashes = array_map(static fn (SnippetSetResult $result): string => $result->hash, $results);
        // a single set keeps its own hash as etag, multiple sets are combined into one
        $etag = \count($hashes) === 1 ? implode('', $hashes) : Hasher::hash(implode('-', $hashes));

        $response->setEtag($etag);
        $response->isNotModified($request);

        return $response;
    }

    /**
     * @return list<string>
     */
    private function parseList(string $value): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', $value)),
            static fn (string $item): bool => $item !== ''
        ));
    }
}
