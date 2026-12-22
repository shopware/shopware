/**
 * @sw-package checkout
 */
import { createSiblingRulesCriteria, movesRuleIntoFuture, needsSchedulingGuard } from './tax-rule-scheduling-guard.service';
import type { SchedulingEdit } from './tax-rule-scheduling-guard.service';

const now = new Date('2026-06-01T00:00:00Z');

const edit = (overrides: Partial<SchedulingEdit> = {}): SchedulingEdit => ({
    isNew: false,
    activeFrom: '2026-09-01T00:00:00Z',
    storedActiveFrom: null,
    now,
    ...overrides,
});

/**
 * @behavior
 * @see adr/2026-11-26-own-the-default-tax-rates-end-to-end.md
 */
describe('module/sw-settings-tax/service/tax-rule-scheduling-guard.service', () => {
    describe('needsSchedulingGuard', () => {
        /** @behavior */
        it('applies when an existing, undated rule moves into the future without siblings', () => {
            expect(needsSchedulingGuard(edit(), 0)).toBe(true);
        });

        /** @behavior */
        it('applies when a rule dated in the past moves into the future', () => {
            expect(needsSchedulingGuard(edit({ storedActiveFrom: '2026-01-01T00:00:00Z' }), 0)).toBe(true);
        });

        /** @behavior */
        it('does not apply to a new rule', () => {
            expect(needsSchedulingGuard(edit({ isNew: true }), 0)).toBe(false);
        });

        /** @behavior */
        it('does not apply without a new date', () => {
            expect(needsSchedulingGuard(edit({ activeFrom: null }), 0)).toBe(false);
        });

        /** @behavior */
        it('does not apply to a date in the past', () => {
            expect(needsSchedulingGuard(edit({ activeFrom: '2026-01-01T00:00:00Z' }), 0)).toBe(false);
        });

        /** @behavior */
        it('does not apply when the stored rule was already scheduled', () => {
            expect(needsSchedulingGuard(edit({ storedActiveFrom: '2026-12-01T00:00:00Z' }), 0)).toBe(false);
        });

        /** @behavior */
        it('does not apply when a sibling rule exists', () => {
            expect(needsSchedulingGuard(edit(), 1)).toBe(false);
        });
    });

    describe('movesRuleIntoFuture', () => {
        /** @characterization */
        it('accepts Date instances', () => {
            expect(movesRuleIntoFuture(edit({ activeFrom: new Date('2026-09-01T00:00:00Z') }))).toBe(true);
        });
    });

    describe('createSiblingRulesCriteria', () => {
        /** @characterization */
        it('fetches a single row and only the total', () => {
            const criteria = createSiblingRulesCriteria({ id: 'r', taxId: 't', countryId: 'c' });

            expect(criteria.limit).toBe(1);
            expect(criteria.totalCountMode).toBe(1);
        });

        /** @behavior */
        it('looks for other rules of the same tax group and country', () => {
            const criteria = createSiblingRulesCriteria({ id: 'r', taxId: 't', countryId: 'c' });

            expect(criteria.filters).toEqual(
                expect.arrayContaining([
                    { type: 'equals', field: 'taxId', value: 't' },
                    { type: 'equals', field: 'countryId', value: 'c' },
                    { type: 'not', operator: 'AND', queries: [{ type: 'equals', field: 'id', value: 'r' }] },
                ]),
            );
        });
    });
});
