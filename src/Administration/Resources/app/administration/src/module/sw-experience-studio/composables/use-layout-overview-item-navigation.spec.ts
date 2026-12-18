/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { defineComponent, h, ref } from 'vue';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import useLayoutOverviewItemNavigation from './use-layout-overview-item-navigation';
import type { UseLayoutOverviewItemNavigationReturn } from './use-layout-overview-item-navigation';

function item(overrides: Partial<ContentSystemLayoutOverviewItem>): ContentSystemLayoutOverviewItem {
    return {
        id: (overrides.name ?? 'layout').toLowerCase().replace(/\s+/g, '-'),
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

const HOME = item({ name: 'Home' });
const SALE = item({ name: 'Sale' });
const SPRING = item({ name: 'Spring' });
const ITEMS = [HOME, SALE, SPRING];

let wrapper: VueWrapper | null = null;
let elementOutside: HTMLElement | null = null;

/** A list with an element for each item, as the grid and the table render it. */
function mountList({ hasSelection = false } = {}) {
    const onSelect = jest.fn();
    const onOpen = jest.fn();
    const onCloseDetails = jest.fn();
    let navigation!: UseLayoutOverviewItemNavigationReturn;

    wrapper = mount(
        defineComponent({
            setup() {
                const root = ref<HTMLElement | null>(null);
                navigation = useLayoutOverviewItemNavigation({
                    items: () => ITEMS,
                    hasSelection: () => hasSelection,
                    root,
                    onSelect,
                    onOpen,
                    onCloseDetails,
                });

                return () =>
                    h(
                        'ul',
                        { ref: root },
                        ITEMS.map((entry) => h('li', { key: entry.id, 'data-item-id': entry.id, tabindex: 0 }, entry.name)),
                    );
            },
        }),
        { attachTo: document.body },
    );

    return { navigation, onSelect, onOpen, onCloseDetails };
}

function keydown(key: string, modifiers: Partial<Pick<KeyboardEventInit, 'ctrlKey' | 'metaKey'>> = {}): KeyboardEvent {
    return new KeyboardEvent('keydown', { key, cancelable: true, ...modifiers });
}

function focusedItemId(): string | undefined {
    return (document.activeElement as HTMLElement | null)?.dataset.itemId;
}

describe('module/sw-experience-studio/composables/use-layout-overview-item-navigation', () => {
    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        elementOutside?.remove();
        elementOutside = null;
    });

    /**
     * Enter or Space on an item triggers a click without a count, and the focus moves to the details then.
     * @characterization
     */
    it('selects an item and moves the focus to its details for a click of the keyboard', () => {
        const { navigation, onSelect } = mountList();

        navigation.onItemClick(new MouseEvent('click', { detail: 0 }), SALE);

        expect(onSelect).toHaveBeenCalledWith(SALE, true);
    });

    /** @characterization */
    it('selects an item and keeps the focus on it for a click of the mouse', () => {
        const { navigation, onSelect } = mountList();

        navigation.onItemClick(new MouseEvent('click', { detail: 1 }), SALE);

        expect(onSelect).toHaveBeenCalledWith(SALE, false);
    });

    /** @characterization */
    it.each([
        ['Ctrl', { ctrlKey: true }],
        ['Cmd', { metaKey: true }],
    ])('opens the item with %s and Enter', (_modifier, modifiers) => {
        const { navigation, onOpen, onSelect } = mountList();
        const event = keydown('Enter', modifiers);

        navigation.onItemKeydown(event, SALE);

        expect(onOpen).toHaveBeenCalledWith(SALE);
        expect(onSelect).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(true);
    });

    /**
     * Enter alone is left to the click that it triggers.
     * @characterization
     */
    it('does nothing for Enter without Ctrl or Cmd', () => {
        const { navigation, onOpen, onSelect } = mountList();
        const event = keydown('Enter');

        navigation.onItemKeydown(event, SALE);

        expect(onOpen).not.toHaveBeenCalled();
        expect(onSelect).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    /** @characterization */
    it('closes the details with Escape while an item is selected', () => {
        const { navigation, onCloseDetails } = mountList({ hasSelection: true });
        const event = keydown('Escape');

        navigation.onItemKeydown(event, SALE);

        expect(onCloseDetails).toHaveBeenCalledTimes(1);
        expect(event.defaultPrevented).toBe(true);
    });

    /**
     * Without open details, Escape is left to the rest of the Administration.
     * @characterization
     */
    it('leaves Escape alone while no item is selected', () => {
        const { navigation, onCloseDetails } = mountList();
        const event = keydown('Escape');

        navigation.onItemKeydown(event, SALE);

        expect(onCloseDetails).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    /** @characterization */
    it.each([
        ['ArrowDown', SPRING],
        ['ArrowRight', SPRING],
        ['ArrowUp', HOME],
        ['ArrowLeft', HOME],
    ])('selects and focuses the neighbouring item with %s', (key, next) => {
        const { navigation, onSelect } = mountList();
        const event = keydown(key);

        navigation.onItemKeydown(event, SALE);

        expect(onSelect).toHaveBeenCalledWith(next, false);
        expect(focusedItemId()).toBe(next.id);
        expect(event.defaultPrevented).toBe(true);
    });

    /** @characterization */
    it('stays on the first and on the last item', () => {
        const { navigation, onSelect } = mountList();
        const up = keydown('ArrowUp');
        const down = keydown('ArrowDown');

        navigation.onItemKeydown(up, HOME);
        navigation.onItemKeydown(down, SPRING);

        expect(onSelect).not.toHaveBeenCalled();
        expect(up.defaultPrevented).toBe(false);
        expect(down.defaultPrevented).toBe(false);
    });

    /** @characterization */
    it('ignores other keys', () => {
        const { navigation, onSelect, onOpen, onCloseDetails } = mountList({ hasSelection: true });
        const event = keydown('a');

        navigation.onItemKeydown(event, SALE);

        expect(onSelect).not.toHaveBeenCalled();
        expect(onOpen).not.toHaveBeenCalled();
        expect(onCloseDetails).not.toHaveBeenCalled();
        expect(event.defaultPrevented).toBe(false);
    });

    /**
     * Another list on the page, like the grid next to the table, can have an element for the same item.
     * @characterization
     */
    it('focuses the element of the item inside its own list', () => {
        elementOutside = document.createElement('div');
        elementOutside.dataset.itemId = SALE.id;
        elementOutside.tabIndex = 0;
        document.body.prepend(elementOutside);
        const { navigation } = mountList();

        navigation.focusItem(SALE.id);

        expect(document.activeElement).not.toBe(elementOutside);
        expect(document.activeElement?.closest('ul')).not.toBeNull();
        expect(focusedItemId()).toBe(SALE.id);
    });

    /** @characterization */
    it('focuses nothing for an item that the list does not have', () => {
        const { navigation } = mountList();

        navigation.focusItem('summer');

        expect(document.activeElement).toBe(document.body);
    });
});
