/**
 * @sw-package checkout
 */
import {
    displayedPromotion,
    growlNotifications,
    holdResponses,
    openPromotion,
    promotionOnServer,
    publish,
    removeSetGroup,
    serverAcceptsSaves,
    testGlobals,
} from './fixtures';

type Promotion = EntitySchema.Entity<'promotion'>;

describe('src/module/sw-promotion-v2/page/sw-promotion-v2-detail/unsaved-changes', () => {
    beforeEach(() => {
        testGlobals.activeAclRoles = ['promotion.editor'];
        Shopware.Store.get('notification').growlNotifications = {};
        Shopware.Store.get('swPromotionDetail').setGroupIdsDelete = [];
        promotionOnServer({ name: 'Summer sale' });
    });

    /** @characterization */
    it.each([
        ['an edit', (promotion: Promotion) => Object.assign(promotion, { name: 'Autumn sale' })],
        [
            'an added discount',
            ({ discounts }: Promotion) =>
                discounts!.add(
                    Shopware.Service('repositoryFactory').create('promotion_discount', discounts!.source).create(),
                ),
        ],
        ['a removed set group', removeSetGroup],
    ])('should offer a reload instead of reloading after %s', async (_, edit) => {
        const { wrapper } = await openPromotion();
        edit(displayedPromotion(wrapper));
        promotionOnServer({ name: 'Winter sale' });

        await publish('upsert');

        expect(wrapper.find('h2').text()).not.toBe('Winter sale');
        expect(growlNotifications()).toEqual([
            expect.objectContaining({
                title: 'global.entity-change.titleChangedByAnApp',
                actions: [expect.objectContaining({ label: 'global.entity-change.buttonReload' })],
            }),
        ]);
    });

    /** @characterization */
    it('should reload when an app changes the promotion while it is loading', async () => {
        const releaseResponses = holdResponses();
        const { wrapper } = await openPromotion();
        promotionOnServer({ name: 'Winter sale' });

        await publish('upsert');
        await releaseResponses();

        expect(wrapper.find('h2').text()).toBe('Winter sale');
    });

    /** @characterization */
    it('should reload after a language switch discarded the edits', async () => {
        const { wrapper } = await openPromotion();
        displayedPromotion(wrapper).name = 'Autumn sale';
        removeSetGroup();
        await wrapper.find('sw-language-switch').trigger('on-change');
        await flushPromises();
        promotionOnServer({ name: 'Winter sale' });

        await publish('upsert');

        expect(wrapper.find('h2').text()).toBe('Winter sale');
    });

    /** @characterization */
    it('should reload after the edits are saved', async () => {
        serverAcceptsSaves();
        const { wrapper } = await openPromotion();
        displayedPromotion(wrapper).name = 'Autumn sale';
        removeSetGroup();
        await wrapper.find('.sw-promotion-v2-detail__save-action').trigger('click');
        await flushPromises();
        promotionOnServer({ name: 'Winter sale' });

        await publish('upsert');

        expect(wrapper.find('h2').text()).toBe('Winter sale');
    });
});
