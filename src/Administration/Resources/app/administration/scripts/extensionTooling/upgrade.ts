/**
 * @sw-package framework
 *
 * Upgrade runner for Administration extensions: applies the ESLint and SFC codemods
 * that prepare an extension for a Shopware major. Dry-run unless `--write` is set.
 */

import { execFile, spawnSync } from 'child_process';
import fs from 'fs';
import os from 'os';
import path from 'path';
import { pathToFileURL } from 'url';
import { promisify } from 'util';
import { globSync } from 'glob';
import colors from 'picocolors';
import { runMigration } from '../codemods/sfc-migration/run-sfc-migration';
import { runPool } from './check';
import { discoverProjects, discoverProjectsFromBundles } from './setup';
import {
    CliUsageError,
    filterSelectedProjects,
    isInteractiveTerminal,
    isUpgradable,
    matchesProjectName,
    normalizeSelection,
    parseCli,
    pluginsConfigPath,
    readBundleConfig,
    renderHelp,
    resolveCliSelection,
    resolveToolingCommands,
    toPosix,
} from './shared';
import type { BundleConfig, CommandSpec, ExtensionToolingProject, ToolingCommands } from './shared';

const execFileAsync = promisify(execFile);

export type CodemodScope = 'script' | 'template' | 'both';
type CodemodAction = 'fix' | 'todo';

interface BaseCodemod {
    id: string;
    title: string;
    target: string;
    optIn: boolean;
    action?: CodemodAction;
    group?: string;
    skipExtensions?: string[];
}

export interface EslintCodemod extends BaseCodemod {
    kind: 'eslint';
    rule: string;
    options?: Record<string, unknown>;
    scope: CodemodScope;
}

export interface SfcMigrationCodemod extends BaseCodemod {
    kind: 'sfc-migration';
}

export type Codemod = EslintCodemod | SfcMigrationCodemod;

export interface ManualSpot {
    file: string;
    line?: number;
    column?: number;
    message: string;
}

export interface CodemodReport {
    codemod: Codemod;
    enabled: boolean;
    changes: number;
    files: number;
    manual: ManualSpot[];
}

export interface ExtensionUpgrade {
    name: string;
    basePath: string;
    skipped?: string;
    codemods: CodemodReport[];
    changedFiles: string[];
    warnings: string[];
    errors: string[];
}

