<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Diagnostics;

use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextPathResolver;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigKeyKind;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigKeySpecification;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\LoaderInputResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\PropertyTypeConformance;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\DataRequirement\DataRequirement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Registry\AbstractContentSystemStyleOptionRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Specification\StyleOptionSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertySpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertyType;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingAssociationResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingConsumers;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\ContentSystem\Rendering\RenderedElementFactory;
use Shopware\Core\Framework\ContentSystem\Resolution\AvailableContextResolver;
use Shopware\Core\Framework\ContentSystem\Resolution\CandidateOrigin;
use Shopware\Core\Framework\ContentSystem\Resolution\ElementResolver;
use Shopware\Core\Framework\ContentSystem\Resolution\PropertyKind;
use Shopware\Core\Framework\ContentSystem\Resolution\PropertyResolution;
use Shopware\Core\Framework\ContentSystem\Resolution\ProvidedContext;
use Shopware\Core\Framework\ContentSystem\Resolution\ResolutionCandidate;
use Shopware\Core\Framework\ContentSystem\Resolution\ResolutionContext;
use Shopware\Core\Framework\ContentSystem\Schema\AbstractContentSystemDataLoaderMapResolver;
use Shopware\Core\Framework\ContentSystem\Validation\StoredMappingValidator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Language\LanguageLoaderInterface;

/**
 * With a null root context only the intrinsic (well-formedness) subset runs; binding checks require a
 * root context.
 *
 * The root SOURCE travels on the analyzed {@see StoredTree}, and it is not derivable from the root context.
 * Data-mapping admissibility is decided against the bound source's candidate catalogue, and a resolved root
 * context cannot be turned back into a source id, so a caller that has the id sets it on the tree and a caller
 * that does not gets only the inline-token check when the root context is also null; whole-field mappings stay
 * unjudged.
 * The diagnose route, both mutation routes and the persisted mutator all have the source;
 * `Validation/LayoutGate` passes it for mapped provider backing but disables mapping-problem reporting:
 * the write path uses `Validation/StoredMappingValidator` and its per-rule error codes for those findings.
 *
 * @internal
 *
 * @final
 */
#[Package('framework')]
class LayoutDiagnostics
{
    public function __construct(
        private readonly AvailableContextResolver $availableContextResolver,
        private readonly ElementResolver $elementResolver,
        private readonly AbstractContentSystemElementTypeRegistry $registry,
        private readonly RootContextMapper $rootContextMapper,
        private readonly AbstractContentSystemDataLoaderMapResolver $mapResolver,
        private readonly DataLoaderConfigSerializerProvider $configSerializers,
        private readonly AbstractContentSystemStyleOptionRegistry $styleOptionRegistry,
        private readonly ContextPathResolver $contextPathResolver,
        private readonly LanguageLoaderInterface $languageLoader,
        private readonly MappingConsumers $mappingConsumers,
        private readonly StoredMappingInspector $mappingInspector,
        private readonly MappingAssociationResolver $mappingAssociationResolver,
    ) {
    }

