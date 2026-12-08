/**
 * @sw-package framework
 *
 * Child-process runner plus static and live config composition probes for TypeScript and ESLint.
 */

import { execFile } from 'child_process';
import fs from 'fs';
import path from 'path';
import { promisify } from 'util';
import ts from 'typescript';
import { SHIM_DIR_NAME, toPosix } from './shared';
import type { AdministrationTarget, OwnedConfig } from './shared';

const execFileAsync = promisify(execFile);

export const PROCESS_TIMEOUT_MS = 10 * 60 * 1000;
const MAX_BUFFER = 100 * 1024 * 1024;
const MAX_EXTENDS_DEPTH = 3;
const ALIASES_NOTE = ' Own path aliases? Declare them in tsconfig.aliases.json next to your config.';

export const ESLINT_LOAD_FAILED_DETAIL =
    'own ESLint config failed to load — run with --verbose for the underlying error (often an ESLint ' +
    'version or plugin-resolution mismatch).';

const ESLINT_NOT_COMPOSED_DETAIL = 'own ESLint config does not compose the Shopware preset — see setup guidance.';

export interface CommandResult {
    status: number;
    output: string;
    stdout: string;
    stderr: string;
    durationMs: number;
    timedOut: boolean;
}

const joinOutput = (stdout: string | undefined, stderr: string | undefined): string =>
    `${stdout ?? ''}${stderr ? `\n${stderr}` : ''}`.trim();

export async function runCommand(command: string, args: string[], cwd: string): Promise<CommandResult> {
    const startedAt = Date.now();
    try {
        const { stdout, stderr } = await execFileAsync(command, args, {
            cwd,
            timeout: PROCESS_TIMEOUT_MS,
            maxBuffer: MAX_BUFFER,
        });
        return {
            status: 0,
            output: joinOutput(stdout, stderr),
            stdout: stdout ?? '',
            stderr: stderr ?? '',
            durationMs: Date.now() - startedAt,
            timedOut: false,
        };
    } catch (error) {
        const failure = error as NodeJS.ErrnoException & {
            stdout?: string;
            stderr?: string;
            code?: number | string;
            killed?: boolean;
        };
        return {
            status: typeof failure.code === 'number' ? failure.code : 1,
            output: joinOutput(failure.stdout, failure.stderr) || failure.message,
            stdout: failure.stdout ?? '',
            stderr: failure.stderr ?? '',
            durationMs: Date.now() - startedAt,
            timedOut: failure.killed === true,
        };
    }
}

// --- Static config probes (used during setup, no child processes) ---

function isPresetPath(configPath: string): boolean {
    const posix = toPosix(configPath);
    return posix.includes(`/${SHIM_DIR_NAME}/`) || posix.endsWith('extension-tooling/tsconfig.base.json');
}

function parseTsconfig(configPath: string): { config?: Record<string, unknown>; error?: string } {
    try {
        const parsed = ts.parseConfigFileTextToJson(configPath, fs.readFileSync(configPath, 'utf8'));
        if (parsed.error) return { error: ts.flattenDiagnosticMessageText(parsed.error.messageText, ' ') };
        return { config: parsed.config as Record<string, unknown> };
    } catch (error) {
        return { error: error instanceof Error ? error.message : String(error) };
    }
}

function resolveLocalExtends(fromConfigPath: string, specifier: unknown): string | null {
    if (typeof specifier !== 'string' || !specifier.startsWith('.')) return null;
    const resolved = path.resolve(path.dirname(fromConfigPath), specifier);
    return !fs.existsSync(resolved) && fs.existsSync(`${resolved}.json`) ? `${resolved}.json` : resolved;
}

function walkExtendsChain(
    configPath: string,
    config: Record<string, unknown>,
    match: (path: string, cfg?: Record<string, unknown>) => boolean,
    depth = 1,
): boolean {
    if (depth > MAX_EXTENDS_DEPTH) return false;
    const specifiers = Array.isArray(config.extends) ? config.extends : [config.extends];
    return specifiers.some((specifier) => {
        const parentPath = resolveLocalExtends(configPath, specifier);
        if (parentPath === null) return false;
        if (match(parentPath)) return true;
        const parent = parseTsconfig(parentPath).config;
        return parent !== undefined && (match(parentPath, parent) || walkExtendsChain(parentPath, parent, match, depth + 1));
    });
}

