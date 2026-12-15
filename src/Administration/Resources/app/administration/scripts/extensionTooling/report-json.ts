/**
 * @sw-package framework
 *
 * @experimental stableVersion:v6.8.0 feature:ADMIN_EXTENSION_TOOLING
 *
 * The `--format=json` reports of setup, check, test and upgrade: one document
 * per run on stdout, for tools like shopware-cli that wrap the commands. Every
 * document carries `schemaVersion`, `command` and `exitCode`. An extension is
 * given by name and absolute `path`; file paths inside it are relative to that
 * path, every other file path is absolute. A warning is `{ message, extension? }`.
 */

import path from 'path';
import { parseEslintFindings, parseTypeScriptFindings } from './check-parsing';
import type { CheckExtensionsResult, ExtensionCheckResult, ToolRunResult } from './check-types';
import type { SetupExtensionToolingResult } from './setup';
import { toPosix } from './shared';
import type { ExtensionToolingProject, OwnedConfig } from './shared';
import type { TestExtensionsResult } from './test';
import type { Codemod } from './upgrade-codemods';
import type { UpgradeExtensionsResult } from './upgrade';

/** Bumped when a field changes meaning or goes away; new fields keep the version. */
const SCHEMA_VERSION = 1;

type Command = 'setup' | 'check' | 'test' | 'upgrade';

/** A path the tools print relative to the project root, made absolute. */
function absolute(projectRoot: string, projectRelative: string): string {
    return toPosix(path.resolve(projectRoot, projectRelative));
}

/**
 * A project-relative path made relative to the extension, or absolute when it
 * lies outside of it, such as a diagnostic in the Administration's type surface.
 */
function inExtension(projectRoot: string, basePath: string, projectRelative: string): string {
    const file = toPosix(projectRelative);
    const prefix = `${basePath}/`;

    return file.startsWith(prefix) ? file.slice(prefix.length) : absolute(projectRoot, file);
}

function configJson(projectRoot: string, basePath: string, config: OwnedConfig | null) {
    return config === null
        ? null
        : {
              path: inExtension(projectRoot, basePath, config.path),
              composes: config.composes,
              ...(config.detail === undefined ? {} : { detail: config.detail }),
          };
}

function extensionJson(projectRoot: string, project: ExtensionToolingProject) {
    return {
        name: project.name,
        path: absolute(projectRoot, project.basePath),
        technicalNames: project.technicalNames,
        vendor: project.vendor,
        sources: project.targets.map((target) => ({
            path: inExtension(projectRoot, project.basePath, target.sourcePath),
            tsconfig: configJson(projectRoot, project.basePath, target.tsconfig),
            eslintConfig: configJson(projectRoot, project.basePath, target.eslintConfig),
        })),
    };
}

/** The document of a run that ended in an unexpected error, so a wrapper still gets JSON. */
export function failureJson(command: Command, error: unknown) {
    return {
        schemaVersion: SCHEMA_VERSION,
        command,
        exitCode: 1,
        fatalDiagnostics: [error instanceof Error ? error.message : String(error)],
    };
}

export function setupReportJson(result: SetupExtensionToolingResult, projectRoot: string, exitCode: number) {
    return {
        schemaVersion: SCHEMA_VERSION,
        command: 'setup' as const,
        exitCode,
        changed: result.changed,
        entitySchemaAvailable: result.manifest.entitySchemaAvailable,
        publicApi: result.manifest.publicApi ?? null,
        extensions: result.manifest.projects.map((project) => extensionJson(projectRoot, project)),
        writes: result.writes.map((write) => ({ file: absolute(projectRoot, write.file), state: write.state })),
        staleFiles: result.staleFiles.map((file) => absolute(projectRoot, file)),
        warnings: result.warnings.map((warning) => ({
            message: warning.message,
            ...(warning.extension === undefined ? {} : { extension: warning.extension }),
        })),
        instructions: result.instructions,
    };
}

/** Tool output is only kept where it explains a run without diagnostics, such as a crash or a skip. */
const STATUSES_WITH_OUTPUT = new Set(['tooling-error', 'blocked', 'unmanaged']);