export interface UpgradeExtensionsOptions {
    projectRoot: string;
    administrationRoot: string;
    target?: string;
    only?: string[];
    explicitOnly?: string[];
    optIns?: string[];
    write?: boolean;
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

// --- Codemod registry ---

const MT_COMPONENTS = [
    'sw-button',
    'sw-alert',
    'sw-colorpicker',
    'sw-text-field',
    'sw-card',
    'sw-email-field',
    'sw-switch-field',
    'sw-textarea-field',
    'sw-datepicker',
    'sw-icon',
    'sw-url-field',
    'sw-select-field',
    'sw-checkbox-field',
    'sw-number-field',
    'sw-password-field',
];

const eslintCodemod = (
    id: string,
    title: string,
    target: string,
    rule: string,
    scope: CodemodScope,
    extra: Partial<Omit<EslintCodemod, 'kind' | 'id' | 'title' | 'target' | 'rule' | 'scope'>> = {},
): EslintCodemod => ({ kind: 'eslint', id, title, target, optIn: false, rule, scope, ...extra });

const todo68 = (
    id: string,
    title: string,
    group: string,
    rule: string,
    scope: CodemodScope = 'both',
    extra: Partial<EslintCodemod> = {},
): EslintCodemod => eslintCodemod(id, title, '6.8', rule, scope, { action: 'todo', group, ...extra });

export const CODEMODS: Codemod[] = [
    eslintCodemod(
        'compat-conditions',
        'Vue compat conditions',
        '6.6',
        'sw-deprecation-rules/no-compat-conditions',
        'script',
    ),
    eslintCodemod(
        'empty-listeners',
        'Empty listeners() methods',
        '6.6',
        'sw-deprecation-rules/no-empty-listeners',
        'script',
    ),
    eslintCodemod('explicit-emits', 'Explicit emits', '6.6', 'sw-core-rules/require-explicit-emits', 'script'),
    eslintCodemod(
        'mt-components',
        'sw-* components → mt-*',
        '6.7',
        'sw-deprecation-rules/no-deprecated-components',
        'template',
        {
            options: { fix: true, activatedComponents: MT_COMPONENTS },
        },
    ),
    eslintCodemod(
        'mt-component-usage',
        'Deprecated mt-* props and events',
        '6.7',
        'sw-deprecation-rules/no-deprecated-component-usage',
        'template',
    ),
    eslintCodemod(
        'mt-empty-state',
        'sw-empty-state → mt-empty-state',
        '6.7',
        'sw-deprecation-rules/no-sw-empty-state-usage',
        'template',
    ),
    eslintCodemod(
        'mt-components-6.8',
        'sw-loader & co. → mt-*',
        '6.8',
        'sw-deprecation-rules/no-deprecated-components-6-8',
        'template',
        {
            group: 'Components',
            options: { fix: true, activatedComponents: ['sw-loader', 'sw-skeleton-bar', 'sw-progress-bar'] },
        },
    ),
    eslintCodemod('mt-tabs', 'sw-tabs → mt-tabs', '6.8', 'sw-deprecation-rules/migrate-sw-tabs', 'template', {
        group: 'Components',
    }),
    todo68('sw-text-editor', 'sw-text-editor → mt-text-editor', 'Components', 'sw-deprecation-rules/no-sw-text-editor'),
    eslintCodemod(
        'removed-form-components',
        'Removed form components',
        '6.8',
        'sw-deprecation-rules/no-removed-form-components',
        'both',
        { group: 'Components' },
    ),
    eslintCodemod(
        'order-state-select-props',
        'sw-order-state-select-v2 props',
        '6.8',
        'sw-deprecation-rules/no-order-state-select-v2-styles',
        'template',
        { group: 'Components' },
    ),
    eslintCodemod(
        'sw-popover',
        'sw-popover resize-width',
        '6.8',
        'sw-deprecation-rules/no-sw-popover-resize-width',
        'template',
        { group: 'Components' },
    ),
    eslintCodemod(
        'twig-block-renames',
        'Renamed Twig blocks',
        '6.8',
        'sw-deprecation-rules/no-renamed-twig-blocks',
        'template',
        { group: 'Twig blocks' },
    ),
    todo68(
        'twig-block-removals',
        'Removed Twig blocks',
        'Twig blocks',
        'sw-deprecation-rules/no-removed-twig-blocks',
        'template',
    ),
    eslintCodemod(
        'filter-computeds',
        'dateFilter/assetFilter computeds',
        '6.8',
        'sw-deprecation-rules/no-removed-filter-computeds',
        'both',
        { group: 'Component members' },
    ),
    eslintCodemod(
        'order-list-helpers',
        'Order list delivery helpers',
        '6.8',
        'sw-deprecation-rules/no-order-list-delivery-helpers',
        'both',
        { group: 'Component members' },
    ),
    todo68(
        'order-detail-store',
        'Order detail loading/editing',
        'Component members',
        'sw-deprecation-rules/no-order-detail-loading-members',
    ),
    todo68(
        'order-promotion-toggle',
        'Automatic promotion toggle',
        'Component members',
        'sw-deprecation-rules/no-order-promotion-toggle',
    ),
    todo68(
        'order-unused-components',
        'Unused order components',
        'Component members',
        'sw-deprecation-rules/no-unused-order-components',
    ),
    todo68(
        'order-shipping-costs',
        'Shipping cost editing',
        'Component members',
        'sw-deprecation-rules/no-order-detail-shipping-costs',
    ),
    todo68('product-states', 'Product states → productType', 'Component members', 'sw-deprecation-rules/no-product-states'),
    todo68(
        'system-config-schema',
        'sw-system-config config/getConfig',
        'Component members',
        'sw-deprecation-rules/no-system-config-config',
    ),
    todo68(
        'product-advanced-mode',
        'Product detail advanced mode',
        'Component members',
        'sw-deprecation-rules/no-product-advanced-mode',
    ),
    todo68(
        'custom-field-set-loaders',
        'Custom-field set loaders',
        'Component members',
        'sw-deprecation-rules/no-custom-field-set-loaders',
        'script',
    ),
    todo68(
        'rule-condition-components',
        'Legacy rule condition components',
        'Component members',
        'sw-deprecation-rules/no-legacy-rule-conditions',
    ),
    todo68(
        'agentic-commerce-ui',
        'Agentic Commerce Admin UI',
        'Component members',
        'sw-deprecation-rules/no-agentic-commerce-ui',
        'both',
        { skipExtensions: ['SwagAgenticCommerce'] },
    ),
    todo68(
        'media-grid-deselect',
        'sw-media-grid outside click',
        'Component members',
        'sw-deprecation-rules/no-media-grid-outside-click',
    ),
    todo68(
        'settings-product-promotion-members',
        'Settings/product/promotion members',
        'Component members',
        'sw-deprecation-rules/no-removed-module-members',
    ),
    todo68(
        'flag-gated-behaviour',
        'Flag-gated behaviour',
        'Component members',
        'sw-deprecation-rules/no-flag-gated-behaviour',
        'script',
    ),
    todo68(
        'service-calls',
        'Removed service methods',
        'Global APIs',
        'sw-deprecation-rules/no-removed-service-methods',
        'script',
    ),
    todo68(
        'composition-api-private',
        'Private Composition API calls',
        'Global APIs',
        'sw-deprecation-rules/no-private-composition-api',
        'script',
    ),
    todo68('vuex-state', 'Vuex Shopware.State → Pinia', 'Global APIs', 'sw-deprecation-rules/no-vuex-state'),
    todo68('axios-v1', 'axios v1 CancelToken', 'Global APIs', 'sw-deprecation-rules/no-axios-cancel-token', 'script'),
    todo68('vite-8', 'Vite 8 config and CJS imports', 'Global APIs', 'sw-deprecation-rules/no-vite-8-pitfalls', 'script'),
    todo68(
        'worker-notification',
        'Shopware.WorkerNotification',
        'Global APIs',
        'sw-deprecation-rules/no-worker-notification',
        'script',
    ),
    todo68('mail-template-api', 'Mail template APIs', 'Global APIs', 'sw-deprecation-rules/no-removed-mail-template-api'),
    todo68(
        'cms-helpers',
        'CMS page override helpers',
        'Global APIs',
        'sw-deprecation-rules/no-removed-cms-helpers',
        'script',
    ),
    eslintCodemod(
        'module-snippets',
        'Module snippets property',
        '6.8',
        'sw-deprecation-rules/no-module-snippets-property',
        'script',
        { group: 'Global APIs' },
    ),
    eslintCodemod(
        'vite-8-glob',
        'Vite 8 glob patterns',
        '6.8',
        'sw-deprecation-rules/no-import-meta-glob-extglob',
        'script',
        { group: 'Global APIs' },
    ),
    eslintCodemod('tc-translation', '$tc → $t', '6.8', 'sw-core-rules/no-tc-translation', 'both', { group: 'Global APIs' }),
    eslintCodemod('asset-paths', '.png/.jpg images → .webp', '6.8', 'sw-deprecation-rules/no-removed-image-assets', 'both', {
        group: 'Assets and snippets',
    }),
    eslintCodemod('snippet-keys', 'Removed snippet keys', '6.8', 'sw-deprecation-rules/no-removed-snippet-keys', 'both', {
        group: 'Assets and snippets',
    }),
    { id: 'sfc-migration', title: 'Options API → SFC', target: '6.8', optIn: true, kind: 'sfc-migration' },
];

function compareVersions(left: string, right: string): number {
    const a = left.split('.').map(Number);
    const b = right.split('.').map(Number);
    for (let i = 0; i < Math.max(a.length, b.length); i += 1) {
        const diff = (a[i] ?? 0) - (b[i] ?? 0);
        if (diff !== 0) return diff;
    }
    return 0;
}

export const availableTargets = (codemods: Codemod[] = CODEMODS): string[] =>
    [...new Set(codemods.map((c) => c.target))].sort(compareVersions);

export class CodemodSelectionError extends Error {}

export function selectCodemods(target: string, optIns: string[], codemods: Codemod[] = CODEMODS): Codemod[] {
    const targets = availableTargets(codemods);
    const newest = targets[targets.length - 1];

    if (!/^\d+\.\d+$/.test(target)) {
        throw new CodemodSelectionError(`--target must be a Shopware major like "${newest}", got "${target}".`);
    }
    if (compareVersions(target, newest) > 0) {
        throw new CodemodSelectionError(
            `This Administration ships codemods up to ${newest}. Update Shopware to get the codemods for ${target}, then run this again.`,
        );
    }
    if (!targets.includes(target)) {
        throw new CodemodSelectionError(`There are no codemods for ${target}. Available targets: ${targets.join(', ')}.`);
    }

    const optInIds = codemods.filter((c) => c.optIn).map((c) => c.id);
    const unknown = optIns.filter((id) => !optInIds.includes(id));
    if (unknown.length > 0) {
        throw new CodemodSelectionError(
            `--with names unknown codemod(s): ${unknown.join(', ')}. Opt-in codemods: ${optInIds.join(', ')}.`,
        );
    }

    const tooNew = codemods.filter((c) => optIns.includes(c.id) && compareVersions(c.target, target) > 0);
    if (tooNew.length > 0) {
        throw new CodemodSelectionError(tooNew.map((c) => `--with=${c.id} needs --target=${c.target} or newer.`).join(' '));
    }

    return codemods.filter((c) => compareVersions(c.target, target) <= 0);
}

// --- Execution ---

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

interface CodemodTally {
    changes: number;
    files: Set<string>;
    manual: ManualSpot[];
}

interface CodemodRunResult {
    tallies: Map<string, CodemodTally>;
    warnings: string[];
    errors: string[];
}

const VITE_CONFIG_NAMES = [
    'js',
    'mjs',
    'cjs',
    'ts',
    'mts',
    'cts',
].map((ext) => `vite.config.${ext}`);

function gitState(directory: string): 'clean' | 'dirty' | 'untracked' {
    const git = (...args: string[]) =>
        spawnSync('git', ['-c', 'core.fsmonitor=false', ...args], { cwd: directory, encoding: 'utf8' });
    const tracked = git('ls-files', '--', '.');
    if (tracked.status !== 0 || tracked.stdout.trim() === '') return 'untracked';
    const status = git('status', '--porcelain', '--', '.');
    if (status.status !== 0) return 'untracked';
    return status.stdout.trim() === '' ? 'clean' : 'dirty';
}

function writeCodemodConfig(administrationRoot: string, codemods: EslintCodemod[]): string {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'sw-admin-codemods-'));
    const configPath = path.join(dir, 'eslint.config.mjs');
    const factoryUrl = pathToFileURL(path.join(administrationRoot, 'extension-tooling', 'codemods.mjs')).href;
    const entry = ({ rule, options }: EslintCodemod) => ({ rule, options });
    const rules = {
        scriptRules: codemods.filter((c) => c.scope !== 'template').map(entry),
        templateRules: codemods.filter((c) => c.scope !== 'script').map(entry),
    };
    fs.writeFileSync(
        configPath,
        `import { shopwareAdminCodemods } from ${JSON.stringify(factoryUrl)};\n\nexport default shopwareAdminCodemods(${JSON.stringify(rules)});\n`,
    );
    return configPath;
}

