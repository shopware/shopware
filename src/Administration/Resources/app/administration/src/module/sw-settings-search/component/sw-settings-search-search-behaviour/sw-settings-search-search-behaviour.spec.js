/**
 * @sw-package inventory
 */
import { mount } from '@vue/test-utils';

async function createWrapper(privileges = []) {
    return mount(
        await wrapTestComponent('sw-settings-search-search-behaviour', {
            sync: true,
        }),
        {
            props: {
                searchBehaviourConfigs: {
                    andLogic: true,
                    minSearchLength: 2,
                },
            },

            global: {
                renderStubDefaultSlot: true,
                mocks: {
                    $route: {
                        query: {
                            page: 1,
                            limit: 25,
                        },
                    },
                },

                provide: {
                    validationService: {},
                    acl: {
                        can: (identifier) => {
                            if (!identifier) {
                                return true;
                            }

                            return privileges.includes(identifier);
                        },
                    },
                },

                stubs: {
                    'sw-base-field': await wrapTestComponent('sw-base-field'),
                    'sw-field-error': true,
                    'sw-text-field': await wrapTestComponent('sw-text-field'),
                    'sw-text-field-deprecated': await wrapTestComponent('sw-text-field-deprecated', { sync: true }),
                    'sw-contextual-field': await wrapTestComponent('sw-contextual-field'),
                    'sw-block-field': await wrapTestComponent('sw-block-field'),
                    'sw-help-text': true,
                    'sw-field-copyable': true,
                    'sw-inheritance-switch': true,
                    'sw-ai-copilot-badge': true,
                },

                attachTo: document.body,
            },
        },
    );
}

describe('module/sw-settings-search/component/sw-settings-search-search-behaviour', () => {
    it('should not be able to change the behaviour search which includes and, or', async () => {
        const wrapper = await createWrapper(['product_search_config.viewer']);
        await flushPromises();
        const orBehaviourElement = wrapper.find('.sw-settings-search__search-behaviour-condition').findAll('input').at(0);
        expect(orBehaviourElement.attributes().disabled).toBeDefined();

        const andBehaviourElement = wrapper.find('.sw-settings-search__search-behaviour-condition').findAll('input').at(1);
        expect(andBehaviourElement.attributes().disabled).toBeDefined();

        const minSearchLengthElement = wrapper.findByLabel('sw-settings-search.generalTab.labelMinimalSearchTerm');
        expect(minSearchLengthElement.attributes().disabled).toBeDefined();

        await orBehaviourElement.trigger('click');
        expect(orBehaviourElement.element.checked).toBeFalsy();
        expect(wrapper.vm.searchBehaviourConfigs.andLogic).toBe(true);
    });

    it('should change the behaviour search to the broad search (OR) option', async () => {
        const wrapper = await createWrapper(['product_search_config.editor']);
        await flushPromises();

        const orBehaviourElement = wrapper.find('.sw-settings-search__search-behaviour-condition').findAll('input').at(0);
        await orBehaviourElement.trigger('click');
        await orBehaviourElement.trigger('change');

        expect(wrapper.props('searchBehaviourConfigs').andLogic).toBe(false);
    });

    it('should offer the broad search (OR) option before the exact search (AND) option', async () => {
        const wrapper = await createWrapper(['product_search_config.viewer']);
        await flushPromises();

        expect(wrapper.vm.conditionsOptions).toEqual([
            expect.objectContaining({
                value: false,
                name: 'sw-settings-search.generalTab.labelSearchOrCondition',
                description: 'sw-settings-search.generalTab.textSearchOrConditionExplain',
            }),
            expect.objectContaining({
                value: true,
                name: 'sw-settings-search.generalTab.labelSearchAndCondition',
                description: 'sw-settings-search.generalTab.textSearchAndConditionExplain',
            }),
        ]);
    });

    it('should be able to change minimal search term length between limit value', async () => {
        const wrapper = await createWrapper(['product_search_config.editor']);
        await flushPromises();

        expect(wrapper.vm.searchBehaviourConfigs.minSearchLength).toBe(2);

        const minSearchLengthElement = wrapper.findByLabel('sw-settings-search.generalTab.labelMinimalSearchTerm');
        await minSearchLengthElement.setValue(3);
        await minSearchLengthElement.trigger('change');
        expect(wrapper.vm.searchBehaviourConfigs.minSearchLength).toBe(3);

        // take the max value if the current value bigger than the max value.
        await minSearchLengthElement.setValue(21);
        await minSearchLengthElement.trigger('change');
        expect(wrapper.vm.searchBehaviourConfigs.minSearchLength).toBe(20);

        // take the min value if the current value smaller than the min value.
        await minSearchLengthElement.setValue(0);
        await minSearchLengthElement.trigger('change');
        expect(wrapper.vm.searchBehaviourConfigs.minSearchLength).toBe(1);
    });
});
