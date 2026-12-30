/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';

async function createWrapper({ hash = '', updateUserPassword = () => Promise.resolve() } = {}) {
    return mount(await wrapTestComponent('sw-login-recovery-recovery', { sync: true }), {
        global: {
            stubs: {
                'router-link': true,
                'sw-loader': true,
                'sw-button': true,
                'sw-icon': true,
                'sw-password-field': true,
                'sw-alert': true,
            },
            provide: {
                userRecoveryService: {
                    checkToken: () => {
                        return Promise.resolve();
                    },
                    updateUserPassword,
                },
            },
        },
        props: {
            hash,
        },
    });
}

describe('src/module/sw-login/view/sw-login-recovery-recovery', () => {
    let wrapper;

    beforeEach(async () => {
        wrapper = await createWrapper();
    });

    it('should be a Vue.js component', () => {
        expect(wrapper.vm).toBeTruthy();
        expect(wrapper.element).toMatchSnapshot();
    });

    it('should update password successful', async () => {
        wrapper.vm.$router.push = jest.fn();
        wrapper.vm.userRecoveryService.updateUserPassword = jest.fn(() => Promise.resolve());

        await wrapper.setData({
            newPassword: 'shopware',
            newPasswordConfirm: 'shopware',
        });
        await wrapper.vm.updatePassword();

        expect(wrapper.vm.$router.push).toHaveBeenCalledWith({
            name: 'sw.login.index',
        });

        wrapper.vm.$router.push.mockRestore();
        wrapper.vm.userRecoveryService.updateUserPassword.mockRestore();
    });

    it('maps a password field error without storing the recovery token in the error key', async () => {
        const originalDispatch = Shopware.State.dispatch;
        const dispatch = jest.fn().mockResolvedValue(undefined);

        // add mock for dispatch
        Object.defineProperty(Shopware.State, 'dispatch', {
            value: dispatch,
        });

        try {
            wrapper = await createWrapper({
                hash: 'recovery-token',
                updateUserPassword: jest.fn().mockRejectedValue({
                    message: 'Request failed with status code 400',
                    response: { data: { errors: [{ code: 'VIOLATION::TOO_SHORT_ERROR' }] } },
                }),
            });

            await wrapper.setData({
                newPassword: 'shopware',
                newPasswordConfirm: 'shopware',
            });
            wrapper.vm.updatePassword();
            await flushPromises();

            expect(dispatch).toHaveBeenCalledWith('error/addApiError', {
                expression: expect.stringMatching(/^user\.[0-9a-f]{32}\.password$/),
                error: expect.any(Shopware.Classes.ShopwareError),
            });
        } finally {
            Object.defineProperty(Shopware.State, 'dispatch', {
                value: originalDispatch,
            });
        }
    });
});
