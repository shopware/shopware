import { mount } from '@vue/test-utils';

/**
 * @sw-package checkout
 */
async function createWrapper({ currentRule = null, repository = null } = {}) {
    return mount(
        await wrapTestComponent('sw-settings-tax-rule-modal', {
            sync: true,
        }),
        {
            global: {
                renderStubDefaultSlot: true,
                mocks: {
                    $t: (key, params) => (params ? `${key} ${JSON.stringify(params)}` : key),
                },
                stubs: {
                    'sw-modal': await wrapTestComponent('sw-modal'),
                    'sw-container': true,
                    'sw-entity-single-select': true,
                    'mt-number-field': true,
                    'sw-datepicker': true,
                    'sw-loader': true,
                    'router-link': true,
                },
                provide: {
                    ...(repository ? { repositoryFactory: { create: () => repository } } : {}),
                    shortcutService: {
                        stopEventListener: () => {},
                        startEventListener: () => {},
                    },
                },
            },
            props: {
                tax: {
                    id: '55a0817ba3314dd2a1ba4d94fe74a72b',
                    name: 'Standard rate',
                    position: 1,
                },
                currentRule: currentRule ?? {
                    countryId: '29a0a053e55947888c350caa48bf4f1d',
                    country: {
                        id: '29a0a053e55947888c350caa48bf4f1d',
                        name: 'VietNam',
                    },
                },
            },
        },
    );
}

