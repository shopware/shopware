/**
 * @sw-package framework
 *
 * Upgrade runner for Administration extensions: applies the codemods that
 * prepare an extension for a Shopware major. The ESLint codemods run with an
 * isolated config that enables only their rules (extension-tooling/codemods.mjs),
 * so the extension's own lint setup never changes what gets rewritten.
 *
 * A run is a dry run unless `--write` is set. Writing refuses extensions with
 * uncommitted or untracked changes, so `git checkout . && git clean -f` undoes every run.
 */

import fs from 'fs';
import os from 'os';
import path from 'path';
import { spawnSync } from 'child_process';
import { pathToFileURL } from 'url';
import { globSync } from 'glob';
import { runMigration } from '../codemods/sfc-migration/run-sfc-migration';
import { discoverProjects } from './setup';
import { discoverProjectsFromBundles } from './setup-discovery';
import { isInteractiveTerminal, resolveCliSelection } from './select';
import {
    filterSelectedProjects,
    isUpgradable,
    matchesProjectName,
    normalizeSelection,
    pluginsConfigPath,
    readBundleConfig,
    resolveToolingCommands,
    toPosix,
} from './shared';
import type { BundleConfig, ExtensionToolingProject } from './shared';
import { parseCommandLine, resolveRoots, usageError } from './cli';
import type { CommandSpec } from './cli';
import { CODEMODS, CodemodSelectionError, availableTargets, selectCodemods } from './upgrade-codemods';
import type { Codemod, EslintCodemod, SfcMigrationCodemod } from './upgrade-codemods';
import { renderCodemodList, renderUpgradeReport } from './upgrade-report';

export interface ManualSpot {
    /** Relative to the extension root (posix). */
    file: string;
    line?: number;
    column?: number;
    message: string;
}

export interface CodemodReport {
    codemod: Codemod;
    /** False for an opt-in codemod that was not requested: it is only counted, never applied. */
    enabled: boolean;
    changes: number;
    files: number;
    manual: ManualSpot[];
}

export interface ExtensionUpgrade {
    name: string;
    basePath: string;
    /** Why the extension was left out, e.g. because it is vendor-installed. */
    skipped?: string;
    codemods: CodemodReport[];
    /** Every file the run changed or would change, relative to the extension root (posix). */
    changedFiles: string[];
    warnings: string[];
    errors: string[];
}

export interface UpgradeExtensionsOptions {
    projectRoot: string;
    administrationRoot: string;
    /** Defaults to the newest major this Administration ships codemods for. */
    target?: string;
    /** Extension names to upgrade; every writable extension when empty or undefined. */
    only?: string[];
    /** Names given via --only. Vendor extensions are only included when named here. */
    explicitOnly?: string[];
    /** Opt-in codemod ids requested via --with. */
    optIns?: string[];
    write?: boolean;
    /** Write even when git cannot protect the extension. */
    skipGitCheck?: boolean;
}

export interface UpgradeExtensionsResult {
    target: string;
    write: boolean;
    skipGitCheck: boolean;
    optIns: string[];
    extensions: ExtensionUpgrade[];
    fatalDiagnostics: string[];
    exitCode: number;
}

/** What the codemods of one extension found, per codemod id. */
interface CodemodRunResult {
    tallies: Map<string, { changes: number; files: Set<string>; manual: ManualSpot[] }>;
    warnings: string[];
    errors: string[];
}

interface CodemodRunContext {
    administrationRoot: string;
    extensionRoot: string;
    sourceDirectories: string[];
    write: boolean;
}

interface EslintMessage {
    ruleId: string | null;
    fatal?: boolean;
    line?: number;
    column?: number;
    message: string;
    fix?: unknown;
}

interface EslintFileResult {
    filePath: string;
    messages: EslintMessage[];
}

const VITE_CONFIG_NAMES = [
    'js',
    'mjs',
    'cjs',
    'ts',
    'mts',
    'cts',
].map((extension) => `vite.config.${extension}`);

