/**
 * @sw-package framework
 *
 * Runs the vue-tsc programs of one extension stream (runtime or specs): first
 * proves each tsconfig covers every file discovered on disk, then runs the
 * programs and splits their merged diagnostics against the baseline.
 * Diagnostics in files outside the extension root come from the shared type
 * surface — always fatal, never baselineable.
 */

import path from 'path';
import { diffTypeScript } from './baseline';
import type { BaselineTsEntry, TypeScriptFinding } from './baseline';
import {
    countTypeScriptFindings,
    deduplicateByMaximumMultiplicity,
    joinProgramOutputs,
    parseTypeScriptFindings,
    relativizeToolOutput,
} from './check-parsing';
import { PROCESS_TIMEOUT_MS, formatCommand, runCommand } from './check-process';
import type { CheckContext, TargetProgramGroup, ToolRunResult } from './check-types';
import { canonicalizePath, relativePosix, toPosix } from './shared';
import type { AdministrationTarget } from './shared';

export function buildVueTscArguments(vueTscPath: string, tsconfigPath: string): string[] {
    return [
        vueTscPath,
        '--noEmit',
        '--project',
        tsconfigPath,
    ];
}

export async function runTypeScriptPrograms(
    context: CheckContext,
    groups: TargetProgramGroup[],
    basePath: string,
    baselineEntries: BaselineTsEntry[],
    expectedFiles: (target: AdministrationTarget) => string[],
): Promise<{ result: ToolRunResult; commands: string[] }> {
    const startedAt = Date.now();
    const coverage = await Promise.all(
        groups.map((group) => context.limit(() => verifyCoverage(context, group, expectedFiles))),
    );
    const coverageErrors = coverage.flatMap((entry) => (entry.error ? [entry.error] : []));

    if (coverageErrors.length > 0) {
        return {
            result: {
                status: 'tooling-error',
                output: coverageErrors.join('\n'),
                durationMs: Date.now() - startedAt,
                findings: 0,
            },
            commands: coverage.map((entry) => entry.command),
        };
    }

    const runs = await Promise.all(groups.map((group) => context.limit(() => runProgram(context, group.configPath))));
    const commands = runs.map((run) => run.command);
    const output = joinProgramOutputs(runs.map((run) => run.result.output).filter((text) => text.trim() !== ''));
    // Every program compiles the shared type surface, so its findings are merged, not added up.
    const findings = deduplicateByMaximumMultiplicity(
        runs.map((run) => run.result.typeScriptFindings ?? []),
        (finding) => `${finding.file}\u0000${finding.code}\u0000${finding.message}`,
    );
    const parseMismatch = runs.some((run) => run.result.parseMismatch === true);
    const durationMs = Date.now() - startedAt;

    if (runs.some((run) => run.result.status === 'tooling-error')) {
        return {
            result: {
                status: 'tooling-error',
                output,
                durationMs,
                findings: findings.length,
                typeScriptFindings: findings,
                parseMismatch,
            },
            commands,
        };
    }

    // In-root findings are the extension's own debt and go through the baseline.
    // A finding outside the extension root comes from the shared Administration
    // type surface (or a global the extension pulled into it): always fatal,
    // never baselineable — and it must not block baselining the in-root ones.
    const isInRoot = (finding: TypeScriptFinding): boolean => toPosix(finding.file).startsWith(`${basePath}/`);
    const surfaceFindings = findings.filter((finding) => !isInRoot(finding));
    const inRootFindings = findings.filter(isInRoot);
    const split = diffTypeScript(
        inRootFindings,
        baselineEntries,
        basePath,
        parseMismatch ? inRootFindings.length + 1 : inRootFindings.length,
    );
    const failed = surfaceFindings.length > 0 || split.newFindings.length > 0 || split.parseMismatch;
    const toRef = (finding: TypeScriptFinding): { file: string; code: string } => ({
        file: finding.file,
        code: finding.code,
    });

    return {
        result: {
            status: failed ? 'failed' : 'passed',
            findings: findings.length,
            newFindings: split.newFindings.length + surfaceFindings.length,
            baselinedFindings: split.baselinedFindings.length,
            staleBaseline: split.staleCount,
            newFindingRefs: [...surfaceFindings, ...split.newFindings].map(toRef),
            baselinedFindingRefs: split.baselinedFindings.map(toRef),
            surfaceDiagnostics: surfaceFindings.length,
            output: [surfaceHeader(surfaceFindings, basePath), output].filter((part) => part.trim() !== '').join('\n\n'),
            durationMs,
            typeScriptFindings: findings,
            parseMismatch: split.parseMismatch,
        },
        commands,
    };
}

