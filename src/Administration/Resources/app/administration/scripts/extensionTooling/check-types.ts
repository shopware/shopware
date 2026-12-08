/**
 * @sw-package framework
 *
 * Data model of the extension check: options, per-tool and per-extension
 * results, and the context every tool run shares. A leaf module, so the runners
 * and the report can use the shapes without importing the orchestrator.
 */

import type { AdministrationTarget, ExtensionToolingProject, OwnedConfig, ToolingCommands } from './shared';
import type { EslintFinding, TypeScriptFinding } from './baseline';

/**
 * A tool is "unmanaged" (skipped) only when the extension owns a config that
 * does not compose the Shopware preset. A `null` config means the host-owned
 * root projection covers the root, and a composing config is bridged — both
 * are checked.
 */
export function isUnmanagedConfig(config: OwnedConfig | null): config is OwnedConfig {
    return config !== null && !config.composes;
}

/** A target whose own non-composing config kept a tool from covering it. */
export interface SkippedTarget {
    /** Administration source root relative to the project root (posix). */
    sourcePath: string;
    /** The extension-owned config that caused the skip (project-root-relative posix). */
    configPath: string;
    tool: 'TypeScript' | 'ESLint';
    /** Human sentence explaining why the config does not compose. */
    detail?: string;
}

/**
 * Every skipped target of the project, whether the rest passed or failed. The
 * runtime and spec TypeScript programs share one entry — both use the same config.
 */
export function collectSkippedTargets(project: ExtensionToolingProject): SkippedTarget[] {
    const skipped: SkippedTarget[] = [];

    for (const target of project.targets) {
        const configs = [
            ['TypeScript', target.tsconfig],
            ['ESLint', target.eslintConfig],
        ] as const;

        for (const [tool, config] of configs) {
            if (isUnmanagedConfig(config)) {
                skipped.push({ sourcePath: target.sourcePath, configPath: config.path, tool, detail: config.detail });
            }
        }
    }

    return skipped;
}

export type ToolStatus = 'passed' | 'failed' | 'unmanaged' | 'no-files' | 'blocked' | 'tooling-error';

export interface ToolRunResult {
    status: ToolStatus;
    output: string;
    /** Wall-clock time of this tool's stage, including time queued behind other tool runs of the same check. */
    durationMs: number;
    /** Total findings the tool reported (native count, never baseline-adjusted). */
    findings: number;
    /** Findings not covered by the baseline — the count that drives the exit code. */
    newFindings?: number;
    /** Findings suppressed by a matching baseline entry. */
    baselinedFindings?: number;
    /** Baseline entries that matched nothing this run (prunable via --update-baseline). */
    staleBaseline?: number;
    /** Identities of the new findings, for the report to point at them among the baselined ones. */
    newFindingRefs?: Array<{ file: string; code: string }>;
    /** Identities of the suppressed findings, so a baselined run can name what it hid. */
    baselinedFindingRefs?: Array<{ file: string; code: string }>;
    /** Structured diagnostics retained for safe aggregate baselines across multiple programs. */
    typeScriptFindings?: TypeScriptFinding[];
    eslintFindings?: EslintFinding[];
    /** Whether any native counter disagreed with its structured parser. */
    parseMismatch?: boolean;
    /**
     * TypeScript diagnostics whose file lies outside the extension root — they
     * come from the shared type surface (or a global the extension pulled into
     * it), are always fatal, and are never recorded in the extension baseline.
     */
    surfaceDiagnostics?: number;
}

export interface AdministrationTargetCoverage {
    target: AdministrationTarget;
    /** Effective runtime config; identical canonical paths are executed once. */
    runtimeConfig: string;
    /** Dedicated spec config for this target. */
    specConfig: string;
    /** Effective ESLint config; identical canonical paths are executed once. */
    eslintConfig: string;
}

export interface ExtensionCheckResult {
    project: ExtensionToolingProject;
    /** The first TypeScript config that does not compose, or null when every root is covered. */
    tsResolution: OwnedConfig | null;
    /** The first ESLint config that does not compose, or null when every root is covered. */
    eslintResolution: OwnedConfig | null;
    typescript: ToolRunResult;
    /** The dedicated spec type-check program (jest types, spec files only). */
    typescriptSpecs: ToolRunResult;
    eslint: ToolRunResult;
    /** Reproduction commands for the tool runs that actually happened. */
    commands: { typescript?: string[]; typescriptSpecs?: string[]; eslint?: string[] };
    /** Target/config routing used by this aggregate extension result. */
    coverage: AdministrationTargetCoverage[];
    /** Targets whose own config kept a tool from covering them, regardless of the run status. */
    skippedTargets?: SkippedTarget[];
}

export interface CheckExtensionsOptions {
    projectRoot: string;
    administrationRoot: string;
    only?: string | string[];
    strictVendor?: boolean;
    maxWorkers?: number;
    /** Forward --fix to ESLint (never to vue-tsc). */
    fix?: boolean;
    /** Names passed literally via --only — vendor extensions are only fixed when named here. */
    explicitOnly?: string[];
    /** Record the current findings as the baseline instead of failing on them. */
    updateBaseline?: boolean;
    /** Fail (exit 1) when a writable extension's tool run was skipped/blocked, not only on findings. */
    failOnSkipped?: boolean;
}

export interface CheckExtensionsResult {
    results: ExtensionCheckResult[];
    fatalDiagnostics: string[];
    warnings: string[];
    /** Human lines describing baselines written under --update-baseline. */
    baselineUpdates: string[];
    exitCode: number;
}

export type Limiter = <T>(job: () => Promise<T>) => Promise<T>;

/** What every tool run of one check needs; built once by checkExtensions. */
export interface CheckContext {
    projectRoot: string;
    administrationRoot: string;
    vueTscPath: string;
    eslintPath: string;
    /** Arguments every ESLint call starts with (the v10 config-lookup flag on ESLint 9). */
    eslintBaseArguments: string[];
    entitySchemaAvailable: boolean;
    options: CheckExtensionsOptions;
    commands: ToolingCommands;
    /** Bounds every child process of the run (--max-workers). */
    limit: Limiter;
}

/** Targets that share one (canonical) config path, so that config runs once. */
export interface TargetProgramGroup {
    configPath: string;
    targets: AdministrationTarget[];
}
