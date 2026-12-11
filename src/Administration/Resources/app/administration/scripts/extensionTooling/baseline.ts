/**
 * @sw-package framework
 *
 * Source-file discovery, TypeScript/ESLint output parsing, and PHPStan-style per-extension
 * findings baselines (`.shopware-admin-baseline.json`).
 */

import fs from 'fs';
import path from 'path';
import { DEFAULT_TOOLING_COMMANDS, GENERATED_MARKER, canonicalizePath, toPosix, writeManagedFile } from './shared';
import type { ToolingCommands, WriteResult } from './shared';

export const BASELINE_FILE_NAME = '.shopware-admin-baseline.json';

const LINTABLE_EXTENSIONS = [
    '.ts',
    '.tsx',
    '.vue',
    '.js',
    '.mjs',
    '.cjs',
];
const TYPE_CHECKABLE_EXTENSIONS = ['.ts', '.tsx', '.vue'];
const ESLINT_FILE_HEADER_PATTERN = /\.(ts|tsx|js|jsx|mjs|cjs|vue|twig|html|json)$/;

export interface TypeScriptFinding {
    file: string;
    code: string;
    message: string;
}

export interface EslintFinding {
    file: string;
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
    typescriptSpecs: BaselineTsEntry[];
    eslint: BaselineEslintEntry[];
}

export interface BaselineSplit<F> {
    newFindings: F[];
    baselinedFindings: F[];
    staleCount: number;
    parseMismatch: boolean;
}

interface BaselineProject {
    basePath: string;
    vendor: boolean;
}

// --- Deterministic source file listing ---

function* walkSourceFiles(
    projectRoot: string,
    sourcePaths: string[],
    isMatch: (fileName: string) => boolean,
): Generator<string> {
    for (const sourcePath of sourcePaths) {
        const queue = [path.resolve(projectRoot, sourcePath)];
        while (queue.length > 0) {
            const currentDir = queue.shift() as string;
            if (!fs.existsSync(currentDir)) continue;
            for (const entry of fs
                .readdirSync(currentDir, { withFileTypes: true })
                .sort((a, b) => a.name.localeCompare(b.name))) {
                const entryPath = path.join(currentDir, entry.name);
                if (entry.isDirectory() && entry.name !== 'node_modules') {
                    queue.push(entryPath);
                } else if (entry.isFile() && isMatch(entry.name)) {
                    yield entryPath;
                }
            }
        }
    }
}

const collectSourceFiles = (projectRoot: string, sourcePaths: string[], isMatch: (fileName: string) => boolean): string[] =>
    [...walkSourceFiles(projectRoot, sourcePaths, isMatch)].map(canonicalizePath).sort();

export function findFirstSourceFile(projectRoot: string, sourcePaths: string[]): string | null {
    for (const file of walkSourceFiles(projectRoot, sourcePaths, (name) =>
        LINTABLE_EXTENSIONS.includes(path.extname(name)),
    )) {
        return file;
    }
    return null;
}

export function listTypeCheckableFiles(projectRoot: string, sourcePaths: string[]): string[] {
    return collectSourceFiles(
        projectRoot,
        sourcePaths,
        (name) =>
            TYPE_CHECKABLE_EXTENSIONS.includes(path.extname(name)) &&
            !/\.spec\.(ts|tsx|js)$/.test(name) &&
            !name.endsWith('.d.ts'),
    );
}

export const countTypeCheckableFiles = (projectRoot: string, sourcePaths: string[]): number =>
    listTypeCheckableFiles(projectRoot, sourcePaths).length;

export function listSpecFiles(projectRoot: string, sourcePaths: string[]): string[] {
    return collectSourceFiles(projectRoot, sourcePaths, (name) => /\.spec\.(ts|tsx)$/.test(name));
}

export const countSpecFiles = (projectRoot: string, sourcePaths: string[]): number =>
    listSpecFiles(projectRoot, sourcePaths).length;

// --- Tool output parsing & deduplication ---

export const countTypeScriptFindings = (output: string): number =>
    output.split(/\r?\n/).filter((line) => /error TS\d+:/.test(line)).length;

export function countEslintFindings(output: string): number {
    const match = output.match(/✖ (\d+) problems? \((\d+) errors?, (\d+) warnings?\)/);
    return match ? Number(match[1]) : 0;
}

