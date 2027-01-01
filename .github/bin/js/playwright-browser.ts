/**
 * Resolves Playwright browser metadata, verifies installed Chromium executables, and checks
 * whether `chrome-headless-shell` and its companion shared libraries have all linked dependencies
 * on the runner.
 * Called by .github/actions/playwright-install.
 */

import { spawnSync } from 'node:child_process';
import { accessSync, appendFileSync, constants, existsSync, readFileSync, readdirSync } from 'node:fs';
import { homedir } from 'node:os';
import { dirname, join, resolve } from 'node:path';

type Lockfile = { packages?: Record<string, { version?: string }> };
type BrowserDescriptor = {
    name?: string;
    revision?: string;
    revisionOverrides?: Record<string, string>;
};
type BrowsersJson = { browsers?: BrowserDescriptor[] };
type LddResult = { ok: boolean; output: string };

const EXECUTABLE_NAMES: Record<string, readonly string[]> = {
    'chromium-headless-shell': ['chrome-headless-shell', 'headless_shell'],
    chromium: ['chrome', 'Google Chrome for Testing'],
};

export const playwrightVersion = (lockfile: Lockfile): string => {
    const version = lockfile.packages?.['node_modules/playwright-core']?.version;
    if (!version) {
        throw new Error('The lockfile has no node_modules/playwright-core package.');
    }

    return version;
};

export const parseOnlyShell = (value: string): boolean => {
    if (value === 'true') {
        return true;
    }

    if (value === 'false') {
        return false;
    }

    throw new Error(`Invalid only-shell value "${value}": expected "true" or "false".`);
};

export const resolveBrowsersPath = (
    workingDirectory: string,
    env: Record<string, string | undefined>,
    homeDir: string = homedir(),
    platform: NodeJS.Platform = process.platform,
): string => {
    const configured = env.PLAYWRIGHT_BROWSERS_PATH;
    if (configured === '0') {
        return resolve(workingDirectory, 'node_modules', 'playwright-core', '.local-browsers');
    }

    if (configured) {
        return resolve(workingDirectory, configured);
    }

    if (platform === 'linux') {
        return join(env.XDG_CACHE_HOME || join(homeDir, '.cache'), 'ms-playwright');
    }

    if (platform === 'darwin') {
        return join(homeDir, 'Library', 'Caches', 'ms-playwright');
    }

    if (platform === 'win32') {
        return join(env.LOCALAPPDATA || join(homeDir, 'AppData', 'Local'), 'ms-playwright');
    }

    return join(homeDir, '.cache', 'ms-playwright');
};

export const browserDirectories = (browsersJson: BrowsersJson, name: string): string[] => {
    const descriptor = browsersJson.browsers?.find((entry) => entry.name === name);
    if (!descriptor?.revision) {
        throw new Error(`browsers.json has no "${name}" entry with a revision.`);
    }

    const prefix = name.replaceAll('-', '_');
    const directories = [`${prefix}-${descriptor.revision}`];

    for (const [hostPlatform, revision] of Object.entries(descriptor.revisionOverrides ?? {})) {
        directories.push(`${prefix}_${hostPlatform.replaceAll('-', '_')}_special-${revision}`);
    }

    return [...new Set(directories)];
};

const isExecutableFile = (filePath: string): boolean => {
    try {
        accessSync(filePath, constants.X_OK);

        return true;
    } catch {
        return false;
    }
};

const searchExecutable = (directory: string, names: ReadonlySet<string>, depth: number): string | null => {
    let entries;
    try {
        entries = readdirSync(directory, { withFileTypes: true });
    } catch {
        return null;
    }

    for (const entry of entries) {
        const fullPath = join(directory, entry.name);
        if (entry.isFile() && names.has(entry.name) && isExecutableFile(fullPath)) {
            return fullPath;
        }
    }

    if (depth <= 0) {
        return null;
    }

    for (const entry of entries) {
        if (entry.isDirectory()) {
            const found = searchExecutable(join(directory, entry.name), names, depth - 1);
            if (found) {
                return found;
            }
        }
    }

    return null;
};