    /**
     * Flattens the tree and runs the checks in a fixed order. The strict style option view is read once for
     * the whole analysis. The duplicate-id check runs once as a cross-element batch over the whole tree.
     * Every element then runs its intrinsic checks, resolves its available context, and resolves its
     * properties. Ordinary binding checks run only when `$rootContext` is not null; mapping checks follow the
     * explicit root source and reporting flag, including source-less inline findings with null root context.
     *
     * @param StoredTree $layout the forest, the id of the bound source (null when none is bound) and the root associations
     * @param list<ProvidedContext>|null $rootContext the bound source's root-ambient context, or null when none is bound
     */
    public function analyze(StoredTree $layout, ?array $rootContext, bool $reportMappingProblems = true): LayoutAnalysis
    {
        $tree = $layout->roots;
        $rootSource = $layout->rootSource;
        $elements = $this->flatten($tree);

        $violations = [];
        $resolutions = [];
        $seenCollisions = [];

        // Read once per analysis rather than per element: the strict view is the same one the write boundary's
        // constraint descriptor reads, so the two cannot disagree about which options exist.
        $styleOptions = $this->styleOptionRegistry->all();

        // Read at most once per analysis, and only when a tree carries a translatable property: the memo keeps
        // the per-analyze() freshness the loader read promises while a tree with no translatable property pays
        // no language read. The loader caches internally and invalidates on LANGUAGE_WRITTEN/LANGUAGE_DELETED,
        // so that invalidation defines freshness.
        $languageIdsMemo = null;
        $languageIds = function () use (&$languageIdsMemo): array {
            return $languageIdsMemo ??= $this->existingLanguageIds();
        };

        foreach ($layout->duplicateElementIds() as $id) {
            $violations[] = Violation::duplicateElementId($id);
        }

        foreach ($elements as $element) {
            foreach ($this->intrinsicElementViolations($element, $styleOptions, $languageIds) as $violation) {
                $violations[] = $violation;
            }

            try {
                $available = $this->availableContextResolver->resolve($element->id, $tree, $rootContext ?? [], $rootSource);
            } catch (ContentSystemException $exception) {
                if (!ContentSystemException::isClientDefect($exception)) {
                    throw $exception;
                }

                // The context walk's one client-defect code: two providers of one element delivering to
                // children under the same child-facing key. A colliding element resolves nothing, so it
                // gets the violation and no resolutions entry — and neither does any descendant of it,
                // whose available context is genuinely unresolvable while the ancestor collides.
                //
                // The owner comes off the exception rather than from $element, and no test can currently
                // tell the two apart: flatten() is pre-order and resolve() validates its target before any
                // ancestor, so the owner always raises its own collision first and that entry is the one
                // the dedup keeps. Swapping this for $element->id leaves the suite green. It is not
                // redundant — it is what keeps the stamp right if either of those two traversal properties
                // ever changes, and nothing else pins them. Under a post-order walk the descendant would
                // raise first and $element->id would name an innocent element on the one surviving entry.
                $ownerId = $exception->getParameter('elementId');
                $first = $exception->getParameter('first');
                $second = $exception->getParameter('second');

                if (!\is_string($ownerId) || !\is_string($first) || !\is_string($second)) {
                    // Every client defect the context walk raises is a provider-delivery collision, and
                    // every one of those carries the declaring element and both colliding provider keys.
                    // Anything else is an internal fault mistyped as a client defect: surface it rather
                    // than stamp a violation onto an element that may not be the one at fault.
                    throw $exception;
                }

                // The violation names the element that DECLARES the collision, not the element the loop is
                // on: resolve() re-validates the whole ancestor path per element, so an owner with d
                // descendants raises the same collision d + 1 times, and the loop element names an innocent
                // descendant on d of them. Stamping the owner alone would only make those d + 1 entries
                // identical, so the seen-set collapses exact repeats — same code, same owner, same pair of
                // colliding keys. Keying it on the owner and the pair rather than on the code alone is what
                // keeps two elements' collisions apart.
                $collisionKey = implode("\0", [ViolationCode::InvalidConfig->value, $ownerId, $first, $second]);

                if (isset($seenCollisions[$collisionKey])) {
                    continue;
                }

                $seenCollisions[$collisionKey] = true;

                $violations[] = new Violation(ViolationCode::InvalidConfig, $ownerId, null, $exception->getMessage());

                continue;
            }

            $elementResolutions = $this->elementResolver->resolve($element, new ResolutionContext($element->id, $available));
            $resolutions[$element->id] = $elementResolutions;

            if ($rootContext === null) {
                continue;
            }

            foreach ($this->bindingViolations($element, $elementResolutions, $available) as $violation) {
                $violations[] = $violation;
            }
        }

        // Runs over the whole tree rather than per element, because the catalogue is fetched once per root
        // source. Outside the per-element loop for the same reason the loop skips it: a mapping is judged
        // against the source id, which the loop above never sees.
        if ($reportMappingProblems && $rootSource !== null) {
            foreach ($this->mappingViolations($tree, $rootSource) as $violation) {
                $violations[] = $violation;
            }

            foreach ($this->missingRootAssociationViolations($elements, $rootSource, $layout->rootAssociations) as $violation) {
                $violations[] = $violation;
            }
        } elseif ($reportMappingProblems && $rootContext === null) {
            foreach ($this->inlineMappingViolationsWithoutRootSource($tree) as $violation) {
                $violations[] = $violation;
            }
        }

        return new LayoutAnalysis(new DiagnosticsReport($violations), $resolutions);
    }

