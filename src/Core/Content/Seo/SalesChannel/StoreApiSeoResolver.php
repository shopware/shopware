<?php declare(strict_types=1);

namespace Shopware\Core\Content\Seo\SalesChannel;

use Shopware\Core\Content\Seo\Exception\SeoUrlRouteConfigException;
use Shopware\Core\Content\Seo\SeoUrl\SeoUrlCollection;
use Shopware\Core\Content\Seo\SeoUrlRoute\EntityRouteResolver;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlRouteInterface as SeoUrlRouteConfigRoute;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlRouteRegistry;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Rendering\RenderedElement;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Collection;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Api\StoreApiResponseListener;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelDefinitionInstanceRegistry;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\StoreApiResponse;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 */
#[Package('inventory')]
class StoreApiSeoResolver implements EventSubscriberInterface
{
    /**
     * @param SalesChannelRepository<SeoUrlCollection> $salesChannelRepository
     *
     * @internal
     */
    public function __construct(
        private readonly SalesChannelRepository $salesChannelRepository,
        private readonly DefinitionInstanceRegistry $definitionInstanceRegistry,
        private readonly SalesChannelDefinitionInstanceRegistry $salesChannelDefinitionInstanceRegistry,
        private readonly SeoUrlRouteRegistry $seoUrlRouteRegistry,
        private readonly EntityRouteResolver $entityRouteResolver
    ) {
    }

    /**
     * This subscriber has to trigger before the {@see StoreApiResponseListener},
     * because it requires access to the `StoreApiResponse`'s struct object, which is not available after encoding it.
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['addSeoInformation', 11000],
        ];
    }

    public function addSeoInformation(ResponseEvent $event): void
    {
        $response = $event->getResponse();

        if (!$response instanceof StoreApiResponse) {
            return;
        }

        $request = $event->getRequest();

        // an empty value counts as absent, like in the HTTP cache key
        if ($request->headers->get(PlatformRequest::HEADER_INCLUDE_SEO_URLS, '') === '') {
            return;
        }

        $context = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);

        if (!$context instanceof SalesChannelContext) {
            // This is likely the case for routes with the `auth_required` option set to `false`,
            // where the sales-channel-id and context is not resolved by access-token by the other listeners.
            return;
        }

        $dataBag = new SeoResolverData();

        $this->find($dataBag, $response->getObject());
        $this->enrich($dataBag, $context);
    }

    private function find(SeoResolverData $data, Struct $struct): void
    {
        /** @var \WeakMap<Struct|RenderedElement, true> $visited */
        $visited = new \WeakMap();

        if ($struct instanceof AggregationResultCollection) {
            foreach ($struct as $item) {
                $this->findStruct($data, $item, $visited);
            }
        }

        if ($struct instanceof EntitySearchResult) {
            foreach ($struct->getEntities() as $entity) {
                $this->findStruct($data, $entity, $visited);
            }

            foreach ($struct->getExtensions() as $extension) {
                $this->findStruct($data, $extension, $visited);
            }
        }

        /** @deprecated tag:v6.8.0 - Remove the EntitySearchResult exclusion once it no longer extends Collection. */
        if ($struct instanceof Collection && !$struct instanceof EntitySearchResult) {
            foreach ($struct as $item) {
                $this->findStruct($data, $item, $visited);
            }
        }

