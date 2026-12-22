import type CriteriaType from 'src/core/data/criteria.data';

/**
 * The entity a layout is previewed with. `entityId` and `salesChannelId` come from an assignment of the layout,
 * when there is one.
 *
 * @private
 * @sw-package discovery
 */
export type LayoutPreviewContext = {
    entityType: string;
    entityId: string | null;
    salesChannelId: string | null;
};

type PreviewableLayout = Entity<'content_layout'> & { rootSource?: unknown };

/** The assignments of a layout, in the order in which a preview looks for its entity. */
const ASSIGNMENTS = [
    { entityType: 'product', association: 'productContentLayouts', idField: 'productId' },
    { entityType: 'category', association: 'categoryContentLayouts', idField: 'categoryId' },
    { entityType: 'landing_page', association: 'landingPageContentLayouts', idField: 'landingPageId' },
] as const;

/**
 * Adds the assignments that `resolveLayoutPreviewContext()` reads to the criteria of a layout: one of each kind.
 * A template can be assigned to thousands of products, and a preview starts with one of them.
 *
 * @private
 * @sw-package discovery
 */
export function addLayoutPreviewAssignments(criteria: CriteriaType): CriteriaType {
    ASSIGNMENTS.forEach(({ association }) => {
        criteria.getAssociation(association).setLimit(1);
    });

    return criteria;
}

/**
 * @private
 * @sw-package discovery
 */
export function getLayoutRootSource(layout: Entity<'content_layout'> | null): string | null {
    const rootSource = (layout as PreviewableLayout | null)?.rootSource;

    return typeof rootSource === 'string' && rootSource.length > 0 ? rootSource : null;
}

function getFirstAssociationEntry(association: unknown): Record<string, unknown> | null {
    if (!association) {
        return null;
    }

    const firstMethod = (association as { first?: () => unknown }).first;

    if (typeof firstMethod === 'function') {
        return (firstMethod.call(association) as Record<string, unknown> | null) ?? null;
    }

    if (Array.isArray(association)) {
        return (association[0] as Record<string, unknown> | undefined) ?? null;
    }

    return null;
}

/**
 * The first product, category or landing page assignment of a layout, in that order.
 */
function resolveAssignedPreviewContext(layout: Entity<'content_layout'> | null): LayoutPreviewContext | null {
    if (!layout) {
        return null;
    }

    for (const { entityType, association, idField } of ASSIGNMENTS) {
        const assignment = getFirstAssociationEntry(layout[association]);

        if (assignment?.[idField]) {
            return {
                entityType,
                entityId: assignment[idField] as string,
                salesChannelId: (assignment.salesChannelId as string | null) ?? null,
            };
        }
    }

    return null;
}

/**
 * A layout rooted in an entity is previewed with that entity type; any other layout with the entity it is
 * assigned to. A root entity type that is not available cannot be previewed.
 *
 * @private
 * @sw-package discovery
 */
export function resolveLayoutPreviewContext(
    layout: Entity<'content_layout'> | null,
    availableLayoutTypes: string[],
): LayoutPreviewContext | null {
    if (!layout) {
        return null;
    }

    const assignedContext = resolveAssignedPreviewContext(layout);
    const rootSource = getLayoutRootSource(layout);

    if (!rootSource) {
        return assignedContext;
    }

    if (!availableLayoutTypes.includes(rootSource)) {
        return null;
    }

    if (assignedContext?.entityType === rootSource) {
        return assignedContext;
    }

    return {
        entityType: rootSource,
        entityId: null,
        salesChannelId: null,
    };
}
