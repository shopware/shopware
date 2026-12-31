/**
 * @sw-package framework
 *
 * Keeps a ready-to-run copy of the upgrade tooling in the cache directory, one per commit:
 *
 *   <cache>/state.json              which commit each ref pointed to, and when that was last checked
 *   <cache>/tooling/<commit>/       the fetched part of the repository; the Administration app in it has the
 *                                   node_modules of the tooling
 *   <cache>/tooling/<commit>.json   written last; its presence marks the copy as complete
 */

const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { setTimeout: sleep } = require('node:timers/promises');
const { ADMINISTRATION_PATH } = require('./layout');
const { ToolingFetchError, ToolingSetupError } = require('./errors');
const { fetchTooling, resolveCommit, withoutCredentials } = require('./fetch');
const { installRuntime, runUpgradeScript } = require('./runtime');

/** Raised when the layout of a copy changes, so that a copy an older version of this package made is fetched again. */
const CACHE_VERSION = 1;

/** How long a ref counts as up to date before the repository is asked again. */
const REF_MAX_AGE_MS = 24 * 60 * 60 * 1000;
/** After this long a lock counts as left behind, even though its process still exists. */
const LOCK_STALE_MS = 15 * 60 * 1000;
const LOCK_UNOWNED_MS = 10 * 1000;
/** How long a copy stays that no ref points to anymore: a run that started with it may still be going. */
const UNUSED_MAX_AGE_MS = 60 * 60 * 1000;
/** After this long without a run, a ref is forgotten, and its copy with it. */
const REF_UNUSED_MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000;

/**
 * @param {NodeJS.ProcessEnv} [env]
 * @param {NodeJS.Platform} [platform]
 * @returns {string}
 */
function defaultCacheDirectory(env = process.env, platform = process.platform) {
    if (env.SHOPWARE_ADMIN_TOOLING_CACHE) {
        return path.resolve(env.SHOPWARE_ADMIN_TOOLING_CACHE);
    }

    const home = os.homedir();

    if (platform === 'darwin') {
        return path.join(home, 'Library', 'Caches', 'shopware-admin-tooling');
    }

    if (platform === 'win32') {
        return path.join(env.LOCALAPPDATA || path.join(home, 'AppData', 'Local'), 'shopware-admin-tooling');
    }

    return path.join(env.XDG_CACHE_HOME || path.join(home, '.cache'), 'shopware-admin-tooling');
}

/**
 * The Shopware versions the codemods prepare for, oldest first, read from the output of `--list --json`.
 *
 * @param {string} listJson
 * @returns {string[] | null} null when the output is not the list of the codemods.
 */
function parseTargets(listJson) {
    let codemods;

    try {
        ({ codemods } = JSON.parse(listJson));
    } catch {
        return null;
    }

    const hasTarget = (codemod) => /^\d+\.\d+$/.test(codemod?.target);

    if (!Array.isArray(codemods) || codemods.length === 0 || !codemods.every(hasTarget)) {
        return null;
    }

    const numerically = (left, right) => left.localeCompare(right, undefined, { numeric: true });

    return [...new Set(codemods.map((codemod) => codemod.target))].sort(numerically);
}

function readJson(file) {
    try {
        return JSON.parse(fs.readFileSync(file, 'utf8'));
    } catch {
        return null;
    }
}

function writeJson(file, value) {
    const temporary = `${file}.${process.pid}.tmp`;

    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(temporary, `${JSON.stringify(value, null, 2)}\n`);
    fs.renameSync(temporary, file);
}

function lockOwner(lockPath) {
    try {
        const pid = Number(fs.readFileSync(path.join(lockPath, 'pid'), 'utf8'));

        return Number.isInteger(pid) && pid > 0 ? pid : null;
    } catch {
        return null;
    }
}

function isRunning(pid) {
    try {
        process.kill(pid, 0);

        return true;
    } catch (error) {
        // EPERM: the process exists but belongs to another user.
        return error.code === 'EPERM';
    }
}

