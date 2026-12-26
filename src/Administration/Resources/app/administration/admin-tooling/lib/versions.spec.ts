/**
 * @sw-package framework
 */

import { compareVersions, parseVersion, pickTarget } from './versions';

function version(input: string) {
    const parsed = parseVersion(input);

    if (!parsed) {
        throw new Error(`${input} is not a version`);
    }

    return parsed;
}

describe('admin-tooling/lib/versions', () => {
    /** @characterization */
    it('reads the codemod group from two to four version parts and drops prefix and suffix', () => {
        expect(version('6.7').target).toBe('6.7');
        expect(version('6.7.5.0').target).toBe('6.7');
        expect(version('v6.10.2')).toEqual({
            version: '6.10.2',
            parts: [
                6,
                10,
                2,
            ],
            target: '6.10',
        });
        expect(version('6.8.0.0-rc1').version).toBe('6.8.0.0');
    });

    /** @characterization */
    it.each([
        '6',
        'next-major',
        '6.x',
        '6.7.1.2.3',
        '',
    ])('rejects "%s", which is no Shopware version', (input) => {
        expect(parseVersion(input)).toBeNull();
    });

    /** @characterization */
    it('counts a missing part as 0 and compares numerically', () => {
        expect(compareVersions(version('6.7'), version('6.7.0.0'))).toBe(0);
        expect(compareVersions(version('6.10'), version('6.9.5'))).toBeGreaterThan(0);
        expect(compareVersions(version('6.7.4'), version('6.7.10'))).toBeLessThan(0);
    });

    /**
     * The mapping of --max-version to the --target of the upgrade script.
     * @characterization
     */
    it('picks the newest codemod group that is not newer than the version', () => {
        const targets = [
            '6.6',
            '6.7',
            '6.8',
        ];

        expect(pickTarget(version('6.7.5.0'), targets)).toBe('6.7');
        expect(pickTarget(version('6.9'), targets)).toBe('6.8');
        expect(
            pickTarget(version('6.10.1'), [
                '6.8',
                '6.6',
                '6.9',
            ]),
        ).toBe('6.9');
        expect(pickTarget(version('6.5.8.0'), targets)).toBeNull();
    });
});