    /**
     * The set of language ids that exist, backed by the platform's cached language loader. The loader keys its
     * result by language id in the same lowercase-hex shape a stored language map is keyed by, so an entry key
     * matches by string identity.
     *
     * Read lazily per `analyze()` and never cached on the instance: a long-lived instance caching the set would
     * report a freshly created language as dangling. Freshness itself follows the loader, which invalidates its
     * cache on LANGUAGE_WRITTEN_EVENT and LANGUAGE_DELETED_EVENT; a language row written without the DAL fires
     * no event and leaves the cached set stale until the next invalidation.
     *
     * @return array<string, true>
     */
    private function existingLanguageIds(): array
    {
        return array_fill_keys(array_keys($this->languageLoader->loadLanguages()), true);
    }

    /**
     * Mapping problems as diagnostics. The same {@see StoredMappingInspector} findings the write gate
     * refuses a save over, reported here in a 200 body so the Experience Studio can mark the offending
     * control while the author is still editing rather than at save time.
     *
     * Keyed on the mapped PROPERTY, not the mapped path, so the entry lands on the control the author acted
     * on — the same choice {@see StoredMappingValidator} makes for its constraint violations.
     *
     * @param list<StoredElement> $tree
     *
     * @return list<Violation>
     */
    private function mappingViolations(array $tree, string $rootSource): array
    {
        $violations = [];

        foreach ($this->mappingInspector->inspect($tree, $rootSource) as $problem) {
            $violations[] = new Violation(
                ViolationCode::InvalidMapping,
                $problem->elementId,
                $problem->propertyKey,
                $problem->exception->getMessage(),
            );
        }

        return $violations;
    }

    /**
     * One warning per admitted whole-field mapping whose needed associations the layout does not list, naming
     * every missing path. An inadmissible mapping is skipped here because {@see mappingViolations()} reports it,
     * so a mapping never carries both codes. Inline tokens are not consumers and never reach this check.
     *
     * @param list<StoredElement> $elements
     * @param list<string> $rootAssociations
     *
     * @return list<Violation>
     */
    private function missingRootAssociationViolations(array $elements, string $rootSource, array $rootAssociations): array
    {
        $violations = [];

        foreach ($elements as $element) {
            foreach ($element->contextDefinitions->getAllConsumers() as $consumerKey => $consumer) {
                if (!$this->mappingConsumers->isMapping($consumer)) {
                    continue;
                }

                $propertyKey = (string) $consumerKey;
                $admission = $this->mappingInspector->admitStoredProperty($element->component, $propertyKey, $consumer->type, $consumer->source, $rootSource);
                if ($admission instanceof ContentSystemException) {
                    continue;
                }

                $missing = array_values(array_diff(
                    $this->mappingAssociationResolver->forWholeFieldMapping($element->component, $propertyKey, $consumer->source, $rootSource),
                    $rootAssociations,
                ));
                if ($missing === []) {
                    continue;
                }

                $violations[] = new Violation(
                    ViolationCode::MissingRootAssociation,
                    $element->id,
                    $propertyKey,
                    \sprintf(
                        'Mapping "%s" needs the root associations "%s", which the layout does not list.',
                        $consumer->source->displayName(),
                        implode('", "', $missing),
                    ),
                );
            }
        }

        return $violations;
    }

    /**
     * Explicit inline mapping intent needs a bound source to resolve. Report that missing prerequisite even
     * when the caller has no catalogue to check; whole-field mappings remain unjudged in this case.
     *
     * @param list<StoredElement> $tree
     *
     * @return list<Violation>
     */
    private function inlineMappingViolationsWithoutRootSource(array $tree): array
    {
        $violations = [];

        foreach ($this->mappingInspector->inspectInlineWithoutRootSource($tree) as $problem) {
            $violations[] = new Violation(
                ViolationCode::InvalidMapping,
                $problem->elementId,
                $problem->propertyKey,
                $problem->exception->getMessage(),
            );
        }

        return $violations;
    }

