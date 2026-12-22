/**
 * @sw-package checkout
 */
import {
    displayedPromotion,
    growlNotifications,
    holdNextResponse,
    openPromotion,
    promotionOnServer,
    promotionView,
    publish,
    removeSetGroup,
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
        const releaseResponses = holdNextResponse();

        await wrapper.find('.sw-promotion-v2-detail__save-action').trigger('click');
        await publish('upsert');
        await releaseResponses();

        expect(growlNotifications()).toEqual([]);
    });

    /** @characterization */
    it('should wait for the initial load, then reload the promotion once', async () => {
        const { clientMock } = testGlobals.repositoryFactoryMock;
        const releaseResponse = holdNextResponse();
        const { wrapper } = await openPromotion();
        promotionOnServer({ name: 'Winter sale' });
        clientMock.resetHistory();

        await publish('upsert');
        await releaseResponse();

        expect(wrapper.find('h2').text()).toBe('Winter sale');
        expect(clientMock.history.post).toHaveLength(1);
    });

    /** @characterization */
    it('should wait for a language switch load, then reload the promotion once', async () => {
        const { clientMock } = testGlobals.repositoryFactoryMock;
        const { wrapper } = await openPromotion();
        const releaseResponse = holdNextResponse();
        await wrapper.find('sw-language-switch').trigger('on-change');
        await flushPromises();
        promotionOnServer({ name: 'Winter sale' });
        clientMock.resetHistory();

        await publish('upsert');
        await releaseResponse();

        expect(wrapper.find('h2').text()).toBe('Winter sale');
        expect(clientMock.history.post).toHaveLength(1);
    });

    /** @characterization */
    it('should disable saving while it reloads the promotion', async () => {
        const { wrapper } = await openPromotion();
        const releaseResponses = holdNextResponse();

        await publish('upsert');
        const disabledWhileReloading = wrapper.find('.sw-promotion-v2-detail__save-action').attributes('disabled');
        await releaseResponses();

        expect(disabledWhileReloading).toBe('true');
    });

    /** @characterization */
    it('should show the latest promotion when an app changes it again during a reload', async () => {
        const { wrapper } = await openPromotion();
        const releaseResponses = holdNextResponse();
        promotionOnServer({ name: 'Winter sale' });
        await publish('upsert');

        promotionOnServer({ name: 'Autumn sale' });
        await publish('upsert');
        await releaseResponses();

        expect(wrapper.find('h2').text()).toBe('Autumn sale');
    });

    /** @characterization */
    it('should save none of the edits that the merchant discarded with Reload', async () => {
        const { clientMock } = testGlobals.repositoryFactoryMock;
        promotionOnServer({ name: 'Summer sale', code: 'SUMMER', useCodes: true });
        const { wrapper } = await openPromotion();
        // What the general tab does when the merchant switches from the fixed code to individual codes
        displayedPromotion(wrapper).useIndividualCodes = true;
        wrapper.getComponent(promotionView).vm.$emit('clean-up-codes', false, true);
        removeSetGroup();
        await publish('upsert');

        growlNotifications()[0].actions?.[0].method?.();
        await flushPromises();
        clientMock.resetHistory();
        await wrapper.find('.sw-promotion-v2-detail__save-action').trigger('click');
        await flushPromises();

        expect(wrapper.find('.sw-promotion-v2-detail__change-modal').exists()).toBe(false);
        expect([...clientMock.history.patch, ...clientMock.history.delete]).toEqual([]);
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
