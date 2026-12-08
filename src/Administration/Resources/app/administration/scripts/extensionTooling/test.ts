/**
 * @sw-package framework
 *
 * Spec runner for Administration extensions: refreshes setup, discovers each extension's
 * Jest configs, runs them via the Administration's Jest (or the extension's own Jest),
 * and reports per-config outcomes.
 */

import { spawn, spawnSync } from 'child_process';
import { once } from 'events';
import fs from 'fs';
import os from 'os';
import path from 'path';
import colors from 'picocolors';
import type { StdioOptions } from 'child_process';
import { selectedSetupWarnings } from './check';
import { discoverProjects, setupExtensionTooling } from './setup';
import {
    CliUsageError,
    filterSelectedProjects,
    isWithin,
    normalizeSelection,
    parseCli,
    pluginsConfigPath,
    promptSelection,
    relativePosix,
    renderHelp,
} from './shared';
import type { CommandSpec, ExtensionToolingProject } from './shared';

export const JEST_CONFIG_FILE_NAMES = [
    'jest.config.js',
    'jest.config.ts',
    'jest.config.mjs',
    'jest.config.cjs',
];

const COMPONENT_IMPORTS_FILE = 'test/_helper_/componentWrapper/component-imports.js';
const RESULTS_PROCESSOR = path.join(__dirname, 'jest-results-processor.js');
const HARNESS_IMPORT = /shopwareAdminJest|\.shopware\/jest\.mjs|extension-tooling\/jest\.mjs/;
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

export interface JestOutcome {
    exitCode: number;
    testCount?: number;
}

export type JestRunner = (configPath: string, jestArgs: string[], ownJestBin?: string) => Promise<JestOutcome>;

export interface TestExtensionsOptions {
    projectRoot: string;
    administrationRoot: string;
    only?: string | string[];
    strictVendor?: boolean;
    jestArgs?: string[];
    runJest?: JestRunner;
    onJestRun?: (extension: string, config: string, ownJest: boolean) => void;
    generateComponentImports?: () => number;
}

export interface JestRun {
    extension: string;
    config: string;
    exitCode: number;
    testCount?: number;
    ownJest?: boolean;
    nonFatal?: boolean;
}

export interface NotRunnableConfig {
    extension: string;
    config: string;
    installDirectory: string;
    installCommand: 'npm ci' | 'npm install';
    failsRun: boolean;
}

export interface TestExtensionsResult {
    runs: JestRun[];
    notRunnable: NotRunnableConfig[];
    withoutConfig: string[];
    setupWarnings: string[];
    fatalDiagnostics: string[];
    exitCode: number;
}

const optionPattern = (camel: string): string => {
    const kebab = camel.replace(/[A-Z]/g, (ch) => `-${ch.toLowerCase()}`);
    return kebab === camel ? camel : `${camel}|${kebab}`;
};

const SPEC_FILTER_RE = new RegExp(`^(?:--(?:${SPEC_FILTER_OPTIONS.map(optionPattern).join('|')})|-[tof])(?:=|$)`);

function booleanJestOption(jestArgs: string[], camelCaseName: string): boolean | undefined {
    const pattern = new RegExp(`^--(?<negation>no-)?(?:${optionPattern(camelCaseName)})(?:=(?<value>.*))?$`);
    let enabled: boolean | undefined;
    jestArgs.forEach((arg, index) => {
        const groups = pattern.exec(arg)?.groups;
        if (!groups) return;
        const nextArg = jestArgs[index + 1];
        const value = groups.value ?? (nextArg === 'true' || nextArg === 'false' ? nextArg : undefined);
        enabled = !groups.negation && value?.toLowerCase() !== 'false';
    });
    return enabled;
}

const isWatchRun = (jestArgs: string[]): boolean =>
    booleanJestOption(jestArgs, 'watch') === true || booleanJestOption(jestArgs, 'watchAll') === true;

function filtersSpecs(jestArgs: string[]): boolean {
    return jestArgs.some((arg, index) => {
        if (SPEC_FILTER_RE.test(arg)) return true;
        const prev = jestArgs[index - 1];
        return !arg.startsWith('-') && !(prev?.startsWith('-') && !prev.includes('='));
    });
}

