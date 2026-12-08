/**
 * @sw-package framework
 *
 * Orchestrator and CLI entrypoint of `admin:check-extensions`. The flow: run
 * setup (fresh configs) → select the extensions → probe which configs really
 * compose (check-run) → per extension run vue-tsc and ESLint with the
 * Administration's pinned toolchain (check-run) → optionally record baselines →
 * derive the exit code → print the report. Tool output is passed through as is;
 * parsing only drives exit codes and counts.
 *
 * Severity policy: findings in writable extensions (custom/plugins and in-repo
 * platform bundles) fail the check; findings in vendor/ extensions are reported
 * non-fatally unless --strict-vendor is set. Configs that do not compose the
 * Shopware preset are visibly skipped as "unmanaged", never silently green.
 */

import fs from 'fs';
import os from 'os';
import path from 'path';
import { canHoldBaseline, recordProjectBaseline } from './baseline';
import { createLimiter, runPool } from './check-process';
import { checkProject, probeProjects } from './check-run';
import type { CheckContext, CheckExtensionsOptions, CheckExtensionsResult, ExtensionCheckResult } from './check-types';
import { parseCommandLine, resolveRoots, usageError } from './cli';
import type { CommandSpec } from './cli';
import { renderCheckReport } from './report';
import { resolveCliSelection } from './select';
import { discoverProjects, setupExtensionTooling } from './setup';
import type { SetupExtensionToolingResult } from './setup';
import {
    filterSelectedProjects,
    matchesProjectName,
    normalizeSelection,
    pluginsConfigPath,
    readEslintMajorVersion,
    relativePosix,
    resolveToolingCommands,
} from './shared';
import type { ExtensionToolingProject, SetupWarning, ToolingCommands } from './shared';

