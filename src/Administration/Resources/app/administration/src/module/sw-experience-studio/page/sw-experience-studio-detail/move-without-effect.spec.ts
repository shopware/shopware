import detailComponent from './index';

/**
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932
 * @seeException Decided in this pull request: a drop that leaves the element where it is changes nothing,
 * so the page tells the tree which targets leave the element in place, and the tree sends no move for them.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-detail move without effect', () => {
    const methods = (detailComponent as unknown as { methods: Record<string, (...args: unknown[]) => unknown> }).methods;

    // root: [first, parent (main: [a, b, c], side: []), last]
    const layout = [
        { id: 'first', component: 'Sw:Content:Text' },
        {
            id: 'parent',
            component: 'Sw:Layout:Container',
            slots: {
                main: [
                    { id: 'a', component: 'Sw:Content:Text' },
                    { id: 'b', component: 'Sw:Content:Text' },
                    { id: 'c', component: 'Sw:Content:Text' },
                ],
                side: [],
            },
        },
        { id: 'last', component: 'Sw:Content:Text' },
    ];

    function isMoveWithoutEffect(
        elementId: string,
        newParentElementId: string | null,
        newSlotName: string | null,
        newIndex: number | null,
        vm: Record<string, unknown> = { layout: { layout } },
    ): unknown {
        return methods.isMoveWithoutEffect.call(
            { resolveMoveTargetElements: methods.resolveMoveTargetElements, ...vm },
            { elementId, newParentElementId, newSlotName, newIndex },
        );
    }

    /** @behavior */
    it.each([
        [
            'before itself',
            'b',
            'parent',
            'main',
            1,
            true,
        ],
        [
            'before its next sibling',
            'b',
            'parent',
            'main',
            2,
            true,
        ],
        [
            'before its previous sibling',
            'b',
            'parent',
            'main',
            0,
            false,
        ],
        [
            'two places further down',
            'a',
            'parent',
            'main',
            2,
            false,
        ],
        [
            'to the end of its slot while it is last',
            'c',
            'parent',
            'main',
            null,
            true,
        ],
        [
            'to the end of its slot while another element is last',
            'b',
            'parent',
            'main',
            null,
            false,
        ],
        [
            'to the same index of another slot',
            'b',
            'parent',
            'side',
            1,
            false,
        ],
        [
            'to the end of another slot',
            'c',
            'parent',
            'side',
            null,
            false,
        ],
        [
            'to the end of the root level while it is the last root element',
            'last',
            null,
            null,
            null,
            true,
        ],
        [
            'to the end of the root level from further up',
            'first',
            null,
            null,
            null,
            false,
        ],
        [
            'to the root level from inside a slot',
            'c',
            null,
            null,
            2,
            false,
        ],
        [
            'before itself on the root level',
            'parent',
            null,
            null,
            1,
            true,
        ],
        [
            'into a parent that does not exist',
            'b',
            'missing',
            'main',
            1,
            false,
        ],
    ])('tells a move %s apart', (_label, elementId, parentId, slotName, index, expected) => {
        expect(isMoveWithoutEffect(elementId, parentId, slotName, index)).toBe(expected);
    });

    /** @characterization */
    it('knows no such move for an unknown element or without a layout', () => {
        expect(isMoveWithoutEffect('unknown', null, null, null)).toBe(false);
        expect(isMoveWithoutEffect('last', null, null, null, { layout: null })).toBe(false);
    });
});
