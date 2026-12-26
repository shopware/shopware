/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';
import type { SystemCheck } from '../../types';

describe('module/sw-settings-system-check/component/sw-settings-system-check-app-system', () => {
    it('should list the apps with problems first, with their status, reason and last response code', async () => {
        const check: SystemCheck = {
            name: 'AppSystem',
            category: 'EXTERNAL',
            ttl: 3600,
            tags: ['apps'],
            result: {
                name: 'AppSystem',
                status: 'ERROR',
                healthy: false,
                message: '',
                extra: {
                    apps: [
                        { name: 'HealthyApp', status: 'OK', reason: null, lastStatusCode: null },
                        { name: 'RejectedApp', status: 'ERROR', reason: 'credentials_rejected', lastStatusCode: 401 },
                    ],
                },
                checkedAt: '2026-11-24T10:00:00+00:00',
            },
        };

        const wrapper = mount(await wrapTestComponent('sw-settings-system-check-app-system', { sync: true }), {
            props: { check },
            global: {
                stubs: {
                    'sw-settings-system-check-check-details': { template: '<div><slot></slot></div>' },
                    'sw-data-grid': {
                        props: ['dataSource', 'columns'],
                        template:
                            '<table><tr v-for="item in dataSource"><td v-for="column in columns"><slot :name="`column-${column.property}`" :item="item">{{ item[column.property] }}</slot></td></tr></table>',
                    },
                    'mt-badge': { props: ['variant'], template: '<span :data-variant="variant"><slot></slot></span>' },
                },
            },
        });

        expect(wrapper.findAll('tr').map((row) => row.findAll('td').map((cell) => cell.text()))).toEqual([
            [
                'RejectedApp',
                'global.default.error',
                'sw-settings-system-check.app-system.reason.credentials_rejected',
                '401',
            ],
            [
                'HealthyApp',
                'sw-settings-system-check.status.OK',
                '-',
                '',
            ],
        ]);
        expect(wrapper.findAll('[data-variant]').map((badge) => badge.attributes('data-variant'))).toEqual([
            'critical',
            'critical',
            'positive',
        ]);
    });
});
