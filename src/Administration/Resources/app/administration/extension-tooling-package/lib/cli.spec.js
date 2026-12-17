/**
 * @sw-package framework
 */

const { nextMajor, parseArguments } = require('./cli');

describe('extension-tooling-package/lib/cli', () => {
    it('keeps its own options, forwards the rest, and passes Jest arguments after --', () => {
        expect(
            parseArguments([
                '--extension=plugins/Probe',
                '--shopware-version',
                '6.7.17.0',
                '--target=6.8',
                '--fix',
                '--',
                '--watch',
            ]),
        ).toEqual({
            own: { extension: 'plugins/Probe', 'shopware-version': '6.7.17.0' },
            forwarded: ['--target=6.8', '--fix'],
            passThrough: ['--watch'],
        });
    });

    it('rejects an own option without a value', () => {
        expect(() => parseArguments(['--extension'])).toThrow('--extension needs a value.');
        expect(() => parseArguments(['--extension', '--fix'])).toThrow('--extension needs a value.');
    });

    it('picks the major after a Shopware version, like Rector picks its rule set', () => {
        expect(nextMajor('6.7.17.0')).toBe('6.8');
        expect(nextMajor('6.6.10.4')).toBe('6.7');
        expect(nextMajor('trunk')).toBeNull();
    });
});