function toolJson(run: ToolRunResult, projectRoot: string, basePath: string, tool: 'typescript' | 'eslint') {
    const position = (finding: { line?: number; column?: number }) => ({
        ...(finding.line === undefined ? {} : { line: finding.line }),
        ...(finding.column === undefined ? {} : { column: finding.column }),
    });
    const diagnostics =
        tool === 'typescript'
            ? (run.typeScriptFindings ?? parseTypeScriptFindings(run.output)).map((finding) => ({
                  file: inExtension(projectRoot, basePath, finding.file),
                  ...position(finding),
                  code: finding.code,
                  severity: 'error' as const,
                  message: finding.message,
              }))
            : (run.eslintFindings ?? parseEslintFindings(run.output)).map((finding) => ({
                  file: inExtension(projectRoot, basePath, finding.file),
                  ...position(finding),
                  rule: finding.rule,
                  severity: finding.severity,
                  message: finding.message,
              }));

    return {
        status: run.status,
        ...(run.status === 'unmanaged' && run.partial ? { partial: true } : {}),
        durationMs: run.durationMs,
        findings: run.findings,
        newFindings: run.newFindings ?? run.findings,
        baselinedFindings: run.baselinedFindings ?? 0,
        ...(run.staleBaseline === undefined ? {} : { staleBaseline: run.staleBaseline }),
        ...(run.surfaceDiagnostics === undefined ? {} : { surfaceDiagnostics: run.surfaceDiagnostics }),
        diagnostics,
        ...(STATUSES_WITH_OUTPUT.has(run.status) && run.output.trim() !== '' ? { output: run.output } : {}),
    };
}

function checkResultJson(result: ExtensionCheckResult, projectRoot: string) {
    const { basePath } = result.project;

    return {
        ...extensionJson(projectRoot, result.project),
        tools: {
            typescript: toolJson(result.typescript, projectRoot, basePath, 'typescript'),
            typescriptSpecs: toolJson(result.typescriptSpecs, projectRoot, basePath, 'typescript'),
            eslint: toolJson(result.eslint, projectRoot, basePath, 'eslint'),
        },
        skippedTargets: (result.skippedTargets ?? []).map((skipped) => ({
            tool: skipped.tool,
            source: inExtension(projectRoot, basePath, skipped.sourcePath),
            config: inExtension(projectRoot, basePath, skipped.configPath),
            ...(skipped.detail === undefined ? {} : { detail: skipped.detail }),
        })),
        commands: result.commands,
    };
}

export function checkReportJson(result: CheckExtensionsResult, projectRoot: string) {
    return {
        schemaVersion: SCHEMA_VERSION,
        command: 'check' as const,
        exitCode: result.exitCode,
        apiTarget: result.apiTarget ?? null,
        fatalDiagnostics: result.fatalDiagnostics,
        warnings: result.warnings.map((message) => ({ message })),
        baselineUpdates: result.baselineUpdates,
        extensions: result.results.map((extension) => checkResultJson(extension, projectRoot)),
    };
}

export function testReportJson(result: TestExtensionsResult, projectRoot: string) {
    return {
        schemaVersion: SCHEMA_VERSION,
        command: 'test' as const,
        exitCode: result.exitCode,
        fatalDiagnostics: result.fatalDiagnostics,
        warnings: result.setupWarnings.map((message) => ({ message })),
        runs: result.runs.map((run) => ({
            extension: run.extension,
            config: absolute(projectRoot, run.config),
            exitCode: run.exitCode,
            ...(run.testCount === undefined ? {} : { testCount: run.testCount }),
            ownJest: run.ownJest === true,
            nonFatal: run.nonFatal === true,
            failures: (run.failures ?? []).map((failure) => ({ ...failure, file: toPosix(failure.file) })),
        })),
        notRunnable: result.notRunnable.map((config) => ({
            extension: config.extension,
            config: absolute(projectRoot, config.config),
            installDirectory: absolute(projectRoot, config.installDirectory),
            installCommand: config.installCommand,
            failsRun: config.failsRun,
        })),
        withoutConfig: result.withoutConfig,
    };
}

function codemodJson(codemod: Codemod) {
    return {
        id: codemod.id,
        title: codemod.title,
        target: codemod.target,
        kind: codemod.kind,
        optIn: codemod.optIn,
        action: codemod.action ?? 'fix',
        ...(codemod.kind === 'eslint' ? { rule: codemod.rule, scope: codemod.scope } : {}),
    };
}

/** `upgrade --list --format=json`: every codemod with the major it prepares for. */
export function codemodListJson(codemods: Codemod[]) {
    return {
        schemaVersion: SCHEMA_VERSION,
        command: 'upgrade' as const,
        exitCode: 0,
        codemods: codemods.map(codemodJson),
    };
}

export function upgradeReportJson(result: UpgradeExtensionsResult, projectRoot: string) {
    return {
        schemaVersion: SCHEMA_VERSION,
        command: 'upgrade' as const,
        exitCode: result.exitCode,
        target: result.target,
        write: result.write,
        skipGitCheck: result.skipGitCheck,
        optIns: result.optIns,
        fatalDiagnostics: result.fatalDiagnostics,
        extensions: result.extensions.map((extension) => ({
            name: extension.name,
            path: absolute(projectRoot, extension.basePath),
            ...(extension.skipped === undefined ? {} : { skipped: extension.skipped }),
            codemods: extension.codemods.map((report) => ({
                ...codemodJson(report.codemod),
                enabled: report.enabled,
                changes: report.changes,
                files: report.files,
                manual: report.manual,
            })),
            changedFiles: extension.changedFiles,
            warnings: extension.warnings,
            errors: extension.errors,
        })),
    };
}
