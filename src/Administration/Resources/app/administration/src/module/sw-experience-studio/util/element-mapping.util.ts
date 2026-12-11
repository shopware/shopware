import type { ContentElementContextConsumer, ContentElementNode } from 'src/core/service/content-element.types';
import type {
    ContentSystemElementTypeProperty,
    ContentSystemElementTypeSpecification,
} from 'src/core/service/api/content-system-element-type.api.service';
import type { ContentSystemMappingCandidate } from 'src/core/service/api/content-system-mapping-candidate.api.service';

/**
 * Decides whether a stored consumer is a data mapping, mirroring the server's `Mapping/MappingConsumers`.
 *
 * Only data mappings carry an explicit source reference; ordinary and server-mirrored context wiring do not.
 *
 * @private
 * @sw-package discovery
 */
function isMappingConsumer(
    consumer: ContentElementContextConsumer | undefined,
): consumer is ContentElementContextConsumer & { source: NonNullable<ContentElementContextConsumer['source']> } {
    return typeof consumer?.source === 'object' && consumer.source !== null;
}
/**
 * What a whole-field mapping resolves against: the layout's root entity, or the current item of the repeated slot
 * enclosing the element. Mirrors the mapping scopes of the server's `ConsumerScope`.
 *
 * @private
 * @sw-package discovery
 */
export type MappingScope = 'root' | 'item';

/**
 * @private
 * @sw-package discovery
 */
export interface PropertyMapping {
    path: string;
    consumer: ContentElementContextConsumer;
}

/**
 * @private
 * @sw-package discovery
 */
export function isMappableProperty(property: ContentSystemElementTypeProperty): boolean {
    return property.mappable === true;
}

/**
 * Whether the author may put `{{map:path}}` tokens in this property's text.
 *
 * The server enforces that `mappable` and `inlineMappable` are never both set on one property, so the two callers
 * never have to agree on a tie-break.
 *
 * @private
 * @sw-package discovery
 */
export function isInlineMappableProperty(property: ContentSystemElementTypeProperty): boolean {
    return property.inlineMappable === true;
}

/**
 * Narrows the catalogue to the candidates that have a text form.
 *
 * The server supplies `inlineMappable` from the same rule used by `InlineMappingInterpolator`, so the Administration
 * does not need a copy of the stringifiable type set.
 *
 * Unlike `getCandidatesForProperty` there is no `contextTypes` filter, because the property being filled is the text
 * itself rather than a typed slot. Non-root sources are allowed too: the server resolves them through their source
 * provider, while `valueType` ensures the delivered value has a text form.
 *
 * @private
 * @sw-package discovery
 */
export function getInlineMappingCandidates(candidates: ContentSystemMappingCandidate[]): ContentSystemMappingCandidate[] {
    return candidates.filter((candidate) => candidate.inlineMappable);
}

/**
 * Resolves literal translations carried by dynamic catalogue entries such as custom fields.
 *
 * @private
 * @sw-package discovery
 */
export function getMappingCandidateTranslation(
    translations: Record<string, string> | undefined,
    currentLocale: string,
    fallbackLocale: string,
): string {
    if (!translations) {
        return '';
    }

    return (
        [
            translations[currentLocale],
            translations[fallbackLocale],
            ...Object.values(translations),
        ].find((translation) => typeof translation === 'string' && translation !== '') ?? ''
    );
}

/**
 * The readable label of a mapping path, as the inline mapping chip of the text editor shows it: the catalogue
 * entry's configured translation, else its label snippet, else the path. A technical label is more use to the
 * author than a blank one.
 *
 * @private
 * @sw-package discovery
 */
export function getInlineMappingLabel(
    candidates: ContentSystemMappingCandidate[],
    path: string,
    exists: (key: string) => boolean,
    translate: (key: string) => string,
): string {
    const candidate = candidates.find((entry) => entry.path === path);

    if (!candidate) {
        return path;
    }

    const configured = getMappingCandidateTranslation(
        candidate.labelTranslations,
        Shopware.Store.get('session').currentLocale ?? '',
        Shopware.Context.app.fallbackLocale ?? '',
    );

    if (configured !== '') {
        return configured;
    }

    return exists(candidate.label) ? translate(candidate.label) : path;
}

/**
 * The readable label of an inline mapping token, as `getInlineMappingLabel` names it from the catalogue of its
 * scope. A token for the current item additionally says that it reads the current item.
 *
 * @private
 * @sw-package discovery
 */
