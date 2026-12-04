import { mount } from '@vue/test-utils';
import {
    MtButton,
    MtModal,
    MtModalClose,
    MtModalAction,
    MtModalTrigger,
    MtModalRoot,
} from '@shopware-ag/meteor-component-library';
import SwSettingsServicesSyncModal from './index';

const createWrapper = async (props = {}) => {
    return mount(SwSettingsServicesSyncModal, {
        props,
        global: {
            stubs: {
                'mt-modal': MtModal,
                'mt-modal-close': MtModalClose,
                'mt-modal-action': MtModalAction,
                'mt-modal-trigger': MtModalTrigger,
                'mt-modal-root': MtModalRoot,
            },
        },
    });
};

describe('src/module/sw-settings-services/component/sw-settings-services-sync-modal', () => {
    let notificationSpy;

    beforeAll(() => {
        Shopware.Service().register('shopwareServicesService', () => ({
            reconcileServices: jest.fn(async () => {}),
        }));
    });

    beforeEach(() => {
        notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
    });

    afterEach(() => {
        notificationSpy.mockRestore();
    });

    async function confirmSync(syncModal) {
        await syncModal.get('button').trigger('click');
        await syncModal.getComponent(MtModal).getComponent(MtModalAction).trigger('click');
        await flushPromises();
    }

    it('queues a sync after confirming and tells the page', async () => {
        const syncModal = await createWrapper();
        await flushPromises();

        expect(syncModal.get('button').text()).toBe('sw-settings-services.general.sync');

        await confirmSync(syncModal);

        expect(Shopware.Service('shopwareServicesService').reconcileServices).toHaveBeenCalledTimes(1);
        expect(syncModal.emitted('sync-started')).toHaveLength(1);
        expect(notificationSpy).toHaveBeenCalledWith({
            title: 'sw-settings-services.sync-modal.sync-started-title',
            variant: 'positive',
            message: 'sw-settings-services.sync-modal.sync-started',
        });
        expect(syncModal.getComponent(MtModal).findComponent(MtModalClose).exists()).toBe(false);
    });

    it('can open the modal from a button', async () => {
        const syncModal = await createWrapper({ asButton: true });
        await flushPromises();

        const trigger = syncModal.getComponent(MtButton);
        expect(trigger.props('variant')).toBe('secondary');
        expect(trigger.text()).toBe('sw-settings-services.general.sync');
    });

    it('shows a notification and tells the page nothing if the sync cannot be queued', async () => {
        Shopware.Service('shopwareServicesService').reconcileServices.mockImplementationOnce(async () => {
            throw new Error('Sync failed');
        });

        const syncModal = await createWrapper();
        await flushPromises();

        await confirmSync(syncModal);

        expect(syncModal.emitted('sync-started')).toBeUndefined();
        expect(notificationSpy).toHaveBeenCalledWith({
            title: 'global.default.error',
            variant: 'critical',
            message: 'Sync failed',
            autoClose: false,
        });
    });
});
