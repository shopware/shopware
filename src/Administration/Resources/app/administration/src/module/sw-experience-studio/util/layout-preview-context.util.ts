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

    const assignments = [
        { entityType: 'product', association: layout.productContentLayouts, idField: 'productId' },
        { entityType: 'category', association: layout.categoryContentLayouts, idField: 'categoryId' },
        { entityType: 'landing_page', association: layout.landingPageContentLayouts, idField: 'landingPageId' },
    ];

    for (const { entityType, association, idField } of assignments) {
        const assignment = getFirstAssociationEntry(association);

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