export async function upgradeExtensions(options: UpgradeExtensionsOptions): Promise<UpgradeExtensionsResult> {
    const projectRoot = path.resolve(options.projectRoot);
    const administrationRoot = path.resolve(options.administrationRoot);
    const targets = availableTargets();
    const target = options.target ?? targets[targets.length - 1];
    const optIns = options.optIns ?? [];
    const write = options.write ?? false;
    const skipGitCheck = options.skipGitCheck ?? false;
    const codemods = selectCodemods(target, optIns);
    const result: UpgradeExtensionsResult = {
        target,
        write,
        skipGitCheck,
        optIns,
        extensions: [],
        fatalDiagnostics: [],
        exitCode: 0,
    };

    const only = options.only ?? [];
    const selection = filterSelectedProjects(discoverUpgradeProjects(projectRoot, administrationRoot, only), only);

    if (selection.fatalDiagnostic) {
        return { ...result, fatalDiagnostics: [selection.fatalDiagnostic], exitCode: 1 };
    }

    const runnable: ExtensionToolingProject[] = [];

    for (const project of selection.projects) {
        if (isUpgradable(project) || options.explicitOnly?.some((name) => matchesProjectName(project, name))) {
            runnable.push(project);
        } else if (project.vendor) {
            result.extensions.push(emptyUpgrade(project, 'vendor-installed, name it via --only to include it'));
        }
    }

    if (write && !skipGitCheck) {
        const blocked = runnable.flatMap((project) => whyGitCannotUndo(projectRoot, project.basePath) ?? []);

        if (blocked.length > 0) {
            return { ...result, fatalDiagnostics: [...blocked, 'Nothing was written.'], exitCode: 1 };
        }
    }

    for (const project of runnable) {
        result.extensions.push(
            await upgradeExtension(project, { projectRoot, administrationRoot, codemods, optIns, write }),
        );
    }

    result.exitCode = result.extensions.some((extension) => extension.errors.length > 0) ? 1 : 0;

    return result;
}

async function upgradeExtension(
    project: ExtensionToolingProject,
    options: { projectRoot: string; administrationRoot: string; codemods: Codemod[]; optIns: string[]; write: boolean },
): Promise<ExtensionUpgrade> {
    const codemods = options.codemods.filter(
        (codemod) => !codemod.skipExtensions?.some((name) => matchesProjectName(project, name)),
    );
    const isEnabled = (codemod: Codemod) => !codemod.optIn || options.optIns.includes(codemod.id);
    const enabled = codemods.filter(isEnabled);
    const context = {
        administrationRoot: options.administrationRoot,
        extensionRoot: path.join(options.projectRoot, project.basePath),
        sourceDirectories: project.targets.map((target) => path.join(options.projectRoot, target.sourcePath)),
    };
    const applied = await runCodemods({ ...context, write: options.write }, enabled);
    // Opt-ins nobody requested only run as a dry probe that the report points out; it must never fail the run.
    const probed = await runCodemods(
        { ...context, write: false },
        codemods.filter((codemod) => !isEnabled(codemod)),
    );
    // A probe only counts what could be converted; nothing of it needs manual work yet.
    probed.tallies.forEach((tally) => {
        tally.manual = [];
    });
    const tallies = new Map([...applied.tallies, ...probed.tallies]);

    return {
        ...emptyUpgrade(project),
        codemods: codemods.map((codemod) => ({
            codemod,
            enabled: isEnabled(codemod),
            changes: tallies.get(codemod.id)?.changes ?? 0,
            files: tallies.get(codemod.id)?.files.size ?? 0,
            manual: tallies.get(codemod.id)?.manual ?? [],
        })),
        changedFiles: [...new Set(enabled.flatMap((codemod) => [...(tallies.get(codemod.id)?.files ?? [])]))].sort(),
        warnings: applied.warnings,
        errors: applied.errors,
    };
}

function emptyUpgrade(project: ExtensionToolingProject, skipped?: string): ExtensionUpgrade {
    return {
        name: project.name,
        basePath: project.basePath,
        skipped,
        codemods: [],
        changedFiles: [],
        warnings: [],
        errors: [],
    };
}

function emptyRunResult(codemods: Codemod[]): CodemodRunResult {
    return {
        tallies: new Map(codemods.map((codemod) => [codemod.id, { changes: 0, files: new Set(), manual: [] }])),
        warnings: [],
        errors: [],
    };
}

/** The SFC migration runs last, so it converts what the ESLint codemods already rewrote. */
async function runCodemods(context: CodemodRunContext, codemods: Codemod[]): Promise<CodemodRunResult> {
    const eslintCodemods = codemods.filter((codemod): codemod is EslintCodemod => codemod.kind === 'eslint');
    const sfcMigration = codemods.find((codemod): codemod is SfcMigrationCodemod => codemod.kind === 'sfc-migration');
    const results: CodemodRunResult[] = [];

    if (eslintCodemods.length > 0) {
        results.push(runEslintCodemods(context, eslintCodemods));
    }

    if (sfcMigration) {
        results.push(await runSfcMigration(context, sfcMigration));
    }

    return {
        tallies: new Map(results.flatMap((result) => [...result.tallies])),
        warnings: results.flatMap((result) => result.warnings),
        errors: results.flatMap((result) => result.errors),
    };
}

