/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';

describe('sw-mfa-challenge', () => {
    it('can mount with a login service without an MFA handler', async () => {
        const wrapper = mount(await wrapTestComponent('sw-mfa-challenge', { sync: true }), {
            global: { provide: { loginService: {} } },
        });
        expect(wrapper.find('input').exists()).toBe(false);
        wrapper.unmount();
    });

    it('clears the old challenge when replaced and cancels pending requests on unmount', async () => {
        const setMfaHandler = jest.fn();
        const wrapper = mount(await wrapTestComponent('sw-mfa-challenge', { sync: true }), {
            global: {
                provide: { loginService: { setMfaHandler } },
                stubs: {
                    'sw-modal': { template: '<div><slot /></div>' },
                    'mt-text-field': true,
                    'mt-banner': true,
                    'mt-button': true,
                },
            },
        });
        const ask = setMfaHandler.mock.calls[0][0];
        const first = ask({ error: 'mfa_setup', secret: 'example', qr: 'data:image/png;base64,abc' });
        await flushPromises();
        expect(wrapper.get('code').text()).toBe('example');
        const second = ask({ error: 'mfa_required' });
        await expect(first).resolves.toBe('');
        expect(wrapper.find('code').exists()).toBe(false);
        wrapper.unmount();
        expect(setMfaHandler).toHaveBeenLastCalledWith(null);
        await expect(second).resolves.toBe('');
    });
});
