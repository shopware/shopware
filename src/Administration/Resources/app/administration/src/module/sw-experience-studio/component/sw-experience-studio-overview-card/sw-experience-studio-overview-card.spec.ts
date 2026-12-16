/**
 * @sw-package discovery
 */
import { shallowMount } from '@vue/test-utils';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';

function item(overrides: Partial<ContentSystemLayoutOverviewItem>): ContentSystemLayoutOverviewItem {
    return {
        id: 'layout',
        name: 'Layout',
        kind: 'landing_page',
        status: 'published',
        lastEditedAt: '2026-12-01T10:00:00.000+00:00',
        createdAt: '2026-11-01T09:00:00.000+00:00',
        usage: null,
        assignedCount: 0,
        keptLandingPageCount: 0,
        unused: false,
        default: false,
        defaultSalesChannels: [],
        workspaces: [],
        labelIds: [],
        ...overrides,
    };
}

async function createWrapper(props: Record<string, unknown>) {
    const wrapper = shallowMount(await wrapTestComponent('sw-experience-studio-overview-card', { sync: true }), {
        props,
        global: {
            stubs: {
                'mt-badge': { template: '<span><slot /></span>' },
            },
        },
    });

    const find = (element: string) => wrapper.find(`.sw-experience-studio-overview-card__${element}`);

    return { wrapper, find };
}

describe('module/sw-experience-studio/component/sw-experience-studio-overview-card', () => {
    /**
     * A template names what uses it, a page the time of its last edit.
     * @characterization
     */
    it.each([
        {
            kind: 'product' as const,
            usage: 7,
            kindLabel: 'sw-experience-studio.overview.kind.product',
            fact: 'sw-experience-studio.overview.usage.product',
        },
        {
            kind: 'landing_page' as const,
            usage: null,
            kindLabel: 'sw-experience-studio.overview.kind.landingPage',
            fact: 'sw-experience-studio.overview.edited',
        },
    ])('shows the name, the kind and one fact of a $kind', async ({ kind, usage, kindLabel, fact }) => {
        const { find } = await createWrapper({ item: item({ name: 'Summer sale', kind, usage }) });

        expect(find('name').text()).toBe('Summer sale');
        expect(find('kind').text()).toBe(kindLabel);
        expect(find('fact').text()).toBe(fact);
        expect(find('fact').classes()).not.toContain('is--unused');
    });

    /** @characterization */
    it('marks the fact of an unused template', async () => {
        const { find } = await createWrapper({ item: item({ kind: 'category', usage: 0, unused: true }) });

        expect(find('fact').text()).toBe('sw-experience-studio.overview.usage.notUsed');
        expect(find('fact').classes()).toContain('is--unused');
    });

    /** @characterization */
    it.each([
        { template: 'a default', isDefault: true },
        { template: 'no default', isDefault: false },
    ])('shows the default badge only for a default, here for $template', async ({ isDefault }) => {
        const { find } = await createWrapper({ item: item({ kind: 'product', usage: 3, default: isDefault }) });

        expect(find('default').exists()).toBe(isDefault);
    });

    /** @characterization */
    it.each([
        { state: 'a selected', selected: true, pressed: 'true' },
        { state: 'an unselected', selected: false, pressed: 'false' },
    ])('sets aria-pressed $pressed for $state card', async ({ selected, pressed }) => {
        const { wrapper } = await createWrapper({ item: item({ id: 'summer-sale' }), selected });

        expect(wrapper.attributes('aria-pressed')).toBe(pressed);
        expect(wrapper.attributes('data-item-id')).toBe('summer-sale');
        expect(wrapper.classes('is--selected')).toBe(selected);
    });
});
