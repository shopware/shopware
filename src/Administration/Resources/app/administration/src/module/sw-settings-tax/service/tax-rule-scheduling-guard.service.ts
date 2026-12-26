/**
 * @sw-package checkout
 */

/**
 * @private
 */
export interface SchedulingEdit {
    isNew: boolean;
    activeFrom: string | Date | null | undefined;
    storedActiveFrom: string | Date | null | undefined;
    now: Date;
}

/**
 * @private
 */
export interface SchedulingRule {
    id: string;
    taxId: string;
    countryId: string;
}

function isAfter(value: string | Date | null | undefined, now: Date): boolean {
    return !!value && new Date(value) > now;
}

/**
 * An edit that moves an active rule into the future deactivates it until then.
 *
 * @private
 */
export function movesRuleIntoFuture(edit: SchedulingEdit): boolean {
    if (edit.isNew || !isAfter(edit.activeFrom, edit.now)) {
        return false;
    }

    return !isAfter(edit.storedActiveFrom, edit.now);
}

/**
 * @private
 */
export function createSiblingRulesCriteria(rule: SchedulingRule): InstanceType<typeof Shopware.Data.Criteria> {
    const { Criteria } = Shopware.Data;
    const criteria = new Criteria(1, 1);

    criteria.addFilter(Criteria.equals('taxId', rule.taxId));
    criteria.addFilter(Criteria.equals('countryId', rule.countryId));
    criteria.addFilter(Criteria.not('AND', [Criteria.equals('id', rule.id)]));
    criteria.setTotalCountMode(1);

    return criteria;
}

/**
 * The guard applies when the edit would leave the country without any active rule.
 *
 * @private
 */
export function needsSchedulingGuard(edit: SchedulingEdit, siblingCount: number): boolean {
    return movesRuleIntoFuture(edit) && siblingCount === 0;
}
