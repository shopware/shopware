import { mount } from '@vue/test-utils';

/**
 * @sw-package checkout
 */
type Rule = Record<string, unknown>;

const saveMock = jest.fn();
const state: { rows: Rule[]; saveFails: boolean; searchFails: boolean } = {
    rows: [],
    saveFails: false,
    searchFails: false,
};
let lastCriteria: {
    filters: unknown;
    limit: number;
    associations: { association: string }[];
    sortings: unknown[];
} | null = null;

async function createWrapper(privileges: string[] = []) {
    return mount(await wrapTestComponent('sw-settings-tax-review', { sync: true }), {
        global: {
            mocks: {
                $route: { meta: { $module: { icon: 'regular-chart-pie' } } },
            },
            provide: {
                repositoryFactory: {
                    create: () => ({
                        search: (criteria: typeof lastCriteria) => {
                            lastCriteria = criteria;

                            return state.searchFails ? Promise.reject(new Error('fail')) : Promise.resolve(state.rows);
                        },
                        get: (id: string) => Promise.resolve({ ...state.rows.find((row) => row.id === id) }),
                        save: (...args: unknown[]) => {
                            saveMock(...args);

                            return state.saveFails ? Promise.reject(new Error('fail')) : Promise.resolve();
                        },
                    }),
                },
                acl: {
                    can: (identifier?: string) => !identifier || privileges.includes(identifier),
                },
            },
            stubs: {
                'sw-page': {
                    template: `
                        <div class="sw-page">
                            <slot name="smart-bar-header"></slot>
                            <slot name="content"></slot>
                        </div>
                    `,
                },
                'sw-card-view': { template: '<div class="sw-card-view"><slot></slot></div>' },
                'mt-card': { template: '<div class="mt-card"><slot name="grid"></slot></div>' },
                'mt-empty-state': { template: '<div class="mt-empty-state"></div>' },
                'mt-badge': { template: '<span class="mt-badge"><slot></slot></span>' },
                'mt-button': {
                    template: '<button class="mt-button" @click="$emit(\'click\')"><slot></slot></button>',
                },
                'sw-data-grid': {
                    props: ['dataSource'],
                    template: `
                        <div class="sw-data-grid">
                            <div v-for="item in dataSource" :key="item.id" class="row" :data-id="item.id">
                                <slot name="column-tax.name" v-bind="{ item }"></slot>
                                <slot name="column-status" v-bind="{ item }"></slot>
                                <slot name="column-actions" v-bind="{ item }"></slot>
                            </div>
                        </div>
                    `,
                },
            },
        },
    });
}

