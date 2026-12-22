import type CriteriaType from 'src/core/data/criteria.data';
import type RepositoryFactory from 'src/core/data/repository-factory.data';

const { Criteria } = Shopware.Data;

/** The preview shows a product, category or landing page that uses the item. */
type PreviewEntityType = 'product' | 'category' | 'landing_page';

type Assignment = {
    entity: 'product_content_layout' | 'category_content_layout' | 'landing_page_content_layout';
    field: 'productId' | 'categoryId' | 'landingPageId';
};

const ASSIGNMENTS: Record<PreviewEntityType, Assignment> = {
    product: { entity: 'product_content_layout', field: 'productId' },
    category: { entity: 'category_content_layout', field: 'categoryId' },
    landing_page: { entity: 'landing_page_content_layout', field: 'landingPageId' },
};

/**
 * An item with more assignments than this starts the preview with the first by name of these. The assignments do
 * not reference their product, category or landing page, so the name is only known after a second request.
 */
const MAX_ASSIGNMENTS = 500;

/** The sales channel of a search, with its navigation category when the search is for categories. */
type SalesChannelScope = {
    salesChannelId: string | null;
    navigationCategoryId: string | null;
};

const ANY_SALES_CHANNEL: SalesChannelScope = { salesChannelId: null, navigationCategoryId: null };

function isPreviewEntityType(entityType: string): entityType is PreviewEntityType {
    return Object.keys(ASSIGNMENTS).includes(entityType);
}

function getContext(entityType: PreviewEntityType): typeof Shopware.Context.api {
    // A variant inherits the name of its product.
    return entityType === 'product' ? { ...Shopware.Context.api, inheritance: true } : Shopware.Context.api;
}

/**
 * The categories of a sales channel are its navigation category and those below it. Returns null when the sales
 * channel has no navigation category, and so no categories.
 */
async function loadSalesChannelScope(
    entityType: PreviewEntityType,
    salesChannelId: string | null,
    repositoryFactory: RepositoryFactory,
): Promise<SalesChannelScope | null> {
    if (entityType !== 'category' || !salesChannelId) {
        return { salesChannelId, navigationCategoryId: null };
    }

    const salesChannel = await repositoryFactory
        .create('sales_channel')
        .get(salesChannelId as EntityKey<'sales_channel'>, Shopware.Context.api, new Criteria(1, 1));
    const navigationCategoryId = salesChannel?.navigationCategoryId;

    return navigationCategoryId ? { salesChannelId, navigationCategoryId } : null;
}

/** Limits the search to the products, categories or landing pages of the sales channel. */
function addSalesChannelFilter(criteria: CriteriaType, entityType: PreviewEntityType, scope: SalesChannelScope): void {
    if (!scope.salesChannelId) {
        return;
    }

    if (entityType === 'product') {
        criteria.addFilter(Criteria.equals('visibilities.salesChannelId', scope.salesChannelId));

        return;
    }

    if (entityType === 'landing_page') {
        criteria.addFilter(Criteria.equals('salesChannels.id', scope.salesChannelId));

        return;
    }

    criteria.addFilter(
        Criteria.multi('OR', [
            Criteria.equals('id', scope.navigationCategoryId),
            Criteria.contains('path', `|${scope.navigationCategoryId}|`),
        ]),
    );
}

/**
 * Limits the search to what the Storefront shows as a page of its own: a product that is active, and a category that
 * is active and neither a folder nor a link. A landing page is not limited: the landing page of a new page is not
 * active, and the preview still shows it.
 */
function addShownFilter(criteria: CriteriaType, entityType: PreviewEntityType): void {
    if (entityType === 'landing_page') {
        return;
    }

    criteria.addFilter(Criteria.equals('active', true));

    if (entityType === 'category') {
        criteria.addFilter(Criteria.equals('type', 'page'));
    }
}

async function loadAssignedIds(
    entityType: PreviewEntityType,
    layoutId: string,
    salesChannelId: string | null,
    repositoryFactory: RepositoryFactory,
): Promise<string[]> {
    const { entity, field } = ASSIGNMENTS[entityType];
    const criteria = new Criteria(1, MAX_ASSIGNMENTS);
    criteria.addFilter(Criteria.equals('contentLayoutId', layoutId));
    criteria.addIncludes({ [entity]: [field] });

    // An assignment without a sales channel is for all sales channels.
    if (salesChannelId) {
        criteria.addFilter(
            Criteria.multi('OR', [
                Criteria.equals('salesChannelId', salesChannelId),
                Criteria.equals('salesChannelId', null),
            ]),
        );
    }

    const assignments = await repositoryFactory.create(entity).search(criteria, Shopware.Context.api);

    const ids = assignments.map((assignment): unknown => Reflect.get(assignment, field));

    return [...new Set(ids)].filter((id): id is string => typeof id === 'string' && id.length > 0);
}

async function findFirstByName(
    entityType: PreviewEntityType,
    scope: SalesChannelScope,
    repositoryFactory: RepositoryFactory,
    ids: string[] | null,
): Promise<string | null> {
    const criteria = new Criteria(1, 1);
    criteria.addSorting(Criteria.sort('name', 'ASC'));

    if (ids) {
        criteria.setIds(ids);
    }

    addSalesChannelFilter(criteria, entityType, scope);
    addShownFilter(criteria, entityType);

    const result = await repositoryFactory.create(entityType).searchIds(criteria, getContext(entityType));

    return (result.data[0] as string | undefined) ?? null;
}

/** The first by name of the products, categories or landing pages that use the item in the sales channel. */
async function findFirstThatUsesItem(
    entityType: PreviewEntityType,
    layoutId: string,
    scope: SalesChannelScope,
    repositoryFactory: RepositoryFactory,
): Promise<string | null> {
    const assignedIds = await loadAssignedIds(entityType, layoutId, scope.salesChannelId, repositoryFactory);

    return assignedIds.length > 0 ? findFirstByName(entityType, scope, repositoryFactory, assignedIds) : null;
}

/**
 * The product, category or landing page that the preview of an item starts with, as the preview of the Overview
 * shows it. It is the first by name of:
 *
 * 1. those that use the item in the sales channel,
 * 2. otherwise those that use the item in a different sales channel,
 * 3. otherwise those of the sales channel.
 *
 * Returns null when the sales channel has none, or when the item is not shown with any of them.
 *
 * @private
 * @sw-package discovery
 */
export async function findDefaultPreviewEntityId(
    repositoryFactory: RepositoryFactory,
    entityType: string | null,
    layoutId: string,
    salesChannelId: string | null,
): Promise<string | null> {
    if (!entityType || !isPreviewEntityType(entityType)) {
        return null;
    }

    const scope = await loadSalesChannelScope(entityType, salesChannelId, repositoryFactory);

    if (scope) {
        const usedHere = await findFirstThatUsesItem(entityType, layoutId, scope, repositoryFactory);

        if (usedHere) {
            return usedHere;
        }
    }

    if (salesChannelId) {
        const usedElsewhere = await findFirstThatUsesItem(entityType, layoutId, ANY_SALES_CHANNEL, repositoryFactory);

        if (usedElsewhere) {
            return usedElsewhere;
        }
    }

    return scope ? findFirstByName(entityType, scope, repositoryFactory, null) : null;
}
