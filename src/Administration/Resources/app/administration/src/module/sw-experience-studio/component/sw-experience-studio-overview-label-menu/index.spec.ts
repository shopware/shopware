import { mount } from '@vue/test-utils';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';

const COMPONENTS = {
    'sw-experience-studio-overview-label-menu': () =>
        import('src/module/sw-experience-studio/component/sw-experience-studio-overview-label-menu'),
    'sw-experience-studio-overview-label-chip': () =>
        import('src/module/sw-experience-studio/component/sw-experience-studio-overview-label-chip'),
};

/**
 * The module registers the components with the next change to its index file. Until then they have no entry in the
 * import map of `wrapTestComponent`, so the test registers them. It does so through `componentFactory`, because the
 * generator of that map reads each direct call of the register method in `src/`, also in a spec file.
 */
async function buildComponent(name: keyof typeof COMPONENTS) {
    const componentFactory = Shopware.Component;

    if (!componentFactory.getComponentRegistry().has(name)) {
        componentFactory.register(name, COMPONENTS[name]);
    }

    return componentFactory.build(name);
}

const legal: ContentSystemLayoutLabel = { id: 'label-legal', name: 'Legal', color: 'grey', itemCount: 2 };
const autumn: ContentSystemLayoutLabel = { id: 'label-autumn', name: 'Autumn 2026', color: 'orange', itemCount: 1 };
const summer: ContentSystemLayoutLabel = { id: 'label-summer', name: 'Summer', color: 'yellow', itemCount: 0 };

/** The labels of each item that the specs select. */
const LABEL_IDS_OF_ITEMS: Record<string, string[]> = {
    'colour-family': [
        'label-autumn',
        'label-legal',
    ],
    inspiration: ['label-legal'],
};

async function createWrapper(labels: ContentSystemLayoutLabel[], layoutIds: string[]) {
    const items = layoutIds.map((id) => ({ id, labelIds: LABEL_IDS_OF_ITEMS[id] ?? [] }));
    const wrapper = mount(await buildComponent('sw-experience-studio-overview-label-menu'), {
        props: { labels, items },
        attachTo: document.body,
        global: {
            stubs: {
                'sw-experience-studio-overview-label-chip': await buildComponent('sw-experience-studio-overview-label-chip'),
                'mt-action-menu': { template: '<div><slot /></div>' },
                'mt-action-menu-group': { template: '<div><slot /></div>' },
                'mt-action-menu-item': {
                    emits: ['select'],
                    template: '<button type="button" @click="$emit(\'select\', $event)"><slot /></button>',
                },
                'mt-search': {
                    props: ['modelValue', 'size', 'placeholder'],
                    emits: ['update:modelValue'],
                    template: '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)">',
                },
                'mt-icon': { props: ['name'], template: '<i :data-icon="name"></i>' },
                'mt-text': { template: '<p><slot /></p>' },
            },
        },
    });

    const css = (element: string) => `.sw-experience-studio-overview-label-menu__${element}`;
    const label = (id: string) => wrapper.get(`[data-label="${id}"]`);
    const shownLabels = () => wrapper.findAll(css('label')).map((item) => item.get(css('name')).text());
    const search = () => wrapper.get('input');
    const createItem = () => wrapper.find(css('create'));
    // The select of a menu item closes the menu unless its default is prevented.
    const selectKeepsMenuOpen = async (element: Element): Promise<boolean> => {
        const click = new MouseEvent('click', { bubbles: true, cancelable: true });

        element.dispatchEvent(click);
        await flushPromises();

        return click.defaultPrevented;
    };

    return { wrapper, css, label, shownLabels, search, createItem, selectKeepsMenuOpen };
}

