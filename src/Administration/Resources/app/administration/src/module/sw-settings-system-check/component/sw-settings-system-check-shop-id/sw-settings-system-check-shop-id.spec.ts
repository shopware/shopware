/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';
import type { SystemCheck } from '../../types';

const check: SystemCheck = {
    name: 'ShopId',
    category: 'EXTERNAL',
    ttl: 3600,
    tags: ['apps'],
    result: {
        name: 'ShopId',
        status: 'ERROR',
        healthy: false,
        message: 'The shop ID no longer matches this shop',
        extra: {
            fingerprints: {
                mismatchingFingerprints: {
                    app_url: {
                        identifier: 'app_url',
                        storedStamp: 'https://old.example',
                        expectedStamp: 'https://new.example',
                        score: 100,
                    },
                },
                matchingFingerprints: {
                    installation_path: { identifier: 'installation_path', storedStamp: '/var/www', score: 100 },
                },
                score: 100,
                threshold: 75,
            },
            appsOnHold: ['Acme Payments'],
        },
        checkedAt: '2026-11-24T10:00:00+00:00',
    },
};

async function createWrapper(checkShopId = jest.fn(() => Promise.resolve({ fingerprints: {} })), canChangeShopId = true) {
    return mount(await wrapTestComponent('sw-settings-system-check-shop-id', { sync: true }), {
        props: { check },
        global: {
            provide: { shopIdChangeService: { checkShopId }, acl: { can: () => canChangeShopId } },
            stubs: {
                'sw-settings-system-check-check-details': {
                    props: ['summary', 'impact'],
                    template:
                        '<div><p class="summary">{{ summary }}</p><p class="impact">{{ impact }}</p><slot name="action"></slot><slot></slot></div>',
                },
                'sw-app-shop-id-fingerprints': { props: ['fingerprints'], template: '<div class="fingerprints"></div>' },
                'sw-app-shop-id-change-modal': { template: '<div class="shop-id-modal"></div>' },
            },
        },
    });
}

describe('module/sw-settings-system-check/component/sw-settings-system-check-shop-id', () => {
    it('should explain the changed fingerprint and name the apps on hold', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.find('.summary').text()).toBe('sw-settings-system-check.shop-id.changed.app_url');
        expect(wrapper.find('.impact').text()).toBe('sw-settings-system-check.shop-id.apps-on-hold');
        expect(wrapper.find('.fingerprints').exists()).toBe(true);
    });

    it('should open the shop ID change dialog to resolve it', async () => {
        const checkShopId = jest.fn(() => Promise.resolve({ fingerprints: {} }));
        const wrapper = await createWrapper(checkShopId);

        await wrapper.find('.mt-button').trigger('click');
        await flushPromises();

        expect(checkShopId).toHaveBeenCalled();
        expect(wrapper.find('.shop-id-modal').exists()).toBe(true);
    });

    it('should hide the resolve action from a user who may not change the shop ID', async () => {
        const wrapper = await createWrapper(undefined, false);

        expect(wrapper.find('.mt-button').exists()).toBe(false);
    });
});
