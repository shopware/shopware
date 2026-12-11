/**
 * @sw-package framework
 *
 * Checks one extension: resolve which of its configs really compose the
 * Shopware preset (live probes), then run three streams — the runtime vue-tsc
 * program, the spec vue-tsc program, and ESLint — and assemble the result.
 * A target whose own config does not compose is skipped ("unmanaged") by that
 * tool, never silently passed.
 */

import fs from 'fs';
import path from 'path';
import { diffEslint, readBaseline } from './baseline';
import type { BaselineEslintEntry, BaselineSplit, BaselineTsEntry, EslintFinding } from './baseline';
import {
    countEslintFindings,
    deduplicateByMaximumMultiplicity,
    findFirstSourceFile,
    listSpecFiles,
    listTypeCheckableFiles,
    parseEslintFindings,
    relativizeToolOutput,
} from './check-parsing';
import { PROCESS_TIMEOUT_MS, formatCommand, runCommand, runPool } from './check-process';
import { runTypeScriptPrograms } from './check-typescript-program';
import { collectSkippedTargets, isUnmanagedConfig } from './check-types';
import type { CheckContext, ExtensionCheckResult, TargetProgramGroup, ToolRunResult, ToolStatus } from './check-types';
import { probeEslintMode, probeTsMode } from './probe-live';
import { DEFAULT_TOOLING_COMMANDS, SHIM_DIR_NAME, canonicalizePath, firstDrift } from './shared';
import type { AdministrationTarget, ExtensionToolingProject, ToolingCommands } from './shared';

/**
 * Replaces every target's statically guessed config verdicts with what the
 * tools actually resolve (`tsc --showConfig`, `eslint --print-config`).
 */
export async function probeProjects(
    context: CheckContext,
    projects: ExtensionToolingProject[],
    maxWorkers: number,
): Promise<ExtensionToolingProject[]> {
    const { projectRoot, administrationRoot, eslintBaseArguments, limit } = context;
    const probed = new Map<AdministrationTarget, AdministrationTarget>();
    const jobs = projects.flatMap((project) =>
        project.targets.map((target) => async () => {
            const sampleFile = findFirstSourceFile(projectRoot, [target.sourcePath]);
            const [tsconfig, eslintConfig] = await Promise.all([
                limit(() => probeTsMode(target, projectRoot, administrationRoot)),
                limit(() => probeEslintMode(target, projectRoot, administrationRoot, eslintBaseArguments, sampleFile)),
            ]);

            probed.set(target, { ...target, tsconfig, eslintConfig });
        }),
    );

    await runPool(jobs, maxWorkers);

    return projects.map((project) => ({
        ...project,
        targets: project.targets.map((target) => probed.get(target) ?? target),
    }));
}

