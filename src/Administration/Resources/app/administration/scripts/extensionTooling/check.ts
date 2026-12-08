/**
 * @sw-package framework
 *
 * Check runner for Administration extensions: runs setup first, probes each extension's
 * TypeScript and ESLint configs, executes vue-tsc (runtime + specs) and ESLint in parallel,
 * applies per-plugin baselines, and renders the report.
 */

import fs from 'fs';
import os from 'os';
import path from 'path';
import {
    buildBaseline,
    canHoldBaseline,
    countEslintFindings,
    countSpecFiles,
    countTypeCheckableFiles,
    countTypeScriptFindings,
    deduplicateByMaximumMultiplicity,
    diffEslint,
    diffTypeScript,
    findFirstSourceFile,
    joinProgramOutputs,
    listSpecFiles,
    listTypeCheckableFiles,
    parseEslintFindings,
    parseTypeScriptFindings,
    readBaseline,
    writeBaselineFile,
} from './baseline';
import type { BaselineEslintEntry, BaselineSplit, BaselineTsEntry, EslintFinding, TypeScriptFinding } from './baseline';
import { PROCESS_TIMEOUT_MS, probeEslintMode, probeTsMode, runCommand } from './probes';
import { renderCheckReport } from './report';
import { discoverProjects, setupExtensionTooling } from './setup';
import type { SetupExtensionToolingResult } from './setup';
import {
    CliUsageError,
    DEFAULT_TOOLING_COMMANDS,
    SHIM_DIR_NAME,
    canonicalizePath,
    collectSkippedTargets,
    filterSelectedProjects,
    firstDrift,
    matchesProjectName,
    normalizeSelection,
    parseCli,
    pluginsConfigPath,
    readEslintMajorVersion,
    relativePosix,
    relativizeToolOutput,
    renderHelp,
    resolveCliSelection,
    resolveToolingCommands,
    toPosix,
    wrapText,
} from './shared';
import type {
    AdministrationTarget,
    CommandSpec,
    ExtensionToolingProject,
    OwnedConfig,
    SetupWarning,
    SkippedTarget,
    ToolingCommands,
} from './shared';

export type ToolStatus = 'passed' | 'failed' | 'unmanaged' | 'no-files' | 'blocked' | 'tooling-error';
export type Limiter = <T>(job: () => Promise<T>) => Promise<T>;
export type { SkippedTarget };

export interface ToolRunResult {
    status: ToolStatus;
    output: string;
    durationMs: number;
    findings: number;
    newFindings?: number;
    baselinedFindings?: number;
    staleBaseline?: number;
    newFindingRefs?: Array<{ file: string; code: string }>;
    baselinedFindingRefs?: Array<{ file: string; code: string }>;
    typeScriptFindings?: TypeScriptFinding[];
    eslintFindings?: EslintFinding[];
    parseMismatch?: boolean;
    surfaceDiagnostics?: number;
}

export interface AdministrationTargetCoverage {
    target: AdministrationTarget;
    runtimeConfig: string;
    specConfig: string;
    eslintConfig: string;
}

export interface ExtensionCheckResult {
    project: ExtensionToolingProject;
    tsResolution: OwnedConfig | null;
    eslintResolution: OwnedConfig | null;
    typescript: ToolRunResult;
    typescriptSpecs: ToolRunResult;
    eslint: ToolRunResult;
    commands: { typescript?: string[]; typescriptSpecs?: string[]; eslint?: string[] };
    coverage: AdministrationTargetCoverage[];
    skippedTargets?: SkippedTarget[];
}

export interface CheckExtensionsOptions {
    projectRoot: string;
    administrationRoot: string;
    only?: string | string[];
    strictVendor?: boolean;
    maxWorkers?: number;
    fix?: boolean;
    explicitOnly?: string[];
    updateBaseline?: boolean;
    failOnSkipped?: boolean;
}

export interface CheckExtensionsResult {
    results: ExtensionCheckResult[];
    fatalDiagnostics: string[];
    warnings: string[];
    baselineUpdates: string[];
    exitCode: number;
}

interface TargetProgramGroup {
    configPath: string;
    targets: AdministrationTarget[];
}

export const isUnmanagedConfig = (config: OwnedConfig | null): boolean => config !== null && !config.composes;
export { collectSkippedTargets };

// --- Concurrency & argument helpers ---

export async function runPool<T>(jobs: Array<() => Promise<T>>, limit: number): Promise<T[]> {
    const results = new Array<T>(jobs.length);
    const errors: unknown[] = [];
    let next = 0;
    async function worker(): Promise<void> {
        while (errors.length === 0 && next < jobs.length) {
            const idx = next;
            next += 1;
            try {
                results[idx] = await jobs[idx]();
            } catch (error) {
                errors.push(error);
            }
        }
    }
    await Promise.allSettled(Array.from({ length: Math.max(1, Math.min(limit, jobs.length)) }, () => worker()));
    if (errors.length > 0) throw errors[0];
    return results;
}