/**
 * The label menu of the Overview, see rules R13 and R15 of specs/content/experience-studio/layout-management.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-overview-label-menu', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    /** @behavior */
    it('lists all labels with their colour and ticks the labels that the item has', async () => {
        const view = await createWrapper(
            [
                autumn,
                legal,
                summer,
            ],
            ['inspiration'],
        );

        expect(view.shownLabels()).toEqual([
            'Autumn 2026',
            'Legal',
            'Summer',
        ]);
        expect(view.label('label-legal').attributes('aria-checked')).toBe('true');
        expect(view.label('label-legal').find('[data-icon="regular-checkmark-xs"]').exists()).toBe(true);
        expect(view.label('label-autumn').attributes('aria-checked')).toBe('false');
        expect(view.label('label-autumn').find('[data-icon]').exists()).toBe(false);
        expect(view.label('label-autumn').get('.sw-experience-studio-overview-label-chip--dot').classes()).toContain(
            'is--orange',
        );
    });

    /** @behavior */
    it('adds a label to all selected items and stays open', async () => {
        const view = await createWrapper(
            [
                legal,
                summer,
            ],
            [
                'colour-family',
                'inspiration',
            ],
        );

        expect(await view.selectKeepsMenuOpen(view.label('label-summer').element)).toBe(true);

        expect(view.wrapper.emitted('assign')).toEqual([
            [
                'label-summer',
                [
                    'colour-family',
                    'inspiration',
                ],
            ],
        ]);
        expect(view.wrapper.emitted('unassign')).toBeUndefined();
    });

    /** @behavior */
    it('removes a label that all selected items have', async () => {
        const view = await createWrapper(
            [legal],
            [
                'colour-family',
                'inspiration',
            ],
        );

        expect(await view.selectKeepsMenuOpen(view.label('label-legal').element)).toBe(true);

        expect(view.wrapper.emitted('unassign')).toEqual([
            [
                'label-legal',
                [
                    'colour-family',
                    'inspiration',
                ],
            ],
        ]);
        expect(view.wrapper.emitted('assign')).toBeUndefined();
    });

    /** @characterization */
    it('marks a label that only some selected items have as mixed and adds it to all of them', async () => {
        const view = await createWrapper(
            [autumn],
            [
                'colour-family',
                'inspiration',
            ],
        );

        expect(view.label('label-autumn').attributes('aria-checked')).toBe('mixed');
        expect(view.label('label-autumn').find('[data-icon="regular-minus-xs"]').exists()).toBe(true);

        await view.label('label-autumn').trigger('click');

        expect(view.wrapper.emitted('assign')).toEqual([
            [
                'label-autumn',
                [
                    'colour-family',
                    'inspiration',
                ],
            ],
        ]);
    });

    /** @behavior */
    it('creates a label with a name that no label has, in a colour that no label has', async () => {
        const view = await createWrapper(
            [
                autumn,
                legal,
            ],
            ['summer-sale'],
        );

        expect(view.createItem().exists()).toBe(false);

        await view.search().setValue('  Summer ');

        expect(view.shownLabels()).toEqual([]);
        expect(view.createItem().text()).toContain('sw-experience-studio.overview.label.menu.create');
        expect(view.createItem().get('.sw-experience-studio-overview-label-chip').text()).toBe('Summer');
        expect(view.createItem().get('.sw-experience-studio-overview-label-chip').classes()).toContain('is--amber');

        expect(await view.selectKeepsMenuOpen(view.createItem().element)).toBe(true);

        expect(view.wrapper.emitted('create')).toEqual([
            [
                { name: 'Summer', color: 'amber' },
                ['summer-sale'],
            ],
        ]);
        expect(view.search().element.value).toBe('');
    });

    /** @characterization */
    it('creates the label with the Enter key', async () => {
        const view = await createWrapper([], ['summer-sale']);

        await view.search().setValue('Summer');
        await view.search().trigger('keydown', { key: 'Enter' });

        expect(view.wrapper.emitted('create')).toEqual([
            [
                { name: 'Summer', color: 'orange' },
                ['summer-sale'],
            ],
        ]);
    });

    /**
     * Names that differ only in case or accents are different labels, as on the server. The search still ignores case.
     * @characterization
     */
    it('offers a new label for a name that differs from a label only in case', async () => {
        const view = await createWrapper(
            [
                legal,
                summer,
            ],
            ['summer-sale'],
        );

        await view.search().setValue('summer');

        expect(view.shownLabels()).toEqual(['Summer']);
        expect(view.createItem().exists()).toBe(true);
    });

    /** @behavior */
    it('offers the label that has the name instead of a second label with this name', async () => {
        const view = await createWrapper(
            [
                legal,
                summer,
            ],
            ['summer-sale'],
        );

        await view.search().setValue(' Summer');

        expect(view.shownLabels()).toEqual(['Summer']);
        expect(view.createItem().exists()).toBe(false);

        await view.search().trigger('keydown', { key: 'Enter' });

        expect(view.wrapper.emitted('create')).toBeUndefined();
        expect(view.wrapper.emitted('assign')).toEqual([
            [
                'label-summer',
                ['summer-sale'],
            ],
        ]);
        expect(view.search().element.value).toBe('');
    });

    /** @characterization */
    it('searches the labels by a part of their name and still offers to create the term', async () => {
        const view = await createWrapper(
            [
                autumn,
                legal,
                summer,
            ],
            ['summer-sale'],
        );

        await view.search().setValue('um');

        expect(view.shownLabels()).toEqual([
            'Autumn 2026',
            'Summer',
        ]);
        expect(view.createItem().get('.sw-experience-studio-overview-label-chip').text()).toBe('um');
    });

    /** @characterization */
    it('does not offer to create a label with a name of more than 255 characters', async () => {
        const view = await createWrapper([legal], ['summer-sale']);

        await view.search().setValue('a'.repeat(256));

        expect(view.createItem().exists()).toBe(false);
        expect(view.wrapper.get(view.css('empty')).text()).toBe('sw-experience-studio.overview.label.menu.noResult');
    });

    /** @characterization */
    it('tells that no label exists yet', async () => {
        const view = await createWrapper([], ['summer-sale']);

        expect(view.wrapper.get(view.css('empty')).text()).toBe('sw-experience-studio.overview.label.menu.empty');
    });

    /** @characterization */
    it('changes nothing without a selected item', async () => {
        const view = await createWrapper([legal], []);

        await view.label('label-legal').trigger('click');
        await view.search().setValue('Summer');
        await view.search().trigger('keydown', { key: 'Enter' });

        expect(view.createItem().exists()).toBe(false);
        expect(view.wrapper.emitted()).not.toHaveProperty('assign');
        expect(view.wrapper.emitted()).not.toHaveProperty('unassign');
        expect(view.wrapper.emitted()).not.toHaveProperty('create');
    });

    /**
     * The arrow keys move from the search to the labels, so the merchant can tick a found label with only the keyboard.
     * @characterization
     */
    it('keeps the keys of the search away from the menu, except Escape and the arrow keys', async () => {
        const view = await createWrapper([legal], ['summer-sale']);
        const menu = view.wrapper.element as HTMLElement;
        const onKeydown = jest.fn();

        menu.addEventListener('keydown', onKeydown);

        await view.search().trigger('keydown', { key: 'l' });
        await view.search().trigger('keydown', { key: ' ' });
        expect(onKeydown).not.toHaveBeenCalled();

        await view.search().trigger('keydown', { key: 'Escape' });
        await view.search().trigger('keydown', { key: 'ArrowDown' });
        await view.search().trigger('keydown', { key: 'ArrowUp' });
        expect(onKeydown.mock.calls.map(([event]) => (event as KeyboardEvent).key)).toEqual([
            'Escape',
            'ArrowDown',
            'ArrowUp',
        ]);

        menu.removeEventListener('keydown', onKeydown);
    });

    /** @characterization */
    it('moves the focus to the search when the merchant types while a label has the focus', async () => {
        const view = await createWrapper([legal], ['summer-sale']);

        (view.label('label-legal').element as HTMLElement).focus();
        expect(document.activeElement).toBe(view.label('label-legal').element);

        await view.label('label-legal').trigger('keydown', { key: 'ArrowDown' });
        expect(document.activeElement).toBe(view.label('label-legal').element);

        await view.label('label-legal').trigger('keydown', { key: 's' });
        expect(document.activeElement).toBe(view.search().element);
    });
});
