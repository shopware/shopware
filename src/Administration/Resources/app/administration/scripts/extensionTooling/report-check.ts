/**
 * @sw-package framework
 *
 * Human-readable rendering for `admin:check-extensions`. Pure: takes the silent
 * `CheckExtensionsResult` and returns the full report string. Color is applied
 * via picocolors, which decides support once at import time (FORCE_COLOR, a
 * TTY, or env.CI turn it on; NO_COLOR wins) — CI logs are colored, so the
 * report specs strip ANSI before semantic assertions and
 * report.spec/color.spec.ts covers the colored path. Per-extension technical
 * names are summarized to a count instead of dumping every bundle.
 */

import path from 'path';
import colors from 'picocolors';
import type { CheckExtensionsResult, ExtensionCheckResult, ToolRunResult } from './check-types';
import { describeNextStep } from './report-guidance';
import { renderSkippedTargetLines } from './report-summary';
import { collectSkippedTargets, toolRan } from './check-types';
import type { SkippedTarget } from './check-types';
import { DEFAULT_TOOLING_COMMANDS, deriveExtensionState, toPosix } from './shared';
import type { OwnedConfig, ToolingCommands } from './shared';
import type { EslintFinding } from './baseline';

interface RenderOptions {
    verbose?: boolean;
    /** Print the underlying tool invocation per extension (reproduction escape hatch). */
    showCommands?: boolean;
    /** Whether the run enforced --fail-on-skipped (shapes the skip warning wording). */
    failOnSkipped?: boolean;
    /** Whether --fix was applied this run (adds the fix → baseline handoff hint). */
    fix?: boolean;
    /** Layout-aware command invocations for printed next steps (defaults to the composer scripts). */
    commands?: ToolingCommands;
    /** The project root, to print an extension named via --extension by its absolute folder. */
    projectRoot?: string;
}

function seconds(run: ToolRunResult): string {
    return `${(run.durationMs / 1000).toFixed(1)}s`;
}

function skipReason(tool: string): string {
    return tool === 'TypeScript'
        ? 'own tsconfig does not reach the Shopware type surface'
        : 'own config does not compose the Shopware factory';
}

/** Display token for a tool's config: covered by the root projection, bridged, or skipped. */
function modeLabel(resolution: OwnedConfig | null): string {
    if (resolution === null) {
        return 'managed';
    }

    return resolution.composes ? 'bridged' : 'unmanaged';
}

/** How many findings a block lists by identity before the rest collapse into a count. */
const MAX_LISTED_FINDINGS = 10;

type FindingRef = { file: string; code: string };

/** One labelled, collapsing list of finding identities; empty when there is nothing to list. */
function findingBlock(heading: string, refs: FindingRef[], paint: (text: string) => string): string[] {
    if (refs.length === 0) {
        return [];
    }

    const shown = refs.slice(0, MAX_LISTED_FINDINGS);
    const overflow = refs.length - shown.length;
    const lines = [
        paint(`      ${heading} (${refs.length}):`),
        ...shown.map((ref) => colors.dim(`        ${ref.file} · ${ref.code}`)),
    ];

    if (overflow > 0) {
        lines.push(colors.dim(`        … and ${overflow} more`));
    }

    return lines;
}

/**
 * The two groups the raw tool output cannot express: what has to be fixed, and
 * what a baseline is suppressing. The dump below carries both mixed together in
 * the tool's own order, so on its own it never says which is which.
 *
 * The suppressed list is the only way to see baselined findings again. It shows
 * on a failing run (next to the new ones it must be told apart from) and, under
 * --verbose, on the green run that hid them in the first place.
 */
function findingBlocks(run: ToolRunResult, verbose: boolean): string[] {
    const failed = run.status === 'failed';
    const baselined = failed || verbose ? (run.baselinedFindingRefs ?? []) : [];

    return [
        ...findingBlock('new — must fix to pass', failed ? (run.newFindingRefs ?? []) : [], colors.red),
        ...findingBlock('baselined — suppressed', baselined, colors.dim),
    ];
}

