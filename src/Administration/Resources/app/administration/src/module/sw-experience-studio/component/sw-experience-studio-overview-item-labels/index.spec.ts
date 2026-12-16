/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';

function item(labelIds: string[]): ContentSystemLayoutOverviewItem {
    return {
        id: 'imprint',
        name: 'Imprint',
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
        labelIds,
    };
}

const legal: ContentSystemLayoutLabel = { id: 'legal', name: 'Legal', color: 'teal', itemCount: 1 };
const autumn: ContentSystemLayoutLabel = { id: 'autumn', name: 'Autumn 2026', color: 'orange', itemCount: 1 };
const LABELS = [
    autumn,
    legal,
];

const css = (element: string) => `.sw-experience-studio-overview-item-labels__${element}`;
const slotStub = { template: '<div><slot /></div>' };

function mockLabelService() {
    const labelService = {
        assign: jest.fn((payload: { layoutIds: string[]; labelId?: string; label?: { name: string } }) =>
            Promise.resolve({
                label: { id: payload.labelId ?? 'summer', name: payload.label?.name ?? 'Legal', color: 'teal' },
                created: payload.labelId === undefined,
                assigned: payload.layoutIds.length,
                notAssigned: 0,
                notAssignedLayoutIds: [] as string[],
            }),
        ),
        unassign: jest.fn((_labelId: string, layoutIds: string[]) =>
            Promise.resolve({ unassigned: layoutIds.length, notUnassigned: 0, notUnassignedLayoutIds: [] as string[] }),
        ),
    };

    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return { contentSystemLayoutLabelService: labelService }[name];
    }) as never);

    return labelService;
}

async function createWrapper(props: Record<string, unknown> = {}) {
    const labelService = mockLabelService();
    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-item-labels', { sync: true }), {
        props: { item: item(['legal']), labels: LABELS, allowEdit: true, ...props },
        global: {
            stubs: {
                'mt-icon': true,
                'mt-button': { template: '<button type="button" class="mt-button-stub"><slot /></button>' },
                'mt-text': { template: '<p><slot /></p>' },
                'mt-dropdown-menu-root': slotStub,
                'mt-dropdown-menu-trigger': slotStub,
                'mt-dropdown-menu-portal': slotStub,
                'sw-experience-studio-overview-label-chip': {
                    props: [
                        'name',
                        'color',
                        'size',
                    ],
                    template: '<span class="label-chip-stub" :data-color="color" :data-size="size">{{ name }}</span>',
                },
                // Emits what the merchant can choose in the menu, for the given items.
                'sw-experience-studio-overview-label-menu': {
                    inheritAttrs: false,
                    props: [
                        'labels',
                        'items',
                    ],
                    emits: [
                        'assign',
                        'unassign',
                        'create',
                    ],
                    computed: {
                        layoutIds(): string[] {
                            return (this as unknown as { items: { id: string }[] }).items.map((selected) => selected.id);
                        },
                    },
                    template: `<div
                        class="label-menu-stub"
                        :data-labels="labels.map((label) => label.id).join(',')"
                        :data-layout-ids="layoutIds.join(',')"
                        :data-reference="$attrs.reference?.id"
                        :data-side-offset="$attrs['side-offset']"
                        :data-match-trigger-width="$attrs['match-trigger-width'] !== undefined"
                    >
                        <button class="assign-stub" @click="$emit('assign', 'autumn', layoutIds)"></button>
                        <button class="unassign-stub" @click="$emit('unassign', 'legal', layoutIds)"></button>
                        <button class="create-stub" @click="$emit('create', { name: 'Summer', color: 'pink' }, layoutIds)"></button>
                    </div>`,
                },
            },
        },
    });

    const click = async (selector: string): Promise<void> => {
        await wrapper.get(selector).trigger('click');
        await flushPromises();
    };

    return { wrapper, labelService, click };
}