/** Runs the runtime vue-tsc, the spec vue-tsc and ESLint for one (probed) extension. */
export async function checkProject(
    context: CheckContext,
    project: ExtensionToolingProject,
): Promise<{ result: ExtensionCheckResult; warnings: string[] }> {
    const { projectRoot } = context;
    // Read once — the runtime and spec runs share one baseline file.
    const baseline = readBaseline(projectRoot, project);
    const checked = project.targets.filter((target) => !isUnmanagedConfig(target.tsconfig));
    const commands: ExtensionCheckResult['commands'] = {};

    const runtime = await runTypeScriptStream(context, project, {
        targets: checked.filter((target) => listTypeCheckableFiles(projectRoot, [target.sourcePath]).length > 0),
        configOf: checkTsconfigPath,
        expectedFiles: (target) => listTypeCheckableFiles(projectRoot, [target.sourcePath]),
        baselineEntries: baseline?.typescript ?? [],
        showUnmanagedDetails: true,
    });
    // The spec program checks only the spec files the runtime program excludes,
    // and only when there are some. Its unmanaged output stays empty — the probe
    // details are shown once, under the runtime stream.
    const specs = await runTypeScriptStream(context, project, {
        targets: checked.filter((target) => listSpecFiles(projectRoot, [target.sourcePath]).length > 0),
        configOf: specTsconfigPath,
        expectedFiles: (target) => listSpecFiles(projectRoot, [target.sourcePath]),
        baselineEntries: baseline?.typescriptSpecs ?? [],
        showUnmanagedDetails: false,
    });
    const eslint = await runEslintStream(context, project, baseline?.eslint ?? []);

    if (runtime.commands) {
        commands.typescript = runtime.commands;
    }

    if (specs.commands) {
        commands.typescriptSpecs = specs.commands;
    }

    if (eslint.commands) {
        commands.eslint = eslint.commands;
    }

    return {
        result: {
            project,
            tsResolution: firstDrift(project, 'tsconfig'),
            eslintResolution: firstDrift(project, 'eslintConfig'),
            typescript: runtime.result,
            typescriptSpecs: specs.result,
            eslint: eslint.result,
            commands,
            coverage: project.targets.map((target) => ({
                target,
                runtimeConfig: checkTsconfigPath(target),
                specConfig: specTsconfigPath(target),
                eslintConfig: target.eslintConfig?.path ?? 'eslint.config.mjs',
            })),
            skippedTargets: collectSkippedTargets(project),
        },
        warnings: eslint.warnings,
    };
}

/**
 * The tsconfig vue-tsc runs for a source root: the extension's own config when
 * it composes, otherwise the generated bridge tsconfig beside the source root.
 */
function checkTsconfigPath(target: AdministrationTarget): string {
    if (target.tsconfig?.composes) {
        return target.tsconfig.path;
    }

    return path.posix.join(target.adminFolder, SHIM_DIR_NAME, 'tsconfig.json');
}

/**
 * The generated spec tsconfig for a source root. It always lives in a
 * `.shopware/` bridge (the extension's own config type-checks no specs): beside
 * the config that composes it, or beside the source root otherwise.
 */
export function specTsconfigPath(target: AdministrationTarget): string {
    const bridgeParent = target.tsconfig?.composes ? path.posix.dirname(target.tsconfig.path) : target.adminFolder;

    return path.posix.join(bridgeParent, SHIM_DIR_NAME, 'tsconfig.specs.json');
}

interface TypeScriptStream {
    /** The managed targets that have files for this stream. */
    targets: AdministrationTarget[];
    configOf: (target: AdministrationTarget) => string;
    expectedFiles: (target: AdministrationTarget) => string[];
    baselineEntries: BaselineTsEntry[];
    /** Whether an all-unmanaged result carries the configs' drift details as output. */
    showUnmanagedDetails: boolean;
}

/**
 * Runs one vue-tsc stream (runtime or specs). A missing entity schema blocks
 * it, no files is a `no-files` pass, a missing binary is a tooling error, and a
 * pass that left unmanaged targets out reads `unmanaged`.
 */
async function runTypeScriptStream(
    context: CheckContext,
    project: ExtensionToolingProject,
    stream: TypeScriptStream,
): Promise<{ result: ToolRunResult; commands?: string[] }> {
    const unmanagedTargets = project.targets.filter((target) => isUnmanagedConfig(target.tsconfig));

    if (!context.entitySchemaAvailable) {
        // Against the empty-schema stub, vue-tsc would bury the one real cause
        // under hundreds of cascade findings; the fatal diagnostic names the fix.
        return { result: emptyRun('blocked') };
    }

    if (stream.targets.length === 0 && unmanagedTargets.length > 0) {
        const details = stream.showUnmanagedDetails ? unmanagedTargets.map((target) => target.tsconfig?.detail) : [];

        return { result: emptyRun('unmanaged', joinDetails(details)) };
    }

    if (stream.targets.length === 0) {
        return { result: emptyRun('no-files') };
    }

    if (!fs.existsSync(context.vueTscPath)) {
        return { result: emptyRun('tooling-error', 'vue-tsc is not installed.') };
    }

    const program = await runTypeScriptPrograms(
        context,
        groupTargetsByConfig(context.projectRoot, stream.targets, stream.configOf),
        project.basePath,
        stream.baselineEntries,
        stream.expectedFiles,
    );

    if (unmanagedTargets.length > 0 && program.result.status === 'passed') {
        program.result.status = 'unmanaged';
    }

    return program;
}