/**
 * Baseline annotations for a tool run: a stale count nudges toward a
 * re-baseline. Empty unless a baseline is in play, and for a run that skipped
 * targets: their entries cannot match, and --update-baseline refuses such an
 * extension.
 */
function baselineNotes(run: ToolRunResult): string[] {
    const count = run.staleBaseline ?? 0;

    if (count === 0 || run.status === 'unmanaged') {
        return [];
    }

    return [
        colors.dim(
            `      ⚠ ${count} baseline ${count === 1 ? 'entry no longer matches' : 'entries no longer match'} — ` +
                'prune with -- --update-baseline',
        ),
    ];
}

function statusLine(tool: string, run: ToolRunResult, resolution: OwnedConfig | null, verbose: boolean): string {
    const label = tool.padEnd(11, ' ');
    const meta = colors.dim(`${modeLabel(resolution)} · ${seconds(run)}`);
    const baselined = run.baselinedFindings ?? 0;

    switch (run.status) {
        case 'passed': {
            // A green run says nothing about what it hid, so the count names the
            // way to see it again — otherwise baselining looks irreversible.
            const hint = verbose ? '' : ' — show with -- --verbose';
            const note = baselined > 0 ? ` ${colors.dim(`(${baselined} baselined${hint})`)}` : '';

            return `${label}${colors.green('✔ passed')}${note}       ${meta}`;
        }
        case 'failed': {
            const newCount = run.newFindings ?? run.findings;
            const text =
                baselined > 0
                    ? `✖ ${newCount || 'some'} new · ${baselined} baselined`
                    : `✖ ${newCount || 'some'} finding(s)`;

            return `${label}${colors.red(text)}  ${meta}`;
        }
        case 'unmanaged':
            return `${label}${colors.yellow('⊘ skipped')} — ${colors.dim(skipReason(tool))}`;
        case 'blocked':
            return `${label}${colors.yellow('⊘ blocked')}     ${colors.dim('(entity schema missing)')}`;
        case 'no-files':
            // An honest empty pass: nothing was checked, say so instead of a
            // bare green that reads as "my code type-checks".
            return tool === 'TypeScript'
                ? `${label}${colors.green('✔ passed')} ${colors.dim('(0 TypeScript files — .js is not type-checked)')}`
                : `${label}${colors.dim('· no lintable files')}`;
        default:
            return `${label}${colors.red('✖ TOOLING ERROR')}  ${colors.dim(seconds(run))}`;
    }
}

function indent(text: string, prefix: string): string {
    return text
        .split('\n')
        .map((line) => `${prefix}${line}`)
        .join('\n');
}

/**
 * `skips` are the targets the row leaves to their own config. `revealsOutput` shows the tool output of a passing
 * run, as --verbose does for every row.
 */
interface ToolRow {
    label: string;
    tool: 'TypeScript' | 'ESLint';
    run: ToolRunResult;
    resolution: OwnedConfig | null;
    skips: SkippedTarget[];
    revealsOutput?: boolean;
}

type ToolSkips = Record<ToolRow['tool'], SkippedTarget[]>;

/** The targets each tool left to their own config. */
function skipsOf(result: ExtensionCheckResult): ToolSkips {
    const skipped = result.skippedTargets ?? collectSkippedTargets(result.project);

    return {
        TypeScript: skipped.filter((entry) => entry.tool === 'TypeScript'),
        ESLint: skipped.filter((entry) => entry.tool === 'ESLint'),
    };
}

/** The rule of the check against the installed Administration, and the one only `--target` switches on. */
const PUBLIC_API_RULES = {
    installed: 'sw-deprecation-rules/no-unknown-public-api',
    target: 'sw-deprecation-rules/no-removed-public-api',
};

function findingsOf(result: ExtensionCheckResult, rule: string): EslintFinding[] {
    return (result.eslint.eslintFindings ?? []).filter((finding) => finding.rule === rule);
}

/**
 * The per-extension status rows, in print order: TypeScript, its spec companion (only when it ran), ESLint. A
 * passing ESLint run shows the warnings of the public API checks, which nothing else prints.
 */