export function createLimiter(capacity: number): Limiter {
    const limit = Math.max(1, capacity);
    let active = 0;
    const waiting: Array<() => void> = [];

    return async <T>(job: () => Promise<T>): Promise<T> => {
        if (active < limit) active += 1;
        else await new Promise<void>((resolve) => waiting.push(resolve));
        try {
            return await job();
        } finally {
            const next = waiting.shift();
            if (next) next();
            else active -= 1;
        }
    };
}

const formatCommand = (cwd: string, args: string[]): string => {
    const q = (v: string) => (/\s/.test(v) ? JSON.stringify(v) : v);
    return `cd ${q(cwd)} && ${q(process.execPath)} ${args.map(q).join(' ')}`;
};

function groupTargetsByConfig(
    projectRoot: string,
    targets: AdministrationTarget[],
    configOf: (target: AdministrationTarget) => string,
): TargetProgramGroup[] {
    const groups = new Map<string, TargetProgramGroup>();
    for (const target of targets) {
        const key = canonicalizePath(path.resolve(projectRoot, configOf(target)));
        const group = groups.get(key) ?? { configPath: key, targets: [] };
        group.targets.push(target);
        groups.set(key, group);
    }
    return [...groups.values()].sort((a, b) => a.configPath.localeCompare(b.configPath));
}

export const checkTsconfigPath = (target: AdministrationTarget): string =>
    target.tsconfig?.composes ? target.tsconfig.path : path.posix.join(target.adminFolder, SHIM_DIR_NAME, 'tsconfig.json');

export const specTsconfigPath = (target: AdministrationTarget): string => {
    const parent = target.tsconfig?.composes ? path.posix.dirname(target.tsconfig.path) : target.adminFolder;
    return path.posix.join(parent, SHIM_DIR_NAME, 'tsconfig.specs.json');
};

export const buildVueTscArguments = (vueTscPath: string, tsconfigPath: string): string[] => [
    vueTscPath,
    '--noEmit',
    '--project',
    tsconfigPath,
];

export const buildEslintArguments = (
    eslintPath: string,
    baseArguments: string[],
    sourcePaths: string[],
    fix: boolean,
): string[] => [
    eslintPath,
    ...baseArguments,
    '--no-error-on-unmatched-pattern',
    ...(fix ? ['--fix'] : []),
    ...sourcePaths,
];

export function appendFixHint(
    output: string,
    extensionName: string,
    commands: ToolingCommands = DEFAULT_TOOLING_COMMANDS,
): string {
    if (!output.includes('potentially fixable with the `--fix` option')) return output;
    return `${output}\n  → auto-fixable: ${commands.check} -- --only=${extensionName} --fix`;
}

function applyBaseline<F>(
    runStatus: number,
    totalFindings: number,
    split: BaselineSplit<F>,
    refOf: (finding: F) => { file: string; code: string },
): Pick<
    ToolRunResult,
    'status' | 'findings' | 'newFindings' | 'baselinedFindings' | 'staleBaseline' | 'newFindingRefs' | 'baselinedFindingRefs'
> {
    const newFindings = split.newFindings.length;
    const status: ToolStatus =
        runStatus === 0 ? 'passed' : newFindings > 0 || split.parseMismatch || totalFindings === 0 ? 'failed' : 'passed';
    return {
        status,
        findings: totalFindings,
        newFindings,
        baselinedFindings: split.baselinedFindings.length,
        staleBaseline: split.staleCount,
        newFindingRefs: split.newFindings.map(refOf),
        baselinedFindingRefs: split.baselinedFindings.map(refOf),
    };
}

// --- TypeScript & ESLint execution ---

async function verifyVueTscCoverage(
    vueTscPath: string,
    group: TargetProgramGroup,
    projectRoot: string,
    expectedFiles: (target: AdministrationTarget) => string[],
): Promise<{ error?: string; command: string }> {
    const args = [
        vueTscPath,
        '--showConfig',
        '--project',
        group.configPath,
    ];
    const command = formatCommand(projectRoot, args);
    const resolved = await runCommand(process.execPath, args, projectRoot);
    if (resolved.status !== 0) {
        return { error: resolved.output || `vue-tsc --showConfig exited with status ${resolved.status}.`, command };
    }

    let files: string[];
    try {
        const config = JSON.parse(resolved.stdout) as { files?: string[] };
        files = (config.files ?? []).map((f) => canonicalizePath(path.resolve(path.dirname(group.configPath), f)));
    } catch {
        return { error: 'vue-tsc --showConfig returned invalid JSON.', command };
    }

    const covered = new Set(files);
    const missing = group.targets.flatMap((t) => expectedFiles(t).filter((f) => !covered.has(f)));
    if (missing.length > 0) {
        const sample = missing
            .slice(0, 3)
            .map((f) => relativePosix(projectRoot, f))
            .join(', ');
        return {
            error: `${relativePosix(projectRoot, group.configPath)} does not cover ${missing.length} discovered file(s): ${sample}${missing.length > 3 ? ', …' : ''}`,
            command,
        };
    }

    return { command };
}

