import { mount } from '@vue/test-utils';

/**
 * @sw-package checkout
 */
const stubState = { inlineEdit: false };

async function createWrapper(privileges = [], additionalOptions = {}) {
    return mount(
        await wrapTestComponent('sw-settings-tax-list', {
            sync: true,
        }),
        {
            global: {
                mocks: {
                    ...(additionalOptions.$t ? { $t: additionalOptions.$t } : {}),
                    $route: {
                        query: {
                            page: 1,
                            limit: 25,
                        },
                        meta: {
                            $module: {
                                icon: 'regular-content',
                            },
                        },
                    },
                },
                provide: {
                    repositoryFactory: {
                        create: (entity) => ({
                            search: () => {
                                if (entity === 'tax_provider') {
                                    if (additionalOptions.hasOwnProperty('taxProviders')) {
                                        return Promise.resolve(additionalOptions.taxProviders);
                                    }

                                    return Promise.resolve([
                                        {
                                            translated: {
                                                name: 'TaxProvider one',
                                            },
                                        },
                                        {
                                            translated: {
                                                name: 'TaxProvider two',
                                            },
                                        },
                                    ]);
                                }

                                if (entity === 'tax_rule') {
                                    additionalOptions.searchSpy?.();

                                    return Promise.resolve(additionalOptions.taxRules ?? []);
                                }

                                return Promise.resolve([
                                    {
                                        name: 'Standard rate',
                                        technicalName: 'standard_rate',
                                    },
                                    {
                                        name: 'Reduced rate',
                                        technicalName: 'reduced_rate',
                                    },
                                    {
                                        name: 'VAT full',
                                        technicalName: 'standard_rate',
                                    },
                                    {
                                        name: 'Standard rate',
                                        technicalName: null,
                                    },
                                ]);
                            },

                            delete: () => {
                                return Promise.resolve();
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
                    searchRankingService: {
                        isValidTerm: (term) => {
                            return term && term.trim().length >= 1;
                        },
                    },
                    systemConfigApiService: {
                        getConfig: () =>
                            Promise.resolve({
                                'core.tax.defaultTaxRate': '',
                            }),
                        getValues: () => Promise.resolve('defaultTaxId'),
                    },
                },
                stubs: {
                    'sw-page': {
                        template: `
                    <div class="sw-page">
                        <slot name="search-bar"></slot>
                        <slot name="smart-bar-back"></slot>
                        <slot name="smart-bar-header"></slot>
                        <slot name="language-switch"></slot>
                        <slot name="smart-bar-actions"></slot>
                        <slot name="side-content"></slot>
                        <slot name="content"></slot>
                        <slot name="sidebar"></slot>
                        <slot></slot>
                    </div>
                `,
                    },
                    'sw-card-view': {
                        template: `
                    <div class="sw-card-view">
                        <slot></slot>
                    </div>
                `,
                    },
                    'mt-card': {
                        template: `
                    <div class="mt-card">
                        <slot name="grid"></slot>
                    </div>
                `,
                    },
                    'sw-entity-listing': {
                        props: ['items', 'dataSource', 'columns'],
                        data() {
                            return { stubState };
                        },
                        template: `
                    <div>
                        <button class="stub-sort" @click="$emit('column-sort', { dataIndex: 'name' })"></button>
                        <span v-for="column in columns" :key="column.property" class="column-label">{{ $t(column.label) }}</span>
                        <template v-for="item in (dataSource || items)">
                            <slot name="actions" v-bind="{ item }"></slot>
                            <slot name="column-taxRate" v-bind="{ item, isInlineEdit: true }"></slot>
                            <slot name="column-name" v-bind="{ item, column: { routerLink: 'x' }, isInlineEdit: stubState.inlineEdit }"></slot>
                        </template>
                    </div>
                `,
                    },
                    'sw-language-switch': true,
                    'sw-context-menu-item': true,
                    'sw-search-bar': {
                        template: '<button class="stub-search" @click="$emit(\'search\', \'x\')"></button>',
                    },
                    'sw-modal': true,
                    'mt-banner': { template: '<div class="mt-banner"><slot></slot></div>' },
                    'router-link': { template: '<a class="router-link"><slot></slot></a>' },

                    'sw-button-process': {
                        template: '<button @click="$emit(\'click\', $event)"><slot></slot></button>',
                    },
                    'sw-skeleton': true,
                    'sw-skeleton-bar': true,
                    'sw-settings-tax-provider-sorting-modal': true,
                    'sw-checkbox-field': true,
                    'mt-number-field': true,
                },
            },
        },
    );
}

describe('module/sw-settings-tax/page/sw-settings-tax-list', () => {
    /**
     * @behavior
     * @see adr/2026-11-26-own-the-default-tax-rates-end-to-end.md
     */
    describe('review notice', () => {
        const rule = (overrides) => ({
            id: 'r',
            taxRate: 20,
            shippedTaxRate: 19,
            shippedAt: '2026-03-01T00:00:00Z',
            shippedReviewedAt: null,
            ...overrides,
        });

        // reports the interpolated count and the plural count, which the global mock drops
        const $t = (key, params, count) => (params?.count === undefined ? key : `${key}|${params.count}|${count}`);

        const noticeCount = async (taxRules) => {
            const wrapper = await createWrapper(['tax.viewer'], { taxRules, $t });
            await flushPromises();

            return { wrapper, notice: wrapper.find('.sw-settings-tax-list__review-notice') };
        };

        /**
         * @behavior
         * @see adr/2026-11-26-own-the-default-tax-rates-end-to-end.md
         */
        it('shows the notice for a modified rule that was never reviewed', async () => {
            const { notice } = await noticeCount([rule({ id: 'a' }), rule({ id: 'b' })]);

            expect(notice.exists()).toBe(true);
            expect(notice.text()).toContain('sw-settings-tax.list.reviewNotice');
            expect(notice.text()).toContain('sw-settings-tax.list.reviewNotice|2|2');
        });

        /** @behavior */
        it('passes a count of one for a single rule', async () => {
            const { notice } = await noticeCount([rule()]);

            expect(notice.text()).toContain('sw-settings-tax.list.reviewNotice|1|1');
        });

        /** @behavior */
        it('does not refetch the rules when the listing is searched or sorted', async () => {
            const searchSpy = jest.fn(() => Promise.resolve([]));
            const wrapper = await createWrapper(['tax.viewer'], { taxRules: [], searchSpy });
            await flushPromises();
            const before = searchSpy.mock.calls.length;

            await wrapper.find('.stub-search').trigger('click');
            await wrapper.find('.stub-sort').trigger('click');
            await flushPromises();

            expect(before).toBe(1);
            expect(searchSpy).toHaveBeenCalledTimes(before);
        });

        /**
         * @behavior
         * @see adr/2026-11-26-own-the-default-tax-rates-end-to-end.md
         */
        it('stays quiet for an acknowledged divergence', async () => {
            const { notice } = await noticeCount([rule({ shippedReviewedAt: '2026-04-01T00:00:00Z' })]);

            expect(notice.exists()).toBe(false);
        });

        /**
         * @behavior
         * @see adr/2026-11-26-own-the-default-tax-rates-end-to-end.md
         */
        it('raises the notice again after a newer shipped change', async () => {
            const { notice } = await noticeCount([
                rule({ shippedAt: '2026-05-01T00:00:00Z', shippedReviewedAt: '2026-04-01T00:00:00Z' }),
            ]);

            expect(notice.exists()).toBe(true);
        });

        /**
         * @behavior
         * @see adr/2026-11-26-own-the-default-tax-rates-end-to-end.md
         */
        it('ignores rules that match the shipped rate', async () => {
            const { notice } = await noticeCount([rule({ taxRate: 19 }), rule({ shippedTaxRate: null })]);

            expect(notice.exists()).toBe(false);
        });

        /**
         * @behavior
         * @see adr/2026-11-26-own-the-default-tax-rates-end-to-end.md
         */
        it('keeps the review page reachable when nothing needs review', async () => {
            const { wrapper } = await noticeCount([]);

            expect(wrapper.find('.sw-settings-tax-list__button-review').exists()).toBe(true);
        });
    });

    it('should be able to create a new tax', async () => {
        const wrapper = await createWrapper(['tax.creator']);
        await flushPromises();

        const addButton = wrapper.find('.sw-settings-tax-list__button-create');

        expect(addButton.attributes().disabled).toBeFalsy();
    });

    it('should not be able to create a new tax', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const addButton = wrapper.find('.sw-settings-tax-list__button-create');

        expect(addButton.attributes('disabled')).toBeDefined();
    });

    it('should be able to edit a tax', async () => {
        const wrapper = await createWrapper(['tax.editor']);
        await flushPromises();

        const editMenuItem = wrapper.find('.sw-tax-list__edit-action');

        expect(editMenuItem.attributes().disabled).toBeFalsy();
    });

    it('should not be able to edit a tax', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const editMenuItem = wrapper.find('.sw-tax-list__edit-action');

        expect(editMenuItem.attributes().disabled).toBeTruthy();
    });

    it('should be able to delete a tax', async () => {
        const wrapper = await createWrapper(['tax.deleter']);
        await flushPromises();

        const deleteMenuItem = wrapper.find('.sw-tax-list__delete-action');

        expect(deleteMenuItem.attributes().disabled).toBeFalsy();
    });

    it('should not be able to delete a tax', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const deleteMenuItem = wrapper.find('.sw-tax-list__delete-action');

        expect(deleteMenuItem.attributes().disabled).toBeTruthy();
    });

    it('should be able to inline edit a tax', async () => {
        const wrapper = await createWrapper(['tax.editor']);
        await flushPromises();

        const entityListing = wrapper.find('.sw-settings-tax-list-grid');

        expect(entityListing.exists()).toBeTruthy();
        expect(entityListing.attributes()['allow-inline-edit']).toBeTruthy();
    });

    it('should not be able to inline edit a tax', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const entityListing = wrapper.find('.sw-settings-tax-list-grid');

        expect(entityListing.exists()).toBeTruthy();
        expect(entityListing.attributes()['allow-inline-edit']).toBeFalsy();
    });

    it('should be able to edit a tax provider', async () => {
        const wrapper = await createWrapper(['tax.editor']);
        await flushPromises();

        const editMenuItem = wrapper.find('.sw-tax-provider__show-detail-link');

        expect(editMenuItem.attributes().disabled).toBeFalsy();
    });

    it('should not be able to edit a tax provider', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const editMenuItem = wrapper.find('.sw-tax-provider__show-detail-link');

        expect(editMenuItem.attributes().disabled).toBeTruthy();
    });

    it('should render button change priority for tax providers', async () => {
        const wrapper = await createWrapper(['tax.editor']);
        await flushPromises();

        const changePriorityButton = wrapper.find('.sw-settings-tax-provider-list-button__change-priority');

        expect(wrapper.vm.showChangePriority).toBe(true);
        expect(changePriorityButton.exists()).toBeTruthy();
        expect(wrapper.vm.showSortingModal).toBe(false);

        await changePriorityButton.trigger('click');
        await flushPromises();

        expect(wrapper.vm.showSortingModal).toBe(true);
    });

    it('should not render button change priority for tax providers', async () => {
        const optionalTaxProviders = {
            taxProviders: [
                {
                    translated: {
                        name: 'TaxProvider one',
                    },
                },
            ],
        };
        const wrapper = await createWrapper(['tax.editor'], optionalTaxProviders);
        await flushPromises();

        const changePriorityButton = wrapper.find('.sw-settings-tax-provider-list-button__change-priority');

        expect(changePriorityButton.exists()).toBeFalsy();
    });

    it('should be able to change tax provider active status', async () => {
        const wrapper = await createWrapper(['tax.editor']);
        await flushPromises();

        const taxProviderActive = wrapper.find(
            '.mt-switch input[aria-label="sw-settings-tax.list.taxProvider.labelActive"]',
        );

        expect(taxProviderActive.attributes().disabled).toBeUndefined();
    });

    it('should not be able to change tax provider active status', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const taxProviderActive = wrapper.find(
            '.mt-switch input[aria-label="sw-settings-tax.list.taxProvider.labelActive"]',
        );

        expect(taxProviderActive.attributes().disabled).toBeDefined();
    });

    it('should render an empty state tax providers', async () => {
        const optionalTaxProviders = {
            taxProviders: [],
        };
        const wrapper = await createWrapper(['tax.editor'], optionalTaxProviders);
        await flushPromises();

        expect(wrapper.vm.noTaxProvidersFound).toBeTruthy();
        expect(wrapper.find('.mt-empty-state').exists()).toBeTruthy();
    });

    it('should have a tax rate field with a correct "digits" property', async () => {
        const wrapper = await createWrapper(['tax.editor']);

        await flushPromises();

        const entityListing = wrapper.find('.sw-settings-tax-list-grid');

        const taxRateField = entityListing.find('mt-number-field-stub');

        expect(taxRateField.attributes('digits')).toBe('3');
    });

    describe('shipped group identity', () => {
        it('links shipped groups, translating the shipped name only, and ignores merchant groups', async () => {
            const wrapper = await createWrapper(['tax.editor']);
            await flushPromises();

            const links = wrapper
                .findAll('.sw-data-grid__cell-value, .router-link')
                .map((link) => link.text())
                .filter((text) => text.startsWith('global.tax-rates.'));

            expect(links).toEqual(['global.tax-rates.Standard rate', 'global.tax-rates.Reduced rate']);
        });

        it('leaves the stored name to the default inline editor', async () => {
            stubState.inlineEdit = true;
            const wrapper = await createWrapper(['tax.editor']);
            await flushPromises();
            stubState.inlineEdit = false;

            expect(wrapper.findAll('.router-link').map((link) => link.text())).not.toContain(
                'global.tax-rates.Standard rate',
            );
        });

        it('labels the preselected column "New products"', async () => {
            const wrapper = await createWrapper(['tax.editor']);
            await flushPromises();

            const labels = wrapper.findAll('.column-label').map((label) => label.text());
            expect(labels).toContain('sw-settings-tax.list.columnDefault');

            const en = (await import('src/module/sw-settings-tax/snippet/en.json')).default;
            const de = (await import('src/module/sw-settings-tax/snippet/de.json')).default;

            expect(en['sw-settings-tax'].list.columnDefault).toBe('New products');
            expect(de['sw-settings-tax'].list.columnDefault).toBe('Neue Produkte');
        });
    });
});