function toolRows(result: ExtensionCheckResult, skips: ToolSkips): ToolRow[] {
    const rows: ToolRow[] = [
        {
            label: 'TypeScript',
            tool: 'TypeScript',
            run: result.typescript,
            resolution: result.tsResolution,
            skips: skips.TypeScript,
        },
    ];

    // The spec program is a companion of the TypeScript run — only shown when it
    // actually ran, if only for some targets (a plugin without specs, an
    // unmanaged config, or a blocked schema is already conveyed by the
    // TypeScript line).
    if (toolRan(result.typescriptSpecs) || result.typescriptSpecs.status === 'tooling-error') {
        rows.push({
            label: 'TS (specs)',
            tool: 'TypeScript',
            run: result.typescriptSpecs,
            resolution: result.tsResolution,
            // The runtime TypeScript row already lists the skips the spec row shares.
            skips: [],
        });
    }

    rows.push({
        label: 'ESLint',
        tool: 'ESLint',
        run: result.eslint,
        resolution: result.eslintResolution,
        skips: skips.ESLint,
        revealsOutput: Object.values(PUBLIC_API_RULES).some((rule) => findingsOf(result, rule).length > 0),
    });

    return rows;
}

function renderCoverageLines(result: ExtensionCheckResult): string[] {
    const lines: string[] = [];

    for (const coverage of result.coverage) {
        lines.push(
            colors.dim(`    target ${coverage.target.technicalNames.join(', ')} · ${coverage.target.sourcePath}`),
            colors.dim(`      runtime: ${coverage.runtimeConfig}`),
            colors.dim(`      specs:   ${coverage.specConfig}`),
            colors.dim(`      eslint:  ${coverage.eslintConfig}`),
        );
    }

    return lines;
}

/** A failed run always shows the tool output; a passing one when asked for, as with --verbose. */
function showsOutput(run: ToolRunResult, wanted: boolean): boolean {
    return run.status === 'failed' || run.status === 'tooling-error' || (wanted && run.status !== 'no-files');
}

/**
 * A vacuous TypeScript pass is not a dead end: point at the one action that
 * turns it into real coverage instead of leaving green-with-asterisk.
 */
function vacuousPassHint({ label, run }: ToolRow): string[] {
    return label === 'TypeScript' && run.status === 'no-files'
        ? [colors.dim('      → rename a .js source to .ts (and add types) to enable type-checking, then re-run.')]
        : [];
}

/**
 * One tool's status row plus everything hanging off it (skip remediation,
 * baseline notes, raw output). `unmanaged` reports whether this row leaves the
 * extension partially unchecked, which drives the trailing per-extension note.
 * A run that skipped some targets shows what it found for the others like any
 * other run.
 */
function renderToolRow(
    result: ExtensionCheckResult,
    row: ToolRow,
    verbose: boolean,
): { lines: string[]; unmanaged: boolean } {
    const { label, tool, run, resolution, skips } = row;
    const unmanaged = run.status === 'unmanaged' || skips.length > 0;
    const lines = [
        `    ${statusLine(label, run, resolution, verbose)}`,
        ...vacuousPassHint(row),
        // Rendered independently of the run status: a failed managed remainder must
        // not swallow the skip remediation for the targets that were not checked.
        ...renderSkippedTargetLines(result.project, tool, skips, verbose),
    ];

    if (run.status === 'unmanaged' && !toolRan(run)) {
        return { lines, unmanaged };
    }

    lines.push(...baselineNotes(run), ...findingBlocks(run, verbose));

    if (showsOutput(run, verbose || row.revealsOutput === true) && run.output.trim() !== '') {
        // Naming what the dump contains keeps it from being read as the fix
        // list: with a baseline in play most of these lines are suppressed.
        if ((run.baselinedFindings ?? 0) > 0) {
            lines.push(colors.dim(`      full ${tool} output (new + ${run.baselinedFindings} baselined):`));
        }

        lines.push(indent(run.output.trim(), '      '));
    }

    return { lines, unmanaged };
}

