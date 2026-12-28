/**
 * @sw-package fundamentals@after-sales
 */
import { mount } from '@vue/test-utils';
import ConditionDataProviderService from 'src/app/service/rule-condition.service';
import ruleConditionsConfig from '../_mocks/ruleConditionsConfig.json';

const responses = global.repositoryFactoryMock.responses;

const categories = [
    { name: 'Jackets', breadcrumb: ['Ladies', 'Jackets'] },
    { name: 'Jackets', breadcrumb: ['Gents', 'Jackets'] },
    { name: 'Jackets', breadcrumb: ['Kids', 'Jackets'] },
    { name: 'Without breadcrumb' },
    { name: 'Empty breadcrumb', breadcrumb: [] },
    { name: 'Empty object breadcrumb', breadcrumb: {} },
    { name: 'Jacken', breadcrumb: ['Damen', 'Jacken'], translated: { breadcrumb: ['Damen', 'Jacken'] } },
];

responses.addResponse({
    method: 'Post',
    url: '/search/currency',
    status: 200,
    response: {
        data: [],
    },
});

responses.addResponse({
    method: 'Post',
    url: '/search/customer-group',
    status: 200,
    response: {
        data: [
            {
                attributes: {
                    id: 'g.a',
                },
                id: 'g.a',
                relationships: [],
            },
            {
                attributes: {
                    id: 'g.b',
                },
                id: 'g.b',
                relationships: [],
            },
        ],
        meta: {
            total: 2,
        },
    },
});

responses.addResponse({
    method: 'Post',
    url: '/search/category',
    status: 200,
    response: {
        data: categories.map((attributes, index) => ({
            id: `category-${index}`,
            type: 'category',
            attributes,
            relationships: [],
        })),
        meta: {
            total: categories.length,
        },
    },
});

async function createWrapper(condition = {}, component = 'sw-condition-generic', mocks = {}) {
    condition.getEntityName = () => 'rule_condition';

    const conditionDataProviderService = new ConditionDataProviderService();
    conditionDataProviderService.addCondition(condition.type, {
        ...condition,
        component,
    });

    return mount(await wrapTestComponent(component, { sync: true }), {
        attachTo: document.body,
        props: {
            condition,
            isDisabled: false,
        },
        global: {
            mocks,
            renderStubDefaultSlot: true,
            stubs: {
                'sw-condition-operator-select': await wrapTestComponent('sw-condition-operator-select'),
                'sw-base-field': await wrapTestComponent('sw-base-field'),
                'sw-text-field': await wrapTestComponent('sw-text-field'),
                'sw-text-field-deprecated': await wrapTestComponent('sw-text-field-deprecated', { sync: true }),
                'sw-contextual-field': await wrapTestComponent('sw-contextual-field'),
                'sw-block-field': await wrapTestComponent('sw-block-field'),
                'sw-select-base': await wrapTestComponent('sw-select-base'),
                'sw-single-select': await wrapTestComponent('sw-single-select'),
                'sw-multi-select': await wrapTestComponent('sw-multi-select'),
                'sw-entity-multi-select': await wrapTestComponent('sw-entity-multi-select'),
                'sw-entity-multi-id-select': await wrapTestComponent('sw-entity-multi-id-select'),
                'sw-select-result': await wrapTestComponent('sw-select-result'),
                'sw-select-result-list': await wrapTestComponent('sw-select-result-list'),
                'sw-select-selection-list': await wrapTestComponent('sw-select-selection-list'),
                'sw-form-field-renderer': await wrapTestComponent('sw-form-field-renderer'),
                'sw-condition-unit-menu': await wrapTestComponent('sw-condition-unit-menu', { sync: true }),
                'sw-number-field-deprecated': await wrapTestComponent('sw-number-field-deprecated', { sync: true }),
                'sw-condition-value-between-date': true,
                'sw-context-button': true,
                'sw-context-menu-item': true,
                'sw-field-error': true,
                'sw-condition-type-select': true,
                'sw-loader': true,
                'sw-label': true,
                'sw-highlight-text': await wrapTestComponent('sw-highlight-text'),
                'sw-popover': await wrapTestComponent('sw-popover'),
                'sw-popover-deprecated': {
                    template: '<div class="sw-popover"><slot></slot></div>',
                },
                'mt-floating-ui': {
                    props: ['isOpened'],
                    template: '<div><slot v-if="isOpened"></slot></div>',
                },
                'sw-multi-tag-select': await wrapTestComponent('sw-multi-tag-select'),
                'sw-ai-copilot-badge': true,
                'sw-help-text': true,
                'sw-product-variant-info': true,
                'sw-inheritance-switch': true,
                'sw-field-copyable': true,
            },
            provide: {
                conditionDataProviderService,
                ruleConditionsConfigApiService: {
                    load: () => Promise.resolve(),
                },
                availableTypes: [],
                availableGroups: [],
                childAssociationField: {},
                validationService: {},
                insertNodeIntoTree: () => ({}),
                removeNodeFromTree: () => ({}),
                createCondition: () => ({}),
                conditionScopes: [],
                unwrapAllLineItemsCondition: () => ({}),
            },
        },
    });
}

