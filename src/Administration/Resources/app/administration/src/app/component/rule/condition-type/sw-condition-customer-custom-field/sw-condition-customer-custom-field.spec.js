/**
 * @sw-package fundamentals@after-sales
 */
import { mount } from '@vue/test-utils';
import ConditionDataProviderService from 'src/app/service/rule-condition.service';
import EntityCollection from '../../../../../core/data/entity-collection.data';

const mockCustomFields = new EntityCollection(
    '/custom-field',
    'custom_field',
    null,
    {},
    [
        {
            id: '1',
            name: '',
            config: {
                type: 'text',
                label: 'foo',
            },
            customFieldSetId: '1',
            customFieldSet: {
                name: '',
                config: {
                    label: 'bar',
                },
            },
            allowCartExpose: false,
        },
        {
            id: '2',
            name: '',
            config: {
                componentName: 'sw-field',
                type: 'text',
                label: 'foo2',
            },
            customFieldSetId: '2',
            customFieldSet: {
                name: '',
                config: {
                    label: 'bar',
                },
            },
            allowCartExpose: true,
        },
    ],
    2,
    null,
);

const customFieldSearch = jest.fn(() => Promise.resolve(mockCustomFields));

const defaultProps = () => ({
    condition: { value: { renderedField: '' } },
});

async function createWrapper(props = defaultProps()) {
    return mount(
        await wrapTestComponent('sw-condition-customer-custom-field', {
            sync: true,
        }),
        {
            props,
            global: {
                directives: {
                    popover: Shopware.Directive.getByName('popover'),
                },
                stubs: {
                    'sw-base-field': await wrapTestComponent('sw-base-field'),
                    'sw-block-field': await wrapTestComponent('sw-block-field'),
                    'sw-condition-operator-select': await wrapTestComponent('sw-condition-operator-select'),
                    'sw-contextual-field': await wrapTestComponent('sw-contextual-field'),
                    'sw-entity-single-select': await wrapTestComponent('sw-entity-single-select'),
                    'sw-form-field-renderer': await wrapTestComponent('sw-form-field-renderer'),
                    'sw-popover': await wrapTestComponent('sw-popover'),
                    'sw-popover-deprecated': await wrapTestComponent('sw-popover-deprecated', { sync: true }),
                    'sw-select-base': await wrapTestComponent('sw-select-base'),
                    'sw-select-result': await wrapTestComponent('sw-select-result'),
                    'sw-select-result-list': await wrapTestComponent('sw-select-result-list'),
                    'sw-single-select': await wrapTestComponent('sw-single-select'),
                    'sw-text-field': await wrapTestComponent('sw-text-field'),
                    'sw-text-field-deprecated': await wrapTestComponent('sw-text-field-deprecated', { sync: true }),
                    'sw-condition-value-between-date': true,
                    'sw-condition-type-select': true,
                    'sw-context-menu-item': true,
                    'sw-context-button': true,
                    'sw-field-error': true,
                    'sw-product-variant-info': true,
                    'sw-highlight-text': true,
                    'sw-loader': true,
                    'sw-inheritance-switch': true,
                    'sw-ai-copilot-badge': true,
                    'sw-help-text': true,
                    'sw-field-copyable': true,
                },
                provide: {
                    conditionDataProviderService: new ConditionDataProviderService(),
                    availableTypes: [],
                    availableGroups: [],
                    restrictedConditions: [],
                    childAssociationField: {},
                    validationService: {},
                    insertNodeIntoTree: () => ({}),
                    removeNodeFromTree: () => ({}),
                    createCondition: () => ({}),
                    conditionScopes: [],
                    unwrapAllLineItemsCondition: () => ({}),
                    repositoryFactory: {
                        create: (param) => {
                            if (param === 'custom_field') {
                                return {
                                    search: customFieldSearch,
                                };
                            }

                            return {
                                search: () => Promise.resolve(),
                                get: () => Promise.resolve(),
                            };
                        },
                    },
                },
            },
        },
    );
}

