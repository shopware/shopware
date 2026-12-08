/**
 * @sw-package framework
 *
 * Everything setup writes inside an extension, for every discovered
 * non-platform extension (vendor included):
 * - the git-ignored `.shopware/` bridge: the machine-specific hop into the
 *   installed Administration (tsconfig, spec tsconfig, eslint and jest modules);
 * - the small, committable tsconfig/eslint config that extends the bridge,
 *   scaffolded once and never overwritten.
 * One bridge is written per directory that owns a config, so a package-level
 * config governing several Administration roots gets a single shared bridge.
 */

import fs from 'fs';
import path from 'path';
import { eslintConfigVerdict, tsconfigVerdict } from './probe-static';
import { describeConfigFix } from './report-guidance';
import { generatedJson, record, warn, warnTypeCheckOrLint, writeGenerated } from './setup-context';
import type { GeneratorContext } from './setup-context';
import {
    BRIDGE_ESLINT_SPECIFIER,
    BRIDGE_TSCONFIG_EXTENDS,
    GENERATED_MARKER,
    SHIM_DIR_NAME,
    asRelativeSpecifier,
    isPlatformProject,
    relativePosix,
    toPosix,
    writeScaffoldFile,
} from './shared';
import type { ExtensionToolingProject, OwnedConfig } from './shared';

export const SOURCE_EXTENSIONS = [
    'ts',
    'tsx',
    'vue',
    'js',
];

/**
 * Test files are split off from the runtime program (whose preset sets
 * `types: []`, so its runner globals are absent) into a dedicated spec program
 * that adds jest types. The committed runtime config excludes these suffixes;
 * the generated spec tsconfig includes exactly them.
 */
export const SPEC_FILE_SUFFIXES = ['spec.ts', 'spec.tsx', 'spec.js'];

const BRIDGE_NOTE = 'machine-specific path into the installed Administration.';

/**
 * Bridges every discovered non-platform extension, so linting and type-checking
 * always run through generated configs. A bridge that cannot be written (an
 * unwritable vendor directory) degrades to a warning: the extension then stays
 * covered by the root projection.
 */
export function createBridges(
    context: GeneratorContext,
    projects: ExtensionToolingProject[],
    rootConfigDirs: Record<string, string>,
): void {
    for (const project of projects) {
        if (isPlatformProject(project)) {
            continue;
        }

        try {
            for (const [dir, sourcePaths] of bridgeDirs(context, project, rootConfigDirs[project.name])) {
                writeBridge(context, dir, sourcePaths);
                scaffoldExtensionConfigs(context, project.name, dir, sourcePaths, project.vendor);
            }
        } catch (error) {
            warn(
                context,
                `Could not write the bridge for ${project.name} into ${project.basePath} ` +
                    `(${error instanceof Error ? error.message : String(error)}) — falling back to the root projection.`,
                project.name,
            );
        }
    }
}

/**
 * Groups an extension's source roots by the directory their bridge belongs in:
 * beside each config the extension already owns, or beside the source root
 * itself when it owns none. So a package-level config shares one bridge across
 * its roots and independent per-root configs get one each. `--root-config`
 * overrides the grouping for one extension; the config scaffolded there makes
 * the choice stick on later runs without anything remembering it.
 */
function bridgeDirs(
    context: GeneratorContext,
    project: ExtensionToolingProject,
    explicitRootConfig?: string,
): Map<string, string[]> {
    const grouped = new Map<string, string[]>();

    for (const target of project.targets) {
        const ownedDirs = [target.tsconfig, target.eslintConfig]
            .filter((config): config is OwnedConfig => config !== null)
            .map((config) => path.dirname(path.resolve(context.projectRoot, config.path)));
        const dirs =
            explicitRootConfig !== undefined
                ? [path.resolve(context.projectRoot, project.basePath, explicitRootConfig)]
                : [...new Set(ownedDirs.length > 0 ? ownedDirs : [path.resolve(context.projectRoot, target.adminFolder)])];

        for (const dir of dirs) {
            grouped.set(dir, [...(grouped.get(dir) ?? []), target.sourcePath]);
        }
    }

    return grouped;
}