function viteConfigFiles(sourceDirectories: string[]): string[] {
    const adminDirs = [...new Set(sourceDirectories.map((d) => path.dirname(d)))];
    return adminDirs.flatMap((dir) => VITE_CONFIG_NAMES.map((n) => path.join(dir, n)).filter((f) => fs.existsSync(f)));
}

async function runEslint(options: {
    administrationRoot: string;
    configPath: string;
    extensionRoot: string;
    sourceDirectories: string[];
    fix: boolean;
}): Promise<EslintFileResult[] | { error: string }> {
    const eslintPath = path.join(options.administrationRoot, 'node_modules', 'eslint', 'bin', 'eslint.js');
    if (!fs.existsSync(eslintPath)) {
        return { error: `ESLint is not installed in the Administration (${eslintPath}). Run "npm ci" there first.` };
    }

    const args = [
        eslintPath,
        '--config',
        options.configPath,
        '--format',
        'json',
        '--no-warn-ignored',
        '--no-error-on-unmatched-pattern',
        ...(options.fix ? ['--fix'] : []),
        ...[...options.sourceDirectories, ...viteConfigFiles(options.sourceDirectories)].map(
            (entry) => path.relative(options.extensionRoot, entry) || '.',
        ),
    ];

    let stdout = '';
    let stderr = '';
    let status = 0;
    try {
        const res = await execFileAsync(process.execPath, args, {
            cwd: options.extensionRoot,
            encoding: 'utf8',
            maxBuffer: 256 * 1024 * 1024,
        });
        stdout = res.stdout;
        stderr = res.stderr;
    } catch (err) {
        const failure = err as NodeJS.ErrnoException & { stdout?: string; stderr?: string; code?: number | string };
        status = typeof failure.code === 'number' ? failure.code : 2;
        stdout = failure.stdout ?? '';
        stderr = failure.stderr ?? '';
        if (status !== 0 && status !== 1) {
            return { error: `ESLint failed: ${(stderr || stdout || failure.message).trim()}` };
        }
    }

    try {
        return JSON.parse(stdout) as EslintFileResult[];
    } catch {
        return { error: `ESLint returned unreadable output: ${(stderr || stdout).trim().slice(0, 500)}` };
    }
}