describe('components/rule/condition-type/sw-condition-customer-custom-field', () => {
    it('should render custom field options', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.find('.sw-entity-single-select .sw-select__selection').trigger('click');
        await flushPromises();

        const listElements = document.body.querySelector('.sw-select-result-list__item-list').querySelectorAll('li');

        expect(listElements.item(0).querySelector('.sw-select-result__result-item-text').textContent).toBe(' foo ');
        expect(listElements.item(0).querySelector('.sw-select-result__result-item-description').textContent).toBe('bar');

        expect(listElements.item(1).querySelector('.sw-select-result__result-item-text').textContent).toBe(' foo2 ');
        expect(listElements.item(1).querySelector('.sw-select-result__result-item-description').textContent).toBe('bar');
    });

    it('should set data on field change with known id', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.find('.sw-entity-single-select .sw-select__selection').trigger('click');
        await flushPromises();

        wrapper.vm.onFieldChange('1');

        expect(wrapper.vm.renderedField).toStrictEqual({
            allowCartExpose: false,
            config: {
                label: 'foo',
                type: 'text',
            },
            customFieldSet: {
                config: {
                    label: 'bar',
                },
                name: '',
            },
            customFieldSetId: '1',
            id: '1',
            name: '',
        });
        expect(wrapper.vm.selectedFieldSet).toBe('1');
    });

    it('should not set data on field change with unknown id', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.find('.sw-entity-single-select .sw-select__selection').trigger('click');
        await flushPromises();

        wrapper.vm.onFieldChange('3');

        expect(wrapper.vm.renderedField).toBeNull();
        expect(wrapper.vm.selectedFieldSet).toBeNull();
    });

    it('should set custom field value on input', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.find('.sw-entity-single-select .sw-select__selection').trigger('click');
        await flushPromises();

        document.body.querySelector('li:nth-of-type(2)').click();
        await flushPromises();

        expect(wrapper.find('.sw-entity-single-select__selection-text').text()).toBe('foo2');
    });

    it('should set operator field value on input', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.find('.sw-entity-single-select .sw-select__selection').trigger('click');
        await flushPromises();

        document.body.querySelector('li:nth-of-type(2)').click();
        await flushPromises();

        await wrapper.find('.sw-single-select__selection-input').trigger('click');
        await flushPromises();

        document.body.querySelector('li').click();
        await flushPromises();

        expect(wrapper.find('.sw-single-select__selection-text').text()).toBe('global.sw-condition.operator.equals');
    });

    it('should set form field value on input', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.find('.sw-entity-single-select .sw-select__selection').trigger('click');
        await flushPromises();

        document.body.querySelector('li:nth-of-type(2)').click();
        await flushPromises();

        await wrapper.find('.sw-single-select__selection-input').trigger('click');
        await flushPromises();

        document.body.querySelector('li').click();
        await flushPromises();

        await wrapper.find('.sw-form-field-renderer input').setValue('test123');
        await flushPromises();

        expect(wrapper.vm.renderedFieldValue).toBe('test123');
    });

    it.each([
        { name: 'date field', type: 'date' },
        { name: 'datetime field', type: 'datetime' },
    ])('should render between-date when operator is between: $name', async ({ type }) => {
        const wrapper = await createWrapper({
            condition: {
                value: {
                    operator: 'between',
                    renderedField: { id: '1', type, config: { type, label: 'foo' } },
                    renderedFieldValue: null,
                },
            },
        });
        await flushPromises();

        expect(wrapper.find('sw-condition-value-between-date-stub').exists()).toBe(true);
        expect(wrapper.find('.sw-form-field-renderer').exists()).toBe(false);
    });

    it('should not render between-date when operator is not between', async () => {
        const wrapper = await createWrapper({
            condition: {
                value: {
                    operator: '=',
                    renderedField: { id: '1', type: 'text', config: { type: 'text', label: 'foo' } },
                    renderedFieldValue: null,
                },
            },
        });
        await flushPromises();

        expect(wrapper.find('sw-condition-value-between-date-stub').exists()).toBe(false);
        expect(wrapper.find('.sw-form-field-renderer').exists()).toBe(true);
    });

    /**
     * Long custom field set names squeezed the field name out of the rule builder dropdown.
     * @regression
     * @see https://github.com/shopware/shopware/issues/7106
     */
    it('should truncate custom field description', async () => {
        mockCustomFields.at(0).customFieldSet.config.label = 'Customer migration custom fields (attributes)';

        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.find('.sw-entity-single-select .sw-select__selection').trigger('click');
        await flushPromises();

        const description = document.body.querySelector('.sw-select-result__result-item-description').textContent;
        expect(description).toHaveLength(20);
        expect(description.endsWith('...')).toBe(true);
    });

    /**
     * Custom fields could only be found by their technical name, not by the label merchants see.
     * @regression
     * @see https://github.com/shopware/shopware/issues/23792
     */
    it('should search custom fields by their label', async () => {
        const session = Shopware.Store.get('session');
        const previousLocale = session.currentLocale;
        const previousFallbackLocale = Shopware.Context.app.fallbackLocale;
        session.currentLocale = 'de-DE';
        Shopware.Context.app.fallbackLocale = 'en-GB';

        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.find('.sw-entity-single-select .sw-select__selection').trigger('click');
        await wrapper.find('.sw-entity-single-select input').setValue('Treue');
        await (await wrapTestComponent('sw-entity-single-select')).methods.debouncedSearch.flush();
        await flushPromises();

        session.currentLocale = previousLocale;
        Shopware.Context.app.fallbackLocale = previousFallbackLocale;

        const [criteria] = customFieldSearch.mock.calls.at(-1);
        expect(criteria.parse()).toEqual(
            expect.objectContaining({
                term: 'Treue',
                filter: [
                    Shopware.Data.Criteria.equals('customFieldSet.relations.entityName', 'customer'),
                ],
                query: [
                    { score: 250, query: Shopware.Data.Criteria.contains('config.label.de-DE', 'Treue') },
                    { score: 250, query: Shopware.Data.Criteria.contains('config.label.en-GB', 'Treue') },
                ],
            }),
        );
    });
});
