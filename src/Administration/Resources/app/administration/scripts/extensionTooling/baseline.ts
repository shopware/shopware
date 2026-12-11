/**
 * @sw-package framework
 *
 * Per-extension findings baseline (PHPStan-style). A committed
 * `.shopware-admin-baseline.json` at the plugin root records the findings that
 * existed when the plugin adopted the tooling, so the check reports them
 * separately and fails only on *new* findings. Matching keys drop line and
 * column (file + code|rule + message) so a recorded finding survives unrelated
 * line drift; duplicates are matched by count. Only writable `custom/plugins`
 * extensions carry a baseline — vendor findings are already non-fatal.
 *
 * This module owns the file format, the new-vs-baselined split, and the
 * `--update-baseline` step that records a check result.
 */

import fs from 'fs';
import path from 'path';
import { parseEslintFindings, parseTypeScriptFindings } from './check-parsing';
import { isUnmanagedConfig } from './check-types';
import type { ExtensionCheckResult } from './check-types';
import { DEFAULT_TOOLING_COMMANDS, GENERATED_MARKER, relativePosix, toPosix, writeManagedFile } from './shared';
import type { ToolingCommands, WriteResult } from './shared';

export const BASELINE_FILE_NAME = '.shopware-admin-baseline.json';

export interface TypeScriptFinding {
    /** Path as the tool printed it (project-root-relative). */
    file: string;
    /** Diagnostic code, e.g. "TS2322". */
    code: string;
    message: string;
}

export interface EslintFinding {
    /** Path as the tool printed it (project-root-relative after relativizeToolOutput). */
    file: string;
    /** Rule id, or "" for a rule-less problem (e.g. a parsing error). */
    rule: string;
    message: string;
    severity: 'error' | 'warning';
}

export interface BaselineTsEntry {
    file: string;
    code: string;
    message: string;
    count: number;
}

export interface BaselineEslintEntry {
    file: string;
    rule: string;
    message: string;
    count: number;
}

export interface FindingsBaseline {
    version: 1;
    typescript: BaselineTsEntry[];
    /** Findings from the dedicated spec type-check program. */
    typescriptSpecs: BaselineTsEntry[];
    eslint: BaselineEslintEntry[];
}

export interface BaselineSplit<F> {
    /** Findings not covered by the baseline — these drive the exit code. */
    newFindings: F[];
    /** Findings matched against a baseline entry, so the report can list what it suppressed. */
    baselinedFindings: F[];
    /** Baseline entries that matched nothing this run (prunable). */
    staleCount: number;
    /**
     * The structured parse disagreed with the regex counter, so the baseline
     * was not applied and every finding is reported as new. This keeps a parser
     * bug from silently greening real findings.
     */
    parseMismatch: boolean;
}

interface BaselineProject {
    basePath: string;
    vendor: boolean;
}

/**
 * A baseline is committed plugin data, so only a writable `custom/plugins`
 * extension can carry one: vendor extensions are not ours to write to, and an
 * in-repo bundle (`src/Storefront`, …) must not collect per-developer debt
 * files. Callers gate on this rather than on a null path, so "cannot hold a
 * baseline" is a stated condition instead of a silent absence.
 */
export function canHoldBaseline(project: BaselineProject): boolean {
    return !project.vendor && project.basePath.startsWith('custom/plugins/');
}

/** Absolute path to a project's baseline file, or null when the project cannot carry one. */
export function baselineFilePath(projectRoot: string, project: BaselineProject): string | null {
    if (!canHoldBaseline(project)) {
        return null;
    }

    return path.join(projectRoot, project.basePath, BASELINE_FILE_NAME);
}

