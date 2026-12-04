/**
 * @sw-package discovery
 */

import { mount } from '@vue/test-utils';
import 'src/module/sw-sales-channel/service/sales-channel-favorites.service';

interface MaintenancePassword {
    isEnabled: boolean;
    isSet: boolean;
    value: string;
    error: { code: string } | null;
}

const STOREFRONT_SALES_CHANNEL_TYPE_ID = '8a243080f92e4c719546314b577cf82b';

async function createWrapper(maintenancePassword: MaintenancePassword) {
    return mount(await wrapTestComponent('sw-sales-channel-detail-base', { sync: true }), {
        global: {
            stubs: {
                'mt-card': { template: '<div class="mt-card"><slot></slot></div>' },
                'sw-container': { template: '<div class="sw-container"><slot></slot></div>' },
                'sw-text-field': true,
                'mt-number-field': true,
                'sw-entity-single-select': true,
                'sw-single-select': true,
                'sw-sales-channel-defaults-select': true,
                'router-link': true,
                'sw-radio-field': true,
                'sw-multi-tag-ip-select': true,
                'sw-select-number-field': true,
                'sw-select-field': true,
                'sw-help-text': true,
                'sw-sales-channel-detail-hreflang': true,
                'sw-sales-channel-detail-domains': true,
                'sw-agentic-commerce-tracking-config': true,
                'sw-category-tree-field': true,
                'mt-select': true,
                'sw-custom-field-set-renderer': true,
                'sw-form-field-renderer': true,
                'mt-banner': true,
                'sw-sales-channel-measurement': true,
                'sw-time-ago': true,
            },
            provide: {
                salesChannelService: {},
                productExportService: {},
                knownIpsService: { getKnownIps: () => Promise.resolve() },
                systemConfigApiService: {
                    getConfig: () => Promise.resolve([]),
                    getValues: () => Promise.resolve({}),
                    saveValues: () => Promise.resolve(),
                },
                repositoryFactory: {
                    create: () => ({
                        search: () => Promise.resolve([]),
                        get: () => Promise.resolve(null),
                        delete: () => Promise.resolve(),
                    }),
                },
            },
            mocks: {
                $router: { resolve: () => ({ href: '/' }) },
            },
        },
        props: {
            salesChannel: { typeId: STOREFRONT_SALES_CHANNEL_TYPE_ID },
            productExport: {},
            customFieldSets: [],
            maintenancePassword,
        },
    });
}

function setAclRoles(roles: string[]) {
    // @ts-expect-error - activeAclRoles is an untyped test global
    global.activeAclRoles = roles;
}

const PROTECTION_SWITCH = '.mt-switch input[aria-label="sw-sales-channel.detail.maintenancePasswordEnabled"]';
const PASSWORD_FIELD = 'input[name="sw-field--maintenancePassword-value"]';
const STORED_HINT = '.sw-sales-channel-detail-base__maintenance-password-stored-hint';

describe('src/module/sw-sales-channel/view/sw-sales-channel-detail-base/maintenance-password', () => {
    beforeAll(() => {
        // eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- registers a test-only service
        Shopware.Service().register('timezoneService', () => ({
            getTimezoneOptions: () => [{ label: 'UTC', value: 'UTC' }],
        }));
    });

    beforeEach(() => {
        Shopware.Store.get('session').setCurrentUser({ id: '8fe88c269c214ea68badf7ebe678ab96' } as Entity<'user'>);
        setAclRoles([]);
    });

    it('should disable the password protection switch and the password field without editor privilege', async () => {
        const wrapper = await createWrapper({ isEnabled: true, isSet: false, value: '', error: null });

        expect(wrapper.get(PROTECTION_SWITCH).attributes().disabled).toBeDefined();
        expect(wrapper.get(PASSWORD_FIELD).attributes().disabled).toBeDefined();
    });

    it('should enable the password protection switch and the password field with editor privilege', async () => {
        setAclRoles(['sales_channel.editor']);

        const wrapper = await createWrapper({ isEnabled: true, isSet: false, value: '', error: null });

        expect(wrapper.get(PROTECTION_SWITCH).attributes().disabled).toBeUndefined();
        expect(wrapper.get(PASSWORD_FIELD).attributes().disabled).toBeUndefined();
    });

    it('should hide the password field while the protection is disabled', async () => {
        const wrapper = await createWrapper({ isEnabled: false, isSet: false, value: '', error: null });

        expect(wrapper.find(PASSWORD_FIELD).exists()).toBe(false);
    });

    it.each([
        ['required when no password is stored', false, true],
        ['optional when a password is stored', true, false],
    ])('should make the password field %s', async (_, isSet, required) => {
        const wrapper = await createWrapper({ isEnabled: true, isSet, value: '', error: null });

        const inputId = wrapper.get(PASSWORD_FIELD).attributes('id');

        expect(wrapper.get(`label[for="${inputId}"]`).classes('is--required')).toBe(required);
    });

    it.each([
        ['show', true],
        ['hide', false],
    ])('should %s the hint about deleting the stored password', async (_, isSet) => {
        const wrapper = await createWrapper({ isEnabled: isSet, isSet, value: '', error: null });

        expect(wrapper.find(STORED_HINT).exists()).toBe(isSet);
    });

    it('should emit a cleared password without mutating the prop when the protection is disabled', async () => {
        setAclRoles(['sales_channel.editor']);
        const maintenancePassword = { isEnabled: true, isSet: true, value: 'a-valid-password', error: { code: 'x' } };
        const wrapper = await createWrapper(maintenancePassword);

        await wrapper.get(PROTECTION_SWITCH).setValue(false);

        expect(wrapper.emitted('update:maintenance-password')).toEqual([
            [{ isEnabled: false, isSet: true, value: '', error: null }],
        ]);
        expect(maintenancePassword).toEqual({
            isEnabled: true,
            isSet: true,
            value: 'a-valid-password',
            error: { code: 'x' },
        });
    });

    it('should emit the enabled protection', async () => {
        setAclRoles(['sales_channel.editor']);
        const wrapper = await createWrapper({ isEnabled: false, isSet: false, value: '', error: null });

        await wrapper.get(PROTECTION_SWITCH).setValue(true);

        expect(wrapper.emitted('update:maintenance-password')).toEqual([
            [{ isEnabled: true, isSet: false, value: '', error: null }],
        ]);
    });

    it('should emit the typed password and reset the error without mutating the prop', async () => {
        setAclRoles(['sales_channel.editor']);
        const maintenancePassword = { isEnabled: true, isSet: false, value: '', error: { code: 'x' } };
        const wrapper = await createWrapper(maintenancePassword);

        await wrapper.get(PASSWORD_FIELD).setValue('a-valid-password');

        expect(wrapper.emitted('update:maintenance-password')).toEqual([
            [{ isEnabled: true, isSet: false, value: 'a-valid-password', error: null }],
        ]);
        expect(maintenancePassword.value).toBe('');
    });
});