/** Writes the git-ignored bridge files into `<bridgeParent>/.shopware/`. */
function writeBridge(context: GeneratorContext, bridgeParent: string, sourcePaths: string[]): void {
    const shimDir = path.join(bridgeParent, SHIM_DIR_NAME);
    const tooling = (file: string): string => path.join(context.toolingRoot, file);
    const shimTsconfigPath = path.join(shimDir, 'tsconfig.json');
    const shimSpecTsconfigPath = path.join(shimDir, 'tsconfig.specs.json');
    // Read before the first write: a broken alias file must fail the bridge as a whole.
    const shimPaths = buildShimPaths(context, shimTsconfigPath, bridgeParent, sourcePaths);

    writeGenerated(context, path.join(shimDir, '.gitignore'), `# ${GENERATED_MARKER}\n*\n`);
    writeGenerated(context, path.join(shimDir, 'README.md'), bridgeReadmeContent(context));
    writeGenerated(
        context,
        shimTsconfigPath,
        generatedJson(
            {
                extends: asRelativeSpecifier(shimTsconfigPath, tooling('tsconfig.base.json')),
                files: [asRelativeSpecifier(shimTsconfigPath, tooling('admin-types.d.ts'))],
                ...(shimPaths ? { compilerOptions: { paths: shimPaths } } : {}),
            },
            BRIDGE_NOTE,
        ),
    );
    // The spec program composes the runtime bridge (inheriting its paths and
    // aliases) but swaps the type surface for jest globals and includes only the
    // spec files the runtime program excludes. typeRoots points at the
    // Administration's own @types so spec-types.d.ts's `jest` reference resolves.
    writeGenerated(
        context,
        shimSpecTsconfigPath,
        generatedJson(
            {
                extends: asRelativeSpecifier(shimSpecTsconfigPath, shimTsconfigPath),
                compilerOptions: {
                    typeRoots: [
                        asRelativeSpecifier(
                            shimSpecTsconfigPath,
                            path.join(context.administrationRoot, 'node_modules', '@types'),
                        ),
                    ],
                },
                files: [
                    asRelativeSpecifier(shimSpecTsconfigPath, tooling('admin-types.d.ts')),
                    asRelativeSpecifier(shimSpecTsconfigPath, tooling('spec-types.d.ts')),
                ],
                include: sourcePaths.flatMap((sourcePath) =>
                    SPEC_FILE_SUFFIXES.map(
                        (suffix) =>
                            `${asRelativeSpecifier(shimSpecTsconfigPath, path.resolve(context.projectRoot, sourcePath))}/**/*.${suffix}`,
                    ),
                ),
            },
            'dedicated spec program: jest types, spec files only.',
        ),
    );
    writeGenerated(
        context,
        path.join(shimDir, 'eslint.mjs'),
        bridgeModule(path.join(shimDir, 'eslint.mjs'), tooling('eslint.mjs'), {
            factory: 'shopwareAdminExtension',
            configFunction: 'shopwareAdminExtensionConfig',
            rootOption: 'tsconfigRootDir',
        }),
    );
    // Unlike tsconfig.json and eslint.config.mjs, no jest.config.mjs is scaffolded:
    // not every extension has specs, so a config opts in by importing this.
    writeGenerated(
        context,
        path.join(shimDir, 'jest.mjs'),
        bridgeModule(path.join(shimDir, 'jest.mjs'), tooling('jest.mjs'), {
            factory: 'shopwareAdminJest',
            configFunction: 'shopwareAdminJestConfig',
            rootOption: 'rootDir',
        }),
    );
}

/**
 * The eslint/jest half of a bridge: re-exports the shipped factory and binds it
 * to the bridge's parent directory, derived at runtime — so one bridge serves
 * whichever config sits beside it.
 */
