/**
 * @sw-package framework
 *
 * Spec runner for Administration extensions: runs each selected extension's
 * own Jest config. A config on the Administration's test harness runs on the
 * Administration's Jest, so the extension needs no Jest installation of its own;
 * any other config runs on the Jest the extension installs. Setup runs first,
 * so the `.shopware/jest.mjs` bridge those configs import is current.
 *
 * A run in which no spec ran fails, so CI cannot pass without running a spec.
 */

import { spawn, spawnSync } from 'child_process';
import { once } from 'events';
import fs from 'fs';
import os from 'os';
import path from 'path';
import colors from 'picocolors';
import type { StdioOptions } from 'child_process';
import { selectedSetupWarnings } from './check';
import { CliUsageError, parseCommandLine, resolveRoots, usageError } from './cli';
import type { CommandSpec } from './cli';
import { promptSelection } from './select';
import { discoverProjects, setupExtensionTooling } from './setup';
import { filterSelectedProjects, isWithin, normalizeSelection, pluginsConfigPath, relativePosix } from './shared';
import type { ExtensionToolingProject } from './shared';

/** The config file names Jest itself looks for, in its own order of preference. */
export const JEST_CONFIG_FILE_NAMES = [
    'jest.config.js',
    'jest.config.ts',
    'jest.config.mjs',
    'jest.config.cjs',
];

const COMPONENT_IMPORTS_FILE = 'test/_helper_/componentWrapper/component-imports.js';

const RESULTS_PROCESSOR = path.join(__dirname, 'jest-results-processor.js');

/** Matches a Jest config that builds on the Administration's test harness: the bridge, the factory, or a call of it. */
const HARNESS_IMPORT = /shopwareAdminJest|\.shopware\/jest\.mjs|extension-tooling\/jest\.mjs/;

/** Jest options that narrow down which specs run, so a config may match none. */
const SPEC_FILTER_OPTIONS = [
    'testPathPatterns',
    'testPathPattern',
    'testPathIgnorePatterns',
    'testNamePattern',
    'onlyChanged',
    'onlyFailures',
    'changedSince',
    'lastCommit',
    'findRelatedTests',
    'selectProjects',
    'shard',
];

const SPEC_FILTER_OPTION_PATTERN = new RegExp(
    `^(?:--(?:${SPEC_FILTER_OPTIONS.map(optionPattern).join('|')})|-[tof])(?:=|$)`,
);

export interface JestOutcome {
    exitCode: number;
    /** Tests that passed or failed; undefined when counting was skipped (watch, the caller's or the config's own processor) or a passing run wrote no results. */
    testCount?: number;
}

/**
 * Runs Jest with one config file and resolves with its exit code and test count.
 * `ownJestBin` is the extension's own Jest; without it, the Administration's runs.
 */
export type JestRunner = (configPath: string, jestArgs: string[], ownJestBin?: string) => Promise<JestOutcome>;

export interface TestExtensionsOptions {
    projectRoot: string;
    administrationRoot: string;
    /**
     * Extension or bundle names to test. When empty or absent, every extension
     * with a Jest config runs.
     */
    only?: string | string[];
    /** Lets a failing spec or a Jest config that cannot run in a vendor/ extension fail the run. */
    strictVendor?: boolean;
    /**
     * Forwarded to every Jest run, e.g. a spec path pattern. `--watch` needs
     * exactly one config; over several configs, `--passWithNoTests` is added.
     */
    jestArgs?: string[];
    runJest?: JestRunner;
    /** Called before each Jest run, so the caller can label the Jest output that follows. */
    onJestRun?: (extension: string, config: string, ownJest: boolean) => void;
    /** Generates the component import map `wrapTestComponent` reads; returns the exit code. */
    generateComponentImports?: () => number;
}

export interface JestRun {
    extension: string;
    /** Relative to the project root (posix). */
    config: string;
    exitCode: number;
    testCount?: number;
    /** Set when the config ran on the extension's own Jest instead of the Administration's. */
    ownJest?: boolean;
    /** Set when the run failed but does not fail the command: a vendor/ extension without `strictVendor`. */
    nonFatal?: boolean;
}

