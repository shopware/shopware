/**
 * @sw-package framework
 *
 * The cache folder everything installed or generated on first use lives in,
 * plus the small process helpers the other modules share.
 */

'use strict';

const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawnSync } = require('child_process');

const CACHE_ENV = 'SHOPWARE_ADMIN_EXTENSION_TOOLING_CACHE';
const FOLDER_NAME = 'shopware-admin-extension-tooling';

/**
 * The cache root: `SHOPWARE_ADMIN_EXTENSION_TOOLING_CACHE`, else the
 * platform's cache folder. Never below a node_modules folder: TypeScript and
 * Jest treat files there as third-party code.
 */
function cacheRoot() {
    if (process.env[CACHE_ENV]) {
        return path.resolve(process.env[CACHE_ENV]);
    }

    if (process.platform === 'darwin') {
        return path.join(os.homedir(), 'Library', 'Caches', FOLDER_NAME);
    }

    if (process.platform === 'win32') {
        return path.join(process.env.LOCALAPPDATA ?? path.join(os.homedir(), 'AppData', 'Local'), FOLDER_NAME);
    }

    return path.join(process.env.XDG_CACHE_HOME ?? path.join(os.homedir(), '.cache'), FOLDER_NAME);
}

/** A short digest of files by their path relative to `root` and their content; the cache keys use it. */
function hashFiles(root, files) {
    const hash = crypto.createHash('sha256');

    for (const file of [...files].sort()) {
        hash.update(path.relative(root, file));
        hash.update(fs.readFileSync(file));
    }

    return hash.digest('hex').slice(0, 16);
}

function shortHash(...parts) {
    const hash = crypto.createHash('sha256');

    for (const part of parts) {
        hash.update(String(part));
        hash.update('\0');
    }

    return hash.digest('hex').slice(0, 12);
}

/** Progress for humans, always on stderr, so stdout stays free for the report or the JSON document. */
function log(message) {
    process.stderr.write(`${message}\n`);
}

function readJson(file) {
    return JSON.parse(fs.readFileSync(file, 'utf8'));
}

function writeJson(file, data) {
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, `${JSON.stringify(data, null, 2)}\n`);
}

/** Runs a command and throws with its output when it fails. Its output goes to stderr. */
function run(command, args, options = {}) {
    const result = spawnSync(command, args, {
        cwd: options.cwd,
        env: { ...process.env, ...options.env },
        encoding: 'utf8',
        stdio: options.quiet ? ['ignore', 'pipe', 'pipe'] : ['ignore', 2, 2],
        shell: process.platform === 'win32' && command === npmCommand(),
    });

    if (result.error) {
        throw new Error(`Could not start ${command}: ${result.error.message}`);
    }

    if (result.status !== 0) {
        throw new Error(
            `${command} ${args.join(' ')} failed with exit code ${result.status} in ${options.cwd ?? process.cwd()}` +
                (options.quiet ? `\n${result.stdout ?? ''}${result.stderr ?? ''}` : ''),
        );
    }

    return result.stdout ?? '';
}

function npmCommand() {
    return process.platform === 'win32' ? 'npm.cmd' : 'npm';
}

/**
 * `npm ci` for a package.json and lockfile pair, without install scripts, audit
 * or funding noise. `legacyPeerDeps` lets peers stay out that another install
 * provides, like Jest for the Jest transformers of a bundle.
 */
function npmCi(cwd, legacyPeerDeps = false) {
    run(
        npmCommand(),
        [
            'ci',
            '--ignore-scripts',
            '--no-audit',
            '--no-fund',
            '--loglevel=error',
            ...(legacyPeerDeps ? ['--legacy-peer-deps'] : []),
        ],
        { cwd },
    );
}

/**
 * Builds a cache entry in a temporary sibling folder and moves it into place
 * once complete, so an interrupted first run never leaves a half-installed
 * entry behind, and two parallel runs do not install into the same folder.
 * Returns the final folder.
 */
function buildOnce(folder, create) {
    if (fs.existsSync(path.join(folder, '.ready'))) {
        return folder;
    }

    const temporary = `${folder}.tmp-${process.pid}`;

    fs.rmSync(temporary, { recursive: true, force: true });
    fs.mkdirSync(temporary, { recursive: true });

    try {
        create(temporary);

        // A parallel first run finished first: keep its entry, it may be in use already.
        if (fs.existsSync(path.join(folder, '.ready'))) {
            fs.rmSync(temporary, { recursive: true, force: true });

            return folder;
        }

        fs.writeFileSync(path.join(temporary, '.ready'), `${new Date().toISOString()}\n`);
        fs.rmSync(folder, { recursive: true, force: true });
        fs.renameSync(temporary, folder);
    } catch (error) {
        fs.rmSync(temporary, { recursive: true, force: true });

        if (fs.existsSync(path.join(folder, '.ready'))) {
            return folder;
        }

        throw error;
    }

    return folder;
}

/** Copies a folder tree; `accept` gets the path relative to `from` and may skip files and folders. */
function copyTree(from, to, accept = () => true, relative = '') {
    fs.mkdirSync(to, { recursive: true });

    for (const entry of fs.readdirSync(from, { withFileTypes: true })) {
        const entryRelative = relative === '' ? entry.name : `${relative}/${entry.name}`;

        if (!accept(entryRelative, entry)) {
            continue;
        }

        const source = path.join(from, entry.name);
        const target = path.join(to, entry.name);

        if (entry.isDirectory()) {
            copyTree(source, target, accept, entryRelative);
        } else if (entry.isFile()) {
            fs.copyFileSync(source, target);
        }
    }
}

module.exports = { buildOnce, cacheRoot, copyTree, hashFiles, log, npmCi, readJson, run, shortHash, writeJson };