/** The explanation printed above surface diagnostics; empty when there are none. */
function surfaceHeader(surfaceFindings: TypeScriptFinding[], basePath: string): string {
    if (surfaceFindings.length === 0) {
        return '';
    }

    const files = [...new Set(surfaceFindings.map((finding) => finding.file))].slice(0, 3).join(', ');

    return wrapText(
        `The shared Administration type surface emitted ${surfaceFindings.length} diagnostic(s) outside ` +
            `${basePath} (${files}${surfaceFindings.length > 3 ? ', …' : ''}). This is a type-surface failure, not ` +
            'extension debt — it cannot be baselined. A global declaration in the extension may conflict ' +
            'with the shipped surface; check the named file.',
    );
}

/**
 * Greedy word wrap at 96 columns: the report prints tool output verbatim, so
 * prose glued in front of the diagnostics must already be wrapped.
 */
function wrapText(text: string): string {
    const lines: string[] = [];

    for (const word of text.split(/\s+/).filter((part) => part !== '')) {
        const current = lines[lines.length - 1];

        if (current === undefined || `${current} ${word}`.length > 96) {
            lines.push(word);
        } else {
            lines[lines.length - 1] = `${current} ${word}`;
        }
    }

    return lines.join('\n');
}

/**
 * Runs one vue-tsc program. A timeout, or a non-zero exit without a parseable
 * diagnostic (a crash, even one printing noise), is a tooling error. The
 * baseline is applied by the caller, after merging all programs.
 */
async function runProgram(context: CheckContext, tsconfigPath: string): Promise<{ result: ToolRunResult; command: string }> {
    const vueTscArguments = buildVueTscArguments(context.vueTscPath, tsconfigPath);
    const command = formatCommand(context.projectRoot, vueTscArguments);
    const run = await runCommand(process.execPath, vueTscArguments, context.projectRoot);
    // vue-tsc prints absolute paths once its --project argument is canonicalized
    // (a symlinked root); relativize them, or the in-root split misreads every finding.
    const output = relativizeToolOutput(run.output, context.projectRoot);
    const findings = countTypeScriptFindings(output);

    if (run.timedOut) {
        return {
            command,
            result: {
                status: 'tooling-error',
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
                status: 'tooling-error',
                output:
                    detail === ''
                        ? `vue-tsc exited with status ${run.status} and no output.`
                        : `vue-tsc exited with status ${run.status} without a parseable diagnostic:\n${detail}`,
                durationMs: run.durationMs,
                findings: 0,
            },
        };
    }

    const parsedFindings = parseTypeScriptFindings(output);

    return {
        command,
        result: {
            status: findings > 0 ? 'failed' : 'passed',
            findings,
            output,
            durationMs: run.durationMs,
            typeScriptFindings: parsedFindings,
            // A parser that missed a finding the counter saw disables baseline suppression.
            parseMismatch: parsedFindings.length !== findings,
        },
    };
}

/**
 * Proves a tsconfig resolves every file discovered on disk: a config that
 * silently drops a file would report a false green, so a missing file is a
 * tooling error naming the config and the misses.
 */
async function verifyCoverage(
    context: CheckContext,
    group: TargetProgramGroup,
    expectedFiles: (target: AdministrationTarget) => string[],
): Promise<{ error?: string; command: string }> {
    const { projectRoot } = context;
    const args = [
        context.vueTscPath,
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
        // stdout only: a Node notice on stderr would break the JSON.
        const config = JSON.parse(resolved.stdout) as { files?: string[] };

        files = (config.files ?? []).map((file) => canonicalizePath(path.resolve(path.dirname(group.configPath), file)));
    } catch {
        return { error: 'vue-tsc --showConfig returned invalid JSON.', command };
    }

    const covered = new Set(files);
    const missing = group.targets.flatMap((target) => expectedFiles(target).filter((file) => !covered.has(file)));

    if (missing.length === 0) {
        return { command };
    }

    const shown = missing
        .slice(0, 3)
        .map((file) => relativePosix(projectRoot, file))
        .join(', ');

    return {
        error:
            `${relativePosix(projectRoot, group.configPath)} does not cover ${missing.length} discovered file(s): ` +
            `${shown}${missing.length > 3 ? ', …' : ''}`,
        command,
    };
}