async function runTypeScriptStream(params: {
    entitySchemaAvailable: boolean;
    streamTargets: AdministrationTarget[];
    unmanagedTargets: AdministrationTarget[];
    unmanagedOutput: string;
    vueTscPath: string;
    projectRoot: string;
    basePath: string;
    configOf: (target: AdministrationTarget) => string;
    baselineEntries: BaselineTsEntry[];
    expectedFiles: (target: AdministrationTarget) => string[];
    limit: Limiter;
}): Promise<{ result: ToolRunResult; commands?: string[] }> {
    const {
        entitySchemaAvailable,
        streamTargets,
        unmanagedTargets,
        unmanagedOutput,
        vueTscPath,
        projectRoot,
        basePath,
        configOf,
        baselineEntries,
        expectedFiles,
        limit,
    } = params;

    if (!entitySchemaAvailable) return { result: { status: 'blocked', output: '', durationMs: 0, findings: 0 } };
    if (streamTargets.length === 0 && unmanagedTargets.length > 0) {
        return { result: { status: 'unmanaged', output: unmanagedOutput, durationMs: 0, findings: 0 } };
    }
    if (streamTargets.length === 0) return { result: { status: 'no-files', output: '', durationMs: 0, findings: 0 } };
    if (!fs.existsSync(vueTscPath)) {
        return { result: { status: 'tooling-error', output: 'vue-tsc is not installed.', durationMs: 0, findings: 0 } };
    }

    const groups = groupTargetsByConfig(projectRoot, streamTargets, configOf);
    const startedAt = Date.now();
    const coverage = await Promise.all(
        groups.map((group) => limit(() => verifyVueTscCoverage(vueTscPath, group, projectRoot, expectedFiles))),
    );
    const coverageErrors = coverage.flatMap((c) => (c.error ? [c.error] : []));
    if (coverageErrors.length > 0) {
        return {
            result: {
                status: 'tooling-error',
                output: coverageErrors.join('\n'),
                durationMs: Date.now() - startedAt,
                findings: 0,
            },
            commands: coverage.map((c) => c.command),
        };
    }

    const runs = await Promise.all(
        groups.map((group) =>
            limit(async () => {
                const args = buildVueTscArguments(vueTscPath, group.configPath);
                const command = formatCommand(projectRoot, args);
                const run = await runCommand(process.execPath, args, projectRoot);
                const output = relativizeToolOutput(run.output, projectRoot);
                const findings = countTypeScriptFindings(output);

                if (run.timedOut) {
                    return {
                        command,
                        result: {
                            status: 'tooling-error' as const,
                            output: `vue-tsc timed out after ${PROCESS_TIMEOUT_MS / 1000}s.\n${output}`,
                            durationMs: run.durationMs,
                            findings,
                        },
                    };
                }
                if (run.status !== 0 && findings === 0) {
                    const detail = output.trim();
                    return {
                        command,
                        result: {
                            status: 'tooling-error' as const,
                            output:
                                detail === ''
                                    ? `vue-tsc exited with status ${run.status} and no output.`
                                    : `vue-tsc exited with status ${run.status} without a parseable diagnostic:\n${detail}`,
                            durationMs: run.durationMs,
                            findings: 0,
                        },
                    };
                }

                const parsed = parseTypeScriptFindings(output);
                return {
                    command,
                    result: {
                        status: (findings > 0 ? 'failed' : 'passed') as ToolStatus,
                        findings,
                        output,
                        durationMs: run.durationMs,
                        typeScriptFindings: parsed,
                        parseMismatch: parsed.length !== findings,
                    },
                };
            }),
        ),
    );

    const outputs = runs.map((r) => r.result.output).filter((o) => o.trim() !== '');
    const findings = deduplicateByMaximumMultiplicity(
        runs.map((r) => r.result.typeScriptFindings ?? []),
        (f) => `${f.file}\u0000${f.code}\u0000${f.message}`,
    );
    const parseMismatch = runs.some((r) => r.result.parseMismatch === true);
    const durationMs = Date.now() - startedAt;
    const commands = runs.map((r) => r.command);

    if (runs.some((r) => r.result.status === 'tooling-error')) {
        return {
            result: {
                status: 'tooling-error',
                output: joinProgramOutputs(outputs),
                durationMs,
                findings: findings.length,
                typeScriptFindings: findings,
                parseMismatch,
            },
            commands,
        };
    }

    const isInRoot = (f: TypeScriptFinding) => toPosix(f.file).startsWith(`${basePath}/`);
    const surfaceFindings = findings.filter((f) => !isInRoot(f));
    const inRootFindings = findings.filter(isInRoot);
    const split = diffTypeScript(
        inRootFindings,
        baselineEntries,
        basePath,
        parseMismatch ? inRootFindings.length + 1 : inRootFindings.length,
    );
    let status: ToolStatus =
        surfaceFindings.length > 0 || split.newFindings.length > 0 || split.parseMismatch ? 'failed' : 'passed';
    if (unmanagedTargets.length > 0 && status === 'passed') status = 'unmanaged';

    const surfaceHeader =
        surfaceFindings.length > 0
            ? wrapText(
                  `The shared Administration type surface emitted ${surfaceFindings.length} diagnostic(s) outside ` +
                      `${basePath} (${[...new Set(surfaceFindings.map((f) => f.file))].slice(0, 3).join(', ')}${surfaceFindings.length > 3 ? ', …' : ''}). ` +
                      'This is a type-surface failure, not extension debt — it cannot be baselined. ' +
                      'A global declaration in the extension may conflict with the shipped surface; check the named file.',
              )
            : '';

    return {
        result: {
            status,
            findings: findings.length,
            newFindings: split.newFindings.length + surfaceFindings.length,
            baselinedFindings: split.baselinedFindings.length,
            staleBaseline: split.staleCount,
            newFindingRefs: [...surfaceFindings, ...split.newFindings].map((f) => ({ file: f.file, code: f.code })),
            baselinedFindingRefs: split.baselinedFindings.map((f) => ({ file: f.file, code: f.code })),
            surfaceDiagnostics: surfaceFindings.length,
            output: [surfaceHeader, joinProgramOutputs(outputs)].filter((p) => p.trim() !== '').join('\n\n'),
            durationMs,
            typeScriptFindings: findings,
            parseMismatch: split.parseMismatch,
        },
        commands,
    };
}

