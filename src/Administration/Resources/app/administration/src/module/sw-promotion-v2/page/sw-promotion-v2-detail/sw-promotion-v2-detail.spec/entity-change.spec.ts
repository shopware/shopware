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
    serverAcceptsSaves,
    testGlobals,
} from './fixtures';

describe('src/module/sw-promotion-v2/page/sw-promotion-v2-detail/entity-change', () => {
    beforeEach(() => {
        testGlobals.activeAclRoles = ['promotion.editor'];
        Shopware.Store.get('notification').growlNotifications = {};
        promotionOnServer({ name: 'Summer sale' });
    });

    /** @characterization */
    it('should show the promotion as an app changed it', async () => {
        const { wrapper } = await openPromotion();
        promotionOnServer({ name: 'Winter sale' });

        await publish('upsert');

        expect(wrapper.find('h2').text()).toBe('Winter sale');
    });

    /** @characterization */
    it('should ignore an app change to another promotion', async () => {
        const { wrapper } = await openPromotion();
        promotionOnServer({ name: 'Winter sale' });

        await publish('upsert', ['otherPromotionId']);

        expect(wrapper.find('h2').text()).toBe('Summer sale');
    });

    /** @characterization */
    it('should wait for a running save instead of offering a reload for the edits it saves', async () => {
        serverAcceptsSaves();
        const { wrapper } = await openPromotion();
        displayedPromotion(wrapper).name = 'Autumn sale';
        const releaseResponses = holdResponses();

        await wrapper.find('.sw-promotion-v2-detail__save-action').trigger('click');
        await publish('upsert');
        await releaseResponses();

        expect(growlNotifications()).toEqual([]);
    });

    /** @characterization */
    it('should show the latest promotion when an app changes it again during a reload', async () => {
        const { wrapper } = await openPromotion();
        const releaseResponses = holdResponses();
        promotionOnServer({ name: 'Winter sale' });
        await publish('upsert');

        promotionOnServer({ name: 'Autumn sale' });
        await publish('upsert');
        await releaseResponses();

        expect(wrapper.find('h2').text()).toBe('Autumn sale');
    });

    /** @characterization */
    it('should open the promotion listing with a notification when an app deletes the promotion', async () => {
        const { router } = await openPromotion();

        await publish('delete');

        expect(router.currentRoute.value.name).toBe('sw.promotion.v2.index');
        expect(growlNotifications()).toEqual([
            expect.objectContaining({ title: 'global.entity-change.titleDeletedByAnApp' }),
        ]);
    });
});