function bridgeModule(
    modulePath: string,
    factoryPath: string,
    names: { factory: string; configFunction: string; rootOption: string },
): string {
    const factorySpecifier = JSON.stringify(asRelativeSpecifier(modulePath, factoryPath));

    return [
        `// ${GENERATED_MARKER} — ${BRIDGE_NOTE}`,
        "import path from 'node:path';",
        "import { fileURLToPath } from 'node:url';",
        `import { ${names.factory} } from ${factorySpecifier};`,
        '',
        'const adminFolder = path.dirname(path.dirname(fileURLToPath(import.meta.url)));',
        '',
        `export * from ${factorySpecifier};`,
        '',
        `export function ${names.configFunction}(options = {}) {`,
        `    return ${names.factory}({ ${names.rootOption}: adminFolder, ...options });`,
        '}',
        '',
        `export default ${names.configFunction}();`,
        '',
    ].join('\n');
}

/**
 * TypeScript replaces `paths` wholesale across `extends`, so a plugin declaring
 * its own aliases would erase the preset's host paths. The bridge is therefore
 * the single `paths` declarer: the preset's host paths (re-relativized to the
 * bridge) plus the aliases of every `tsconfig.aliases.json` beside the bridge
 * or a covered root (`{ "MyPlugin/*": ["src/*"] }`, targets relative to that
 * file's directory). Null when there are no alias files.
 */
function buildShimPaths(
    context: GeneratorContext,
    shimTsconfigPath: string,
    bridgeParent: string,
    sourcePaths: string[],
): Record<string, string[]> | null {
    const aliasDirs = [
        bridgeParent,
        ...sourcePaths.map((sourcePath) => path.dirname(path.resolve(context.projectRoot, sourcePath))),
    ];
    const aliasFiles = [...new Set(aliasDirs)]
        .map((baseDir) => ({ file: path.join(baseDir, 'tsconfig.aliases.json'), baseDir }))
        .filter((alias) => fs.existsSync(alias.file));

    if (aliasFiles.length === 0) {
        return null;
    }

    const presetPath = path.join(context.toolingRoot, 'tsconfig.base.json');
    const preset = JSON.parse(fs.readFileSync(presetPath, 'utf8')) as {
        compilerOptions?: { paths?: Record<string, string[]> };
    };
    const relocate = (baseDir: string, targets: string[]): string[] =>
        targets.map((target) => asRelativeSpecifier(shimTsconfigPath, path.resolve(baseDir, target)));
    const mergedPaths: Record<string, string[]> = {};

    for (const [moduleName, targets] of Object.entries(preset.compilerOptions?.paths ?? {})) {
        mergedPaths[moduleName] = relocate(path.dirname(presetPath), targets);
    }

    for (const { file, baseDir } of aliasFiles) {
        const aliases = JSON.parse(fs.readFileSync(file, 'utf8')) as Record<string, string[] | string>;

        for (const [alias, targets] of Object.entries(aliases)) {
            mergedPaths[alias] = relocate(baseDir, Array.isArray(targets) ? targets : [targets]);
        }
    }

    return mergedPaths;
}

/** The README generated into every bridge so the folder explains itself when stumbled upon. */
function bridgeReadmeContent(context: GeneratorContext): string {
    return [
        `<!-- ${GENERATED_MARKER} -->`,
        '',
        '# Why this folder exists',
        '',
        `This \`${SHIM_DIR_NAME}/\` directory is the generated bridge between this extension`,
        'and the installed Shopware Administration: its `tsconfig.json`, `eslint.mjs` and',
        '`jest.mjs` hold the machine-specific paths into the installed Administration, so',
        "the extension's own committed configs can stay small and portable.",
        '',
        `- Autogenerated by \`${context.commands.setup}\` and rewritten on every run —`,
        '  do not edit anything in here.',
        '- Git-ignored by design (the folder ignores itself via its own `.gitignore`)',
        '  because the contained paths only make sense on this machine — never',
        '  commit it.',
        `- After a Shopware update (or moving the project), re-run \`${context.commands.setup}\``,
        '  to regenerate it.',
        '',
    ].join('\n');
}