async function runEslintStream(params: {
    project: ExtensionToolingProject;
    projectRoot: string;
    eslintPath: string;
    eslintBaseArguments: string[];
    baselineEntries: BaselineEslintEntry[];
    options: CheckExtensionsOptions;
    limit: Limiter;
    toolingCommands: ToolingCommands;
}): Promise<{ result: ToolRunResult; commands?: string[]; warnings: string[] }> {
    const { project, projectRoot, eslintPath, eslintBaseArguments, baselineEntries, options, limit, toolingCommands } =
        params;
    const unmanagedTargets = project.targets.filter((t) => isUnmanagedConfig(t.eslintConfig));
    const eslintTargets = project.targets.filter(
        (t) => !isUnmanagedConfig(t.eslintConfig) && findFirstSourceFile(projectRoot, [t.sourcePath]) !== null,
    );

    if (eslintTargets.length === 0 && unmanagedTargets.length > 0) {
        return {
            result: {
                status: 'unmanaged',
                output: unmanagedTargets
                    .map((t) => t.eslintConfig?.detail ?? '')
                    .filter(Boolean)
                    .join('\n\n'),
                durationMs: 0,
                findings: 0,
            },
            warnings: [],
        };
    }
    if (eslintTargets.length === 0)
        return { result: { status: 'no-files', output: '', durationMs: 0, findings: 0 }, warnings: [] };

    const warnings: string[] = [];
    const explicitlyNamed =
        (options.explicitOnly ?? []).includes(project.name) ||
        project.technicalNames.some((n) => (options.explicitOnly ?? []).includes(n));
    const applyFix = options.fix === true && (!project.vendor || explicitlyNamed);
    if (options.fix === true && !applyFix) {
        warnings.push(
            `${project.name} is vendor-installed — not yours to rewrite; --fix skipped (name it via --only=${project.name} to fix anyway).`,
        );
    }

    const groups = groupTargetsByConfig(
        projectRoot,
        eslintTargets,
        (t) => t.eslintConfig?.path ?? path.join(projectRoot, 'eslint.config.mjs'),
    );
    const startedAt = Date.now();
    const runs = await Promise.all(
        groups.map(async (group) => {
            const sourcePaths = [...new Set(group.targets.map((t) => t.sourcePath))];
            const args = buildEslintArguments(eslintPath, eslintBaseArguments, sourcePaths, applyFix);
            const command = formatCommand(projectRoot, args);
            const run = await limit(() => runCommand(process.execPath, args, projectRoot));
            const output = relativizeToolOutput(run.output, projectRoot);
            return {
                run,
                output,
                nativeFindings: countEslintFindings(output),
                parsedFindings: parseEslintFindings(output),
                command,
            };
        }),
    );

    const outputs = runs.map((r) => r.output).filter((o) => o.trim() !== '');
    const parsedFindings = deduplicateByMaximumMultiplicity(
        runs.map((r) => r.parsedFindings),
        (f) => `${f.file}\u0000${f.rule}\u0000${f.message}\u0000${f.severity}`,
    );
    const parseMismatch = runs.some((r) => r.nativeFindings !== r.parsedFindings.length);
    const split = diffEslint(
        parsedFindings,
        baselineEntries,
        project.basePath,
        parseMismatch ? parsedFindings.length + 1 : parsedFindings.length,
    );
    const toolingError = runs.find(({ run, nativeFindings }) => run.timedOut || (run.status !== 0 && nativeFindings === 0));
    const commands = runs.map((r) => r.command);

    if (toolingError) {
        return {
            result: {
                status: 'tooling-error',
                output: toolingError.run.timedOut
                    ? `ESLint timed out after ${PROCESS_TIMEOUT_MS / 1000}s.\n${outputs.join('\n\n')}`
                    : outputs.join('\n\n') || `ESLint exited with status ${toolingError.run.status} and no output.`,
                durationMs: Date.now() - startedAt,
                findings: parsedFindings.length,
                eslintFindings: parsedFindings,
                parseMismatch,
            },
            commands,
            warnings,
        };
    }

    const joined = outputs.join('\n\n');
    const result: ToolRunResult = {
        ...applyBaseline(runs.some((r) => r.run.status !== 0) ? 1 : 0, parsedFindings.length, split, (f) => ({
            file: f.file,
            code: f.rule,
        })),
        output: applyFix ? joined : appendFixHint(joined, project.name, toolingCommands),
        durationMs: Date.now() - startedAt,
        eslintFindings: parsedFindings,
        parseMismatch: split.parseMismatch,
    };
    if (unmanagedTargets.length > 0 && result.status === 'passed') result.status = 'unmanaged';

    return { result, commands, warnings };
}

