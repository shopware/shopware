/**
 * @sw-package checkout
 */
import { growlNotifications, openPromotion, promotionOnServer, publish } from './fixtures';

describe('src/module/sw-promotion-v2/page/sw-promotion-v2-detail/promotion-not-found', () => {
    beforeEach(() => {
        Shopware.Store.get('notification').growlNotifications = {};
        promotionOnServer(null);
    });

    /** @characterization */
    it('should tell the merchant that the promotion could not be found', async () => {
        await openPromotion();

        expect(growlNotifications()).toEqual([
            expect.objectContaining({ variant: 'error', message: 'sw-promotion-v2.detail.messagePromotionNotFound' }),
        ]);
    });

    /** @characterization */
    it('should open the promotion listing', async () => {
        const { router } = await openPromotion();

        expect(router.currentRoute.value.name).toBe('sw.promotion.v2.index');
    });

    /** @characterization */
    it('should load a promotion that an app reports after it was not found, and then its changes', async () => {
        const { wrapper } = await openPromotion();
        promotionOnServer({ name: 'Winter sale' });

        await publish('upsert');
        expect(wrapper.find('h2').text()).toBe('Winter sale');
        promotionOnServer({ name: 'Spring sale' });
        await publish('upsert');

        expect(wrapper.find('h2').text()).toBe('Spring sale');
    });
});