export async function checkExtensions(options: CheckExtensionsOptions): Promise<CheckExtensionsResult> {
    const projectRoot = path.resolve(options.projectRoot);
    const administrationRoot = path.resolve(options.administrationRoot);
    const commands = resolveToolingCommands(projectRoot, administrationRoot);
    const setupResult = setupExtensionTooling({ projectRoot, administrationRoot });
    const fatalDiagnostics = setupDiagnostics(setupResult, commands);
    const selected = normalizeSelection(options.only);
    const selection = filterSelectedProjects(setupResult.manifest.projects, selected);
    const warnings = selectedSetupWarnings(setupResult.warnings, setupResult.manifest.projects, selected);

    if (selection.fatalDiagnostic) {
        fatalDiagnostics.push(selection.fatalDiagnostic);
    }

    const maxWorkers = options.maxWorkers ?? Math.max(1, Math.min(4, os.cpus().length - 1));
    const context: CheckContext = {
        projectRoot,
        administrationRoot,
        vueTscPath: path.join(administrationRoot, 'node_modules', 'vue-tsc', 'bin', 'vue-tsc.js'),
        eslintPath: path.join(administrationRoot, 'node_modules', 'eslint', 'bin', 'eslint.js'),
        eslintBaseArguments:
            readEslintMajorVersion(administrationRoot) < 10 ? ['--flag', 'v10_config_lookup_from_file'] : [],
        entitySchemaAvailable: setupResult.manifest.entitySchemaAvailable,
        options,
        commands,
        limit: createLimiter(maxWorkers),
    };

    if (selection.projects.length > 0 && !fs.existsSync(context.vueTscPath)) {
        fatalDiagnostics.push(missingVueTscDiagnostic(projectRoot, administrationRoot, context.vueTscPath));
    }

    const projects = await probeProjects(context, selection.projects, maxWorkers);
    const results = await runPool(
        projects.map((project) => async () => {
            const checked = await checkProject(context, project);

            warnings.push(...checked.warnings);

            return checked.result;
        }),
        maxWorkers,
    );
    const baselineUpdates: string[] = [];

    // A baseline only means something once the full TypeScript surface ran,
    // so nothing is recorded while the entity schema is missing.
    if (options.updateBaseline && context.entitySchemaAvailable) {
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

/** The run-blocking problems setup itself found: a missing schema, user-owned root configs. */
function setupDiagnostics(setupResult: SetupExtensionToolingResult, commands: ToolingCommands): string[] {
    const { manifest } = setupResult;
    const diagnostics: string[] = [];

    if (!manifest.entitySchemaAvailable) {
        diagnostics.push(
            'Entity schema types are missing — entity names cannot be type-checked against this installation, ' +
                `so TypeScript checks were not run. Fix: ${commands.generateSchema}`,
        );
    }

    if (manifest.rootConfigs.tsconfig === 'conflict') {
        diagnostics.push(
            'The root tsconfig.json is user-owned and does not come from this tool — the IDE view and this check ' +
                `may diverge. Fix: integrate the printed references or remove the file and re-run ${commands.setup}`,
        );
    }

    if (manifest.rootConfigs.eslintConfig === 'conflict') {
        diagnostics.push(
            'The root eslint.config.mjs is user-owned and does not come from this tool. Fix: compose the shared ' +
                `factory as printed, or remove the file and re-run ${commands.setup}`,
        );
    }

    return diagnostics;
}

function missingVueTscDiagnostic(projectRoot: string, administrationRoot: string, vueTscPath: string): string {
    const administrationRelative = relativePosix(projectRoot, administrationRoot);
    // A Composer/Flex install ships the Administration under vendor/ without
    // node_modules, and the monorepo's `composer init:js` does not exist there.
    const fix = administrationRelative.startsWith('vendor/')
        ? `Fix: run "npm ci" in ${administrationRelative}`
        : 'Fix: composer init:js';

    return `vue-tsc is not installed in the Administration (${relativePosix(projectRoot, vueTscPath)}). ${fix}`;
}

/**
 * Setup runs over every installed extension, so its per-extension warnings are
 * filtered to the selection. Project-global warnings (a missing entity schema,
 * a missing host module) carry no extension and always stay.
 */
export function selectedSetupWarnings(
    warnings: SetupWarning[],
    projects: ExtensionToolingProject[],
    selected: string[],
): string[] {
    const isSelected = (extension: string): boolean =>
        projects.some((project) => project.name === extension && selected.some((name) => matchesProjectName(project, name)));

    return warnings
        .filter((warning) => warning.extension === undefined || selected.length === 0 || isSelected(warning.extension))
        .map((warning) => warning.message);
}

/**
 * The process exit code. Surface diagnostics and broken tools fail even under
 * --update-baseline; ordinary findings are accepted while recording a baseline
 * (only by extensions that can hold one). --fail-on-skipped turns a skipped
 * writable extension into a failure, since a silent exit 0 is a false green in CI.
 */
export function computeExitCode(
    results: ExtensionCheckResult[],
    options: CheckExtensionsOptions,
    hasFatalDiagnostics: boolean,
): number {
    let exitCode = hasFatalDiagnostics ? 1 : 0;

    for (const result of results) {
        const runs = [result.typescript, result.typescriptSpecs, result.eslint];
        const baselineAbsorbs = options.updateBaseline === true && canHoldBaseline(result.project);
        const hasFailure =
            runs.some((run) => (run.surfaceDiagnostics ?? 0) > 0 || run.status === 'tooling-error') ||
            (!baselineAbsorbs && runs.some((run) => run.status === 'failed'));

        if (hasFailure && (!result.project.vendor || options.strictVendor)) {
            exitCode = 1;
        }

        if (
            options.failOnSkipped &&
            !result.project.vendor &&
            runs.some((run) => run.status === 'unmanaged' || run.status === 'blocked')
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

/** Runs the check command; returns the process exit code (0 ok, 1 findings/error, 2 usage error). */
export async function runCheckCli(argv: string[]): Promise<number> {
    const parsed = parseCommandLine(argv, CHECK_COMMAND);

    if (typeof parsed === 'number') {
        return parsed;
    }

    const roots = resolveRoots(parsed, CHECK_COMMAND);

    if (typeof roots === 'number') {
        return roots;
    }

    const { projectRoot, administrationRoot } = roots;
    const maxWorkersValue = parsed.values['--max-workers'];
    const maxWorkers = maxWorkersValue === undefined ? undefined : Number(maxWorkersValue);

    if (maxWorkers !== undefined && (!Number.isInteger(maxWorkers) || maxWorkers < 1)) {
        return usageError(CHECK_COMMAND, `--max-workers must be a positive integer, got "${maxWorkersValue}".`);
    }

    if (parsed.flags.has('--update-baseline') && parsed.flags.has('--fix')) {
        return usageError(
            CHECK_COMMAND,
            '--update-baseline and --fix are mutually exclusive — fix first, then record the baseline.',
        );
    }

    const selection = await resolveCliSelection({
        only: parsed.values['--only'],
        all: parsed.flags.has('--all'),
        candidates: () => discoverProjects(projectRoot, administrationRoot, pluginsConfigPath(projectRoot)),
        messages: {
            title: 'Select extensions to check (vue-tsc + ESLint):',
            empty: 'No Administration extensions discovered.',
            fallback: 'Not an interactive terminal and no selection given — checking all extensions.',
        },
    });

    if (!selection) {
        return 0;
    }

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
            commands: resolveToolingCommands(projectRoot, administrationRoot),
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
