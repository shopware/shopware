/**
 * @sw-package framework
 *
 * Rendering for `admin:upgrade-extensions`. Pure: takes the run result and
 * returns the human-readable report, colored via picocolors, or the document
 * that `--json` prints for programs such as shopware-cli.
 */

import path from 'path';
import colors from 'picocolors';
import { toPosix } from './shared';
import type { ToolingCommands } from './shared';
import { availableTargets } from './upgrade-codemods';
import type { Codemod } from './upgrade-codemods';
import type { CodemodReport, CodemodSpot, ExtensionUpgrade, UpgradeExtensionsResult } from './upgrade';

const TITLE_WIDTH = 36;

function plural(count: number, singular: string, pluralForm = `${singular}s`): string {
    return `${count} ${count === 1 ? singular : pluralForm}`;
}

function isEmptyRow(report: CodemodReport): boolean {
    return (report.enabled || !report.codemod.optIn) && report.changes === 0 && report.manual.length === 0;
}

function renderCodemodRow(report: CodemodReport, write: boolean): string {
    const { codemod, changes, files, manual } = report;
    const title = codemod.title.padEnd(TITLE_WIDTH, ' ');
    const manualNote = manual.length > 0 ? `${plural(manual.length, 'spot needs', 'spots need')} manual work` : '';

    if (!report.enabled) {
        const detail =
            changes > 0
                ? `${plural(changes, 'component')} can be converted, add --with=${codemod.id}`
                : `opt-in, nothing to convert`;

        return `  ${colors.dim('○')} ${title}${colors.dim(detail)}`;
    }

    if (changes === 0 && manual.length === 0) {
        return `  ${colors.dim('·')} ${title}${colors.dim('nothing to change')}`;
    }

    let detail: string;

    if (codemod.kind === 'sfc-migration') {
        detail = write
            ? `${plural(changes, '.vue draft')} written, originals still registered`
            : `${plural(changes, 'component')} can be converted`;
    } else if (codemod.action === 'todo') {
        if (changes === 0) {
            detail = '';
        } else {
            detail = write ? `${plural(changes, 'TODO')} written` : plural(changes, 'spot gets a TODO', 'spots get a TODO');
        }
    } else {
        detail = changes > 0 ? `${plural(changes, 'change')} in ${plural(files, 'file')}` : '';
    }

    const parts = [detail, manualNote].filter((part) => part !== '').join(', ');

    return manual.length > 0 ? `  ${colors.yellow('!')} ${title}${parts}` : `  ${colors.green('✔')} ${title}${parts}`;
}

function renderExtension(extension: ExtensionUpgrade, result: UpgradeExtensionsResult): string[] {
    const lines = [`${colors.bold(extension.name)}  ${colors.dim(extension.basePath)}`];

    if (extension.skipped) {
        lines.push(colors.dim(`  skipped: ${extension.skipped}`));

        return lines;
    }

    const empty = extension.codemods.filter(isEmptyRow);

    lines.push(
        ...extension.codemods
            .filter((report) => !isEmptyRow(report) && !report.tooNew)
            .map((report) => renderCodemodRow(report, result.write)),
    );

    if (empty.length > 0) {
        const label = empty.length === extension.codemods.length ? 'codemods' : 'more codemods';

        lines.push(`  ${colors.dim('·')} ${colors.dim(`${empty.length} ${label} found nothing to change`)}`);
    }

    const tooNew = extension.codemods.filter((report) => report.tooNew);

    if (tooNew.length > 0) {
        lines.push('', colors.yellow(`  Left out, needs a newer Shopware than ${result.minVersion}:`));

        for (const { codemod, changedSpots, manual } of tooNew) {
            // A spot that would only get a codemod comment is in both lists and counts once.
            const spots = new Set([...changedSpots, ...manual].map((spot) => JSON.stringify(spotJson(spot))));

            lines.push(
                `    ${codemod.title.padEnd(TITLE_WIDTH - 1, ' ')} needs ${codemod.since}, ${plural(spots.size, 'spot')}`,
            );
        }
    }

    const manual = extension.codemods.filter((report) => report.enabled).flatMap((report) => report.manual);

    if (manual.length > 0) {
        lines.push('', colors.yellow('  Needs manual work:'));

        for (const spot of manual) {
            const location = spot.line === undefined ? spot.file : `${spot.file}:${spot.line}:${spot.column ?? 1}`;

            lines.push(`    ${colors.dim(location)}  ${spot.message}`);
        }
    }

    for (const warning of extension.warnings) {
        lines.push(colors.yellow(`  ! ${warning}`));
    }

    for (const error of extension.errors) {
        lines.push(colors.red(`  ✖ ${error}`));
    }

    return lines;
}