/** Defensive disk read — null on absence, garbage, or a version mismatch; missing streams normalize to empty. */
export function readBaseline(projectRoot: string, project: BaselineProject): FindingsBaseline | null {
    const file = baselineFilePath(projectRoot, project);

    if (!file) {
        return null;
    }

    try {
        const parsed = JSON.parse(fs.readFileSync(file, 'utf8')) as Partial<FindingsBaseline>;

        if (!parsed || parsed.version !== 1) {
            return null;
        }

        return {
            version: 1,
            typescript: Array.isArray(parsed.typescript) ? parsed.typescript : [],
            typescriptSpecs: Array.isArray(parsed.typescriptSpecs) ? parsed.typescriptSpecs : [],
            eslint: Array.isArray(parsed.eslint) ? parsed.eslint : [],
        };
    } catch {
        return null;
    }
}

/**
 * Tool output prints project-root-relative paths; baseline entries are stored
 * relative to the plugin root so they travel with the plugin. Strip the base
 * path to compare on the same footing.
 */
function toBaselineRelative(file: string, basePath: string): string {
    const posix = toPosix(file);
    const prefix = `${basePath}/`;

    return posix.startsWith(prefix) ? posix.slice(prefix.length) : posix;
}

/** The identity a finding is matched on: plugin-relative file, code or rule, message. */
function findingKey(file: string, id: string, message: string): string {
    return `${file}\u0000${id}\u0000${message}`;
}

/** Matches findings against baseline entries by key, consuming each entry's count. */
function splitByBaseline<F extends { file: string; message: string }, E extends BaselineTsEntry | BaselineEslintEntry>(
    findings: F[],
    entries: E[],
    basePath: string,
    findingId: (finding: F) => string,
    entryId: (entry: E) => string,
): BaselineSplit<F> {
    const remaining = new Map<string, number>();

    for (const entry of entries) {
        const key = findingKey(entry.file, entryId(entry), entry.message);

        remaining.set(key, (remaining.get(key) ?? 0) + Math.max(0, entry.count));
    }

    const newFindings: F[] = [];
    const baselinedFindings: F[] = [];

    for (const finding of findings) {
        const key = findingKey(toBaselineRelative(finding.file, basePath), findingId(finding), finding.message);
        const left = remaining.get(key) ?? 0;

        if (left > 0) {
            remaining.set(key, left - 1);
            baselinedFindings.push(finding);
        } else {
            newFindings.push(finding);
        }
    }

    const staleCount = [...remaining.values()].reduce((sum, left) => sum + left, 0);

    return { newFindings, baselinedFindings, staleCount, parseMismatch: false };
}

/**
 * Splits TypeScript findings into new vs baselined. `regexCount` is the
 * independent counter; a disagreement means the parser missed a finding, so the
 * baseline is not applied (every finding is reported as new).
 */
export function diffTypeScript(
    findings: TypeScriptFinding[],
    entries: BaselineTsEntry[],
    basePath: string,
    regexCount: number,
): BaselineSplit<TypeScriptFinding> {
    if (findings.length !== regexCount) {
        return { newFindings: [...findings], baselinedFindings: [], staleCount: 0, parseMismatch: true };
    }

    return splitByBaseline(
        findings,
        entries,
        basePath,
        (finding) => finding.code,
        (entry) => entry.code,
    );
}

/**
 * Splits ESLint findings into new vs baselined. Only error-severity findings
 * are baselined (warnings never fail the check), but the parse count is checked
 * against all problems so the regex-counter safety net stays honest.
 */
export function diffEslint(
    findings: EslintFinding[],
    entries: BaselineEslintEntry[],
    basePath: string,
    regexCount: number,
): BaselineSplit<EslintFinding> {
    const errors = findings.filter((finding) => finding.severity === 'error');

    if (findings.length !== regexCount) {
        return { newFindings: errors, baselinedFindings: [], staleCount: 0, parseMismatch: true };
    }

    return splitByBaseline(
        errors,
        entries,
        basePath,
        (finding) => finding.rule,
        (entry) => entry.rule,
    );
}