export function recordProjectBaseline(
    result: ExtensionCheckResult,
    projectRoot: string,
    commands: ToolingCommands = DEFAULT_TOOLING_COMMANDS,
): { baselineUpdates: string[]; fatalDiagnostics: string[]; warnings: string[] } {
    if (!canHoldBaseline(result.project)) {
        return {
            baselineUpdates: [],
            fatalDiagnostics: [],
            warnings: [
                result.project.vendor
                    ? `${result.project.name} is vendor-installed — no baseline was recorded; its findings are already non-fatal unless --strict-vendor.`
                    : `${result.project.name}: baselines are only supported under custom/plugins/ — ${result.project.basePath} cannot record one, so its findings keep failing the check.`,
            ],
        };
    }

    const incomplete = new Set<string>();
    if (result.project.targets.some((t) => isUnmanagedConfig(t.tsconfig))) {
        incomplete.add('TypeScript');
        incomplete.add('TS (specs)');
    }
    if (result.project.targets.some((t) => isUnmanagedConfig(t.eslintConfig))) incomplete.add('ESLint');

    for (const [name, run] of [
        ['TypeScript', result.typescript],
        ['TS (specs)', result.typescriptSpecs],
        ['ESLint', result.eslint],
    ] as const) {
        if (['unmanaged', 'blocked', 'tooling-error'].includes(run.status)) incomplete.add(name);
    }

    const parserMismatch = [result.typescript, result.typescriptSpecs, result.eslint].some((r) => r.parseMismatch === true);
    if (incomplete.size > 0 || parserMismatch) {
        return {
            baselineUpdates: [],
            fatalDiagnostics: [
                `${result.project.name}: baseline not updated — ` +
                    (parserMismatch
                        ? 'native and structured finding counts disagree.'
                        : `${[...incomplete].join(', ')} did not complete.`),
            ],
            warnings: [],
        };
    }

    const inRoot = (f: TypeScriptFinding) => toPosix(f.file).startsWith(`${result.project.basePath}/`);
    const tsFindings = (result.typescript.typeScriptFindings ?? parseTypeScriptFindings(result.typescript.output)).filter(
        inRoot,
    );
    const tsSpecFindings = (
        result.typescriptSpecs.typeScriptFindings ?? parseTypeScriptFindings(result.typescriptSpecs.output)
    ).filter(inRoot);
    const eslintFindings = result.eslint.eslintFindings ?? parseEslintFindings(result.eslint.output);
    const surfaceCount = (result.typescript.surfaceDiagnostics ?? 0) + (result.typescriptSpecs.surfaceDiagnostics ?? 0);
    const warnings =
        surfaceCount > 0
            ? [
                  `${result.project.name}: ${surfaceCount} type-surface diagnostic(s) were not baselined — ` +
                      'they originate outside the extension and must be fixed, not recorded (they keep failing the check).',
              ]
            : [];

    const recorded = tsFindings.length + tsSpecFindings.length + eslintFindings.filter((f) => f.severity === 'error').length;
    const pruned =
        (result.typescript.staleBaseline ?? 0) +
        (result.typescriptSpecs.staleBaseline ?? 0) +
        (result.eslint.staleBaseline ?? 0);
    if (recorded === 0 && readBaseline(projectRoot, result.project) === null) {
        return { baselineUpdates: [], fatalDiagnostics: [], warnings };
    }

    const write = writeBaselineFile(
        projectRoot,
        result.project,
        buildBaseline(
            { typescript: tsFindings, typescriptSpecs: tsSpecFindings, eslint: eslintFindings },
            result.project.basePath,
        ),
        false,
        commands,
    );
    if (write?.state === 'conflict') {
        return {
            baselineUpdates: [],
            fatalDiagnostics: [
                `${relativePosix(projectRoot, write.file)} is user-owned and not managed by this tool — remove it (or restore the marker) and re-run --update-baseline.`,
            ],
            warnings,
        };
    }

    return {
        baselineUpdates: write
            ? [`${relativePosix(projectRoot, write.file)} — ${recorded} recorded${pruned > 0 ? `, ${pruned} pruned` : ''}`]
            : [],
        fatalDiagnostics: [],
        warnings,
    };
}