/**
 * Lints once without fixing to count what each codemod can rewrite. With `write`, a second run applies the fixes;
 * what is left after it is exactly what needs a human.
 */
function runEslintCodemods(context: CodemodRunContext, codemods: EslintCodemod[]): CodemodRunResult {
    const result = emptyRunResult(codemods);
    const codemodIdByRule = new Map(codemods.map((codemod) => [codemod.rule, codemod.id]));
    const tallyOf = (message: EslintMessage) => {
        const id = message.ruleId ? codemodIdByRule.get(message.ruleId) : undefined;

        return id === undefined ? undefined : result.tallies.get(id);
    };
    const relativeFile = (filePath: string) => toPosix(path.relative(context.extensionRoot, filePath));
    // A failed ESLint run counts no change at all, even when the preview found some.
    const failed = (error: string): CodemodRunResult => ({
        ...emptyRunResult(codemods),
        warnings: result.warnings,
        errors: [error],
    });
    const configPath = writeCodemodConfig(context.administrationRoot, codemods);

    try {
        const preview = runEslint(context, configPath, false);

        if ('error' in preview) {
            return failed(preview.error);
        }

        for (const file of preview) {
            for (const message of file.messages) {
                if (message.fatal) {
                    result.warnings.push(`Could not parse ${relativeFile(file.filePath)}: ${message.message}`);
                }

                const tally = tallyOf(message);

                if (tally && message.fix) {
                    tally.changes += 1;
                    tally.files.add(relativeFile(file.filePath));
                }
            }
        }

        const hasChanges = [...result.tallies.values()].some((tally) => tally.changes > 0);
        const remaining = context.write && hasChanges ? runEslint(context, configPath, true) : preview;

        if ('error' in remaining) {
            return failed(remaining.error);
        }

        for (const file of remaining) {
            for (const message of file.messages) {
                const tally = tallyOf(message);

                if (tally && !message.fix) {
                    tally.manual.push({
                        file: relativeFile(file.filePath),
                        line: message.line,
                        column: message.column,
                        message: message.message,
                    });
                }
            }
        }

        return result;
    } finally {
        fs.rmSync(path.dirname(configPath), { recursive: true, force: true });
    }
}

/** Writes a temporary flat config that enables only the given codemod rules; returns its path. */
function writeCodemodConfig(administrationRoot: string, codemods: EslintCodemod[]): string {
    const configPath = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'sw-admin-codemods-')), 'eslint.config.mjs');
    const factoryUrl = pathToFileURL(path.join(administrationRoot, 'extension-tooling', 'codemods.mjs')).href;
    const entry = ({ rule, options }: EslintCodemod) => ({ rule, options });
    const rules = {
        scriptRules: codemods.filter((codemod) => codemod.scope !== 'template').map(entry),
        templateRules: codemods.filter((codemod) => codemod.scope !== 'script').map(entry),
    };

    fs.writeFileSync(
        configPath,
        [
            `import { shopwareAdminCodemods } from ${JSON.stringify(factoryUrl)};`,
            '',
            `export default shopwareAdminCodemods(${JSON.stringify(rules)});`,
            '',
        ].join('\n'),
    );

    return configPath;
}

