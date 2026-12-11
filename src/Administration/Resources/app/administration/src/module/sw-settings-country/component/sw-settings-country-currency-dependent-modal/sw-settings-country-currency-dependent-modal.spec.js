/**
 * @sw-package fundamentals@discovery
 */
import { mount } from '@vue/test-utils';

async function createWrapper(privileges = [], isBasedItem = true, menuOptions = [{}]) {
    // const localVue = createLocalVue();
    // localVue.directive('tooltip', {});

    return mount(
        await wrapTestComponent('sw-settings-country-currency-dependent-modal', {
            sync: true,
        }),
        {
            props: {
                currencyDependsValue: [
                    {
                        enabled: isBasedItem,
                        currencyId: '49a246dca3f245e6b83b8b3255c90038',
                        amount: 1,
                        extensions: [],
                    },
                ],
                countryId: '',
                userConfig: {},
                userConfigValues: {},
                menuOptions,
                taxFreeType: '',
                isLoading: '',
            },

            global: {
                renderStubDefaultSlot: true,
                provide: {
                    repositoryFactory: {
                        create: () => ({
                            search: () => {
                                return Promise.resolve([]);
                            },
                        }),
                    },
                    acl: {
                        can: (identifier) => {
                            if (!identifier) {
                                return true;
                            }

                            return privileges.includes(identifier);
                        },
                    },
                    feature: {
                        isActive: () => true,
                    },
                },

                stubs: {
                    'sw-modal': {
                        template: '<div class="sw-modal"><slot></slot><slot name="modal-footer"></slot></div>',
                    },
                    'sw-data-grid': {
                        props: ['dataSource', 'columns'],
                        template: `
                    <div class="sw-data-grid-stub">
                    <template v-for="item in dataSource">
                        <slot name="column-currencyId" v-bind="{ item }"></slot>
                        <slot name="column-amount" v-bind="{ item }"></slot>
                        <slot name="column-enabled" v-bind="{ item }"></slot>
                        <slot name="actions" v-bind="{ item }"></slot>
                    </template>
                    </div>
                `,
                    },
                    'sw-context-menu-item': true,
                    'mt-number-field': true,
                    'sw-settings-country-currency-hamburger-menu': true,
                },
            },
        },
    );
}

describe('module/sw-settings-country/component/sw-settings-country-currency-dependent-modal', () => {
    it('should able to show right column on grid', async () => {
        const wrapper = await createWrapper();
        await flushPromises();
        const modalGrid = wrapper.findComponent('.sw-data-grid-stub');

        expect(modalGrid.props().columns).toStrictEqual([
            {
                inlineEdit: 'string',
                label: '',
                primary: true,
                property: 'currencyId',
            },
            {
                inlineEdit: 'string',
                label: 'sw-settings-country.detail.taxFreeFrom',
                primary: true,
                property: 'amount',
            },
            {
                inlineEdit: 'string',
                label: 'sw-settings-country.detail.baseCurrency',
                property: 'enabled',
            },
        ]);
    });

    it('should able to show right data on grid', async () => {
        const wrapper = await createWrapper();
        await flushPromises();
        const modalGrid = wrapper.findComponent('.sw-data-grid-stub');

        expect(modalGrid.props().dataSource).toStrictEqual([
            {
                enabled: true,
                currencyId: '49a246dca3f245e6b83b8b3255c90038',
                amount: 1,
                extensions: [],
            },
        ]);
    });

    it('should be disabled the context menu delete button', async () => {
        const wrapper = await createWrapper(['country.editor']);
        await flushPromises();
        const contextMenuDelete = wrapper.find('sw-context-menu-item-stub');

        expect(contextMenuDelete.attributes().disabled).toBeTruthy();
    });

    it('should be enabled the context menu delete button', async () => {
        const wrapper = await createWrapper(['country.editor'], false);
        await flushPromises();
        const contextMenuDelete = wrapper.find('sw-context-menu-item-stub');

        expect(contextMenuDelete.attributes().disabled).toBeFalsy();
    });

    it('should check the base currency radio button', async () => {
        const wrapper = await createWrapper(['country.editor']);
        await flushPromises();
        const radioButton = wrapper.get('.sw-settings-country-currency-dependent-modal__base-currency input');
        expect(radioButton.element.checked).toBe(true);
        expect(radioButton.element.disabled).toBe(false);
    });

    it('should make a dependent currency the base currency', async () => {
        const wrapper = await createWrapper(['country.editor'], false);
        await flushPromises();
        const radioButton = wrapper.get('.sw-settings-country-currency-dependent-modal__base-currency input');
        expect(radioButton.element.checked).toBe(false);

        await radioButton.setChecked();

        expect(wrapper.props('currencyDependsValue')[0].enabled).toBe(true);
    });

    it('should not change the base currency without edit permission', async () => {
        const wrapper = await createWrapper();
        await flushPromises();
        const radioButton = wrapper.get('.sw-settings-country-currency-dependent-modal__base-currency input');
        expect(radioButton.element.disabled).toBe(true);
    });

    it('should be show buttons at the modal footer', async () => {
        const wrapper = await createWrapper(['country.editor']);
        await flushPromises();
        const cancelButton = wrapper.find('.sw-settings-country-currency-dependent-modal__cancel-button');
        const saveButton = wrapper.find('.sw-settings-country-currency-dependent-modal__save-button');
        expect(cancelButton.isVisible()).toBeTruthy();
        expect(saveButton.isVisible()).toBeTruthy();
    });

    /**
     * The currency column was empty when a currency had no name in the Admin language.
     * @regression
     * @see https://github.com/shopware/shopware/issues/1519
     */
    it('should name a currency with its translated name', async () => {
        const wrapper = await createWrapper(['country.editor'], true, [
            { id: '49a246dca3f245e6b83b8b3255c90038', name: null, translated: { name: 'Euro' } },
        ]);
        await flushPromises();

        expect(wrapper.find('.sw-settings-country-currency-dependent-modal__inheritance-wrapper label').text()).toBe('Euro');
    });
});