export function getInlineMappingTokenLabel(
    { path, scope }: { path: string; scope: MappingScope },
    catalogues: Record<MappingScope, ContentSystemMappingCandidate[]>,
    exists: (key: string) => boolean,
    translate: (key: string, values?: Record<string, unknown>) => string,
): string {
    if (scope === 'root') {
        return getInlineMappingLabel(catalogues.root, path, exists, translate);
    }

    return translate('sw-experience-studio.detail.elementSettings.mapping.itemLabel', {
        label: getInlineMappingLabel(catalogues.item, path, exists, translate),
    });
}

/**
 * Formats a valid serialized source like
 * Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference::displayName().
 *
 * Root sources use `id[.path]`; other sources use `type:id[.path]`. An omitted path identifies the whole source,
 * and configuration is not part of the name. Keep the examples in element-mapping.util.spec/source-display-name.spec.ts
 * aligned with MappingSourceReferenceTest::displayNameExamples(). Prefer catalogue labels for presentation;
 * this name also lets a stored mapping find its catalogue entry or remain readable after that entry is withdrawn.
 *
 * @private
 * @sw-package discovery
 */
export function getMappingSourceDisplayName(source: ContentSystemMappingCandidate['source']): string {
    const sourceName = source.type === 'root' ? source.id : `${source.type}:${source.id}`;

    return source.path ? `${sourceName}.${source.path}` : sourceName;
}

/**
 * Finds the mapping that currently feeds `propertyKey`, or null when the property carries a static value.
 *
 * @private
 * @sw-package discovery
 */
export function findPropertyMapping(element: ContentElementNode | null, propertyKey: string): PropertyMapping | null {
    for (const [
        targetProperty,
        consumer,
    ] of Object.entries(element?.acceptsContext ?? {})) {
        if (targetProperty === propertyKey && isMappingConsumer(consumer)) {
            return {
                path: getMappingSourceDisplayName(consumer.source),
                consumer,
            };
        }
    }

    return null;
}

/**
 * @returns the item source the element's subtree offers, null when the element sits in no repeated slot, or
 * undefined when the element is not in this subtree
 */
function searchEnclosingItemSource(
    element: ContentElementNode,
    elementId: string,
    itemSource: string | null,
    getElementType: (component: string) => ContentSystemElementTypeSpecification | null,
): string | null | undefined {
    if (element.id === elementId) {
        return itemSource;
    }

    const declaredSlots = getElementType(element.component)?.slots ?? [];

    for (const [
        slotName,
        children,
    ] of Object.entries(element.slots ?? {})) {
        const childItemSource = declaredSlots.find((slot) => slot.name === slotName)?.repeat?.as ?? itemSource;

        for (const child of children) {
            const found = searchEnclosingItemSource(child, elementId, childItemSource, getElementType);

            if (found !== undefined) {
                return found;
            }
        }
    }

    return undefined;
}

// SYNC-WITH: src/Core/Framework/ContentSystem/Layout/Type/RepeatedSlotResolver.php enclosingItemSource() applies the same rule.
/**
 * Names the item source whose catalogue applies to an element: the `repeat.as` of the closest repeated slot
 * enclosing it.
 *
 * @returns null when the element sits in no repeated slot or is not in the layout
 *
 * @private
 * @sw-package discovery
 */
export function findEnclosingItemSource(
    roots: ContentElementNode[],
    elementId: string,
    getElementType: (component: string) => ContentSystemElementTypeSpecification | null,
): string | null {
    for (const root of roots) {
        const found = searchEnclosingItemSource(root, elementId, null, getElementType);

        if (found !== undefined) {
            return found;
        }
    }

    return null;
}

/**
 * Mirrors the item marker of the server's `InlineMappingTokenParser::TOKEN_PATTERN`. The editor otherwise takes a
 * token's scope from the server's parse result, which exists only for the text being edited. Like
 * `StoredMappingInspector::readsCurrentItem()`, it counts every item token, including malformed ones and ones inside
 * markup.
 */
const INLINE_ITEM_TOKEN_PATTERN = /\{\{\s*map:item@[^{}]*?\s*\}\}/;

function containsInlineItemToken(value: unknown): boolean {
    if (typeof value === 'string') {
        return INLINE_ITEM_TOKEN_PATTERN.test(value);
    }

    // A translatable property stores its text per language ID.
    if (typeof value === 'object' && value !== null) {
        return Object.values(value).some((text) => typeof text === 'string' && INLINE_ITEM_TOKEN_PATTERN.test(text));
    }

    return false;
}

/**
 * Whether the element itself, not its subtree, resolves anything against the current item of its repeated slot:
 * an item-scoped mapping, or an item token in an inline-mappable property.
 *
 * @private
 * @sw-package discovery
 */
