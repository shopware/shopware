/**
 * @sw-package discovery
 */
import 'src/module/sw-cms/mixin/sw-cms-state.mixin';

async function getBlockNames(cmsBlocks) {
    const component = await wrapTestComponent('sw-cms-sidebar', {
        sync: true,
    });

    return component.computed.cmsBlocksBySelectedBlockCategory
        .call({
            $t: (key) => key,
            cmsBlocks,
            currentBlockCategory: 'text',
        })
        .map((block) => block.name);
}

describe('module/sw-cms/component/sw-cms-sidebar/block-order', () => {
    const sessionStore = Shopware.Store.get('session');
    const previousLocale = sessionStore.currentLocale;

    afterEach(() => {
        sessionStore.currentLocale = previousLocale;
    });

    /**
     * The blocks of a category kept the registration order, which changed with every Administration build.
     * @regression
     * @see https://github.com/shopware/shopware/issues/16655
     */
    it('sorts the blocks of a category by their label', async () => {
        const names = await getBlockNames({
            zebra: { name: 'zebra', label: 'Zebra', category: 'text' },
            apple: { name: 'apple', label: 'Apple', category: 'text' },
            mango: { name: 'mango', label: 'Mango', category: 'text' },
        });

        expect(names).toStrictEqual([
            'apple',
            'mango',
            'zebra',
        ]);
    });

    it('sorts blocks with the same label by their technical name', async () => {
        const names = await getBlockNames({
            text_b: { name: 'text_b', label: 'Text', category: 'text' },
            text_a: { name: 'text_a', label: 'Text', category: 'text' },
        });

        expect(names).toStrictEqual([
            'text_a',
            'text_b',
        ]);
    });

    it('sorts the block labels by the Administration locale', async () => {
        sessionStore.currentLocale = 'sv-SE';

        const names = await getBlockNames({
            umlaut: { name: 'umlaut', label: 'Äpple', category: 'text' },
            zebra: { name: 'zebra', label: 'Zebra', category: 'text' },
        });

        expect(names).toStrictEqual([
            'zebra',
            'umlaut',
        ]);
    });
});