/** Groups findings by plugin-relative file + id + message with a count, sorted canonically. */
function aggregate<F extends { file: string; message: string }>(
    findings: F[],
    basePath: string,
    idOf: (finding: F) => string,
): Array<{ file: string; id: string; message: string; count: number }> {
    const entries = new Map<string, { file: string; id: string; message: string; count: number }>();

    for (const finding of findings) {
        const file = toBaselineRelative(finding.file, basePath);
        const id = idOf(finding);
        const key = `${file} ${id} ${finding.message}`;
        const existing = entries.get(key);

        if (existing) {
            existing.count += 1;
        } else {
            entries.set(key, { file, id, message: finding.message, count: 1 });
        }
    }

    return [...entries.values()].sort(
        (left, right) =>
            left.file.localeCompare(right.file) ||
            left.id.localeCompare(right.id) ||
            left.message.localeCompare(right.message),
    );
}

function aggregateTs(findings: TypeScriptFinding[], basePath: string): BaselineTsEntry[] {
    return aggregate(findings, basePath, (finding) => finding.code).map(({ file, id, message, count }) => ({
        file,
        code: id,
        message,
        count,
    }));
}

/**
 * Builds a baseline from the current findings — grouped by identity with a
 * count, stored plugin-relative, and canonically sorted so committed baselines
 * do not churn across machines or branches. Only error-severity ESLint findings
 * are recorded (warnings never fail the check).
 */
export function buildBaseline(
    findings: { typescript: TypeScriptFinding[]; typescriptSpecs: TypeScriptFinding[]; eslint: EslintFinding[] },
    basePath: string,
): FindingsBaseline {
    return {
        version: 1,
        typescript: aggregateTs(findings.typescript, basePath),
        typescriptSpecs: aggregateTs(findings.typescriptSpecs, basePath),
        eslint: aggregate(
            findings.eslint.filter((finding) => finding.severity === 'error'),
            basePath,
            (finding) => finding.rule,
        ).map(({ file, id, message, count }) => ({ file, rule: id, message, count })),
    };
}

/**
 * Serializes a baseline with the ownership marker as the first property (line 2
 * of the pretty JSON), so JSON.parse ignores it while isGeneratedContent still
 * recognizes the file as tool-owned — a human-written baseline lacking the
 * marker is then protected as a conflict instead of being overwritten.
 */
export function serializeBaseline(baseline: FindingsBaseline, commands: ToolingCommands = DEFAULT_TOOLING_COMMANDS): string {
    return `${JSON.stringify(
        {
            '//': `${GENERATED_MARKER} — recorded findings; refresh with ${commands.check} -- --update-baseline`,
            ...baseline,
        },
        null,
        4,
    )}\n`;
}

/** Writes a project's baseline, or null when the project cannot carry one (vendor / non-custom-plugins). */
export function writeBaselineFile(
    projectRoot: string,
    project: BaselineProject,
    baseline: FindingsBaseline,
    dryRun = false,
    commands: ToolingCommands = DEFAULT_TOOLING_COMMANDS,
): WriteResult | null {
    const file = baselineFilePath(projectRoot, project);

    if (!file) {
        return null;
    }

    return writeManagedFile(file, serializeBaseline(baseline, commands), dryRun);
}

/**
 * `--update-baseline` for one extension: records its current findings. Refuses
 * when a stream did not complete or a parser disagreed with its counter (a
 * partial baseline would hide real debt). Type-surface diagnostics outside the
 * extension root are warned about, never recorded.
 */