/**
 * Runs ESLint for an extension, once per distinct config, and reads the
 * outcome through the baseline. Vendor extensions are not ours to rewrite, so
 * --fix only reaches them when they are named via --only.
 */
async function runEslintStream(
    context: CheckContext,
    project: ExtensionToolingProject,
    baselineEntries: BaselineEslintEntry[],
): Promise<{ result: ToolRunResult; commands?: string[]; warnings: string[] }> {
    const { projectRoot, options } = context;
    const unmanagedTargets = project.targets.filter((target) => isUnmanagedConfig(target.eslintConfig));
    const targets = project.targets.filter(
        (target) =>
            !isUnmanagedConfig(target.eslintConfig) && findFirstSourceFile(projectRoot, [target.sourcePath]) !== null,
    );

    if (targets.length === 0 && unmanagedTargets.length > 0) {
        const details = unmanagedTargets.map((target) => target.eslintConfig?.detail);

        return { result: emptyRun('unmanaged', joinDetails(details)), warnings: [] };
    }

    if (targets.length === 0) {
        return { result: emptyRun('no-files'), warnings: [] };
    }

    const explicitOnly = options.explicitOnly ?? [];
    const explicitlyNamed = [project.name, ...project.technicalNames].some((name) => explicitOnly.includes(name));
    const applyFix = options.fix === true && (!project.vendor || explicitlyNamed);
    const warnings =
        options.fix === true && !applyFix
            ? [
                  `${project.name} is vendor-installed — not yours to rewrite; --fix skipped ` +
                      `(name it via --only=${project.name} to fix anyway).`,
              ]
            : [];
    const groups = groupTargetsByConfig(
        projectRoot,
        targets,
        (target) => target.eslintConfig?.path ?? path.join(projectRoot, 'eslint.config.mjs'),
    );
    const startedAt = Date.now();
    const runs = await Promise.all(groups.map((group) => runEslintGroup(context, group, applyFix)));
    const durationMs = (): number => Date.now() - startedAt;
    const commands = runs.map((run) => run.command);
    const outputs = runs.map((run) => run.output).filter((output) => output.trim() !== '');
    // Merged like the vue-tsc programs: a finding reported by two groups counts once.
    const findings = deduplicateByMaximumMultiplicity(
        runs.map((run) => run.findings),
        (finding) => `${finding.file}\u0000${finding.rule}\u0000${finding.message}\u0000${finding.severity}`,
    );
    const parseMismatch = runs.some((run) => run.nativeCount !== run.findings.length);
    const split = diffEslint(
        findings,
        baselineEntries,
        project.basePath,
        parseMismatch ? findings.length + 1 : findings.length,
    );
    const crashed = runs.find((run) => run.timedOut || (run.status !== 0 && run.nativeCount === 0));

    if (crashed) {
        return {
            result: {
                status: 'tooling-error',
                output: crashed.timedOut
                    ? `ESLint timed out after ${PROCESS_TIMEOUT_MS / 1000}s.\n${outputs.join('\n\n')}`
                    : outputs.join('\n\n') || `ESLint exited with status ${crashed.status} and no output.`,
                durationMs: durationMs(),
                findings: findings.length,
                eslintFindings: findings,
                parseMismatch,
            },
            commands,
            warnings,
        };
    }

    const output = outputs.join('\n\n');
    const toRef = (finding: EslintFinding): { file: string; code: string } => ({
        file: finding.file,
        code: finding.rule,
    });
    let status = eslintStatus(
        runs.some((run) => run.status !== 0),
        findings.length,
        split,
    );

    if (unmanagedTargets.length > 0 && status === 'passed') {
        status = 'unmanaged';
    }

    return {
        result: {
            status,
            findings: findings.length,
            newFindings: split.newFindings.length,
            baselinedFindings: split.baselinedFindings.length,
            staleBaseline: split.staleCount,
            newFindingRefs: split.newFindings.map(toRef),
            baselinedFindingRefs: split.baselinedFindings.map(toRef),
            output: applyFix ? output : appendFixHint(output, project.name, context.commands),
            durationMs: durationMs(),
            eslintFindings: findings,
            parseMismatch: split.parseMismatch,
        },
        commands,
        warnings,
    };
}