// --- Orchestrator & CLI ---

export function selectedSetupWarnings(
    warnings: SetupWarning[],
    projects: ExtensionToolingProject[],
    selected: string[],
): string[] {
    return warnings
        .filter(
            (w) =>
                w.extension === undefined ||
                selected.length === 0 ||
                projects.some((p) => p.name === w.extension && selected.some((name) => matchesProjectName(p, name))),
        )
        .map((w) => w.message);
}

function collectSetupDiagnostics(setupResult: SetupExtensionToolingResult, commands: ToolingCommands): string[] {
    const diagnostics: string[] = [];
    if (!setupResult.manifest.entitySchemaAvailable) {
        diagnostics.push(
            'Entity schema types are missing — entity names cannot be type-checked against this installation, ' +
                `so TypeScript checks were not run. Fix: ${commands.generateSchema}`,
        );
    }
    if (setupResult.manifest.rootConfigs.tsconfig === 'conflict') {
        diagnostics.push(
            'The root tsconfig.json is user-owned and does not come from this tool — the IDE view and this check ' +
                `may diverge. Fix: integrate the printed references or remove the file and re-run ${commands.setup}`,
        );
    }
    if (setupResult.manifest.rootConfigs.eslintConfig === 'conflict') {
        diagnostics.push(
            'The root eslint.config.mjs is user-owned and does not come from this tool. Fix: compose the shared ' +
                `factory as printed, or remove the file and re-run ${commands.setup}`,
        );
    }
    return diagnostics;
}

