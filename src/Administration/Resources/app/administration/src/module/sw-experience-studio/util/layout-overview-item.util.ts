import type { ComponentCustomProperties } from 'vue';
import type {
    ContentSystemLayoutCopyResponse,
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewStatus,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import { joinSalesChannelNames } from './layout-overview.util';
import { getWorkspaceNames } from './layout-overview-workspace.util';
import { KIND_SNIPPETS, STATUS_SNIPPETS } from './layout-overview-filter.util';

type Item = ContentSystemLayoutOverviewItem;

/**
 * The translation function of a component, `this.$t`, with the named values and the count of a plural.
 *
 * @private
 * @sw-package discovery
 */
export type LayoutOverviewTranslate = (key: string, named?: Record<string, unknown>, plural?: number) => string;

/**
 * The translation function of a component, which passes on only the arguments it gets.
 *
 * @private
 * @sw-package discovery
 */
export function getTranslate(component: Pick<ComponentCustomProperties, '$t'>): LayoutOverviewTranslate {
    return (key, named, plural) => {
        if (plural !== undefined) {
            return component.$t(key, named ?? {}, plural);
        }

        return named === undefined ? component.$t(key) : component.$t(key, named);
    };
}

/**
 * How the Overview words the facts of one item, on a card, in a row of the table and in the details. An empty text
 * means the item has no such fact.
 *
 * @private
 * @sw-package discovery
 */
export interface LayoutOverviewItemDescription {
    kindLabel: string;
    kindIcon: string;
    /** What uses a template: its assignments, or that it is a default or unused. */
    usageLabel: string;
    /** The number of products or categories that the template is assigned to. */
    assignedLabel: string;
    /** The one fact a card shows next to the kind and the status. */
    factLabel: string;
    /** Where the template is the default. */
    defaultLabel: string;
    workspacesLabel: string;
}

const KIND_ICONS: Record<NonNullable<Item['kind']>, string> = {
    product: 'regular-products',
    category: 'regular-sitemap',
    landing_page: 'regular-file-text',
};

function formatDateValue(value: string, options: Intl.DateTimeFormatOptions): string {
    return Shopware.Filter.getByName('date')(value, options);
}

function isDefault(item: Item): boolean {
    return item.default || item.defaultSalesChannels.length > 0;
}

function getKindLabel(t: LayoutOverviewTranslate, item: Item): string {
    return item.kind === null ? '' : t(KIND_SNIPPETS[item.kind]);
}

function getKindIcon(item: Item): string {
    return item.kind === null ? 'regular-layout' : KIND_ICONS[item.kind];
}

/**
 * @private
 * @sw-package discovery
 */
export function getStatusLabel(t: LayoutOverviewTranslate, status: ContentSystemLayoutOverviewStatus): string {
    return t(STATUS_SNIPPETS[status]);
}

/**
 * @private
 * @sw-package discovery
 */
export function getStatusVariant(status: ContentSystemLayoutOverviewStatus): 'positive' | 'attention' {
    return status === 'published' ? 'positive' : 'attention';
}

/**
 * What uses a template. A page shows no usage.
 *
 * @private
 * @sw-package discovery
 */
export function getUsageLabel(t: LayoutOverviewTranslate, item: Item): string {
    if (item.usage === null || item.kind === null || item.kind === 'landing_page') {
        return '';
    }

    // The usage does not count the products or categories that use a default without an assignment, so its number
    // would tell too little.
    if (isDefault(item)) {
        return t('sw-experience-studio.overview.usage.default');
    }

    if (item.unused) {
        return t('sw-experience-studio.overview.usage.notUsed');
    }

    return t(`sw-experience-studio.overview.usage.${item.kind}`, { count: item.usage }, item.usage);
}

function getAssignedLabel(t: LayoutOverviewTranslate, item: Item): string {
    if (item.kind !== 'product' && item.kind !== 'category') {
        return '';
    }

    return t(`sw-experience-studio.overview.assigned.${item.kind}`, { count: item.assignedCount }, item.assignedCount);
}

/**
 * @private
 * @sw-package discovery
 */
export function getDefaultLabel(t: LayoutOverviewTranslate, item: Item): string {
    if (item.default) {
        return t('sw-experience-studio.overview.default.all');
    }

    if (item.defaultSalesChannels.length > 0) {
        const salesChannels = joinSalesChannelNames(item.defaultSalesChannels);

        return salesChannels === null
            ? t('sw-experience-studio.overview.default.hiddenSalesChannels')
            : t('sw-experience-studio.overview.default.salesChannels', { salesChannels });
    }

    return '';
}

/**
 * The time of the last edit, with the hour.
 *
 * @private
 * @sw-package discovery
 */
export function formatDate(value: string): string {
    return formatDateValue(value, { hour: '2-digit', minute: '2-digit' });
}

/**
 * The day and the month, and the year only when it is not the current one.
 *
 * @private
 * @sw-package discovery
 */
export function formatShortDate(value: string): string {
    const isCurrentYear = new Date(value).getFullYear() === new Date().getFullYear();

    return formatDateValue(value, { day: 'numeric', month: 'short', year: isCurrentYear ? undefined : 'numeric' });
}

/**
 * All facts of an item in the words of the Overview, so a component words them once for each item.
 *
 * @private
 * @sw-package discovery
 */
export function describeItem(t: LayoutOverviewTranslate, item: Item): LayoutOverviewItemDescription {
    const usageLabel = getUsageLabel(t, item);

    return {
        kindLabel: getKindLabel(t, item),
        kindIcon: getKindIcon(item),
        usageLabel,
        assignedLabel: getAssignedLabel(t, item),
        // An item that shows no usage shows the time of its last edit.
        factLabel: usageLabel || t('sw-experience-studio.overview.edited', { date: formatDate(item.lastEditedAt) }),
        defaultLabel: getDefaultLabel(t, item),
        workspacesLabel: getWorkspaceNames(item).join(', '),
    };
}

/**
 * The message after the copy of `original`: the copy has only the published content, and the copy of a page has no
 * landing page.
 *
 * @private
 * @sw-package discovery
 */
export function getCopiedMessage(t: LayoutOverviewTranslate, copy: ContentSystemLayoutCopyResponse, original: Item): string {
    const snippets = 'sw-experience-studio.overview.itemMenu';
    const parts = [t(`${snippets}.copied`, { name: copy.name })];

    if (copy.originalHasUnpublishedChanges) {
        parts.push(t(`${snippets}.copiedWithoutChanges`, { name: original.name }));
    }

    if (original.kind === 'landing_page') {
        parts.push(t(`${snippets}.copiedWithoutLandingPage`));
    }

    return parts.join(' ');
}
