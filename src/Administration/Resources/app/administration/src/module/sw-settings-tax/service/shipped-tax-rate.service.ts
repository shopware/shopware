/**
 * @sw-package checkout
 */

const SHIPPED_RATE_TOLERANCE = 0.0005;

type RateOrigin = 'yours' | 'shopware' | 'modified';

/**
 * @private
 */
export interface ShippedRateRule {
    id: string;
    taxRate: number;
    shippedTaxRate?: number | null;
    shippedAt?: string | null;
    shippedReviewedAt?: string | null;
}

/**
 * @private
 */
export interface ShippedRateRuleRepository<T extends ShippedRateRule = ShippedRateRule> {
    get(id: string): Promise<T | null>;
    save(rule: T): Promise<unknown>;
}

/**
 * @private
 */
export function createShippedRulesCriteria(): InstanceType<typeof Shopware.Data.Criteria> {
    const { Criteria } = Shopware.Data;
    // the database cannot compare two columns, so the bounded set of shipped rules is narrowed down on the client
    const criteria = new Criteria(1, 500);

    criteria.addFilter(Criteria.not('AND', [Criteria.equals('shippedTaxRate', null)]));

    return criteria;
}

/**
 * @private
 */
export function getOrigin(rule: ShippedRateRule): RateOrigin {
    if (rule.shippedTaxRate === null || rule.shippedTaxRate === undefined) {
        return 'yours';
    }

    return Math.abs(rule.taxRate - rule.shippedTaxRate) < SHIPPED_RATE_TOLERANCE ? 'shopware' : 'modified';
}

/**
 * @private
 */
export function isModified(rule: ShippedRateRule): boolean {
    return getOrigin(rule) === 'modified';
}

/**
 * A modified rule needs review until it is acknowledged, and again after Shopware ships a newer rate for it.
 *
 * @private
 */
export function needsReview(rule: ShippedRateRule): boolean {
    if (!isModified(rule)) {
        return false;
    }

    if (!rule.shippedReviewedAt) {
        return true;
    }

    return new Date(rule.shippedReviewedAt) < new Date(rule.shippedAt ?? 0);
}

/**
 * @private
 */
export function applyResetToShopwareRate(rule: ShippedRateRule): void {
    rule.taxRate = rule.shippedTaxRate as number;
}

/**
 * @private
 */
export function applyKeepMyRate(rule: ShippedRateRule): void {
    // never earlier than shippedAt, so a slow client clock cannot leave the change unacknowledged
    const reviewedAt = Math.max(Date.now(), new Date(rule.shippedAt ?? 0).getTime() || 0);

    rule.shippedReviewedAt = new Date(reviewedAt).toISOString();
}

/**
 * Applies the change to a freshly loaded entity, so a failed save leaves the caller's copy untouched.
 *
 * @private
 */
export async function saveReloaded<T extends ShippedRateRule>(
    repository: ShippedRateRuleRepository<T>,
    id: string,
    applyChange: (rule: T) => void,
): Promise<void> {
    const rule = await repository.get(id);

    if (!rule) {
        throw new Error(`Tax rule ${id} not found`);
    }

    applyChange(rule);
    await repository.save(rule);
}
