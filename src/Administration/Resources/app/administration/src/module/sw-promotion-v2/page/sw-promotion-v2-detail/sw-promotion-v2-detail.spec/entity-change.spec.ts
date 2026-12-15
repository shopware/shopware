/**
 * @sw-package checkout
 */
import { growlNotifications, openPromotion, promotionOnServer, publish, testGlobals } from './fixtures';

describe('src/module/sw-promotion-v2/page/sw-promotion-v2-detail/entity-change', () => {
    beforeEach(() => {
        testGlobals.activeAclRoles = [];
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
    it('should open the promotion listing with a notification when an app deletes the promotion', async () => {
        const { router } = await openPromotion();

        await publish('delete');

        expect(router.currentRoute.value.name).toBe('sw.promotion.v2.index');
        expect(growlNotifications()).toEqual([
            expect.objectContaining({ title: 'global.entity-change.titleDeletedByAnApp' }),
        ]);
    });
});
