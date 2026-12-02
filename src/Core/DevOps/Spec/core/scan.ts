import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { join, relative, sep } from 'node:path';
import type { TestReference } from './model.ts';
import { EXAMPLE_ID_PATTERN } from './parse.ts';

/** PHPUnit: `#[Group('spec:ES-PRESETS-001')]`, runnable with `--group spec:ES-PRESETS-001` */
const PHP_REFERENCE = new RegExp(`#\\[Group\\(\\s*['"]spec:(${EXAMPLE_ID_PATTERN})['"]\\s*\\)\\]`, 'g');

/** Jest and Playwright: `@spec:ES-PRESETS-001` in a test title or tag, runnable with `-t` or `--grep` */
const JS_REFERENCE = new RegExp(`@spec:(${EXAMPLE_ID_PATTERN})\\b`, 'g');

export const SKIPPED_DIRECTORIES = new Set(['node_modules', 'vendor', '.git']);

/**
 * Finds the tests that claim to verify a spec example.
 *
 * @param roots absolute directories to scan
 * @param excludedPaths absolute paths whose files are never scanned
 * @returns example ID => test locations relative to `baseDir`, sorted by ID, path and line
 */
export function scanReferences(
    baseDir: string,
    roots: string[],
    excludedPaths: string[] = [],
): Record<string, TestReference[]> {
    const references: Record<string, TestReference[]> = {};

    const visit = (directory: string): void => {
        for (const entry of readdirSync(directory, { withFileTypes: true })) {
            const file = join(directory, entry.name);

            if (excludedPaths.some((excluded) => file === excluded || file.startsWith(excluded + sep))) {
                continue;
            }

            if (entry.isDirectory()) {
                if (!SKIPPED_DIRECTORIES.has(entry.name)) {
                    visit(file);
                }

                continue;
            }

            const pattern = referencePattern(entry.name);
            if (!entry.isFile() || pattern === null) {
                continue;
            }

            const content = readFileSync(file, 'utf8');
            if (!content.includes('spec:')) {
                continue;
            }

            for (const match of content.matchAll(pattern)) {
                const line = lineOf(content, match.index);
                (references[match[1]] ??= []).push({ path: toPosix(relative(baseDir, file)), line });
            }
        }
    };

    for (const root of roots) {
        if (existsSync(root)) {
            visit(root);
        }
    }

    for (const locations of Object.values(references)) {
        locations.sort((a, b) => compare(a.path, b.path) || a.line - b.line);
    }

    return Object.fromEntries(Object.entries(references).sort(([a], [b]) => compare(a, b)));
}

function referencePattern(fileName: string): RegExp | null {
    if (fileName.endsWith('Test.php')) {
        return PHP_REFERENCE;
    }

    return /\.spec\.(js|ts)$/.test(fileName) ? JS_REFERENCE : null;
}

function lineOf(content: string, offset: number): number {
    let line = 1;
    for (let index = content.indexOf('\n'); index !== -1 && index < offset; index = content.indexOf('\n', index + 1)) {
        line++;
    }

    return line;
}

export function toPosix(path: string): string {
    return path.split(sep).join('/');
}

export function compare(a: string, b: string): number {
    if (a === b) {
        return 0;
    }

    return a < b ? -1 : 1;
}