/**
 * The labels of an item in the details of the Overview.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-overview-item-labels', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('shows the labels of the item in the order of all labels', async () => {
        const { wrapper } = await createWrapper({ item: item(['legal', 'autumn']), allowEdit: false });
        const chips = wrapper.findAll('.label-chip-stub');

        expect(chips.map((chip) => chip.text())).toEqual([
            'Autumn 2026',
            'Legal',
        ]);
        expect(chips.map((chip) => chip.attributes('data-color'))).toEqual([
            'orange',
            'teal',
        ]);
        expect(chips.map((chip) => chip.attributes('data-size'))).toEqual([
            'm',
            'm',
        ]);
        expect(wrapper.find(css('none')).exists()).toBe(false);
    });

    /**
     * The sign is for the eye, the word for a screen reader.
     * @characterization
     */
    it('shows the sign of no value for an item without labels to a user who cannot change them', async () => {
        const { wrapper } = await createWrapper({ item: item([]), allowEdit: false });
        const none = wrapper.get(css('none'));

        expect(none.get('[aria-hidden="true"]').text()).toBe('sw-experience-studio.overview.emptyValue.sign');
        expect(none.get('.visually-hidden').text()).toBe('sw-experience-studio.overview.emptyValue.text');
        expect(wrapper.find(css('add')).exists()).toBe(false);
        expect(wrapper.find('.label-menu-stub').exists()).toBe(false);
    });

    /** @characterization */
    it('offers the menu with all labels for the item to a user who can change it, below the given row', async () => {
        const anchorElement = document.createElement('div');
        anchorElement.id = 'labels-row';
        const { wrapper } = await createWrapper({ item: item([]), anchorElement });
        const menu = wrapper.get('.label-menu-stub');

        expect(wrapper.find(css('none')).exists()).toBe(false);
        expect(wrapper.get(css('add')).text()).toBe('global.default.add');
        expect(menu.attributes()).toMatchObject({
            'data-labels': 'autumn,legal',
            'data-layout-ids': 'imprint',
            'data-reference': 'labels-row',
            'data-side-offset': '4',
            'data-match-trigger-width': 'true',
        });
    });

    /** @characterization */
    it.each([
        {
            action: 'adds',
            button: '.assign-stub',
            change: { labelId: 'autumn', hasLabel: true, layoutIds: ['imprint'] },
        },
        {
            action: 'creates and adds',
            button: '.create-stub',
            change: { labelId: 'summer', hasLabel: true, layoutIds: ['imprint'] },
        },
        {
            action: 'removes',
            button: '.unassign-stub',
            change: { labelId: 'legal', hasLabel: false, layoutIds: ['imprint'] },
        },
    ])('$action a label and emits the change, then that the labels changed', async ({ button, change }) => {
        const { wrapper, click } = await createWrapper();

        await click(button);

        expect(wrapper.emitted('item-labels-changed')).toEqual([[change]]);
        expect(wrapper.emitted('changed')).toHaveLength(1);
        expect(wrapper.emitted('items-changed')).toBeUndefined();
        expect(wrapper.find(css('error')).exists()).toBe(false);
    });

    /** @characterization */
    it('sends the label the merchant chose or created to the server', async () => {
        const { labelService, click } = await createWrapper();

        await click('.assign-stub');
        await click('.create-stub');
        await click('.unassign-stub');

        expect(labelService.assign.mock.calls).toEqual([
            [{ layoutIds: ['imprint'], labelId: 'autumn' }],
            [{ layoutIds: ['imprint'], label: { name: 'Summer', color: 'pink' } }],
        ]);
        expect(labelService.unassign).toHaveBeenCalledWith('legal', ['imprint']);
    });

    /**
     * A different user deleted the item meanwhile, so the Overview loads its list again instead of the labels.
     * @characterization
     */
    it('emits the id of an item that does not exist any more instead of a change', async () => {
        const { wrapper, labelService, click } = await createWrapper();
        labelService.assign.mockResolvedValueOnce({
            label: { id: 'autumn', name: 'Autumn 2026', color: 'orange' },
            created: false,
            assigned: 0,
            notAssigned: 1,
            notAssignedLayoutIds: ['imprint'],
        });

        await click('.assign-stub');

        expect(wrapper.emitted('items-changed')).toEqual([[['imprint']]]);
        expect(wrapper.emitted('item-labels-changed')).toBeUndefined();
        expect(wrapper.emitted('changed')).toBeUndefined();
        expect(wrapper.find(css('error')).exists()).toBe(false);
    });

    /**
     * A different user may have deleted the label, so the Overview loads the labels again also after a failure.
     * @characterization
     */
    it('shows an error when the change fails, and hides it again with the next change', async () => {
        const { wrapper, labelService, click } = await createWrapper();
        labelService.assign.mockRejectedValueOnce(new Error('Server error'));

        await click('.assign-stub');

        const error = wrapper.get(css('error'));
        expect(error.text()).toBe('sw-experience-studio.overview.label.changeFailed');
        expect(error.attributes('role')).toBe('alert');
        expect(wrapper.emitted('item-labels-changed')).toBeUndefined();
        expect(wrapper.emitted('changed')).toHaveLength(1);

        await click('.unassign-stub');

        expect(wrapper.find(css('error')).exists()).toBe(false);
        expect(wrapper.emitted('changed')).toHaveLength(2);
    });
});
