/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';
import SystemCheckRegistry from '../../service/system-check-registry';
import type { SystemCheck } from '../../types';

async function createWrapper(check: SystemCheck) {
    const registry = new SystemCheckRegistry();
    registry.register('AppUrlVerification', { component: 'sw-settings-system-check-app-url' });

    return mount(await wrapTestComponent('sw-settings-system-check-check-row', { sync: true }), {
        props: { check, isOpen: true },
        global: {
            provide: { systemCheckRegistry: registry },
            stubs: {
                'sw-settings-system-check-app-url': { template: '<div class="own-view"></div>' },
                'sw-settings-system-check-check-default': { template: '<div class="default-view"></div>' },
                'sw-settings-system-check-section': await wrapTestComponent('sw-settings-system-check-section', {
                    sync: true,
                }),
            },
        },
    });
}

const result = {
    name: 'AppUrlVerification',
    status: 'OK' as const,
    healthy: true,
    message: 'APP_URL points to this shop',
    extra: { appUrl: 'https://shop.example' },
    checkedAt: '2026-11-24T10:00:00+00:00',
};

describe('module/sw-settings-system-check/component/sw-settings-system-check-check-row', () => {
    beforeEach(() => {
        jest.spyOn(Date, 'now').mockReturnValue(Date.parse('2026-11-24T10:30:00+00:00'));
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    it('should show the registered component of the check', async () => {
        const wrapper = await createWrapper({
            name: 'AppUrlVerification',
            category: 'EXTERNAL',
            ttl: 3600,
            tags: [],
            result,
        });

        expect(wrapper.find('.own-view').exists()).toBe(true);
        expect(wrapper.find('.default-view').exists()).toBe(false);
    });

    it('should show the default view for a check without its own component', async () => {
        const wrapper = await createWrapper({ name: 'MyCheck', category: 'EXTERNAL', ttl: 3600, tags: [], result });

        expect(wrapper.find('.default-view').exists()).toBe(true);
    });

    it('should say when the last result is outdated', async () => {
        const wrapper = await createWrapper({
            name: 'MyCheck',
            category: 'EXTERNAL',
            tags: [],
            ttl: 3600,
            result: { ...result, checkedAt: '2026-11-24T08:00:00+00:00' },
        });

        expect(wrapper.find('.sw-settings-system-check-check-row__checked-at').text()).toContain(
            'sw-settings-system-check.check-row.checked-at-outdated',
        );
    });

    it('should run the check from its row', async () => {
        const wrapper = await createWrapper({ name: 'MyCheck', category: 'EXTERNAL', ttl: 3600, tags: [], result: null });

        await wrapper.find('.sw-settings-system-check-check-row__summary .mt-button').trigger('click');

        expect(wrapper.emitted('run')).toEqual([['MyCheck']]);
    });

    it('should name the tags of the check', async () => {
        const wrapper = await createWrapper({
            name: 'AppUrlVerification',
            category: 'EXTERNAL',
            tags: ['apps'],
            ttl: 3600,
            result,
        });

        expect(wrapper.find('.sw-settings-system-check-check-row__meta').text()).toContain(
            'sw-settings-system-check.check-row.tags',
        );
    });
});
