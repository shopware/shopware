/**
 * Shared fixture and drag helpers of the tree node's drag-and-drop specs.
 *
 * @sw-package discovery
 */
import { mount, type DOMWrapper, type VueWrapper } from '@vue/test-utils';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import detailComponent from '../../../page/sw-experience-studio-detail';
import sidebarTreeNodeComponent from '../index';

const pageMethods = (detailComponent as unknown as { methods: Record<string, (...args: unknown[]) => unknown> }).methods;

/** The page's own rule for a move that changes nothing, applied to a layout holding only `rootElement`. */
function pageRuleForMovesWithoutEffect(rootElement: ContentElementNode) {
    return (payload: MovePayload): boolean =>
        pageMethods.isMoveWithoutEffect.call(
            { layout: { layout: [rootElement] }, resolveMoveTargetElements: pageMethods.resolveMoveTargetElements },
            payload,
        ) as boolean;
}

type MovePayload = {
    elementId: string;
    newParentElementId: string | null;
    newSlotName: string | null;
    newIndex: number | null;
};

type ElementType = {
    label: string;
    slots: Array<{ name: string }>;
    properties?: Record<string, Record<string, unknown>>;
    previewProperty?: string;
};

/** @private @sw-package discovery */
export const ELEMENT_TYPES: Record<string, ElementType> = {
    'Sw:Section': { label: 'Section', slots: [{ name: 'header' }, { name: 'main' }] },
    'Sw:Box': { label: 'Box', slots: [{ name: 'content' }] },
    'Sw:Wide': {
        label: 'Wide',
        slots: [
            'a',
            'b',
            'c',
            'd',
            'e',
        ].map((name) => ({ name })),
    },
    'Sw:Text': {
        label: 'Text',
        slots: [],
        properties: { text: { type: 'string', translatable: false, adminUI: { component: 'text-editor' } } },
        previewProperty: 'text',
    },
};

/** @private @sw-package discovery */
export const DRAG_START_DELAY_MS = 250;
/** @private @sw-package discovery */
export const DRAG_HOVER_EXPAND_DELAY_MS = 700;

const NODE_NAME = 'sw-experience-studio-sidebar-tree-node';
/** @private @sw-package discovery */
export const ROW = '.sw-experience-studio-sidebar-tree-node__element';
const TOGGLE = '.sw-experience-studio-sidebar-tree-node__toggle';
/** @private @sw-package discovery */
export const SLOT_ROW = '.sw-experience-studio-sidebar-tree-node__slot-header';
/** @private @sw-package discovery */
export const SLIM_DROP_ZONE = '.sw-experience-studio-sidebar-tree-node__slot-drop-target';
/** @private @sw-package discovery */
export const BLOCKED_ICON = '.sw-experience-studio-sidebar-tree-node__drop-blocked-icon';
/** @private @sw-package discovery */
export const TREE_DRAG_ACTIVE = 'is--tree-drag-active';
/** @private @sw-package discovery */
export const TOOLTIP_DELAY_MS = 300;

function element(id: string, component: string, slots?: Record<string, ContentElementNode[]>): ContentElementNode {
    return { id, component, slots } as ContentElementNode;
}

/**
 * section "Landing" (root, so expanded)
 *   header: [heading, named "Winter sale" by its content]
 *   main: [box (content: [text]), wide (five empty slots), emptyBox (content: [])]
 *
 * Box, wide and emptyBox start collapsed as nested elements.
 *
 * @private @sw-package discovery
 */
export function mountSection(validateMoveTarget: (payload: MovePayload) => boolean = () => true) {
    const section = {
        ...element('section', 'Sw:Section', {
            header: [
                {
                    ...element('heading', 'Sw:Text'),
                    properties: { text: '<p>Winter sale</p>' },
                } as ContentElementNode,
            ],
            main: [
                element('box', 'Sw:Box', { content: [element('text', 'Sw:Text')] }),
                element('wide', 'Sw:Wide'),
                element('emptyBox', 'Sw:Box'),
            ],
        }),
        properties: { name: 'Landing' },
    } as ContentElementNode;

    // Real draggable and droppable directives; mt-tooltip looks its trigger up in the document.
    return mount(sidebarTreeNodeComponent, {
        attachTo: document.body,
        props: {
            element: section,
            allowDragAndDrop: true,
            validateMoveTarget,
            isMoveWithoutEffect: pageRuleForMovesWithoutEffect(section),
        },
        global: {
            provide: { acl: { can: () => true } },
            mocks: { $t: (key: string) => key, $te: () => false },
            stubs: { 'mt-icon': true },
        },
    });
}

/** @private @sw-package discovery */
export type TreeWrapper = ReturnType<typeof mountSection>;

/** @private @sw-package discovery */
export function nodeOf(wrapper: TreeWrapper, elementId: string): VueWrapper {
    const node = wrapper
        .findAllComponents({ name: NODE_NAME })
        .find((candidate) => (candidate.props('element') as ContentElementNode).id === elementId);

    if (!node) {
        throw new Error(`No tree node renders ${elementId}`);
    }

    return node as VueWrapper;
}

/** @private @sw-package discovery */
export function rowOf(wrapper: TreeWrapper, elementId: string) {
    return nodeOf(wrapper, elementId).get(ROW);
}

/** @private @sw-package discovery */
export function slotRow(wrapper: TreeWrapper, slotName: string) {
    const row = wrapper.findAll(SLOT_ROW).find((candidate) => candidate.text() === slotName);

    if (!row) {
        throw new Error(`No slot row for ${slotName}`);
    }

    return row;
}

/** @private @sw-package discovery */
export async function toggle(wrapper: TreeWrapper, elementId: string): Promise<void> {
    await rowOf(wrapper, elementId).get(TOGGLE).trigger('click');
}

/** @private @sw-package discovery */
export function isWideExpanded(wrapper: TreeWrapper): boolean {
    return wrapper.findAll(SLOT_ROW).some((row) => row.text() === 'a');
}

/** @private @sw-package discovery */
export async function startDragging(wrapper: TreeWrapper, elementId: string): Promise<void> {
    await rowOf(wrapper, elementId).trigger('mousedown', { buttons: 1, clientX: 50, clientY: 20 });
    jest.advanceTimersByTime(DRAG_START_DELAY_MS);
    await flushPromises();
}

/** @private @sw-package discovery */
export function dragPreview(): HTMLElement {
    const preview = document.body.querySelector<HTMLElement>(':scope > .is--drag-element');

    if (!preview) {
        throw new Error('No drag preview');
    }

    return preview;
}

/** @private @sw-package discovery */
export function isTooltipOpen(trigger: Pick<DOMWrapper<Element>, 'attributes'>): boolean {
    const tooltip = document.getElementById(trigger.attributes('aria-describedby') ?? '');

    return tooltip?.parentElement?.style.display !== 'none';
}

/** @private @sw-package discovery */
export async function drop(): Promise<void> {
    document.dispatchEvent(new MouseEvent('mouseup'));
    await flushPromises();
}

/** @private @sw-package discovery */
export async function waitForHoverExpand(milliseconds = DRAG_HOVER_EXPAND_DELAY_MS): Promise<void> {
    jest.advanceTimersByTime(milliseconds);
    await flushPromises();
}
