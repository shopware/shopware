import { mount, type DOMWrapper } from '@vue/test-utils';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import sidebarTreeNodeComponent, { type SlotAddBlocker, type SlotAddBlockerResolver } from './index';

type ComponentFunctions = Record<string, (...args: unknown[]) => unknown>;

const SNIPPETS: Record<string, string> = {
    'slots.header.title': 'Header',
    'slots.header.description': 'Shown above the content.',
    'slots.header.description-with-markup': 'Shown "above" & more',
    'sw-privileges.tooltip.warning': 'You have insufficient permissions.',
    'sw-experience-studio.detail.sidebarTree.addElement': 'Add element',
    'sw-experience-studio.detail.sidebarTree.addElementNoTypeAvailable': 'No element type available.',
};

function $te(key: string): boolean {
    return key in SNIPPETS;
}

function $t(key: string, params?: Record<string, unknown>, plural?: number): string {
    if (key === 'sw-experience-studio.detail.sidebarTree.addElementSlotFull') {
        return `Holds ${String(params?.count)} (plural ${String(plural)})`;
    }

    if (key === 'sw-experience-studio.detail.sidebarTree.addElementToSlot') {
        return `Add element to ${String(params?.slot)}`;
    }

    return SNIPPETS[key] ?? key;
}

/**
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932
 * @seeException Decided in this pull request: type names and technical slot names did not tell the rows apart,
 * so slots show a translatable title, elements their own content, and the type moves to the icon.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node slot rows', () => {
    const computed = (sidebarTreeNodeComponent as unknown as { computed: ComponentFunctions }).computed;
    const methods = (sidebarTreeNodeComponent as unknown as { methods: ComponentFunctions }).methods;

    function slotEntriesOf(definedSlots: Array<Record<string, unknown>>, storedSlots: Record<string, ContentElementNode[]>) {
        return computed.slotEntries.call({
            contentElement: { id: 'parent', component: 'Sw:Test', slots: storedSlots },
            elementTypeStore: { getByName: () => ({ slots: definedSlots }) },
            resolveAddBlockedReason: (slotName: string) => (slotName === 'full' ? 'Full' : null),
            $te,
            $t,
        }) as Array<{ name: string; title: string; description: string; addBlockedReason: string | null }>;
    }

    /** @behavior */
    it('titles a slot by its snippet, then its title, then its technical name', () => {
        const entries = slotEntriesOf(
            [
                { name: 'header', titleSnippet: 'slots.header.title', title: 'Top' },
                { name: 'footer', titleSnippet: 'slots.missing.title', title: 'Bottom' },
                { name: 'aside' },
            ],
            { unknown: [] },
        );

        expect(entries.map((entry) => [entry.name, entry.title])).toEqual([
            ['header', 'Header'],
            ['footer', 'Bottom'],
            ['aside', 'aside'],
            ['unknown', 'unknown'],
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468932
     */
    it('describes a slot by its description snippet, then its authored description', () => {
        const entries = slotEntriesOf(
            [
                { name: 'header', descriptionSnippet: 'slots.header.description', description: 'Authored header' },
                { name: 'footer', descriptionSnippet: 'slots.missing.description', description: 'Authored footer' },
                { name: 'aside', description: 'Authored aside' },
                { name: 'blank', descriptionSnippet: 'slots.missing.description', description: '' },
            ],
            { unknown: [] },
        );

        expect(entries.map((entry) => entry.description)).toEqual([
            'Shown above the content.',
            'Authored footer',
            'Authored aside',
            '',
            '',
        ]);
    });

    /** @characterization */
    it('carries the add blocking reason of each slot', () => {
        const entries = slotEntriesOf([{ name: 'full' }, { name: 'open' }], {});

        expect(entries.map((entry) => entry.addBlockedReason)).toEqual([
            'Full',
            null,
        ]);
    });

    /** @characterization */
    it.each([
        [
            'one defined slot that holds an element',
            [{ name: 'content' }],
            { content: [{ id: 'child', component: 'Sw:Text' }] },
            'content',
        ],
        [
            'one defined slot that is empty',
            [{ name: 'content' }],
            {},
            null,
        ],
        [
            'one filled stored slot the type does not define',
            [],
            { legacy: [{ id: 'child', component: 'Sw:Text' }] },
            'legacy',
        ],
        [
            'one empty stored slot the type does not define',
            [],
            { legacy: [] },
            null,
        ],
        [
            'a defined slot and a second, undefined stored slot',
            [{ name: 'content' }],
            { legacy: [] },
            null,
        ],
        [
            'two defined slots',
            [{ name: 'content' }, { name: 'aside' }],
            {},
            null,
        ],
    ])('omits the slot row only for exactly one filled slot entry: %s', (_label, definedSlots, storedSlots, expected) => {
        const slotEntries = slotEntriesOf(definedSlots, storedSlots as Record<string, ContentElementNode[]>);
        const singleSlot = computed.singleSlot.call({ slotEntries, pendingMoveCount: () => 0 }) as { name: string } | null;

        expect(singleSlot?.name ?? null).toBe(expected);
    });

    describe('add blocking reason', () => {
        function reasonFor(allowEdit: boolean, getSlotAddBlocker: (() => SlotAddBlocker | null) | undefined) {
            return methods.resolveAddBlockedReason.call(
                { allowEdit, getSlotAddBlocker, contentElement: { id: 'parent' }, $t },
                'content',
            );
        }

        /** @characterization */
        it('names the missing permission before asking the page', () => {
            const getSlotAddBlocker = jest.fn().mockReturnValue({ reason: 'no-type-available' });

            expect(reasonFor(false, getSlotAddBlocker)).toBe('You have insufficient permissions.');
            expect(getSlotAddBlocker).not.toHaveBeenCalled();
        });

        /** @characterization */
        it('names the element limit of a full slot with a pluralised count', () => {
            const getSlotAddBlocker = jest.fn().mockReturnValue({ reason: 'slot-full', maxElements: 3 });

            expect(reasonFor(true, getSlotAddBlocker)).toBe('Holds 3 (plural 3)');
            expect(getSlotAddBlocker).toHaveBeenCalledWith({ id: 'parent' }, 'content');
        });

        /** @characterization */
        it('names a slot into which no registered type can be inserted', () => {
            expect(reasonFor(true, () => ({ reason: 'no-type-available' }))).toBe('No element type available.');
        });

        /** @characterization */
        it.each([
            ['the page allows adding', () => null],
            ['no page rules are given', undefined],
        ])('allows adding when %s', (_label, getSlotAddBlocker) => {
            expect(reasonFor(true, getSlotAddBlocker)).toBeNull();
        });
    });

    describe('tooltip content', () => {
        const slot = {
            name: 'header',
            title: 'Header <top>',
            description: 'Shown "above"',
            elements: [],
            addBlockedReason: null,
        };
        const titleHtml =
            '<strong class="sw-experience-studio-sidebar-tree-node__tooltip-title">Header &lt;top&gt;</strong>';

        function slotTitleContent(truncatedSlotTitles: Record<string, boolean>, entry: Record<string, unknown>) {
            return methods.slotTitleTooltipContent.call(
                { truncatedSlotTitles, slotTitleHtml: methods.slotTitleHtml },
                entry,
            );
        }

        /** @characterization */
        it.each([
            [
                'the description of a slot title that fits',
                {},
                slot,
                'Shown &quot;above&quot;',
            ],
            [
                'nothing for a slot title that fits and has no description',
                {},
                { ...slot, description: '' },
                '',
            ],
            [
                'the full title of a truncated slot title above its description',
                { header: true },
                slot,
                `${titleHtml}<br>Shown &quot;above&quot;`,
            ],
            [
                'only the full title of a truncated slot title without description',
                { header: true },
                { ...slot, description: '' },
                titleHtml,
            ],
        ])('shows %s', (_label, truncatedSlotTitles, entry, expected) => {
            expect(slotTitleContent(truncatedSlotTitles, entry)).toBe(expected);
        });

        /** @characterization */
        it.each([
            [
                'the blocking reason instead of the description',
                { ...slot, addBlockedReason: 'Full' },
                `${titleHtml}<br>Full`,
            ],
            ['the description', slot, `${titleHtml}<br>Shown &quot;above&quot;`],
            ['only the title without description', { ...slot, description: '' }, titleHtml],
        ])('names the slot on its add button, followed by %s', (_label, entry, expected) => {
            expect(methods.slotAddTooltipContent.call({ slotTitleHtml: methods.slotTitleHtml }, entry)).toBe(expected);
        });

        /** @characterization */
        it.each([
            ['the blocking reason', { ...slot, addBlockedReason: 'Full' }, 'Full'],
            ['the description', slot, 'Shown &quot;above&quot;'],
            ['nothing without description', { ...slot, description: '' }, ''],
            ['nothing without a single slot', null, ''],
        ])('shows %s on the add button of the element row', (_label, singleSlot, expected) => {
            expect(computed.elementAddTooltipContent.call({ elementRowAddSlot: singleSlot })).toBe(expected);
        });

        /** @characterization */
        it('shows the full element name only while it is truncated', () => {
            expect(computed.nameTooltipContent.call({ label: 'A & B', isNameTruncated: true })).toBe('A &amp; B');
            expect(computed.nameTooltipContent.call({ label: 'A & B', isNameTruncated: false })).toBe('');
        });
    });

    describe('truncation', () => {
        function hoverEvent(scrollWidth: number, clientWidth: number): PointerEvent {
            return { currentTarget: { scrollWidth, clientWidth } } as unknown as PointerEvent;
        }

        /** @characterization */
        it('measures the element name when the pointer enters it', () => {
            const vm = { isNameTruncated: false, isTextTruncated: methods.isTextTruncated };

            methods.onNamePointerEnter.call(vm, hoverEvent(120, 80));
            expect(vm.isNameTruncated).toBe(true);

            methods.onNamePointerEnter.call(vm, hoverEvent(80, 80));
            expect(vm.isNameTruncated).toBe(false);
        });

        /** @characterization */
        it('measures each slot title separately', () => {
            const vm = { truncatedSlotTitles: {} as Record<string, boolean>, isTextTruncated: methods.isTextTruncated };

            methods.onSlotTitlePointerEnter.call(vm, 'header', hoverEvent(120, 80));
            methods.onSlotTitlePointerEnter.call(vm, 'footer', hoverEvent(40, 80));

            expect(vm.truncatedSlotTitles).toEqual({ header: true, footer: false });
        });
    });

    /** @characterization */
    it('does not open the picker from a blocked add button', () => {
        const $emit = jest.fn();

        methods.onAddElement.call(
            { $emit, contentElement: { id: 'parent' } },
            { name: 'content', addBlockedReason: 'Full' },
            { currentTarget: document.createElement('button') } as unknown as MouseEvent,
        );

        expect($emit).not.toHaveBeenCalled();
    });

    describe('rendering', () => {
        let getStore: jest.SpyInstance;
        let wrapper: ReturnType<typeof mountNode> | null = null;
        const dropPayloads = new WeakMap<Element, unknown>();

        afterEach(() => {
            wrapper?.unmount();
            wrapper = null;
            getStore.mockRestore();
        });

        function mountNode(
            definedSlots: Array<Record<string, unknown>>,
            storedSlots: Record<string, ContentElementNode[]>,
            getSlotAddBlocker?: SlotAddBlockerResolver,
            properties: Record<string, unknown> = {},
        ) {
            getStore = jest.spyOn(Shopware.Store, 'get').mockReturnValue({
                getByName: (name: string) => (name === 'Sw:Test' ? { label: 'Test', slots: definedSlots } : null),
            } as never);

            // mt-tooltip looks its trigger up in the document once mounted.
            return mount(sidebarTreeNodeComponent, {
                attachTo: document.body,
                props: {
                    element: { id: 'parent', component: 'Sw:Test', slots: storedSlots, properties } as never,
                    getSlotAddBlocker,
                },
                global: {
                    provide: { acl: { can: () => true } },
                    mocks: { $t, $te },
                    directives: {
                        draggable: {},
                        droppable: {
                            mounted(element: Element, binding: { value: { data: unknown } }) {
                                dropPayloads.set(element, binding.value.data);
                            },
                        },
                    },
                    stubs: { 'mt-icon': true, 'sw-experience-studio-sidebar-tree-node': true },
                },
            });
        }

        function tooltipOf(trigger: Pick<DOMWrapper<Element>, 'attributes'>): HTMLElement | null {
            const tooltipId = trigger.attributes('aria-describedby');

            return tooltipId ? (document.getElementById(tooltipId)?.querySelector('.mt-tooltip__content') ?? null) : null;
        }

        const elementAddButton =
            '.sw-experience-studio-sidebar-tree-node__element .sw-experience-studio-sidebar-tree-node__add';

        /** @characterization */
        it('puts the add button of the only slot on the element row and keeps its drop target', async () => {
            wrapper = mountNode([{ name: 'content' }], { content: [{ id: 'child', component: 'Sw:Text' }] });
            const addButton = wrapper.get(elementAddButton);
            const dropTargets = wrapper.findAll('.sw-experience-studio-sidebar-tree-node__slot-drop-target');

            expect(wrapper.find('.sw-experience-studio-sidebar-tree-node__slot-header').exists()).toBe(false);
            expect(wrapper.get('.sw-experience-studio-sidebar-tree-node__children').classes()).toContain('is--single-slot');
            expect(dropTargets.map((target) => dropPayloads.get(target.element))).toEqual([
                { newParentElementId: 'parent', newSlotName: 'content', newIndex: null },
            ]);
            expect(addButton.attributes('aria-label')).toBe('Add element to Test');
            expect(addButton.attributes('aria-disabled')).toBeUndefined();
            expect(tooltipOf(addButton)).toBeNull();

            await addButton.trigger('click');

            expect(wrapper.emitted('add-element')?.[0]?.[0]).toMatchObject({
                parentElementId: 'parent',
                slotName: 'content',
            });
            expect(wrapper.emitted('select-element')).toBeUndefined();
        });

        /** @characterization */
        it('explains a blocked add button on the element row and keeps it from adding', async () => {
            wrapper = mountNode(
                [{ name: 'content' }],
                { content: [{ id: 'child', component: 'Sw:Text' }] } as never,
                () => ({
                    reason: 'slot-full',
                    maxElements: 1,
                }),
            );
            const addButton = wrapper.get(elementAddButton);

            expect(addButton.attributes('aria-disabled')).toBe('true');
            expect(addButton.attributes('disabled')).toBeUndefined();
            expect(tooltipOf(addButton)?.textContent).toBe('Holds 1 (plural 1)');

            await addButton.trigger('click');

            expect(wrapper.emitted('add-element')).toBeUndefined();
        });

        /** @characterization */
        it('selects the element on Enter only when the row itself has focus', async () => {
            wrapper = mountNode([{ name: 'content' }], { content: [{ id: 'child', component: 'Sw:Text' }] } as never);

            await wrapper.get(elementAddButton).trigger('keydown', { key: 'Enter' });
            await wrapper.get('.sw-experience-studio-sidebar-tree-node__toggle').trigger('keydown', { key: 'Enter' });

            expect(wrapper.emitted('select-element')).toBeUndefined();

            await wrapper.get('.sw-experience-studio-sidebar-tree-node__element').trigger('keydown', { key: 'Enter' });

            expect(wrapper.emitted('select-element')).toEqual([['parent']]);
        });

        /** @characterization */
        it('lists a row per slot when a stored slot comes on top of the defined one', () => {
            wrapper = mountNode(
                [{ name: 'header', title: 'Header <top>', descriptionSnippet: 'slots.header.description-with-markup' }],
                { header: [{ id: 'child', component: 'Sw:Text' }], legacy: [] },
                (_parent, slotName) => (slotName === 'legacy' ? { reason: 'slot-full', maxElements: 1 } : null),
            );
            const titles = wrapper.findAll('.sw-experience-studio-sidebar-tree-node__slot-title');
            const addButtons = wrapper.findAll('.sw-experience-studio-sidebar-tree-node__slot-header button');
            const slotRows = wrapper.findAll('.sw-experience-studio-sidebar-tree-node__slot-header');

            expect(wrapper.find(elementAddButton).exists()).toBe(false);
            expect(titles.map((title) => title.text())).toEqual(['Header <top>', 'legacy']);
            expect(titles.map((title) => title.classes('is--filled'))).toEqual([true, false]);
            expect(titles.map((title) => tooltipOf(title)?.textContent ?? null)).toEqual([
                'Shown "above" & more',
                null,
            ]);
            expect(addButtons.map((button) => button.attributes('aria-label'))).toEqual([
                'Add element to Header <top>',
                'Add element to legacy',
            ]);
            expect(addButtons.map((button) => button.attributes('aria-disabled'))).toEqual([undefined, 'true']);
            expect(addButtons.map((button) => button.attributes('disabled'))).toEqual([undefined, undefined]);
            expect(addButtons.map((button) => tooltipOf(button)?.textContent)).toEqual([
                'Header <top>Shown "above" & more',
                'legacyHolds 1 (plural 1)',
            ]);
            expect(
                tooltipOf(addButtons[0])?.querySelector('strong.sw-experience-studio-sidebar-tree-node__tooltip-title')
                    ?.textContent,
            ).toBe('Header <top>');
            expect(slotRows.map((row) => dropPayloads.get(row.element))).toEqual([
                { newParentElementId: 'parent', newSlotName: 'header', newIndex: null },
                { newParentElementId: 'parent', newSlotName: 'legacy', newIndex: null },
            ]);
            expect(wrapper.find('.sw-experience-studio-sidebar-tree-node__slot-drop-target').exists()).toBe(false);
        });

        /**
         * @behavior
         * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468932
         */
        it('escapes the authored description of a slot without description snippet', () => {
            const description = 'Use <b>one</b> image & text';
            wrapper = mountNode([{ name: 'header', title: 'Header', description }, { name: 'footer' }], {});
            const slotTitle = wrapper.get('.sw-experience-studio-sidebar-tree-node__slot-title');
            const addButton = wrapper.get('.sw-experience-studio-sidebar-tree-node__slot-header button');

            expect(tooltipOf(slotTitle)?.textContent).toBe(description);
            expect(tooltipOf(addButton)?.textContent).toBe(`Header${description}`);
            expect(tooltipOf(addButton)?.querySelector('b')).toBeNull();
        });

        /** @characterization */
        it('shows the full name in a tooltip only once the name is truncated, never as native title', async () => {
            wrapper = mountNode([], {}, undefined, { name: 'Teaser' });
            const name = () => wrapper!.get('.sw-experience-studio-sidebar-tree-node__name');

            expect(tooltipOf(name())).toBeNull();

            Object.defineProperty(name().element, 'scrollWidth', { value: 200 });
            await name().trigger('pointerenter');

            expect(tooltipOf(name())?.textContent).toBe('Teaser');
            expect(wrapper.find('.sw-experience-studio-sidebar-tree-node__element [title]').exists()).toBe(false);
        });

        /** @behavior */
        it('names the type on the type icon, also on a row that already reads as its type', () => {
            wrapper = mountNode([], {});
            const typeIcon = wrapper.get('.sw-experience-studio-sidebar-tree-node__type-icon-box');

            expect(wrapper.get('.sw-experience-studio-sidebar-tree-node__name').text()).toBe('Test');
            expect(tooltipOf(typeIcon)?.textContent).toBe('Test');
            expect(wrapper.find('.sw-experience-studio-sidebar-tree-node__element [title]').exists()).toBe(false);
        });
    });
});