/**
 * A config that is not on the Administration's harness and whose own Jest is
 * declared in a package.json but not installed, so it cannot run yet.
 */
export interface NotRunnableConfig {
    extension: string;
    /** Relative to the project root (posix). */
    config: string;
    /** The directory of the package.json that declares Jest, relative to the project root (posix). */
    installDirectory: string;
    installCommand: 'npm ci' | 'npm install';
    /**
     * Whether the config not running fails the run: its extension was named via --only or the picker,
     * and is not a vendor/ extension, unless `strictVendor` is set.
     */
    failsRun: boolean;
}

export interface TestExtensionsResult {
    runs: JestRun[];
    notRunnable: NotRunnableConfig[];
    /** Extensions of the selection that have no Jest config, so nothing ran for them. */
    withoutConfig: string[];
    /** Setup warnings of the selected extensions and the project, e.g. a bridge that could not be written. */
    setupWarnings: string[];
    fatalDiagnostics: string[];
    exitCode: number;
}

/** A Jest config that can run, and the extension's own Jest when that one runs it. */
interface RunnableConfig {
    project: ExtensionToolingProject;
    config: string;
    ownJestBin?: string;
}

/**
 * Runs setup, then the Jest configs of the selected extensions one after another.
 *
 * @throws {CliUsageError} when the Jest options start watch mode and the run has
 *   no or several Jest configs; nothing runs then.
 */
export async function testExtensions(options: TestExtensionsOptions): Promise<TestExtensionsResult> {
    const projectRoot = path.resolve(options.projectRoot);
    const administrationRoot = path.resolve(options.administrationRoot);
    const jestArgs = options.jestArgs ?? [];
    const strictVendor = options.strictVendor === true;
    const selected = normalizeSelection(options.only);
    // An extension named on purpose that has nothing to run is a mistake, not a pass.
    const namedOnPurpose = selected.length > 0;
    const setupResult = setupExtensionTooling({ projectRoot, administrationRoot });
    const selection = filterSelectedProjects(setupResult.manifest.projects, selected);
    const { runnable, notRunnable, withoutConfig } = findRunnableConfigs(projectRoot, selection.projects, {
        namedOnPurpose,
        strictVendor,
    });
    const testWarnings = setupResult.warnings.filter((warning) => !warning.typeCheckOrLintOnly);

    const finish = (runs: JestRun[], fatalDiagnostics: string[]): TestExtensionsResult => ({
        runs,
        notRunnable,
        withoutConfig,
        setupWarnings: selectedSetupWarnings(testWarnings, setupResult.manifest.projects, selected),
        fatalDiagnostics,
        exitCode:
            fatalDiagnostics.length > 0 ||
            runs.some((run) => run.exitCode !== 0 && !run.nonFatal) ||
            notRunnable.some((config) => config.failsRun)
                ? 1
                : 0,
    });
    const fail = (diagnostic: string) => finish([], [diagnostic]);

    if (selection.fatalDiagnostic) {
        return fail(selection.fatalDiagnostic);
    }

    if (namedOnPurpose && withoutConfig.length > 0) {
        return fail(
            `No Jest config (${JEST_CONFIG_FILE_NAMES.join(', ')}) found for: ${withoutConfig.join(', ')}. ` +
                'Add one at the extension root or beside its Administration folder.',
        );
    }

    if (isWatchRun(jestArgs) && runnable.length !== 1) {
        throw new CliUsageError(watchUsageMessage(projectRoot, runnable));
    }

    if (runnable.length === 0) {
        return fail(
            notRunnable.length > 0
                ? 'Nothing was tested: no Jest config of this run can run yet, see the fixes above.'
                : `Nothing was tested: no extension in this run has a Jest config (${JEST_CONFIG_FILE_NAMES.join(', ')}).`,
        );
    }

    // A Composer update replaces the Administration package and drops the generated map with it.
    const generateComponentImports = options.generateComponentImports ?? createComponentImportsGenerator(administrationRoot);

    if (!fs.existsSync(path.join(administrationRoot, COMPONENT_IMPORTS_FILE)) && generateComponentImports() !== 0) {
        return fail(`Generating ${COMPONENT_IMPORTS_FILE} failed, see the output above.`);
    }

    const runJest = options.runJest ?? createJestRunner(administrationRoot);
    const runJestArgs = withPassWithNoTests(jestArgs, runnable.length);
    const runs: JestRun[] = [];

    for (const { project, config, ownJestBin } of runnable) {
        const relativeConfig = relativePosix(projectRoot, config);
        options.onJestRun?.(project.name, relativeConfig, ownJestBin !== undefined);
        const { exitCode, testCount } = await runJest(config, runJestArgs, ownJestBin);

        runs.push({
            extension: project.name,
            config: relativeConfig,
            exitCode,
            ...(testCount === undefined ? {} : { testCount }),
            ...(ownJestBin === undefined ? {} : { ownJest: true }),
            ...(exitCode !== 0 && project.vendor && !strictVendor ? { nonFatal: true } : {}),
        });
    }

    return finish(runs, ranNoTest(runs, jestArgs) ? [noTestRanDiagnostic(runs)] : []);
}

