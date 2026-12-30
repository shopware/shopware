import { mount } from '@vue/test-utils';

/**
 * @sw-package inventory
 */
describe('src/module/sw-settings-listing/component/sw-settings-listing-default-sales-channel', () => {
    let defaultSalesChannelData = {};

    function createEntityCollection(entities = []) {
        return new Shopware.Data.EntityCollection('sales_channel', 'sales_channel', {}, null, entities);
    }

    async function createWrapper(stubs = {}) {
        return mount(
            await wrapTestComponent('sw-settings-listing-default-sales-channel', {
                sync: true,
            }),
            {
                global: {
                    renderStubDefaultSlot: true,
                    provide: {
                        repositoryFactory: {
                            create: () => ({
                                search: () => {
                                    return Promise.resolve(
                                        createEntityCollection([
                                            {
                                                name: 'Storefront',
                                                translated: {
                                                    name: 'Storefront',
                                                },
                                                id: 'STORE-FRONT-MOCK-ID',
                                            },
                                            {
                                                name: 'Headless',
                                                translated: {
                                                    name: 'Headless',
                                                },
                                                id: 'HEADLESS-MOCK-ID',
                                            },
                                        ]),
                                    );
                                },
                            }),
                        },
                        systemConfigApiService: {
                            getValues: () => Promise.resolve(defaultSalesChannelData),
                        },
                    },
                    stubs: {
                        'sw-base-field': await wrapTestComponent('sw-base-field'),
                        'sw-block-field': await wrapTestComponent('sw-block-field'),
                        'sw-entity-multi-id-select': await wrapTestComponent('sw-entity-multi-id-select'),
                        'sw-entity-multi-select': await wrapTestComponent('sw-entity-multi-select'),
                        'sw-field-error': true,
                        'sw-highlight-text': true,
                        'sw-label': true,
                        'mt-loader': true,
                        'sw-modal': true,
                        'mt-floating-ui': {
                            props: ['isOpened'],
                            template: '<div><slot v-if="isOpened"></slot></div>',
                        },
                        'sw-select-base': await wrapTestComponent('sw-select-base'),
                        'sw-select-result': await wrapTestComponent('sw-select-result'),
                        'sw-select-result-list': await wrapTestComponent('sw-select-result-list'),
                        'sw-select-selection-list': await wrapTestComponent('sw-select-selection-list'),
                        'sw-settings-listing-visibility-detail': true,

                        'sw-ai-copilot-badge': true,
                        'sw-help-text': true,
                        'sw-product-variant-info': true,
                        'sw-inheritance-switch': true,
                        ...stubs,
                    },
                },
            },
        );
    }

    let wrapper;
    const selectors = {
        componentScope: '.sw-settings-listing-default-sales-channel',
        quickLink: '.sw-settings-listing-default-sales-channel__quick-link',
        activeSwitch: '.sw-settings-listing-default-sales-channel__active-switch input',
        visibilityModal: '.sw-settings-listing-default-sales-channel__visibility-modal',
        selectSelection: '.sw-select__selection',
        resultListItems: '.sw-select-result-list__item-list',
        visibilityRadios: '.sw-settings-listing-visibility-detail__visibility input',
    };

    beforeEach(async () => {
        wrapper = await createWrapper();
        await flushPromises();
    });

    it('should render data correctly at Default Sales Channel card when there is no default sales channel data', async () => {
        const setVisibilityButton = wrapper.find(selectors.quickLink);
        const activeSwitch = wrapper.find(selectors.activeSwitch);

        expect(activeSwitch.element.checked).toBe(true);
        expect(setVisibilityButton.exists()).toBeFalsy();
    });

    it('should render data correctly at Default Sales Channel card when there is default sales channel data', async () => {
        defaultSalesChannelData = {
            'core.defaultSalesChannel.active': false,
            'core.defaultSalesChannel.salesChannel': [
                {
                    id: '98432def39fc4624b33213a56b8c944d',
                    name: 'Headless',
                },
            ],
            'core.defaultSalesChannel.visibility': {
                '98432def39fc4624b33213a56b8c944d': 10,
            },
        };

        wrapper = await createWrapper();
        await flushPromises();

        const visibilityModalButton = wrapper.find(selectors.quickLink);
        const activeSwitch = wrapper.find(selectors.activeSwitch);

        expect(activeSwitch.element.checked).toBe(false);
        expect(visibilityModalButton.exists()).toBeTruthy();
    });

    it('should display "Set visibility for selected Sales Channels" button when a sales channel is selected', async () => {
        const salesChannelCard = wrapper.find(selectors.componentScope);

        await salesChannelCard.find(selectors.selectSelection).trigger('click');

        await salesChannelCard.find('input').trigger('change');
        await flushPromises();

        const list = wrapper.find(selectors.resultListItems).findAll('li');

        await list.at(0).trigger('click');
        await flushPromises();

        expect(salesChannelCard.find(selectors.quickLink).exists()).toBeTruthy();
    });

    it('should display modal when clicking "Set visibility for selected Sales Channels" button', async () => {
        const salesChannelCard = wrapper.find(selectors.componentScope);

        await salesChannelCard.find(selectors.selectSelection).trigger('click');

        await salesChannelCard.find('input').trigger('change');
        await flushPromises();

        const list = wrapper.find(selectors.resultListItems).findAll('li');

        await list.at(0).trigger('click');
        await flushPromises();

        await salesChannelCard.find(selectors.quickLink).trigger('click');
        await flushPromises();

        expect(wrapper.find(selectors.visibilityModal).exists()).toBeTruthy();
    });

    it('should keep the visibility picked in the modal after applying it', async () => {
        defaultSalesChannelData = {
            'core.defaultSalesChannel.active': true,
            'core.defaultSalesChannel.salesChannel': ['HEADLESS-MOCK-ID'],
            'core.defaultSalesChannel.visibility': {
                'HEADLESS-MOCK-ID': 30,
            },
        };

        wrapper = await createWrapper({
            'sw-modal': {
                template: '<div class="sw-modal"><slot></slot><footer><slot name="modal-footer"></slot></footer></div>',
            },
            'sw-settings-listing-visibility-detail': await wrapTestComponent('sw-settings-listing-visibility-detail', {
                sync: true,
            }),
            'sw-grid': await wrapTestComponent('sw-grid'),
            'sw-grid-row': await wrapTestComponent('sw-grid-row'),
            'sw-grid-column': await wrapTestComponent('sw-grid-column'),
            'sw-pagination': await wrapTestComponent('sw-pagination'),
            'sw-checkbox-field': true,
        });
        await flushPromises();

        await wrapper.get(selectors.quickLink).trigger('click');
        await flushPromises();
        await wrapper.findAll(selectors.visibilityRadios).at(1).setChecked();
        await wrapper.get('.sw-modal footer button').trigger('click');

        await wrapper.get(selectors.quickLink).trigger('click');
        await flushPromises();

        const radios = wrapper.findAll(selectors.visibilityRadios);
        expect(radios.at(0).element.checked).toBe(false);
        expect(radios.at(1).element.checked).toBe(true);
    });
});
