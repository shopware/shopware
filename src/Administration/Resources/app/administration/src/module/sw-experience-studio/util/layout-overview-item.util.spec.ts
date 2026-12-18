import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import { getDefaultLabel, getUsageLabel } from './layout-overview-item.util';

function t(key: string, named?: Record<string, unknown>): string {
    return named ? `${key} ${JSON.stringify(named)}` : key;
}

function template(overrides: Partial<ContentSystemLayoutOverviewItem>): ContentSystemLayoutOverviewItem {
    return {
        id: 'product-detail',
        name: 'Product Detail',
        kind: 'product',
        status: 'published',
        lastEditedAt: '2026-12-01T09:00:00+00:00',
        createdAt: '2026-11-01T09:00:00+00:00',
        usage: 0,
        assignedCount: 0,
        keptLandingPageCount: 0,
        unused: true,
        default: false,
        defaultSalesChannels: [],
        workspaces: [],
        labelIds: [],
        ...overrides,
    };
}

/**
 * The usage counts only the products or categories that are assigned to a template, so a default shows that it is the
 * default instead of a usage, and a default is never unused, see specs/content/experience-studio/layout-overview.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/util/layout-overview-item.util', () => {
    /** @behavior */
    it('shows that the default is the default instead of the usage of its assigned products @spec:ES-OVERVIEW-006', () => {
        const productDetail = template({ usage: 7, assignedCount: 7, unused: false, default: true });
        const productDetailWide = template({ id: 'product-detail-wide', usage: 68, assignedCount: 68, unused: false });

        expect(getUsageLabel(t, productDetail)).toBe('sw-experience-studio.overview.usage.default');
        expect(getUsageLabel(t, productDetailWide)).toBe('sw-experience-studio.overview.usage.product {"count":68}');
    });

    /** @behavior */
    it('shows that a default without assignments is the default, and says only of an unused template that it is not used @spec:ES-OVERVIEW-031', () => {
        const productDetail = template({ unused: false, default: true });
        const productDetailB2B = template({
            unused: false,
            defaultSalesChannels: [{ id: 'b2b', name: 'Madame Pinsel B2B' }],
        });
        const productDetailWide = template({ id: 'product-detail-wide', usage: 1, assignedCount: 1, unused: false });

        expect(getUsageLabel(t, productDetail)).toBe('sw-experience-studio.overview.usage.default');
        expect(getUsageLabel(t, productDetailB2B)).toBe('sw-experience-studio.overview.usage.default');
        expect(getUsageLabel(t, productDetailWide)).toBe('sw-experience-studio.overview.usage.product {"count":1}');
        expect(getUsageLabel(t, template({}))).toBe('sw-experience-studio.overview.usage.notUsed');
    });

    /** @behavior */
    it('names the sales channels in which a template is the default, and none that the user may not read', () => {
        const named = template({ defaultSalesChannels: [{ id: 'b2b', name: 'Madame Pinsel B2B' }] });
        const hidden = template({
            defaultSalesChannels: [
                { id: 'b2b', name: 'Madame Pinsel B2B' },
                { id: 'storefront', name: null },
            ],
        });

        expect(getDefaultLabel(t, named)).toBe(
            'sw-experience-studio.overview.default.salesChannels {"salesChannels":"Madame Pinsel B2B"}',
        );
        expect(getDefaultLabel(t, hidden)).toBe('sw-experience-studio.overview.default.hiddenSalesChannels');
    });
});