/**
 * Scaffolds the extension's own small tsconfig/eslint config extending the
 * bridge in `configDir` — written once, then owned by the developer. An existing
 * config is never overwritten; when it does not compose the preset, a warning
 * names the one change that makes it compose.
 */
function scaffoldExtensionConfigs(
    context: GeneratorContext,
    name: string,
    configDir: string,
    sourcePaths: string[],
    vendor: boolean,
): void {
    const include = sourcePaths.flatMap((sourcePath) => {
        const sourceRelative = toPosix(path.relative(configDir, path.resolve(context.projectRoot, sourcePath)));

        return SOURCE_EXTENSIONS.map((extension) => `${sourceRelative}/**/*.${extension}`);
    });
    // A vendor extension's files are composer-managed: "commit" makes no sense
    // there, re-running setup after an update is the restore path instead.
    const configKind = vendor ? 'Local config' : 'Committed config';
    const lifecycleNote = (keep: string): string =>
        vendor
            ? 'A composer update removes this file; re-running setup restores it.'
            : `Safe to edit and commit — keep ${keep}.`;
    const tsconfigContent =
        `// ${configKind} for ${name}. Extends the generated Shopware bridge in ${SHIM_DIR_NAME}/\n` +
        `// (git-ignored, holds the machine-specific paths). ${lifecycleNote('the "extends"')}\n` +
        '// Spec files stay excluded here — the check type-checks them separately with jest types.\n' +
        `${JSON.stringify(
            {
                extends: BRIDGE_TSCONFIG_EXTENDS,
                include,
                exclude: SPEC_FILE_SUFFIXES.map((suffix) => `**/*.${suffix}`),
            },
            null,
            4,
        )}\n`;
    const eslintContent = [
        `// ${configKind} for ${name}. Composes the generated Shopware bridge in ${SHIM_DIR_NAME}/`,
        `// (git-ignored). ${lifecycleNote('the import and the ...spread')}`,
        `import shopware from '${BRIDGE_ESLINT_SPECIFIER}';`,
        '',
        'export default [',
        '    ...shopware,',
        '    // Add your own rules here.',
        '];',
        '',
    ].join('\n');

    const scaffolds = [
        {
            file: path.join(configDir, 'tsconfig.json'),
            content: tsconfigContent,
            tool: 'TypeScript' as const,
            verdictOf: tsconfigVerdict,
            fallback: 'it does not compose the Shopware preset.',
        },
        {
            file: path.join(configDir, 'eslint.config.mjs'),
            content: eslintContent,
            tool: 'ESLint' as const,
            verdictOf: eslintConfigVerdict,
            fallback: 'it does not compose the Shopware factory.',
        },
    ];
    const states = scaffolds.map(({ file, content }) => record(context, writeScaffoldFile(file, content, context.dryRun)));

    // Warn only about an existing config that does not compose — warning on mere
    // existence would nag a correctly wired extension on every run. The static
    // verdict matches the bridge by path before reading it, so it is right even
    // before the bridge exists on disk (first run, or --check).
    scaffolds.forEach(({ file, tool, verdictOf, fallback }, index) => {
        if (states[index] !== 'skipped') {
            return;
        }

        const verdict = verdictOf(file, relativePosix(context.projectRoot, file));

        if (!verdict.composes) {
            warnTypeCheckOrLint(
                context,
                `${file} already exists and was not touched — ${verdict.detail ?? fallback} ` +
                    `Fix: ${describeConfigFix(tool, verdict)
                        .map((line) => line.trim())
                        .join(' ')}`,
                name,
            );
        }
    });
}