export function recordProjectBaseline(
    result: ExtensionCheckResult,
    projectRoot: string,
    commands: ToolingCommands = DEFAULT_TOOLING_COMMANDS,
): { baselineUpdates: string[]; fatalDiagnostics: string[]; warnings: string[] } {
    const { project, typescript, typescriptSpecs, eslint } = result;
    const outcome = { baselineUpdates: [] as string[], fatalDiagnostics: [] as string[], warnings: [] as string[] };

    // Recording nothing silently let --update-baseline read as success while
    // the very next plain run failed again on the same findings.
    if (!canHoldBaseline(project)) {
        outcome.warnings.push(
            project.vendor
                ? `${project.name} is vendor-installed — no baseline was recorded; its findings are ` +
                      'already non-fatal unless --strict-vendor.'
                : `${project.name}: baselines are only supported under custom/plugins/ — ` +
                      `${project.basePath} cannot record one, so its findings keep failing the check.`,
        );

        return outcome;
    }

    const incomplete = incompleteStreams(result);
    const parserMismatch = [typescript, typescriptSpecs, eslint].some((run) => run.parseMismatch === true);

    if (incomplete.length > 0 || parserMismatch) {
        outcome.fatalDiagnostics.push(
            `${project.name}: baseline not updated — ` +
                (parserMismatch
                    ? 'native and structured finding counts disagree.'
                    : `${incomplete.join(', ')} did not complete.`),
        );

        return outcome;
    }

    const inRoot = (finding: TypeScriptFinding): boolean => toPosix(finding.file).startsWith(`${project.basePath}/`);
    const findings = {
        typescript: (typescript.typeScriptFindings ?? parseTypeScriptFindings(typescript.output)).filter(inRoot),
        typescriptSpecs: (typescriptSpecs.typeScriptFindings ?? parseTypeScriptFindings(typescriptSpecs.output)).filter(
            inRoot,
        ),
        eslint: eslint.eslintFindings ?? parseEslintFindings(eslint.output),
    };
    const surfaceCount = (typescript.surfaceDiagnostics ?? 0) + (typescriptSpecs.surfaceDiagnostics ?? 0);

    if (surfaceCount > 0) {
        outcome.warnings.push(
            `${project.name}: ${surfaceCount} type-surface diagnostic(s) were not baselined — ` +
                'they originate outside the extension and must be fixed, not recorded (they keep failing the check).',
        );
    }

    const recorded =
        findings.typescript.length +
        findings.typescriptSpecs.length +
        findings.eslint.filter((finding) => finding.severity === 'error').length;
    const pruned = (typescript.staleBaseline ?? 0) + (typescriptSpecs.staleBaseline ?? 0) + (eslint.staleBaseline ?? 0);

    // Nothing to record and nothing to prune — do not litter a clean plugin with an empty file.
    if (recorded === 0 && readBaseline(projectRoot, project) === null) {
        return outcome;
    }

    const write = writeBaselineFile(projectRoot, project, buildBaseline(findings, project.basePath), false, commands);

    if (write?.state === 'conflict') {
        outcome.fatalDiagnostics.push(
            `${relativePosix(projectRoot, write.file)} is user-owned and not managed by this tool — ` +
                'remove it (or restore the marker) and re-run --update-baseline.',
        );
    } else if (write) {
        outcome.baselineUpdates.push(
            `${relativePosix(projectRoot, write.file)} — ${recorded} recorded` + (pruned > 0 ? `, ${pruned} pruned` : ''),
        );
    }

    return outcome;
}

/** The streams that did not run completely; a skipped TypeScript config affects both programs. */
function incompleteStreams(result: ExtensionCheckResult): string[] {
    const names = new Set<string>();

    if (result.project.targets.some((target) => isUnmanagedConfig(target.tsconfig))) {
        names.add('TypeScript');
        names.add('TS (specs)');
    }

    if (result.project.targets.some((target) => isUnmanagedConfig(target.eslintConfig))) {
        names.add('ESLint');
    }

    const streams = [
        ['TypeScript', result.typescript],
        ['TS (specs)', result.typescriptSpecs],
        ['ESLint', result.eslint],
    ] as const;

    for (const [name, run] of streams) {
        if (['unmanaged', 'blocked', 'tooling-error'].includes(run.status)) {
            names.add(name);
        }
    }

    return [...names];
}
