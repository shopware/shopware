/**
 * @sw-package fundamentals@framework
 */
import { mount } from '@vue/test-utils';

async function createWrapper() {
    const rules = [
        { scope: 'admin', name: '', enabled: true },
        { scope: 'role', name: 'Support', enabled: true },
        { scope: 'all', name: '', enabled: false },
    ];
    const userService = {
        getMfaPolicy: jest.fn().mockResolvedValue(rules),
        saveMfaPolicy: jest.fn().mockResolvedValue(rules),
    };
    const verify = jest.fn().mockResolvedValue({ authToken: { access: 'verified' } });
    const wrapper = mount(
        {
            components: { Policy: await wrapTestComponent('sw-mfa-policy', { sync: true }) },
            data: () => ({ error: '' }),
            template: '<div><Policy ref="policy" /><button @click="save">Save</button>{{ error }}</div>',
            methods: {
                async save() {
                    try {
                        await this.$refs.policy.save();
                    } catch (error) {
                        this.error = error.message;
                    }
                },
            },
        },
        {
            global: {
                stubs: {
                    'mt-card': { template: '<div><slot /></div>' },
                    'mt-switch': {
                        props: ['modelValue'],
                        template: `<input type="checkbox" :checked="modelValue" @change="$emit('update:modelValue', $event.target.checked)">`,
                    },
                },
                provide: {
                    userService,
                    userVerificationService: { verify },
                    loginService: {
                        getLoginTemplateConfig: async () => ({ useDefault: true, url: 'https://sso.example.com' }),
                    },
                },
            },
        },
    );
    await flushPromises();

    return { wrapper, userService, verify };
}

describe('sw-mfa-policy', () => {
    /**
     * @behavior
     * @see adr/2026-12-17-local-mfa-policy.md
     */
    it('saves only the changed requirements for local logins', async () => {
        const { wrapper, userService } = await createWrapper();
        const switches = wrapper.findAll('input[type=checkbox]');
        expect(switches.map((field) => field.element.checked)).toEqual([true, true, false]);
        expect(wrapper.find('input[type=number]').exists()).toBe(false);
        await switches[0].setValue(false);
        await switches[2].setValue(true);
        await wrapper.get('button').trigger('click');
        await flushPromises();
        expect(userService.saveMfaPolicy).toHaveBeenCalledWith(
            [
                { scope: 'admin', enabled: false },
                { scope: 'all', enabled: true },
            ],
            'verified',
        );
        wrapper.unmount();
    });

    /** @characterization */
    it('does not save when verification returns no token', async () => {
        const { wrapper, verify, userService } = await createWrapper();
        verify.mockResolvedValueOnce({ authToken: null });
        await wrapper.get('input[type=checkbox]').setValue(false);
        await wrapper.get('button').trigger('click');
        await flushPromises();
        expect(wrapper.text()).toContain('global.mfa.failed');
        expect(userService.saveMfaPolicy).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    /** @characterization */
    it('does not reauthenticate for an unchanged policy', async () => {
        const { wrapper, verify, userService } = await createWrapper();
        await wrapper.get('button').trigger('click');
        expect(verify).not.toHaveBeenCalled();
        expect(userService.saveMfaPolicy).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    /** @characterization */
    it('shows an error when the administrator would be locked out', async () => {
        const { wrapper, userService } = await createWrapper();
        userService.saveMfaPolicy.mockRejectedValueOnce(new Error());
        await wrapper.get('input[type=checkbox]').setValue(false);
        await wrapper.get('button').trigger('click');
        await flushPromises();
        expect(wrapper.text()).toContain('global.mfaPolicy.invalid');
        wrapper.unmount();
    });
});
