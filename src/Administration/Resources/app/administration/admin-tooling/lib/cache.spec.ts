/**
 * @sw-package framework
 *
 * The cache around the tooling. Fetching, installing and running are replaced: no git, no npm, no network.
 */

import fs from 'fs';
import os from 'os';
import path from 'path';
import { spawnSync } from 'child_process';
import { defaultCacheDirectory, ensureTooling, parseTargets, withLock } from './cache';
import { ToolingFetchError, ToolingSetupError } from './errors';
import { fetchTooling, resolveCommit } from './fetch';
import { installRuntime, runUpgradeScript } from './runtime';

jest.mock('./fetch', () => ({
    ...jest.requireActual<Record<string, unknown>>('./fetch'),
    fetchTooling: jest.fn(),
    resolveCommit: jest.fn(),
}));
jest.mock('./runtime');

const REPOSITORY = 'https://github.com/shopware/shopware.git';
const FIRST = 'a'.repeat(40);
const SECOND = 'b'.repeat(40);
const LIST = {
    paths: { imported: [], readByPath: [], excluded: [] },
    packages: { imported: [], notImported: [] },
};
const CODEMOD_LIST = JSON.stringify({
    schemaVersion: 1,
    codemods: [
        { id: 'tc-to-t', target: '6.8' },
        { id: 'explicit-emits', target: '6.6' },
        { id: 'sw-loader', target: '6.8' },
        { id: 'mt-components', target: '6.10' },
    ],
});
const never = () => false;

type ScriptRun = ReturnType<typeof runUpgradeScript>;

function scriptRun(status: number, stdout: string): ScriptRun {
    return { status, stdout, stderr: '', pid: 1, signal: null, output: [] };
}