/** The trailing note for an extension left partially unchecked — its remaining setup step, or why it can't have one. */
function renderUnmanagedNote(result: ExtensionCheckResult, commands: ToolingCommands): string[] {
    const state = deriveExtensionState(result.project);

    if (result.project.vendor || state === 'needs-bridge') {
        return describeNextStep(result.project, commands).map((step) => colors.dim(`      ${step}`));
    }

    if (state === 'platform') {
        return [colors.dim('      platform bundle — its own config decides composition.')];
    }

    return [];
}

function renderReproductionCommands(result: ExtensionCheckResult): string[] {
    return [result.commands.typescript, result.commands.typescriptSpecs, result.commands.eslint]
        .flatMap((commands) => commands ?? [])
        .filter((command) => command)
        .map((command) => colors.dim(`      $ ${command}`));
}

/** The note for a verdict on findings that only cover the targets ESLint did not leave to their own config. */
function partialNote(skippedTargets: number): string {
    return skippedTargets > 0 ? ` (partial: ${skippedTargets} target(s) skipped)` : '';
}

/** What the check against the installed Administration found for the extension, after its findings, if anything. */
function renderInstalledVerdict(result: ExtensionCheckResult, skippedTargets: number): string[] {
    const findings = findingsOf(result, PUBLIC_API_RULES.installed);

    return findings.length === 0
        ? []
        : [
              colors.yellow(
                  `    Installed Administration: ${findings.length} use(s) not found or private${partialNote(skippedTargets)}.`,
              ),
          ];
}

interface TargetVerdict {
    text: string;
    tone: 'ok' | 'warning';
    hint?: string;
}

/** The count of uses the major removes or changes, or `ok`, partial when ESLint left targets to their own config. */
function targetVerdict(result: ExtensionCheckResult, skippedTargets: number, commands: ToolingCommands): TargetVerdict {
    if (!toolRan(result.eslint)) {
        return { text: 'not checked, ESLint did not run', tone: 'warning' };
    }

    const partial = partialNote(skippedTargets);
    const count = findingsOf(result, PUBLIC_API_RULES.target).length;

    if (count > 0) {
        return {
            text: `${count} use(s) removed or changed${partial}.`,
            tone: 'warning',
            hint: `Automatic fixes: ${commands.upgrade}`,
        };
    }

    return { text: `ok${partial}`, tone: partial === '' ? 'ok' : 'warning' };
}

/** What `--target` found for the extension, after its findings. Nothing without `--target`. */
function renderTargetVerdict(
    result: ExtensionCheckResult,
    apiTarget: string | undefined,
    skippedTargets: number,
    commands: ToolingCommands,
): string[] {
    if (apiTarget === undefined) {
        return [];
    }

    const { text, tone, hint } = targetVerdict(result, skippedTargets, commands);
    const paint = tone === 'ok' ? colors.green : colors.yellow;

    return [`    ${paint(`${apiTarget}: ${text}`)}${hint === undefined ? '' : colors.dim(` ${hint}`)}`];
}

function renderExtension(result: ExtensionCheckResult, options: RenderOptions, apiTarget?: string): string[] {
    const verbose = options.verbose === true;
    const commands = options.commands ?? DEFAULT_TOOLING_COMMANDS;
    const location = result.project.vendor
        ? 'vendor'
        : result.project.external && options.projectRoot
          ? toPosix(path.resolve(options.projectRoot, result.project.basePath))
          : result.project.basePath;
    const moduleCount = result.project.technicalNames.length;
    const moduleNote = moduleCount > 1 ? colors.dim(` (${moduleCount} modules)`) : '';
    const lines = [`\n  ${colors.bold(result.project.name)}${moduleNote}  ${colors.dim(location)}`];

    if (verbose) {
        lines.push(...renderCoverageLines(result));
    }

    const skips = skipsOf(result);
    let anyUnmanaged = false;

    for (const row of toolRows(result, skips)) {
        const rendered = renderToolRow(result, row, verbose);

        lines.push(...rendered.lines);
        anyUnmanaged = anyUnmanaged || rendered.unmanaged;
    }

    if (anyUnmanaged) {
        lines.push(...renderUnmanagedNote(result, commands));
    }

    lines.push(
        ...renderInstalledVerdict(result, skips.ESLint.length),
        ...renderTargetVerdict(result, apiTarget, skips.ESLint.length, commands),
    );

    if (options.showCommands === true) {
        lines.push(...renderReproductionCommands(result));
    }

    return lines;
}