export async function checkExtensions(options: CheckExtensionsOptions): Promise<CheckExtensionsResult> {
    const projectRoot = path.resolve(options.projectRoot);
    const administrationRoot = path.resolve(options.administrationRoot);
    const commands = resolveToolingCommands(projectRoot, administrationRoot);
    const setupResult = setupExtensionTooling({ projectRoot, administrationRoot });
    const fatalDiagnostics = collectSetupDiagnostics(setupResult, commands);
    const selected = normalizeSelection(options.only);
    const selection = filterSelectedProjects(setupResult.manifest.projects, selected);
    const projects = selection.projects;
    const warnings = selectedSetupWarnings(setupResult.warnings, setupResult.manifest.projects, selected);
    if (selection.fatalDiagnostic) fatalDiagnostics.push(selection.fatalDiagnostic);

    const eslintBaseArguments =
        readEslintMajorVersion(administrationRoot) < 10 ? ['--flag', 'v10_config_lookup_from_file'] : [];
    const maxWorkers = options.maxWorkers ?? Math.max(1, Math.min(4, os.cpus().length - 1));
    const limit = createLimiter(maxWorkers);
    const vueTscPath = path.join(administrationRoot, 'node_modules', 'vue-tsc', 'bin', 'vue-tsc.js');
    const eslintPath = path.join(administrationRoot, 'node_modules', 'eslint', 'bin', 'eslint.js');

    if (projects.length > 0 && !fs.existsSync(vueTscPath)) {
        const adminRel = relativePosix(projectRoot, administrationRoot);
        const fix = adminRel.startsWith('vendor/') ? `Fix: run "npm ci" in ${adminRel}` : 'Fix: composer init:js';
        fatalDiagnostics.push(
            `vue-tsc is not installed in the Administration (${relativePosix(projectRoot, vueTscPath)}). ${fix}`,
        );
    }

    // Live-probe every target's TS and ESLint mode in parallel.
    const probedTargets = await runPool(
        projects.flatMap((project) =>
            project.targets.map((target) => async () => {
                const sampleFile = findFirstSourceFile(projectRoot, [target.sourcePath]);
                const [tsResolution, eslintResolution] = await Promise.all([
                    limit(() => probeTsMode(target, projectRoot, administrationRoot, runCommand)),
                    limit(() =>
                        probeEslintMode(
                            target,
                            projectRoot,
                            administrationRoot,
                            eslintBaseArguments,
                            sampleFile,
                            runCommand,
                        ),
                    ),
                ]);
                return { projectName: project.name, sourcePath: target.sourcePath, tsResolution, eslintResolution };
            }),
        ),
        maxWorkers,
    );

    const resolvedModes = projects.map((project) => {
        const bySource = new Map(probedTargets.filter((e) => e.projectName === project.name).map((e) => [e.sourcePath, e]));
        const resolvedProject: ExtensionToolingProject = {
            ...project,
            targets: project.targets.map((target) => {
                const r = bySource.get(target.sourcePath);
                return r ? { ...target, tsconfig: r.tsResolution, eslintConfig: r.eslintResolution } : target;
            }),
        };
        return {
            project: resolvedProject,
            tsResolution: firstDrift(resolvedProject, 'tsconfig'),
            eslintResolution: firstDrift(resolvedProject, 'eslintConfig'),
        };
    });

    const results = await runPool(
        resolvedModes.map(({ project, tsResolution, eslintResolution }) => async (): Promise<ExtensionCheckResult> => {
            const baseline = readBaseline(projectRoot, project);
            const unmanagedTs = project.targets.filter((t) => isUnmanagedConfig(t.tsconfig));
            const runtimeTargets = project.targets.filter(
                (t) => !isUnmanagedConfig(t.tsconfig) && countTypeCheckableFiles(projectRoot, [t.sourcePath]) > 0,
            );
            const specTargets = project.targets.filter(
                (t) => !isUnmanagedConfig(t.tsconfig) && countSpecFiles(projectRoot, [t.sourcePath]) > 0,
            );

            const runtime = await runTypeScriptStream({
                entitySchemaAvailable: setupResult.manifest.entitySchemaAvailable,
                streamTargets: runtimeTargets,
                unmanagedTargets: unmanagedTs,
                unmanagedOutput: unmanagedTs
                    .map((t) => t.tsconfig?.detail ?? '')
                    .filter(Boolean)
                    .join('\n\n'),
                vueTscPath,
                projectRoot,
                basePath: project.basePath,
                configOf: checkTsconfigPath,
                baselineEntries: baseline?.typescript ?? [],
                expectedFiles: (t) => listTypeCheckableFiles(projectRoot, [t.sourcePath]),
                limit,
            });

            const specs = await runTypeScriptStream({
                entitySchemaAvailable: setupResult.manifest.entitySchemaAvailable,
                streamTargets: specTargets,
                unmanagedTargets: unmanagedTs,
                unmanagedOutput: '',
                vueTscPath,
                projectRoot,
                basePath: project.basePath,
                configOf: specTsconfigPath,
                baselineEntries: baseline?.typescriptSpecs ?? [],
                expectedFiles: (t) => listSpecFiles(projectRoot, [t.sourcePath]),
                limit,
            });

            const eslintRun = await runEslintStream({
                project,
                projectRoot,
                eslintPath,
                eslintBaseArguments,
                baselineEntries: baseline?.eslint ?? [],
                options,
                limit,
                toolingCommands: commands,
            });
            warnings.push(...eslintRun.warnings);

            return {
                project,
                tsResolution,
                eslintResolution,
                typescript: runtime.result,
                typescriptSpecs: specs.result,
                eslint: eslintRun.result,
                commands: {
                    ...(runtime.commands ? { typescript: runtime.commands } : {}),
                    ...(specs.commands ? { typescriptSpecs: specs.commands } : {}),
                    ...(eslintRun.commands ? { eslint: eslintRun.commands } : {}),
                },
                coverage: project.targets.map((target) => ({
                    target,
                    runtimeConfig: checkTsconfigPath(target),
                    specConfig: specTsconfigPath(target),
                    eslintConfig: target.eslintConfig?.path ?? 'eslint.config.mjs',
                })),
                skippedTargets: collectSkippedTargets(project),
            };
        }),
        maxWorkers,
    );

    const baselineUpdates: string[] = [];
    if (options.updateBaseline && setupResult.manifest.entitySchemaAvailable) {
        for (const result of results) {
            const recorded = recordProjectBaseline(result, projectRoot, commands);
            fatalDiagnostics.push(...recorded.fatalDiagnostics);
            warnings.push(...recorded.warnings);
            baselineUpdates.push(...recorded.baselineUpdates);
        }
    }

    return {
        results,
        fatalDiagnostics,
        warnings,
        baselineUpdates,
        exitCode: computeExitCode(results, options, fatalDiagnostics.length > 0),
    };
}

export function computeExitCode(
    results: ExtensionCheckResult[],
    options: CheckExtensionsOptions,
    hasFatalDiagnostics: boolean,
): number {
    let exitCode = hasFatalDiagnostics ? 1 : 0;
    for (const r of results) {
        const absorbs = options.updateBaseline === true && canHoldBaseline(r.project);
        const hasSurface = (r.typescript.surfaceDiagnostics ?? 0) > 0 || (r.typescriptSpecs.surfaceDiagnostics ?? 0) > 0;
        const failed =
            hasSurface ||
            [r.typescript.status, r.typescriptSpecs.status, r.eslint.status].includes('tooling-error') ||
            (!absorbs && [r.typescript.status, r.typescriptSpecs.status, r.eslint.status].includes('failed'));
        if (failed && (!r.project.vendor || options.strictVendor)) exitCode = 1;
        if (
            options.failOnSkipped &&
            !r.project.vendor &&
            [r.typescript, r.typescriptSpecs, r.eslint].some((s) => s.status === 'unmanaged' || s.status === 'blocked')
        ) {
            exitCode = 1;
        }
    }
    return exitCode;
}

