/**
 * @sw-package framework
 *
 * The `upgrade` command: what it accepts, and what it hands to the upgrade script of the Administration.
 * The tooling itself is replaced, nothing is fetched or run.
 */

import fs from 'fs';
import os from 'os';
import path from 'path';
import { ensureTooling } from './cache';
import { UsageError } from './errors';
import { runUpgradeScript } from './runtime';
import { parseUpgradeArguments, runUpgrade, scriptArguments } from './upgrade';

jest.mock('./cache', () => ({
    ...jest.requireActual<Record<string, unknown>>('./cache'),
    ensureTooling: jest.fn(),
}));
jest.mock('./runtime');

const ADMINISTRATION_ROOT = '/cache/tooling/abc/src/Administration/Resources/app/administration';
const TOOLING = {
    administrationRoot: ADMINISTRATION_ROOT,
    commit: 'abc',
    ref: 'trunk',
    fetchedAt: '2026-12-23T00:00:00.000Z',
    targets: [
        '6.6',
        '6.7',
        '6.8',
    ],
};

type ScriptRun = ReturnType<typeof runUpgradeScript>;

function scriptRun(status: number | null): ScriptRun {
    return { status, stdout: '', stderr: '', pid: 1, signal: null, output: [] };
}

describe('admin-tooling/lib/upgrade', () => {
    describe('parseUpgradeArguments', () => {
        /** @characterization */
        it('reads the extension path, the version range and what to do with the result', () => {
            const options = parseUpgradeArguments(
                [
                    './MyPlugin',
                    '--min-version',
                    'v6.6.10.0',
                    '--max-version=6.7',
                    '--with',
                    'sfc-migration',
                    '--write',
                    '--json',
                ],
                {},
            );

            expect(options).toEqual(
                expect.objectContaining({
                    extension: './MyPlugin',
                    optIns: 'sfc-migration',
                    write: true,
                    skipGitCheck: false,
                    json: true,
                    toolingRef: 'trunk',
                    repository: 'https://github.com/shopware/shopware.git',
                    refreshTooling: false,
                }),
            );
            expect(options.minVersion?.version).toBe('6.6.10.0');
            expect(options.maxVersion?.target).toBe('6.7');
        });

        /** @characterization */
        it('needs no extension to list the codemods', () => {
            expect(
                parseUpgradeArguments(
                    [
                        '--list',
                        '--tooling-ref',
                        'v6.8.0.0',
                        '--refresh-tooling',
                    ],
                    {},
                ),
            ).toEqual({
                list: true,
                json: false,
                toolingRef: 'v6.8.0.0',
                repository: 'https://github.com/shopware/shopware.git',
                refreshTooling: true,
            });
        });

        /** @characterization */
        it('takes the ref and the repository of the tooling from the environment, and the ref from the option first', () => {
            const env = {
                SHOPWARE_ADMIN_TOOLING_REF: 'v6.8.0.0',
                SHOPWARE_ADMIN_TOOLING_REPOSITORY: 'https://git.example.com/shopware.git',
            };

            expect(parseUpgradeArguments(['--list'], env)).toEqual(
                expect.objectContaining({ toolingRef: 'v6.8.0.0', repository: 'https://git.example.com/shopware.git' }),
            );
            expect(
                parseUpgradeArguments(
                    [
                        '--list',
                        '--tooling-ref=trunk',
                    ],
                    env,
                ).toolingRef,
            ).toBe('trunk');
        });

        /** @characterization */
        it('takes a repository that is a folder on this machine by its full path', () => {
            const relative = path.relative(process.cwd(), os.tmpdir());

            expect(parseUpgradeArguments(['--list'], { SHOPWARE_ADMIN_TOOLING_REPOSITORY: relative }).repository).toBe(
                path.resolve(os.tmpdir()),
            );
        });

        /** @characterization */
        it.each<[string[], RegExp]>([
            [
                [],
                /path to the extension is missing/,
            ],
            [
                [
                    'a',
                    'b',
                ],
                /Expected one extension path, got 2: a, b/,
            ],
            [
                [
                    'a',
                    '--max-version',
                    'next-major',
                ],
                /--max-version must be a Shopware version like 6\.7 or 6\.7\.5\.0, got "next-major"/,
            ],
            [
                [
                    'a',
                    '--min-version',
                    '6.8',
                    '--max-version',
                    '6.7.9',
                ],
                /--min-version 6\.8 is newer than --max-version 6\.7\.9/,
            ],
            [
                [
                    'a',
                    '--wirte',
                ],
                /Unknown option '--wirte'/,
            ],
        ])('rejects %j before anything runs', (argv, message) => {
            expect(() => parseUpgradeArguments(argv, {})).toThrow(UsageError);
            expect(() => parseUpgradeArguments(argv, {})).toThrow(message);
        });
    });

    describe('scriptArguments', () => {
        /** @characterization */
        it('names the extension by its folder and passes the options of the script on', () => {
            const options = parseUpgradeArguments(
                [
                    './MyPlugin',
                    '--min-version=6.6.10.0',
                    '--max-version=6.7.5.0',
                    '--with=sfc-migration',
                    '--write',
                    '--skip-git-check',
                    '--json',
                ],
                {},
            );

            expect(scriptArguments(options, { extensionRoot: '/dev/MyPlugin', target: '6.7' })).toEqual([
                '--extension=/dev/MyPlugin',
                '--target=6.7',
                '--min-version=6.6.10.0',
                '--with=sfc-migration',
                '--write',
                '--skip-git-check',
                '--json',
            ]);
        });

        /** @characterization */
        it('leaves the target to the script without --max-version, which then runs every codemod', () => {
            const options = parseUpgradeArguments(['./MyPlugin'], {});

            expect(scriptArguments(options, { extensionRoot: '/dev/MyPlugin' })).toEqual(['--extension=/dev/MyPlugin']);
        });
    });

    describe('runUpgrade', () => {
        let extensionRoot: string;
        let stdout: jest.SpyInstance;
        let stderr: jest.SpyInstance;

        beforeEach(() => {
            extensionRoot = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'sw-admin-tooling-upgrade-')));
            jest.mocked(ensureTooling).mockReset().mockResolvedValue(TOOLING);
            jest.mocked(runUpgradeScript).mockReset().mockReturnValue(scriptRun(0));
            stdout = jest.spyOn(console, 'log').mockImplementation(() => {});
            stderr = jest.spyOn(console, 'error').mockImplementation(() => {});
        });

        afterEach(() => {
            fs.rmSync(extensionRoot, { recursive: true, force: true });
        });

        /** @characterization */
        it('runs the script of the fetched tooling on the extension folder and returns its exit code', async () => {
            jest.mocked(runUpgradeScript).mockReturnValue(scriptRun(1));

            const exitCode = await runUpgrade(
                [
                    extensionRoot,
                    '--min-version=6.6.10.0',
                    '--max-version=6.7.5.0',
                    '--tooling-ref=v6.8.0.0',
                ],
                {},
            );

            expect(exitCode).toBe(1);
            expect(ensureTooling).toHaveBeenCalledWith(
                expect.objectContaining({
                    repository: 'https://github.com/shopware/shopware.git',
                    ref: 'v6.8.0.0',
                    refresh: false,
                }),
            );
            expect(runUpgradeScript).toHaveBeenCalledWith(ADMINISTRATION_ROOT, [
                `--extension=${extensionRoot}`,
                '--target=6.7',
                '--min-version=6.6.10.0',
            ]);
        });

        /** @characterization */
        it('takes a relative extension path from the current folder', async () => {
            await runUpgrade([path.relative(process.cwd(), extensionRoot)], {});

            expect(runUpgradeScript).toHaveBeenCalledWith(ADMINISTRATION_ROOT, [`--extension=${extensionRoot}`]);
        });

        /** @characterization */
        it('maps a highest version that is newer than every codemod group to the newest group', async () => {
            await runUpgrade(
                [
                    extensionRoot,
                    '--max-version=6.9.1.0',
                ],
                {},
            );

            expect(runUpgradeScript).toHaveBeenCalledWith(ADMINISTRATION_ROOT, [
                `--extension=${extensionRoot}`,
                '--target=6.8',
            ]);
        });

        /** @characterization */
        it('runs nothing and succeeds when every codemod group is newer than the highest version', async () => {
            const exitCode = await runUpgrade(
                [
                    extensionRoot,
                    '--max-version=6.5.8.0',
                ],
                {},
            );

            expect(exitCode).toBe(0);
            expect(runUpgradeScript).not.toHaveBeenCalled();
            expect(stdout).toHaveBeenCalledWith(
                'Nothing to do: the oldest codemods prepare for Shopware 6.6, and --max-version is 6.5.8.0.',
            );
        });

        /**
         * With --json, stdout belongs to the document of the upgrade script.
         * @characterization
         */
        it('keeps its own messages off stdout with --json', async () => {
            const exitCode = await runUpgrade(
                [
                    extensionRoot,
                    '--max-version=6.5',
                    '--json',
                ],
                {},
            );

            jest.mocked(ensureTooling).mock.calls[0][0].log('Fetching the Administration tooling …');

            expect(exitCode).toBe(0);
            expect(stdout).not.toHaveBeenCalled();
            expect(stderr).toHaveBeenCalledTimes(1);
            expect(stderr).toHaveBeenCalledWith(expect.stringContaining('Nothing to do'));
        });

        /** @characterization */
        it('says on stderr that older tooling ran, also with --json', async () => {
            await runUpgrade(
                [
                    extensionRoot,
                    '--json',
                ],
                {},
            );

            jest.mocked(ensureTooling).mock.calls[0][0].warn?.('Using the one fetched on 2026-12-22.');

            expect(stderr).toHaveBeenCalledWith(expect.stringContaining('Using the one fetched on 2026-12-22.'));
            expect(stdout).not.toHaveBeenCalled();
        });

        /** @characterization */
        it('reports its progress on stderr without --json', async () => {
            await runUpgrade([extensionRoot], {});

            jest.mocked(ensureTooling).mock.calls[0][0].log('Fetching the Administration tooling …');

            expect(stderr).toHaveBeenCalledWith(expect.stringContaining('Fetching the Administration tooling …'));
            expect(stdout).not.toHaveBeenCalled();
        });

        /** @characterization */
        it('rejects a path that is no folder before it fetches anything', async () => {
            const missing = path.join(extensionRoot, 'missing');

            await expect(runUpgrade([missing], {})).rejects.toThrow(new UsageError(`${missing} is not a folder.`));
            expect(ensureTooling).not.toHaveBeenCalled();
        });

        /** @characterization */
        it.each([
            [
                ['--list'],
                ['--list'],
            ],
            [
                [
                    '--list',
                    '--json',
                ],
                [
                    '--list',
                    '--json',
                ],
            ],
        ])('lets the script list the codemods for %j', async (argv, scriptArgs) => {
            expect(await runUpgrade(argv, {})).toBe(0);
            expect(runUpgradeScript).toHaveBeenCalledWith(ADMINISTRATION_ROOT, scriptArgs);
        });

        /** @characterization */
        it('prints the help without fetching anything', async () => {
            expect(await runUpgrade(['--help'], {})).toBe(0);
            expect(stdout).toHaveBeenCalledWith(expect.stringContaining('admin-tooling upgrade <extension> [options]'));
            expect(ensureTooling).not.toHaveBeenCalled();
        });

        /** @characterization */
        it.each([
            [['--list']],
            [['.']],
        ])('fails for %j when the script could not be started', async (argv) => {
            jest.mocked(runUpgradeScript).mockReturnValue({ ...scriptRun(null), error: new Error('spawn npm ENOENT') });

            await expect(runUpgrade(argv, {})).rejects.toThrow('spawn npm ENOENT');
        });

        /** @characterization */
        it('keeps the tooling in the cache folder the environment names', async () => {
            await runUpgrade(['--list'], { SHOPWARE_ADMIN_TOOLING_CACHE: extensionRoot });

            expect(ensureTooling).toHaveBeenCalledWith(expect.objectContaining({ cacheDirectory: extensionRoot }));
        });
    });
});
