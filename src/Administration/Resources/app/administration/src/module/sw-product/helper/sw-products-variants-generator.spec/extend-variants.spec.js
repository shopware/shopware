/**
 * @sw-package inventory
 */

import VariantsGenerator from 'src/module/sw-product/helper/sw-products-variants-generator';

const RED = 'color-red';
const BLUE = 'color-blue';
const SMALL = 'size-small';
const LARGE = 'size-large';
const COTTON = 'material-cotton';

const GROUPS = { [RED]: 'color', [BLUE]: 'color', [SMALL]: 'size', [LARGE]: 'size', [COTTON]: 'material' };

function generateQueues({ selected, existing, variantRestrictions = null, isAddOnly = false }) {
    Shopware.Service('syncService').httpClient.get = () => Promise.resolve({ data: existing });

    const generator = new VariantsGenerator();
    const queues = new Promise((resolve) => {
        generator.once('queues', resolve);
    });

    generator.generateVariants(
        [],
        {
            id: 'parent-id',
            productNumber: 'SW1',
            price: [],
            variantRestrictions,
            configuratorSettings: selected.map((id) => ({ option: { id, groupId: GROUPS[id] }, price: null })),
        },
        isAddOnly,
    );

    return queues;
}

function optionIds(queue) {
    return queue.map(({ options }) => options.map(({ id }) => id).sort());
}

/**
 * Adding a new property recreated all existing variants and lost their individual data.
 * @regression
 * @see https://github.com/shopware/shopware/issues/16252
 */
describe('src/module/sw-product/helper/sw-products-variants-generator extend existing variants', () => {
    beforeAll(() => {
        Shopware.Service().register('syncService', () => ({ httpClient: {}, getBasicHeaders: () => ({}) }));
    });

    /** @regression */
    it('should keep existing variants and create only the missing combinations when a property is added', async () => {
        const queues = await generateQueues({
            selected: [
                RED,
                BLUE,
                SMALL,
                LARGE,
            ],
            existing: {
                'red-id': { options: [RED], productNumber: 'SW1.1' },
                'blue-id': { options: [BLUE], productNumber: 'SW1.2' },
            },
        });

        expect(queues.deleteQueue).toEqual([]);
        expect(queues.extendQueue).toEqual([
            { id: 'red-id', options: [{ id: RED }, { id: SMALL }] },
            { id: 'blue-id', options: [{ id: BLUE }, { id: SMALL }] },
        ]);
        expect(optionIds(queues.createQueue)).toEqual([
            [RED, LARGE],
            [BLUE, LARGE],
        ]);
        expect(queues.createQueue.map(({ productNumber }) => productNumber)).toEqual(['SW1.3', 'SW1.4']);
    });

    /** @regression */
    it('should extend a variant with one option per property when several properties are added', async () => {
        const queues = await generateQueues({
            selected: [RED, SMALL, COTTON],
            existing: { 'red-id': { options: [RED], productNumber: 'SW1.1' } },
        });

        expect(optionIds(queues.extendQueue)).toEqual([[RED, COTTON, SMALL]]);
        expect(queues.createQueue).toEqual([]);
        expect(queues.deleteQueue).toEqual([]);
    });

    /** @characterization */
    it('should delete variants whose option was deselected while a property is added', async () => {
        const queues = await generateQueues({
            selected: [RED, SMALL],
            existing: {
                'red-id': { options: [RED], productNumber: 'SW1.1' },
                'blue-id': { options: [BLUE], productNumber: 'SW1.2' },
            },
        });

        expect(queues.deleteQueue).toEqual(['blue-id']);
        expect(queues.extendQueue).toEqual([{ id: 'red-id', options: [{ id: RED }, { id: SMALL }] }]);
    });

    /** @characterization */
    it('should not extend a variant to an excluded combination', async () => {
        const queues = await generateQueues({
            selected: [RED, SMALL, LARGE],
            existing: { 'red-id': { options: [RED], productNumber: 'SW1.1' } },
            variantRestrictions: [{ id: 'restriction', values: [{ options: [RED] }, { options: [SMALL] }] }],
        });

        expect(queues.deleteQueue).toEqual([]);
        expect(queues.extendQueue).toEqual([{ id: 'red-id', options: [{ id: RED }, { id: LARGE }] }]);
        expect(queues.createQueue).toEqual([]);
    });

    /** @characterization */
    it('should not extend a variant to a combination that already exists', async () => {
        const queues = await generateQueues({
            selected: [RED, SMALL, LARGE],
            existing: {
                'red-id': { options: [RED], productNumber: 'SW1.1' },
                'red-small-id': { options: [RED, SMALL], productNumber: 'SW1.2' },
            },
        });

        expect(queues.deleteQueue).toEqual([]);
        expect(queues.extendQueue).toEqual([{ id: 'red-id', options: [{ id: RED }, { id: LARGE }] }]);
        expect(queues.createQueue).toEqual([]);
    });

    /** @characterization */
    it('should prefer the variant with more matching options', async () => {
        const queues = await generateQueues({
            selected: [RED, SMALL, COTTON],
            existing: {
                'red-id': { options: [RED], productNumber: 'SW1.1' },
                'red-small-id': { options: [RED, SMALL], productNumber: 'SW1.2' },
            },
        });

        expect(queues.extendQueue).toEqual([
            { id: 'red-small-id', options: [{ id: RED }, { id: COTTON }, { id: SMALL }] },
        ]);
        expect(queues.deleteQueue).toEqual(['red-id']);
    });

    /** @characterization */
    it('should not extend variants when variants are only added', async () => {
        const queues = await generateQueues({
            selected: [RED, SMALL],
            existing: { 'red-id': { options: [RED], productNumber: 'SW1.1' } },
            isAddOnly: true,
        });

        expect(queues.extendQueue).toEqual([]);
        expect(queues.deleteQueue).toEqual([]);
        expect(optionIds(queues.createQueue)).toEqual([[RED, SMALL]]);
    });
});