const emptyRunResult = (codemods: Codemod[]): CodemodRunResult => ({
    tallies: new Map(codemods.map((c) => [c.id, { changes: 0, files: new Set(), manual: [] }])),
    warnings: [],
    errors: [],
});

async function runEslintCodemods(
    ctx: { administrationRoot: string; extensionRoot: string; sourceDirectories: string[]; write: boolean },
    codemods: EslintCodemod[],
    configPath: string,
): Promise<CodemodRunResult> {
    const result = emptyRunResult(codemods);
    const byRule = new Map(codemods.map((c) => [c.rule, c]));
    const rel = (filePath: string) => toPosix(path.relative(ctx.extensionRoot, filePath));
    const tallyOf = (msg: EslintMessage) => {
        const cm = msg.ruleId ? byRule.get(msg.ruleId) : undefined;
        return cm ? result.tallies.get(cm.id) : undefined;
    };
    const lint = (fix: boolean) =>
        runEslint({
            administrationRoot: ctx.administrationRoot,
            configPath,
            extensionRoot: ctx.extensionRoot,
            sourceDirectories: ctx.sourceDirectories,
            fix,
        });

    const preview = await lint(false);
    if ('error' in preview) return { ...emptyRunResult(codemods), warnings: result.warnings, errors: [preview.error] };

    for (const file of preview) {
        for (const msg of file.messages) {
            if (msg.fatal) result.warnings.push(`Could not parse ${rel(file.filePath)}: ${msg.message}`);
            const tally = tallyOf(msg);
            if (tally && msg.fix) {
                tally.changes += 1;
                tally.files.add(rel(file.filePath));
            }
        }
    }

    const hasChanges = [...result.tallies.values()].some((t) => t.changes > 0);
    const remaining = ctx.write && hasChanges ? await lint(true) : preview;
    if ('error' in remaining) return { ...emptyRunResult(codemods), warnings: result.warnings, errors: [remaining.error] };

    for (const file of remaining) {
        for (const msg of file.messages) {
            const tally = tallyOf(msg);
            if (tally && !msg.fix) {
                tally.manual.push({ file: rel(file.filePath), line: msg.line, column: msg.column, message: msg.message });
            }
        }
    }
    return result;
}