export function hasItemBinding(
    element: ContentElementNode,
    getElementType: (component: string) => ContentSystemElementTypeSpecification | null,
): boolean {
    if (
        Object.values(element.acceptsContext ?? {}).some(
            (consumer) => isMappingConsumer(consumer) && consumer.scope === 'item',
        )
    ) {
        return true;
    }

    const declaredProperties = getElementType(element.component)?.properties ?? {};

    return Object.entries(element.properties ?? {}).some(
        ([
            propertyKey,
            value,
        ]) => {
            const property = declaredProperties[propertyKey];

            return property !== undefined && isInlineMappableProperty(property) && containsInlineItemToken(value);
        },
    );
}

// SYNC-WITH: src/Core/Framework/ContentSystem/Mutation/MutationPipeline.php rejectDetachedItemBindings() rejects such a move with CONTENT_SYSTEM__MUTATION_ITEM_BINDING_DETACHED.
/**
 * Whether moving `movedElement` from `currentItemSource` into a slot offering `targetItemSource` takes an item binding
 * in its subtree away from the item source it resolves against: the binding's element would then sit in no repeated
 * slot or in one repeating other items. A binding outside any repeated slot is not detached, as it resolves nothing
 * yet, and a repeated slot inside the moved subtree keeps offering its own items.
 *
 * @param currentItemSource the item source of the slot the element sits in, see `findEnclosingItemSource`
 * @param targetItemSource the item source of the target slot, see `findSlotItemSource`
 *
 * @private
 * @sw-package discovery
 */
export function detachesItemBindings(
    movedElement: ContentElementNode,
    currentItemSource: string | null,
    targetItemSource: string | null,
    getElementType: (component: string) => ContentSystemElementTypeSpecification | null,
): boolean {
    if (
        currentItemSource !== null &&
        currentItemSource !== targetItemSource &&
        hasItemBinding(movedElement, getElementType)
    ) {
        return true;
    }

    const declaredSlots = getElementType(movedElement.component)?.slots ?? [];

    return Object.entries(movedElement.slots ?? {}).some(
        ([
            slotName,
            children,
        ]) => {
            const repeatedItemSource = declaredSlots.find((slot) => slot.name === slotName)?.repeat?.as;

            return children.some((child) =>
                detachesItemBindings(
                    child,
                    repeatedItemSource ?? currentItemSource,
                    repeatedItemSource ?? targetItemSource,
                    getElementType,
                ),
            );
        },
    );
}

/**
 * Names the item source an element placed into `slotName` of `parentElement` would see: the slot's own `repeat.as`,
 * else the item source enclosing the parent.
 *
 * @returns null for the layout root, which a null `parentElement` stands for, and outside any repeated slot
 *
 * @private
 * @sw-package discovery
 */
export function findSlotItemSource(
    roots: ContentElementNode[],
    parentElement: ContentElementNode | null,
    slotName: string | null,
    getElementType: (component: string) => ContentSystemElementTypeSpecification | null,
): string | null {
    if (parentElement === null) {
        return null;
    }

    const repeatedItemSource = getElementType(parentElement.component)?.slots.find((slot) => slot.name === slotName)?.repeat
        ?.as;

    return repeatedItemSource ?? findEnclosingItemSource(roots, parentElement.id, getElementType);
}

/**
 * Narrows the catalogue to the candidates whose value can fill `property`.
 *
 * `contextTypes` and `compatibleTypes` are supplied by the server. The latter is computed by the same compatibility
 * rule used to admit a stored mapping, so the UI only intersects server-owned metadata with the property declaration.
 *
 * @private
 * @sw-package discovery
 */
export function getCandidatesForProperty(
    candidates: ContentSystemMappingCandidate[],
    property: ContentSystemElementTypeProperty,
): ContentSystemMappingCandidate[] {
    const contextTypes = property.contextTypes ?? [];

    return candidates.filter(
        (candidate) =>
            contextTypes.includes(candidate.contextType) &&
            (Array.isArray(property.type) ? property.type : [property.type]).some((declaredType) =>
                candidate.compatibleTypes.includes(declaredType),
            ),
    );
}

/**
 * Groups candidates by their catalogue group, preserving the order the catalogue returned them in.
 *
 * @private
 * @sw-package discovery
 */
export function groupCandidates(
    candidates: ContentSystemMappingCandidate[],
): Array<{ group: string; candidates: ContentSystemMappingCandidate[] }> {
    const groups = new Map<string, ContentSystemMappingCandidate[]>();

    for (const candidate of candidates) {
        const group = groups.get(candidate.group);

        if (group) {
            group.push(candidate);
            continue;
        }

        groups.set(candidate.group, [candidate]);
    }

    return Array.from(groups.entries()).map(
        ([
            group,
            groupCandidateList,
        ]) => ({
            group,
            candidates: groupCandidateList,
        }),
    );
}