Shopware.Service().register('timezoneService', () => ({
    getTimezoneOptions: () => [
        { label: 'UTC', value: 'UTC' },
        { label: '(UTC +01:00) Europe/Berlin', value: 'Europe/Berlin' },
    ],
}));

describe('components/rule/condition-type/sw-condition-generic', () => {
    beforeEach(() => {
        Shopware.Store.get('ruleConditionsConfig').config = ruleConditionsConfig;
    });

    it('should render fields and set condition values on change', async () => {
        const wrapper = await createWrapper({
            type: 'customerCustomerGroup',
        });
        await flushPromises();

        expect(wrapper.vm.condition.value.operator).toBeUndefined();
        expect(wrapper.vm.condition.value.customerGroupIds).toBeUndefined();
        expect(wrapper.vm.values.customerGroupIds).toEqual([]);

        await wrapper.get('.sw-single-select .sw-select__selection').trigger('click');
        await flushPromises();

        await wrapper.get('.sw-select-option--1').trigger('click');

        expect(wrapper.vm.condition.value.operator).toBe('!=');

        await wrapper.get('.sw-entity-multi-select .sw-select__selection').trigger('click');
        await flushPromises();

        await wrapper.get('.sw-select-option--0').trigger('click');
        await wrapper.get('.sw-select-option--1').trigger('click');

        expect(wrapper.vm.condition.value.customerGroupIds).toEqual(expect.arrayContaining(['g.a', 'g.b']));
        expect(wrapper.vm.values.customerGroupIds).toEqual(expect.arrayContaining(['g.a', 'g.b']));
    });

    it('should render condition with null operator', async () => {
        const wrapper = await createWrapper({
            type: 'customerShippingStreet',
        });
        await flushPromises();

        expect(wrapper.vm.condition.value.operator).toBeUndefined();
        expect(wrapper.vm.condition.value.streetName).toBeUndefined();

        await wrapper.get('.sw-single-select .sw-select__selection').trigger('click');
        await flushPromises();

        await wrapper.get('.sw-select-option--2').trigger('click');
        await flushPromises();

        expect(wrapper.vm.condition.value.operator).toBe('empty');
    });

    it('should render condition with bool value', async () => {
        const wrapper = await createWrapper({
            type: 'customerDifferentAddresses',
        });
        await flushPromises();

        expect(wrapper.vm.condition.value.isDifferent).toBeUndefined();

        await wrapper.get('.mt-select .mt-select__selection').trigger('click');
        await flushPromises();

        await wrapper.get('.mt-select-option--0').trigger('click');
        await flushPromises();

        expect(wrapper.vm.condition.value.isDifferent).toBeTruthy();

        await wrapper.get('.mt-select .mt-select__selection').trigger('click');
        await wrapper.get('.mt-select-option--1').trigger('click');
        await flushPromises();

        expect(wrapper.vm.condition.value.isDifferent).toBeFalsy();
    });

    it('should render condition with single select', async () => {
        const wrapper = await createWrapper({
            type: 'cartTaxDisplay',
        });
        await flushPromises();

        expect(wrapper.vm.condition.value.taxDisplay).toBeUndefined();

        await wrapper.get('.mt-select .mt-select__selection').trigger('click');
        await flushPromises();

        await wrapper.get('.mt-select-option--0').trigger('click');
        await flushPromises();

        expect(wrapper.vm.condition.value.taxDisplay).toBe('gross');

        await wrapper.get('.mt-select .mt-select__selection').trigger('click');
        await wrapper.get('.mt-select-option--1').trigger('click');
        await flushPromises();

        expect(wrapper.vm.condition.value.taxDisplay).toBe('net');
    });

    /**
     * @behavior
     * @see adr/2022-05-23-rule-condition-field-abstraction.md
     */
    it('should show, clear and select the time zone of a condition', async () => {
        const condition = {
            type: 'dayOfWeek',
            value: { operator: '=', dayOfWeek: 3, timezone: 'Europe/Berlin' },
        };

        const wrapper = await createWrapper(condition, 'sw-condition-generic', { $te: () => false });
        await flushPromises();

        const timezoneSelect = wrapper.findAll('.mt-select')[1];
        const input = timezoneSelect.get('input');

        expect(input.element.value).toBe('(UTC +01:00) Europe/Berlin');

        await timezoneSelect.get('[data-clearable-button]').trigger('click');
        await flushPromises();

        expect(input.element.value).toBe('');
        expect(input.attributes('placeholder')).toBe('global.sw-condition-generic.timezone.placeholder');
        expect(condition.value).toEqual({ operator: '=', dayOfWeek: 3, timezone: null });

        await timezoneSelect.get('.mt-select__selection').trigger('click');
        await flushPromises();

        await wrapper.get('.mt-select-option--0').trigger('click');
        await flushPromises();

        expect(input.element.value).toBe('UTC');
        expect(condition.value).toEqual({ operator: '=', dayOfWeek: 3, timezone: 'UTC' });
    });

    /**
     * @behavior
     * @see adr/2022-05-23-rule-condition-field-abstraction.md
     */
    it.each([
        { fromTime: '08:15', toTime: '20:45', timezone: 'Europe/Berlin' },
        { fromTime: '8:15', toTime: '20:45' },
    ])('should leave the stored time range %j untouched when it is opened', async (value) => {
        const condition = { type: 'timeRange', value: { ...value } };

        const wrapper = await createWrapper(condition);
        await flushPromises();

        const [fromTime, toTime] = wrapper.findAll('.mt-datepicker__wrapper input');

        expect(fromTime.element.value).toBe('08:15');
        expect(toTime.element.value).toBe('20:45');
        expect(JSON.stringify(condition.value)).toBe(JSON.stringify(value));
    });

    /**
     * @behavior
     * @see adr/2022-05-23-rule-condition-field-abstraction.md
     */
    it('should change only the edited time of a time range', async () => {
        const condition = {
            type: 'timeRange',
            value: { fromTime: '08:15', toTime: '20:45', timezone: 'Europe/Berlin' },
        };

        const wrapper = await createWrapper(condition);
        await flushPromises();

        await wrapper.get('.mt-datepicker__wrapper input').trigger('click');
        await flushPromises();

        document.body.querySelector('[data-test-id="hours-time-inc-btn-0"]').click();
        await flushPromises();

        expect(condition.value).toEqual({ fromTime: '09:15', toTime: '20:45', timezone: 'Europe/Berlin' });
    });

    /**
     * @behavior
     * @see adr/2022-05-23-rule-condition-field-abstraction.md
     */
    it.each([
        { type: 'dayOfWeek', reason: 'has operators', isRow: true },
        { type: 'timeRange', reason: 'has several fields', isRow: true },
        { type: 'cartTaxDisplay', reason: 'has a single field without operators', isRow: false },
    ])('should render $type as a row: $isRow, because it $reason', async ({ type, isRow }) => {
        const wrapper = await createWrapper({ type });
        await flushPromises();

        expect(wrapper.get('.sw-condition-generic').classes('sw-condition__condition-value')).toBe(isRow);
    });

    /**
     * Rule multi-select config fields rendered as single selects.
     * @regression
     * @see https://github.com/shopware/shopware/issues/15849
     */
    it('should render a multi select field and keep multiple selected values', async () => {
        Shopware.Store.get('ruleConditionsConfig').config = {
            ...ruleConditionsConfig,
            manualMultiSelect: {
                operatorSet: null,
                fields: [
                    {
                        name: 'testValues',
                        type: 'multi-select',
                        config: {
                            options: ['some_value', 'some_other_value'],
                        },
                    },
                ],
            },
        };

        const wrapper = await createWrapper({
            type: 'manualMultiSelect',
        });
        await flushPromises();

        expect(wrapper.find('.mt-select').exists()).toBe(true);

        await wrapper.get('.mt-select .mt-select__selection').trigger('click');
        await flushPromises();

        await wrapper.get('.mt-select-option--some_value').trigger('click');
        await wrapper.get('.mt-select .mt-select__selection').trigger('click');
        await flushPromises();
        await wrapper.get('.mt-select-option--some_other_value').trigger('click');
        await flushPromises();

        expect(wrapper.vm.condition.value.testValues).toEqual(expect.arrayContaining(['some_value', 'some_other_value']));
    });

    it('should render condition with tagged field as multi tag select', async () => {
        const wrapper = await createWrapper({
            type: 'customerCustomerNumber',
        });
        await flushPromises();

        expect(wrapper.find('.sw-multi-tag-select').exists()).toBe(true);
    });

    it('should render the values of a tagged field as tags', async () => {
        const wrapper = await createWrapper({
            type: 'customerCustomerNumber',
            value: {
                operator: '=',
                numbers: [
                    '10001',
                    '10002',
                ],
            },
        });
        await flushPromises();

        const tags = wrapper.findAll('.sw-multi-tag-select .sw-select-selection-list__item-holder');

        expect(tags).toHaveLength(2);
        expect(tags[0].text()).toBe('10001');
        expect(tags[1].text()).toBe('10002');
    });

    it('should render a tagged field without tags when the condition has no value', async () => {
        const wrapper = await createWrapper({
            type: 'customerCustomerNumber',
        });
        await flushPromises();

        expect(wrapper.find('.sw-multi-tag-select').exists()).toBe(true);
        expect(wrapper.findAll('.sw-multi-tag-select .sw-select-selection-list__item-holder')).toHaveLength(0);
    });

    it('should add an entered value of a tagged field to the condition', async () => {
        const condition = {
            type: 'customerCustomerNumber',
        };
        const wrapper = await createWrapper(condition);
        await flushPromises();

        const input = wrapper.get('.sw-multi-tag-select .sw-select-selection-list__input');
        await input.setValue('10001');
        await input.trigger('keydown', { key: 'Enter' });
        await flushPromises();

        expect(condition.value.numbers).toEqual(['10001']);
    });

    it('should render condition with custom operators', async () => {
        const wrapper = await createWrapper({
            type: 'conditionWithCustomOperators',
        });
        await flushPromises();

        expect(wrapper.vm.condition.value).toBeUndefined();

        await wrapper.get('.sw-single-select .sw-select__selection').trigger('click');
        await flushPromises();

        await wrapper.get('.sw-select-option--0').trigger('click');
        await flushPromises();

        expect(wrapper.vm.condition.value.operator).toBe('foo');

        await wrapper.get('.sw-single-select .sw-select__selection').trigger('click');
        await wrapper.get('.sw-select-option--1').trigger('click');
        await flushPromises();

        expect(wrapper.vm.condition.value.operator).toBe('bar');
    });

    it('should render unit menu when condition has unit', async () => {
        const wrapper = await createWrapper({
            type: 'cartLineItemDimensionWeight',
        });

        const menu = wrapper.getComponent('.sw-condition-generic__unit-menu');

        expect(menu.exists()).toBeTruthy();
        expect(menu.props('type')).toBe('weight');
    });

    it.each([{ type: 'date' }, { type: 'datetime' }])(
        'should render between-date for $type field when operator is between',
        async ({ type }) => {
            Shopware.Store.get('ruleConditionsConfig').config = {
                ...ruleConditionsConfig,
                orderCreatedDate: {
                    operatorSet: {
                        operators: ['=', 'between'],
                        isMatchAny: false,
                    },
                    fields: [{ name: 'createdAt', type, config: {} }],
                },
            };

            const wrapper = await createWrapper({
                type: 'orderCreatedDate',
                value: { operator: 'between' },
            });
            await flushPromises();

            expect(wrapper.find('sw-condition-value-between-date-stub').exists()).toBe(true);
            expect(wrapper.find('.sw-form-field-renderer').exists()).toBe(false);
        },
    );

    it('should render form-field-renderer for date field when operator is not between', async () => {
        Shopware.Store.get('ruleConditionsConfig').config = {
            ...ruleConditionsConfig,
            orderCreatedDate: {
                operatorSet: {
                    operators: ['=', 'between'],
                    isMatchAny: false,
                },
                fields: [{ name: 'createdAt', type: 'date', config: {} }],
            },
        };

        const wrapper = await createWrapper({
            type: 'orderCreatedDate',
            value: { operator: '=' },
        });
        await flushPromises();

        expect(wrapper.find('sw-condition-value-between-date-stub').exists()).toBe(false);
        expect(wrapper.find('.sw-form-field-renderer').exists()).toBe(true);
    });

    it('should be possible to enter a new value into the input when the base value is not selected', async () => {
        const wrapper = await createWrapper({
            type: 'cartLineItemDimensionWeight',
        });
        await flushPromises();

        // set a base value
        const unitInput = wrapper.get('#sw-field--amount');
        await unitInput.setValue('10');
        await unitInput.trigger('change');

        // change the unit
        const unitMenu = wrapper.get('.sw-condition-unit-menu');
        await unitMenu.trigger('click');
        await flushPromises();

        const unitOption = wrapper.findAll('.sw-condition-unit-menu__menu-item').at(2);
        await unitOption.trigger('click');

        await unitInput.setValue('10000');
        await unitInput.trigger('change');

        expect(unitInput.element.value).toBe('10000');
    });

    describe.each(['sw-condition-generic', 'sw-condition-generic-line-item'])('%s entity descriptions', (component) => {
        let wrapper;

        afterEach(() => {
            wrapper?.unmount();
        });

        /**
         * Category breadcrumbs vanished from the rule condition, making same-named categories indistinguishable.
         * @regression
         * @see https://github.com/shopware/shopware/issues/20736
         */
        it('should distinguish categories by breadcrumb and preserve selection', async () => {
            const condition = { type: 'cartLineItemInCategory', value: { operator: '=', categoryIds: [] } };
            wrapper = await createWrapper(condition, component);
            await flushPromises();
            await wrapper.get('.sw-entity-multi-select .sw-select__selection').trigger('click');
            await flushPromises();

            const results = wrapper.findAll('.sw-select-result');
            expect(results).toHaveLength(categories.length);
            expect(results.map((result) => result.get('.sw-select-result__result-item-description').text())).toEqual([
                'Ladies / Jackets',
                'Gents / Jackets',
                'Kids / Jackets',
                '',
                '',
                '',
                'Damen / Jacken',
            ]);
            results.forEach((result, index) => {
                expect(result.classes()).toContain('is--description-bottom');
                expect(result.text()).toContain(categories[index].name);
            });

            await results[0].trigger('click');
            await results[1].trigger('click');
            expect([...condition.value.categoryIds]).toEqual(['category-0', 'category-1']);
        });

        it('should respect an explicit description position', async () => {
            const ruleConfig = ruleConditionsConfig.cartLineItemInCategory;
            Shopware.Store.get('ruleConditionsConfig').config = {
                ...ruleConditionsConfig,
                cartLineItemInCategory: {
                    ...ruleConfig,
                    fields: ruleConfig.fields.map((field) => ({
                        ...field,
                        config: { ...field.config, descriptionPosition: 'right' },
                    })),
                },
            };
            wrapper = await createWrapper({ type: 'cartLineItemInCategory' }, component);
            await flushPromises();
            await wrapper.get('.sw-entity-multi-select .sw-select__selection').trigger('click');
            await flushPromises();

            const results = wrapper.findAll('.sw-select-result');
            expect(results).toHaveLength(categories.length);
            results.forEach((result) => {
                expect(result.classes()).toContain('is--description-right');
            });
            expect(results[0].get('.sw-select-result__result-item-description').text()).toBe('Ladies / Jackets');
        });

        it('should keep the default position for entity fields without a description', async () => {
            wrapper = await createWrapper({ type: 'customerCustomerGroup' }, component);
            await flushPromises();
            await wrapper.get('.sw-entity-multi-select .sw-select__selection').trigger('click');
            await flushPromises();

            const results = wrapper.findAll('.sw-select-result');
            expect(results).toHaveLength(2);
            results.forEach((result) => {
                expect(result.get('.sw-select-result__result-item-description').text()).toBe('');
                expect(result.classes()).toContain('is--description-right');
            });
        });
    });
});