/** Sorts the Jest configs of the extensions into the ones that can run and the ones whose own Jest is missing. */
function findRunnableConfigs(
    projectRoot: string,
    projects: ExtensionToolingProject[],
    options: { namedOnPurpose: boolean; strictVendor: boolean },
): { runnable: RunnableConfig[]; notRunnable: NotRunnableConfig[]; withoutConfig: string[] } {
    const runnable: RunnableConfig[] = [];
    const notRunnable: NotRunnableConfig[] = [];
    const withoutConfig: string[] = [];

    for (const project of projects) {
        const configs = findJestConfigs(projectRoot, project);

        if (configs.length === 0) {
            withoutConfig.push(project.name);
        }

        for (const config of configs) {
            const jest = chooseJest(projectRoot, project, config);

            if ('missingJest' in jest) {
                notRunnable.push({
                    extension: project.name,
                    config: relativePosix(projectRoot, config),
                    installDirectory: relativePosix(projectRoot, jest.missingJest.directory),
                    installCommand: jest.missingJest.command,
                    failsRun: options.namedOnPurpose && (!project.vendor || options.strictVendor),
                });
            } else {
                runnable.push({ project, config, ownJestBin: jest.ownJestBin });
            }
        }
    }

    return { runnable, notRunnable, withoutConfig };
}

/**
 * The Jest configs of an extension, at most one per directory: at the extension
 * root, beside each Administration folder, or beside an extension-owned tsconfig
 * or ESLint config (where the `.shopware/` bridge sits).
 *
 * @example
 * findJestConfigs('/shop', swagPayPal);
 * // → ['/shop/custom/plugins/SwagPayPal/src/Resources/app/administration/jest.config.mjs']
 */
export function findJestConfigs(projectRoot: string, project: ExtensionToolingProject): string[] {
    const directories = new Set([
        project.basePath,
        ...project.targets.flatMap((target) => [
            target.adminFolder,
            ...[target.tsconfig, target.eslintConfig].flatMap((config) => (config ? [path.dirname(config.path)] : [])),
        ]),
    ]);

    return [...directories].flatMap((directory) => {
        const configName = JEST_CONFIG_FILE_NAMES.find((fileName) =>
            fs.existsSync(path.join(projectRoot, directory, fileName)),
        );

        return configName ? [path.join(projectRoot, directory, configName)] : [];
    });
}

/**
 * Picks the Jest for a config. A config on the Administration's harness runs on
 * the Administration's Jest, which the harness is built for. Any other config
 * runs on the Jest the extension installs between the config's directory and the
 * extension root. A package.json there that declares Jest which is not installed
 * means the config cannot run yet; without such a declaration, the
 * Administration's Jest runs it.
 */
function chooseJest(
    projectRoot: string,
    project: ExtensionToolingProject,
    configPath: string,
): { ownJestBin?: string } | { missingJest: { directory: string; command: 'npm ci' | 'npm install' } } {
    if (HARNESS_IMPORT.test(fs.readFileSync(configPath, 'utf8'))) {
        return {};
    }

    const directories = directoriesUpTo(path.dirname(configPath), path.join(projectRoot, project.basePath));
    const ownJestBin = directories
        .map((directory) => path.join(directory, 'node_modules', 'jest', 'bin', 'jest.js'))
        .find((jestBin) => fs.existsSync(jestBin));

    if (ownJestBin) {
        return { ownJestBin };
    }

    const declaringDirectory = directories.find((directory) => declaresJest(path.join(directory, 'package.json')));

    if (!declaringDirectory) {
        return {};
    }

    return {
        missingJest: {
            directory: declaringDirectory,
            command: fs.existsSync(path.join(declaringDirectory, 'package-lock.json')) ? 'npm ci' : 'npm install',
        },
    };
}

