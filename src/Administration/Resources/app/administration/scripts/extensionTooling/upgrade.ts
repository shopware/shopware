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
import { discoverProjects, discoverProjectsFromBundles, extensionBundles } from './setup-discovery';
import { isInteractiveTerminal, resolveCliSelection } from './select';
import {
    canonicalizePath,
    filterSelectedProjects,
    isUpgradable,
    isWithin,
    matchesProjectName,
    normalizeSelection,
    pluginsConfigPath,
    readBundleConfig,
    relativePosix,
    resolveToolingCommands,
    toPosix,
} from './shared';
import type { BundleConfig, ExtensionToolingProject } from './shared';
import { CliUsageError, parseCli, renderHelp } from './cli';
import type { CommandSpec } from './cli';
import {
    CODEMODS,
    CodemodSelectionError,
    assertMinVersion,
    availableTargets,
    codemodRules,
    needsNewerVersion,
    selectCodemods,
} from './upgrade-codemods';
import type { Codemod, EslintCodemod, SfcMigrationCodemod } from './upgrade-codemods';
import { codemodListJson, renderCodemodList, renderUpgradeReport, upgradeReportJson } from './upgrade-report';

export interface CodemodSpot {
    /** Relative to the extension root (posix). */
    file: string;
    line?: number;
    column?: number;
    message: string;
}

export interface CodemodReport {
    codemod: Codemod;
    /** False for a codemod that is only counted, never applied: an opt-in nobody requested, or one that is too new. */
    enabled: boolean;
    changes: number;
    files: number;
    /** Where the changes are, one entry per change. The lines are those of the files before the run. */
    changedSpots: CodemodSpot[];
    /**
     * What is left for a human once the changes are written. The lines are those of the files on disk after the run:
     * the written ones, or the unchanged ones of a dry run. There, a message that only comes up in the changed code
     * has no line.
     */
    manual: CodemodSpot[];
    /** The codemod found something, but was left out because it needs a newer Shopware than the run's `minVersion`. */
    tooNew: boolean;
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
    /**
     * The lowest Shopware version the extensions support (`--min-version`), e.g. "6.6.10.0". The run leaves out the
     * codemods that need a newer one, and the report names them.
     */
    minVersion?: string;
    write?: boolean;
    /** Write even when git cannot protect the extension. */
    skipGitCheck?: boolean;
    /**
     * Extension folders to upgrade instead of the installed extensions (`--extension`), absolute or relative to
     * the project root. They may lie outside the project and are read without var/plugins.json.
     */
    extensions?: string[];
}

export interface UpgradeExtensionsResult {
    target: string;
    /** As given via `--min-version`; absent when the run leaves no codemod out. */
    minVersion?: string;
    write: boolean;
    skipGitCheck: boolean;
    optIns: string[];
    /**
     * The folders of a run via `--extension`, as the report repeats them: relative to the project root when they
     * lie inside it, else absolute. Empty for a run by name.
     */
    extensionPaths: string[];
    extensions: ExtensionUpgrade[];
    fatalDiagnostics: string[];
    exitCode: number;
}

interface EslintMessage {
    ruleId: string | null;
    fatal?: boolean;
    line?: number;
    column?: number;
    message: string;
    fix?: { range: [number, number]; text: string };
}

interface EslintFileResult {
    filePath: string;
    messages: EslintMessage[];
}

/**
 * Whether `git checkout` can undo a run: the extension has tracked files and no uncommitted changes.
 * An extension outside a work tree, or one the surrounding repository ignores, counts as untracked.
 */
function gitState(directory: string): 'clean' | 'dirty' | 'untracked' {
    // A third-party extension may ship its own .git whose config runs core.fsmonitor on every status.
    const git = (...args: string[]) =>
        spawnSync('git', ['-c', 'core.fsmonitor=false', ...args], { cwd: directory, encoding: 'utf8' });
    const tracked = git('ls-files', '--', '.');

    if (tracked.status !== 0 || tracked.stdout.trim() === '') {
        return 'untracked';
    }

    const status = git('status', '--porcelain', '--', '.');

    if (status.status !== 0) {
        return 'untracked';
    }

    return status.stdout.trim() === '' ? 'clean' : 'dirty';
}

