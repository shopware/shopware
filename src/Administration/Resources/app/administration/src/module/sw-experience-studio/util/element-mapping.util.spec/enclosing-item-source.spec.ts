import type { ContentElementNode } from 'src/core/service/content-element.types';
import type {
    ContentSystemElementTypeSlot,
    ContentSystemElementTypeSpecification,
} from 'src/core/service/api/content-system-element-type.api.service';
import { findEnclosingItemSource } from '../element-mapping.util';

function slot(name: string, itemSource: string | null = null): ContentSystemElementTypeSlot {
    return {
        name,
        maxElements: null,
        allowList: [],
        description: '',
        repeat: itemSource === null ? null : { over: 'entries', as: itemSource },
    };
}

const types: Record<string, Pick<ContentSystemElementTypeSpecification, 'slots'>> = {
    'Sw:Product:Listing': {
        slots: [
            slot('pagination'),
            slot('product-card', 'product'),
        ],
    },
    'Sw:Review:List': { slots: [slot('review', 'review')] },
    'Sw:Grid:Container': { slots: [slot('content')] },
};

const getElementType = (component: string) => (types[component] ?? null) as ContentSystemElementTypeSpecification | null;

function element(id: string, component: string, slots: Record<string, ContentElementNode[]> = {}): ContentElementNode {
    return { id, component, slots };
}

describe('findEnclosingItemSource', () => {
    const layout = [
        element('page-text', 'Sw:Content:Text'),
        element('listing', 'Sw:Product:Listing', {
            pagination: [element('pagination-text', 'Sw:Content:Text')],
            'product-card': [
                element('grid', 'Sw:Grid:Container', {
                    content: [
                        element('card-image', 'Sw:Media:Image'),
                        element('reviews', 'Sw:Review:List', {
                            review: [element('review-text', 'Sw:Content:Text')],
                        }),
                    ],
                }),
            ],
        }),
    ];

    it.each([
        { elementId: 'grid', expected: 'product' },
        { elementId: 'card-image', expected: 'product' },
        { elementId: 'reviews', expected: 'product' },
        { elementId: 'review-text', expected: 'review' },
        { elementId: 'pagination-text', expected: null },
        { elementId: 'listing', expected: null },
        { elementId: 'page-text', expected: null },
        { elementId: 'missing', expected: null },
    ])('names $expected as the item source of $elementId, the closest repeated slot winning', ({ elementId, expected }) => {
        expect(findEnclosingItemSource(layout, elementId, getElementType)).toBe(expected);
    });

    it('treats a slot of an unknown element type as rendered once', () => {
        const unknown = [element('unknown', 'Sw:Unknown', { 'product-card': [element('child', 'Sw:Content:Text')] })];

        expect(findEnclosingItemSource(unknown, 'child', getElementType)).toBeNull();
    });
});