/**
 * The directory and its ancestors up to and including `root`.
 *
 * @example
 * directoriesUpTo('/shop/custom/plugins/A/src', '/shop/custom/plugins/A');
 * // → ['/shop/custom/plugins/A/src', '/shop/custom/plugins/A']
 */
function directoriesUpTo(directory: string, root: string): string[] {
    const directories = [directory];
    let current = directory;

    while (current !== root && isWithin(current, root)) {
        current = path.dirname(current);
        directories.push(current);
    }

    return directories;
}

/** Whether the package.json at `packageJsonPath` lists Jest in its dependencies or devDependencies. */
function declaresJest(packageJsonPath: string): boolean {
    if (!fs.existsSync(packageJsonPath)) {
        return false;
    }

    try {
        const manifest = JSON.parse(fs.readFileSync(packageJsonPath, 'utf8')) as {
            dependencies?: Record<string, string>;
            devDependencies?: Record<string, string>;
        };

        return 'jest' in { ...manifest.dependencies, ...manifest.devDependencies };
    } catch {
        return false;
    }
}

/**
 * Runs Jest from the config's directory, so relative CLI paths (e.g. --outputFile)
 * and process.cwd() inside the config resolve there: the extension's own Jest when
 * the caller passes it, otherwise the Administration's.
 * A results processor writes the test counts to a temp file, unless watch mode
 * never ends, or the caller or the config file brings their own processor:
 * Jest's CLI option would replace the config's one.
 */
export function createJestRunner(administrationRoot: string, stdio: StdioOptions = 'inherit'): JestRunner {
    const administrationJestBin = path.join(administrationRoot, 'node_modules', 'jest', 'bin', 'jest.js');
    const ownProcessorOption = new RegExp(`^--(?:${optionPattern('testResultsProcessor')})(=|$)`);

    return async (configPath, jestArgs, ownJestBin) => {
        const countsTests =
            !isWatchRun(jestArgs) &&
            !jestArgs.some((arg) => ownProcessorOption.test(arg)) &&
            !fs.readFileSync(configPath, 'utf8').includes('testResultsProcessor');
        const resultsDirectory = countsTests ? fs.mkdtempSync(path.join(os.tmpdir(), 'sw-test-extensions-')) : undefined;
        const resultsFile = resultsDirectory && path.join(resultsDirectory, 'results.json');

        try {
            const jest = spawn(
                process.execPath,
                [
                    ownJestBin ?? administrationJestBin,
                    '--config',
                    configPath,
                    ...jestArgs,
                    ...(resultsFile ? [`--testResultsProcessor=${RESULTS_PROCESSOR}`] : []),
                ],
                {
                    cwd: path.dirname(configPath),
                    env: resultsFile ? { ...process.env, SW_TEST_EXTENSIONS_RESULTS_FILE: resultsFile } : process.env,
                    stdio,
                },
            );
            // `once` also rejects when the process fails to start.
            const [exitCode] = (await once(jest, 'close')) as [number | null];

            return {
                exitCode: exitCode ?? 1,
                testCount: resultsFile === undefined ? undefined : readTestCount(resultsFile, exitCode),
            };
        } finally {
            if (resultsDirectory) {
                fs.rmSync(resultsDirectory, { recursive: true, force: true });
            }
        }
    };
}

/**
 * The passed and failed tests in the results processor's file. Without the file, a failed Jest
 * ran no test, e.g. because its config is broken; a passed one stays uncounted.
 */
function readTestCount(resultsFile: string, exitCode: number | null): number | undefined {
    if (!fs.existsSync(resultsFile)) {
        return exitCode !== 0 ? 0 : undefined;
    }

    const results = JSON.parse(fs.readFileSync(resultsFile, 'utf8')) as { numPassedTests: number; numFailedTests: number };

    return results.numPassedTests + results.numFailedTests;
}

