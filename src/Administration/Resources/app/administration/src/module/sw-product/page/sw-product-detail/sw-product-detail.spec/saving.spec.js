/**
 * @sw-package inventory
 */

import {
    createWrapper,
    registerCmsPageStoreStub,
    setupProductDetailPage,
    silenceBaselinedPageDeprecations,
    updateCanonicalUrlMock,
} from './setup';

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

    it('should allow saving and duplicating a product that has not been saved yet', async () => {
        await wrapper.setProps({
            productId: null,
        });

        await wrapper.vm.onDuplicate();

        expect(wrapper.vm.cloning).toBe(true);
    });

    describe('saving SEO URLs', () => {
        async function saveWithSeoUrl({ foreignKey = 'product-id', seoPathInfo, isModified }) {
            updateCanonicalUrlMock.mockClear();

            wrapper.unmount();
            wrapper = await createWrapper(undefined, () => Promise.resolve({ id: 'product-id', variation: [] }));
            await flushPromises();

            const original = {
                id: 'sc',
                foreignKey,
                salesChannelId: 'sc',
                languageId: 'lang',
                seoPathInfo: 'Custom/Path',
                isModified,
            };
            const seoStore = Shopware.Store.get('swSeoUrl');
            seoStore.originalSeoUrls = [original];
            seoStore.seoUrlCollection = [{ ...original, seoPathInfo }];

            // eslint-disable-next-line sw-test-rules/no-vm-access -- the save button sits inside the stubbed sw-button-group
            await wrapper.vm.saveProduct();
        }

        afterEach(() => {
            const seoStore = Shopware.Store.get('swSeoUrl');
            seoStore.originalSeoUrls = [];
            seoStore.seoUrlCollection = null;
        });

        it.each([
            { state: 'cleared', seoPathInfo: '', originalIsModified: true, isModified: false },
            { state: 'whitespace-only', seoPathInfo: '  ', originalIsModified: true, isModified: false },
            { state: 'edited', seoPathInfo: 'New/Path', originalIsModified: false, isModified: true },
        ])(
            'should send a $state SEO URL with isModified=$isModified',
            async ({ seoPathInfo, originalIsModified, isModified }) => {
                await saveWithSeoUrl({ seoPathInfo, isModified: originalIsModified });

                expect(updateCanonicalUrlMock).toHaveBeenCalledTimes(1);
                expect(updateCanonicalUrlMock).toHaveBeenCalledWith(
                    expect.objectContaining({ id: 'sc', seoPathInfo, isModified }),
                    'lang',
                );
            },
        );

        it('should not send SEO URLs left over from another product', async () => {
            await saveWithSeoUrl({ foreignKey: 'other-product-id', seoPathInfo: '', isModified: true });

            expect(updateCanonicalUrlMock).not.toHaveBeenCalled();
        });
    });

    it('should set isSaveSuccessful to true when no SEO promises exist', () => {
        wrapper.vm.loadProduct = jest.fn();

        wrapper.vm.updateSeoPromises = [];

        wrapper.vm.onSaveFinished('success');

        expect(wrapper.vm.isSaveSuccessful).toBe(true);
        expect(wrapper.vm.loadProduct).not.toHaveBeenCalled();
    });

    it.each(['success', 'empty'])(
        'emits save success without repeating document Apply notifications for "%s"',
        async (response) => {
            const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
            wrapper.vm.loadProduct = jest.fn();
            wrapper.vm.updateSeoPromises = [];
            Shopware.Utils.EventBus.emit = jest.fn();

            wrapper.vm.onSaveFinished(response);
            await flushPromises();

            expect(Shopware.Utils.EventBus.emit).toHaveBeenCalledWith('sw-product-detail-save-success');
            expect(notificationSpy).not.toHaveBeenCalledWith(
                expect.objectContaining({ variant: 'success', message: 'sw-product.documentForm.applySuccess' }),
            );
        },
    );

    it('should not announce a save that failed', async () => {
        const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        wrapper.vm.loadProduct = jest.fn();
        wrapper.vm.createNotificationError = jest.fn();
        wrapper.vm.updateSeoPromises = [];
        Shopware.Utils.EventBus.emit = jest.fn();

        wrapper.vm.onSaveFinished({ response: { data: { errors: [{ detail: 'nope' }] } } });
        await flushPromises();

        expect(Shopware.Utils.EventBus.emit).not.toHaveBeenCalledWith('sw-product-detail-save-success');
        expect(notificationSpy).not.toHaveBeenCalledWith(expect.objectContaining({ variant: 'success' }));
    });

    it('should handle success response correctly', async () => {
        wrapper.vm.updateSeoPromises = [Promise.resolve()];
        Shopware.Store.get('swProductDetail').setLoading = jest.fn();
        jest.spyOn(Shopware.Store.get('error'), 'resetApiErrors');
        wrapper.vm.loadProduct = jest.fn();

        Shopware.Utils.EventBus.emit = jest.fn();

        wrapper.vm.onSaveFinished('success');

        expect(Shopware.Store.get('swProductDetail').setLoading).toHaveBeenCalledWith(['product', true]);

        await flushPromises();

        expect(Shopware.Utils.EventBus.emit).toHaveBeenCalledWith('sw-product-detail-save-finish');
        expect(wrapper.vm.isSaveSuccessful).toBe(true);
        expect(Shopware.Store.get('error').resetApiErrors).toHaveBeenCalled();
        expect(Shopware.Store.get('swProductDetail').setLoading).toHaveBeenCalledWith(['product', false]);
        expect(wrapper.vm.loadProduct).toHaveBeenCalled();
    });

    it.each(['success', 'empty'])(
        'should discard the api errors of the previous save when the save finished with "%s"',
        async (response) => {
            wrapper.vm.loadProduct = jest.fn();
            wrapper.vm.updateSeoPromises = [];

            Shopware.Store.get('error').addApiError({
                expression: 'product.1234.guaranteeMonths',
                error: {
                    code: 'INVALID_GARAN_GUARANTEE_MONTHS',
                    detail: 'The GARAN guarantee duration must be empty or a half-year value between 30 and 600 months.',
                },
            });

            wrapper.vm.onSaveFinished(response);
            await flushPromises();

            expect(wrapper.vm.isSaveSuccessful).toBe(true);
            expect(Shopware.Store.get('error').api).toEqual({});
        },
    );

    it('should keep the api errors when the save failed', async () => {
        wrapper.vm.loadProduct = jest.fn();
        wrapper.vm.createNotificationError = jest.fn();
        wrapper.vm.updateSeoPromises = [];

        Shopware.Store.get('error').addApiError({
            expression: 'product.1234.guaranteeMonths',
            error: {
                code: 'INVALID_GARAN_GUARANTEE_MONTHS',
                detail: 'The GARAN guarantee duration must be empty or a half-year value between 30 and 600 months.',
            },
        });

        wrapper.vm.onSaveFinished({ response: { data: { errors: [{ detail: 'nope' }] } } });
        await flushPromises();

        expect(wrapper.vm.isSaveSuccessful).toBe(false);
        expect(Shopware.Store.get('error').api.product['1234'].guaranteeMonths).toBeDefined();
    });

    it('should handle duplicate product number error correctly', async () => {
        wrapper.vm.updateSeoPromises = [Promise.resolve()];
        wrapper.vm.isSaveSuccessful = false;
        wrapper.vm.loadProduct = jest.fn();
        wrapper.vm.createNotificationError = jest.fn();

        Shopware.Utils.EventBus.emit = jest.fn();

        const duplicateErrorResponse = {
            response: {
                data: {
                    errors: [
                        {
                            code: 'CONTENT__DUPLICATE_PRODUCT_NUMBER',
                            meta: {
                                parameters: {
                                    number: 'SW-123',
                                },
                            },
                        },
                    ],
                },
            },
        };

        wrapper.vm.onSaveFinished(duplicateErrorResponse);

        await flushPromises();

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            title: 'global.default.error',
            message: 'sw-product.notification.notificationSaveErrorProductNoAlreadyExists',
        });
        expect(wrapper.vm.isSaveSuccessful).toBe(false);
        expect(wrapper.vm.loadProduct).not.toHaveBeenCalled();
    });

    /**
     * Saving a product with a duplicate number loaded endlessly without an error.
     * @regression
     * @see https://github.com/shopware/shopware/issues/11453
     */
    it('should handle duplicate product number error when seo promises are empty', async () => {
        wrapper.vm.updateSeoPromises = [];
        wrapper.vm.isSaveSuccessful = false;
        wrapper.vm.loadProduct = jest.fn();
        wrapper.vm.createNotificationError = jest.fn();

        const duplicateErrorResponse = {
            response: {
                data: {
                    errors: [
                        {
                            code: 'CONTENT__DUPLICATE_PRODUCT_NUMBER',
                            meta: {
                                parameters: {
                                    number: 'SW-123',
                                },
                            },
                        },
                    ],
                },
            },
        };

        wrapper.vm.onSaveFinished(duplicateErrorResponse);

        await flushPromises();

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            title: 'global.default.error',
            message: 'sw-product.notification.notificationSaveErrorProductNoAlreadyExists',
        });
        expect(wrapper.vm.isSaveSuccessful).toBe(false);
        expect(wrapper.vm.loadProduct).not.toHaveBeenCalled();
    });

    it('should handle generic error with detail correctly', async () => {
        wrapper.vm.createNotificationError = jest.fn();
        wrapper.vm.loadProduct = jest.fn();
        wrapper.vm.updateSeoPromises = [Promise.resolve()];
        const errorResponse = {
            response: {
                data: {
                    errors: [
                        {
                            detail: 'Custom error message',
                        },
                    ],
                },
            },
        };

        wrapper.vm.onSaveFinished(errorResponse);

        await flushPromises();

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            title: 'global.default.error',
            message: 'Custom error message',
        });
        expect(wrapper.vm.isSaveSuccessful).toBe(false);
        expect(wrapper.vm.loadProduct).not.toHaveBeenCalled();
    });

    it('should handle SEO promise rejection correctly', async () => {
        const rejectedPromise = Promise.reject(new Error('SEO error'));
        wrapper.vm.updateSeoPromises = [rejectedPromise];
        Shopware.Store.get('swProductDetail').setLoading = jest.fn();
        wrapper.vm.loadProduct = jest.fn();

        wrapper.vm.onSaveFinished('success');

        await flushPromises();

        expect(Shopware.Store.get('swProductDetail').setLoading).toHaveBeenCalledWith(['product', false]);
        expect(wrapper.vm.loadProduct).toHaveBeenCalled();
    });
});
