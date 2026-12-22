/**
 * @sw-package inventory
 */

import { createWrapper, registerCmsPageStoreStub, setupProductDetailPage, silenceBaselinedPageDeprecations } from './setup';

describe('module/sw-product/page/sw-product-detail', () => {
    let wrapper;

    let restoreConsoleError;

    beforeAll(() => {
        restoreConsoleError = silenceBaselinedPageDeprecations();
        registerCmsPageStoreStub();
    });

    beforeEach(async () => {
        wrapper = await setupProductDetailPage();
    });

    afterEach(() => {
        if (wrapper) {
            wrapper.unmount();
        }
    });

    afterAll(() => {
        restoreConsoleError();
    });

    /* eslint-disable sw-test-rules/no-vm-access -- save, duplicate and the language switch are only reachable through the stubbed smart bar */
    describe('saving queued variant document updates', () => {
        const operation = { mediaId: 'media-id', title: 'Manual', changes: { title: 'Guide' } };
        let sync;

        beforeAll(() => {
            Shopware.Service().register('productDocumentVariantService', () => ({ sync: () => Promise.resolve([]) }));
        });

        beforeEach(async () => {
            wrapper.unmount();
            wrapper = await createWrapper(undefined, () => Promise.resolve({ id: 'product-id', variation: [] }));
            await flushPromises();
            wrapper.vm.createNotificationError = jest.fn();
            sync = jest.spyOn(Shopware.Service('productDocumentVariantService'), 'sync').mockResolvedValue([]);
            Shopware.Store.get('swProductDetail').documentVariantOperations = { 'document-id': operation };
            Shopware.Store.get('swProductDetail').product.prices = [];
        });

        it('sends the queued operations for the saved product in its language after the product save', async () => {
            await wrapper.vm.saveProduct();

            expect(sync).toHaveBeenCalledWith('product-id', [operation], false, wrapper.vm.productApiContext.languageId);
            expect(Shopware.Store.get('swProductDetail').documentVariantOperations).toEqual({});
        });

        it('sends the queued operations when the product itself has no changes', async () => {
            jest.spyOn(wrapper.vm.productRepository, 'hasChanges').mockReturnValue(false);

            const response = await wrapper.vm.saveProduct();

            expect(response).toBe('empty');
            expect(sync).toHaveBeenCalledWith('product-id', [operation], false, expect.anything());
            expect(Shopware.Store.get('swProductDetail').documentVariantOperations).toEqual({});
        });

        it('sends the operations to the saved product when another product is loaded before they are sent', async () => {
            const saveDocumentVariants = wrapper.vm.getDocumentVariantsSaver();
            Shopware.Store.get('swProductDetail').product = { id: 'other-product' };

            await saveDocumentVariants();

            expect(sync).toHaveBeenCalledWith('product-id', [operation], false, expect.anything());
        });

        it('keeps the queued operations and shows an error when the variant update fails', async () => {
            sync.mockRejectedValue(new Error('Request failed'));

            await wrapper.vm.getDocumentVariantsSaver()();

            expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
                message: 'sw-product.documentForm.errorSaveVariants',
            });
            expect(Shopware.Store.get('swProductDetail').documentVariantOperations).toEqual({ 'document-id': operation });
        });

        it('sends nothing when no operation is queued', async () => {
            Shopware.Store.get('swProductDetail').documentVariantOperations = {};

            await wrapper.vm.saveProduct();

            expect(sync).not.toHaveBeenCalled();
        });

        it('asks before a language switch while variant updates are queued', () => {
            jest.spyOn(wrapper.vm.productRepository, 'hasChanges').mockReturnValue(false);

            expect(wrapper.vm.abortOnLanguageChange()).toBe(true);

            Shopware.Store.get('swProductDetail').documentVariantOperations = {};

            expect(wrapper.vm.abortOnLanguageChange()).toBe(false);
        });

        /**
         * Variant document updates ran out of step with the product save.
         * @regression
         * @see https://github.com/shopware/shopware/pull/23269
         */
        describe('save and duplicate', () => {
            /**
             * Save & duplicate updated the variants' documents before the product was saved.
             * @regression
             */
            it('saves the product with the queued operations before it is duplicated', async () => {
                sync.mockImplementation(() => {
                    expect(wrapper.vm.cloning).toBe(false);
                    return Promise.resolve([]);
                });

                await wrapper.vm.onDuplicate();
                await flushPromises();

                expect(sync).toHaveBeenCalledWith('product-id', [operation], false, expect.anything());
                expect(wrapper.vm.cloning).toBe(true);
            });

            /**
             * Variant documents were updated even when the product save failed.
             * @regression
             */
            it('does not duplicate the product when its save fails', async () => {
                jest.spyOn(wrapper.vm.productRepository, 'hasChanges').mockReturnValue(true);
                jest.spyOn(wrapper.vm.syncRepository, 'save').mockRejectedValue(new Error('Save failed'));

                await wrapper.vm.onDuplicate();
                await flushPromises();

                expect(sync).not.toHaveBeenCalled();
                expect(wrapper.vm.cloning).toBe(false);
                expect(Shopware.Store.get('swProductDetail').documentVariantOperations).toEqual({
                    'document-id': operation,
                });
            });
        });

        it('duplicates the product right away when no operation is queued', () => {
            Shopware.Store.get('swProductDetail').documentVariantOperations = {};

            wrapper.vm.onDuplicate();

            expect(sync).not.toHaveBeenCalled();
            expect(wrapper.vm.cloning).toBe(true);
        });

        it('discards the queued operations when a product is loaded', async () => {
            await wrapper.vm.loadProduct();

            expect(Shopware.Store.get('swProductDetail').documentVariantOperations).toEqual({});
        });
    });
    /* eslint-enable sw-test-rules/no-vm-access */
});