export function tsconfigVerdict(absolutePath: string, relativePath: string): OwnedConfig {
    const { config, error } = parseTsconfig(absolutePath);
    if (error || !config) {
        return {
            path: relativePath,
            composes: false,
            detail: error ?? 'the tsconfig does not resolve.',
            reason: 'unreadable',
        };
    }

    const aliasesNote = (config.compilerOptions as { paths?: unknown } | undefined)?.paths ? ALIASES_NOTE : '';
    const reachesPreset = walkExtendsChain(absolutePath, config, (p) => isPresetPath(p));
    if (!reachesPreset) {
        return {
            path: relativePath,
            composes: false,
            detail: `the extends chain does not reach the Shopware preset or a generated ${SHIM_DIR_NAME}/ bridge.${aliasesNote}`,
            reason: 'extends-missing',
        };
    }

    if (config.files !== undefined) {
        return {
            path: relativePath,
            composes: false,
            detail:
                'the tsconfig declares its own "files" array, which replaces the bridge\'s ' +
                `(tsconfig extends semantics) — admin-types.d.ts never enters the program.${aliasesNote}`,
            reason: 'files-override',
        };
    }

    const hasInChain = (key: 'files' | 'include') =>
        config[key] !== undefined || walkExtendsChain(absolutePath, config, (_p, cfg) => cfg?.[key] !== undefined);

    if (!hasInChain('include') && hasInChain('files')) {
        return {
            path: relativePath,
            composes: false,
            detail:
                'the tsconfig declares no "include", and the "files" inherited from the bridge suppresses ' +
                `TypeScript's default "**/*" glob — only admin-types.d.ts enters the program, none of the ` +
                `extension's own sources.${aliasesNote}`,
            reason: 'include-missing',
        };
    }

    return { path: relativePath, composes: true };
}

export function eslintConfigVerdict(absolutePath: string, relativePath: string): OwnedConfig {
    let text = '';
    try {
        text = fs.readFileSync(absolutePath, 'utf8');
    } catch {
        // Unreadable config falls through to non-composing verdict.
    }

    if (text.includes(`${SHIM_DIR_NAME}/eslint.mjs`) || text.includes('extension-tooling/eslint.mjs')) {
        return { path: relativePath, composes: true };
    }

    return {
        path: relativePath,
        composes: false,
        detail: 'the config does not compose the Shopware factory, so the preset rules never apply.',
        reason: 'factory-missing',
    };
}

// --- Live config probes (used during check) ---

export function selectEslintErrorLine(output: string): string {
    const lines = output
        .split(/\r?\n/)
        .map((line) => line.trim())
        .filter(Boolean);
    return (
        lines.find(
            (line) =>
                /^(Error|TypeError|ReferenceError|SyntaxError|RangeError|AggregateError|EvalError|URIError)\b/.test(line) ||
                /\bERR_[A-Z0-9_]+\b/.test(line),
        ) ?? ESLINT_LOAD_FAILED_DETAIL
    );
}

export async function probeTsMode(
    target: AdministrationTarget,
    projectRoot: string,
    administrationRoot: string,
    exec: typeof runCommand = runCommand,
): Promise<OwnedConfig | null> {
    if (!target.tsconfig) return target.tsconfig;
    const relativePath = target.tsconfig.path;
    const tscPath = path.join(administrationRoot, 'node_modules', 'typescript', 'bin', 'tsc');
    const tsconfigPath = path.resolve(projectRoot, relativePath);
    const probe = await exec(
        process.execPath,
        [
            tscPath,
            '--showConfig',
            '--project',
            tsconfigPath,
        ],
        projectRoot,
    );

    if (probe.status !== 0) {
        const firstLine = probe.output.split('\n').find((line) => line.trim() !== '') ?? 'the tsconfig does not resolve.';
        return { path: relativePath, composes: false, detail: firstLine };
    }

    if (probe.output.includes('extension-tooling/admin-types') || probe.output.includes('admin-types.d.ts')) {
        return { path: relativePath, composes: true };
    }

    const verdict = tsconfigVerdict(tsconfigPath, relativePath);
    return verdict.composes
        ? { path: relativePath, composes: false, detail: 'the tsconfig does not reach the Shopware type surface.' }
        : verdict;
}

export async function probeEslintMode(
    target: AdministrationTarget,
    projectRoot: string,
    administrationRoot: string,
    eslintBaseArguments: string[],
    sampleFile: string | null,
    exec: typeof runCommand = runCommand,
): Promise<OwnedConfig | null> {
    if (!target.eslintConfig) return target.eslintConfig;
    const relativePath = target.eslintConfig.path;
    if (!sampleFile) return { path: relativePath, composes: true };

    const eslintPath = path.join(administrationRoot, 'node_modules', 'eslint', 'bin', 'eslint.js');
    const probe = await exec(
        process.execPath,
        [
            eslintPath,
            ...eslintBaseArguments,
            '--print-config',
            sampleFile,
        ],
        projectRoot,
    );

    if (probe.status !== 0) return { path: relativePath, composes: false, detail: selectEslintErrorLine(probe.output) };
    if (probe.output.includes('plugin-rules/no-src-imports')) return { path: relativePath, composes: true };

    const verdict = eslintConfigVerdict(path.resolve(projectRoot, relativePath), relativePath);
    return { path: relativePath, composes: false, detail: verdict.detail ?? ESLINT_NOT_COMPOSED_DETAIL };
}