    /**
     * @param array<string, StyleOptionSpecification> $styleOptions
     * @param \Closure(): array<string, true> $languageIds
     *
     * @return list<Violation>
     */
    private function intrinsicElementViolations(StoredElement $element, array $styleOptions, \Closure $languageIds): array
    {
        $violations = [];

        // Derived once and shared by both property checks below, so they judge one declaration snapshot. A null
        // map is the unregistered case, which is the same condition the violation reports.
        $declared = $this->declaredProperties($element->component);

        if ($declared === null) {
            $violations[] = new Violation(
                ViolationCode::UnregisteredComponent,
                $element->id,
                null,
                \sprintf('Component "%s" is not a registered element type.', $element->component),
            );
        }

        foreach ($element->dataRequirements as $key => $requirement) {
            $violation = $this->storedRequirementViolation($element, $key, $requirement);

            if ($violation !== null) {
                $violations[] = $violation;
            }
        }

        foreach ($this->mismatchedPropertyTypeViolations($element, $declared) as $violation) {
            $violations[] = $violation;
        }

        foreach ($this->unknownStyleOptionViolations($element, $styleOptions) as $violation) {
            $violations[] = $violation;
        }

        foreach ($this->orphanedProviderViolations($element) as $violation) {
            $violations[] = $violation;
        }

        foreach ($this->danglingLanguageViolations($element, $declared, $languageIds) as $violation) {
            $violations[] = $violation;
        }

        return $violations;
    }

    /**
     * A stored property value the type its component declares for that key does not admit, reported per key so
     * a client can name and correct the one that broke. It is the diagnosis counterpart of the write-path
     * {@see PropertyTypeConformance} rule and shares its one predicate, {@see PropertyType::admits()}: an
     * unconstraining declaration (a bare `object`, an FQCN, a union carrying either) admits whatever the client
     * authored, a non-translatable declaration admits the null variant, and a translatable declaration admits
     * only a non-empty language map. Like {@see ViolationCode::UnknownStyleOption} it never fires on a DAL
     * write: the constraint pass refuses the tree inside `encode()`, before the gate that reaches this class.
     *
     * @param array<string, PropertySpecification>|null $declared the component's declared properties, or null when unregistered
     *
     * @return list<Violation>
     */
    private function mismatchedPropertyTypeViolations(StoredElement $element, ?array $declared): array
    {
        if ($declared === null) {
            return [];
        }

        $violations = [];

        foreach ($element->properties() as $key => $value) {
            $specification = $declared[$key] ?? null;

            if ($specification === null) {
                continue;
            }

            $type = $specification->type();

            if ($type->admits($value)) {
                continue;
            }

            $violations[] = new Violation(
                ViolationCode::MismatchedPropertyType,
                $element->id,
                $key,
                \sprintf(
                    'Property "%s" is declared as "%s" but carries a value of type "%s".',
                    $key,
                    $type->describe(),
                    get_debug_type($value->jsonSerialize()),
                ),
            );
        }

        return $violations;
    }

    /**
     * A language map entry keyed by an id no `language` row carries. It is a warning rather than an error:
     * key existence is not a write constraint, reduction never selects a key outside the request's language
     * chain, and the layout serves correctly with the entry sitting unread.
     *
     * Only a map variant is walked. A bare value, a list (the wire shape of an empty map included) and the
     * null variant are wrong shapes for a translatable property, already reported as
     * {@see ViolationCode::MismatchedPropertyType}, and carry no language keys.
     *
     * @param array<string, PropertySpecification>|null $declared the component's declared properties, or null when unregistered
     * @param \Closure(): array<string, true> $languageIds
     *
     * @return list<Violation>
     */
    private function danglingLanguageViolations(StoredElement $element, ?array $declared, \Closure $languageIds): array
    {
        if ($declared === null) {
            return [];
        }

        $violations = [];

        foreach ($element->properties() as $key => $value) {
            $specification = $declared[$key] ?? null;

            if ($specification === null) {
                continue;
            }

            foreach ($specification->type()->languageKeys($value) as $languageId) {
                if (\array_key_exists($languageId, $languageIds())) {
                    continue;
                }

                $violations[] = new Violation(
                    ViolationCode::DanglingLanguage,
                    $element->id,
                    $key,
                    \sprintf('Property "%s" carries a translation for language "%s", which does not exist.', $key, $languageId),
                );
            }
        }

        return $violations;
    }

    /**
     * A style option the registry does not know, reported per option so a client can name and clear the one
     * that broke. It mirrors the unregistered-component rule: the write rejects such an option and the read
     * keeps it verbatim so an old layout still renders, and this makes the rejection legible instead of opaque.
     *
     * @param array<string, StyleOptionSpecification> $styleOptions
     *
     * @return list<Violation>
     */
    private function unknownStyleOptionViolations(StoredElement $element, array $styleOptions): array
    {
        $violations = [];

        foreach (array_keys($element->style->toArray()) as $name) {
            if (\array_key_exists($name, $styleOptions)) {
                continue;
            }

            $violations[] = new Violation(
                ViolationCode::UnknownStyleOption,
                $element->id,
                $name,
                \sprintf('Style option "%s" is not a registered style option.', $name),
            );
        }

        return $violations;
    }

