/**
 * @sw-package discovery
 */
import type { ContentElementNode } from 'src/core/service/content-element.types';
import type {
    ContentSystemElementTypeProperty,
    ContentSystemElementTypeSlot,
    ContentSystemElementTypeSpecification,
} from 'src/core/service/api/content-system-element-type.api.service';
import { sidebarTreeDragState } from '../../../util/sidebar-tree-drag-state.util';
import detailComponent from '../index';

const methods = (detailComponent as unknown as { methods: Record<string, (...args: unknown[]) => unknown> }).methods;
const BLOCKED_REASON = 'sw-experience-studio.detail.sidebarTree.itemBindingMoveBlocked';

function slot(name: string, itemSource: string | null = null): ContentSystemElementTypeSlot {
    return {
        name,
        maxElements: null,
        allowList: [],
        description: '',
        repeat: itemSource === null ? null : { over: 'entries', as: itemSource },
    };
}

const types: Record<string, Pick<ContentSystemElementTypeSpecification, 'slots' | 'properties'>> = {
    'Sw:Product:Listing': { properties: {}, slots: [slot('product-card', 'product')] },
    'Sw:Product:Slider': { properties: {}, slots: [slot('product-card', 'product')] },
    'Sw:Review:List': { properties: {}, slots: [slot('review', 'review')] },
    'Sw:Grid:Container': { properties: {}, slots: [slot('content')] },
    'Sw:Content:Text': {
        properties: { content: { inlineMappable: true } as ContentSystemElementTypeProperty },
        slots: [],
    },
};

function text(id: string, binding: 'mapping' | 'token' | null = null): ContentElementNode {
    if (binding === 'mapping') {
        return {
            id,
            component: 'Sw:Content:Text',
            acceptsContext: {
                content: {
                    type: 'single',
                    required: false,
                    scope: 'item',
                    source: { type: 'root', id: 'product', path: 'product.name' },
                },
            },
        };
    }

    return {
        id,
        component: 'Sw:Content:Text',
        properties: { content: binding === 'token' ? '{{map:item@product.name}}' : 'Static' },
    };
}

function createLayout(): ContentElementNode[] {
    return [
        { id: 'page-grid', component: 'Sw:Grid:Container', slots: { content: [text('page-text', 'mapping')] } },
        {
            id: 'listing',
            component: 'Sw:Product:Listing',
            slots: {
                'product-card': [
                    {
                        id: 'card-grid',
                        component: 'Sw:Grid:Container',
                        slots: { content: [text('item-mapped', 'mapping'), text('item-tokened', 'token')] },
                    },
                    {
                        id: 'static-grid',
                        component: 'Sw:Grid:Container',
                        slots: { content: [text('static-text')] },
                    },
                ],
            },
        },
        { id: 'slider', component: 'Sw:Product:Slider', slots: { 'product-card': [] } },
        { id: 'reviews', component: 'Sw:Review:List', slots: { review: [] } },
    ];
}

function validate(elementId: string, newParentElementId: string | null, newSlotName: string | null, canInsert = true) {
    const vm: Record<string, unknown> = {
        layout: { layout: createLayout() },
        elementTypeStore: {
            getByName: (component: string) => (types[component] ?? null) as ContentSystemElementTypeSpecification | null,
        },
        canInsertIntoSlot: () => canInsert,
    };
    vm.moveDetachesItemBindings = methods.moveDetachesItemBindings.bind(vm);

    return methods.validateMoveTarget.call(vm, { elementId, newParentElementId, newSlotName, newIndex: 0 });
}

describe('src/module/sw-experience-studio/page/sw-experience-studio-detail/item-binding-move', () => {
    beforeEach(() => {
        sidebarTreeDragState.dropBlockedReason = null;
    });

    it.each([
        { name: 'within the same repeated slot', elementId: 'item-mapped', parent: 'static-grid', slotName: 'content' },
        {
            name: 'into another slot repeating the same items',
            elementId: 'card-grid',
            parent: 'slider',
            slotName: 'product-card',
        },
        {
            name: 'a subtree without item bindings out of its repeated slot',
            elementId: 'static-grid',
            parent: 'page-grid',
            slotName: 'content',
        },
        { name: 'a subtree without item bindings to the root', elementId: 'static-text', parent: null, slotName: null },
        { name: 'an element whose item source is null', elementId: 'page-text', parent: 'card-grid', slotName: 'content' },
        { name: 'an element whose item source is null to the root', elementId: 'page-text', parent: null, slotName: null },
    ])('allows moving $name', ({ elementId, parent, slotName }) => {
        expect(validate(elementId, parent, slotName)).toBe(true);
        expect(sidebarTreeDragState.dropBlockedReason).toBeNull();
    });

    it.each([
        {
            name: 'an item mapping out of its repeated slot',
            elementId: 'item-mapped',
            parent: 'page-grid',
            slotName: 'content',
        },
        {
            name: 'an item token out of its repeated slot',
            elementId: 'item-tokened',
            parent: 'page-grid',
            slotName: 'content',
        },
        { name: 'an item mapping to the root', elementId: 'item-mapped', parent: null, slotName: null },
        { name: 'a subtree with item bindings to the root', elementId: 'card-grid', parent: null, slotName: null },
        {
            name: 'an item token into a slot repeating other items',
            elementId: 'item-tokened',
            parent: 'reviews',
            slotName: 'review',
        },
    ])('blocks moving $name and names the reason', ({ elementId, parent, slotName }) => {
        expect(validate(elementId, parent, slotName)).toBe(false);
        expect(sidebarTreeDragState.dropBlockedReason).toBe(BLOCKED_REASON);
    });

    it('leaves the reason unset when the allow list already rejects the target', () => {
        expect(validate('item-mapped', 'page-grid', 'content', false)).toBe(false);
        expect(sidebarTreeDragState.dropBlockedReason).toBeNull();
    });

    it('forgets the reason of the target validated before', () => {
        sidebarTreeDragState.dropBlockedReason = BLOCKED_REASON;

        expect(methods.validateMoveTarget.call({ layout: null }, { elementId: 'a', newParentElementId: null })).toBe(false);
        expect(sidebarTreeDragState.dropBlockedReason).toBeNull();
    });
});