function runEslint(context: CodemodRunContext, configPath: string, fix: boolean): EslintFileResult[] | { error: string } {
    const eslintPath = path.join(context.administrationRoot, 'node_modules', 'eslint', 'bin', 'eslint.js');

    if (!fs.existsSync(eslintPath)) {
        return { error: `ESLint is not installed in the Administration (${eslintPath}). Run "npm ci" there first.` };
    }

    // An extension's own Vite config sits next to its `src` folder, so the source folders alone would miss it.
    const administrationDirectories = [...new Set(context.sourceDirectories.map((directory) => path.dirname(directory)))];
    const viteConfigs = administrationDirectories.flatMap((directory) =>
        VITE_CONFIG_NAMES.map((name) => path.join(directory, name)).filter((file) => fs.existsSync(file)),
    );
    const run = spawnSync(
        process.execPath,
        [
            eslintPath,
            '--config',
            configPath,
            '--format',
            'json',
            '--no-warn-ignored',
            // A source folder with only snippets or styles must not abort the run for the other folders.
            '--no-error-on-unmatched-pattern',
            ...(fix ? ['--fix'] : []),
            ...[...context.sourceDirectories, ...viteConfigs].map(
                (entry) => path.relative(context.extensionRoot, entry) || '.',
            ),
        ],
        { cwd: context.extensionRoot, encoding: 'utf8', maxBuffer: 256 * 1024 * 1024 },
    );

    // ESLint exits 1 when it reports problems; only 2 (or a signal) means the run itself failed.
    if (run.status !== 0 && run.status !== 1) {
        return { error: `ESLint failed: ${(run.stderr || run.stdout || String(run.error ?? '')).trim()}` };
    }

    try {
        return JSON.parse(run.stdout) as EslintFileResult[];
    } catch {
        return { error: `ESLint returned unreadable output: ${(run.stderr || run.stdout).trim().slice(0, 500)}` };
    }
}

async function runSfcMigration(context: CodemodRunContext, codemod: SfcMigrationCodemod): Promise<CodemodRunResult> {
    const tally = { changes: 0, files: new Set<string>(), manual: [] as ManualSpot[] };
    const result: CodemodRunResult = { tallies: new Map([[codemod.id, tally]]), warnings: [], errors: [] };

    for (const sourceDirectory of context.sourceDirectories) {
        const migration = await runMigration(sourceDirectory, { write: context.write });

        for (const component of migration.reports) {
            const componentFile = toPosix(
                path.relative(context.extensionRoot, path.join(component.dir, `${component.name}.vue`)),
            );

            if (component.outcome === 'error') {
                result.errors.push(`SFC migration of ${component.name} failed: ${component.reasons.join('; ')}`);
            }

            if (component.outcome === 'full' || component.outcome === 'partial') {
                tally.changes += 1;
                tally.files.add(componentFile);
            }

            if (component.outcome === 'partial') {
                tally.manual.push({
                    file: componentFile,
                    message: 'Converted with TODO(sfc-migration) comments that need a review.',
                });
            }
        }
    }

    return result;
}

/**
 * The extensions of var/plugins.json, plus the --only names it does not list (an inactive or uninstalled
 * plugin): the codemods only need the source, so those are looked up as a folder in custom/plugins,
 * like admin:code-mods did.
 */
function discoverUpgradeProjects(
    projectRoot: string,
    administrationRoot: string,
    only: string[],
): ExtensionToolingProject[] {
    const configPath = pluginsConfigPath(projectRoot);
    const listed = only.length > 0 && !fs.existsSync(configPath) ? [] : readBundleConfig(configPath);
    const projects = discoverProjectsFromBundles(projectRoot, administrationRoot, listed);
    const unlisted = only.filter((name) => !projects.some((project) => matchesProjectName(project, name)));

    return [
        ...projects,
        ...discoverProjectsFromBundles(projectRoot, administrationRoot, customPluginBundles(projectRoot, unlisted)),
    ];
}

function customPluginBundles(projectRoot: string, names: string[]): BundleConfig[] {
    return names
        .filter((name) => name === path.basename(name) && name !== '.' && name !== '..')
        .flatMap((name) => {
            const pluginRoot = path.join(projectRoot, 'custom', 'plugins', name);

            return globSync('src/**/Resources/app/administration/src/', {
                cwd: pluginRoot,
                ignore: '**/node_modules/**',
            }).map((sourcePath) => ({ technicalName: name, basePath: pluginRoot, administration: { path: sourcePath } }));
        });
}

/**
 * Why `git checkout` could not undo a run in the extension, or undefined when it can: the extension has
 * tracked files and no uncommitted changes. An extension outside a work tree, or one the surrounding
 * repository ignores, counts as untracked.
 */
function whyGitCannotUndo(projectRoot: string, basePath: string): string | undefined {
    // A third-party extension may ship its own .git whose config runs core.fsmonitor on every status.
    const git = (...args: string[]) =>
        spawnSync('git', ['-c', 'core.fsmonitor=false', ...args], {
            cwd: path.join(projectRoot, basePath),
            encoding: 'utf8',
        });
    const untracked =
        `${basePath} is not tracked by git, so git checkout could not undo the codemods. ` +
        'Commit it to git first, or pass --skip-git-check.';
    const tracked = git('ls-files', '--', '.');

    if (tracked.status !== 0 || tracked.stdout.trim() === '') {
        return untracked;
    }

    const status = git('status', '--porcelain', '--', '.');

    if (status.status !== 0) {
        return untracked;
    }

    if (status.stdout.trim() !== '') {
        return (
            `${basePath} has uncommitted changes. ` +
            'Commit or stash them first, so you can undo the codemods with git checkout . && git clean -f.'
        );
    }

    return undefined;
}

