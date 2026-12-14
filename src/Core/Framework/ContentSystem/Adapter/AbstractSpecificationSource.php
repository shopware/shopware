<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Adapter;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Resolution\ProvidedContext;
use Shopware\Core\Framework\ContentSystem\SpecificationData;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * Called by RenderingSpecificationFactory to assemble a RenderingSpecification
 * from discrete resolution steps.
 */
#[Package('framework')]
abstract class AbstractSpecificationSource
{
    abstract public function supports(string $path, Request $request, SalesChannelContext $context): bool;

    abstract public function resolveLayoutId(string $path, Request $request, SalesChannelContext $context): string;

    abstract public function resolveSpecificationData(string $path, Request $request, SalesChannelContext $context): SpecificationData;

    abstract public function resolveTargetElementId(string $path, Request $request, SalesChannelContext $context): ?string;

    /**
     * The cache tags that cover the root source this source resolves. `ContentRoute::load()` adds them to the
     * render's cache context before the pipeline runs. A source whose data no tag covers must not return an
     * empty list as if the data were covered; this method returns tags only, and no return value of it marks
     * the render uncacheable. Such a source defines its own tag for that data, returns it here, and
     * invalidates it on every write of the data.
     *
     * @return list<string>
     */
    abstract public function resolveCacheTags(string $path, Request $request, SalesChannelContext $context): array;

    /**
     * Whether this source can resolve a layout-free specification for the given entity type.
     * Entity sources override this; section sources keep the default.
     */
    public function supportsEntityType(string $entityType): bool
    {
        return false;
    }

    /**
     * Assembles specification data from an entity id directly, without a layout assignment.
     * Only ever called on sources whose supportsEntityType() returned true.
     */
    public function resolveSpecificationDataForEntity(string $entityId, Request $request, SalesChannelContext $context): SpecificationData
    {
        throw ContentSystemException::entityTypeResolutionUnsupported();
    }

    /**
     * The root context this source supplies to a layout's top-level elements. Entity sources override it
     * with their page data requirements; the default exposes no root-ambient context. Typed on
     * Context (not SalesChannelContext): the mapping is config/type-only and reads no sales-channel state.
     *
     * @return list<ProvidedContext>
     */
    public function providedRootContext(Context $context): array
    {
        return [];
    }

    /**
     * The query parameters a request may pass as placeholder values to a layout this source renders. A parameter
     * this source does not declare, or one configured in `shopware.http_cache.ignored_url_parameters`, never
     * becomes a placeholder value, and none replaces a placeholder value the source derives, such as the entity id.
     *
     * @return list<non-empty-string>
     */
    public function placeholderQueryParameters(): array
    {
        return [];
    }

    /**
     * The root-source id whose mapping catalogue applies to a layout this source renders, or null for a source
     * offering none. Entity sources override it with their content-layout entity type, which is the id
     * `Mapping\Registry\AbstractContentSystemMappingCandidateRegistry::forRootSource()` is keyed by.
     *
     * The value is stated, not derived from the first segment of a mapping path.
     */
    public function rootSource(): ?string
    {
        return null;
    }
}
