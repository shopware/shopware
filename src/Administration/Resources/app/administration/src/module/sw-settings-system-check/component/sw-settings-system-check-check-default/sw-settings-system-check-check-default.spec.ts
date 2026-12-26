/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';
import type { SystemCheck } from '../../types';

describe('module/sw-settings-system-check/component/sw-settings-system-check-check-default', () => {
    it('should show the details of a check as labeled values', async () => {
        const check: SystemCheck = {
            name: 'MyCheck',
            category: 'FEATURE',
            tags: [],
            ttl: 3600,
            result: {
                name: 'MyCheck',
                status: 'OK',
                healthy: true,
                message: '',
                extra: { responseCode: 200, invalidCodes: ['xx', 'yy'], empty: '' },
                checkedAt: '2026-11-24T10:00:00+00:00',
            },
        };

        const wrapper = mount(await wrapTestComponent('sw-settings-system-check-check-default', { sync: true }), {
            props: { check },
            global: {
                stubs: {
                    'sw-settings-system-check-check-details': { template: '<div><slot></slot></div>' },
                    'sw-settings-system-check-values': {
                        props: ['items'],
                        template: '<div class="values">{{ JSON.stringify(items) }}</div>',
                    },
                },
            },
        });

        expect(JSON.parse(wrapper.find('.values').text())).toEqual([
            { key: 'responseCode', label: 'responseCode', value: '200' },
            { key: 'invalidCodes', label: 'invalidCodes', value: 'xx, yy' },
        ]);
    });
});
