/**
 * @sw-package framework
 */

/**
 * @private
 */
export type SystemCheckStatus = 'OK' | 'UNKNOWN' | 'SKIPPED' | 'WARNING' | 'ERROR' | 'FAILURE';

/**
 * The last stored result of a check.
 *
 * @private
 */
export type SystemCheckResult = {
    name: string;
    status: SystemCheckStatus;
    healthy: boolean | null;
    message: string;
    extra: Record<string, unknown>;
    checkedAt: string;
};

/**
 * @private
 */
export type SystemCheck = {
    name: string;
    category: string;
    tags: string[];
    // seconds a result stays current, older results are outdated
    ttl: number;
    // null until the check ran for the first time
    result: SystemCheckResult | null;
};

/**
 * Snippet keys of the status labels.
 *
 * @private
 */
export const STATUS_LABELS: Record<SystemCheckStatus, string> = {
    OK: 'sw-settings-system-check.status.OK',
    SKIPPED: 'sw-settings-system-check.status.SKIPPED',
    UNKNOWN: 'sw-settings-system-check.status.UNKNOWN',
    WARNING: 'global.default.warning',
    ERROR: 'global.default.error',
    FAILURE: 'sw-settings-system-check.status.FAILURE',
};

/**
 * Variants of the mt-badge per check status.
 *
 * @private
 */
export const STATUS_COLORS: Record<SystemCheckStatus, string> = {
    OK: 'positive',
    SKIPPED: 'neutral',
    UNKNOWN: 'info',
    WARNING: 'attention',
    ERROR: 'critical',
    FAILURE: 'critical',
};

const ATTENTION_STATUSES: SystemCheckStatus[] = [
    'WARNING',
    'ERROR',
    'FAILURE',
    'UNKNOWN',
];

/**
 * @private
 */
export function needsAttention(check: SystemCheck): boolean {
    return !!check.result && ATTENTION_STATUSES.includes(check.result.status);
}

/**
 * The check's result is older than its TTL, so a run gives a more current one.
 *
 * @private
 */
export function isOutdated(check: SystemCheck, now: number = Date.now()): boolean {
    return !!check.result && new Date(check.result.checkedAt).getTime() + check.ttl * 1000 < now;
}