/** Runs the Administration's `unit-setup` generator, which scans its `src/` from the Administration root. */
function createComponentImportsGenerator(administrationRoot: string): () => number {
    return () => {
        const result = spawnSync(
            path.join(administrationRoot, 'node_modules', '.bin', 'ts-node'),
            ['--transpileOnly', 'scripts/componentImportResolver/generate.ts'],
            { cwd: administrationRoot, stdio: 'inherit' },
        );

        if (result.error) {
            console.error(`Could not start ts-node: ${result.error.message}`);

            return 1;
        }

        return result.status ?? 1;
    };
}

/** A Jest option name in both spellings Jest accepts, e.g. `--watchAll` and `--watch-all`. */
function optionPattern(camelCaseName: string): string {
    const kebabCaseName = camelCaseName.replace(/[A-Z]/g, (letter) => `-${letter.toLowerCase()}`);

    return kebabCaseName === camelCaseName ? camelCaseName : `${camelCaseName}|${kebabCaseName}`;
}

/**
 * The value of a boolean Jest option, read like Jest's own parser: either
 * spelling, `--no-<option>`, `=<value>` or a separate `true` / `false`
 * argument, and the last occurrence wins. Undefined when the option is absent.
 *
 * @example
 * booleanJestOption(['--watch-all'], 'watchAll'); // → true
 * booleanJestOption(['--watch', 'false'], 'watch'); // → false
 * booleanJestOption(['--no-passWithNoTests'], 'passWithNoTests'); // → false
 * booleanJestOption(['--watchman'], 'watch'); // → undefined
 */
function booleanJestOption(jestArgs: string[], camelCaseName: string): boolean | undefined {
    const pattern = new RegExp(`^--(?<negation>no-)?(?:${optionPattern(camelCaseName)})(?:=(?<value>.*))?$`);
    let enabled: boolean | undefined;

    jestArgs.forEach((arg, index) => {
        const groups = pattern.exec(arg)?.groups;

        if (!groups) {
            return;
        }

        const nextArg = jestArgs[index + 1];
        const value = groups.value ?? (nextArg === 'true' || nextArg === 'false' ? nextArg : undefined);
        enabled = !groups.negation && value?.toLowerCase() !== 'false';
    });

    return enabled;
}

/** Whether the Jest options start watch mode, which never returns, so the configs after the first would never run. */
function isWatchRun(jestArgs: string[]): boolean {
    return booleanJestOption(jestArgs, 'watch') === true || booleanJestOption(jestArgs, 'watchAll') === true;
}

/**
 * Explains why watch mode cannot start. One extension with several Jest configs
 * cannot be narrowed down via --only, so the message names its configs instead.
 */
function watchUsageMessage(projectRoot: string, runnable: RunnableConfig[]): string {
    if (runnable.length > 1 && new Set(runnable.map(({ project }) => project)).size === 1) {
        return (
            `${runnable[0].project.name} has ${runnable.length} Jest configs: ` +
            `${runnable.map(({ config }) => relativePosix(projectRoot, config)).join(', ')}. ` +
            "Jest's watch mode needs a single Jest config."
        );
    }

    return (
        `Jest's watch mode needs exactly one Jest config, but this run has ${runnable.length}. ` +
        'Name one extension via --only, e.g. -- --only=MyPlugin -- --watch.'
    );
}

/**
 * Adds `--passWithNoTests` when a spec filter goes to several configs: it
 * usually matches in one extension only, and the others must not fail the run
 * for having no matching spec. Without a filter, a config without specs fails.
 *
 * A filter is a filter option or a positional spec path pattern. A bare argument
 * after an option without `=` counts as that option's value, so a misread fails
 * on "No tests found" instead of hiding an extension without specs.
 *
 * @example
 * withPassWithNoTests(['main.spec'], 2); // → ['main.spec', '--passWithNoTests']
 * withPassWithNoTests(['-t', 'saves'], 2); // → ['-t', 'saves', '--passWithNoTests']
 * withPassWithNoTests(['main.spec'], 1); // → ['main.spec']
 * withPassWithNoTests(['--maxWorkers', '2'], 2); // → ['--maxWorkers', '2']
 */
