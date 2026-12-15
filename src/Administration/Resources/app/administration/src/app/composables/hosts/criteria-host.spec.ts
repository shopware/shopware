/**
 * @sw-package framework
 */
import { computed } from 'vue';
import { useCriteriaHost } from './criteria-host';
import { isHost } from './define-host';
import type { CriteriaDraft } from './criteria-host';

const { Criteria } = Shopware.Data;

describe('src/app/composables/hosts/criteria-host', () => {
    beforeEach(() => {
        jest.spyOn(console, 'error').mockImplementation(() => {});
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @characterization
     */
    it('applies every modify hook to the criteria core built, without changing core’s instance', () => {
        const host = useCriteriaHost('product');
        const coreCriteria = new Criteria(1, 1);

        host.modify((draft) => {
            draft.getAssociation('warehouseGroups').addAssociation('warehouses');

            return draft.addAssociation('warehouses');
        });

        const result = host.apply(coreCriteria);

        expect(result.hasAssociation('warehouses')).toBe(true);
        expect(result.getAssociation('warehouseGroups').hasAssociation('warehouses')).toBe(true);
        expect(coreCriteria.hasAssociation('warehouses')).toBe(false);
    });

    /**
     * @characterization
     */
    it('keeps paging and the root sorting with core', () => {
        const host = useCriteriaHost('product');

        host.modify((draft) => {
            (draft as unknown as { setLimit: (limit: number) => void }).setLimit(500);

            return draft;
        });

        const result = host.apply(new Criteria(1, 25));

        expect(result.getLimit()).toBe(25);
        expect(console.error).toHaveBeenCalledWith(
            '[host criteria:product] "modify" of core failed and is skipped for this run.',
            new Error('[criteria host] "setLimit" is not available on a criteria draft.'),
        );
    });

    /**
     * @characterization
     */
    it('allows sorting associations', () => {
        const host = useCriteriaHost('product');

        host.modify((draft) => {
            draft.getAssociation('media').addSorting(Criteria.sort('position'));

            return draft;
        });

        const result = host.apply(new Criteria(1, 1));

        expect(result.getAssociation('media').sortings).toEqual([Criteria.sort('position')]);
    });

    /**
     * @characterization
     */
    it('drops only the changes of a hook that throws', () => {
        const host = useCriteriaHost('product');

        host.modify((draft) => draft.addAssociation('kept'));
        host.modify((draft) => {
            draft.addAssociation('dropped');
            throw new Error('bug');
        });

        const result = host.apply(new Criteria(1, 1));

        expect(result.hasAssociation('kept')).toBe(true);
        expect(result.hasAssociation('dropped')).toBe(false);
    });

    /**
     * @characterization
     */
    it('drops the changes of a hook that does not return its draft', () => {
        const host = useCriteriaHost('product');

        host.modify(((draft: CriteriaDraft) => {
            draft.addAssociation('dropped');
        }) as never);
        host.modify(((draft: CriteriaDraft) => draft.getAssociation('media').addAssociation('dropped')) as never);

        const result = host.apply(new Criteria(1, 1));

        expect(result.hasAssociation('dropped')).toBe(false);
        expect(result.hasAssociation('media')).toBe(false);
        expect(console.error).toHaveBeenCalledTimes(2);
        expect(console.error).toHaveBeenCalledWith(
            '[host criteria:product] "modify" of core failed and is skipped for this run.',
            new Error('modify must return the draft it received, e.g. `return draft.addAssociation(…)`.'),
        );
    });

    /**
     * @characterization
     */
    it('rebuilds a computed that applies it when a hook is registered later', () => {
        const host = useCriteriaHost('product');
        const criteria = computed(() => host.apply(new Criteria(1, 1)));

        expect(criteria.value.hasAssociation('late')).toBe(false);

        host.modify((draft) => draft.addAssociation('late'));

        expect(criteria.value.hasAssociation('late')).toBe(true);
    });

    /**
     * @characterization
     */
    it('is recognised as a host', () => {
        expect(isHost(useCriteriaHost('product'))).toBe(true);
        expect(isHost({})).toBe(false);
    });
});
