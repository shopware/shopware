/**
 * @sw-package framework
 *
 * Shared generator context for the extension-tooling setup pipeline. Every
 * generation step receives the same mutable {@link GeneratorContext} and books
 * its writes through {@link record}, so the orchestrator can render one
 * portable, project-root-relative view of everything that was (or would be)
 * created, updated, skipped, or deleted.
 */

import path from 'path';
import { relativePosix } from './shared';
import type { ManagedFileState, ManifestFileState, SetupWarning, ToolingCommands, WriteResult } from './shared';

/** The two files an extension program compiles against: the preset with the host paths and the type entry. */
export interface TypeSurface {
    preset: string;
    entry: string;
}

export interface GeneratorContext {
    projectRoot: string;
    /** The Administration whose types and entity schema extensions are checked against. */
    administrationRoot: string;
    /** The Administration running the tooling: its node_modules provide TypeScript, vue-tsc and ESLint. */
    toolingAdministrationRoot: string;
    /** The extension-tooling folder of the Administration running the tooling. */
    toolingRoot: string;
    typeSurface: TypeSurface;
    dryRun: boolean;
    /** Layout-aware invocations used in generated-file comments and printed guidance. */
    commands: ToolingCommands;
    writes: WriteResult[];
    staleFiles: string[];
    warnings: SetupWarning[];
    instructions: string[];
}

/** Books a warning; pass `extension` whenever the warning is about one extension rather than the project. */
export function warn(context: GeneratorContext, message: string, extension?: string): void {
    context.warnings.push(extension === undefined ? { message } : { message, extension });
}

/** Books a warning that only affects type-checking or linting, such as a missing entity schema. */
export function warnTypeCheckOrLint(context: GeneratorContext, message: string, extension?: string): void {
    context.warnings.push({
        message,
        ...(extension === undefined ? {} : { extension }),
        typeCheckOrLintOnly: true,
    });
}

export function record(context: GeneratorContext, result: WriteResult): ManagedFileState {
    // Reported project-root-relative so every consumer renders portable paths.
    context.writes.push({
        ...result,
        file: path.isAbsolute(result.file) ? relativePosix(context.projectRoot, result.file) : result.file,
    });

    return result.state;
}

export function toManifestState(state: ManagedFileState): ManifestFileState {
    return state === 'conflict' || state === 'skipped' ? state : 'managed';
}