    /**
     * One resolveType() call, one outcome: a config that fails to resolve (client defect) is InvalidConfig;
     * a config that resolves but produces a type not assignable to the property's declared reference FQCN
     * is MismatchedReferenceType; a config that resolves and fits yields no violation (the resolver reports
     * it as a Stored resolution instead).
     */
    private function storedRequirementViolation(StoredElement $element, string $key, DataRequirement $requirement): ?Violation
    {
        try {
            $produced = $this->rootContextMapper->resolveType($requirement);
        } catch (ContentSystemException $exception) {
            if (!ContentSystemException::isClientDefect($exception)) {
                throw $exception;
            }

            return new Violation(ViolationCode::InvalidConfig, $element->id, $key, $exception->getMessage());
        }

        $declaredFqcn = $this->declaredReferenceFqcn($element->component, $key);

        if ($declaredFqcn === null || is_a($produced, $declaredFqcn, true)) {
            return null;
        }

        return new Violation(
            ViolationCode::MismatchedReferenceType,
            $element->id,
            $key,
            \sprintf('Stored wiring for "%s" produces "%s", which is not assignable to declared type "%s".', $key, $produced, $declaredFqcn),
        );
    }

    /**
     * The declared reference FQCN for a component's property, or null when the type is unregistered, the key
     * is not a declared property, or the property is not a single-FQCN reference.
     */
    private function declaredReferenceFqcn(string $component, string $key): ?string
    {
        return $this->declaredProperty($component, $key)?->type()->referenceFqcn();
    }

    /**
     * A provider whose key is consumed by no descendant element is orphaned (warning, non-blocking). A
     * root-scoped consumer does not count as consuming it: that consumer takes its value from the layout's
     * root-ambient set, so the provider under the same key feeds nothing.
     *
     * @return list<Violation>
     */
    private function orphanedProviderViolations(StoredElement $element): array
    {
        $providers = $element->contextDefinitions->getAllProviders();

        if ($providers === []) {
            return [];
        }

        $consumedKeys = [];
        foreach ($this->flatten($this->directChildren($element)) as $descendant) {
            foreach ($descendant->contextDefinitions->getAllConsumers() as $consumerKey => $consumer) {
                if ($consumer->scope === ConsumerScope::Root) {
                    continue;
                }

                $consumedKeys[$consumerKey] = true;
            }
        }

        $violations = [];
        foreach ($providers as $providerKey => $provider) {
            if (isset($consumedKeys[$providerKey])) {
                continue;
            }

            $violations[] = new Violation(
                ViolationCode::OrphanedProvider,
                $element->id,
                (string) $providerKey,
                \sprintf('Provider "%s" has no consumer in scope.', $providerKey),
            );
        }

        return $violations;
    }

    /**
     * @param list<PropertyResolution> $resolutions
     * @param list<ProvidedContext> $available
     *
     * @return list<Violation>
     */
    private function bindingViolations(StoredElement $element, array $resolutions, array $available): array
    {
        $violations = [];

        foreach ($resolutions as $resolution) {
            $violation = $this->propertyBindingViolation($element, $resolution);

            if ($violation !== null) {
                $violations[] = $violation;
            }

            foreach ($this->unfilledRequiredInputViolations($element, $resolution) as $unfilled) {
                $violations[] = $unfilled;
            }
        }

        return [...$violations, ...$this->brokenChainViolations($element, $available)];
    }