describe('admin-tooling/lib/cache', () => {
    let temporary: string;

    beforeEach(() => {
        temporary = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'sw-admin-tooling-cache-')));
    });

    afterEach(() => {
        fs.rmSync(temporary, { recursive: true, force: true });
    });

    /** @characterization */
    it('keeps the cache where the platform keeps caches, unless the environment names a folder', () => {
        const home = os.homedir();

        expect(defaultCacheDirectory({}, 'darwin')).toBe(path.join(home, 'Library', 'Caches', 'shopware-admin-tooling'));
        expect(defaultCacheDirectory({}, 'linux')).toBe(path.join(home, '.cache', 'shopware-admin-tooling'));
        expect(defaultCacheDirectory({ XDG_CACHE_HOME: '/var/cache/me' }, 'linux')).toBe(
            path.join('/var/cache/me', 'shopware-admin-tooling'),
        );
        expect(defaultCacheDirectory({ LOCALAPPDATA: '/users/me/local' }, 'win32')).toBe(
            path.join('/users/me/local', 'shopware-admin-tooling'),
        );
        expect(defaultCacheDirectory({ SHOPWARE_ADMIN_TOOLING_CACHE: temporary }, 'linux')).toBe(temporary);
    });

    describe('parseTargets', () => {
        /** @characterization */
        it('reads the Shopware versions the codemods prepare for, oldest first', () => {
            expect(parseTargets(CODEMOD_LIST)).toEqual([
                '6.6',
                '6.8',
                '6.10',
            ]);
        });

        /** @characterization */
        it.each([
            'Shopware 6.8\n  $tc → $t',
            '{"schemaVersion":1}',
            '{"codemods":[]}',
            '{"codemods":[{"id":"tc-to-t"}]}',
        ])('returns null for output that is not the JSON list of the codemods: %s', (output) => {
            expect(parseTargets(output)).toBeNull();
        });
    });

    describe('withLock', () => {
        function lockOf(owner?: number): string {
            const lockPath = path.join(temporary, 'commit.lock');

            fs.mkdirSync(lockPath);

            if (owner !== undefined) {
                fs.writeFileSync(path.join(lockPath, 'pid'), String(owner));
            }

            return lockPath;
        }

        /** @characterization */
        it('holds the lock with its process id while the task runs, and releases it', async () => {
            const lockPath = path.join(temporary, 'commit.lock');
            let ownerDuringTask = '';

            await withLock(lockPath, never, () => {
                ownerDuringTask = fs.readFileSync(path.join(lockPath, 'pid'), 'utf8');
            });

            expect(ownerDuringTask).toBe(String(process.pid));
            expect(fs.existsSync(lockPath)).toBe(false);
        });

        /** @characterization */
        it('releases the lock when the task fails', async () => {
            const lockPath = path.join(temporary, 'commit.lock');

            await expect(
                withLock(lockPath, never, () => {
                    throw new Error('npm install failed');
                }),
            ).rejects.toThrow('npm install failed');
            expect(fs.existsSync(lockPath)).toBe(false);
        });

        /** @characterization */
        it('takes over the lock of a run that no longer exists, without waiting', async () => {
            const ended = spawnSync(process.execPath, [
                '-e',
                '',
            ]).pid;
            const onWait = jest.fn();
            const task = jest.fn();

            await withLock(lockOf(ended), never, task, onWait);

            expect(task).toHaveBeenCalledTimes(1);
            expect(onWait).not.toHaveBeenCalled();
        });

        /** @characterization */
        it('takes over a lock that never got an owner', async () => {
            const lockPath = lockOf();
            const aMinuteAgo = new Date(Date.now() - 60_000);
            const task = jest.fn();

            fs.utimesSync(lockPath, aMinuteAgo, aMinuteAgo);
            await withLock(lockPath, never, task);

            expect(task).toHaveBeenCalledTimes(1);
        });

        /** @characterization */
        it('waits for a run that is still going, says so once, and skips the work that run did', async () => {
            const lockPath = lockOf(process.pid);
            const onWait = jest.fn();
            const task = jest.fn();
            let done = false;

            setTimeout(() => {
                done = true;
                fs.rmSync(lockPath, { recursive: true });
            }, 200);

            await withLock(lockPath, () => done, task, onWait);

            expect(onWait).toHaveBeenCalledTimes(1);
            expect(onWait).toHaveBeenCalledWith(process.pid);
            expect(task).not.toHaveBeenCalled();
        });
    });

    describe('ensureTooling', () => {
        const log = jest.fn();
        const load = (options: { ref?: string; refresh?: boolean } = {}) =>
            ensureTooling({ repository: REPOSITORY, ref: 'trunk', cacheDirectory: temporary, log, ...options });
        const administrationOf = (commit: string) =>
            path.join(temporary, 'tooling', commit, 'src', 'Administration', 'Resources', 'app', 'administration');

        beforeEach(() => {
            jest.mocked(resolveCommit).mockReset().mockReturnValue(FIRST);
            jest.mocked(fetchTooling)
                .mockReset()
                .mockImplementation(({ commit }) => {
                    fs.mkdirSync(administrationOf(commit), { recursive: true });

                    return { administrationRoot: administrationOf(commit), list: LIST };
                });
            jest.mocked(installRuntime).mockReset();
            jest.mocked(runUpgradeScript).mockReset().mockReturnValue(scriptRun(0, CODEMOD_LIST));
            log.mockReset();
        });

        /** @characterization */
        it('fetches and installs the tooling of the commit, and lists the codemods to prove that it runs', async () => {
            const tooling = await load();

            expect(tooling).toEqual(
                expect.objectContaining({
                    administrationRoot: administrationOf(FIRST),
                    commit: FIRST,
                    ref: 'trunk',
                    targets: [
                        '6.6',
                        '6.8',
                        '6.10',
                    ],
                }),
            );
            expect(fetchTooling).toHaveBeenCalledWith({
                repository: REPOSITORY,
                commit: FIRST,
                directory: path.join(temporary, 'tooling', FIRST),
            });
            expect(installRuntime).toHaveBeenCalledWith(administrationOf(FIRST), LIST);
            expect(runUpgradeScript).toHaveBeenCalledWith(
                administrationOf(FIRST),
                [
                    '--list',
                    '--json',
                ],
                { captureOutput: true },
            );
        });

        /** @characterization */
        it('uses the copy of the cache for a day without asking the repository', async () => {
            await load();
            await load();

            expect(resolveCommit).toHaveBeenCalledTimes(1);
            expect(fetchTooling).toHaveBeenCalledTimes(1);
        });

        /** @characterization */
        it('asks the repository again on request, and fetches nothing when the ref did not move', async () => {
            await load();
            await load({ refresh: true });

            expect(resolveCommit).toHaveBeenCalledTimes(2);
            expect(fetchTooling).toHaveBeenCalledTimes(1);
        });

        /** @characterization */
        it('keeps one copy per ref', async () => {
            await load();
            jest.mocked(resolveCommit).mockReturnValue(SECOND);

            expect((await load({ ref: 'v6.8.0.0' })).commit).toBe(SECOND);
            expect((await load()).commit).toBe(FIRST);
            expect(fs.readdirSync(path.join(temporary, 'tooling')).sort()).toEqual([
                FIRST,
                `${FIRST}.json`,
                SECOND,
                `${SECOND}.json`,
            ]);
        });

        /**
         * A run that started before the ref moved may still be working with the old copy.
         * @characterization
         */
        it('removes the copy of a commit the ref moved away from once it was not used for an hour', async () => {
            await load();
            jest.mocked(resolveCommit).mockReturnValue(SECOND);
            await load({ refresh: true });

            expect(fs.existsSync(administrationOf(FIRST))).toBe(true);

            const twoHoursAgo = new Date(Date.now() - 2 * 60 * 60 * 1000);

            fs.utimesSync(path.join(temporary, 'tooling', `${FIRST}.json`), twoHoursAgo, twoHoursAgo);
            await load({ refresh: true });

            expect(fs.readdirSync(path.join(temporary, 'tooling')).sort()).toEqual([
                SECOND,
                `${SECOND}.json`,
            ]);
        });

        /**
         * With SHOPWARE_ADMIN_TOOLING_CACHE the folder can be one that other programs use as well.
         * @characterization
         */
        it('leaves alone what it finds in the cache folder and did not put there', async () => {
            const anHourAndMore = new Date(Date.now() - 2 * 60 * 60 * 1000);
            const foreign = [
                'notes.json',
                'my-scripts',
            ].map((name) => path.join(temporary, 'tooling', name));

            fs.mkdirSync(foreign[1], { recursive: true });
            fs.writeFileSync(foreign[0], '{}');
            foreign.forEach((entry) => fs.utimesSync(entry, anHourAndMore, anHourAndMore));

            await load();

            expect(foreign.map((entry) => fs.existsSync(entry))).toEqual([
                true,
                true,
            ]);
        });

        /** @characterization */
        it('keeps a user and password of the repository URL out of its messages and files', async () => {
            const repository = 'https://x-access-token:s3cret@git.example.com/shopware.git';

            await ensureTooling({ repository, ref: 'trunk', cacheDirectory: temporary, log });

            const written = [
                'state.json',
                path.join('tooling', `${FIRST}.json`),
            ].map((file) => fs.readFileSync(path.join(temporary, file), 'utf8'));

            expect(fetchTooling).toHaveBeenCalledWith(expect.objectContaining({ repository }));
            expect(written.join('\n')).toContain('https://git.example.com/shopware.git');
            expect(`${written.join('\n')}\n${log.mock.calls.join('\n')}`).not.toContain('s3cret');
        });

        /** @characterization */
        it('uses the copy it has when the repository cannot be reached, and says so', async () => {
            const fetched = await load();

            jest.mocked(resolveCommit).mockImplementation(() => {
                throw new ToolingFetchError('git ls-remote failed: Could not resolve host: github.com');
            });

            expect(await load({ refresh: true })).toEqual(fetched);
            expect(log).toHaveBeenLastCalledWith(
                'Could not look for newer tooling (git ls-remote failed: Could not resolve host: github.com). ' +
                    `Using the one fetched on ${fetched.fetchedAt}.`,
            );
        });

        /**
         * A ref such as trunk moves every day. Tooling that cannot be set up at its new commit does not stop
         * a run that has the copy from the day before.
         * @characterization
         */
        it('uses the copy it has when the tooling of a newer commit cannot be set up, and says so', async () => {
            const warn = jest.fn();
            const fetched = await load();

            jest.mocked(resolveCommit).mockReturnValue(SECOND);
            jest.mocked(installRuntime).mockImplementation(() => {
                throw new ToolingSetupError('npm install failed for the tooling:\nnpm error code ETARGET');
            });

            expect(
                await ensureTooling({
                    repository: REPOSITORY,
                    ref: 'trunk',
                    cacheDirectory: temporary,
                    refresh: true,
                    log,
                    warn,
                }),
            ).toEqual(fetched);
            expect(warn).toHaveBeenCalledWith(
                'The tooling of bbbbbbbbbb could not be set up: npm install failed for the tooling:\n' +
                    `Using the one fetched on ${fetched.fetchedAt}.`,
            );

            jest.mocked(installRuntime).mockReset();

            expect((await load({ refresh: true })).commit).toBe(SECOND);
        });

        /** @characterization */
        it('does not hide an error it does not know behind the copy it has', async () => {
            await load();
            jest.mocked(resolveCommit).mockReturnValue(SECOND);
            jest.mocked(installRuntime).mockImplementation(() => {
                throw new TypeError('boom');
            });

            await expect(load({ refresh: true })).rejects.toThrow('boom');
        });

        /**
         * Every `--tooling-ref <commit>` is a ref of its own, and its copy has about 140 MB.
         * @characterization
         */
        it('forgets a ref that no run used for a week, and removes its copy', async () => {
            await load({ ref: FIRST });

            const eightDaysAgo = new Date(Date.now() - 8 * 24 * 60 * 60 * 1000);

            fs.utimesSync(path.join(temporary, 'tooling', `${FIRST}.json`), eightDaysAgo, eightDaysAgo);
            jest.mocked(resolveCommit).mockReturnValue(SECOND);
            await load();

            expect(fs.readdirSync(path.join(temporary, 'tooling')).sort()).toEqual([
                SECOND,
                `${SECOND}.json`,
            ]);
            expect(fs.readFileSync(path.join(temporary, 'state.json'), 'utf8')).not.toContain(FIRST);
        });

        /** @characterization */
        it('fails when the repository cannot be reached and the cache has no copy', async () => {
            jest.mocked(resolveCommit).mockImplementation(() => {
                throw new ToolingFetchError('git ls-remote failed: Could not resolve host: github.com');
            });

            await expect(load()).rejects.toThrow(ToolingFetchError);
        });

        /** @characterization */
        it.each([
            [
                'the script fails',
                scriptRun(1, ''),
            ],
            [
                'the script prints something else than the list',
                scriptRun(0, 'Shopware 6.8'),
            ],
        ])('does not keep a copy whose upgrade script does not list the codemods: %s', async (_, run) => {
            jest.mocked(runUpgradeScript).mockReturnValue(run);

            await expect(load()).rejects.toThrow(ToolingSetupError);

            jest.mocked(runUpgradeScript).mockReturnValue(scriptRun(0, CODEMOD_LIST));
            await load();

            expect(fetchTooling).toHaveBeenCalledTimes(2);
        });
    });
});
