import { mount } from '@vue/test-utils';

/**
 * @sw-package checkout
 */
const saveMock = jest.fn();
const state = { rows: [], saveFails: false };

async function createWrapper(privileges = []) {
    return mount(
        await wrapTestComponent('sw-tax-rule-card', {
            sync: true,
        }),
        {
            props: {
                tax: {
                    id: 'id',
                    taxId: 'taxId',
                    taxRate: 'taxRate',
                },
                isLoading: false,
                disabled: false,
            },
            global: {
                renderStubDefaultSlot: true,
                provide: {
                    repositoryFactory: {
                        create: () => ({
                            search: () => {
                                return Promise.resolve([
                                    {
                                        id: 'id',
                                        taxId: 'taxId',
                                        taxRate: 'taxRate',
                                    },
                                ]);
                            },

                            get: (id) => Promise.resolve({ ...state.rows.find((row) => row.id === id) }),

                            save: (...args) => {
                                saveMock(...args);

                                return state.saveFails ? Promise.reject(new Error('fail')) : Promise.resolve();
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
                },
                stubs: {
                    'mt-card': {
                        template: `
                    <div class="mt-card">
                        <slot name="title"></slot>
                        <slot name="tabs"></slot>
                        <slot name="toolbar"></slot>
                        <slot name="default"></slot>
                        <slot name="grid"></slot>
                        <slot name="footer"></slot>
                        <slot></slot>
                    </div>
                `,
                    },
                    'sw-card-section': {
                        template: `
                    <div class="sw-card-section">
                        <slot></slot>
                    </div>
                `,
                    },
                    'sw-card-filter': {
                        template: `
                    <div class="sw-card-filter">
                        <slot name="filter"></slot>
                    </div>
                `,
                    },
                    'mt-number-field': true,
                    'sw-data-grid': {
                        props: ['dataSource'],
                        template: `
                    <div class="sw-data-grid">
                        <template v-for="item in dataSource">
                            <slot name="actions" v-bind="{ item }"></slot>
                            <slot name="column-taxRate" v-bind="{ item, isInlineEdit: true }"></slot>
                            <slot name="column-origin" v-bind="{ item }"></slot>
                        </template>
                    </div>
                `,
                    },
                    'sw-context-menu-item': true,
                    'mt-badge': {
                        template: '<span class="mt-badge"><slot></slot></span>',
                    },
                    'sw-pagination': true,
                    'sw-settings-tax-rule-modal': true,
                },
            },
        },
    );
}

describe('module/sw-settings-tax/component/sw-tax-rule-card', () => {
    const init = async (privileges, taxRules) => {
        const wrapper = await createWrapper(privileges);
        await flushPromises();

        state.rows = taxRules;
        state.saveFails = false;
        await wrapper.setData({ taxRules });
        await flushPromises();

        return { wrapper };
    };

    describe('when tax.editor privilege is provided and have tax rules', () => {
        let wrapper;

        beforeEach(async () => {
            wrapper = await (await init('tax.editor', [{}])).wrapper;
        });

        it('should be able to add a new country from data grid', async () => {
            const addButton = wrapper.find('.sw-tax-rule-grid-button');

            expect(addButton.attributes().disabled).toBeFalsy();
        });

        it('should be able to edit a country from data grid', async () => {
            const editMenuItem = wrapper.find('.sw-tax-list__edit-action');

            expect(editMenuItem.attributes().disabled).toBeFalsy();
        });

        it('should be able to delete a country from data grid', async () => {
            const deleteMenuItem = wrapper.find('.sw-tax-list__delete-action');

            expect(deleteMenuItem.attributes().disabled).toBeFalsy();
        });
    });

    describe('when tax.editor privilege is not provided and have tax rules', () => {
        let wrapper;

        beforeEach(async () => {
            wrapper = await (await init('', [{}])).wrapper;
        });

        it('should not be able to add a new country from data grid', async () => {
            const addButton = wrapper.find('.sw-tax-rule-grid-button');

            expect(addButton.attributes('disabled')).toBeDefined();
        });

        it('should not be able to edit a country from data grid', async () => {
            const editMenuItem = wrapper.find('.sw-tax-list__edit-action');

            expect(editMenuItem.attributes().disabled).toBeTruthy();
        });

        it('should not be able to delete a country from data grid', async () => {
            const deleteMenuItem = wrapper.find('.sw-tax-list__delete-action');

            expect(deleteMenuItem.attributes().disabled).toBeTruthy();
        });
    });

    describe('when tax.editor privilege is provided and have no tax rules', () => {
        let wrapper;

        beforeEach(async () => {
            wrapper = await (await init('tax.editor', [])).wrapper;
        });

        it('should be able to add a new country from empty card', async () => {
            const addButton = wrapper.find('.sw-settings-tax-rule-card__empty-state--button');

            expect(addButton.attributes().disabled).toBeFalsy();
        });
    });

    describe('when tax.editor privilege is not provided and have no tax rules', () => {
        let wrapper;

        beforeEach(async () => {
            wrapper = await (await init('', [])).wrapper;
        });

        it('should not be able to add a new country from empty card', async () => {
            const addButton = wrapper.find('.sw-settings-tax-rule-card__empty-state--button');

            expect(addButton.attributes('disabled')).toBeDefined();
        });
    });

    it('should have a tax rate field with a correct "digits" property', async () => {
        const wrapper = await createWrapper(['tax.editor']);

        await flushPromises();

        const taxRuleDataGrid = wrapper.find('.sw-data-grid');

        const taxRateField = taxRuleDataGrid.find('mt-number-field-stub');

        expect(taxRateField.attributes('digits')).toBe('3');
    });

    describe('origin', () => {
        const rule = (overrides) => ({ id: 'r', taxRate: 19, shippedTaxRate: 19, ...overrides });

        it('renders the origin badges', async () => {
            const { wrapper } = await init(
                ['tax.editor'],
                [rule({ id: 'a' }), rule({ id: 'b', taxRate: 20 }), rule({ id: 'c', shippedTaxRate: null })],
            );

            expect(wrapper.findAll('.sw-tax-rule-card__origin-shopware')).toHaveLength(1);
            expect(wrapper.findAll('.sw-tax-rule-card__origin-modified')).toHaveLength(1);
            expect(wrapper.findAll('.sw-tax-rule-card__origin-yours')).toHaveLength(1);
        });

        it('treats a rate within the tolerance of the shipped rate as Shopware', async () => {
            const { wrapper } = await init(['tax.editor'], [rule({ taxRate: 19.0004 })]);

            expect(wrapper.find('.sw-tax-rule-card__origin-shopware').exists()).toBe(true);
            expect(wrapper.find('.sw-tax-rule-card__origin-modified').exists()).toBe(false);
        });

        it('resets a modified rule to the shipped rate', async () => {
            saveMock.mockClear();
            const modified = rule({ taxRate: 20 });
            const { wrapper } = await init(['tax.editor'], [modified]);

            await wrapper.find('.sw-tax-list__reset-action').trigger('click');
            await flushPromises();

            expect(saveMock).toHaveBeenCalledWith(expect.objectContaining({ id: 'r', taxRate: 19 }));
        });

        it('acknowledges a modified rule with keep my rate', async () => {
            saveMock.mockClear();
            const { wrapper } = await init(['tax.editor'], [rule({ taxRate: 20, shippedAt: '2026-01-01T00:00:00Z' })]);

            await wrapper.find('.sw-tax-list__keep-mine-action').trigger('click');
            await flushPromises();

            const saved = saveMock.mock.calls[0][0];
            expect(saved.taxRate).toBe(20);
            expect(Date.parse(saved.shippedReviewedAt)).toBeGreaterThan(Date.parse('2026-01-01T00:00:00Z'));
        });

        it('never acknowledges earlier than shippedAt, even with a slow client clock', async () => {
            saveMock.mockClear();
            const future = '2999-01-01T00:00:00.000Z';
            const { wrapper } = await init(['tax.editor'], [rule({ taxRate: 20, shippedAt: future })]);

            await wrapper.find('.sw-tax-list__keep-mine-action').trigger('click');
            await flushPromises();

            expect(saveMock.mock.calls[0][0].shippedReviewedAt).toBe(future);
        });

        it('leaves the grid row untouched and notifies when the save fails', async () => {
            saveMock.mockClear();
            const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
            const row = rule({ taxRate: 20 });
            const { wrapper } = await init(['tax.editor'], [row]);
            state.saveFails = true;

            await wrapper.find('.sw-tax-list__reset-action').trigger('click');
            await flushPromises();

            expect(row.taxRate).toBe(20);
            expect(notificationSpy).toHaveBeenCalledWith(
                expect.objectContaining({
                    variant: 'error',
                    message: 'sw-settings-tax.taxRuleCard.messageSaveError',
                }),
            );
            notificationSpy.mockRestore();
        });

        it('hides keep my rate once the change is acknowledged', async () => {
            const { wrapper } = await init(
                ['tax.editor'],
                [rule({ taxRate: 20, shippedAt: '2026-01-01T00:00:00Z', shippedReviewedAt: '2026-02-01T00:00:00Z' })],
            );
            expect(wrapper.find('.sw-tax-list__keep-mine-action').exists()).toBe(false);
            expect(wrapper.find('.sw-tax-list__reset-action').exists()).toBe(true);
        });

        it('shows keep my rate again after a newer shipped change', async () => {
            const { wrapper } = await init(
                ['tax.editor'],
                [rule({ taxRate: 20, shippedAt: '2026-03-01T00:00:00Z', shippedReviewedAt: '2026-02-01T00:00:00Z' })],
            );

            expect(wrapper.find('.sw-tax-list__keep-mine-action').exists()).toBe(true);
        });

        it('offers neither action on non-modified rows or without tax.editor', async () => {
            const plain = await init(['tax.editor'], [rule({}), rule({ shippedTaxRate: null })]);
            expect(plain.wrapper.find('.sw-tax-list__reset-action').exists()).toBe(false);
            expect(plain.wrapper.find('.sw-tax-list__keep-mine-action').exists()).toBe(false);

            const viewer = await init([], [rule({ taxRate: 20 })]);
            expect(viewer.wrapper.find('.sw-tax-list__reset-action').exists()).toBe(false);
            expect(viewer.wrapper.find('.sw-tax-list__keep-mine-action').exists()).toBe(false);
        });
    });
});
