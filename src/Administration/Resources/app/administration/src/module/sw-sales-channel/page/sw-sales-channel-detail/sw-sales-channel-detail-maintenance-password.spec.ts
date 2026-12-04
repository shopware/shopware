/**
 * @sw-package discovery
 */

import { mount } from '@vue/test-utils';
import { defineComponent, type PropType } from 'vue';

const mockGet = jest.fn();
const mockSave = jest.fn(() => Promise.resolve());

interface MaintenancePassword {
    isEnabled: boolean;
    isSet: boolean;
    value: string;
    error: { code: string; detail?: string } | null;
}

/**
 * Stands in for the routed detail view and receives the same props, so the suite can change the
 * maintenance password state the way the base view does: by emitting an update.
 */
const routedViewProbe = defineComponent({
    name: 'routed-view-probe',
    props: {
        maintenancePassword: {
            type: Object as PropType<MaintenancePassword>,
            required: true,
        },
    },
    emits: ['update:maintenance-password'],
    template: '<div class="routed-view-probe"></div>',
});

const salesChannelId = '1a2b3c4d';

function createSalesChannel(id = salesChannelId, isNew = false) {
    return {
        id,
        typeId: Shopware.Defaults.storefrontSalesChannelTypeId,
        name: 'Storefront',
        customerGroupId: 'customer-group-id',
        currencyId: 'currency-id',
        languageId: 'language-id',
        paymentMethodId: 'payment-method-id',
        shippingMethodId: 'shipping-method-id',
        countryId: 'country-id',
        navigationCategoryId: 'navigation-category-id',
        productExports: {
            first: () => ({}),
        },
        isNew: () => isNew,
    };
}

async function createWrapper({
    isSet = false,
    isNew = false,
    loadStatus,
}: {
    isSet?: boolean;
    isNew?: boolean;
    loadStatus?: () => Promise<{ isSet: boolean }>;
} = {}) {
    mockGet.mockResolvedValue(createSalesChannel(salesChannelId, isNew));

    const salesChannelService = {
        getMaintenancePasswordStatus: jest.fn(loadStatus ?? (() => Promise.resolve({ isSet }))),
        saveMaintenancePassword: jest.fn(() => Promise.resolve()),
    };

    const wrapper = mount(await wrapTestComponent('sw-sales-channel-detail', { sync: true }), {
        global: {
            stubs: {
                'sw-page': {
                    template:
                        '<div class="sw-page"><slot name="smart-bar-actions"></slot><slot name="content"></slot></div>',
                },
                'sw-button-process': true,
                'sw-language-switch': true,
                'sw-card-view': {
                    template: '<div class="sw-card-view"><slot /></div>',
                },
                'sw-language-info': true,
                'sw-tabs': true,
                'sw-tabs-item': true,
                'mt-tabs': true,
                'router-view': {
                    setup: () => ({ routedViewProbe }),
                    template: '<slot :Component="routedViewProbe" />',
                },
                'sw-skeleton': true,
                'mt-banner': true,
            },
            provide: {
                repositoryFactory: {
                    create: () => ({
                        create: () => ({}),
                        get: mockGet,
                        search: () => Promise.resolve([]),
                        delete: () => Promise.resolve(),
                        save: mockSave,
                    }),
                },
                exportTemplateService: {
                    getProductExportTemplateRegistry: () => ({}),
                },
                systemConfigApiService: {
                    getConfig: () => Promise.resolve([]),
                    getValues: () => Promise.resolve({}),
                    batchSave: () => Promise.resolve(),
                },
                customFieldDataProviderService: {
                    getCustomFieldSets: () => Promise.resolve([]),
                },
                salesChannelService,
            },
            mocks: {
                $route: {
                    params: { id: salesChannelId },
                    name: '',
                },
                $router: {
                    push: jest.fn(),
                },
            },
        },
    });

    await flushPromises();

    const maintenancePassword = () => wrapper.getComponent(routedViewProbe).props('maintenancePassword');

    const updateMaintenancePassword = async (changes: Partial<MaintenancePassword>) => {
        wrapper
            .getComponent(routedViewProbe)
            .vm.$emit('update:maintenance-password', { ...maintenancePassword(), ...changes });
        await flushPromises();
    };

    const save = async () => {
        await wrapper.get('.sw-sales-channel-detail__save-action').trigger('click');
        await flushPromises();
    };

    const saveButton = () => wrapper.get('.sw-sales-channel-detail__save-action');
    const reportsSuccess = () => saveButton().attributes('process-success') === 'true';
    const isLoading = () => saveButton().attributes('is-loading') === 'true';

    return { maintenancePassword, updateMaintenancePassword, save, salesChannelService, reportsSuccess, isLoading };
}

