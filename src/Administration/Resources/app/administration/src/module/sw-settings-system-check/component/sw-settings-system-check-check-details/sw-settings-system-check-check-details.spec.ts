/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';
import SystemCheckRegistry from '../../service/system-check-registry';
import type { SystemCheck, SystemCheckStatus } from '../../types';

function check(status: SystemCheckStatus): SystemCheck {
    return {
        name: 'LocalesReadiness',
        category: 'FEATURE',
        tags: [],
        ttl: 3600,
        result: {
            name: 'LocalesReadiness',
            status,
            healthy: status === 'OK',
            message: '',
            extra: {},
            checkedAt: '2026-11-24T10:00:00+00:00',
        },
    };
}

async function createWrapper(
    status: SystemCheckStatus,
    summary: string | null = 'Two locale codes are not valid.',
    impact: string | null = null,
) {
    const registry = new SystemCheckRegistry();
    registry.register('LocalesReadiness', { resolveRoute: 'sw.settings.language.index' });

    const push = jest.fn();

    const wrapper = mount(await wrapTestComponent('sw-settings-system-check-check-details', { sync: true }), {
        props: { check: check(status), summary, impact },
        slots: { default: '<div class="evidence"></div>' },
        global: {
            provide: { systemCheckRegistry: registry },
            mocks: {
                $te: (key: string) => key === 'sw-settings-system-check.resolution.LocalesReadiness.impact',
                $router: { push },
            },
            stubs: {
                'sw-settings-system-check-section': await wrapTestComponent('sw-settings-system-check-section', {
                    sync: true,
                }),
            },
        },
    });

    return { wrapper, push };
}

describe('module/sw-settings-system-check/component/sw-settings-system-check-check-details', () => {
    it('should explain a failing check and offer its resolve route', async () => {
        const { wrapper, push } = await createWrapper('WARNING');

        expect(wrapper.findAll('.sw-settings-system-check-section__title').map((title) => title.text())).toEqual([
            'sw-settings-system-check.section.what-happened',
            'sw-settings-system-check.section.what-to-do',
            'sw-settings-system-check.section.details',
        ]);
        expect(wrapper.text()).toContain('Two locale codes are not valid.');

        await wrapper.find('.mt-button').trigger('click');

        expect(push).toHaveBeenCalledWith({ name: 'sw.settings.language.index' });
    });

    it('should only show the details of a check that passed', async () => {
        const { wrapper } = await createWrapper('OK');

        expect(wrapper.findAll('.sw-settings-system-check-section__title').map((title) => title.text())).toEqual([
            'sw-settings-system-check.section.details',
        ]);
        expect(wrapper.find('.evidence').exists()).toBe(true);
        expect(wrapper.find('.mt-button').exists()).toBe(false);
    });

    it('should put the action on "What to do" without a summary', async () => {
        const { wrapper } = await createWrapper('WARNING', null);

        const sections = wrapper.findAll('.sw-settings-system-check-section');

        expect(sections).toHaveLength(2);
        expect(sections[0].find('.mt-button').exists()).toBe(true);
    });

    it('should take a what-to-do text that depends on the result', async () => {
        const { wrapper } = await createWrapper('WARNING', null, 'These apps receive no data: Acme');

        expect(wrapper.text()).toContain('These apps receive no data: Acme');
    });
});
