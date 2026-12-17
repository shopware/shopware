/**
 * @sw-package fundamentals@framework
 */
import { mount } from '@vue/test-utils';

async function createWrapper() {
    const rules = [
        { scope: 'admin', name: '', minutes: 0 },
        { scope: 'role', name: 'Support', minutes: 10080 },
        { scope: 'all', name: '', minutes: null },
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
                    'sw-container': { template: '<div><slot /></div>' },
                    'mt-switch': {
                        props: ['modelValue'],
                        template: `<input type="checkbox" :checked="modelValue" @change="$emit('update:modelValue', $event.target.checked)">`,
                    },
                    'mt-select': true,
                    'mt-number-field': {
                        props: ['modelValue'],
                        template: `<input type="number" :value="modelValue" @input="$emit('update:modelValue', Number($event.target.value))">`,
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
    it('distinguishes every login from an optional factor and converts days to minutes', async () => {
        const { wrapper, userService } = await createWrapper();
        const switches = wrapper.findAll('input[type=checkbox]');
        const ages = wrapper.findAll('input[type=number]');
        expect(switches[0].element.checked).toBe(true);
        expect(ages[0].element.value).toBe('0');
        expect(ages[1].element.value).toBe('7');
        expect(switches[2].element.checked).toBe(false);
        await switches[0].setValue(false);
        await ages[1].setValue(2);
        await wrapper.get('button').trigger('click');
        await flushPromises();
        expect(userService.saveMfaPolicy).toHaveBeenCalledWith(
            [
                { scope: 'admin', minutes: null },
                { scope: 'role', minutes: 2880 },
            ],
            'verified',
        );
    });

    it('does not save when verification returns no token', async () => {
        const { wrapper, verify, userService } = await createWrapper();
        verify.mockResolvedValueOnce({ authToken: null });
        await wrapper.get('input[type=number]').setValue(10);
        await wrapper.get('button').trigger('click');
        await flushPromises();
        expect(wrapper.text()).toContain('global.mfa.failed');
        expect(userService.saveMfaPolicy).not.toHaveBeenCalled();
    });

    it('does not reauthenticate for an unchanged policy or submit a negative age', async () => {
        const { wrapper, verify, userService } = await createWrapper();
        await wrapper.get('button').trigger('click');
        expect(verify).not.toHaveBeenCalled();
        await wrapper.get('input[type=number]').setValue(-1);
        await wrapper.get('button').trigger('click');
        await flushPromises();
        expect(wrapper.text()).toContain('global.mfaPolicy.invalid');
        expect(userService.saveMfaPolicy).not.toHaveBeenCalled();
    });
});