describe('src/module/sw-sales-channel/page/sw-sales-channel-detail maintenance password', () => {
    let createNotification: jest.SpyInstance;

    beforeEach(() => {
        mockGet.mockClear();
        mockSave.mockClear();
        createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    describe('loading the status', () => {
        it('should enable the password protection when a password is stored', async () => {
            const { maintenancePassword, salesChannelService } = await createWrapper({ isSet: true });

            expect(salesChannelService.getMaintenancePasswordStatus).toHaveBeenCalledWith(salesChannelId);
            expect(maintenancePassword()).toEqual({
                isEnabled: true,
                isSet: true,
                value: '',
                error: null,
            });
        });

        it('should keep the password protection disabled when no password is stored', async () => {
            const { maintenancePassword } = await createWrapper();

            expect(maintenancePassword().isEnabled).toBe(false);
            expect(maintenancePassword().isSet).toBe(false);
        });

        it('should show an error when the status cannot be loaded', async () => {
            await createWrapper({ loadStatus: () => Promise.reject(new Error('Network error')) });

            expect(createNotification).toHaveBeenCalledWith(
                expect.objectContaining({
                    variant: 'error',
                    message: 'sw-sales-channel.detail.maintenancePasswordLoadError',
                }),
            );
        });

        it('should reset the typed password when the page reloads after saving', async () => {
            const { maintenancePassword, updateMaintenancePassword, save, salesChannelService } = await createWrapper();
            salesChannelService.getMaintenancePasswordStatus.mockResolvedValueOnce({ isSet: true });
            await updateMaintenancePassword({ isEnabled: true, value: 'a-valid-password' });

            await save();

            expect(maintenancePassword()).toEqual({ isEnabled: true, isSet: true, value: '', error: null });
        });

        it('should ignore a status response for a sales channel that is no longer shown', async () => {
            let resolveFirstStatus: (status: { isSet: boolean }) => void = () => {};
            const firstStatus = new Promise<{ isSet: boolean }>((resolve) => {
                resolveFirstStatus = resolve;
            });
            const { maintenancePassword, save, salesChannelService } = await createWrapper({
                loadStatus: () => firstStatus,
            });
            salesChannelService.getMaintenancePasswordStatus.mockResolvedValueOnce({ isSet: false });
            mockGet.mockResolvedValueOnce(createSalesChannel('another-sales-channel-id'));

            // saving reloads the page, which now shows another sales channel
            await save();
            resolveFirstStatus({ isSet: true });
            await flushPromises();

            expect(salesChannelService.getMaintenancePasswordStatus).toHaveBeenLastCalledWith('another-sales-channel-id');
            expect(maintenancePassword().isSet).toBe(false);
            expect(maintenancePassword().isEnabled).toBe(false);
        });
    });

    it('should take over the state emitted by the routed view', async () => {
        const { maintenancePassword, updateMaintenancePassword } = await createWrapper();

        await updateMaintenancePassword({ isEnabled: true, value: 'a-valid-password' });

        expect(maintenancePassword()).toEqual({
            isEnabled: true,
            isSet: false,
            value: 'a-valid-password',
            error: null,
        });
    });

    describe('validation', () => {
        it('should require a password when the protection is enabled without a stored password', async () => {
            const { maintenancePassword, updateMaintenancePassword, save, salesChannelService } = await createWrapper();
            await updateMaintenancePassword({ isEnabled: true });

            await save();

            expect(maintenancePassword().error?.code).toBe('c1051bb4-d103-4f74-8988-acbcafc7fdc3');
            expect(mockSave).not.toHaveBeenCalled();
            expect(salesChannelService.saveMaintenancePassword).not.toHaveBeenCalled();
        });

        it('should not require a password when one is already stored', async () => {
            const { maintenancePassword, save } = await createWrapper({ isSet: true });

            await save();

            expect(maintenancePassword().error).toBeNull();
            expect(mockSave).toHaveBeenCalledTimes(1);
        });

        it.each([
            ['too short', 'a'.repeat(11)],
            ['too short when counting emoji as one character each', '😀'.repeat(11)],
            ['longer than the 72 bytes bcrypt uses', 'a'.repeat(73)],
            ['longer than 72 bytes with multibyte characters', 'ä'.repeat(37)],
            ['longer than 72 bytes with four byte characters', '😀'.repeat(19)],
        ])('should reject a password that is %s without saving', async (_, password) => {
            const { maintenancePassword, updateMaintenancePassword, save, salesChannelService } = await createWrapper();
            await updateMaintenancePassword({ isEnabled: true, value: password });

            await save();

            expect(maintenancePassword().error?.detail).toBe('sw-sales-channel.detail.maintenancePasswordInvalidLength');
            expect(mockSave).not.toHaveBeenCalled();
            expect(salesChannelService.saveMaintenancePassword).not.toHaveBeenCalled();
        });

        it.each([
            ['exactly 72 bytes', 'ä'.repeat(36)],
            ['12 characters including emoji', `${'😀'.repeat(11)}a`],
        ])('should accept a password of %s', async (_, password) => {
            const { maintenancePassword, updateMaintenancePassword, save, salesChannelService } = await createWrapper();
            await updateMaintenancePassword({ isEnabled: true, value: password });

            await save();

            expect(maintenancePassword().error).toBeNull();
            expect(salesChannelService.saveMaintenancePassword).toHaveBeenCalledWith(salesChannelId, password);
        });
    });

    describe('saving', () => {
        it('should save a new password before the sales channel', async () => {
            const { updateMaintenancePassword, save, salesChannelService, reportsSuccess } = await createWrapper();
            await updateMaintenancePassword({ isEnabled: true, value: 'a-valid-password' });

            await save();

            expect(salesChannelService.saveMaintenancePassword).toHaveBeenCalledWith(salesChannelId, 'a-valid-password');
            expect(salesChannelService.saveMaintenancePassword.mock.invocationCallOrder[0]).toBeLessThan(
                mockSave.mock.invocationCallOrder[0],
            );
            expect(reportsSuccess()).toBe(true);
        });

        it('should save the password of a new sales channel after the sales channel exists', async () => {
            const { updateMaintenancePassword, save, salesChannelService } = await createWrapper({ isNew: true });
            await updateMaintenancePassword({ isEnabled: true, value: 'a-valid-password' });

            await save();

            expect(salesChannelService.saveMaintenancePassword.mock.invocationCallOrder[0]).toBeGreaterThan(
                mockSave.mock.invocationCallOrder[0],
            );
        });

        it('should not save the sales channel or report success when saving a new password fails', async () => {
            const { updateMaintenancePassword, save, salesChannelService, reportsSuccess, isLoading } =
                await createWrapper();
            salesChannelService.saveMaintenancePassword.mockRejectedValueOnce(new Error('Network error'));
            await updateMaintenancePassword({ isEnabled: true, value: 'a-valid-password' });

            await save();

            expect(mockSave).not.toHaveBeenCalled();
            expect(reportsSuccess()).toBe(false);
            expect(isLoading()).toBe(false);
        });

        it('should keep the stored password when the field is left empty', async () => {
            const { save, salesChannelService } = await createWrapper({ isSet: true });

            await save();

            expect(mockSave).toHaveBeenCalledTimes(1);
            expect(salesChannelService.saveMaintenancePassword).not.toHaveBeenCalled();
        });

        it('should remove the stored password after the sales channel was saved', async () => {
            const { updateMaintenancePassword, save, salesChannelService } = await createWrapper({ isSet: true });
            await updateMaintenancePassword({ isEnabled: false });

            await save();

            expect(salesChannelService.saveMaintenancePassword).toHaveBeenCalledWith(salesChannelId, '');
            expect(salesChannelService.saveMaintenancePassword.mock.invocationCallOrder[0]).toBeGreaterThan(
                mockSave.mock.invocationCallOrder[0],
            );
        });

        it('should not report success or reload when removing the password fails', async () => {
            const { updateMaintenancePassword, save, salesChannelService, reportsSuccess, isLoading } = await createWrapper({
                isSet: true,
            });
            salesChannelService.saveMaintenancePassword.mockRejectedValueOnce(new Error('Network error'));
            await updateMaintenancePassword({ isEnabled: false });
            mockGet.mockClear();

            await save();

            expect(mockSave).toHaveBeenCalledTimes(1);
            expect(reportsSuccess()).toBe(false);
            expect(isLoading()).toBe(false);
            expect(mockGet).not.toHaveBeenCalled();
        });

        it('should not save the password when saving the sales channel fails', async () => {
            const { updateMaintenancePassword, save, salesChannelService, reportsSuccess } = await createWrapper({
                isSet: true,
            });
            mockSave.mockRejectedValueOnce(new Error('Save failed'));
            await updateMaintenancePassword({ isEnabled: false });

            await save();

            expect(salesChannelService.saveMaintenancePassword).not.toHaveBeenCalled();
            expect(reportsSuccess()).toBe(false);
        });

        it.each([
            ['SYSTEM__MAINTENANCE_PASSWORD_INVALID_LENGTH', 'sw-sales-channel.detail.maintenancePasswordInvalidLength'],
            [
                'FRAMEWORK__MISSING_PRIVILEGE_ERROR',
                'sw-sales-channel.detail.maintenancePasswordSaveErrorMissingPrivilege',
            ],
            ['FRAMEWORK__SALES_CHANNEL_NOT_FOUND', 'sw-sales-channel.detail.maintenancePasswordSaveError'],
            ['toString', 'sw-sales-channel.detail.maintenancePasswordSaveError'],
        ])('should show a translated message for the error code %s', async (code, message) => {
            const { updateMaintenancePassword, save, salesChannelService } = await createWrapper();
            salesChannelService.saveMaintenancePassword.mockRejectedValueOnce({
                response: { data: { errors: [{ code, detail: 'Untranslated server message' }] } },
            });
            await updateMaintenancePassword({ isEnabled: true, value: 'a-valid-password' });

            await save();

            expect(createNotification).toHaveBeenCalledWith(expect.objectContaining({ variant: 'error', message }));
            expect(createNotification).not.toHaveBeenCalledWith(
                expect.objectContaining({ message: 'Untranslated server message' }),
            );
        });

        it('should show the generic message when the request fails without a response', async () => {
            const { updateMaintenancePassword, save, salesChannelService } = await createWrapper();
            salesChannelService.saveMaintenancePassword.mockRejectedValueOnce(new Error('Network error'));
            await updateMaintenancePassword({ isEnabled: true, value: 'a-valid-password' });

            await save();

            expect(createNotification).toHaveBeenCalledWith(
                expect.objectContaining({
                    variant: 'error',
                    message: 'sw-sales-channel.detail.maintenancePasswordSaveError',
                }),
            );
        });
    });
});