describe('sw-settings-tax-rule-modal', () => {
    let wrapper;

    beforeEach(async () => {
        wrapper = await createWrapper();
    });

    it('should house a country criteria', async () => {
        expect(wrapper.vm.countryCriteria).toEqual(
            expect.objectContaining({
                page: 1,
                limit: 25,
                sortings: expect.arrayContaining([
                    expect.objectContaining({
                        field: 'name',
                        order: 'ASC',
                        naturalSorting: false,
                    }),
                ]),
            }),
        );
    });

    it('should have a tax rate field with a correct "digits" property', async () => {
        await flushPromises();
        const taxRateField = wrapper.find('mt-number-field-stub[label="sw-settings-tax.taxRuleCard.labelTaxRate"]');

        expect(taxRateField.attributes('digits')).toBe('3');
    });

    /**
     * @behavior
     * @see adr/2026-11-26-own-the-default-tax-rates-end-to-end.md
     */
    describe('scheduling guard', () => {
        const future = new Date(Date.now() + 30 * 24 * 3600 * 1000).toISOString();
        const past = new Date(Date.now() - 30 * 24 * 3600 * 1000).toISOString();

        const createRule = (overrides = {}, storedActiveFrom = null) => ({
            id: 'rule-1',
            taxId: 'tax-1',
            countryId: 'country-1',
            taxRuleTypeId: 'type-1',
            data: { states: [] },
            taxRate: 20,
            activeFrom: future,
            _origin: { activeFrom: storedActiveFrom, taxId: 'tax-1', countryId: 'country-1' },
            isNew: () => false,
            ...overrides,
        });

        const createRepository = ({ total = 0, searchError = null } = {}) => ({
            search: jest.fn(() => (searchError ? Promise.reject(searchError) : Promise.resolve({ total }))),
            save: jest.fn(() => Promise.resolve()),
            create: jest.fn(() => ({ id: 'rule-2' })),
            get: jest.fn(() => Promise.resolve({ technicalName: 'entire_country' })),
        });

        afterEach(() => {
            wrapper.unmount();
            document.body.innerHTML = '';
        });

        async function setup(ruleOverrides = {}, repositoryOptions = {}, storedActiveFrom = null) {
            wrapper.unmount();
            const repository = createRepository(repositoryOptions);
            const rule = createRule(ruleOverrides, storedActiveFrom);
            wrapper = await createWrapper({ currentRule: rule, repository });
            await flushPromises();

            return { repository, rule };
        }

        async function clickSave() {
            await wrapper.get('.sw-settings-tax-rule-modal__save').trigger('click');
            await flushPromises();
        }

        async function clickGuard(name) {
            // the modal moves itself to the document body
            document.body.querySelector(`.sw-settings-tax-rule-modal__scheduling-guard-${name}`).click();
            await flushPromises();
        }

        const guardButton = () => document.body.querySelector('.sw-settings-tax-rule-modal__scheduling-guard-add-rule');

        /** @behavior */
        it('asks before moving the only rule of a country into the future', async () => {
            const { repository } = await setup();

            await clickSave();

            expect(guardButton()).not.toBeNull();
            expect(repository.save).not.toHaveBeenCalled();
        });

        /** @behavior */
        it.each([
            [
                'the rule is new',
                { isNew: () => true },
                {},
                null,
            ],
            [
                'the date is not in the future',
                { activeFrom: past },
                {},
                null,
            ],
            [
                'there is no date',
                { activeFrom: null },
                {},
                null,
            ],
            [
                'the stored rule was already scheduled',
                {},
                {},
                future,
            ],
            [
                'a sibling rule exists',
                {},
                { total: 1 },
                null,
            ],
        ])('saves directly when %s', async (_name, ruleOverrides, repositoryOptions, storedActiveFrom) => {
            const { repository, rule } = await setup(ruleOverrides, repositoryOptions, storedActiveFrom);

            await clickSave();

            expect(guardButton()).toBeNull();
            expect(repository.save).toHaveBeenCalledWith(rule, expect.anything());
            expect(wrapper.emitted('modal-close')).toHaveLength(1);
        });

        /** @behavior */
        it('looks up siblings of the same tax group and country', async () => {
            const { repository } = await setup();

            await clickSave();

            expect(repository.search.mock.calls[0][0].filters).toEqual(
                expect.arrayContaining([
                    { type: 'equals', field: 'taxId', value: 'tax-1' },
                    { type: 'equals', field: 'countryId', value: 'country-1' },
                ]),
            );
        });

        /** @behavior */
        it('adds a new rule with the edited values and leaves the original unsaved', async () => {
            const { repository, rule } = await setup();
            await clickSave();

            await clickGuard('add-rule');

            const newRule = repository.create.mock.results[0].value;
            expect(newRule).toEqual({
                id: 'rule-2',
                taxId: 'tax-1',
                countryId: 'country-1',
                taxRuleTypeId: 'type-1',
                data: { states: [] },
                taxRate: 20,
                activeFrom: future,
            });
            expect(repository.save).toHaveBeenCalledTimes(1);
            expect(repository.save).toHaveBeenCalledWith(newRule, expect.anything());
            expect(repository.save).not.toHaveBeenCalledWith(rule, expect.anything());
            expect(wrapper.emitted('modal-close')).toHaveLength(1);
        });

        /** @behavior */
        it('saves the edit as it is when the merchant chooses to save anyway', async () => {
            const { repository, rule } = await setup();
            await clickSave();

            await clickGuard('save-anyway');

            expect(repository.save).toHaveBeenCalledWith(rule, expect.anything());
            expect(guardButton()).toBeNull();
            expect(wrapper.emitted('modal-close')).toHaveLength(1);
        });

        /** @behavior */
        it('returns to the modal with the edit intact on cancel', async () => {
            const { repository, rule } = await setup();
            await clickSave();

            await clickGuard('cancel');

            expect(guardButton()).toBeNull();
            expect(repository.save).not.toHaveBeenCalled();
            expect(wrapper.emitted('modal-close')).toBeUndefined();
            expect(rule.activeFrom).toBe(future);
        });

        /** @behavior */
        it('does not save and notifies when the sibling lookup fails', async () => {
            const { repository } = await setup({}, { searchError: new Error('boom') });
            const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');

            await clickSave();

            expect(repository.save).not.toHaveBeenCalled();
            expect(guardButton()).toBeNull();
            expect(notificationSpy).toHaveBeenCalledWith(
                expect.objectContaining({
                    variant: 'error',
                    message: 'sw-settings-tax.taxRuleCard.messageSiblingCheckError',
                }),
            );
        });

        /** @behavior */
        it('looks up siblings of the stored country when the country is changed', async () => {
            const { repository } = await setup({ countryId: 'country-2' });

            await clickSave();

            expect(repository.search.mock.calls[0][0].filters).toEqual(
                expect.arrayContaining([{ type: 'equals', field: 'countryId', value: 'country-1' }]),
            );
        });

        /** @behavior */
        it('checks siblings once when confirmed twice and disables the buttons meanwhile', async () => {
            const { repository } = await setup();
            let resolveSearch;
            repository.search.mockImplementation(
                () =>
                    new Promise((resolve) => {
                        resolveSearch = resolve;
                    }),
            );

            const save = wrapper.get('.sw-settings-tax-rule-modal__save');
            await save.trigger('click');
            await save.trigger('click');

            expect(repository.search).toHaveBeenCalledTimes(1);
            expect(save.attributes('disabled')).toBeDefined();

            resolveSearch({ total: 0 });
            await flushPromises();

            expect(guardButton()).not.toBeNull();
        });

        /** @behavior */
        it('does not save when the modal was closed during the sibling check', async () => {
            const { repository } = await setup({ activeFrom: future }, { total: 1 });
            let resolveSearch;
            repository.search.mockImplementation(
                () =>
                    new Promise((resolve) => {
                        resolveSearch = resolve;
                    }),
            );

            await wrapper.get('.sw-settings-tax-rule-modal__save').trigger('click');
            await wrapper.get('.sw-modal__close').trigger('click');
            resolveSearch({ total: 1 });
            await flushPromises();

            expect(repository.save).not.toHaveBeenCalled();
        });

        /** @behavior */
        it('notifies and keeps the modal open when saving the new rule fails', async () => {
            const { repository } = await setup();
            const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
            await clickSave();
            repository.save.mockImplementation(() => Promise.reject(new Error('boom')));

            await clickGuard('add-rule');

            expect(notificationSpy).toHaveBeenCalledWith(
                expect.objectContaining({ message: 'sw-settings-tax.taxRuleCard.messageSaveError' }),
            );
            expect(wrapper.emitted('modal-close')).toBeUndefined();
            expect(wrapper.find('.sw-settings-tax-rule-modal__save').exists()).toBe(true);
        });

        /** @behavior */
        it('shows the formatted date in the guard text', async () => {
            await setup();

            await clickSave();

            const expectedDate = Shopware.Utils.format.date(future);
            expect(document.body.querySelector('.sw-settings-tax-rule-modal__scheduling-guard').textContent).toContain(
                expectedDate,
            );
        });
    });
});