function writeCodemodConfig(administrationRoot: string, codemods: EslintCodemod[]): string {
    const configDirectory = fs.mkdtempSync(path.join(os.tmpdir(), 'sw-admin-codemods-'));
    const configPath = path.join(configDirectory, 'eslint.config.mjs');
    const factoryUrl = pathToFileURL(path.join(administrationRoot, 'extension-tooling', 'codemods.mjs')).href;
    const rules = {
        scriptRules: codemods.filter((codemod) => codemod.scope !== 'template').flatMap(codemodRules),
        templateRules: codemods.filter((codemod) => codemod.scope !== 'script').flatMap(codemodRules),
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

const VITE_CONFIG_NAMES = ['js', 'mjs', 'cjs', 'ts', 'mts', 'cts'].map((extension) => `vite.config.${extension}`);

/** An extension's own Vite config sits next to its `src` folder, so the source folders alone would miss it. */
function viteConfigFiles(sourceDirectories: string[]): string[] {
    const administrationDirectories = [...new Set(sourceDirectories.map((directory) => path.dirname(directory)))];

    return administrationDirectories.flatMap((directory) =>
        VITE_CONFIG_NAMES.map((name) => path.join(directory, name)).filter((file) => fs.existsSync(file)),
    );
}

function runEslint(options: {
    administrationRoot: string;
    configPath: string;
    extensionRoot: string;
    sourceDirectories: string[];
    /** `--fix-dry-run` returns what `--fix` leaves over, without writing it. */
    fix?: '--fix' | '--fix-dry-run';
}): EslintFileResult[] | { error: string } {
    const eslintPath = path.join(options.administrationRoot, 'node_modules', 'eslint', 'bin', 'eslint.js');

    if (!fs.existsSync(eslintPath)) {
        return { error: `ESLint is not installed in the Administration (${eslintPath}). Run "npm ci" there first.` };
    }

    const run = spawnSync(
        process.execPath,
        [
            eslintPath,
            '--config',
            options.configPath,
            '--format',
            'json',
            '--no-warn-ignored',
            // A source folder with only snippets or styles must not abort the run for the other folders.
            '--no-error-on-unmatched-pattern',
            ...(options.fix ? [options.fix] : []),
            ...[...options.sourceDirectories, ...viteConfigFiles(options.sourceDirectories)].map(
                (entry) => path.relative(options.extensionRoot, entry) || '.',
            ),
        ],
        { cwd: options.extensionRoot, encoding: 'utf8', maxBuffer: 256 * 1024 * 1024 },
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

type CodemodTally = Pick<CodemodReport, 'changedSpots' | 'manual'>;

interface CodemodRunContext {
    administrationRoot: string;
    extensionRoot: string;
    sourceDirectories: string[];
    write: boolean;
}

interface CodemodRunResult {
    tallies: Map<string, CodemodTally>;
    warnings: string[];
    errors: string[];
}

function emptyRunResult(codemods: Codemod[]): CodemodRunResult {
    return {
        tallies: new Map(codemods.map((codemod) => [codemod.id, { changedSpots: [], manual: [] }])),
        warnings: [],
        errors: [],
    };
}

/** Whether a fix only writes a codemod comment above the spot. The rule reports such a spot again afterwards. */
function onlyAddsTodo({ range: [start, end], text }: NonNullable<EslintMessage['fix']>): boolean {
    return start === end && text.includes('TODO Codemod');
}

/**
 * Finds what a dry run leaves over in the files as they are, because `--fix-dry-run` returns positions in the fixed
 * code. Fixing keeps the order of the messages, so the first one with a rule and text belongs to the first match.
 */
function positionsBeforeFix(preview: EslintFileResult[]): (filePath: string, message: EslintMessage) => EslintMessage {
    const open = new Map<string, EslintMessage[]>();
    const keyOf = (filePath: string, { ruleId, message }: EslintMessage) => JSON.stringify([filePath, ruleId, message]);

    for (const { filePath, messages } of preview) {
        for (const message of messages.filter(({ fix }) => !fix || onlyAddsTodo(fix))) {
            const key = keyOf(filePath, message);

            open.set(key, [...(open.get(key) ?? []), message]);
        }
    }

    return (filePath, message) => {
        const before = open.get(keyOf(filePath, message))?.shift();

        return { ...message, line: before?.line, column: before?.column };
    };
}

function runEslintCodemods(context: CodemodRunContext, codemods: EslintCodemod[]): CodemodRunResult {
    const result = emptyRunResult(codemods);
    const codemodByRule = new Map(
        codemods.flatMap((codemod) => codemodRules(codemod).map(({ name }) => [name, codemod] as const)),
    );
    const configPath = writeCodemodConfig(context.administrationRoot, codemods);
    const relativeFile = (filePath: string) => toPosix(path.relative(context.extensionRoot, filePath));
    const tallyOf = (message: EslintMessage) => {
        const codemod = message.ruleId ? codemodByRule.get(message.ruleId) : undefined;

        return codemod ? result.tallies.get(codemod.id) : undefined;
    };
    const spotOf = (filePath: string, { line, column, message }: EslintMessage): CodemodSpot => ({
        file: relativeFile(filePath),
        line,
        column,
        message,
    });
    const lint = (fix?: '--fix' | '--fix-dry-run') =>
        runEslint({
            administrationRoot: context.administrationRoot,
            configPath,
            extensionRoot: context.extensionRoot,
            sourceDirectories: context.sourceDirectories,
            fix,
        });
    const failed = (error: string): CodemodRunResult => ({
        ...emptyRunResult(codemods),
        warnings: result.warnings,
        errors: [error],
    });

    try {
        const preview = lint();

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
                    tally.changedSpots.push(spotOf(file.filePath, message));
                }
            }
        }

        const hasChanges = [...result.tallies.values()].some((tally) => tally.changedSpots.length > 0);
        // What is left after fixing is exactly what needs a human.
        const remaining = hasChanges ? lint(context.write ? '--fix' : '--fix-dry-run') : preview;

        if ('error' in remaining) {
            return failed(remaining.error);
        }

        const onDisk = context.write ? (_filePath: string, message: EslintMessage) => message : positionsBeforeFix(preview);

        for (const file of remaining) {
            for (const message of file.messages) {
                const tally = tallyOf(message);

                if (tally && !message.fix) {
                    tally.manual.push(spotOf(file.filePath, onDisk(file.filePath, message)));
                }
            }
        }

        return result;
    } finally {
        fs.rmSync(path.dirname(configPath), { recursive: true, force: true });
    }
}

async function runSfcMigration(context: CodemodRunContext, codemod: SfcMigrationCodemod): Promise<CodemodRunResult> {
    const tally: CodemodTally = { changedSpots: [], manual: [] };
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
                tally.changedSpots.push({ file: componentFile, message: `Native setup SFC draft of ${component.name}.` });
            }

            if (component.outcome === 'partial') {
                tally.manual.push({
                    file: componentFile,
                    message: 'Converted with TODO(sfc-migration) comments that need a review.',
                });
            }

            // An override patches another component instead of defining one, and a directory nothing
            // registers is often no component at all, so only registered components are listed.
            if (
                component.outcome === 'skipped' &&
                component.registration !== 'override' &&
                component.registration !== 'unregistered'
            ) {
                tally.manual.push({
                    file: toPosix(path.relative(context.extensionRoot, component.dir)),
                    message: `${component.name} was not converted: ${component.reasons.join('; ')}`,
                });
            }
        }

        for (const registration of migration.inlineRegistrations) {
            if (registration.kind !== 'override') {
                tally.manual.push({
                    file: toPosix(path.relative(context.extensionRoot, registration.file)),
                    line: registration.line,
                    message: `${registration.name} was not converted (inline Component.${registration.kind}(...): ${registration.reason})`,
                });
            }
        }
    }

    return result;
}

