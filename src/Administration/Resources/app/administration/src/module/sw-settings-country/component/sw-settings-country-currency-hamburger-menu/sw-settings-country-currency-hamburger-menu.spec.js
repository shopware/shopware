/**
 * @sw-package fundamentals@discovery
 */
import { mount } from '@vue/test-utils';

async function createWrapper(privileges = [], options = [{}]) {
    return mount(
        await wrapTestComponent('sw-settings-country-currency-hamburger-menu', {
            sync: true,
        }),
        {
            props: {
                isLoading: false,
                options,
            },
            global: {
                renderStubDefaultSlot: true,
                directives: {
                    tooltip: {},
                },
                provide: {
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
                    'sw-context-button': await wrapTestComponent('sw-context-button'),
                    'sw-context-menu': await wrapTestComponent('sw-context-menu'),
                    'mt-floating-ui': true,
                    'mt-checkbox': {
                        template: '<div class="checkbox"></div>',
                    },
                    'router-link': true,
                    'mt-loader': true,
                },
            },
        },
    );
}

describe('module/sw-settings-country/component/sw-settings-country-currency-hamburger-menu', () => {
    it('should able to show hamburger menu', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.find('.sw-settings-country-currency-hamburger-menu__button').trigger('click');
        await flushPromises();
        const hamburgerButton = wrapper.find('.sw-settings-country-currency-hamburger-menu__wrapper');
        expect(hamburgerButton.isVisible()).toBeTruthy();

        const hamburgerItem = wrapper.findAll('.sw-settings-country-currency-hamburger-menu__item');
        expect(hamburgerItem).toHaveLength(wrapper.props().options.length);
    });

    it('should able to edit on hamburger menu', async () => {
        const wrapper = await createWrapper(['country.editor']);
        await flushPromises();

        await wrapper.find('.sw-settings-country-currency-hamburger-menu__button').trigger('click');
        await flushPromises();
        const hamburgerButton = wrapper.find('.sw-settings-country-currency-hamburger-menu__wrapper');
        expect(hamburgerButton.isVisible()).toBeTruthy();

        const hamburgerItem = wrapper.findAll('.sw-settings-country-currency-hamburger-menu__item');
        expect(hamburgerItem).toHaveLength(wrapper.props().options.length);
        expect(hamburgerItem.at(0).find('.checkbox').attributes().disabled).toBeUndefined();
    });

    it('should not able to edit on hamburger menu', async () => {
        const wrapper = await createWrapper(['country.viewer']);
        await flushPromises();

        await wrapper.find('.sw-settings-country-currency-hamburger-menu__button').trigger('click');
        await flushPromises();
        const hamburgerButton = wrapper.find('.sw-settings-country-currency-hamburger-menu__wrapper');
        expect(hamburgerButton.isVisible()).toBeTruthy();

        const hamburgerItem = wrapper.findAll('.sw-settings-country-currency-hamburger-menu__item');
        expect(hamburgerItem).toHaveLength(wrapper.props().options.length);
        expect(hamburgerItem.at(0).find('.checkbox').attributes().disabled).toBe('true');
    });

    /**
     * The checkbox label was empty when a currency had no name in the Admin language.
     * @regression
     * @see https://github.com/shopware/shopware/issues/1519
     */
    it('should label the checkbox with the translated currency name', async () => {
        const wrapper = await createWrapper(
            ['country.editor'],
            [
                { id: 'currencyId', name: null, translated: { name: 'Euro' } },
            ],
        );
        await flushPromises();

        await wrapper.find('.sw-settings-country-currency-hamburger-menu__button').trigger('click');
        await flushPromises();

        expect(wrapper.find('.checkbox').attributes('label')).toBe('Euro');
    });
});