/** Quotes a value for a POSIX shell when it holds more than path characters, e.g. a folder name with a space. */
function shellValue(value: string): string {
    return /^[\w./:@,+-]+$/.test(value) ? value : `'${value.replace(/'/g, "'\\''")}'`;
}

function commandArguments(result: UpgradeExtensionsResult, names: string[], write: boolean): string {
    const selection =
        result.extensionPaths.length > 0
            ? result.extensionPaths.map((extensionPath) => `--extension=${shellValue(extensionPath)}`)
            : [`--only=${names.join(',')}`];

    return [
        ...selection,
        `--target=${result.target}`,
        ...(result.minVersion === undefined ? [] : [`--min-version=${result.minVersion}`]),
        ...(result.optIns.length > 0 ? [`--with=${result.optIns.join(',')}`] : []),
        ...(write ? ['--write'] : []),
    ].join(' ');
}

/**
 * `commands` is absent for a run outside a shop (`--extension` without a project root): no composer script or
 * bin/console command exists there, so the hints only name the options.
 */
export function renderUpgradeReport(result: UpgradeExtensionsResult, commands?: ToolingCommands): string {
    const mode = result.write ? 'writing' : 'dry run';
    const lowest = result.minVersion === undefined ? '' : ` · lowest version ${result.minVersion}`;
    const lines = [colors.dim(`Administration codemods · target ${result.target}${lowest} · ${mode}`), ''];

    if (result.fatalDiagnostics.length > 0) {
        lines.push(...result.fatalDiagnostics.map((diagnostic) => colors.red(`✖ ${diagnostic}`)));

        return lines.join('\n');
    }

    const upgraded = result.extensions.filter((extension) => !extension.skipped);

    if (result.extensions.length === 0) {
        lines.push('No writable Administration extensions discovered.');

        return lines.join('\n');
    }

    for (const extension of result.extensions) {
        lines.push(...renderExtension(extension, result), '');
    }

    const applied = upgraded.flatMap((extension) => extension.codemods.filter((report) => report.enabled));
    const changes = applied.reduce((sum, report) => sum + report.changes, 0);
    const files = upgraded.reduce((sum, extension) => sum + extension.changedFiles.length, 0);
    const manual = applied.reduce((sum, report) => sum + report.manual.length, 0);
    const names = upgraded.map((extension) => extension.name);

    if (changes === 0) {
        const leftOut = upgraded.some((extension) => extension.codemods.some((report) => report.tooNew));

        lines.push(
            colors.cyan(
                manual > 0
                    ? `Nothing to rewrite automatically for ${result.target}. Fix the spots above by hand.`
                    : `Nothing to change for ${result.target}${leftOut ? ` that runs on ${result.minVersion}` : ''}.`,
            ),
        );

        return lines.join('\n');
    }

    if (!result.write) {
        lines.push(
            colors.cyan('Dry run, nothing was written.'),
            colors.dim(
                commands
                    ? `Apply with: ${commands.upgrade} -- ${commandArguments(result, names, true)}`
                    : 'Apply with: the same command plus --write',
            ),
        );

        return lines.join('\n');
    }

    const wroteDrafts = applied.some((report) => report.codemod.kind === 'sfc-migration' && report.changes > 0);

    lines.push(
        colors.cyan(`Wrote ${plural(changes, 'change')} in ${plural(files, 'file')}.`),
        colors.dim(
            wroteDrafts
                ? 'Review them with: git diff, and git status for the new .vue drafts'
                : 'Review them with: git diff',
        ),
    );

    // After --skip-git-check, git clean could also delete files that existed before the run.
    if (!result.skipGitCheck) {
        lines.push(colors.dim('In each extension folder, undo them with: git checkout . && git clean -f'));
    }

    // The check command finds extensions through var/plugins.json only, so it cannot follow a run via --extension.
    if (commands && result.extensionPaths.length === 0) {
        lines.push(colors.dim(`Next: ${commands.check} -- --only=${names.join(',')}`));
    }

    return lines.join('\n');
}