const UPGRADE_COMMAND: CommandSpec = {
    command: 'admin:upgrade-extensions',
    description:
        'Apply the codemods that prepare Administration extensions for a Shopware major. ' +
        'Dry run unless --write is set.',
    flags: [
        {
            name: '--only',
            value: 'required',
            valueName: '<name[,name]>',
            description: 'Upgrade only the named extensions (skips the interactive picker).',
        },
        { name: '--all', description: 'Upgrade every writable extension (skips the interactive picker).' },
        {
            name: '--target',
            value: 'required',
            valueName: '<major>',
            description: `Shopware major to prepare for, e.g. ${availableTargets().join(' or ')} (defaults to the newest).`,
        },
        {
            name: '--with',
            value: 'required',
            valueName: '<codemod[,codemod]>',
            description: `Also run opt-in codemods: ${CODEMODS.filter((codemod) => codemod.optIn)
                .map((codemod) => codemod.id)
                .join(', ')}.`,
        },
        {
            name: '--write',
            description:
                'Write the changes. Refuses extensions that are not committed to git. ' +
                'Needs --only or --all outside an interactive terminal.',
        },
        {
            name: '--skip-git-check',
            description: 'Write even when git cannot undo the changes (untracked or uncommitted extensions).',
        },
        { name: '--list', description: 'List the available codemods per target and exit.' },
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

/** Runs the upgrade command; returns the process exit code (0 ok, 1 blocked/error, 2 usage error). */
export async function runUpgradeCli(argv: string[]): Promise<number> {
    const parsed = parseCommandLine(argv, UPGRADE_COMMAND);

    if (typeof parsed === 'number') {
        return parsed;
    }

    if (parsed.flags.has('--list')) {
        console.log(renderCodemodList(CODEMODS));

        return 0;
    }

    const roots = resolveRoots(parsed, UPGRADE_COMMAND);

    if (typeof roots === 'number') {
        return roots;
    }

    const { projectRoot, administrationRoot } = roots;
    const only = parsed.values['--only'];
    const all = parsed.flags.has('--all');
    const write = parsed.flags.has('--write');

    // A separator-only --only such as "," normalizes to no names, which would select every extension.
    if (only !== undefined && normalizeSelection(only).length === 0) {
        return usageError(UPGRADE_COMMAND, '--only needs at least one extension name.');
    }

    if (write && only === undefined && !all && !isInteractiveTerminal()) {
        console.error(
            'Not an interactive terminal: --write needs --only=<name[,name]> or --all. ' +
                'Run without --write first to see what would change.',
        );

        return 2;
    }

    const selection = await resolveCliSelection({
        only,
        all,
        candidates: () =>
            discoverProjects(projectRoot, administrationRoot, pluginsConfigPath(projectRoot)).filter(isUpgradable),
        messages: {
            title: 'Select extensions to upgrade:',
            empty: 'No writable Administration extensions discovered.',
            fallback: 'Not an interactive terminal and no selection given — upgrading all writable extensions.',
        },
    });

    if (!selection) {
        return 0;
    }

    let result;

    try {
        result = await upgradeExtensions({
            projectRoot,
            administrationRoot,
            target: parsed.values['--target'],
            only: selection.only,
            explicitOnly: selection.explicitOnly,
            optIns: normalizeSelection(parsed.values['--with']),
            write,
            skipGitCheck: parsed.flags.has('--skip-git-check'),
        });
    } catch (error) {
        if (error instanceof CodemodSelectionError) {
            console.error(error.message);

            return 2;
        }

        throw error;
    }

    console.log(renderUpgradeReport(result, resolveToolingCommands(projectRoot, administrationRoot)));

    return result.exitCode;
}

if (require.main === module) {
    runUpgradeCli(process.argv.slice(2)).then(
        (exitCode) => {
            process.exitCode = exitCode;
        },
        (error: unknown) => {
            console.error(error instanceof Error ? error.message : error);
            process.exitCode = 1;
        },
    );
}