/** One ESLint process over the source roots that share a config. */
async function runEslintGroup(
    context: CheckContext,
    group: TargetProgramGroup,
    fix: boolean,
): Promise<{
    command: string;
    status: number;
    timedOut: boolean;
    output: string;
    nativeCount: number;
    findings: EslintFinding[];
}> {
    const sourcePaths = [...new Set(group.targets.map((target) => target.sourcePath))];
    const args = buildEslintArguments(context.eslintPath, context.eslintBaseArguments, sourcePaths, fix);
    const run = await context.limit(() => runCommand(process.execPath, args, context.projectRoot));
    const output = relativizeToolOutput(run.output, context.projectRoot);

    return {
        command: formatCommand(context.projectRoot, args),
        status: run.status,
        timedOut: run.timedOut,
        output,
        nativeCount: countEslintFindings(output),
        findings: parseEslintFindings(output),
    };
}

/**
 * A clean exit passes, and so does a failing exit whose findings are all
 * baselined. A failing exit with new findings, a parser mismatch, or no
 * findings at all stays failed — a parser bug must never green real findings.
 */
function eslintStatus(exitedNonZero: boolean, totalFindings: number, split: BaselineSplit<EslintFinding>): ToolStatus {
    if (!exitedNonZero) {
        return 'passed';
    }

    return split.newFindings.length > 0 || split.parseMismatch || totalFindings === 0 ? 'failed' : 'passed';
}

export function buildEslintArguments(
    eslintPath: string,
    baseArguments: string[],
    sourcePaths: string[],
    fix: boolean,
): string[] {
    return [
        eslintPath,
        ...baseArguments,
        '--no-error-on-unmatched-pattern',
        ...(fix ? ['--fix'] : []),
        ...sourcePaths,
    ];
}

/**
 * ESLint's "potentially fixable with the `--fix` option" hint is a dead end
 * inside this toolchain — append the command that actually applies the fixes.
 */
export function appendFixHint(
    output: string,
    extensionName: string,
    commands: ToolingCommands = DEFAULT_TOOLING_COMMANDS,
): string {
    if (!output.includes('potentially fixable with the `--fix` option')) {
        return output;
    }

    return `${output}\n  → auto-fixable: ${commands.check} -- --only=${extensionName} --fix`;
}

/** Groups targets by their canonical config path, so an identical config runs once. */
function groupTargetsByConfig(
    projectRoot: string,
    targets: AdministrationTarget[],
    configOf: (target: AdministrationTarget) => string,
): TargetProgramGroup[] {
    const groups = new Map<string, TargetProgramGroup>();

    for (const target of targets) {
        const configPath = canonicalizePath(path.resolve(projectRoot, configOf(target)));
        const group = groups.get(configPath) ?? { configPath, targets: [] };

        group.targets.push(target);
        groups.set(configPath, group);
    }

    return [...groups.values()].sort((left, right) => left.configPath.localeCompare(right.configPath));
}

/** A tool run that never started a process. */
function emptyRun(status: ToolStatus, output = ''): ToolRunResult {
    return { status, output, durationMs: 0, findings: 0 };
}

function joinDetails(details: Array<string | undefined>): string {
    return details.filter(Boolean).join('\n\n');
}
