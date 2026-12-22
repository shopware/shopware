/**
 * @sw-package checkout
 */
import {
    applyKeepMyRate,
    applyResetToShopwareRate,
    createShippedRulesCriteria,
    getOrigin,
    isModified,
    needsReview,
    saveReloaded,
} from './shipped-tax-rate.service';
import type { ShippedRateRule } from './shipped-tax-rate.service';

const rule = (overrides: Partial<ShippedRateRule> = {}): ShippedRateRule => ({
    id: 'r',
    taxRate: 20,
    shippedTaxRate: 19,
    shippedAt: '2026-03-01T00:00:00Z',
    shippedReviewedAt: null,
    ...overrides,
});

/**
 * @behavior
 * @see adr/2026-11-26-own-the-default-tax-rates-end-to-end.md
 */
describe('module/sw-settings-tax/service/shipped-tax-rate.service', () => {
    describe('getOrigin', () => {
        /** @behavior */
        it('is yours without a baseline', () => {
            expect(getOrigin(rule({ shippedTaxRate: null }))).toBe('yours');
            expect(getOrigin(rule({ shippedTaxRate: undefined }))).toBe('yours');
        });

        /** @behavior */
        it('is shopware within the tolerance', () => {
            expect(getOrigin(rule({ taxRate: 19.0004 }))).toBe('shopware');
        });

        /** @behavior */
        it('is modified outside the tolerance', () => {
            expect(getOrigin(rule({ taxRate: 19.001 }))).toBe('modified');
            expect(isModified(rule())).toBe(true);
            expect(isModified(rule({ taxRate: 19 }))).toBe(false);
        });
    });

    describe('needsReview', () => {
        /** @behavior */
        it('needs review when never reviewed', () => {
            expect(needsReview(rule())).toBe(true);
        });

        /** @behavior */
        it('is quiet once reviewed after the shipped change', () => {
            expect(needsReview(rule({ shippedReviewedAt: '2026-04-01T00:00:00Z' }))).toBe(false);
        });

        /** @behavior */
        it('is raised again by a newer shipped change', () => {
            expect(needsReview(rule({ shippedAt: '2026-05-01T00:00:00Z', shippedReviewedAt: '2026-04-01T00:00:00Z' }))).toBe(
                true,
            );
        });

        /** @behavior */
        it('never needs review for rules that are not modified', () => {
            expect(needsReview(rule({ taxRate: 19 }))).toBe(false);
            expect(needsReview(rule({ shippedTaxRate: null }))).toBe(false);
        });
    });

    describe('changes', () => {
        /** @behavior */
        it('resets the rate to the shipped rate', () => {
            const changed = rule();

            applyResetToShopwareRate(changed);

            expect(changed.taxRate).toBe(19);
        });

        /** @behavior */
        it('acknowledges no earlier than shippedAt', () => {
            const future = '2999-01-01T00:00:00.000Z';
            const changed = rule({ shippedAt: future });

            applyKeepMyRate(changed);

            expect(changed.shippedReviewedAt).toBe(future);
            expect(changed.taxRate).toBe(20);
        });

        /** @behavior */
        it('acknowledges with the current time when it is later than shippedAt', () => {
            const changed = rule();

            applyKeepMyRate(changed);

            expect(Date.parse(changed.shippedReviewedAt as string)).toBeGreaterThan(Date.parse('2026-03-01T00:00:00Z'));
        });
    });

    describe('saveReloaded', () => {
        /** @behavior */
        it('saves the change on a freshly loaded entity', async () => {
            const stored = rule();
            const save = jest.fn().mockResolvedValue(undefined);
            const repository = { get: jest.fn().mockResolvedValue({ ...stored }), save };

            await saveReloaded(repository, 'r', applyResetToShopwareRate);

            expect(repository.get).toHaveBeenCalledWith('r');
            expect(save).toHaveBeenCalledWith(expect.objectContaining({ taxRate: 19 }));
            expect(stored.taxRate).toBe(20);
        });

        /** @behavior */
        it('rejects when the rule is gone', async () => {
            const repository = { get: jest.fn().mockResolvedValue(null), save: jest.fn() };

            await expect(saveReloaded(repository, 'r', applyKeepMyRate)).rejects.toThrow('not found');
            expect(repository.save).not.toHaveBeenCalled();
        });

        /** @behavior */
        it('rejects when the save fails', async () => {
            const repository = {
                get: jest.fn().mockResolvedValue(rule()),
                save: jest.fn().mockRejectedValue(new Error('fail')),
            };

            await expect(saveReloaded(repository, 'r', applyKeepMyRate)).rejects.toThrow('fail');
        });
    });

    /** @behavior */
    it('queries the rules that carry a baseline', () => {
        const criteria = createShippedRulesCriteria();

        expect(criteria.limit).toBe(500);
        expect(JSON.stringify(criteria.filters)).toContain('shippedTaxRate');
    });
});
