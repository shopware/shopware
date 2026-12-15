/**
 * @sw-package checkout
 */
import { growlNotifications, openPromotion, promotionOnServer } from './fixtures';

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
});