export function parseTypeScriptFindings(output: string): TypeScriptFinding[] {
    const findings: TypeScriptFinding[] = [];
    for (const line of output.split(/\r?\n/)) {
        const match =
            line.match(/^(.+?)\(\d+,\d+\): error (TS\d+): (.*)$/) ?? line.match(/^(.+?):\d+:\d+ - error (TS\d+): (.*)$/);
        if (match) findings.push({ file: match[1], code: match[2], message: match[3].trim() });
    }
    return findings;
}

export function parseEslintFindings(output: string): EslintFinding[] {
    const findings: EslintFinding[] = [];
    let currentFile: string | null = null;
    let lastFinding: EslintFinding | null = null;

    for (const line of output.split(/\r?\n/)) {
        if (line.trim() === '') {
            lastFinding = null;
            continue;
        }

        const row = line.match(/^\s+\d+:\d+\s+(error|warning)\s+(.+)$/);
        if (row && currentFile) {
            const ruleMatch = row[2].match(/^(.*?)\s{2,}(\S+)$/);
            lastFinding = {
                file: currentFile,
                rule: ruleMatch ? ruleMatch[2] : '',
                message: (ruleMatch ? ruleMatch[1] : row[2]).trim(),
                severity: row[1] as 'error' | 'warning',
            };
            findings.push(lastFinding);
            continue;
        }

        if (!/^\s/.test(line) && ESLINT_FILE_HEADER_PATTERN.test(line.trim())) {
            currentFile = line.trim();
            lastFinding = null;
            continue;
        }

        const continuationRule = line.match(/\s{2,}(\S+)$/);
        if (lastFinding && continuationRule && continuationRule[1].includes('/')) {
            lastFinding.rule = continuationRule[1];
        }
    }

    return findings;
}

export function joinProgramOutputs(outputs: string[]): string {
    const seen = new Set<string>();
    return outputs
        .map((output) => {
            const blocks: string[] = [];
            for (const line of output.split(/\r?\n/)) {
                if (blocks.length === 0 || /error TS\d+:/.test(line)) blocks.push(line);
                else blocks[blocks.length - 1] += `\n${line}`;
            }
            return blocks
                .filter((block) => {
                    const key = block.trim();
                    if (key === '') return true;
                    if (seen.has(key)) return false;
                    seen.add(key);
                    return true;
                })
                .join('\n')
                .trim();
        })
        .filter(Boolean)
        .join('\n\n');
}

export function deduplicateByMaximumMultiplicity<F>(groups: F[][], keyOf: (finding: F) => string): F[] {
    const reps = new Map<string, F>();
    const maxCounts = new Map<string, number>();

    for (const findings of groups) {
        const counts = new Map<string, number>();
        for (const finding of findings) {
            const key = keyOf(finding);
            reps.set(key, reps.get(key) ?? finding);
            counts.set(key, (counts.get(key) ?? 0) + 1);
        }
        for (const [key, count] of counts) {
            maxCounts.set(key, Math.max(maxCounts.get(key) ?? 0, count));
        }
    }

    return [...maxCounts.entries()].flatMap(([key, count]) => Array.from({ length: count }, () => reps.get(key) as F));
}

// --- Per-extension findings baseline ---

export const canHoldBaseline = (project: BaselineProject): boolean =>
    !project.vendor && project.basePath.startsWith('custom/plugins/');

export const baselineFilePath = (projectRoot: string, project: BaselineProject): string | null =>
    canHoldBaseline(project) ? path.join(projectRoot, project.basePath, BASELINE_FILE_NAME) : null;

