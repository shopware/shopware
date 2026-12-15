/**
 * @sw-package framework
 */
import { isOutdated, needsAttention, type SystemCheckStatus } from './types';

function check(status: SystemCheckStatus | null) {
    return {
        name: 'MyCheck',
        category: 'FEATURE',
        tags: [],
        ttl: 3600,
        result:
            status === null
                ? null
                : {
                      name: 'MyCheck',
                      status,
                      healthy: null,
                      message: '',
                      extra: {},
                      checkedAt: '2026-11-24T10:00:00+00:00',
                  },
    };
}

describe('module/sw-settings-system-check/types', () => {
    it.each([
        ['WARNING', true],
        ['ERROR', true],
        ['FAILURE', true],
        ['UNKNOWN', true],
        ['OK', false],
        ['SKIPPED', false],
    ] as const)('should say whether a %s result needs attention', (status, expected) => {
        expect(needsAttention(check(status))).toBe(expected);
    });

    it('should not ask for attention for a check that never ran', () => {
        expect(needsAttention(check(null))).toBe(false);
    });

    it.each([
        ['2026-11-24T10:59:59+00:00', false],
        ['2026-11-24T11:00:01+00:00', true],
    ])('should say whether the result is outdated at %s', (now, expected) => {
        expect(isOutdated(check('OK'), Date.parse(now))).toBe(expected);
    });

    it('should not call a check that never ran outdated', () => {
        expect(isOutdated(check(null), Date.parse('2026-11-25T10:00:00+00:00'))).toBe(false);
    });
});