describe('module/sw-settings-tax/page/sw-settings-tax-review', () => {
    const rule = (overrides: Rule = {}): Rule => ({
        id: 'r',
        taxRate: 20,
        shippedTaxRate: 19,
        shippedAt: '2026-03-01T00:00:00Z',
        shippedReviewedAt: null,
        country: { name: 'Germany' },
        tax: { name: 'Standard rate', technicalName: 'standard_rate' },
        ...overrides,
    });

    const init = async (privileges: string[], rows: Rule[], searchFails = false) => {
        state.rows = rows;
        state.saveFails = false;
        state.searchFails = searchFails;
        saveMock.mockClear();

        const wrapper = await createWrapper(privileges);
        await flushPromises();

        return wrapper;
    };

    /**
     * @behavior
     * @see adr/2026-11-26-own-the-default-tax-rates-end-to-end.md
     */
    describe('listing', () => {
        /** @behavior */
        it('requests the rules that carry a baseline, sorted by country', async () => {
            await init(['tax.viewer'], []);

            expect(JSON.stringify(lastCriteria?.filters)).toContain('shippedTaxRate');
            expect(lastCriteria?.limit).toBe(500);
            expect(lastCriteria?.associations.map((association) => association.association)).toEqual(
                expect.arrayContaining(['country', 'tax', 'type']),
            );
            expect(lastCriteria?.sortings[0]).toEqual(expect.objectContaining({ field: 'country.name', order: 'ASC' }));
        });

        /** @behavior */
        it('keeps only rules whose rate differs from the shipped rate', async () => {
            const wrapper = await init(
                ['tax.viewer'],
                [rule({ id: 'a' }), rule({ id: 'b', taxRate: 19 }), rule({ id: 'c', taxRate: 19.0004 })],
            );

            expect(wrapper.findAll('.row').map((row) => row.attributes('data-id'))).toEqual(['a']);
        });

        /** @behavior */
        it('shows the empty state when nothing differs', async () => {
            const wrapper = await init(['tax.viewer'], [rule({ taxRate: 19 })]);

            expect(wrapper.find('.mt-empty-state').exists()).toBe(true);
            expect(wrapper.find('.sw-data-grid').exists()).toBe(false);
        });

        /** @behavior */
        it('shows an error state and notifies instead of the empty state when loading fails', async () => {
            const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
            const wrapper = await init(['tax.viewer'], [], true);

            expect(wrapper.find('.sw-settings-tax-review__error-state').exists()).toBe(true);
            expect(wrapper.find('.sw-settings-tax-review__empty-state').exists()).toBe(false);
            expect(notificationSpy).toHaveBeenCalledWith(
                expect.objectContaining({ variant: 'error', message: 'sw-settings-tax.review.messageLoadError' }),
            );
            notificationSpy.mockRestore();
        });

        /** @behavior */
        it('shows the translated name of a shipped tax group', async () => {
            const wrapper = await init(['tax.viewer'], [rule()]);

            expect(wrapper.find('.row').text()).toContain('global.tax-rates.Standard rate');
        });

        /** @behavior */
        it('shows needs review until acknowledged, then kept', async () => {
            const wrapper = await init(
                ['tax.viewer'],
                [
                    rule({ id: 'a' }),
                    rule({ id: 'b', shippedReviewedAt: '2026-04-01T00:00:00Z' }),
                    rule({ id: 'c', shippedAt: '2026-05-01T00:00:00Z', shippedReviewedAt: '2026-04-01T00:00:00Z' }),
                ],
            );

            expect(wrapper.findAll('.sw-settings-tax-review__status-needs-review')).toHaveLength(2);
            expect(wrapper.findAll('.sw-settings-tax-review__status-kept')).toHaveLength(1);
        });
    });

    /**
     * @behavior
     * @see adr/2026-11-26-own-the-default-tax-rates-end-to-end.md
     */
    describe('actions', () => {
        /** @behavior */
        it('keeps the merchant rate and acknowledges it', async () => {
            const wrapper = await init(['tax.editor'], [rule()]);

            await wrapper.find('.sw-settings-tax-review__keep-action').trigger('click');
            await flushPromises();

            const saved = (saveMock.mock.calls[0] as [{ taxRate: number; shippedReviewedAt: string }])[0];
            expect(saved.taxRate).toBe(20);
            expect(Date.parse(saved.shippedReviewedAt)).toBeGreaterThan(Date.parse('2026-03-01T00:00:00Z'));
        });

        /** @behavior */
        it('resets to the Shopware rate', async () => {
            const wrapper = await init(['tax.editor'], [rule()]);

            await wrapper.find('.sw-settings-tax-review__reset-action').trigger('click');
            await flushPromises();

            expect(saveMock).toHaveBeenCalledWith(expect.objectContaining({ id: 'r', taxRate: 19 }));
        });

        /** @behavior */
        it('offers no keep action for an acknowledged row, but still a reset', async () => {
            const wrapper = await init(['tax.editor'], [rule({ shippedReviewedAt: '2026-04-01T00:00:00Z' })]);

            expect(wrapper.find('.sw-settings-tax-review__keep-action').exists()).toBe(false);
            expect(wrapper.find('.sw-settings-tax-review__reset-action').exists()).toBe(true);
        });

        /** @behavior */
        it('offers no action without tax.editor', async () => {
            const wrapper = await init(['tax.viewer'], [rule()]);

            expect(wrapper.find('.sw-settings-tax-review__keep-action').exists()).toBe(false);
            expect(wrapper.find('.sw-settings-tax-review__reset-action').exists()).toBe(false);
        });

        /** @behavior */
        it('notifies when the save fails', async () => {
            const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
            const wrapper = await init(['tax.editor'], [rule()]);
            state.saveFails = true;

            await wrapper.find('.sw-settings-tax-review__reset-action').trigger('click');
            await flushPromises();

            expect(notificationSpy).toHaveBeenCalledWith(
                expect.objectContaining({ variant: 'error', message: 'sw-settings-tax.review.messageSaveError' }),
            );
            notificationSpy.mockRestore();
        });
    });
});
