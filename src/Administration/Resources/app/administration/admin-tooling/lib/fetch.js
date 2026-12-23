/**
 * @sw-package framework
 *
 * Fetches the upgrade tooling of the Administration at one commit of shopware/shopware.
 * A partial clone downloads the folder structure of the repository, and a sparse checkout the content of the
 * paths the tooling list names.
 */

const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { ADMINISTRATION_PATH, TOOLING_LIST_PATH } = require('./layout');
const { ToolingFetchError, ToolingSetupError } = require('./errors');
const { parseToolingList, sparsePatterns } = require('./tooling-list');

const FULL_COMMIT = /^[0-9a-f]{40}$/;

/**
 * What points git at a repository through the environment, as `git rev-parse --local-env-vars` lists it.
 * git sets these for a hook, and with them every command here would work on the repository of the caller.
 */
const REPOSITORY_ENVIRONMENT = [
    'GIT_ALTERNATE_OBJECT_DIRECTORIES',
    'GIT_CONFIG',
    'GIT_CONFIG_PARAMETERS',
    'GIT_CONFIG_COUNT',
    'GIT_OBJECT_DIRECTORY',
    'GIT_DIR',
    'GIT_WORK_TREE',
    'GIT_IMPLICIT_WORK_TREE',
    'GIT_GRAFT_FILE',
    'GIT_INDEX_FILE',
    'GIT_NO_REPLACE_OBJECTS',
    'GIT_REPLACE_REF_BASE',
    'GIT_PREFIX',
    'GIT_SHALLOW_FILE',
    'GIT_COMMON_DIR',
];

/**
 * Removes the user and password of URLs, for what is printed or written to the cache.
 *
 * @param {string} text
 * @returns {string}
 */
function withoutCredentials(text) {
    return text.replace(/\b([a-z][a-z0-9+.-]*:\/\/)[^/@\s]+@/gi, '$1');
}

/**
 * @param {string[]} args
 * @param {string} [cwd]
 * @returns {string} What the command printed.
 */
function git(args, cwd) {
    const settings = [
        // Hooks and a file system monitor from the git config of the user have no business in a cache folder.
        `core.hooksPath=${os.devNull}`,
        'core.fsmonitor=false',
        // A transfer that stalls ends with an error after 30 seconds.
        'http.lowSpeedLimit=1000',
        'http.lowSpeedTime=30',
    ];
    const env = { ...process.env, GIT_TERMINAL_PROMPT: '0', GIT_LFS_SKIP_SMUDGE: '1' };

    REPOSITORY_ENVIRONMENT.forEach((name) => delete env[name]);

    const run = spawnSync('git', [...settings.flatMap((setting) => ['-c', setting]), ...args], {
        cwd,
        encoding: 'utf8',
        maxBuffer: 64 * 1024 * 1024,
        timeout: 10 * 60_000,
        env,
    });

    if (run.error?.code === 'ENOENT') {
        throw new ToolingFetchError('git was not found. It is needed to fetch the tooling.');
    }

    if (run.error || run.status !== 0) {
        const reason = run.error?.message ?? (run.signal ? `stopped by ${run.signal}` : run.stderr.trim());

        throw new ToolingFetchError(`git ${args[0]} failed: ${withoutCredentials(reason)}`);
    }

    return run.stdout;
}

/**
 * Picks the commit of a branch or tag out of `git ls-remote` output.
 * ls-remote matches by suffix (`trunk` also lists `refs/heads/test/trunk`), so the name is compared in full.
 * An annotated tag lists its commit under `<tag>^{}`.
 *
 * @param {string} lsRemoteOutput
 * @param {string} ref
 * @returns {string | null}
 */
function selectCommit(lsRemoteOutput, ref) {
    const hashes = new Map(
        lsRemoteOutput
            .split('\n')
            .filter((line) => line.includes('\t'))
            .map((line) => {
                const [hash, name] = line.split('\t');

                return [name.trim(), hash.trim()];
            }),
    );

    return (
        hashes.get(`refs/heads/${ref}`) ??
        hashes.get(`refs/tags/${ref}^{}`) ??
        hashes.get(`refs/tags/${ref}`) ??
        hashes.get(ref) ??
        null
    );
}

/**
 * Resolves a branch, a tag or a full commit hash to a commit hash.
 *
 * @param {string} repository
 * @param {string} ref
 * @returns {string}
 */
function resolveCommit(repository, ref) {
    if (FULL_COMMIT.test(ref)) {
        return ref;
    }

    // A name that starts with a dash would reach git as an option.
    if (!/^[\w.][\w./@+-]*$/.test(ref)) {
        throw new ToolingFetchError(`"${ref}" is no branch, tag or full commit hash.`);
    }

    const commit = selectCommit(
        git([
            'ls-remote',
            '--',
            repository,
            ref,
            `${ref}^{}`,
        ]),
        ref,
    );

    if (!commit) {
        throw new ToolingFetchError(`${withoutCredentials(repository)} has no branch or tag "${ref}".`);
    }

    return commit;
}

/**
 * Checks out the listed paths of the Administration at `commit` into `directory`, as plain files.
 *
 * @param {{ repository: string, commit: string, directory: string }} source
 * @returns {{ administrationRoot: string, list: import('./tooling-list').ToolingList }}
 */
function fetchTooling({ repository, commit, directory }) {
    const run = (...args) => git(args, directory);
    const listPath = `${ADMINISTRATION_PATH}/${TOOLING_LIST_PATH}`;
    const sparseFile = path.join(directory, '.git', 'info', 'sparse-checkout');

    fs.mkdirSync(directory, { recursive: true });
    run('init', '--quiet');
    run('remote', 'add', '--', 'origin', repository);

    Object.entries({
        'core.sparseCheckout': 'true',
        'core.sparseCheckoutCone': 'false',
        // Marks the remote as the place to get the file content from that the clone left out.
        'remote.origin.promisor': 'true',
        'remote.origin.partialclonefilter': 'blob:none',
        'advice.detachedHead': 'false',
    }).forEach(([key, value]) => run('config', key, value));

    run('fetch', '--quiet', '--depth=1', '--filter=blob:none', 'origin', commit);

    if (run('ls-tree', '--name-only', 'FETCH_HEAD', '--', listPath).trim() === '') {
        throw new ToolingSetupError(
            `${withoutCredentials(repository)} has no ${TOOLING_LIST_PATH} in its Administration ` +
                `at ${commit.slice(0, 10)}. ` +
                'The commit is older than the list this package reads, pick a newer one with --tooling-ref.',
        );
    }

    // Reading the file from the commit downloads it; the checkout below then knows what else to download.
    const list = parseToolingList(run('show', `FETCH_HEAD:${listPath}`));

    fs.mkdirSync(path.dirname(sparseFile), { recursive: true });
    fs.writeFileSync(sparseFile, `${sparsePatterns(list).join('\n')}\n`);
    run('checkout', '--quiet', '--detach', 'FETCH_HEAD');
    fs.rmSync(path.join(directory, '.git'), { recursive: true, force: true });

    return { administrationRoot: path.join(directory, ...ADMINISTRATION_PATH.split('/')), list };
}

module.exports = { withoutCredentials, selectCommit, resolveCommit, fetchTooling };
