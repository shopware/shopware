import type { ContentElementContextConsumer, ContentElementNode } from 'src/core/service/content-element.types';
import type {
    ContentSystemElementTypeProperty,
    ContentSystemElementTypeSlot,
    ContentSystemElementTypeSpecification,
} from 'src/core/service/api/content-system-element-type.api.service';
import { detachesItemBindings, findSlotItemSource, hasItemBinding } from '../element-mapping.util';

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
    'Sw:Product:Listing': {
        properties: {},
        slots: [
            slot('pagination'),
            slot('product-card', 'product'),
        ],
    },
    'Sw:Review:List': { properties: {}, slots: [slot('review', 'review')] },
    'Sw:Grid:Container': { properties: {}, slots: [slot('content')] },
    'Sw:Content:Text': {
        properties: {
            content: { inlineMappable: true } as ContentSystemElementTypeProperty,
            note: {} as ContentSystemElementTypeProperty,
        },
        slots: [],
    },
};

const getElementType = (component: string) => (types[component] ?? null) as ContentSystemElementTypeSpecification | null;

function element(
    id: string,
    component: string,
    slots: Record<string, ContentElementNode[]> = {},
    extra: Partial<ContentElementNode> = {},
): ContentElementNode {
    return { id, component, slots, ...extra };
}

function mapping(scope: ContentElementContextConsumer['scope']): Record<string, ContentElementContextConsumer> {
    return {
        content: {
            type: 'single',
            required: false,
            scope,
            source: { type: 'root', id: 'product', path: 'product.name' },
        },
    };
}

const itemMapped = (id: string) => element(id, 'Sw:Content:Text', {}, { acceptsContext: mapping('item') });
const itemTokened = (id: string) =>
    element(id, 'Sw:Content:Text', {}, { properties: { content: '<p>{{ map:item@product.name }}</p>' } });
const unbound = (id: string) => element(id, 'Sw:Content:Text', {}, { properties: { content: '<p>Static</p>' } });

describe('hasItemBinding', () => {
    it.each([
        { name: 'an item-scoped mapping', node: itemMapped('a'), expected: true },
        { name: 'an item token', node: itemTokened('a'), expected: true },
        {
            name: 'an item token in one language of a translatable text',
            node: element(
                'a',
                'Sw:Content:Text',
                {},
                { properties: { content: { de: 'Fest', en: '{{map:item@product.name}}' } } },
            ),
            expected: true,
        },
        {
            name: 'a root-scoped mapping',
            node: element('a', 'Sw:Content:Text', {}, { acceptsContext: mapping('root') }),
            expected: false,
        },
        {
            name: 'context wiring without a mapping source',
            node: element(
                'a',
                'Sw:Content:Text',
                {},
                { acceptsContext: { content: { type: 'single', required: false, scope: 'item' } } },
            ),
            expected: false,
        },
        {
            name: 'a root token',
            node: element('a', 'Sw:Content:Text', {}, { properties: { content: '{{map:product.name}}' } }),
            expected: false,
        },
        {
            name: 'an item token in a property that is not inline-mappable',
            node: element('a', 'Sw:Content:Text', {}, { properties: { note: '{{map:item@product.name}}' } }),
            expected: false,
        },
        {
            name: 'an item token in an undeclared property',
            node: element('a', 'Sw:Content:Text', {}, { properties: { other: '{{map:item@product.name}}' } }),
            expected: false,
        },
        {
            name: 'a non-text value',
            node: element('a', 'Sw:Content:Text', {}, { properties: { content: 42 } }),
            expected: false,
        },
        {
            name: 'an item token text of an unknown element type',
            node: element('a', 'Sw:Unknown', {}, { properties: { content: '{{map:item@product.name}}' } }),
            expected: false,
        },
        { name: 'static text', node: unbound('a'), expected: false },
    ])('is $expected for $name', ({ node, expected }) => {
        expect(hasItemBinding(node, getElementType)).toBe(expected);
    });
});

describe('detachesItemBindings', () => {
    it.each([
        { name: 'within the same item source', current: 'product', target: 'product', expected: false },
        { name: 'out of the repeated slot', current: 'product', target: null, expected: true },
        { name: 'into a slot repeating other items', current: 'product', target: 'review', expected: true },
        { name: 'from outside any repeated slot', current: null, target: 'review', expected: false },
    ])('for an item mapping moved $name is $expected', ({ current, target, expected }) => {
        expect(detachesItemBindings(itemMapped('a'), current, target, getElementType)).toBe(expected);
    });

    it('blocks an item token moved out of the repeated slot', () => {
        expect(detachesItemBindings(itemTokened('a'), 'product', null, getElementType)).toBe(true);
    });

    it('allows a subtree without item bindings to leave the repeated slot', () => {
        const grid = element('grid', 'Sw:Grid:Container', { content: [unbound('a'), unbound('b')] });

        expect(detachesItemBindings(grid, 'product', null, getElementType)).toBe(false);
    });

    it('blocks a subtree whose nested element carries an item binding', () => {
        const grid = element('grid', 'Sw:Grid:Container', { content: [unbound('a'), itemTokened('b')] });

        expect(detachesItemBindings(grid, 'product', null, getElementType)).toBe(true);
    });

    it('lets a repeated slot inside the moved subtree keep offering its own items', () => {
        const reviews = element('reviews', 'Sw:Review:List', { review: [itemMapped('review-text')] });

        expect(detachesItemBindings(reviews, 'product', null, getElementType)).toBe(false);
    });

    it('treats a slot of an unknown element type as rendered once', () => {
        const unknown = element('unknown', 'Sw:Unknown', { content: [itemMapped('a')] });

        expect(detachesItemBindings(unknown, 'product', 'review', getElementType)).toBe(true);
    });
});

describe('findSlotItemSource', () => {
    const layout = [
        element('listing', 'Sw:Product:Listing', {
            pagination: [],
            'product-card': [element('grid', 'Sw:Grid:Container', { content: [] })],
        }),
    ];
    const [listing] = layout;
    const grid = listing.slots!['product-card'][0];

    it.each([
        { name: 'the layout root', parent: null, slotName: null, expected: null },
        { name: 'a repeated slot', parent: listing, slotName: 'product-card', expected: 'product' },
        { name: 'a slot rendered once', parent: listing, slotName: 'pagination', expected: null },
        { name: 'a slot inside a repeated slot', parent: grid, slotName: 'content', expected: 'product' },
        {
            name: 'a slot of an unknown element type',
            parent: element('x', 'Sw:Unknown'),
            slotName: 'content',
            expected: null,
        },
    ])('names $expected for $name', ({ parent, slotName, expected }) => {
        expect(findSlotItemSource(layout, parent, slotName, getElementType)).toBe(expected);
    });
});
