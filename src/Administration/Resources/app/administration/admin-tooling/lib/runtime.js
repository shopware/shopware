/**
 * @sw-package framework
 *
 * Turns the fetched part of the Administration into something that runs the upgrade script: installs the listed
 * npm packages at the versions the Administration pins, and applies the patches of the Administration.
 * A full `npm ci` of the Administration installs about 1 GB.
 */

const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { UPGRADE_SCRIPT } = require('./layout');
const { ToolingSetupError } = require('./errors');
const { runtimeManifest } = require('./tooling-list');

/**
 * An argument for cmd.exe. Inside double quotes cmd reads everything literally, except a quote and a variable.
 *
 * @param {string} argument
 * @returns {string}
 */
function quoteForCmd(argument) {
    if (/["%\r\n]/.test(argument)) {
        throw new ToolingSetupError(
            `npm could only be started through cmd.exe, which cannot take the argument ${argument}. ` +
                'Start this package with npx or npm exec.',
        );
    }

    return `"${argument}"`;
}

/**
 * Starts npm without a shell where that is possible, so that no shell reads a path as a command:
 * through the npm that started this package (npx sets `npm_execpath`), on Windows else through the npm that
 * the installer of Node puts next to node.exe, else through the one on the PATH.
 *
 * @param {string[]} args
 * @param {{ env?: NodeJS.ProcessEnv, platform?: NodeJS.Platform, execPath?: string }} [host] Where this package runs.
 * @returns {{ command: string, args: string[], shell: boolean }}
 */
function npmCommand(args, { env = process.env, platform = process.platform, execPath = process.execPath } = {}) {
    const startedBy = env.npm_execpath;
    const npmCli = [
        ...(startedBy && path.basename(startedBy) === 'npm-cli.js' ? [startedBy] : []),
        ...(platform === 'win32' ? [path.join(path.dirname(execPath), 'node_modules', 'npm', 'bin', 'npm-cli.js')] : []),
    ].find((candidate) => fs.existsSync(candidate));

    if (npmCli) {
        return { command: execPath, args: [npmCli, ...args], shell: false };
    }

    // On Windows npm is a .cmd file, which only a shell can start, and the shell gets the arguments as one line.
    return platform === 'win32'
        ? { command: 'npm', args: args.map(quoteForCmd), shell: true }
        : { command: 'npm', args, shell: false };
}

/**
 * patch-package names a patch `<package>+<version>.patch`, with `+` in place of the `/` of a scope.
 *
 * @param {string} fileName
 * @returns {string}
 */
function patchedPackage(fileName) {
    const parts = fileName.replace(/\.patch$/, '').split('+');

    return fileName.startsWith('@') ? `${parts[0]}/${parts[1]}` : parts[0];
}

/**
 * @param {string} administrationRoot
 * @param {string} name
 * @returns {string} The file the package starts with.
 */
function packageBin(administrationRoot, name) {
    const packageRoot = path.join(administrationRoot, 'node_modules', name);
    const { bin } = JSON.parse(fs.readFileSync(path.join(packageRoot, 'package.json'), 'utf8'));

    return path.join(packageRoot, typeof bin === 'string' ? bin : bin[name]);
}

/**
 * Applies the patches of the Administration. The Twig codemods need the patched ESLint parser.
 * npm does not run the postinstall script of the Administration here, so patch-package is started directly.
 *
 * @param {string} administrationRoot
 * @returns {void}
 */
function applyPatches(administrationRoot) {
    const patchDirectory = path.join(administrationRoot, 'patches');

    if (!fs.existsSync(patchDirectory)) {
        return;
    }

    const installed = (name) => fs.existsSync(path.join(administrationRoot, 'node_modules', name, 'package.json'));

    // patch-package fails on a patch whose package is not installed, and not every patched package is tooling.
    fs.readdirSync(patchDirectory)
        .filter((file) => !installed(patchedPackage(file)))
        .forEach((file) => fs.rmSync(path.join(patchDirectory, file), { recursive: true }));

    if (fs.readdirSync(patchDirectory).length === 0) {
        return;
    }

    if (!installed('patch-package')) {
        throw new ToolingSetupError('The Administration ships patches but no patch-package to apply them with.');
    }

    const run = spawnSync(process.execPath, [packageBin(administrationRoot, 'patch-package'), '--error-on-fail'], {
        cwd: administrationRoot,
        encoding: 'utf8',
    });

    if (run.status !== 0) {
        throw new ToolingSetupError(
            `Could not apply the patches of the Administration:\n${(run.stderr || run.stdout || run.error?.message || '').trim()}`,
        );
    }
}

/**
 * Replaces the package.json of the fetched Administration with one that names only the listed packages,
 * installs them and applies the patches.
 *
 * @param {string} administrationRoot
 * @param {import('./tooling-list').ToolingList} list
 * @returns {void}
 */
function installRuntime(administrationRoot, list) {
    const manifestPath = path.join(administrationRoot, 'package.json');
    const manifest = runtimeManifest(list, JSON.parse(fs.readFileSync(manifestPath, 'utf8')));

    fs.writeFileSync(manifestPath, `${JSON.stringify(manifest, null, 2)}\n`);

    // The lock file of the Administration stays in place: npm drops the packages that are no longer needed
    // from it and keeps the locked versions of the rest.
    const invocation = npmCommand([
        'install',
        '--no-audit',
        '--no-fund',
        '--ignore-scripts',
        '--loglevel=error',
    ]);
    const install = spawnSync(invocation.command, invocation.args, {
        cwd: administrationRoot,
        encoding: 'utf8',
        env: process.env,
        shell: invocation.shell,
        stdio: ['ignore', 'pipe', 'pipe'],
        maxBuffer: 64 * 1024 * 1024,
    });

    if (install.status !== 0) {
        const output = install.error?.message ?? `${install.stdout}${install.stderr}`.trim();

        throw new ToolingSetupError(`npm install failed for the tooling:\n${output}`);
    }

    applyPatches(administrationRoot);
}

/**
 * Runs the upgrade script of the Administration, the way a Shopware project runs it.
 * npm starts in the folder of the caller, so that the script finds it in INIT_CWD.
 *
 * @param {string} administrationRoot
 * @param {string[]} args
 * @param {{ captureOutput?: boolean }} [options] stdin and stderr are passed through; stdout too, unless
 *   `captureOutput` is set.
 * @returns {import('node:child_process').SpawnSyncReturns<string>}
 */
function runUpgradeScript(administrationRoot, args, { captureOutput = false } = {}) {
    const childEnv = { ...process.env };
    const invocation = npmCommand([
        '--prefix',
        administrationRoot,
        'run',
        '--silent',
        UPGRADE_SCRIPT,
        '--',
        ...args,
    ]);

    // The script reads the shop root from PROJECT_ROOT. One inherited from the caller must not make it look for a shop.
    delete childEnv.PROJECT_ROOT;

    return spawnSync(invocation.command, invocation.args, {
        encoding: 'utf8',
        env: childEnv,
        shell: invocation.shell,
        stdio: ['inherit', captureOutput ? 'pipe' : 'inherit', 'inherit'],
        maxBuffer: 256 * 1024 * 1024,
    });
}

module.exports = { npmCommand, patchedPackage, applyPatches, installRuntime, runUpgradeScript };
