import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import {
    LAYOUT_LABEL_COLORS,
    applyItemLabelChange,
    findLabelByName,
    getNextLabelColor,
    getLabelSelectionState,
    getLabelsOfItem,
    isLayoutLabelColor,
    removeUnknownLabelIds,
    searchLabels,
} from './layout-overview-label.util';

const legal: ContentSystemLayoutLabel = { id: 'label-legal', name: 'Legal', color: 'grey', itemCount: 2 };
const autumn: ContentSystemLayoutLabel = { id: 'label-autumn', name: 'Autumn 2026', color: 'orange', itemCount: 1 };
const unused: ContentSystemLayoutLabel = { id: 'label-unused', name: 'Unused', color: 'teal', itemCount: 0 };
const labels = [
    autumn,
    legal,
    unused,
];
const imprint = { id: 'imprint', labelIds: ['label-legal'] };
const summerSale = {
    id: 'summer-sale',
    labelIds: [
        'label-legal',
        'label-autumn',
    ],
};
const community = { id: 'community', labelIds: [] };

/**
 * The labels of the Overview, see rules R12 and R16 of specs/content/experience-studio/layout-overview.md and rules
 * R13 to R15 of specs/content/experience-studio/layout-management.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/util/layout-overview-label.util', () => {
    /** @behavior */
    it('gives an item all of its labels in the order of the label list', () => {
        expect(getLabelsOfItem(labels, summerSale)).toEqual([
            autumn,
            legal,
        ]);
        expect(getLabelsOfItem(labels, imprint)).toEqual([legal]);
        expect(getLabelsOfItem(labels, community)).toEqual([]);
    });

    /** @characterization */
    it('gives an item no label that the list does not have any more, for example after a delete', () => {
        expect(getLabelsOfItem(labels, { id: 'imprint', labelIds: ['label-deleted', 'label-legal'] })).toEqual([legal]);
    });

    /** @behavior */
    it('adds a label to the changed items and removes it from them, without changing other items', () => {
        const added = { labelId: 'label-autumn', layoutIds: ['imprint', 'community'], hasLabel: true };
        const removed = { labelId: 'label-legal', layoutIds: ['summer-sale'], hasLabel: false };

        expect(applyItemLabelChange(imprint, added).labelIds).toEqual(['label-legal', 'label-autumn']);
        expect(applyItemLabelChange(community, added).labelIds).toEqual(['label-autumn']);
        expect(applyItemLabelChange(summerSale, added)).toBe(summerSale);
        expect(applyItemLabelChange(summerSale, removed).labelIds).toEqual(['label-autumn']);
        expect(applyItemLabelChange(imprint, removed)).toBe(imprint);
    });

    /** @characterization */
    it('does not add a label twice to an item that has it already', () => {
        const change = { labelId: 'label-legal', layoutIds: ['imprint'], hasLabel: true };

        expect(applyItemLabelChange(imprint, change).labelIds).toEqual(['label-legal']);
    });

    /**
     * Names that differ only in case or accents are different labels, as on the server.
     * @characterization
     */
    it('finds a label by its exact name, without regard to the spaces around it', () => {
        expect(findLabelByName(labels, '  Legal ')).toBe(legal);
        expect(findLabelByName(labels, 'legal')).toBeUndefined();
        expect(findLabelByName(labels, 'Légal')).toBeUndefined();
        expect(findLabelByName(labels, 'Leg')).toBeUndefined();
        expect(findLabelByName(labels, '  ')).toBeUndefined();
    });

    /** @characterization */
    it('searches the labels by a part of their name', () => {
        expect(searchLabels(labels, ' u')).toEqual([
            autumn,
            unused,
        ]);
        expect(searchLabels(labels, '')).toEqual(labels);
        expect(searchLabels(labels, 'winter')).toEqual([]);
    });

    /** @characterization */
    it('suggests the first colour that no label has, and never grey', () => {
        expect(getNextLabelColor([])).toBe('orange');
        expect(getNextLabelColor(labels)).toBe('amber');
        expect(getNextLabelColor(LAYOUT_LABEL_COLORS.map((color) => ({ color })))).toBe('teal');
    });

    /** @characterization */
    it('tells whether all, some or none of the selected items have a label', () => {
        expect(
            getLabelSelectionState(legal, [
                imprint,
                summerSale,
            ]),
        ).toBe('all');
        expect(
            getLabelSelectionState(autumn, [
                imprint,
                summerSale,
            ]),
        ).toBe('some');
        expect(getLabelSelectionState(unused, [imprint])).toBe('none');
        expect(getLabelSelectionState(legal, [community])).toBe('none');
        expect(getLabelSelectionState(legal, [])).toBe('none');
    });

    /** @behavior */
    it('removes a deleted label from a label filter', () => {
        expect(
            removeUnknownLabelIds(
                [
                    'label-legal',
                    'label-deleted',
                ],
                labels,
            ),
        ).toEqual(['label-legal']);
    });

    /** @characterization */
    it('knows the colours of the palette', () => {
        expect(LAYOUT_LABEL_COLORS).toEqual([
            'grey',
            'orange',
            'amber',
            'yellow',
            'green',
            'teal',
            'purple',
            'pink',
            'red',
        ]);
        expect(isLayoutLabelColor('teal')).toBe(true);
        expect(isLayoutLabelColor('blue')).toBe(false);
        expect(isLayoutLabelColor(undefined)).toBe(false);
    });
});