function summaryCell(run: ToolRunResult, tool: string): string {
    switch (run.status) {
        case 'passed':
            return (run.baselinedFindings ?? 0) > 0 ? `${run.baselinedFindings} baselined` : 'passed';
        case 'failed':
            return `${(run.newFindings ?? run.findings) || 'some'} finding(s)`;
        case 'unmanaged':
            return 'skipped';
        case 'blocked':
            return 'blocked';
        case 'no-files':
            return tool === 'TypeScript' ? 'passed*' : 'no files';
        default:
            return 'tool error';
    }
}

function renderSummary(results: ExtensionCheckResult[]): string[] {
    if (results.length === 0) {
        return [];
    }

    const headers = [
        'extension',
        'ts',
        'specs',
        'eslint',
    ];
    // Extensions without specs (or with an unmanaged/blocked TS run) get a dash
    // rather than a misleading "passed" in the specs column.
    const specCell = (run: ToolRunResult): string =>
        ['no-files', 'unmanaged', 'blocked'].includes(run.status) ? '—' : summaryCell(run, 'TypeScript');
    const rows = results.map((result) => {
        const skips = skipsOf(result);
        // Partial skips get an explicit suffix — a plain "passed"/"N finding(s)"
        // cell would read as full coverage.
        const withSkipNote = (tool: ToolRow['tool'], cell: string): string => {
            const count = skips[tool].length;

            return count > 0 && cell !== 'skipped' && cell !== 'blocked' ? `${cell} +${count} skipped` : cell;
        };

        return [
            result.project.name,
            withSkipNote('TypeScript', summaryCell(result.typescript, 'TypeScript')),
            specCell(result.typescriptSpecs),
            withSkipNote('ESLint', summaryCell(result.eslint, 'ESLint')),
        ];
    });
    const widths = headers.map((header, column) => Math.max(header.length, ...rows.map((row) => row[column].length)));
    const format = (cells: string[]): string =>
        `  ${cells.map((cell, column) => cell.padEnd(widths[column], ' ')).join('   ')}`;
    const separator = `  ${colors.dim('─'.repeat(widths.reduce((sum, width) => sum + width + 3, 0)))}`;
    const hasVacuousPass = results.some((result) => result.typescript.status === 'no-files');

    return [
        '',
        separator,
        colors.dim(format(headers)),
        ...rows.map((row) => format(row)),
        ...(hasVacuousPass ? [colors.dim('  * no TypeScript files — .js is not type-checked')] : []),
    ];
}

function hasFindings(result: ExtensionCheckResult): boolean {
    return [result.typescript.status, result.typescriptSpecs.status, result.eslint.status].some(
        (status) => status === 'failed' || status === 'tooling-error',
    );
}

interface CheckStats {
    withFindings: number;
    /** Extensions where both tools skipped — a whole extension left unchecked. */
    extensionsSkipped: number;
    /**
     * Individual tool runs that did not happen (unmanaged or blocked), across all
     * extensions. Counts the same three streams as `writableSkipped` and
     * `computeExitCode`'s --fail-on-skipped gate, so the verdict line and the
     * skip warning above it can never state different numbers.
     */
    toolsSkipped: number;
    baselined: number;
    /** Tool runs skipped on writable (non-vendor) extensions — the ones a CI gate must not read as green. */
    writableSkipped: number;
}

function countSkippedRuns(runs: ToolRunResult[]): number {
    return runs.filter((run) => run.status === 'unmanaged' || run.status === 'blocked').length;
}

