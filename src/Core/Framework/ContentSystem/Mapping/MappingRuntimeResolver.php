<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mapping;

use Shopware\Core\Framework\ContentSystem\Cache\RenderingCacheContext;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\Log\Package;

/**
 * Admits and resolves mappings without choosing whole-field fallback or inline text behavior.
 * Provider errors propagate; missing data stays distinct from admission and runtime type rejection.
 *
 * @internal
 */
#[Package('framework')]
final readonly class MappingRuntimeResolver
{
    public function __construct(
        private AbstractContentSystemMappingCandidateRegistry $candidateRegistry,
        private StoredMappingInspector $mappingInspector,
    ) {
    }

    public function resolveProperty(
        string $rootSource,
        string $propertyKey,
        ContextType $contextType,
        MappingSourceReference $source,
        MappingSourceResolutionContext $context,
    ): MappingSourceResolution|MappingRejection {
        $candidate = $this->admitStoredProperty($rootSource, $context->element->component, $propertyKey, $contextType, $source, $context->cacheContext);
        if ($candidate instanceof MappingRejection) {
            return $candidate;
        }

        return $this->resolveCandidate($rootSource, $candidate, $source, $context);
    }

    /**
     * The admission half of {@see resolveProperty()}, for a caller that resolves one admitted mapping against many
     * values through {@see resolveAdmittedProperty()}. A rejection adds the attempted mapping's metadata
     * dependencies to `$cacheContext`.
     */
    public function admitStoredProperty(
        string $rootSource,
        string $component,
        string $propertyKey,
        ContextType $contextType,
        MappingSourceReference $source,
        RenderingCacheContext $cacheContext,
    ): MappingCandidate|MappingRejection {
        $candidate = $this->mappingInspector->admitStoredProperty($component, $propertyKey, $contextType, $source, $rootSource);
        if ($candidate instanceof ContentSystemException) {
            $cacheContext->addTags($this->candidateRegistry->cacheTagsForMapping($rootSource, $source->displayName()));

            return MappingRejection::Unavailable;
        }

        return $candidate;
    }

    /**
     * The resolution half of {@see resolveProperty()} for a candidate {@see admitStoredProperty()} returned.
     */
    public function resolveAdmittedProperty(
        string $rootSource,
        MappingCandidate $candidate,
        MappingSourceReference $source,
        MappingSourceResolutionContext $context,
    ): MappingSourceResolution|MappingRejection {
        return $this->resolveCandidate($rootSource, $candidate, $source, $context);
    }

    public function resolveInline(
        string $rootSource,
        string $path,
        MappingSourceResolutionContext $context,
    ): MappingSourceResolution|MappingRejection {
        $candidate = $this->admitInline($rootSource, $path, $context->cacheContext);
        if ($candidate instanceof MappingRejection) {
            return $candidate;
        }

        return $this->resolveCandidate($rootSource, $candidate, $candidate->source, $context);
    }

    /**
     * The admission half of {@see resolveInline()}, for a caller that decides from it whether a text depends on the
     * current item. A rejection adds the attempted mapping's metadata dependencies to `$cacheContext`.
     */
    public function admitInline(string $rootSource, string $path, RenderingCacheContext $cacheContext): MappingCandidate|MappingRejection
    {
        $candidate = $this->mappingInspector->admitInlinePath($path, $rootSource);
        if ($candidate instanceof ContentSystemException) {
            $cacheContext->addTags($this->candidateRegistry->cacheTagsForMapping($rootSource, $path));

            return MappingRejection::Unavailable;
        }

        return $candidate;
    }

    private function resolveCandidate(
        string $rootSource,
        MappingCandidate $candidate,
        MappingSourceReference $source,
        MappingSourceResolutionContext $context,
    ): MappingSourceResolution|MappingRejection {
        $resolved = $this->candidateRegistry->resolveSource($rootSource, $source, $context);
        if ($resolved->isNoValue()) {
            return $resolved;
        }

        if (!$this->mappingInspector->acceptsResolvedValue($candidate, $resolved->value)) {
            return MappingRejection::Incompatible;
        }

        return $resolved;
    }
}