export function renderCodemodList(codemods: Codemod[]): string {
    const lines: string[] = [];

    const row = (codemod: Codemod, indent: string) => {
        const note = codemod.optIn ? colors.dim(`opt-in, --with=${codemod.id}`) : colors.dim(codemod.id);

        // Grouped rows sit two columns deeper; the notes stay aligned and keep at least one space of distance.
        return `${indent}${codemod.title.padEnd(TITLE_WIDTH + 1 - indent.length, ' ')} ${note}`;
    };

    for (const target of availableTargets(codemods)) {
        const ofTarget = codemods.filter((candidate) => candidate.target === target);
        const groups = [...new Set(ofTarget.map((codemod) => codemod.group).filter((group) => group !== undefined))];

        lines.push(colors.bold(`Shopware ${target}`));

        for (const group of groups) {
            lines.push(`  ${group}`);
            lines.push(...ofTarget.filter((codemod) => codemod.group === group).map((codemod) => row(codemod, '    ')));
        }

        lines.push(...ofTarget.filter((codemod) => codemod.group === undefined).map((codemod) => row(codemod, '  ')));
        lines.push('');
    }

    lines.push(colors.dim('A run for a target also applies the codemods of every earlier target.'));

    return lines.join('\n');
}

/** Bumped when a field of the `--json` documents changes its meaning or goes away; a new field keeps the version. */
const JSON_SCHEMA_VERSION = 1;

interface CodemodJson {
    id: string;
    title: string;
    target: string;
    /** The first Shopware version that runs the code of the codemod. */
    since: string;
    kind: Codemod['kind'];
    action: NonNullable<Codemod['action']>;
    optIn: boolean;
}

/** The document of `--list --json`. */
export interface CodemodListJson {
    schemaVersion: typeof JSON_SCHEMA_VERSION;
    codemods: Array<CodemodJson & { group: string | null }>;
}

interface SpotJson {
    file: string;
    line: number | null;
    column: number | null;
    message: string;
}

/**
 * The document of `--json`. An extension carries its absolute `path`; the files inside it are relative to that path.
 * The run did not apply a codemod with `enabled: false`: an opt-in nobody requested, or one that needs a newer
 * Shopware than `minVersion`. Its counts say what it would change. `tooNew` marks the second kind when it found anything.
 */
export interface UpgradeReportJson {
    schemaVersion: typeof JSON_SCHEMA_VERSION;
    exitCode: number;
    target: string;
    minVersion: string | null;
    write: boolean;
    skipGitCheck: boolean;
    optIns: string[];
    fatalDiagnostics: string[];
    extensions: Array<{
        name: string;
        path: string;
        skipped: string | null;
        codemods: Array<
            CodemodJson & {
                enabled: boolean;
                changes: number;
                files: number;
                changedSpots: SpotJson[];
                manual: SpotJson[];
                tooNew: boolean;
            }
        >;
        changedFiles: string[];
        warnings: string[];
        errors: string[];
    }>;
}

function codemodJson(codemod: Codemod): CodemodJson {
    return {
        id: codemod.id,
        title: codemod.title,
        target: codemod.target,
        since: codemod.since,
        kind: codemod.kind,
        action: codemod.action ?? 'fix',
        optIn: codemod.optIn,
    };
}

export function codemodListJson(codemods: Codemod[]): CodemodListJson {
    return {
        schemaVersion: JSON_SCHEMA_VERSION,
        codemods: codemods.map((codemod) => ({ ...codemodJson(codemod), group: codemod.group ?? null })),
    };
}

function spotJson({ file, line, column, message }: CodemodSpot): SpotJson {
    return { file, line: line ?? null, column: column ?? null, message };
}

/** Every codemod of an extension is in the document, also the ones that found nothing. */
export function upgradeReportJson(result: UpgradeExtensionsResult, projectRoot: string): UpgradeReportJson {
    return {
        schemaVersion: JSON_SCHEMA_VERSION,
        exitCode: result.exitCode,
        target: result.target,
        minVersion: result.minVersion ?? null,
        write: result.write,
        skipGitCheck: result.skipGitCheck,
        optIns: result.optIns,
        fatalDiagnostics: result.fatalDiagnostics,
        extensions: result.extensions.map((extension) => ({
            name: extension.name,
            path: toPosix(path.resolve(projectRoot, extension.basePath)),
            skipped: extension.skipped ?? null,
            codemods: extension.codemods.map((report) => ({
                ...codemodJson(report.codemod),
                enabled: report.enabled,
                changes: report.changes,
                files: report.files,
                changedSpots: report.changedSpots.map(spotJson),
                manual: report.manual.map(spotJson),
                tooNew: report.tooNew,
            })),
            changedFiles: extension.changedFiles,
            warnings: extension.warnings,
            errors: extension.errors,
        })),
    };
}
