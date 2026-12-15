/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';

async function createWrapper(props: Record<string, unknown>) {
    return mount(await wrapTestComponent('sw-settings-system-check-request', { sync: true }), {
        props,
        global: {
            stubs: {
                'mt-badge': {
                    props: ['variant'],
                    template: '<span class="badge" :data-variant="variant"><slot></slot></span>',
                },
            },
        },
    });
}

describe('module/sw-settings-system-check/component/sw-settings-system-check-request', () => {
    it('should show the response code, URL and duration of a request', async () => {
        const wrapper = await createWrapper({ url: 'https://shop.example', statusCode: 200, durationMs: 41.6 });

        expect(wrapper.find('.badge').text()).toBe('200');
        expect(wrapper.find('.sw-settings-system-check-request__url').text()).toBe('https://shop.example');
        expect(wrapper.find('.sw-settings-system-check-request__duration').text()).toBe(
            'sw-settings-system-check.request.duration',
        );
        expect(wrapper.find('.sw-settings-system-check-request__error').exists()).toBe(false);
    });

    it('should show the error of a failed request', async () => {
        const wrapper = await createWrapper({ url: 'https://shop.example', statusCode: 503, error: 'Service unavailable' });

        expect(wrapper.find('.sw-settings-system-check-request__error').text()).toBe('Service unavailable');
    });

    it.each([
        [{ statusCode: 204 }, 'positive', '204'],
        [{ statusCode: 503 }, 'critical', '503'],
        [{ successful: false }, 'critical', 'sw-settings-system-check.request.failed'],
        [{}, 'neutral', 'sw-settings-system-check.request.no-response'],
    ])('should show %o as a %s badge', async (props, variant, text) => {
        const wrapper = await createWrapper(props);

        expect(wrapper.find('.badge').attributes('data-variant')).toBe(variant);
        expect(wrapper.find('.badge').text()).toBe(text);
    });
});
