/**
 * @sw-package framework
 *
 * Fetches from a git repository in a temporary folder instead of GitHub, with the real git.
 */

import fs from 'fs';
import os from 'os';
import path from 'path';
import { spawnSync } from 'child_process';
import { ToolingFetchError, ToolingSetupError } from './errors';
import { fetchTooling, resolveCommit, selectCommit, withoutCredentials } from './fetch';

const ADMINISTRATION = 'src/Administration/Resources/app/administration';

const LIST = {
    paths: {
        imported: [
            'extension-tooling/',
            'scripts/extensionTooling/',
            'src/core/used.ts',
        ],
        readByPath: [
            'package.json',
            'patches/',
        ],
        excluded: [
            '*.spec.*',
            '__fixtures__/',
        ],
    },
    packages: { imported: ['glob'], notImported: ['ts-node'] },
};

const LS_REMOTE = [
    '03a737d63065779c7ab60b41cedbd1a54bdf014f\trefs/heads/copilot/trunk',
    '9f4466605b15a6711c690895d9e7b1637c0a3528\trefs/heads/test/trunk',
    'c42557dfcd8a8d3b00bce502e961a5c5eadc1956\trefs/heads/trunk',
    'c4fdbaa7c83e79b850414d2a2acbb6bd223d7cd4\trefs/tags/v6.7.0.0',
    'aabbca9f57a4ecb38653b302704e69bcbdc6035c\trefs/tags/v6.7.0.0^{}',
    '',
].join('\n');

function git(cwd: string, ...args: string[]): string {
    const run = spawnSync(
        'git',
        [
            '-c',
            'user.name=Test',
            '-c',
            'user.email=test@example.com',
            ...args,
        ],
        { cwd, encoding: 'utf8' },
    );

    if (run.status !== 0) {
        throw new Error(`git ${args.join(' ')} failed: ${run.stderr}`);
    }

    return run.stdout.trim();
}

function commit(repository: string, files: Record<string, string>, message: string): string {
    Object.entries(files).forEach(([file, content]) => {
        fs.mkdirSync(path.dirname(path.join(repository, file)), { recursive: true });
        fs.writeFileSync(path.join(repository, file), content);
    });
    git(repository, 'add', '-A');
    git(repository, 'commit', '-qm', message);

    return git(repository, 'rev-parse', 'HEAD');
}

function filesBelow(root: string, directory = root): string[] {
    return fs
        .readdirSync(directory, { withFileTypes: true })
        .flatMap((entry) => {
            const entryPath = path.join(directory, entry.name);

            return entry.isDirectory()
                ? filesBelow(root, entryPath)
                : [path.relative(root, entryPath).split(path.sep).join('/')];
        })
        .sort();
}