/** The SFC migration runs last, so it converts what the ESLint codemods already rewrote. */
async function runCodemods(context: CodemodRunContext, codemods: Codemod[]): Promise<CodemodRunResult[]> {
    const eslint = codemods.filter((codemod): codemod is EslintCodemod => codemod.kind === 'eslint');
    const sfc = codemods.find((codemod): codemod is SfcMigrationCodemod => codemod.kind === 'sfc-migration');
    const results: CodemodRunResult[] = [];

    if (eslint.length > 0) {
        results.push(runEslintCodemods(context, eslint));
    }

    if (sfc) {
        results.push(await runSfcMigration(context, sfc));
    }

    return results;
}

function emptyUpgrade(project: Pick<ExtensionToolingProject, 'name' | 'basePath'>, skipped?: string): ExtensionUpgrade {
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

function filesOf(spots: CodemodSpot[]): string[] {
    return [...new Set(spots.map((spot) => spot.file))];
}

async function upgradeExtension(
    project: ExtensionToolingProject,
    options: {
        projectRoot: string;
        administrationRoot: string;
        codemods: Codemod[];
        optIns: string[];
        minVersion?: string;
        write: boolean;
    },
): Promise<ExtensionUpgrade> {
    const upgrade = emptyUpgrade(project);
    const codemods = options.codemods.filter(
        (codemod) => !codemod.skipExtensions?.some((name) => matchesProjectName(project, name)),
    );
    const isRequested = (codemod: Codemod) => !codemod.optIn || options.optIns.includes(codemod.id);
    const needsNewer = (codemod: Codemod) =>
        options.minVersion !== undefined && needsNewerVersion(codemod, options.minVersion);
    const isEnabled = (codemod: Codemod) => isRequested(codemod) && !needsNewer(codemod);
    const enabled = codemods.filter(isEnabled);
    // The rest only runs as a dry probe that the report points out; it must never fail the run.
    const leftOut = codemods.filter((codemod) => isRequested(codemod) && needsNewer(codemod));
    const notRequested = codemods.filter((codemod) => !isRequested(codemod));
    const context = {
        administrationRoot: options.administrationRoot,
        extensionRoot: path.join(options.projectRoot, project.basePath),
        sourceDirectories: project.targets.map((target) => path.join(options.projectRoot, target.sourcePath)),
    };
    const tallies = new Map<string, CodemodTally>();

    for (const applied of await runCodemods({ ...context, write: options.write }, enabled)) {
        applied.tallies.forEach((tally, id) => tallies.set(id, tally));
        upgrade.warnings.push(...applied.warnings);
        upgrade.errors.push(...applied.errors);
    }

    for (const probe of await runCodemods({ ...context, write: false }, leftOut)) {
        probe.tallies.forEach((tally, id) => tallies.set(id, tally));
        // Without them, the report would say that a codemod which crashed found nothing.
        upgrade.warnings.push(...probe.errors);
    }

    for (const probe of await runCodemods({ ...context, write: false }, notRequested)) {
        probe.tallies.forEach((tally, id) => tallies.set(id, { ...tally, manual: [] }));
    }

    upgrade.codemods = codemods.map((codemod) => {
        const { changedSpots, manual } = tallies.get(codemod.id) ?? { changedSpots: [], manual: [] };

        return {
            codemod,
            enabled: isEnabled(codemod),
            changes: changedSpots.length,
            files: filesOf(changedSpots).length,
            changedSpots,
            manual,
            tooNew: needsNewer(codemod) && changedSpots.length + manual.length > 0,
        };
    });
    upgrade.changedFiles = filesOf(
        upgrade.codemods.filter((report) => report.enabled).flatMap((report) => report.changedSpots),
    ).sort();

    return upgrade;
}

/**
 * The codemods only need the source, so an --only name that var/plugins.json does not list
 * (an inactive or uninstalled plugin) is looked up as a folder in custom/plugins, like admin:code-mods did.
 */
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

/** The folders named via --extension, resolved against the project root, or why they cannot be upgraded. */
function resolveExtensionRoots(
    projectRoot: string,
    administrationRoot: string,
    paths: string[],
): { roots: string[] } | { diagnostics: string[] } {
    const missing = paths.filter(
        (entry) => !fs.statSync(path.resolve(projectRoot, entry), { throwIfNoEntry: false })?.isDirectory(),
    );

    if (missing.length > 0) {
        return { diagnostics: missing.map((entry) => `--extension names no folder: ${entry}`) };
    }

    // The same folder given twice, or once through a symlink, is upgraded once, under the path given first.
    const byCanonicalPath = new Map<string, string>();

    for (const entry of paths) {
        const root = path.resolve(projectRoot, entry);
        const canonical = canonicalizePath(root);

        if (!byCanonicalPath.has(canonical)) {
            byCanonicalPath.set(canonical, root);
        }
    }

    const roots = [...byCanonicalPath.values()];
    // A shop root, or any folder around the Administration, is not one extension.
    const aroundAdministration = roots
        .filter((root) => isWithin(canonicalizePath(administrationRoot), canonicalizePath(root)))
        .map((root) => `--extension folder ${root} contains the Administration. Name the folder of one extension.`);
    const overlaps = roots.flatMap((outer) =>
        roots
            .filter((inner) => inner !== outer && isWithin(canonicalizePath(inner), canonicalizePath(outer)))
            .map((inner) => `--extension folders overlap: ${outer} contains ${inner}. Name each extension once.`),
    );
    const diagnostics = [...aroundAdministration, ...overlaps];

    return diagnostics.length > 0 ? { diagnostics } : { roots };
}

/** The extensions in the folders named via --extension; a folder without Administration sources is reported as skipped. */
function discoverNamedExtensions(
    projectRoot: string,
    administrationRoot: string,
    roots: string[],
): { projects: ExtensionToolingProject[]; skipped: ExtensionUpgrade[] } {
    const projects = discoverProjectsFromBundles(projectRoot, administrationRoot, roots.flatMap(extensionBundles), roots);
    const skipped = roots
        .filter((root) => !projects.some((project) => path.resolve(projectRoot, project.basePath) === root))
        .map((root) =>
            emptyUpgrade(
                { name: path.basename(root), basePath: relativePosix(projectRoot, root) },
                'no Administration sources found (no Resources/app/administration/src folder)',
            ),
        );

    return { projects, skipped };
}

export async function upgradeExtensions(options: UpgradeExtensionsOptions): Promise<UpgradeExtensionsResult> {
    const projectRoot = path.resolve(options.projectRoot);
    const administrationRoot = path.resolve(options.administrationRoot);
    const targets = availableTargets();
    const target = options.target ?? targets[targets.length - 1];
    const optIns = options.optIns ?? [];
    const write = options.write ?? false;
    const skipGitCheck = options.skipGitCheck ?? false;
    const codemods = selectCodemods(target, optIns);
    const minVersion = options.minVersion;

    if (minVersion !== undefined) {
        assertMinVersion(minVersion);
    }

    const explicitOnly = options.explicitOnly ?? [];
    const extensionPaths = options.extensions ?? [];
    const result: UpgradeExtensionsResult = {
        target,
        minVersion,
        write,
        skipGitCheck,
        optIns,
        extensionPaths: [],
        extensions: [],
        fatalDiagnostics: [],
        exitCode: 0,
    };
    let discovered: ExtensionToolingProject[];

    if (extensionPaths.length > 0) {
        const resolved = resolveExtensionRoots(projectRoot, administrationRoot, extensionPaths);

        if ('diagnostics' in resolved) {
            return { ...result, fatalDiagnostics: resolved.diagnostics, exitCode: 1 };
        }

        const named = discoverNamedExtensions(projectRoot, administrationRoot, resolved.roots);

        discovered = named.projects;
        result.extensions.push(...named.skipped);
        result.extensionPaths = resolved.roots.map((root) =>
            isWithin(root, projectRoot) ? relativePosix(projectRoot, root) : root,
        );
    } else {
        discovered = discoverUpgradeProjects(projectRoot, administrationRoot, options.only ?? []);
    }

    const selection = filterSelectedProjects(discovered, options.only ?? []);

    if (selection.fatalDiagnostic) {
        return { ...result, fatalDiagnostics: [selection.fatalDiagnostic], exitCode: 1 };
    }

    const runnable: ExtensionToolingProject[] = [];

    for (const project of selection.projects) {
        // A folder named via --extension is upgraded wherever it lies, vendor/ included.
        if (
            extensionPaths.length > 0 ||
            isUpgradable(project) ||
            explicitOnly.some((name) => matchesProjectName(project, name))
        ) {
            runnable.push(project);
        } else if (project.vendor) {
            result.extensions.push(emptyUpgrade(project, 'vendor-installed, name it via --only to include it'));
        }
    }

    if (write && !skipGitCheck) {
        const blocked = runnable.flatMap((project) => {
            const state = gitState(path.join(projectRoot, project.basePath));

            if (state === 'dirty') {
                return [
                    `${project.basePath} has uncommitted changes. ` +
                        'Commit or stash them first, so you can undo the codemods with git checkout . && git clean -f.',
                ];
            }

            if (state === 'untracked') {
                return [
                    `${project.basePath} is not tracked by git, so git checkout could not undo the codemods. ` +
                        'Commit it to git first, or pass --skip-git-check.',
                ];
            }

            return [];
        });

        if (blocked.length > 0) {
            return { ...result, fatalDiagnostics: [...blocked, 'Nothing was written.'], exitCode: 1 };
        }
    }

    for (const project of runnable) {
        result.extensions.push(
            await upgradeExtension(project, { projectRoot, administrationRoot, codemods, optIns, minVersion, write }),
        );
    }

    result.exitCode = result.extensions.some((extension) => extension.errors.length > 0) ? 1 : 0;

    return result;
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
            name: '--extension',
            value: 'required',
            valueName: '<path>',
            repeatable: true,
            description:
                'Upgrade the extension in this folder instead of the installed ones. ' +
                'It may lie outside the shop, and needs no shop at all. ' +
                'A relative path starts at the project root. Repeat it for more extensions.',
        },
        {
            name: '--target',
            value: 'required',
            valueName: '<major>',
            description: `Shopware major to prepare for, e.g. ${availableTargets().join(' or ')} (defaults to the newest).`,
        },
        {
            name: '--min-version',
            value: 'required',
            valueName: '<version>',
            description:
                'Lowest Shopware version the extension supports, e.g. 6.6.10.0. ' +
                'The run leaves out the codemods that need a newer one, and the report names them.',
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
                'Needs --only, --all or --extension outside an interactive terminal.',
        },
        {
            name: '--skip-git-check',
            description: 'Write even when git cannot undo the changes (untracked or uncommitted extensions).',
        },
        { name: '--list', description: 'List the available codemods per target and exit.' },
        {
            name: '--json',
            description:
                'Print the result, or the --list, as one JSON document instead of the report. ' +
                'Never opens the interactive picker, so --write needs --only, --all or --extension.',
        },
        {
            name: '--project-root',
            value: 'required',
            valueName: '<path>',
            description:
                'Shop root (defaults to the PROJECT_ROOT env). Optional with --extension, ' +
                'which then reads relative paths from the current directory.',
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
    let parsed;

    try {
        parsed = parseCli(argv, UPGRADE_COMMAND);
    } catch (error) {
        if (error instanceof CliUsageError) {
            console.error(`${error.message}\n\n${renderHelp(UPGRADE_COMMAND)}`);

            return 2;
        }

        throw error;
    }

    if (parsed.help) {
        console.log(renderHelp(UPGRADE_COMMAND));

        return 0;
    }

    const json = parsed.flags.has('--json');

    if (parsed.flags.has('--list')) {
        console.log(json ? JSON.stringify(codemodListJson(CODEMODS), null, 2) : renderCodemodList(CODEMODS));

        return 0;
    }

    const administrationRoot = path.resolve(parsed.values['--administration-root'] ?? path.resolve(__dirname, '../..'));
    const extensions = parsed.lists['--extension'] ?? [];
    const shopRoot = parsed.values['--project-root'] ?? process.env.PROJECT_ROOT;

    if (!shopRoot && extensions.length === 0) {
        console.error(
            `PROJECT_ROOT or --project-root is required, unless --extension names the extension.\n\n${renderHelp(UPGRADE_COMMAND)}`,
        );

        return 2;
    }

    // An extension outside any shop: its paths are relative to where the command was started.
    // npm runs the script in the Administration folder and keeps the folder it was started in as INIT_CWD.
    const projectRoot = shopRoot || process.env.INIT_CWD || process.cwd();
    const write = parsed.flags.has('--write');
    const all = parsed.flags.has('--all');

    if (extensions.length > 0 && (parsed.values['--only'] !== undefined || all)) {
        console.error(
            `--extension already names the extensions, so it cannot be combined with --only or --all.\n\n${renderHelp(UPGRADE_COMMAND)}`,
        );

        return 2;
    }

    // A separator-only --only such as "," normalizes to no names, which would select every extension.
    if (parsed.values['--only'] !== undefined && normalizeSelection(parsed.values['--only']).length === 0) {
        console.error(`--only needs at least one extension name.\n\n${renderHelp(UPGRADE_COMMAND)}`);

        return 2;
    }

    // The picker would write into the JSON on stdout, so a JSON run selects like a run without a terminal.
    if (
        write &&
        parsed.values['--only'] === undefined &&
        !all &&
        extensions.length === 0 &&
        (json || !isInteractiveTerminal())
    ) {
        console.error(
            `${json ? 'With --json' : 'Not an interactive terminal'}: ` +
                '--write needs --only=<name[,name]>, --all or --extension=<path>. ' +
                'Run without --write first to see what would change.',
        );

        return 2;
    }

    const selection = await resolveCliSelection({
        only: parsed.values['--only'],
        // Folders named via --extension are the whole selection, so the picker never opens. A JSON dry run without
        // a selection previews every writable extension, without the note a run without a terminal prints.
        all: all || extensions.length > 0 || json,
        candidates: () => {
            const resolvedRoot = path.resolve(projectRoot);

            return discoverProjects(resolvedRoot, administrationRoot, pluginsConfigPath(resolvedRoot)).filter(isUpgradable);
        },
        messages: {
            title: 'Select extensions to upgrade:',
            empty: 'No writable Administration extensions discovered.',
            fallback: 'Not an interactive terminal and no selection given — upgrading all writable extensions.',
        },
    });

    if (!selection) {
        return 0;
    }

    const optIns = normalizeSelection(parsed.values['--with']);
    const skipGitCheck = parsed.flags.has('--skip-git-check');
    let result: UpgradeExtensionsResult;

    try {
        result = await upgradeExtensions({
            projectRoot,
            administrationRoot,
            target: parsed.values['--target'],
            minVersion: parsed.values['--min-version'],
            only: selection.only,
            explicitOnly: selection.explicitOnly,
            optIns,
            write,
            skipGitCheck,
            extensions,
        });
    } catch (error) {
        if (error instanceof CodemodSelectionError) {
            console.error(error.message);

            return 2;
        }

        if (!json) {
            throw error;
        }

        // An unexpected error, such as a missing var/plugins.json, reaches a JSON reader like any other stopper.
        const targets = availableTargets();

        result = {
            target: parsed.values['--target'] ?? targets[targets.length - 1],
            minVersion: parsed.values['--min-version'],
            write,
            skipGitCheck,
            optIns,
            extensionPaths: [],
            extensions: [],
            fatalDiagnostics: [error instanceof Error ? error.message : String(error)],
            exitCode: 1,
        };
    }

    if (json) {
        console.log(JSON.stringify(upgradeReportJson(result, path.resolve(projectRoot)), null, 2));

        return result.exitCode;
    }

    // Without a shop there is no composer or bin/console command to suggest.
    const commands = shopRoot ? resolveToolingCommands(path.resolve(projectRoot), administrationRoot) : undefined;

    console.log(renderUpgradeReport(result, commands));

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
