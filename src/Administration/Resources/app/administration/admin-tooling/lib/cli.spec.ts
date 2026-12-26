/**
 * @sw-package framework
 */

import { ensureTooling } from './cache';
import { main } from './cli';
import { ToolingFetchError, ToolingSetupError } from './errors';

jest.mock('./cache');
jest.mock('./runtime');

describe('admin-tooling/lib/cli', () => {
    let stdout: jest.SpyInstance;
    let stderr: jest.SpyInstance;

    const printed = (spy: jest.SpyInstance) => spy.mock.calls.map(([message]) => String(message)).join('\n');

    beforeEach(() => {
        jest.mocked(ensureTooling).mockReset();
        stdout = jest.spyOn(console, 'log').mockImplementation(() => {});
        stderr = jest.spyOn(console, 'error').mockImplementation(() => {});
    });

    /** @characterization */
    it('prints the commands on request, and treats a call without a command as wrong usage', async () => {
        expect(await main(['--help'], {})).toBe(0);
        expect(await main([], {})).toBe(2);
        expect(printed(stdout)).toContain('upgrade <extension>   Apply the codemods');
    });

    /** @characterization */
    it('prints the help of a command', async () => {
        expect(
            await main(
                [
                    'help',
                    'upgrade',
                ],
                {},
            ),
        ).toBe(0);
        expect(printed(stdout)).toContain('--max-version <version>');
    });

    /** @characterization */
    it('prints the version of the package', async () => {
        expect(await main(['--version'], {})).toBe(0);
        expect(printed(stdout)).toMatch(/^\d+\.\d+\.\d+$/);
    });

    /** @characterization */
    it('answers wrong usage with the reason, the help and exit code 2', async () => {
        expect(await main(['uprgade'], {})).toBe(2);
        expect(printed(stderr)).toContain('Unknown command "uprgade".');

        expect(
            await main(
                [
                    'upgrade',
                    '--max-version=latest',
                    'MyPlugin',
                ],
                {},
            ),
        ).toBe(2);
        expect(printed(stderr)).toContain('--max-version must be a Shopware version');
        expect(printed(stderr)).toContain('admin-tooling upgrade <extension> [options]');
    });

    /** @characterization */
    it.each([
        new ToolingFetchError('git ls-remote failed: Could not resolve host: github.com'),
        new ToolingSetupError('npm install failed for the tooling:\nnpm error code ETARGET'),
    ])('answers tooling that could not be fetched or set up with the reason and exit code 1', async (error) => {
        jest.mocked(ensureTooling).mockRejectedValue(error);

        expect(
            await main(
                [
                    'upgrade',
                    '--list',
                ],
                {},
            ),
        ).toBe(1);
        expect(printed(stderr)).toBe(error.message);
    });

    /** @characterization */
    it('does not hide an error it does not know', async () => {
        jest.mocked(ensureTooling).mockRejectedValue(new TypeError('boom'));

        await expect(
            main(
                [
                    'upgrade',
                    '--list',
                ],
                {},
            ),
        ).rejects.toThrow('boom');
    });
});