export function findJestConfigs(projectRoot: string, project: ExtensionToolingProject): string[] {
    const dirs = new Set([
        project.basePath,
        ...project.targets.flatMap((t) => [
            t.adminFolder,
            ...[t.tsconfig, t.eslintConfig].flatMap((c) => (c ? [path.dirname(c.path)] : [])),
        ]),
    ]);
    return [...dirs].flatMap((dir) => {
        const name = JEST_CONFIG_FILE_NAMES.find((f) => fs.existsSync(path.join(projectRoot, dir, f)));
        return name ? [path.join(projectRoot, dir, name)] : [];
    });
}

function chooseJest(
    projectRoot: string,
    project: ExtensionToolingProject,
    configPath: string,
): { ownJestBin?: string } | { missingJest: { directory: string; command: 'npm ci' | 'npm install' } } {
    if (HARNESS_IMPORT.test(fs.readFileSync(configPath, 'utf8'))) return {};

    const root = path.join(projectRoot, project.basePath);
    const dirs: string[] = [];
    for (let cur = path.dirname(configPath); ; cur = path.dirname(cur)) {
        dirs.push(cur);
        if (cur === root || !isWithin(cur, root)) break;
    }

    const ownJestBin = dirs.map((d) => path.join(d, 'node_modules', 'jest', 'bin', 'jest.js')).find((b) => fs.existsSync(b));
    if (ownJestBin) return { ownJestBin };

    const declaring = dirs.find((d) => {
        const pkgPath = path.join(d, 'package.json');
        if (!fs.existsSync(pkgPath)) return false;
        try {
            const manifest = JSON.parse(fs.readFileSync(pkgPath, 'utf8')) as {
                dependencies?: Record<string, string>;
                devDependencies?: Record<string, string>;
            };
            return 'jest' in { ...manifest.dependencies, ...manifest.devDependencies };
        } catch {
            return false;
        }
    });
    if (!declaring) return {};

    return {
        missingJest: {
            directory: declaring,
            command: fs.existsSync(path.join(declaring, 'package-lock.json')) ? 'npm ci' : 'npm install',
        },
    };
}