function summarizeCheck(results: ExtensionCheckResult[]): CheckStats {
    return {
        withFindings: results.filter(hasFindings).length,
        extensionsSkipped: results.filter(
            (extension) => extension.typescript.status === 'unmanaged' && extension.eslint.status === 'unmanaged',
        ).length,
        toolsSkipped: results.reduce(
            (sum, extension) => sum + countSkippedRuns([extension.typescript, extension.typescriptSpecs, extension.eslint]),
            0,
        ),
        baselined: results.reduce(
            (sum, extension) =>
                sum +
                (extension.typescript.baselinedFindings ?? 0) +
                (extension.typescriptSpecs.baselinedFindings ?? 0) +
                (extension.eslint.baselinedFindings ?? 0),
            0,
        ),
        writableSkipped: results
            .filter((extension) => !extension.project.vendor)
            .reduce(
                (sum, extension) =>
                    sum + countSkippedRuns([extension.typescript, extension.typescriptSpecs, extension.eslint]),
                0,
            ),
    };
}

/**
 * Three verdict styles for the final line: green (complete success), yellow
 * (success with writable skips CI should not read as green), red (failure).
 */
function verdictStyle(succeeded: boolean, writableSkipped: number): { paint: (text: string) => string; glyph: string } {
    if (!succeeded) {
        return { paint: colors.red, glyph: '✖' };
    }

    if (writableSkipped > 0) {
        return { paint: colors.yellow, glyph: '⚠' };
    }

    return { paint: colors.green, glyph: '✔' };
}

export function renderCheckReport(result: CheckExtensionsResult, options: RenderOptions = {}): string {
    const lines = [colors.bold(`Administration extension check — ${result.results.length} extension(s)`)];

    // Cause before consequence: a fatal explains every blocked line below it.
    for (const diagnostic of result.fatalDiagnostics) {
        lines.push(colors.red(`\nError: ${diagnostic}`));
    }

    for (const extension of result.results) {
        lines.push(...renderExtension(extension, options, result.apiTarget));
    }

    for (const warning of result.warnings) {
        lines.push(colors.yellow(`\nWarning: ${warning}`));
    }

    if (result.baselineUpdates.length > 0) {
        lines.push('', colors.bold('  Baseline updated'));

        for (const update of result.baselineUpdates) {
            lines.push(colors.dim(`    ${update}`));
        }
    }

    lines.push(...renderSummary(result.results));

    const { withFindings, extensionsSkipped, toolsSkipped, baselined, writableSkipped } = summarizeCheck(result.results);

    if (writableSkipped > 0) {
        const noun = `${writableSkipped} tool run${writableSkipped === 1 ? '' : 's'} on writable extension(s)`;

        lines.push(
            colors.yellow(
                options.failOnSkipped
                    ? `\n⚠ ${noun} were skipped and NOT checked — failing because --fail-on-skipped is set.`
                    : `\n⚠ ${noun} were skipped and NOT checked. Pass --fail-on-skipped to fail CI on this.`,
            ),
        );
    }

    const { paint, glyph } = verdictStyle(result.exitCode === 0, writableSkipped);
    const toolsSkippedNote = toolsSkipped > 0 ? ` (${toolsSkipped} tool${toolsSkipped === 1 ? '' : 's'} skipped)` : '';
    const baselinedNote = baselined > 0 ? ` · ${baselined} baselined` : '';

    lines.push(
        '',
        paint(
            `${glyph} ${result.results.length} checked${toolsSkippedNote} · ${withFindings} with findings${baselinedNote} · ` +
                `${extensionsSkipped} extension${extensionsSkipped === 1 ? '' : 's'} skipped · exit ${result.exitCode}`,
        ),
    );

    // The natural "auto-fix what you can, baseline the rest" flow is two steps
    // (--fix and --update-baseline are mutually exclusive). After a --fix run
    // that still has findings, name the exact follow-up command.
    if (options.fix && withFindings > 0) {
        const commands = options.commands ?? DEFAULT_TOOLING_COMMANDS;

        lines.push(
            '',
            colors.dim(
                '  --fix applied the auto-fixable findings (incl. Shopware sw-* → mt-* deprecation codemods). ' +
                    'Accept the findings that remain as a baseline:',
            ),
            colors.dim(`    ${commands.check} -- --update-baseline`),
        );
    }

    return lines.join('\n');
}
