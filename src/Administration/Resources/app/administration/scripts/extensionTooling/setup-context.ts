/**
 * @sw-package framework
 *
 * The state every setup step shares: one mutable {@link GeneratorContext} that
 * collects the writes, warnings and instructions of a run, so setup.ts can hand
 * one project-root-relative result to the report.
 */

import path from 'path';
import { GENERATED_MARKER, relativePosix, writeManagedFile } from './shared';
import type { ManagedFileState, ManifestFileState, SetupWarning, ToolingCommands, WriteResult } from './shared';

export interface GeneratorContext {
    projectRoot: string;
    administrationRoot: string;
    toolingRoot: string;
    dryRun: boolean;
    /** Layout-aware invocations used in generated-file comments and printed guidance. */
    commands: ToolingCommands;
    writes: WriteResult[];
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

/** Books a write result with a project-root-relative path, so every consumer renders portable paths. */
export function record(context: GeneratorContext, result: WriteResult): ManagedFileState {
    context.writes.push({
        ...result,
        file: path.isAbsolute(result.file) ? relativePosix(context.projectRoot, result.file) : result.file,
    });

    return result.state;
}

/** Writes a marker-owned file (nothing under --check) and books the result. */
export function writeGenerated(context: GeneratorContext, filePath: string, content: string): ManagedFileState {
    return record(context, writeManagedFile(filePath, content, context.dryRun));
}

/** A generated JSON config: the marker comment (plus an optional ` — note`) on line 1, then the pretty JSON. */
export function generatedJson(value: unknown, note = ''): string {
    return `// ${GENERATED_MARKER}${note === '' ? '' : ` — ${note}`}\n${JSON.stringify(value, null, 4)}\n`;
}

export function toManifestState(state: ManagedFileState): ManifestFileState {
    return state === 'conflict' || state === 'skipped' ? state : 'managed';
}