describe('admin-tooling/lib/fetch', () => {
    let temporary: string;
    let repository: string;
    let withoutList: string;
    let withList: string;

    beforeAll(() => {
        temporary = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'sw-admin-tooling-fetch-')));
        repository = path.join(temporary, 'repository');
        fs.mkdirSync(repository);
        git(repository, 'init', '-q', '-b', 'trunk');

        withoutList = commit(
            repository,
            {
                'composer.json': '{}',
                [`${ADMINISTRATION}/package.json`]: '{}',
                [`${ADMINISTRATION}/scripts/extensionTooling/upgrade.ts`]: 'export {};',
            },
            'before the list',
        );
        git(repository, 'tag', '-a', 'v6.7.0.0', '-m', 'release');

        withList = commit(
            repository,
            {
                [`${ADMINISTRATION}/extension-tooling/upgrade-tooling.json`]: JSON.stringify(LIST),
                [`${ADMINISTRATION}/extension-tooling/codemods.mjs`]: 'export {};',
                [`${ADMINISTRATION}/scripts/extensionTooling/upgrade.spec.ts`]: 'export {};',
                [`${ADMINISTRATION}/scripts/extensionTooling/__fixtures__/plugin.js`]: 'export {};',
                [`${ADMINISTRATION}/scripts/build/build.ts`]: 'export {};',
                [`${ADMINISTRATION}/src/core/used.ts`]: 'export {};',
                [`${ADMINISTRATION}/src/core/unused.ts`]: 'export {};',
                [`${ADMINISTRATION}/patches/glob+1.0.0.patch`]: 'diff',
            },
            'with the list',
        );
    });

    afterAll(() => {
        fs.rmSync(temporary, { recursive: true, force: true });
    });

    /** @characterization */
    it('removes the user and password of a URL, and leaves folders and other addresses as they are', () => {
        expect(withoutCredentials('https://x-access-token:s3cret@git.example.com/shopware.git has no branch')).toBe(
            'https://git.example.com/shopware.git has no branch',
        );
        expect(withoutCredentials('https://github.com/shopware/shopware.git')).toBe(
            'https://github.com/shopware/shopware.git',
        );
        expect(withoutCredentials('git@github.com:shopware/shopware.git')).toBe('git@github.com:shopware/shopware.git');
        expect(withoutCredentials('/srv/git/shop@ware')).toBe('/srv/git/shop@ware');
    });

    describe('selectCommit', () => {
        /** @characterization */
        it('ignores branches that only end in the name', () => {
            expect(selectCommit(LS_REMOTE, 'trunk')).toBe('c42557dfcd8a8d3b00bce502e961a5c5eadc1956');
        });

        /** @characterization */
        it('takes the commit of an annotated tag, not the tag object', () => {
            expect(selectCommit(LS_REMOTE, 'v6.7.0.0')).toBe('aabbca9f57a4ecb38653b302704e69bcbdc6035c');
        });

        /** @characterization */
        it('returns null for an unknown ref', () => {
            expect(selectCommit(LS_REMOTE, 'main')).toBeNull();
        });
    });

    describe('resolveCommit', () => {
        /** @characterization */
        it('resolves a branch and an annotated tag to their commits', () => {
            expect(resolveCommit(repository, 'trunk')).toBe(withList);
            expect(resolveCommit(repository, 'v6.7.0.0')).toBe(withoutList);
        });

        /** @characterization */
        it('takes a full commit hash as it is, without asking the repository', () => {
            const hash = 'a'.repeat(40);

            expect(resolveCommit(path.join(temporary, 'missing'), hash)).toBe(hash);
        });

        /** @characterization */
        it.each([
            '--upload-pack=touch /tmp/pwned',
            '-h',
            'trunk feature',
            '',
        ])('rejects "%s" before git sees it, because git would read it as an option or as two names', (ref) => {
            expect(() => resolveCommit(repository, ref)).toThrow(
                new ToolingFetchError(`"${ref}" is no branch, tag or full commit hash.`),
            );
        });

        /** @characterization */
        it('fails for a ref the repository does not have, and for a repository it cannot reach', () => {
            expect(() => resolveCommit(repository, 'main')).toThrow(
                new ToolingFetchError(`${repository} has no branch or tag "main".`),
            );
            expect(() => resolveCommit(path.join(temporary, 'missing'), 'trunk')).toThrow(ToolingFetchError);
        });
    });

    describe('fetchTooling', () => {
        /** @characterization */
        it('checks out the listed paths without the excluded files, as plain files', () => {
            const directory = path.join(temporary, 'copy');
            const { administrationRoot, list } = fetchTooling({ repository, commit: withList, directory });

            expect(administrationRoot).toBe(path.join(directory, ...ADMINISTRATION.split('/')));
            expect(list).toEqual(LIST);
            expect(filesBelow(directory)).toEqual(
                [
                    'extension-tooling/codemods.mjs',
                    'extension-tooling/upgrade-tooling.json',
                    'package.json',
                    'patches/glob+1.0.0.patch',
                    'scripts/extensionTooling/upgrade.ts',
                    'src/core/used.ts',
                ].map((file) => `${ADMINISTRATION}/${file}`),
            );
        });

        /**
         * git sets GIT_DIR and GIT_INDEX_FILE for a hook. With them, the commands of the fetch would set up
         * the sparse checkout in the repository of the caller and check the tooling out there.
         * @characterization
         */
        it('leaves the repository alone that the environment of a git hook points at', () => {
            const callers = path.join(temporary, 'callers-repository');

            fs.mkdirSync(callers);
            git(callers, 'init', '-q', '-b', 'main');
            commit(callers, { 'plugin.js': 'export {};' }, 'plugin');

            const before = { config: git(callers, 'config', '--local', '--list'), head: git(callers, 'rev-parse', 'HEAD') };
            const savedEnv = { ...process.env };

            process.env.GIT_DIR = path.join(callers, '.git');
            process.env.GIT_WORK_TREE = callers;
            process.env.GIT_INDEX_FILE = path.join(callers, '.git', 'index');

            try {
                fetchTooling({ repository, commit: withList, directory: path.join(temporary, 'from-a-hook') });
            } finally {
                process.env = savedEnv;
            }

            expect(filesBelow(path.join(temporary, 'from-a-hook'))).toContain(`${ADMINISTRATION}/src/core/used.ts`);
            expect({ config: git(callers, 'config', '--local', '--list'), head: git(callers, 'rev-parse', 'HEAD') }).toEqual(
                before,
            );
            expect(git(callers, 'status', '--porcelain')).toBe('');
            expect(fs.existsSync(path.join(callers, '.git', 'shallow'))).toBe(false);
        });

        /** @characterization */
        it('says that the commit is too old when its Administration has no list', () => {
            const directory = path.join(temporary, 'too-old');

            expect(() => fetchTooling({ repository, commit: withoutList, directory })).toThrow(ToolingSetupError);
            expect(() =>
                fetchTooling({ repository, commit: withoutList, directory: path.join(temporary, 'too-old-2') }),
            ).toThrow(
                `${repository} has no extension-tooling/upgrade-tooling.json in its Administration at ${withoutList.slice(0, 10)}.`,
            );
        });
    });
});
