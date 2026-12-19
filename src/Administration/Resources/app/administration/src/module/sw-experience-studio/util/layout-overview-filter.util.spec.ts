/**
 * @sw-package discovery
 */
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { LayoutOverviewFilter } from './layout-overview.util';
import { buildFilterFlags, buildFilterGroups, toggleFilterFlag, toggleFilterValue } from './layout-overview-filter.util';

function t(key: string): string {
    return key;
}

function filterWith(overrides: Partial<LayoutOverviewFilter> = {}): LayoutOverviewFilter {
    return {
        kinds: [],
        statuses: [],
        recent: false,
        unused: false,
        inWorkspace: false,
        labels: [],
        ...overrides,
    };
}

const SPRING: ContentSystemLayoutLabel = { id: 'a'.repeat(32), name: 'Spring', color: 'green', itemCount: 2 };
const SALE: ContentSystemLayoutLabel = { id: 'b'.repeat(32), name: 'Sale', color: 'red', itemCount: 0 };

describe('module/sw-experience-studio/util/layout-overview-filter.util', () => {
    /** @characterization */
    it('sets a value of a filter that is not set, after the values that are', () => {
        const filter = filterWith({ kinds: ['category'] });

        expect(toggleFilterValue(filter, 'kinds', 'product').kinds).toEqual([
            'category',
            'product',
        ]);
        expect(toggleFilterValue(filter, 'statuses', 'published').statuses).toEqual(['published']);
        expect(toggleFilterValue(filter, 'labels', SPRING.id).labels).toEqual([SPRING.id]);
    });

    /** @characterization */
    it('removes a value of a filter that is set, and keeps its other values and the other filters', () => {
        const filter = filterWith({ kinds: ['product', 'category'], statuses: ['published'], recent: true });

        expect(toggleFilterValue(filter, 'kinds', 'product')).toEqual(
            filterWith({ kinds: ['category'], statuses: ['published'], recent: true }),
        );
    });

    /** @characterization */
    it('returns a new filter for a value and leaves the given one unchanged', () => {
        const filter = filterWith({ kinds: ['product'] });

        const added = toggleFilterValue(filter, 'kinds', 'category');
        const removed = toggleFilterValue(filter, 'kinds', 'product');

        expect(added).not.toBe(filter);
        expect(removed).not.toBe(filter);
        expect(filter).toEqual(filterWith({ kinds: ['product'] }));
    });

    /** @characterization */
    it('switches a filter that is only on or off, and returns a new filter', () => {
        const filter = filterWith({ unused: true });

        const recent = toggleFilterFlag(filter, 'recent');
        const notUnused = toggleFilterFlag(filter, 'unused');

        expect(recent).toEqual(filterWith({ recent: true, unused: true }));
        expect(notUnused).toEqual(filterWith());
        expect(toggleFilterFlag(filter, 'inWorkspace').inWorkspace).toBe(true);
        expect(recent).not.toBe(filter);
        expect(filter).toEqual(filterWith({ unused: true }));
    });

    /** @characterization */
    it('lists the kinds and the statuses with the values that are set as active', () => {
        const groups = buildFilterGroups(filterWith({ kinds: ['category'], statuses: ['published'] }), t);

        expect(groups.map((group) => group.key)).toEqual([
            'kinds',
            'statuses',
        ]);
        expect(groups[0].label).toBe('sw-experience-studio.overview.filter.kind');
        expect(groups[0].options).toEqual([
            { value: 'product', label: 'sw-experience-studio.overview.kind.product', active: false },
            { value: 'category', label: 'sw-experience-studio.overview.kind.category', active: true },
            { value: 'landing_page', label: 'sw-experience-studio.overview.kind.landingPage', active: false },
        ]);
        expect(groups[1].options).toEqual([
            { value: 'published', label: 'sw-experience-studio.overview.status.published', active: true },
            {
                value: 'unpublished_changes',
                label: 'sw-experience-studio.overview.status.unpublishedChanges',
                active: false,
            },
        ]);
    });

    /** @characterization */
    it('lists the filter by label only while a label exists, with each label by its name', () => {
        const filter = filterWith({ labels: [SALE.id] });

        expect(buildFilterGroups(filter, t, []).map((group) => group.key)).not.toContain('labels');

        const labelGroup = buildFilterGroups(filter, t, [SPRING, SALE]).find((group) => group.key === 'labels');

        expect(labelGroup?.label).toBe('sw-experience-studio.overview.label.title');
        expect(labelGroup?.options).toEqual([
            { value: SPRING.id, label: 'Spring', active: false },
            { value: SALE.id, label: 'Sale', active: true },
        ]);
    });

    /** @characterization */
    it('lists the filters that are only on or off with their state', () => {
        const flags = buildFilterFlags(filterWith({ unused: true }), t);

        expect(flags.map(({ key, label, active }) => ({ key, label, active }))).toEqual([
            { key: 'recent', label: 'sw-experience-studio.overview.filter.recent', active: false },
            { key: 'unused', label: 'sw-experience-studio.overview.filter.unused', active: true },
            { key: 'inWorkspace', label: 'sw-experience-studio.overview.workspace.filter', active: false },
        ]);
    });
});