function withPassWithNoTests(jestArgs: string[], configCount: number): string[] {
    const filtersSpecs = jestArgs.some((arg, index) => {
        const previousArg = jestArgs[index - 1];
        const isOptionValue = previousArg?.startsWith('-') && !previousArg.includes('=');

        return SPEC_FILTER_OPTION_PATTERN.test(arg) || (!arg.startsWith('-') && !isOptionValue);
    });

    if (configCount < 2 || !filtersSpecs || booleanJestOption(jestArgs, 'passWithNoTests') !== undefined) {
        return jestArgs;
    }

    return [
        ...jestArgs,
        '--passWithNoTests',
    ];
}

/**
 * Whether every Jest run passed without a single test. A spec filter gets
 * `--passWithNoTests` over several configs, so each run can pass empty; the run
 * as a whole must not. A failed run that fails the command is left out: a
 * suite that fails to load also counts zero tests, and its own failure already
 * explains the run. Passing `--passWithNoTests` yourself allows an empty run.
 */
function ranNoTest(runs: JestRun[], jestArgs: string[]): boolean {
    return (
        runs.length > 0 &&
        runs.every((run) => (run.exitCode === 0 || run.nonFatal) && run.testCount === 0) &&
        booleanJestOption(jestArgs, 'passWithNoTests') !== true
    );
}

/** A non-fatal vendor run may count no test because its suite failed to load, so the message points there. */
function noTestRanDiagnostic(runs: JestRun[]): string {
    return runs.some((run) => run.nonFatal)
        ? 'Nothing was tested: no Jest config ran a spec, see the non-fatal vendor runs above.'
        : 'Nothing was tested: no spec matched in any Jest config.';
}

/**
 * The setup warnings first, as they may explain a failed run, then one line per
 * run, the configs that could not run with their fix, and any fatal diagnostic.
 */
export function renderTestReport(result: TestExtensionsResult): string {
    return [
        '',
        ...result.setupWarnings.map((warning) => `⚠ ${warning}`),
        ...result.runs.map(renderRunLine),
        ...result.notRunnable.map(renderNotRunnable),
        ...result.fatalDiagnostics.map((diagnostic) => `✗ ${diagnostic}`),
    ].join('\n');
}

/** ✓ passed, ✗ failed, ! failed without failing the command, – passed without running a spec. */
function renderRunLine(run: JestRun): string {
    const mark = run.nonFatal ? '!' : run.exitCode !== 0 ? '✗' : run.testCount === 0 ? '–' : '✓';
    const notes = [
        ...(run.ownJest ? ['own Jest'] : []),
        ...(run.nonFatal ? ['vendor, non-fatal; pass --strict-vendor to fail on it'] : []),
        ...(run.exitCode === 0 && run.testCount === 0 ? ['no matching spec'] : []),
    ];

    return `${mark} ${run.extension} · ${run.config}${notes.length > 0 ? ` (${notes.join(', ')})` : ''}`;
}

/**
 * ⊘ for a config left out of the run, ✗ when the extension was named on purpose,
 * followed by why it did not run and how to make it run.
 */
function renderNotRunnable(config: NotRunnableConfig): string {
    return [
        `${config.failsRun ? '✗' : '⊘'} ${config.extension} · ${config.config} (not run)`,
        "  It does not use the Administration's test harness, so it runs on its own Jest, which is not installed.",
        `  Fix: run \`${config.installCommand}\` in ${config.installDirectory},`,
        '  or build the config on the harness with `shopwareAdminJestConfig` from `.shopware/jest.mjs`.',
    ].join('\n');
}

const TEST_COMMAND: CommandSpec = {
    command: 'admin:test-extensions',
    description:
        "Run the specs of Administration extensions with the Administration's own Jest and test harness. " +
        'Options for Jest go after a second "--", e.g. -- --only=MyPlugin -- --watch.',
    flags: [
        {
            name: '--only',
            value: 'required',
            valueName: '<name[,name]>',
            description: 'Test only the named extensions (skips the interactive picker).',
        },
        { name: '--all', description: 'Test every extension that has a Jest config (skips the interactive picker).' },
        { name: '--strict-vendor', description: 'Fail on failing specs in vendor-installed (read-only) extensions.' },
        {
            name: '--project-root',
            value: 'required',
            valueName: '<path>',
            description: 'Shop root (defaults to the PROJECT_ROOT env).',
        },
        {
            name: '--administration-root',
            value: 'required',
            valueName: '<path>',
            description: 'Administration app root (defaults to the installed one running this script).',
        },
    ],
};

