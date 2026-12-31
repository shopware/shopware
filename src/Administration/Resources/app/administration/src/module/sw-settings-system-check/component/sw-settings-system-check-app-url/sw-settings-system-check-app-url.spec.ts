/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';
import type { SystemCheck } from '../../types';

describe('module/sw-settings-system-check/component/sw-settings-system-check-app-url', () => {
    it('should show the verification request with what went wrong', async () => {
        const check: SystemCheck = {
            name: 'AppUrlVerification',
            category: 'EXTERNAL',
            tags: [],
            ttl: 3600,
            result: {
                name: 'AppUrlVerification',
                status: 'ERROR',
                healthy: false,
                message: '',
                extra: { appUrl: 'https://shop.example', statusCode: 404, info: 'Unexpected response' },
                checkedAt: '2026-11-24T10:00:00+00:00',
            },
        };

        const wrapper = mount(await wrapTestComponent('sw-settings-system-check-app-url', { sync: true }), {
            props: { check },
            global: {
                stubs: {
                    'sw-settings-system-check-check-details': {
                        props: ['summary'],
                        template: '<div><p class="summary">{{ summary }}</p><slot></slot></div>',
                    },
                    'sw-settings-system-check-request': {
                        props: [
                            'url',
                            'statusCode',
                            'error',
                            'successful',
                        ],
                        template:
                            '<div class="request" :data-url="url" :data-code="statusCode" :data-error="error" :data-successful="successful"></div>',
                    },
                },
            },
        });

        expect(wrapper.find('.summary').text()).toBe('sw-settings-system-check.app-url.ERROR');
        expect(wrapper.find('.request').attributes()).toEqual(
            expect.objectContaining({
                'data-url': 'https://shop.example',
                'data-code': '404',
                'data-error': 'Unexpected response',
            }),
        );
    });
});