    private function propertyBindingViolation(StoredElement $element, PropertyResolution $resolution): ?Violation
    {
        if ($resolution->kind === PropertyKind::Primitive) {
            // Satisfied iff the element holds a value for the key under the rule {@see hasStoredValue()} states
            // — for a translatable property, its language map carrying the system-language entry. Serving applies no
            // type default, so only a stored value renders. The type default is a creation-time seed (scaffold
            // + the write-boundary seeder), not a render-time fallback, and so is not consulted here. A stored
            // explicit null counts as no value (it renders empty), so a required primitive authored as null is
            // reported unresolved.
            if (!$resolution->required) {
                return null;
            }

            $type = $this->declaredProperty($element->component, $resolution->key)?->type();

            if ($this->hasStoredValue($this->loaderReadValue($element->property($resolution->key), $type), $type)) {
                return null;
            }

            return new Violation(
                ViolationCode::UnresolvedRequired,
                $element->id,
                $resolution->key,
                \sprintf('Required property "%s" has no value.', $resolution->key),
            );
        }

        if ($resolution->resolved !== null) {
            return null;
        }

        if ($resolution->required) {
            $code = $this->usableCandidateCount($resolution->candidates) >= 2 ? ViolationCode::AmbiguousRequired : ViolationCode::UnresolvedRequired;

            return new Violation(
                $code,
                $element->id,
                $resolution->key,
                \sprintf('Required property "%s" is not deterministically resolvable.', $resolution->key),
                $resolution->candidates,
            );
        }

        if ($resolution->candidates === []) {
            return new Violation(
                ViolationCode::UnresolvedOptional,
                $element->id,
                $resolution->key,
                \sprintf('Optional property "%s" has no source.', $resolution->key),
            );
        }

        return null;
    }

    /**
     * A required reference satisfied by its own stored wiring (a {@see CandidateOrigin::Stored} pick) is
     * resolvable, but the loader still needs a value for each element property its config references. Every
     * required propertyReference config key whose configured property holds no value the loader is handed would
     * serve an empty element; each is one unfilled required input. Only a Stored resolution reaches this rule: a
     * reference satisfied by parent context or picked from a loader candidate never does, so those never gate,
     * and an optional or defaulted reference never gates either.
     *
     * @return list<Violation>
     */
    private function unfilledRequiredInputViolations(StoredElement $element, PropertyResolution $resolution): array
    {
        if ($resolution->kind !== PropertyKind::Reference || !$resolution->required) {
            return [];
        }

        $resolved = $resolution->resolved;

        if ($resolved === null || $resolved->origin !== CandidateOrigin::Stored) {
            return [];
        }

        // Mapped references normally have a Root pick and leave through the origin guard above. Defensively
        // keep manual loader-input requirements off any supplied Stored pick for an explicitly mapped property:
        // mapped delivery takes precedence over the picker value.
        if (isset($this->mappingConsumers->mappedPaths($element)[$resolution->key])) {
            return [];
        }

        // A Stored resolution forms only when ElementResolver::storedCandidate() found a stored requirement for
        // this key and its registered loader resolved the produced type (Resolution/ElementResolver::resolveReference),
        // so the requirement is present and its loader, hence its config specification, is registered here. The
        // `?? null` keeps that invariant explicit and narrows the offset for static analysis.
        $requirement = $element->dataRequirements[$resolution->key] ?? null;

        if ($requirement === null) {
            return [];
        }

        $specification = $this->mapResolver->resolve()->configSpecificationFor($requirement->source);
        // encode() cannot throw a client-defect here: the requirement's config object exists only by having been
        // decoded through this same source's serializer, and DI registration is static, so the serializer is
        // registered and round-trips a decoded object. A genuine encode failure is an internal fault that must
        // surface, so there is no client-defect catch (it would be unreachable).
        $config = $this->configSerializers->encode($requirement->source, $requirement->config);

        $violations = [];

        foreach ($specification->keysOfKind(ConfigKeyKind::PropertyReference) as $configKey) {
            if (!$configKey->required) {
                continue;
            }

            $configured = $config[$configKey->name] ?? null;

            if (!\is_string($configured)) {
                continue;
            }

            $violation = $this->unfilledInputViolation($element, $resolution->key, $configKey, $configured);

            if ($violation !== null) {
                $violations[] = $violation;
            }
        }

        return $violations;
    }

