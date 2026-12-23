/**
 * @sw-package framework
 *
 * `extension-tooling/upgrade-tooling.json` names what `extension-tooling:upgrade` consists of: the paths of the
 * Administration it needs and the npm packages it loads. A run outside a Shopware installation fetches and installs
 * only those, so it breaks when the list misses a file or a package.
 * This spec follows the imports of the upgrade tooling and compares them with the list.
 */

import fs from 'fs';
import path from 'path';
import { builtinModules } from 'module';
import ts from 'typescript';

interface UpgradeToolingList {
    paths: {
        /** Files and folders (trailing slash) the tooling imports from. */
        imported: string[];
        /** Files and folders that are read by path or by another tool, so no import leads to them. */
        readByPath: string[];
        /** Left out of the folders above, in the syntax of .gitignore. */
        excluded: string[];
    };
    packages: {
        imported: string[];
        /** Packages that run the tooling without being imported by it, such as `ts-node`. */
        notImported: string[];
    };
}

const ADMINISTRATION_ROOT = path.resolve(__dirname, '../..');
const LIST_PATH = 'extension-tooling/upgrade-tooling.json';

/**
 * Where a run starts. The npm script runs `upgrade.ts`.
 * ESLint loads `codemods.mjs` through the config file the runner writes, so no import leads to it.
 */
const ENTRIES = [
    'scripts/extensionTooling/upgrade.ts',
    'extension-tooling/codemods.mjs',
];

const SOURCE_FILE = /\.[cm]?[jt]s$/;
const RESOLVE_SUFFIXES = [
    '',
    '.ts',
    '.js',
    '.mjs',
    '.cjs',
    '.json',
    '/index.ts',
    '/index.js',
];

const list = JSON.parse(fs.readFileSync(path.join(ADMINISTRATION_ROOT, LIST_PATH), 'utf8')) as UpgradeToolingList;
const manifest = JSON.parse(fs.readFileSync(path.join(ADMINISTRATION_ROOT, 'package.json'), 'utf8')) as {
    dependencies: Record<string, string>;
    devDependencies: Record<string, string>;
};
const declared = { ...manifest.devDependencies, ...manifest.dependencies };

function isFile(file: string): boolean {
    return fs.statSync(file, { throwIfNoEntry: false })?.isFile() ?? false;
}

function resolveFile(base: string): string | null {
    return RESOLVE_SUFFIXES.map((suffix) => base + suffix).find(isFile) ?? null;
}

function packageName(specifier: string): string {
    const [
        first,
        second,
    ] = specifier.split('/');

    return specifier.startsWith('@') && second ? `${first}/${second}` : first;
}

/** `import type` and `import { type A }` are erased when the file is compiled, so nothing is loaded for them. */
function isErased(clause: ts.ImportClause | undefined): boolean {
    if (!clause) {
        return false;
    }

    const bindings = clause.namedBindings;

    return (
        clause.isTypeOnly ||
        (!clause.name &&
            !!bindings &&
            ts.isNamedImports(bindings) &&
            bindings.elements.length > 0 &&
            bindings.elements.every((element) => element.isTypeOnly))
    );
}

/** What a source file loads: static imports and re-exports, `require()`, `require.resolve()` and `import()`. */
function specifiersOf(file: string): { specifier: string; isGuess: boolean }[] {
    const kind = /\.[cm]?ts$/.test(file) ? ts.ScriptKind.TS : ts.ScriptKind.JS;
    const source = ts.createSourceFile(file, fs.readFileSync(file, 'utf8'), ts.ScriptTarget.Latest, true, kind);
    const specifiers: { specifier: string; isGuess: boolean }[] = [];

    const visit = (node: ts.Node): void => {
        if (ts.isImportDeclaration(node) && ts.isStringLiteral(node.moduleSpecifier) && !isErased(node.importClause)) {
            specifiers.push({ specifier: node.moduleSpecifier.text, isGuess: false });
        }

        if (
            ts.isExportDeclaration(node) &&
            node.moduleSpecifier &&
            ts.isStringLiteral(node.moduleSpecifier) &&
            !node.isTypeOnly
        ) {
            specifiers.push({ specifier: node.moduleSpecifier.text, isGuess: false });
        }

        if (ts.isCallExpression(node) && node.arguments.length > 0 && ts.isStringLiteralLike(node.arguments[0])) {
            const callee = node.expression.getText(source);
            const specifier = node.arguments[0].text;

            if (
                callee === 'require' ||
                callee === 'require.resolve' ||
                node.expression.kind === ts.SyntaxKind.ImportKeyword
            ) {
                specifiers.push({ specifier, isGuess: false });
            } else if (node.arguments.length === 1 && /^\.{1,2}\//.test(specifier)) {
                // A loader such as jiti takes a relative path as its only argument: jiti('./utils/api-markers.ts').
                specifiers.push({ specifier, isGuess: true });
            }
        }

        ts.forEachChild(node, visit);
    };

    visit(source);

    return specifiers;
}

/** The packages of the Administration that are folders of it (`file:` dependencies), by name. */
const localPackages = new Map(
    Object.entries(declared)
        .filter(([, version]) => version.startsWith('file:'))
        .map(
            ([
                name,
                version,
            ]) => [
                name,
                path.resolve(ADMINISTRATION_ROOT, version.slice('file:'.length)),
            ],
        ),
);