async function runSfcMigration(
    ctx: { extensionRoot: string; sourceDirectories: string[]; write: boolean },
    codemod: SfcMigrationCodemod,
): Promise<CodemodRunResult> {
    const tally: CodemodTally = { changes: 0, files: new Set(), manual: [] };
    const result: CodemodRunResult = { tallies: new Map([[codemod.id, tally]]), warnings: [], errors: [] };

    for (const sourceDir of ctx.sourceDirectories) {
        const migration = await runMigration(sourceDir, { write: ctx.write });
        for (const component of migration.reports) {
            const file = toPosix(path.relative(ctx.extensionRoot, path.join(component.dir, `${component.name}.vue`)));
            if (component.outcome === 'error') {
                result.errors.push(`SFC migration of ${component.name} failed: ${component.reasons.join('; ')}`);
            }
            if (component.outcome === 'full' || component.outcome === 'partial') {
                tally.changes += 1;
                tally.files.add(file);
            }
            if (component.outcome === 'partial') {
                tally.manual.push({ file, message: 'Converted with TODO(sfc-migration) comments that need a review.' });
            }
        }
    }
    return result;
}

async function upgradeExtension(
    project: ExtensionToolingProject,
    options: {
        projectRoot: string;
        administrationRoot: string;
        codemods: Codemod[];
        optIns: string[];
        write: boolean;
        getConfigPath: (eslintCodemods: EslintCodemod[]) => string;
    },
): Promise<ExtensionUpgrade> {
    const codemods = options.codemods.filter((c) => !c.skipExtensions?.some((n) => matchesProjectName(project, n)));
    const isEnabled = (c: Codemod) => !c.optIn || options.optIns.includes(c.id);
    const enabled = codemods.filter(isEnabled);
    const probed = codemods.filter((c) => !isEnabled(c));
    const ctx = {
        administrationRoot: options.administrationRoot,
        extensionRoot: path.join(options.projectRoot, project.basePath),
        sourceDirectories: project.targets.map((t) => path.join(options.projectRoot, t.sourcePath)),
    };

    const runGroup = async (list: Codemod[], write: boolean): Promise<CodemodRunResult[]> => {
        const results: CodemodRunResult[] = [];
        const eslintList = list.filter((c): c is EslintCodemod => c.kind === 'eslint');
        const sfc = list.find((c): c is SfcMigrationCodemod => c.kind === 'sfc-migration');
        if (eslintList.length > 0) {
            results.push(await runEslintCodemods({ ...ctx, write }, eslintList, options.getConfigPath(eslintList)));
        }
        if (sfc) results.push(await runSfcMigration({ ...ctx, write }, sfc));
        return results;
    };

    const tallies = new Map<string, CodemodTally>();
    const warnings: string[] = [];
    const errors: string[] = [];
    for (const applied of await runGroup(enabled, options.write)) {
        applied.tallies.forEach((t, id) => tallies.set(id, t));
        warnings.push(...applied.warnings);
        errors.push(...applied.errors);
    }
    for (const probe of await runGroup(probed, false)) {
        probe.tallies.forEach((t, id) => tallies.set(id, { ...t, manual: [] }));
    }

    return {
        name: project.name,
        basePath: project.basePath,
        codemods: codemods.map((codemod) => {
            const t = tallies.get(codemod.id);
            return {
                codemod,
                enabled: isEnabled(codemod),
                changes: t?.changes ?? 0,
                files: t?.files.size ?? 0,
                manual: t?.manual ?? [],
            };
        }),
        changedFiles: [...new Set(enabled.flatMap((c) => [...(tallies.get(c.id)?.files ?? [])]))].sort(),
        warnings,
        errors,
    };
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

export async function upgradeExtensions(options: UpgradeExtensionsOptions): Promise<UpgradeExtensionsResult> {
    const projectRoot = path.resolve(options.projectRoot);
    const administrationRoot = path.resolve(options.administrationRoot);
    const targets = availableTargets();
    const target = options.target ?? targets[targets.length - 1];
    const optIns = options.optIns ?? [];
    const write = options.write ?? false;
    const skipGitCheck = options.skipGitCheck ?? false;
    const codemods = selectCodemods(target, optIns);
    const explicitOnly = options.explicitOnly ?? [];
    const only = options.only ?? [];

    const base: UpgradeExtensionsResult = {
        target,
        write,
        skipGitCheck,
        optIns,
        extensions: [],
        fatalDiagnostics: [],
        exitCode: 0,
    };

    const configPath = pluginsConfigPath(projectRoot);
    const listed = only.length > 0 && !fs.existsSync(configPath) ? [] : readBundleConfig(configPath);
    const listedProjects = discoverProjectsFromBundles(projectRoot, administrationRoot, listed);
    const unlisted = only.filter((name) => !listedProjects.some((p) => matchesProjectName(p, name)));
    const discovered = [
        ...listedProjects,
        ...discoverProjectsFromBundles(projectRoot, administrationRoot, customPluginBundles(projectRoot, unlisted)),
    ];

    const selection = filterSelectedProjects(discovered, only);
    if (selection.fatalDiagnostic) return { ...base, fatalDiagnostics: [selection.fatalDiagnostic], exitCode: 1 };

    const runnable: ExtensionToolingProject[] = [];
    const skipped: ExtensionUpgrade[] = [];
    for (const project of selection.projects) {
        if (isUpgradable(project) || explicitOnly.some((n) => matchesProjectName(project, n))) {
            runnable.push(project);
        } else if (project.vendor) {
            skipped.push({
                name: project.name,
                basePath: project.basePath,
                skipped: 'vendor-installed, name it via --only to include it',
                codemods: [],
                changedFiles: [],
                warnings: [],
                errors: [],
            });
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
        if (blocked.length > 0) return { ...base, fatalDiagnostics: [...blocked, 'Nothing was written.'], exitCode: 1 };
    }

    // Reuse one generated ESLint config per rule list across extensions.
    const configCache = new Map<string, string>();
    const getConfigPath = (list: EslintCodemod[]): string => {
        const key = list.map((c) => c.id).join(',');
        let file = configCache.get(key);
        if (!file) {
            file = writeCodemodConfig(administrationRoot, list);
            configCache.set(key, file);
        }
        return file;
    };

    try {
        const concurrency = Math.max(1, Math.min(4, os.cpus().length - 1));
        const upgraded = await runPool(
            runnable.map(
                (project) => () =>
                    upgradeExtension(project, { projectRoot, administrationRoot, codemods, optIns, write, getConfigPath }),
            ),
            concurrency,
        );
        const extensions = [...skipped, ...upgraded];
        return { ...base, extensions, exitCode: extensions.some((e) => e.errors.length > 0) ? 1 : 0 };
    } finally {
        for (const file of configCache.values()) fs.rmSync(path.dirname(file), { recursive: true, force: true });
    }
}

// --- Report rendering ---

const TITLE_WIDTH = 36;
const plural = (count: number, singular: string, pluralForm = `${singular}s`): string =>
    `${count} ${count === 1 ? singular : pluralForm}`;

export function renderUpgradeReport(result: UpgradeExtensionsResult, commands: ToolingCommands): string {
    const lines = [
        colors.dim(`Administration codemods · target ${result.target} · ${result.write ? 'writing' : 'dry run'}`),
        '',
    ];

    if (result.fatalDiagnostics.length > 0) {
        lines.push(...result.fatalDiagnostics.map((d) => colors.red(`✖ ${d}`)));
        return lines.join('\n');
    }

    const upgraded = result.extensions.filter((e) => !e.skipped);
    if (result.extensions.length === 0) {
        lines.push('No writable Administration extensions discovered.');
        return lines.join('\n');
    }

    for (const extension of result.extensions) {
        lines.push(`${colors.bold(extension.name)}  ${colors.dim(extension.basePath)}`);
        if (extension.skipped) {
            lines.push(colors.dim(`  skipped: ${extension.skipped}`), '');
            continue;
        }

        const isEmpty = (r: CodemodReport) => r.enabled && r.changes === 0 && r.manual.length === 0;
        const empty = extension.codemods.filter(isEmpty);
        for (const report of extension.codemods.filter((r) => !isEmpty(r))) {
            const { codemod, changes, files, manual } = report;
            const title = codemod.title.padEnd(TITLE_WIDTH, ' ');
            if (!report.enabled) {
                const detail =
                    changes > 0
                        ? `${plural(changes, 'component')} can be converted, add --with=${codemod.id}`
                        : 'opt-in, nothing to convert';
                lines.push(`  ${colors.dim('○')} ${title}${colors.dim(detail)}`);
                continue;
            }
            let detail = '';
            if (codemod.kind === 'sfc-migration') {
                detail = result.write
                    ? `${plural(changes, '.vue draft')} written, originals still registered`
                    : `${plural(changes, 'component')} can be converted`;
            } else if (codemod.action === 'todo') {
                if (changes > 0) {
                    detail = result.write
                        ? `${plural(changes, 'TODO')} written`
                        : plural(changes, 'spot gets a TODO', 'spots get a TODO');
                }
            } else if (changes > 0) {
                detail = `${plural(changes, 'change')} in ${plural(files, 'file')}`;
            }
            const manualNote = manual.length > 0 ? `${plural(manual.length, 'spot needs', 'spots need')} manual work` : '';
            const parts = [detail, manualNote].filter(Boolean).join(', ');
            lines.push(
                manual.length > 0 ? `  ${colors.yellow('!')} ${title}${parts}` : `  ${colors.green('✔')} ${title}${parts}`,
            );
        }

        if (empty.length > 0) {
            const label = empty.length === extension.codemods.length ? 'codemods' : 'more codemods';
            lines.push(`  ${colors.dim('·')} ${colors.dim(`${empty.length} ${label} found nothing to change`)}`);
        }

        const manual = extension.codemods.filter((r) => r.enabled).flatMap((r) => r.manual);
        if (manual.length > 0) {
            lines.push('', colors.yellow('  Needs manual work:'));
            for (const spot of manual) {
                const loc = spot.line === undefined ? spot.file : `${spot.file}:${spot.line}:${spot.column ?? 1}`;
                lines.push(`    ${colors.dim(loc)}  ${spot.message}`);
            }
        }
        for (const w of extension.warnings) lines.push(colors.yellow(`  ! ${w}`));
        for (const e of extension.errors) lines.push(colors.red(`  ✖ ${e}`));
        lines.push('');
    }

    const applied = upgraded.flatMap((e) => e.codemods.filter((r) => r.enabled));
    const changes = applied.reduce((sum, r) => sum + r.changes, 0);
    const files = upgraded.reduce((sum, e) => sum + e.changedFiles.length, 0);
    const manual = applied.reduce((sum, r) => sum + r.manual.length, 0);
    const names = upgraded.map((e) => e.name);

    if (changes === 0) {
        lines.push(
            colors.cyan(
                manual > 0
                    ? `Nothing to rewrite automatically for ${result.target}. Fix the spots above by hand.`
                    : `Nothing to change for ${result.target}.`,
            ),
        );
        return lines.join('\n');
    }

    if (!result.write) {
        const args = [
            `--only=${names.join(',')}`,
            `--target=${result.target}`,
            ...(result.optIns.length > 0 ? [`--with=${result.optIns.join(',')}`] : []),
            '--write',
        ].join(' ');
        lines.push(colors.cyan('Dry run, nothing was written.'), colors.dim(`Apply with: ${commands.upgrade} -- ${args}`));
        return lines.join('\n');
    }

    const wroteDrafts = applied.some((r) => r.codemod.kind === 'sfc-migration' && r.changes > 0);
    lines.push(
        colors.cyan(`Wrote ${plural(changes, 'change')} in ${plural(files, 'file')}.`),
        colors.dim(
            wroteDrafts
                ? 'Review them with: git diff, and git status for the new .vue drafts'
                : 'Review them with: git diff',
        ),
    );
    if (!result.skipGitCheck) {
        lines.push(colors.dim('In each extension folder, undo them with: git checkout . && git clean -f'));
    }
    lines.push(colors.dim(`Next: ${commands.check} -- --only=${names.join(',')}`));
    return lines.join('\n');
}

export function renderCodemodList(codemods: Codemod[]): string {
    const lines: string[] = [];
    const row = (c: Codemod, indent: string) =>
        `${indent}${c.title.padEnd(TITLE_WIDTH + 1 - indent.length, ' ')} ${colors.dim(c.optIn ? `opt-in, --with=${c.id}` : c.id)}`;

    for (const target of availableTargets(codemods)) {
        const ofTarget = codemods.filter((c) => c.target === target);
        const groups = [...new Set(ofTarget.map((c) => c.group).filter((g): g is string => g !== undefined))];
        lines.push(colors.bold(`Shopware ${target}`));
        for (const group of groups) {
            lines.push(`  ${group}`, ...ofTarget.filter((c) => c.group === group).map((c) => row(c, '    ')));
        }
        lines.push(...ofTarget.filter((c) => c.group === undefined).map((c) => row(c, '  ')), '');
    }

    lines.push(colors.dim('A run for a target also applies the codemods of every earlier target.'));
    return lines.join('\n');
}

// --- CLI entrypoint ---

const UPGRADE_COMMAND: CommandSpec = {
    command: 'admin:upgrade-extensions',
    description:
        'Apply the codemods that prepare Administration extensions for a Shopware major. Dry run unless --write is set.',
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
            description: `Also run opt-in codemods: ${CODEMODS.filter((c) => c.optIn)
                .map((c) => c.id)
                .join(', ')}.`,
        },
        {
            name: '--write',
            description:
                'Write the changes. Refuses extensions that are not committed to git. Needs --only or --all outside an interactive terminal.',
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
    if (parsed.flags.has('--list')) {
        console.log(renderCodemodList(CODEMODS));
        return 0;
    }

    const administrationRoot = path.resolve(parsed.values['--administration-root'] ?? path.resolve(__dirname, '../..'));
    const projectRoot = parsed.values['--project-root'] ?? process.env.PROJECT_ROOT;
    if (!projectRoot) {
        console.error(`PROJECT_ROOT or --project-root is required.\n\n${renderHelp(UPGRADE_COMMAND)}`);
        return 2;
    }

    const write = parsed.flags.has('--write');
    const all = parsed.flags.has('--all');
    if (parsed.values['--only'] !== undefined && normalizeSelection(parsed.values['--only']).length === 0) {
        console.error(`--only needs at least one extension name.\n\n${renderHelp(UPGRADE_COMMAND)}`);
        return 2;
    }
    if (write && parsed.values['--only'] === undefined && !all && !isInteractiveTerminal()) {
        console.error(
            'Not an interactive terminal: --write needs --only=<name[,name]> or --all. Run without --write first to see what would change.',
        );
        return 2;
    }

    const selection = await resolveCliSelection({
        only: parsed.values['--only'],
        all,
        candidates: () =>
            discoverProjects(
                path.resolve(projectRoot),
                administrationRoot,
                pluginsConfigPath(path.resolve(projectRoot)),
            ).filter(isUpgradable),
        messages: {
            title: 'Select extensions to upgrade:',
            empty: 'No writable Administration extensions discovered.',
            fallback: 'Not an interactive terminal and no selection given — upgrading all writable extensions.',
        },
    });
    if (!selection) return 0;

    try {
        const result = await upgradeExtensions({
            projectRoot,
            administrationRoot,
            target: parsed.values['--target'],
            only: selection.only,
            explicitOnly: selection.explicitOnly,
            optIns: normalizeSelection(parsed.values['--with']),
            write,
            skipGitCheck: parsed.flags.has('--skip-git-check'),
        });
        console.log(renderUpgradeReport(result, resolveToolingCommands(path.resolve(projectRoot), administrationRoot)));
        return result.exitCode;
    } catch (error) {
        if (error instanceof CodemodSelectionError) {
            console.error(error.message);
            return 2;
        }
        throw error;
    }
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