export const findInstalledExecutable = (
    browsersPath: string,
    name: string,
    directories: readonly string[],
): string | null => {
    const names = new Set(EXECUTABLE_NAMES[name] ?? []);

    for (const directoryName of directories) {
        const directory = join(browsersPath, directoryName);
        if (!existsSync(join(directory, 'INSTALLATION_COMPLETE'))) {
            continue;
        }

        const executable = searchExecutable(directory, names, 4);
        if (executable) {
            return executable;
        }
    }

    return null;
};

export const collectLddTargets = (executablePath: string): string[] => {
    const libDir = dirname(executablePath);

    try {
        const siblingLibraries = readdirSync(libDir, { withFileTypes: true })
            .filter((entry) => entry.isFile() && /\.so(\.|$)/.test(entry.name))
            .map((entry) => join(libDir, entry.name))
            .sort();

        return [executablePath, ...siblingLibraries];
    } catch {
        return [executablePath];
    }
};

export const missingSharedLibraries = (lddOutput: string): string[] | null => {
    const lines = lddOutput
        .split('\n')
        .map((line) => line.trim())
        .filter((line) => line !== '');

    const hasLibraryEntries = lines.some((line) => line.includes('=>') || line.startsWith('/'));
    if (!hasLibraryEntries) {
        return null;
    }

    const missing = new Set<string>();
    for (const line of lines) {
        const match = /^(\S+)\s+=>\s+not found\b/.exec(line);
        if (match) {
            missing.add(match[1]);
        } else if (line.includes('not found')) {
            missing.add(line);
        }
    }

    return [...missing].sort();
};

export const evaluateDepsInstall = (
    onlyShell: boolean,
    lddResult: LddResult | null,
): { needsDeps: boolean; reason: string } => {
    if (!onlyShell) {
        return {
            needsDeps: true,
            reason: 'full Chromium mode requires Playwright system and font packages',
        };
    }

    if (!lddResult || !lddResult.ok) {
        return {
            needsDeps: true,
            reason: 'ldd check failed; falling back to playwright install-deps',
        };
    }

    const missing = missingSharedLibraries(lddResult.output);
    if (missing === null) {
        return {
            needsDeps: true,
            reason: 'ldd produced no recognizable library output; falling back to playwright install-deps',
        };
    }

    if (missing.length > 0) {
        return {
            needsDeps: true,
            reason: `missing shared libraries: ${missing.join(', ')}`,
        };
    }

    return {
        needsDeps: false,
        reason: 'all linked shared libraries are present on the runner',
    };
};

const runLddForBrowser = (executablePath: string): LddResult => {
    const libDir = dirname(executablePath);
    const ldLibraryPath = process.env.LD_LIBRARY_PATH ? `${libDir}:${process.env.LD_LIBRARY_PATH}` : libDir;
    const env = {
        ...process.env,
        LC_ALL: 'C',
        LD_LIBRARY_PATH: ldLibraryPath,
    };
    const outputs: string[] = [];

    for (const target of collectLddTargets(executablePath)) {
        const result = spawnSync('ldd', [target], {
            cwd: libDir,
            env,
            encoding: 'utf8',
        });

        if (result.error || result.status !== 0) {
            return {
                ok: false,
                output: outputs.concat(result.stdout ?? '').join('\n'),
            };
        }

        outputs.push(result.stdout ?? '');
    }

    return {
        ok: true,
        output: outputs.join('\n'),
    };
};

const writeOutputs = (outputs: Record<string, string>): void => {
    const outputFile = process.env.GITHUB_OUTPUT;
    if (!outputFile) {
        throw new Error('GITHUB_OUTPUT is not set.');
    }

    appendFileSync(
        outputFile,
        Object.entries(outputs)
            .map(([name, value]) => `${name}=${value}\n`)
            .join(''),
    );
};