/** Whether the run that took the lock is gone without releasing it, for example because it was killed. */
function isAbandoned(lockPath) {
    const lockedAt = fs.statSync(lockPath, { throwIfNoEntry: false })?.mtimeMs;

    if (lockedAt === undefined) {
        return false;
    }

    const age = Date.now() - lockedAt;
    const owner = lockOwner(lockPath);

    // The owner is written right after the lock is taken. A lock that still has none after a while is from
    // a run that died in between.
    if (owner === null) {
        return age > LOCK_UNOWNED_MS;
    }

    return !isRunning(owner) || age > LOCK_STALE_MS;
}

/**
 * Runs `task` unless `isDone`, and makes a second process wait instead of installing into the same folder.
 *
 * @param {string} lockPath
 * @param {() => boolean} isDone
 * @param {() => unknown} task
 * @param {(owner: number | null) => void} [onWait] Called once when another run holds the lock.
 * @returns {Promise<void>}
 */
async function withLock(lockPath, isDone, task, onWait = () => {}) {
    let waiting = false;

    for (;;) {
        try {
            fs.mkdirSync(lockPath);

            break;
        } catch (error) {
            if (error.code !== 'EEXIST') {
                throw error;
            }
        }

        if (isDone()) {
            return;
        }

        if (isAbandoned(lockPath)) {
            fs.rmSync(lockPath, { recursive: true, force: true });
        } else {
            if (!waiting) {
                waiting = true;
                onWait(lockOwner(lockPath));
            }

            await sleep(1000);
        }
    }

    fs.writeFileSync(path.join(lockPath, 'pid'), String(process.pid));

    // A run that is stopped by a signal leaves the lock behind. The next run takes it over, because its owner is gone.
    try {
        if (!isDone()) {
            await task();
        }
    } finally {
        fs.rmSync(lockPath, { recursive: true, force: true });
    }
}

function provision({ toolingDirectory, repository, ref, commit, log }) {
    const directory = path.join(toolingDirectory, commit);
    const short = commit.slice(0, 10);
    const source = withoutCredentials(repository);

    // Left over from a run that did not finish, or from an older version of this package.
    fs.rmSync(directory, { recursive: true, force: true });

    log(`Fetching the Administration tooling from ${source} at ${short} (${ref}) …`);

    const { administrationRoot, list } = fetchTooling({ repository, commit, directory });

    log('Installing the npm packages of the tooling …');
    installRuntime(administrationRoot, list);

    // Listing the codemods loads every module of the tooling, so it also proves that the installation runs.
    const probe = runUpgradeScript(administrationRoot, ['--list', '--json'], { captureOutput: true });
    const targets = probe.status === 0 ? parseTargets(probe.stdout) : null;

    if (!targets) {
        throw new ToolingSetupError(
            `The tooling of ${source} at ${short} does not run with what was fetched and installed for it. ` +
                'Its list of files and packages may be incomplete, or this package needs an update.',
        );
    }

    writeJson(`${directory}.json`, {
        cacheVersion: CACHE_VERSION,
        repository: source,
        commit,
        fetchedAt: new Date().toISOString(),
        targets,
    });
}

/** When a run last used the copy of a commit: use() sets the time of its meta file. */
function lastUsed(toolingDirectory, commit) {
    return (
        ['.json', '']
            .map((suffix) => fs.statSync(path.join(toolingDirectory, `${commit}${suffix}`), { throwIfNoEntry: false }))
            .find(Boolean)?.mtimeMs ?? 0
    );
}

/** The refs of the state without the ones whose copy no run used for a week, such as a commit that was tried once. */
function refsInUse(refs, toolingDirectory) {
    return Object.fromEntries(
        Object.entries(refs ?? {}).filter(
            ([, entry]) => Date.now() - lastUsed(toolingDirectory, entry.commit) < REF_UNUSED_MAX_AGE_MS,
        ),
    );
}

/**
 * Removes the copies no ref points to anymore and no run used lately, so that the cache holds one copy per ref.
 * Only what is named like a commit is a copy: the folder may hold other things when the cache is set to a shared one.
 */