    /**
     * One unfilled required input. Keyed on the input property the Admin highlights when the configured name is
     * a value-bearing (declared primitive) property; otherwise (the stored wiring is never property-name
     * validated) keyed on the reference property that does exist, naming the empty storage key in the message.
     * A resolvedBy reference's storage key is undeclared by design, so an empty value there is the normal
     * pre-fill state before the value is set and saved; a typo'd key is indistinguishable and reads the same
     * way. Emptiness is the same rule the strict primitive check above uses ({@see hasStoredValue()}): a stored
     * explicit null counts as no value, and a translatable property counts as filled only through its system-language
     * entry. A stored value also has to be one the loader is handed: {@see LoaderInputResolver} passes on only a
     * value {@see ConfigKeySpecification::admitsReferencedValue()} admits and nulls any other, so a stored integer
     * or boolean under a `string` key reads as unfilled too. Only a lone primitive declaration is value-bearing
     * here: a union answers false to {@see PropertyType::isPrimitive()} even though the serving side treats every
     * non-reference declaration as authored ({@see RenderedElementFactory}), so a union-typed input property takes
     * the reference-property keying.
     */
    private function unfilledInputViolation(StoredElement $element, string $referenceKey, ConfigKeySpecification $configKey, string $configuredProperty): ?Violation
    {
        $type = $this->declaredProperty($element->component, $configuredProperty)?->type();
        $read = $this->loaderReadValue($element->property($configuredProperty), $type);

        if ($this->hasStoredValue($read, $type) && $configKey->admitsReferencedValue($read->jsonSerialize())) {
            return null;
        }

        if ($type?->isPrimitive() ?? false) {
            return new Violation(
                ViolationCode::UnfilledRequiredInput,
                $element->id,
                $configuredProperty,
                \sprintf('Required property "%s" is wired from "%s", which has no value.', $referenceKey, $configuredProperty),
            );
        }

        return new Violation(
            ViolationCode::UnfilledRequiredInput,
            $element->id,
            $referenceKey,
            \sprintf('Required property "%s" is wired from "%s", which has no value.', $referenceKey, $configuredProperty),
        );
    }

    /**
     * The one statement of "the element holds a value for this key", called from both satisfaction rules above
     * with the value {@see loaderReadValue()} resolves and the key's declaration, read through the element-type
     * registry; an unregistered component and an undeclared key (a null declaration) take the untranslated rule.
     *
     * Untranslated, a value counts when the key is present AND its variant is not null.
     * {@see StoredElement::property()} separates the two empty cases the older model conflated: `null` means the
     * key is absent, while an authored explicit null comes back as a present stored value answering true to
     * `isNull()`. Both are "no value", so a single-term `property($key) === null` test would silently credit an
     * authored null.
     *
     * Translatable, a value counts when it is a language map carrying the system-language entry
     * `Defaults::LANGUAGE_SYSTEM` and that entry matches the declared primitive, judged by
     * {@see PropertyType::admitsMapEntry()}. The system language terminates every language chain a `SalesChannelContext`
     * is built with, so the system-language entry resolves on every request while any other entry may not. The test is a
     * type test, never truthiness: an empty string, `false` and `0` each satisfy. A system-language entry holding the
     * null variant does not satisfy and an absent system-language entry does not satisfy; the two are distinct stored states
     * that this rule maps to the same answer.
     *
     * @phpstan-assert-if-true !null $read
     */
    private function hasStoredValue(?StoredValue $read, ?PropertyType $type): bool
    {
        if ($read === null) {
            return false;
        }

        if ($type === null || !$type->translatable()) {
            return !$read->isNull();
        }

        return $type->admitsMapEntry($read);
    }

    /**
     * The stored value that stands in for what a loader reads for the key: the stored value itself, or for a
     * translatable property its system-language entry (`Defaults::LANGUAGE_SYSTEM`), the one entry that resolves on every
     * request. At render time the loader can be handed another translation or a placeholder-substituted string
     * instead; neither changes the verdict of {@see ConfigKeySpecification::admitsReferencedValue()}. Substitution
     * yields a string from a string, and every entry of a map {@see PropertyType::admits()} accepts matches the one
     * declared primitive, so under a `string` declaration every entry is a string and under any other every entry
     * is a non-string scalar. Null when the key is absent, or when a translatable property's stored value is not a
     * language map or carries no system-language entry; an untranslated stored explicit null comes back as the null variant.
     */
    private function loaderReadValue(?StoredValue $value, ?PropertyType $type): ?StoredValue
    {
        if ($value === null || $type === null || !$type->translatable()) {
            return $value;
        }

        if (!$value->isMap()) {
            return null;
        }

        return $value->asMap()[Defaults::LANGUAGE_SYSTEM] ?? null;
    }