function localPackageFile(name: string, subpath: string): string | null {
    const directory = localPackages.get(name)!;

    if (subpath) {
        return resolveFile(path.join(directory, subpath));
    }

    const { main } = JSON.parse(fs.readFileSync(path.join(directory, 'package.json'), 'utf8')) as { main?: string };

    return resolveFile(path.join(directory, main ?? 'index.js'));
}

/** Follows the imports from the entries. Paths are relative to the Administration, with forward slashes. */
function traceImports(): { files: string[]; packages: string[]; unresolved: string[] } {
    const files = new Set<string>();
    const packages = new Set<string>();
    const unresolved: string[] = [];
    const queue = ENTRIES.map((entry) => path.join(ADMINISTRATION_ROOT, entry));
    const relative = (file: string) => path.relative(ADMINISTRATION_ROOT, file).split(path.sep).join('/');

    while (queue.length > 0) {
        const file = queue.pop()!;

        if (files.has(relative(file))) {
            continue;
        }

        files.add(relative(file));

        // Data, such as JSON: it has to be there, but loads nothing.
        if (!SOURCE_FILE.test(file)) {
            continue;
        }

        specifiersOf(file).forEach(({ specifier, isGuess }) => {
            if (specifier.startsWith('.')) {
                const resolved = resolveFile(path.resolve(path.dirname(file), specifier));

                if (resolved) {
                    queue.push(resolved);
                } else if (!isGuess) {
                    unresolved.push(`${relative(file)}: ${specifier}`);
                }

                return;
            }

            if (isGuess || specifier.startsWith('node:') || builtinModules.includes(specifier)) {
                return;
            }

            const name = packageName(specifier);

            packages.add(name);

            if (localPackages.has(name)) {
                const resolved = localPackageFile(name, specifier.slice(name.length + 1));

                if (resolved) {
                    queue.push(resolved);
                } else {
                    unresolved.push(`${relative(file)}: ${specifier}`);
                }
            }
        });
    }

    return { files: [...files].sort(), packages: [...packages].sort(), unresolved };
}

function covers(entry: string, file: string): boolean {
    return entry.endsWith('/') ? file.startsWith(entry) : file === entry;
}

/**
 * Whether a .gitignore pattern leaves a file out. Only the two shapes the list uses are read:
 * `name` matches a file or folder of that name at any depth, `name/` only a folder. `*` stands for any characters.
 */
function isExcluded(file: string, patterns: string[]): boolean {
    const segments = file.split('/');

    return patterns.some((pattern) => {
        const foldersOnly = pattern.endsWith('/');
        const name = new RegExp(
            `^${pattern
                .replace(/\/$/, '')
                .split('*')
                .map((part) => part.replace(/[.+?^${}()|[\]\\]/g, '\\$&'))
                .join('[^/]*')}$`,
        );

        return (foldersOnly ? segments.slice(0, -1) : segments).some((segment) => name.test(segment));
    });
}

describe('extension-tooling/upgrade-tooling.json', () => {
    const traced = traceImports();
    const fix = `Update ${LIST_PATH}.`;

    /** @characterization */
    it('follows every import of the upgrade tooling to a file', () => {
        expect(traced.unresolved).toEqual([]);
        // Both entries and the rules of both plugins are reached, so the comparison below is not empty.
        expect(traced.files).toEqual(expect.arrayContaining(ENTRIES));
        expect(traced.files).toContain('eslint-rules/deprecation-rules/no-vite-8-pitfalls.js');
        expect(traced.files).toContain('scripts/codemods/sfc-migration/run-sfc-migration.ts');
    });

    /** @characterization */
    it('names every file the upgrade tooling imports', () => {
        const unlisted = traced.files.filter(
            (file) => !list.paths.imported.some((entry) => covers(entry, file)) || isExcluded(file, list.paths.excluded),
        );

        expect(unlisted, `The upgrade tooling imports files the list does not name. ${fix}`).toEqual([]);
    });

    /** @characterization */
    it('names no path the upgrade tooling imports nothing from', () => {
        const unused = list.paths.imported.filter((entry) => !traced.files.some((file) => covers(entry, file)));

        expect(unused, `Nothing is imported from these paths anymore. ${fix}`).toEqual([]);
    });

    /** @characterization */
    it('names only paths that exist', () => {
        const gone = [
            ...list.paths.imported,
            ...list.paths.readByPath,
        ].filter((entry) => {
            const stats = fs.statSync(path.join(ADMINISTRATION_ROOT, entry), { throwIfNoEntry: false });

            return !(entry.endsWith('/') ? stats?.isDirectory() : stats?.isFile());
        });

        expect(gone, `These paths are gone. ${fix}`).toEqual([]);
    });

    /** @characterization */
    it('excludes with patterns this spec can read', () => {
        expect(list.paths.excluded.filter((pattern) => !/^[^/!\\[\]?]+\/?$/.test(pattern))).toEqual([]);
    });

    /** @characterization */
    it('names the packages the upgrade tooling imports, and no others', () => {
        expect(
            [...list.packages.imported].sort(),
            `The upgrade tooling imports other packages than the list names. ${fix}`,
        ).toEqual(traced.packages);
    });

    /** @characterization */
    it('names only packages the Administration declares, each once', () => {
        const packages = [
            ...list.packages.imported,
            ...list.packages.notImported,
        ];

        expect(packages.filter((name) => !(name in declared))).toEqual([]);
        expect(packages.filter((name, index) => packages.indexOf(name) !== index)).toEqual([]);
    });
});