const readJsonFile = <T>(filePath: string): T => JSON.parse(readFileSync(filePath, 'utf8')) as T;

const requiredBrowserNames = (onlyShell: boolean): string[] =>
    onlyShell ? ['chromium-headless-shell'] : ['chromium-headless-shell', 'chromium'];

const resolveInstalledExecutables = (
    workingDirectory: string,
    onlyShell: boolean,
): { browsersPath: string; executables: Map<string, string | null> } => {
    const browsersPath = resolveBrowsersPath(workingDirectory, process.env);
    const browsersJson = readJsonFile<BrowsersJson>(
        join(workingDirectory, 'node_modules', 'playwright-core', 'browsers.json'),
    );
    const executables = new Map<string, string | null>();

    for (const name of requiredBrowserNames(onlyShell)) {
        const directories = browserDirectories(browsersJson, name);
        executables.set(name, findInstalledExecutable(browsersPath, name, directories));
    }

    return { browsersPath, executables };
};

const runMeta = (workingDirectory: string): void => {
    const lockfile = readJsonFile<Lockfile>(join(workingDirectory, 'package-lock.json'));
    const version = playwrightVersion(lockfile);
    const browsersPath = resolveBrowsersPath(workingDirectory, process.env);

    writeOutputs({
        version,
        'browsers-path': browsersPath,
    });
};

const runCheckInstalled = (workingDirectory: string, onlyShellArg: string): void => {
    const onlyShell = parseOnlyShell(onlyShellArg);
    const { browsersPath, executables } = resolveInstalledExecutables(workingDirectory, onlyShell);
    const missing = [...executables.entries()].filter(([, path]) => path === null).map(([name]) => name);

    if (missing.length === 0) {
        console.log(`Found Playwright browser(s) in ${browsersPath}: ${[...executables.values()].join(', ')}`);
        writeOutputs({ installed: 'true' });

        return;
    }

    console.log(`Missing Playwright browser(s) in ${browsersPath}: ${missing.join(', ')}`);
    writeOutputs({ installed: 'false' });
};

const runCheckDeps = (workingDirectory: string, onlyShellArg: string): void => {
    const onlyShell = parseOnlyShell(onlyShellArg);
    const { browsersPath, executables } = resolveInstalledExecutables(workingDirectory, onlyShell);
    const missing = [...executables.entries()].filter(([, path]) => path === null).map(([name]) => name);

    if (missing.length > 0) {
        throw new Error(`Expected Playwright browser(s) missing in ${browsersPath}: ${missing.join(', ')}`);
    }

    const shellExecutable = executables.get('chromium-headless-shell');
    if (!shellExecutable) {
        throw new Error(`Expected chromium-headless-shell executable missing in ${browsersPath}.`);
    }

    const lddResult = onlyShell ? runLddForBrowser(shellExecutable) : null;
    const decision = evaluateDepsInstall(onlyShell, lddResult);
    console.log(`Playwright dependency check (${shellExecutable}): needs-deps=${decision.needsDeps} (${decision.reason})`);
    writeOutputs({ 'needs-deps': decision.needsDeps ? 'true' : 'false' });
};

if (import.meta.url === `file://${process.argv[1]}`) {
    const [command, workingDirectory, onlyShellArg] = process.argv.slice(2);

    if (command === 'meta' && workingDirectory) {
        runMeta(workingDirectory);
    } else if (command === 'check-installed' && workingDirectory && onlyShellArg) {
        runCheckInstalled(workingDirectory, onlyShellArg);
    } else if (command === 'check-deps' && workingDirectory && onlyShellArg) {
        runCheckDeps(workingDirectory, onlyShellArg);
    } else {
        process.stderr.write(
            'usage: playwright-browser.ts meta <working-directory> | check-installed <working-directory> <true|false> | check-deps <working-directory> <true|false>\n',
        );
        process.exit(2);
    }
}
