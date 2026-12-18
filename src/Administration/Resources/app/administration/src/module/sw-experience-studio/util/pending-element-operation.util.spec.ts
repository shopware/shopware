import { countPendingMovesInto, type PendingElementOperation } from './pending-element-operation.util';

function moveTo(parentElementId: string | null, slotName: string | null, index: number | null): PendingElementOperation {
    return { elementId: 'moved', operation: 'move', target: { parentElementId, slotName, index } };
}

describe('module/sw-experience-studio/util/pending-element-operation.util', () => {
    const operations: PendingElementOperation[] = [
        { elementId: 'copied', operation: 'duplicate' },
        moveTo('box', 'content', 1),
        moveTo('box', 'content', 1),
        moveTo('box', 'content', null),
        moveTo('box', 'content', 7),
        moveTo('box', 'aside', 0),
        moveTo(null, null, 0),
    ];

    /** @characterization */
    it.each([
        [
            'before the targeted index',
            'box',
            'content',
            1,
            2,
        ],
        [
            'before an index no move targets',
            'box',
            'content',
            0,
            0,
        ],
        [
            'at the end, with moves aimed past the last element',
            'box',
            'content',
            null,
            2,
        ],
        [
            'in another slot of the parent',
            'box',
            'aside',
            0,
            1,
        ],
        [
            'at the end of a slot nothing is appended to',
            'box',
            'aside',
            null,
            0,
        ],
        [
            'in the root list',
            null,
            null,
            0,
            1,
        ],
        [
            'in another parent',
            'other',
            'content',
            1,
            0,
        ],
    ])('counts the moves %s', (_label, parentElementId, slotName, index, expected) => {
        expect(countPendingMovesInto(operations, { parentElementId, slotName, siblingCount: 3 }, index)).toBe(expected);
    });
});