export function createJestRunner(administrationRoot: string, stdio: StdioOptions = 'inherit'): JestRunner {
    const adminJestBin = path.join(administrationRoot, 'node_modules', 'jest', 'bin', 'jest.js');

    return async (configPath, jestArgs, ownJestBin) => {
        const countsTests =
            !isWatchRun(jestArgs) &&
            !jestArgs.some((arg) => new RegExp(`^--(?:${optionPattern('testResultsProcessor')})(=|$)`).test(arg)) &&
            !fs.readFileSync(configPath, 'utf8').includes('testResultsProcessor');
        const resultsDir = countsTests ? fs.mkdtempSync(path.join(os.tmpdir(), 'sw-test-extensions-')) : undefined;
        const resultsFile = resultsDir && path.join(resultsDir, 'results.json');

        try {
            const jest = spawn(
                process.execPath,
                [
                    ownJestBin ?? adminJestBin,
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
            const [exitCode] = (await once(jest, 'close')) as [number | null];
            let testCount: number | undefined;
            if (resultsFile) {
                if (fs.existsSync(resultsFile)) {
                    const data = JSON.parse(fs.readFileSync(resultsFile, 'utf8')) as {
                        numPassedTests: number;
                        numFailedTests: number;
                    };
                    testCount = data.numPassedTests + data.numFailedTests;
                } else if (exitCode !== 0) {
                    testCount = 0;
                }
            }
            return { exitCode: exitCode ?? 1, testCount };
        } finally {
            if (resultsDir) fs.rmSync(resultsDir, { recursive: true, force: true });
        }
    };
}

export async function testExtensions(options: TestExtensionsOptions): Promise<TestExtensionsResult> {
    const projectRoot = path.resolve(options.projectRoot);
    const administrationRoot = path.resolve(options.administrationRoot);
    const runJest = options.runJest ?? createJestRunner(administrationRoot);
    const generateImports =
        options.generateComponentImports ??
        (() => {
            const res = spawnSync(
                path.join(administrationRoot, 'node_modules', '.bin', 'ts-node'),
                ['--transpileOnly', 'scripts/componentImportResolver/generate.ts'],
                { cwd: administrationRoot, stdio: 'inherit' },
            );
            if (res.error) {
                console.error(`Could not start ts-node: ${res.error.message}`);
                return 1;
            }
            return res.status ?? 1;
        });

    const jestArgs = options.jestArgs ?? [];
    const selected = normalizeSelection(options.only);
    const setupResult = setupExtensionTooling({ projectRoot, administrationRoot });
    const selection = filterSelectedProjects(setupResult.manifest.projects, selected);
    const namedOnPurpose = selected.length > 0;
    const strictVendor = options.strictVendor === true;

    const configsByExtension: Array<{ project: ExtensionToolingProject; configs: string[] }> = [];
    const ownJestBins = new Map<string, string>();
    const notRunnable: NotRunnableConfig[] = [];
    const withoutConfig: string[] = [];

    for (const project of selection.projects) {
        const configs = findJestConfigs(projectRoot, project);
        if (configs.length === 0) withoutConfig.push(project.name);
        const runnable = configs.filter((config) => {
            const choice = chooseJest(projectRoot, project, config);
            if ('missingJest' in choice) {
                notRunnable.push({
                    extension: project.name,
                    config: relativePosix(projectRoot, config),
                    installDirectory: relativePosix(projectRoot, choice.missingJest.directory),
                    installCommand: choice.missingJest.command,
                    failsRun: namedOnPurpose && (!project.vendor || strictVendor),
                });
                return false;
            }
            if (choice.ownJestBin) ownJestBins.set(config, choice.ownJestBin);
            return true;
        });
        configsByExtension.push({ project, configs: runnable });
    }

    const configCount = configsByExtension.reduce((sum, { configs }) => sum + configs.length, 0);
    const testWarnings = setupResult.warnings.filter((w) => !w.typeCheckOrLintOnly);
    const makeResult = (runs: JestRun[], fatalDiagnostics: string[]): TestExtensionsResult => ({
        runs,
        notRunnable,
        withoutConfig,
        setupWarnings: selectedSetupWarnings(testWarnings, setupResult.manifest.projects, selected),
        fatalDiagnostics,
        exitCode:
            fatalDiagnostics.length > 0 ||
            runs.some((r) => r.exitCode !== 0 && !r.nonFatal) ||
            notRunnable.some((c) => c.failsRun)
                ? 1
                : 0,
    });

    if (selection.fatalDiagnostic) return makeResult([], [selection.fatalDiagnostic]);
    if (namedOnPurpose && withoutConfig.length > 0) {
        return makeResult(
            [],
            [
                `No Jest config (${JEST_CONFIG_FILE_NAMES.join(', ')}) found for: ${withoutConfig.join(', ')}. Add one at the extension root or beside its Administration folder.`,
            ],
        );
    }

    if (isWatchRun(jestArgs) && configCount !== 1) {
        const withConfigs = configsByExtension.filter(({ configs }) => configs.length > 0);
        if (withConfigs.length === 1 && configCount > 1) {
            const [{ project, configs }] = withConfigs;
            throw new CliUsageError(
                `${project.name} has ${configCount} Jest configs: ${configs.map((c) => relativePosix(projectRoot, c)).join(', ')}. Jest's watch mode needs a single Jest config.`,
            );
        }
        throw new CliUsageError(
            `Jest's watch mode needs exactly one Jest config, but this run has ${configCount}. Name one extension via --only, e.g. -- --only=MyPlugin -- --watch.`,
        );
    }

    if (configCount === 0) {
        return makeResult(
            [],
            [
                notRunnable.length > 0
                    ? 'Nothing was tested: no Jest config of this run can run yet, see the fixes above.'
                    : `Nothing was tested: no extension in this run has a Jest config (${JEST_CONFIG_FILE_NAMES.join(', ')}).`,
            ],
        );
    }

    if (!fs.existsSync(path.join(administrationRoot, COMPONENT_IMPORTS_FILE)) && generateImports() !== 0) {
        return makeResult([], [`Generating ${COMPONENT_IMPORTS_FILE} failed, see the output above.`]);
    }

    const runJestArgs =
        configCount >= 2 && filtersSpecs(jestArgs) && booleanJestOption(jestArgs, 'passWithNoTests') === undefined
            ? [...jestArgs, '--passWithNoTests']
            : jestArgs;

    const runs: JestRun[] = [];
    for (const { project, configs } of configsByExtension) {
        for (const config of configs) {
            const relativeConfig = relativePosix(projectRoot, config);
            const ownJestBin = ownJestBins.get(config);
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
    }

    const noTests =
        runs.length > 0 &&
        runs.every((r) => (r.exitCode === 0 || r.nonFatal) && r.testCount === 0) &&
        booleanJestOption(jestArgs, 'passWithNoTests') !== true;

    return makeResult(
        runs,
        noTests
            ? [
                  runs.some((r) => r.nonFatal)
                      ? 'Nothing was tested: no Jest config ran a spec, see the non-fatal vendor runs above.'
                      : 'Nothing was tested: no spec matched in any Jest config.',
              ]
            : [],
    );
}

export function renderTestReport(result: TestExtensionsResult): string {
    return [
        '',
        ...result.setupWarnings.map((w) => `⚠ ${w}`),
        ...result.runs.map((run) => {
            const mark = run.nonFatal ? '!' : run.exitCode !== 0 ? '✗' : run.testCount === 0 ? '–' : '✓';
            const notes = [
                ...(run.ownJest ? ['own Jest'] : []),
                ...(run.nonFatal ? ['vendor, non-fatal; pass --strict-vendor to fail on it'] : []),
                ...(run.exitCode === 0 && run.testCount === 0 ? ['no matching spec'] : []),
            ];
            return `${mark} ${run.extension} · ${run.config}${notes.length > 0 ? ` (${notes.join(', ')})` : ''}`;
        }),
        ...result.notRunnable.map((cfg) =>
            [
                `${cfg.failsRun ? '✗' : '⊘'} ${cfg.extension} · ${cfg.config} (not run)`,
                "  It does not use the Administration's test harness, so it runs on its own Jest, which is not installed.",
                `  Fix: run \`${cfg.installCommand}\` in ${cfg.installDirectory},`,
                '  or build the config on the harness with `shopwareAdminJestConfig` from `.shopware/jest.mjs`.',
            ].join('\n'),
        ),
        ...result.fatalDiagnostics.map((d) => `✗ ${d}`),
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

export async function runTestCli(argv: string[]): Promise<number> {
    try {
        const sep = argv.indexOf('--');
        const parsed = parseCli(sep === -1 ? argv : argv.slice(0, sep), TEST_COMMAND);
        const jestArgs = sep === -1 ? [] : argv.slice(sep + 1);
        if (parsed.help) {
            console.log(renderHelp(TEST_COMMAND));
            return 0;
        }

        const administrationRoot = path.resolve(parsed.values['--administration-root'] ?? path.resolve(__dirname, '../..'));
        const projectRoot = parsed.values['--project-root'] ?? process.env.PROJECT_ROOT;
        if (!projectRoot) throw new CliUsageError('PROJECT_ROOT or --project-root is required.');

        let only: string | string[] | undefined = parsed.values['--only'];
        if (only === undefined && !parsed.flags.has('--all')) {
            if (!process.stdin.isTTY || !process.stdout.isTTY) {
                console.log(
                    'Not an interactive terminal and no selection given — testing all extensions. Pass --only=<name[,name]> or --all to be explicit.',
                );
            } else {
                const resolvedRoot = path.resolve(projectRoot);
                const configsByProject = new Map<ExtensionToolingProject, string[]>();
                for (const p of discoverProjects(resolvedRoot, administrationRoot, pluginsConfigPath(resolvedRoot))) {
                    const cfgs = findJestConfigs(resolvedRoot, p);
                    if (cfgs.length > 0) configsByProject.set(p, cfgs);
                }
                const testable = [...configsByProject.keys()];
                if (testable.length === 0) {
                    console.log(`No Administration extension has a Jest config (${JEST_CONFIG_FILE_NAMES.join(', ')}).`);
                    return 0;
                }
                const choice = await promptSelection(testable, 'Select extensions to test (Jest):', (p) => {
                    const cfgs = configsByProject.get(p) ?? [];
                    const loc = p.vendor ? 'vendor' : p.basePath;
                    const missing = cfgs.some((c) => 'missingJest' in chooseJest(resolvedRoot, p, c));
                    return [
                        loc,
                        cfgs.length === 1 ? '1 Jest config' : `${cfgs.length} Jest configs`,
                        ...(missing ? ['own Jest not installed'] : []),
                    ].join(' · ');
                });
                if (choice === 'cancel') {
                    console.log('Nothing selected.');
                    return 0;
                }
                only = choice === 'all' ? testable.map((p) => p.name) : choice.names;
            }
        }

        const result = await testExtensions({
            projectRoot,
            administrationRoot,
            only,
            strictVendor: parsed.flags.has('--strict-vendor'),
            jestArgs,
            onJestRun: (ext, cfg, ownJest) =>
                console.log(colors.bold(`\n▶ ${ext} · ${cfg}${ownJest ? ' (own Jest)' : ''}`)),
        });
        console.log(renderTestReport(result));
        return result.exitCode;
    } catch (error) {
        if (error instanceof CliUsageError) {
            console.error(`${error.message}\n\n${renderHelp(TEST_COMMAND)}`);
            return 2;
        }
        throw error;
    }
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
