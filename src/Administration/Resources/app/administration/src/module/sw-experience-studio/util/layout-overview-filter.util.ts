import type {
    ContentSystemLayoutOverviewKind,
    ContentSystemLayoutOverviewStatus,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import { LAYOUT_OVERVIEW_FILTER_KINDS, LAYOUT_OVERVIEW_FILTER_STATUSES } from './layout-overview.util';
import type { LayoutOverviewFilter } from './layout-overview.util';

/**
 * @private
 * @sw-package discovery
 */
export type FilterGroupKey = 'kinds' | 'statuses' | 'labels';

/**
 * @private
 * @sw-package discovery
 */
export type FilterFlag = 'recent' | 'unused' | 'inWorkspace';

/**
 * A filter the Overview can offer: one with values or one that is only on or off.
 *
 * @private
 * @sw-package discovery
 */
export type FilterKey = FilterGroupKey | FilterFlag;

/**
 * A filter with values, as the Filter menu lists it.
 *
 * @private
 * @sw-package discovery
 */
export interface FilterGroup {
    key: FilterGroupKey;
    label: string;
    icon: string;
    options: { value: string; label: string; active: boolean }[];
}

/**
 * A filter that is only on or off.
 *
 * @private
 * @sw-package discovery
 */
export interface FilterFlagOption {
    key: FilterFlag;
    label: string;
    icon: string;
    active: boolean;
}

/**
 * @private
 * @sw-package discovery
 */
export const KIND_SNIPPETS: Record<ContentSystemLayoutOverviewKind, string> = {
    product: 'sw-experience-studio.overview.kind.product',
    category: 'sw-experience-studio.overview.kind.category',
    landing_page: 'sw-experience-studio.overview.kind.landingPage',
};

/**
 * @private
 * @sw-package discovery
 */
export const STATUS_SNIPPETS: Record<ContentSystemLayoutOverviewStatus, string> = {
    published: 'sw-experience-studio.overview.status.published',
    unpublished_changes: 'sw-experience-studio.overview.status.unpublishedChanges',
};

/**
 * @private
 * @sw-package discovery
 */
export function buildFilterGroups(
    filter: LayoutOverviewFilter,
    translate: (key: string) => string,
    labels: ContentSystemLayoutLabel[] = [],
): FilterGroup[] {
    const labelGroup: FilterGroup = {
        key: 'labels',
        label: translate('sw-experience-studio.overview.label.title'),
        icon: 'regular-tag',
        options: labels.map((label) => ({ value: label.id, label: label.name, active: filter.labels.includes(label.id) })),
    };

    return [
        {
            key: 'kinds',
            label: translate('sw-experience-studio.overview.filter.kind'),
            icon: 'regular-layout',
            options: LAYOUT_OVERVIEW_FILTER_KINDS.map((kind) => ({
                value: kind,
                label: translate(KIND_SNIPPETS[kind]),
                active: filter.kinds.includes(kind),
            })),
        },
        {
            key: 'statuses',
            label: translate('sw-experience-studio.overview.filter.status'),
            icon: 'regular-circle',
            options: LAYOUT_OVERVIEW_FILTER_STATUSES.map((status) => ({
                value: status,
                label: translate(STATUS_SNIPPETS[status]),
                active: filter.statuses.includes(status),
            })),
        },
        // The filter by label is only there while a label exists.
        ...(labels.length > 0 ? [labelGroup] : []),
    ];
}

/**
 * @private
 * @sw-package discovery
 */
export function buildFilterFlags(filter: LayoutOverviewFilter, translate: (key: string) => string): FilterFlagOption[] {
    return [
        {
            key: 'recent',
            label: translate('sw-experience-studio.overview.filter.recent'),
            icon: 'regular-clock',
            active: filter.recent,
        },
        {
            key: 'unused',
            label: translate('sw-experience-studio.overview.filter.unused'),
            icon: 'regular-eye-slash',
            active: filter.unused,
        },
        {
            key: 'inWorkspace',
            label: translate('sw-experience-studio.overview.workspace.filter'),
            icon: 'regular-folder',
            active: filter.inWorkspace,
        },
    ];
}

/**
 * The filter with the value set when it was not set, and removed when it was.
 *
 * @private
 * @sw-package discovery
 */
export function toggleFilterValue(filter: LayoutOverviewFilter, group: FilterGroupKey, value: string): LayoutOverviewFilter {
    const values = filter[group] as string[];
    const next = values.includes(value) ? values.filter((entry) => entry !== value) : [...values, value];

    return { ...filter, [group]: next } as LayoutOverviewFilter;
}

/**
 * @private
 * @sw-package discovery
 */
export function toggleFilterFlag(filter: LayoutOverviewFilter, flag: FilterFlag): LayoutOverviewFilter {
    return { ...filter, [flag]: !filter[flag] };
}