function prune(toolingDirectory, state) {
    const current = new Set(Object.values(state.refs).map((entry) => entry.commit));
    const names = fs.readdirSync(toolingDirectory).filter((name) => /^[0-9a-f]{40}(\.json)?$/.test(name));

    new Set(names.map((name) => name.replace(/\.json$/, ''))).forEach((commit) => {
        if (!current.has(commit) && Date.now() - lastUsed(toolingDirectory, commit) > UNUSED_MAX_AGE_MS) {
            fs.rmSync(path.join(toolingDirectory, `${commit}.json`), { force: true });
            fs.rmSync(path.join(toolingDirectory, commit), { recursive: true, force: true });
        }
    });
}

/**
 * @typedef {{ administrationRoot: string, commit: string, ref: string, fetchedAt: string, targets: string[] }} Tooling
 */

/**
 * Returns the tooling of `ref`, and fetches and installs it first when the cache has no copy of its commit.
 *
 * @param {{
 *   repository: string,
 *   ref: string,
 *   cacheDirectory?: string,
 *   refresh?: boolean,
 *   log: (message: string) => void,
 *   warn?: (message: string) => void,
 * }} options `refresh` asks the repository for the commit of the ref even when that was done within the last day.
 *   `log` gets the progress, `warn` what the caller should know about the tooling that runs.
 * @returns {Promise<Tooling>}
 */
async function ensureTooling({
    repository,
    ref,
    cacheDirectory = defaultCacheDirectory(),
    refresh = false,
    log,
    warn = log,
}) {
    const toolingDirectory = path.join(cacheDirectory, 'tooling');
    const statePath = path.join(cacheDirectory, 'state.json');
    const stateKey = `${withoutCredentials(repository)}#${ref}`;
    const known = readJson(statePath)?.refs?.[stateKey];
    const read = (commit) => {
        const meta = readJson(path.join(toolingDirectory, `${commit}.json`));

        if (meta?.cacheVersion !== CACHE_VERSION) {
            return null;
        }

        return {
            administrationRoot: path.join(toolingDirectory, commit, ...ADMINISTRATION_PATH.split('/')),
            commit,
            ref,
            fetchedAt: meta.fetchedAt,
            targets: meta.targets,
        };
    };
    // Marks the copy as in use, which keeps another run from removing it once the ref has moved on.
    const use = (tooling) => {
        const now = new Date();

        fs.utimesSync(path.join(toolingDirectory, `${tooling.commit}.json`), now, now);

        return tooling;
    };
    const cached = known ? read(known.commit) : null;

    if (cached && !refresh && Date.now() - known.checkedAt < REF_MAX_AGE_MS) {
        return use(cached);
    }

    let commit;

    try {
        commit = resolveCommit(repository, ref);
    } catch (error) {
        if (!cached) {
            throw error;
        }

        warn(`Could not look for newer tooling (${error.message}). Using the one fetched on ${cached.fetchedAt}.`);

        return use(cached);
    }

    fs.mkdirSync(toolingDirectory, { recursive: true });

    try {
        await withLock(
            path.join(toolingDirectory, `${commit}.lock`),
            () => read(commit) !== null,
            () => provision({ toolingDirectory, repository, ref, commit, log }),
            (owner) => log(`Another run${owner ? ` (process ${owner})` : ''} is setting up the tooling. Waiting for it …`),
        );
    } catch (error) {
        if (!cached || !(error instanceof ToolingFetchError || error instanceof ToolingSetupError)) {
            throw error;
        }

        // The ref moved to a commit whose tooling cannot be set up now. The run goes on with the copy from before.
        warn(
            `The tooling of ${commit.slice(0, 10)} could not be set up: ${error.message.split('\n')[0]}\n` +
                `Using the one fetched on ${cached.fetchedAt}.`,
        );

        return use(cached);
    }

    // Another run may have updated a different ref in the meantime.
    const state = readJson(statePath) ?? {};

    state.refs = { ...refsInUse(state.refs, toolingDirectory), [stateKey]: { commit, checkedAt: Date.now() } };
    writeJson(statePath, state);
    prune(toolingDirectory, state);

    return use(read(commit));
}

module.exports = { defaultCacheDirectory, parseTargets, withLock, ensureTooling };