    /**
     * The component's declared-property map, or null when the registry does not know the component. The one
     * has-guarded registry read the property lookups share; every caller treats the null as "declares nothing"
     * rather than reporting it — the unregistered case is {@see intrinsicElementViolations()}'s violation.
     *
     * @return array<string, PropertySpecification>|null
     */
    private function declaredProperties(string $component): ?array
    {
        if (!$this->registry->has($component)) {
            return null;
        }

        return $this->registry->get($component)->properties();
    }

    /**
     * The declared property for a component's key, or null when the component is unregistered, the key is not
     * declared, or the entry is not a {@see PropertySpecification}.
     */
    private function declaredProperty(string $component, string $key): ?PropertySpecification
    {
        $properties = $this->declaredProperties($component);

        if ($properties === null) {
            return null;
        }

        $property = $properties[$key] ?? null;

        return $property instanceof PropertySpecification ? $property : null;
    }

    /**
     * Candidates the resolver could actually select: a parent (received-context) provider, a root-ambient offer,
     * or a loader whose config is complete. Incomplete loaders cannot be picked, so 0 context offers + N
     * incomplete loaders is unresolved, not ambiguous.
     *
     * @param list<ResolutionCandidate> $candidates
     */
    private function usableCandidateCount(array $candidates): int
    {
        $usable = array_filter(
            $candidates,
            // Stored never reaches this filter: ElementResolver never adds a Stored candidate to
            // PropertyResolution::candidates (it is only ever the resolved pick). The arm exists solely to
            // keep this match exhaustive over the four-case CandidateOrigin enum.
            static fn (ResolutionCandidate $candidate): bool => match ($candidate->origin) {
                CandidateOrigin::Parent => true,
                CandidateOrigin::Root => true,
                CandidateOrigin::Loader => $candidate->configComplete,
                CandidateOrigin::Stored => false,
            },
        );

        return \count($usable);
    }

    /**
     * A required consumer whose key nothing in scope supplies. The two scopes draw from disjoint halves of the
     * available set; without the split a required parent-scope consumer for a root-only key would pass this
     * gate and then render nothing.
     *
     * @param list<ProvidedContext> $available
     *
     * @return list<Violation>
     */
    private function brokenChainViolations(StoredElement $element, array $available): array
    {
        $violations = [];

        foreach ($element->contextDefinitions->getAllConsumers() as $consumerKey => $consumer) {
            if (!$consumer->required) {
                continue;
            }

            $sourceKey = (string) $consumerKey;
            if ($this->isSatisfied($available, $sourceKey, $consumer->scope)) {
                continue;
            }

            $message = $consumer->scope === ConsumerScope::Root
                ? \sprintf('Required root-scoped context "%s" is supplied by no bound source.', $sourceKey)
                : \sprintf('Required context "%s" is provided by no ancestor.', $sourceKey);

            $violations[] = new Violation(
                ViolationCode::BrokenRequiredChain,
                $element->id,
                (string) $consumerKey,
                $message,
            );
        }

        return $violations;
    }

    /**
     * One matching rule for both scopes: an available entry supplies a consumer when its key is the consumer key
     * or the base of the consumer's dot path ({@see ContextPathResolver::matches()}, the same predicate delivery
     * matches on, so a required dotted consumer delivery would resolve is not reported broken). The entry must
     * come from the half the consumer's scope draws on: a `Parent` consumer takes only element-provided entries,
     * a `Root` consumer only root-ambient ones.
     *
     * @param list<ProvidedContext> $available
     */
    private function isSatisfied(array $available, string $consumerKey, ConsumerScope $scope): bool
    {
        $wantsRoot = $scope === ConsumerScope::Root;

        foreach ($available as $provided) {
            if ($provided->root !== $wantsRoot) {
                continue;
            }

            if ($this->contextPathResolver->matches($provided->contextKey, $consumerKey)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<StoredElement> $tree
     *
     * @return list<StoredElement>
     */
    private function flatten(array $tree): array
    {
        $elements = [];

        foreach ($tree as $element) {
            $elements[] = $element;

            foreach ($this->flatten($this->directChildren($element)) as $descendant) {
                $elements[] = $descendant;
            }
        }

        return $elements;
    }

    /**
     * Every direct child across all slots, in slot order. The storage model keys its children by slot rather
     * than exposing a flat walk, so the flattening the checks share starts here.
     *
     * @return list<StoredElement>
     */
    private function directChildren(StoredElement $element): array
    {
        return array_merge([], ...array_values($element->slots));
    }
}