        $this->findStruct($data, $struct, $visited);
    }

    /**
     * @param \WeakMap<Struct|RenderedElement, true> $visited
     */
    private function findStruct(SeoResolverData $data, Struct|RenderedElement $struct, \WeakMap $visited): void
    {
        if ($struct instanceof RenderedElement) {
            $this->findRenderedElement($data, $struct, $visited);

            return;
        }

        if (isset($visited[$struct])) {
            return;
        }

        $visited[$struct] = true;

        if ($struct instanceof Entity) {
            $definition = $this->definitionInstanceRegistry->getByEntityClass($struct) ?? $this->salesChannelDefinitionInstanceRegistry->getByEntityClass($struct);

            if ($definition && $definition->isSeoAware()) {
                $data->add($definition->getEntityName(), $struct);
            }
        }

        foreach ($struct->getVars() as $item) {
            /** @deprecated tag:v6.8.0 - Fold the EntitySearchResult branch into the Struct one once it no longer extends Collection. */
            if ($item instanceof EntitySearchResult) {
                $this->findStruct($data, $item, $visited);
            } elseif ($item instanceof Collection || \is_array($item)) {
                foreach ($item as $collectionItem) {
                    if ($collectionItem instanceof Struct || $collectionItem instanceof RenderedElement) {
                        $this->findStruct($data, $collectionItem, $visited);
                    }
                }
            } elseif ($item instanceof Struct || $item instanceof RenderedElement) {
                $this->findStruct($data, $item, $visited);
            }
        }
    }

    /**
     * {@see RenderedElement} is not a {@see Struct}, so `getVars()` cannot walk it and the walk would stop at a
     * content response's elements array. This branch hardcodes the element's `properties`/`itemProperties`/`slots`
     * shape; the class docblock on the other side states the same coupling, so a shape change on either side finds
     * this.
     *
     * @param \WeakMap<Struct|RenderedElement, true> $visited
     */
    private function findRenderedElement(SeoResolverData $data, RenderedElement $element, \WeakMap $visited): void
    {
        if (isset($visited[$element])) {
            return;
        }

        $visited[$element] = true;

        $this->findInProperties($data, $element->properties, $visited);

        foreach ($element->itemProperties as $overlay) {
            $this->findInProperties($data, $overlay, $visited);
        }

        foreach ($element->slots as $children) {
            foreach ($children as $child) {
                $this->findRenderedElement($data, $child, $visited);
            }
        }
    }

    /**
     * @param array<string, mixed> $properties
     * @param \WeakMap<Struct|RenderedElement, true> $visited
     */
    private function findInProperties(SeoResolverData $data, array $properties, \WeakMap $visited): void
    {
        foreach ($properties as $value) {
            if ($value instanceof Struct) {
                $this->findStruct($data, $value, $visited);

                continue;
            }

            if (!\is_array($value)) {
                continue;
            }

            foreach ($value as $item) {
                if ($item instanceof Struct) {
                    $this->findStruct($data, $item, $visited);
                }
            }
        }
    }

    private function enrich(SeoResolverData $data, SalesChannelContext $context): void
    {
        foreach ($data->getEntities() as $definition) {
            $definition = (string) $definition;

            $routeNames = $this->getRouteNames($definition, $context);
            if ($routeNames === []) {
                continue;
            }

            $criteria = new Criteria();
            $criteria->addFilter(new EqualsFilter('isCanonical', true));
            $criteria->addFilter(new EqualsAnyFilter('routeName', $routeNames));
            $criteria->addFilter(new EqualsAnyFilter('foreignKey', array_values($data->getIds($definition))));
            $criteria->addFilter(new EqualsFilter('languageId', $context->getLanguageId()));
            $criteria->addSorting(new FieldSorting('salesChannelId'));

            foreach ($this->salesChannelRepository->search($criteria, $context)->getEntities() as $url) {
                $entities = $data->getAll($definition, $url->getForeignKey());

                foreach ($entities as $entity) {
                    if (!\method_exists($entity, 'getSeoUrls') || !\method_exists($entity, 'setSeoUrls')) {
                        break;
                    }

                    if ($entity->getSeoUrls() === null) {
                        $entity->setSeoUrls(new SeoUrlCollection());
                    }

                    if (!$entity->getSeoUrls() instanceof SeoUrlCollection) {
                        break;
                    }

                    $seoUrlCollection = $entity->getSeoUrls();
                    $seoUrlCollection->add($url);
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    private function getRouteNames(string $entityName, SalesChannelContext $context): array
    {
        $routeNames = array_values(array_map(
            static fn (SeoUrlRouteConfigRoute $seoUrlRoute): string => $seoUrlRoute->getConfig()->getRouteName(),
            $this->seoUrlRouteRegistry->findByDefinition($entityName)
        ));

        if ($context->getSalesChannel()->getTypeId() !== Defaults::SALES_CHANNEL_TYPE_API) {
            return $routeNames;
        }

        // Headless sales channels persist their SEO URLs against the store-api route family. The storefront
        // route names stay in the filter as a fallback for entities without a store-api counterpart.
        try {
            return array_values(array_unique([
                $this->entityRouteResolver->getRouteNameForEntityName($entityName, $context->getSalesChannel()->getTypeId()),
                ...$routeNames,
            ]));
        } catch (SeoUrlRouteConfigException) {
            return $routeNames;
        }
    }
}
