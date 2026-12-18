/**
 * @sw-package fundamentals@framework
 */
import { mount } from '@vue/test-utils';

async function createWrapper(enabled = ['admin', 'support'], useDefault = true) {
    const rules = [
        { scope: 'all', name: '' },
        { scope: 'admin', name: '' },
        { scope: 'support', name: 'Support' },
        { scope: 'sales', name: 'Sales' },
    ].map((rule) => ({ ...rule, enabled: enabled.includes(rule.scope) }));
    const userService = {
        getMfaPolicy: jest.fn().mockResolvedValue(rules),
        saveMfaPolicy: jest.fn(async (changes) =>
            rules.map((rule) => ({ ...rule, ...changes.find(({ scope }) => scope === rule.scope) })),
        ),
    };
    const verify = jest.fn().mockResolvedValue({ authToken: { access: 'verified' } });
    const wrapper = mount(
        {
            components: { Policy: await wrapTestComponent('sw-mfa-policy', { sync: true }) },
            data: () => ({ error: '' }),
            template: '<div><Policy ref="policy" /><button class="save" @click="save">Save</button>{{ error }}</div>',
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
                },
                provide: {
                    userService,
                    userVerificationService: { verify },
                    loginService: {
                        getLoginTemplateConfig: async () => ({ useDefault, url: 'https://sso.example.com' }),
                    },
                },
            },
        },
    );
    await flushPromises();

    async function save() {
        await wrapper.get('.save').trigger('click');
        await flushPromises();
    }

    return { wrapper, userService, verify, save };
}

describe('sw-mfa-policy', () => {
    /**
     * @behavior
     * @see adr/2026-12-17-local-mfa-policy.md
     */
    it('combines all administrators with multiple roles and saves only changed scopes', async () => {
        const { wrapper, userService, save } = await createWrapper(['support']);
        expect(wrapper.get('input[value=selected]').element.checked).toBe(true);
        expect(wrapper.get('input[type=checkbox]').element.checked).toBe(false);
        expect(wrapper.text()).toContain('Support');

        await wrapper.get('input[type=checkbox]').setValue(true);
        await wrapper.get('.mt-select-selection-list__input').trigger('click');
        await flushPromises();
        const options = wrapper.findAll('.mt-select-result');
        expect(options.map((option) => option.text())).toEqual(['Support', 'Sales']);
        await options[1].trigger('click');
        await save();
        expect(userService.saveMfaPolicy).toHaveBeenCalledWith(
            [
                { scope: 'admin', enabled: true },
                { scope: 'sales', enabled: true },
            ],
            'verified',
        );
        await save();
        expect(userService.saveMfaPolicy).toHaveBeenCalledTimes(1);
    });

    /**
     * @behavior
     * @see adr/2026-12-17-local-mfa-policy.md
     */
    it('replaces the group selection when saving all users', async () => {
        const { wrapper, userService, save } = await createWrapper();
        await wrapper.get('input[value=all]').setValue();
        expect(wrapper.find('input[type=checkbox]').exists()).toBe(false);
        expect(wrapper.find('.mt-select-selection-list__input').exists()).toBe(false);
        await save();
        expect(userService.saveMfaPolicy).toHaveBeenCalledWith(
            [
                { scope: 'all', enabled: true },
                { scope: 'admin', enabled: false },
                { scope: 'support', enabled: false },
            ],
            'verified',
        );
    });

    /**
     * @behavior
     * @see adr/2026-12-17-local-mfa-policy.md
     */
    it('keeps roles when switching back before saving and allows roles alone', async () => {
        const { wrapper, userService, save } = await createWrapper();
        await wrapper.get('input[value=all]').setValue();
        await wrapper.get('input[value=selected]').setValue();
        expect(wrapper.text()).toContain('Support');
        expect(wrapper.get('input[type=checkbox]').element.checked).toBe(true);

        await wrapper.get('input[type=checkbox]').setValue(false);
        await save();
        expect(userService.saveMfaPolicy).toHaveBeenCalledWith([{ scope: 'admin', enabled: false }], 'verified');
        expect(wrapper.get('input[value=selected]').element.checked).toBe(true);
        expect(wrapper.text()).toContain('Support');
    });

    /**
     * @behavior
     * @see adr/2026-12-17-local-mfa-policy.md
     */
    it('can narrow all users to administrators alone', async () => {
        const { wrapper, userService, save } = await createWrapper(['all']);
        await wrapper.get('input[value=selected]').setValue();
        await wrapper.get('input[type=checkbox]').setValue(true);
        await save();
        expect(userService.saveMfaPolicy).toHaveBeenCalledWith(
            [
                { scope: 'all', enabled: false },
                { scope: 'admin', enabled: true },
            ],
            'verified',
        );
    });

    /**
     * @behavior
     * @see adr/2026-12-17-local-mfa-policy.md
     */
    it('requires an explicit choice to make MFA optional when the last group is removed', async () => {
        const { wrapper, verify, userService, save } = await createWrapper(['admin']);
        await wrapper.get('input[type=checkbox]').setValue(false);
        await save();
        expect(wrapper.text()).toContain('global.mfaPolicy.emptySelection');
        expect(verify).not.toHaveBeenCalled();
        expect(userService.saveMfaPolicy).not.toHaveBeenCalled();

        await wrapper.get('input[value=optional]').setValue();
        await save();
        expect(userService.saveMfaPolicy).toHaveBeenCalledWith([{ scope: 'admin', enabled: false }], 'verified');
    });

    /** @characterization */
    it('hides the policy on SSO-only installations', async () => {
        const { wrapper, userService } = await createWrapper([], false);
        expect(wrapper.find('.sw-mfa-policy').exists()).toBe(false);
        expect(userService.getMfaPolicy).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('does not save when verification returns no token', async () => {
        const { wrapper, verify, userService, save } = await createWrapper();
        verify.mockResolvedValueOnce({ authToken: null });
        await wrapper.get('input[type=checkbox]').setValue(false);
        await save();
        expect(wrapper.text()).toContain('global.mfa.failed');
        expect(userService.saveMfaPolicy).not.toHaveBeenCalled();
    });

    /** @characterization */
    it.each([
        [[], 'optional'],
        [['admin', 'support'], 'selected'],
        [['all', 'admin', 'support'], 'all'],
    ])('does not reauthenticate or rewrite unchanged scopes %j', async (enabled, audience) => {
        const { wrapper, verify, userService, save } = await createWrapper(enabled);
        expect(wrapper.get(`input[value=${audience}]`).element.checked).toBe(true);
        await save();
        expect(verify).not.toHaveBeenCalled();
        expect(userService.saveMfaPolicy).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('shows an error when the administrator would be locked out', async () => {
        const { wrapper, userService, save } = await createWrapper();
        userService.saveMfaPolicy.mockRejectedValueOnce(new Error());
        await wrapper.get('input[value=all]').setValue();
        await save();
        expect(wrapper.text()).toContain('global.mfaPolicy.invalid');
    });
});