const CHECK_COMMAND: CommandSpec = {
    command: 'admin:check-extensions',
    description: "Type-check and lint Administration extensions with the Administration's own pinned toolchain.",
    flags: [
        {
            name: '--only',
            value: 'required',
            valueName: '<name[,name]>',
            description: 'Check only the named extensions (skips the interactive picker).',
        },
        { name: '--all', description: 'Check every discovered extension (skips the interactive picker).' },
        { name: '--strict-vendor', description: 'Fail on findings in vendor-installed (read-only) extensions.' },
        {
            name: '--fail-on-skipped',
            description: 'Fail (exit 1) when a writable extension is skipped/blocked instead of checked (for CI).',
        },
        {
            name: '--fix',
            description:
                'Apply ESLint autofixes, incl. Shopware deprecation codemods (sw-* → mt-*), not only formatting ' +
                '(vendor extensions only when named via --only).',
        },
        {
            name: '--update-baseline',
            description: 'Record the current findings as the per-plugin baseline; the check then fails only on new ones.',
        },
        { name: '--show-commands', description: 'Print the underlying vue-tsc/ESLint invocation per extension.' },
        { name: '--verbose', description: 'Also print tool output for passing and skipped extensions.' },
        {
            name: '--max-workers',
            value: 'required',
            valueName: '<n>',
            description: 'Bound the number of parallel tool runs.',
        },
        {
            name: '--project-root',
            value: 'required',
            valueName: '<path>',
            description:
                'Shop root to check (defaults to the PROJECT_ROOT env). Set this when running from a ' +
                'Composer/Flex install where the Administration lives under vendor/.',
        },
        {
            name: '--administration-root',
            value: 'required',
            valueName: '<path>',
            description: 'Administration app root (defaults to the installed one running this script).',
        },
    ],
};

export async function runCheckCli(argv: string[]): Promise<number> {
    let parsed;
    try {
        parsed = parseCli(argv, CHECK_COMMAND);
    } catch (error) {
        if (error instanceof CliUsageError) {
            console.error(`${error.message}\n\n${renderHelp(CHECK_COMMAND)}`);
            return 2;
        }
        throw error;
    }

    if (parsed.help) {
        console.log(renderHelp(CHECK_COMMAND));
        return 0;
    }

    const administrationRoot = path.resolve(parsed.values['--administration-root'] ?? path.resolve(__dirname, '../..'));
    const projectRoot = parsed.values['--project-root'] ?? process.env.PROJECT_ROOT;
    if (!projectRoot) {
        console.error(`PROJECT_ROOT or --project-root is required.\n\n${renderHelp(CHECK_COMMAND)}`);
        return 2;
    }

    const maxWorkersValue = parsed.values['--max-workers'];
    const maxWorkers = maxWorkersValue === undefined ? undefined : Number(maxWorkersValue);
    if (maxWorkers !== undefined && (!Number.isInteger(maxWorkers) || maxWorkers < 1)) {
        console.error(`--max-workers must be a positive integer, got "${maxWorkersValue}".\n\n${renderHelp(CHECK_COMMAND)}`);
        return 2;
    }

    if (parsed.flags.has('--update-baseline') && parsed.flags.has('--fix')) {
        console.error(
            `--update-baseline and --fix are mutually exclusive — fix first, then record the baseline.\n\n${renderHelp(CHECK_COMMAND)}`,
        );
        return 2;
    }

    const selection = await resolveCliSelection({
        only: parsed.values['--only'],
        all: parsed.flags.has('--all'),
        candidates: () =>
            discoverProjects(path.resolve(projectRoot), administrationRoot, pluginsConfigPath(path.resolve(projectRoot))),
        messages: {
            title: 'Select extensions to check (vue-tsc + ESLint):',
            empty: 'No Administration extensions discovered.',
            fallback: 'Not an interactive terminal and no selection given — checking all extensions.',
        },
    });
    if (!selection) return 0;

    const check = await checkExtensions({
        projectRoot,
        administrationRoot,
        only: selection.only,
        strictVendor: parsed.flags.has('--strict-vendor'),
        maxWorkers,
        fix: parsed.flags.has('--fix'),
        explicitOnly: selection.explicitOnly,
        updateBaseline: parsed.flags.has('--update-baseline'),
        failOnSkipped: parsed.flags.has('--fail-on-skipped'),
    });

    console.log(
        renderCheckReport(check, {
            verbose: parsed.flags.has('--verbose'),
            showCommands: parsed.flags.has('--show-commands'),
            failOnSkipped: parsed.flags.has('--fail-on-skipped'),
            fix: parsed.flags.has('--fix'),
            commands: resolveToolingCommands(path.resolve(projectRoot), administrationRoot),
        }),
    );

    return check.exitCode;
}

if (require.main === module) {
    runCheckCli(process.argv.slice(2)).then(
        (exitCode) => {
            process.exitCode = exitCode;
        },
        (error: unknown) => {
            console.error(error instanceof Error ? error.message : error);
            process.exitCode = 1;
        },
    );
}
