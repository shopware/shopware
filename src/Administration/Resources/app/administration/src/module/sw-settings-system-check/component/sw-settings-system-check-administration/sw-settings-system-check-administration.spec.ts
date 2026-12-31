/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';
import type { SystemCheck } from '../../types';

describe('module/sw-settings-system-check/component/sw-settings-system-check-administration', () => {
    it('should name the missing build files as the error of the start page request', async () => {
        const check: SystemCheck = {
            name: 'AdministrationReadiness',
            category: 'FEATURE',
            tags: [],
            ttl: 3600,
            result: {
                name: 'AdministrationReadiness',
                status: 'FAILURE',
                healthy: false,
                message: '',
                extra: {
                    missingArtifactsForJsBundles: ['Storefront'],
                    indexUrl: 'https://shop.example/admin',
                    indexResponseStatusCode: 200,
                    indexResponseTime: 0.2,
                },
                checkedAt: '2026-11-24T10:00:00+00:00',
            },
        };

        const wrapper = mount(await wrapTestComponent('sw-settings-system-check-administration', { sync: true }), {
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

        expect(wrapper.find('.summary').text()).toBe('sw-settings-system-check.administration.missing');
        expect(wrapper.find('.request').attributes()).toEqual(
            expect.objectContaining({
                'data-url': 'https://shop.example/admin',
                'data-code': '200',
                'data-error': 'sw-settings-system-check.administration.missing',
                'data-successful': 'false',
            }),
        );
    });
});