/** Runs the test command; returns the process exit code (0 passed, 1 failed, 2 usage error). */
export async function runTestCli(argv: string[]): Promise<number> {
    const separator = argv.indexOf('--');
    const toolingArgs = separator === -1 ? argv : argv.slice(0, separator);
    const jestArgs = separator === -1 ? [] : argv.slice(separator + 1);
    const parsed = parseCommandLine(toolingArgs, TEST_COMMAND);

    if (typeof parsed === 'number') {
        return parsed;
    }

    const roots = resolveRoots(parsed, TEST_COMMAND);

    if (typeof roots === 'number') {
        return roots;
    }

    const { projectRoot, administrationRoot } = roots;
    let only: string | string[] | undefined = parsed.values['--only'];

    if (only === undefined && !parsed.flags.has('--all')) {
        if (!process.stdin.isTTY || !process.stdout.isTTY) {
            console.log(
                'Not an interactive terminal and no selection given — testing all extensions. ' +
                    'Pass --only=<name[,name]> or --all to be explicit.',
            );
        } else {
            only = await pickExtensionsToTest(projectRoot, administrationRoot);

            if (only === undefined) {
                return 0;
            }
        }
    }

    let result: TestExtensionsResult;

    try {
        result = await testExtensions({
            projectRoot,
            administrationRoot,
            only,
            strictVendor: parsed.flags.has('--strict-vendor'),
            jestArgs,
            onJestRun: (extension, config, ownJest) =>
                console.log(colors.bold(`\n▶ ${extension} · ${config}${ownJest ? ' (own Jest)' : ''}`)),
        });
    } catch (error) {
        // Watch mode needs exactly one Jest config.
        if (error instanceof CliUsageError) {
            return usageError(TEST_COMMAND, error.message);
        }

        throw error;
    }

    console.log(renderTestReport(result));

    return result.exitCode;
}

/**
 * Asks in the terminal which extensions to test, listing only those with a Jest config.
 * Returns the chosen extension names, or undefined when there is nothing to run.
 */
async function pickExtensionsToTest(projectRoot: string, administrationRoot: string): Promise<string[] | undefined> {
    const configsByProject = new Map<ExtensionToolingProject, string[]>();

    for (const project of discoverProjects(projectRoot, administrationRoot, pluginsConfigPath(projectRoot))) {
        const configs = findJestConfigs(projectRoot, project);

        if (configs.length > 0) {
            configsByProject.set(project, configs);
        }
    }

    const testable = [...configsByProject.keys()];

    if (testable.length === 0) {
        console.log(`No Administration extension has a Jest config (${JEST_CONFIG_FILE_NAMES.join(', ')}).`);

        return undefined;
    }

    const choice = await promptSelection(testable, 'Select extensions to test (Jest):', (project) => {
        const configs = configsByProject.get(project) ?? [];
        const location = project.vendor ? 'vendor' : project.basePath;
        const ownJestMissing = configs.some((config) => 'missingJest' in chooseJest(projectRoot, project, config));

        return [
            location,
            configs.length === 1 ? '1 Jest config' : `${configs.length} Jest configs`,
            ...(ownJestMissing ? ['own Jest not installed'] : []),
        ].join(' · ');
    });

    if (choice === 'cancel') {
        console.log('Nothing selected.');

        return undefined;
    }

    // Name every listed extension, so "all" is exactly what the picker showed.
    return choice === 'all' ? testable.map((project) => project.name) : choice.names;
}

if (require.main === module) {
    runTestCli(process.argv.slice(2)).then(
        (exitCode) => {
            process.exitCode = exitCode;
        },
        (error: unknown) => {
            console.error(error instanceof Error ? error.message : error);
            process.exitCode = 1;
        },
    );
}
