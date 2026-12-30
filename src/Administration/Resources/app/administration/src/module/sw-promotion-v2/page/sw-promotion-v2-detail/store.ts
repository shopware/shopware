/**
 * @sw-package checkout
 */
const swPromotionDetailStore = Shopware.Store.register('swPromotionDetail', {
    state() {
        return {
            promotion: null,
            personaCustomerIdsAdd: null,
            personaCustomerIdsDelete: null,
            setGroupIdsDelete: [],
            isLoading: false,
        };
    },

    getters: {
        hasPendingSetGroupDeletions: (state) => state.setGroupIdsDelete.length > 0,
    },
});

/**
 * @private
 */
export default swPromotionDetailStore;

/**
 * @private
 */
export type SwPromotionDetailStore = ReturnType<typeof swPromotionDetailStore>;
