/**
 * @sw-package discovery
 */
import { mount, shallowMount } from '@vue/test-utils';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';

function item(overrides: Partial<ContentSystemLayoutOverviewItem> = {}): ContentSystemLayoutOverviewItem {
    return {
        id: 'summer-sale',
        name: 'Summer sale',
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

const stubs = {
    'mt-text': { props: ['as'], template: '<component :is="as"><slot /></component>' },
    'mt-button': { template: '<button type="button"><slot /></button>' },
    'sw-experience-studio-overview-default-row': {
        props: [
            'item',
            'label',
            'allowChange',
        ],
        template: '<div class="default-row-stub" :data-label="label"></div>',
    },
};

async function createWrapper(props: Record<string, unknown> = {}, slots: Record<string, string> = {}) {
    const wrapper = shallowMount(await wrapTestComponent('sw-experience-studio-overview-details', { sync: true }), {
        props: { item: item(), ...props },
        slots,
        global: { stubs },
    });

    const find = (element: string) => wrapper.find(`.sw-experience-studio-overview-details__${element}`);

    return { wrapper, find };
}

describe('module/sw-experience-studio/component/sw-experience-studio-overview-details', () => {
    /**
     * The first click of a double click on an item opens the details, which can then lie over the item. Until the time
     * of a double click is over, the second click goes through them to the item, which opens it in the editor.
     * @characterization
     */
    it('lets clicks through to the list until the time of a double click is over', async () => {
        jest.useFakeTimers();
        const { wrapper } = await createWrapper();
        const opening = 'sw-experience-studio-overview-details--opening';

        expect(wrapper.classes()).toContain(opening);

        jest.advanceTimersByTime(499);
        await flushPromises();

        expect(wrapper.classes()).toContain(opening);

        jest.advanceTimersByTime(1);
        await flushPromises();

        expect(wrapper.classes()).not.toContain(opening);

        wrapper.unmount();
        jest.useRealTimers();
    });

    /** @characterization */
    it('emits the closing with the close button', async () => {
        const { wrapper, find } = await createWrapper();

        await find('close').trigger('click');

        expect(wrapper.emitted('close')).toHaveLength(1);
    });

    /**
     * Escape closes the details from wherever the focus is in them.
     * @characterization
     */
    it('emits the closing with Escape', async () => {
        const { wrapper, find } = await createWrapper();

        await find('edit-design').trigger('keydown', { key: 'Enter' });
        await find('edit-design').trigger('keydown', { key: 'Escape' });

        expect(wrapper.emitted('close')).toHaveLength(1);
    });

    /** @characterization */
    it('emits the item with the button that edits its design', async () => {
        const summerSale = item();
        const { wrapper, find } = await createWrapper({ item: summerSale });

        await find('edit-design').trigger('click');

        expect(wrapper.emitted('open')).toEqual([[summerSale]]);
    });

    /**
     * The Overview calls it when the keyboard selected the item, so a screen reader tells which details the focus is in.
     * @characterization
     */
    it('puts the focus on the heading with focusHeading', async () => {
        // The host calls the method through a template ref, as the Overview does.
        const host = mount(
            {
                components: {
                    'sw-experience-studio-overview-details': await wrapTestComponent(
                        'sw-experience-studio-overview-details',
                        { sync: true },
                    ),
                },
                data: () => ({ item: item() }),
                template: `<div>
                    <sw-experience-studio-overview-details ref="details" :item="item" />
                    <button type="button" class="focus-heading" @click="$refs.details.focusHeading()"></button>
                </div>`,
            },
            {
                attachTo: document.body,
                global: {
                    stubs: {
                        ...stubs,
                        'sw-experience-studio-overview-item-status': true,
                        'mt-badge': true,
                        'mt-icon': true,
                    },
                },
            },
        );
        const heading = host.get('.sw-experience-studio-overview-details__name');

        await host.get('.focus-heading').trigger('click');

        expect(document.activeElement).toBe(heading.element);
        expect(heading.element.tagName).toBe('H2');
        expect(heading.text()).toBe('Summer sale');
    });

    /** @characterization */
    it('puts the menu of the item next to the close button in its header', async () => {
        const { find } = await createWrapper({}, { actions: '<button class="menu-stub">More</button>' });

        const actions = find('header-actions').element.children;

        expect(actions).toHaveLength(2);
        expect(actions[0].classList.contains('menu-stub')).toBe(true);
        expect(actions[1].classList.contains('sw-experience-studio-overview-details__close')).toBe(true);
    });

    /**
     * Only a template has a default.
     * @characterization
     */
    it.each([
        { kind: 'product' as const, isDefault: false, labels: ['sw-experience-studio.overview.default.none'] },
        { kind: 'category' as const, isDefault: true, labels: ['sw-experience-studio.overview.default.all'] },
        { kind: 'landing_page' as const, isDefault: false, labels: [] },
    ])('has a default row for a $kind with the labels $labels', async ({ kind, isDefault, labels }) => {
        const { wrapper } = await createWrapper({ item: item({ kind, default: isDefault }) });

        expect(wrapper.findAll('.default-row-stub').map((row) => row.attributes('data-label'))).toEqual(labels);
    });
});