export function readBaseline(projectRoot: string, project: BaselineProject): FindingsBaseline | null {
    const file = baselineFilePath(projectRoot, project);
    if (!file) return null;
    try {
        const parsed = JSON.parse(fs.readFileSync(file, 'utf8')) as Partial<FindingsBaseline>;
        if (!parsed || parsed.version !== 1) return null;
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

const toBaselineRelative = (file: string, basePath: string): string => {
    const posix = toPosix(file);
    const prefix = `${basePath}/`;
    return posix.startsWith(prefix) ? posix.slice(prefix.length) : posix;
};

function coreDiff<F, E extends { count: number }>(
    findings: F[],
    entries: E[],
    findingKey: (finding: F) => string,
    entryKey: (entry: E) => string,
): Omit<BaselineSplit<F>, 'parseMismatch'> {
    const remaining = new Map<string, number>();
    for (const entry of entries) {
        const key = entryKey(entry);
        remaining.set(key, (remaining.get(key) ?? 0) + Math.max(0, entry.count));
    }

    const newFindings: F[] = [];
    const baselinedFindings: F[] = [];
    for (const finding of findings) {
        const key = findingKey(finding);
        const left = remaining.get(key) ?? 0;
        if (left > 0) {
            remaining.set(key, left - 1);
            baselinedFindings.push(finding);
        } else {
            newFindings.push(finding);
        }
    }

    let staleCount = 0;
    for (const left of remaining.values()) staleCount += left;
    return { newFindings, baselinedFindings, staleCount };
}

export function diffTypeScript(
    findings: TypeScriptFinding[],
    entries: BaselineTsEntry[],
    basePath: string,
    regexCount: number,
): BaselineSplit<TypeScriptFinding> {
    if (findings.length !== regexCount) {
        return { newFindings: [...findings], baselinedFindings: [], staleCount: 0, parseMismatch: true };
    }
    return {
        ...coreDiff(
            findings,
            entries,
            (f) => `${toBaselineRelative(f.file, basePath)}\u0000${f.code}\u0000${f.message}`,
            (e) => `${e.file}\u0000${e.code}\u0000${e.message}`,
        ),
        parseMismatch: false,
    };
}

export function diffEslint(
    findings: EslintFinding[],
    entries: BaselineEslintEntry[],
    basePath: string,
    regexCount: number,
): BaselineSplit<EslintFinding> {
    const errors = findings.filter((f) => f.severity === 'error');
    if (findings.length !== regexCount) {
        return { newFindings: errors, baselinedFindings: [], staleCount: 0, parseMismatch: true };
    }
    return {
        ...coreDiff(
            errors,
            entries,
            (f) => `${toBaselineRelative(f.file, basePath)}\u0000${f.rule}\u0000${f.message}`,
            (e) => `${e.file}\u0000${e.rule}\u0000${e.message}`,
        ),
        parseMismatch: false,
    };
}

function aggregateEntries<F, E extends { file: string; message: string; count: number }>(
    findings: F[],
    basePath: string,
    toEntry: (file: string, finding: F) => Omit<E, 'count'>,
    idOf: (entry: E) => string,
): E[] {
    const entries = new Map<string, E>();
    for (const finding of findings) {
        const base = toEntry(toBaselineRelative((finding as { file: string }).file, basePath), finding);
        const stub = { ...base, count: 1 } as E;
        const key = `${stub.file} ${idOf(stub)} ${stub.message}`;
        const existing = entries.get(key);
        if (existing) existing.count += 1;
        else entries.set(key, stub);
    }
    return [...entries.values()].sort(
        (a, b) => a.file.localeCompare(b.file) || idOf(a).localeCompare(idOf(b)) || a.message.localeCompare(b.message),
    );
}

export function buildBaseline(
    findings: { typescript: TypeScriptFinding[]; typescriptSpecs: TypeScriptFinding[]; eslint: EslintFinding[] },
    basePath: string,
): FindingsBaseline {
    return {
        version: 1,
        typescript: aggregateEntries<TypeScriptFinding, BaselineTsEntry>(
            findings.typescript,
            basePath,
            (file, f) => ({ file, code: f.code, message: f.message }),
            (e) => e.code,
        ),
        typescriptSpecs: aggregateEntries<TypeScriptFinding, BaselineTsEntry>(
            findings.typescriptSpecs,
            basePath,
            (file, f) => ({ file, code: f.code, message: f.message }),
            (e) => e.code,
        ),
        eslint: aggregateEntries<EslintFinding, BaselineEslintEntry>(
            findings.eslint.filter((f) => f.severity === 'error'),
            basePath,
            (file, f) => ({ file, rule: f.rule, message: f.message }),
            (e) => e.rule,
        ),
    };
}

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

export function writeBaselineFile(
    projectRoot: string,
    project: BaselineProject,
    baseline: FindingsBaseline,
    dryRun = false,
    commands: ToolingCommands = DEFAULT_TOOLING_COMMANDS,
): WriteResult | null {
    const file = baselineFilePath(projectRoot, project);
    return file ? writeManagedFile(file, serializeBaseline(baseline, commands), dryRun) : null;
}
