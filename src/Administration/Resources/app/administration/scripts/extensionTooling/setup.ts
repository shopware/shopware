/**
 * @sw-package framework
 *
 * @experimental stableVersion:v6.8.0 feature:ADMIN_EXTENSION_TOOLING
 *
 * Setup command for Administration extension tooling: discovers installed extensions from
 * `var/plugins.json`, creates per-extension `.shopware/` bridges & scaffolded configs, writes
 * root tsconfig/eslint projections, IDE bootstraps, `.gitignore` block, and the manifest.
 */

import fs from 'fs';
import path from 'path';
import { eslintConfigVerdict, tsconfigVerdict } from './probes';
import { describeConfigFix, renderSetupReport } from './report';
import {
    BRIDGE_ESLINT_SPECIFIER,
    BRIDGE_TSCONFIG_EXTENDS,
    CliUsageError,
    GENERATED_MARKER,
    MANAGED_BLOCK_BEGIN,
    SHIM_DIR_NAME,
    STATE_DIR,
    asRelativeSpecifier,
    canonicalizePath,
    findExtensionRoot,
    findNearestConfig,
    isGeneratedContent,
    isPlatformProject,
    isWithin,
    parseCli,
    pluginsConfigPath,
    readBundleConfig,
    readEslintMajorVersion,
    readPreviousManifest,
    relativePosix,
    renderHelp,
    resolveToolingCommands,
    toPosix,
    writeManagedBlock,
    writeManagedFile,
    writeScaffoldFile,
    writeStateFile,
} from './shared';
import type {
    AdministrationTarget,
    BundleConfig,
    CommandSpec,
    ExtensionToolingManifest,
    ExtensionToolingProject,
    ManagedFileState,
    ManifestFileState,
    OwnedConfig,
    SetupWarning,
    ToolingCommands,
    WriteResult,
} from './shared';

const ESLINT_CONFIG_NAMES = [
    'eslint.config.mjs',
    'eslint.config.js',
    'eslint.config.cjs',
    'eslint.config.ts',
];
const SOURCE_EXTENSIONS = [
    'ts',
    'tsx',
    'vue',
    'js',
];
const SPEC_FILE_SUFFIXES = ['spec.ts', 'spec.tsx', 'spec.js'];
const GITIGNORE_ENTRIES = ['/tsconfig.json', '/eslint.config.mjs', '/.zed/'];

export interface SetupExtensionToolingOptions {
    projectRoot: string;
    administrationRoot: string;
    rootConfig?: { extension: string; dir: string };
    checkOnly?: boolean;
    noGitignore?: boolean;
}

export interface SetupExtensionToolingResult {
    manifest: ExtensionToolingManifest;
    manifestPath: string;
    writes: WriteResult[];
    staleFiles: string[];
    warnings: SetupWarning[];
    instructions: string[];
    changed: boolean;
}

interface SetupContext {
    projectRoot: string;
    administrationRoot: string;
    toolingRoot: string;
    dryRun: boolean;
    commands: ToolingCommands;
    writes: WriteResult[];
    staleFiles: string[];
    warnings: SetupWarning[];
    instructions: string[];
}

const toManifestState = (state: ManagedFileState): ManifestFileState =>
    state === 'conflict' || state === 'skipped' ? state : 'managed';

function recordWrite(ctx: SetupContext, result: WriteResult): ManagedFileState {
    ctx.writes.push({
        ...result,
        file: path.isAbsolute(result.file) ? relativePosix(ctx.projectRoot, result.file) : result.file,
    });
    return result.state;
}

// --- Extension discovery ---

export function discoverProjects(
    projectRoot: string,
    administrationRoot: string,
    bundleDumpPath: string,
): ExtensionToolingProject[] {
    return discoverProjectsFromBundles(projectRoot, administrationRoot, readBundleConfig(bundleDumpPath));
}

export function discoverProjectsFromBundles(
    projectRoot: string,
    administrationRoot: string,
    bundles: BundleConfig[],
): ExtensionToolingProject[] {
    const adminSrc = path.resolve(administrationRoot, 'src');
    const vendorRoot = path.join(projectRoot, 'vendor');
    const canonicalRoot = canonicalizePath(projectRoot);
    const groups = new Map<
        string,
        {
            extensionRoot: string;
            technicalNames: Set<string>;
            targets: Map<string, { sourcePath: string; technicalNames: Set<string> }>;
        }
    >();

    for (const bundle of bundles) {
        const adminPath = bundle.administration?.path;
        if (!adminPath) continue;

        const bundleBase = path.isAbsolute(bundle.basePath)
            ? path.normalize(bundle.basePath)
            : path.resolve(projectRoot, bundle.basePath);
        const sourcePath = path.resolve(bundleBase, adminPath);
        if (
            !fs.existsSync(sourcePath) ||
            sourcePath === adminSrc ||
            !isWithin(canonicalizePath(sourcePath), canonicalRoot)
        ) {
            continue;
        }

        const extensionRoot = findExtensionRoot(projectRoot, bundleBase);
        const group = groups.get(extensionRoot) ?? {
            extensionRoot,
            technicalNames: new Set<string>(),
            targets: new Map<string, { sourcePath: string; technicalNames: Set<string> }>(),
        };
        group.technicalNames.add(bundle.technicalName);

        const canonicalSource = canonicalizePath(sourcePath);
        const target = group.targets.get(canonicalSource) ?? {
            sourcePath: path.normalize(sourcePath),
            technicalNames: new Set<string>(),
        };
        target.technicalNames.add(bundle.technicalName);
        group.targets.set(canonicalSource, target);
        groups.set(extensionRoot, group);
    }

    const usedNames = new Map<string, number>();
    return [...groups.values()]
        .sort((a, b) => a.extensionRoot.localeCompare(b.extensionRoot))
        .map((group) => {
            const baseName = path.basename(group.extensionRoot);
            const count = usedNames.get(baseName) ?? 0;
            usedNames.set(baseName, count + 1);
            const name = count === 0 ? baseName : `${path.basename(path.dirname(group.extensionRoot))}-${baseName}`;

            const targets: AdministrationTarget[] = [...group.targets.values()]
                .sort((a, b) => a.sourcePath.localeCompare(b.sourcePath))
                .map((target) => {
                    const tsconfig = findNearestConfig(target.sourcePath, group.extensionRoot, ['tsconfig.json']);
                    const eslintConfig = findNearestConfig(target.sourcePath, group.extensionRoot, ESLINT_CONFIG_NAMES);
                    const bridgeDirs = new Set([path.dirname(target.sourcePath)]);
                    if (tsconfig) bridgeDirs.add(path.dirname(tsconfig));
                    if (eslintConfig) bridgeDirs.add(path.dirname(eslintConfig));

                    return {
                        technicalNames: [...target.technicalNames].sort(),
                        sourcePath: relativePosix(projectRoot, target.sourcePath),
                        adminFolder: relativePosix(projectRoot, path.dirname(target.sourcePath)),
                        bridgePresent: [...bridgeDirs].some((dir) =>
                            fs.existsSync(path.join(dir, SHIM_DIR_NAME, 'tsconfig.json')),
                        ),
                        tsconfig: tsconfig ? tsconfigVerdict(tsconfig, relativePosix(projectRoot, tsconfig)) : null,
                        eslintConfig: eslintConfig
                            ? eslintConfigVerdict(eslintConfig, relativePosix(projectRoot, eslintConfig))
                            : null,
                    };
                });

            return {
                name,
                technicalNames: [...group.technicalNames].sort(),
                basePath: relativePosix(projectRoot, group.extensionRoot),
                vendor: isWithin(group.extensionRoot, vendorRoot),
                targets,
            };
        });
}

// --- Bridge & per-extension config generation ---

function buildShimPaths(
    ctx: SetupContext,
    shimDir: string,
    aliasSources: Array<{ aliasesPath: string; baseDir: string }>,
): Record<string, string[]> | null {
    const present = aliasSources.filter((s) => fs.existsSync(s.aliasesPath));
    if (present.length === 0) return null;

    const shimTsconfigPath = path.join(shimDir, 'tsconfig.json');
    const presetPath = path.join(ctx.toolingRoot, 'tsconfig.base.json');
    const preset = JSON.parse(fs.readFileSync(presetPath, 'utf8')) as {
        compilerOptions?: { paths?: Record<string, string[]> };
    };
    const presetDir = path.dirname(presetPath);
    const merged: Record<string, string[]> = {};

    for (const [moduleName, targets] of Object.entries(preset.compilerOptions?.paths ?? {})) {
        merged[moduleName] = targets.map((t) => asRelativeSpecifier(shimTsconfigPath, path.resolve(presetDir, t)));
    }
    for (const source of present) {
        const aliases = JSON.parse(fs.readFileSync(source.aliasesPath, 'utf8')) as Record<string, string[] | string>;
        for (const [alias, targets] of Object.entries(aliases)) {
            merged[alias] = (Array.isArray(targets) ? targets : [targets]).map((t) =>
                asRelativeSpecifier(shimTsconfigPath, path.resolve(source.baseDir, t)),
            );
        }
    }
    return merged;
}

function writeBridge(
    ctx: SetupContext,
    bridgeParent: string,
    aliasSources: Array<{ aliasesPath: string; baseDir: string }>,
    sourcePaths: string[],
): void {
    const shimDir = path.join(bridgeParent, SHIM_DIR_NAME);
    const basePreset = path.join(ctx.toolingRoot, 'tsconfig.base.json');
    const adminTypes = path.join(ctx.toolingRoot, 'admin-types.d.ts');
    const specTypes = path.join(ctx.toolingRoot, 'spec-types.d.ts');
    const eslintFactory = path.join(ctx.toolingRoot, 'eslint.mjs');
    const jestFactory = path.join(ctx.toolingRoot, 'jest.mjs');
    const shimTsconfig = path.join(shimDir, 'tsconfig.json');
    const shimSpecTsconfig = path.join(shimDir, 'tsconfig.specs.json');
    const shimEslint = path.join(shimDir, 'eslint.mjs');
    const shimJest = path.join(shimDir, 'jest.mjs');
    const shimPaths = buildShimPaths(ctx, shimDir, aliasSources);

    const readme = [
        `<!-- ${GENERATED_MARKER} -->`,
        '',
        '# Why this folder exists',
        '',
        `This \`${SHIM_DIR_NAME}/\` directory is the generated bridge between this extension`,
        'and the installed Shopware Administration: its `tsconfig.json`, `eslint.mjs` and',
        '`jest.mjs` hold the machine-specific paths into the installed Administration, so',
        "the extension's own committed configs can stay small and portable.",
        '',
        `- Autogenerated by \`${ctx.commands.setup}\` and rewritten on every run —`,
        '  do not edit anything in here.',
        '- Git-ignored by design (the folder ignores itself via its own `.gitignore`)',
        '  because the contained paths only make sense on this machine — never',
        '  commit it.',
        `- After a Shopware update (or moving the project), re-run \`${ctx.commands.setup}\``,
        '  to regenerate it.',
        '',
    ].join('\n');

    recordWrite(ctx, writeManagedFile(path.join(shimDir, '.gitignore'), `# ${GENERATED_MARKER}\n*\n`, ctx.dryRun));
    recordWrite(ctx, writeManagedFile(path.join(shimDir, 'README.md'), readme, ctx.dryRun));
    recordWrite(
        ctx,
        writeManagedFile(
            shimTsconfig,
            `// ${GENERATED_MARKER} — machine-specific path into the installed Administration.\n${JSON.stringify(
                {
                    extends: asRelativeSpecifier(shimTsconfig, basePreset),
                    files: [asRelativeSpecifier(shimTsconfig, adminTypes)],
                    ...(shimPaths ? { compilerOptions: { paths: shimPaths } } : {}),
                },
                null,
                4,
            )}\n`,
            ctx.dryRun,
        ),
    );
    recordWrite(
        ctx,
        writeManagedFile(
            shimSpecTsconfig,
            `// ${GENERATED_MARKER} — dedicated spec program: jest types, spec files only.\n${JSON.stringify(
                {
                    extends: asRelativeSpecifier(shimSpecTsconfig, shimTsconfig),
                    compilerOptions: {
                        typeRoots: [
                            asRelativeSpecifier(
                                shimSpecTsconfig,
                                path.join(ctx.administrationRoot, 'node_modules', '@types'),
                            ),
                        ],
                    },
                    files: [
                        asRelativeSpecifier(shimSpecTsconfig, adminTypes),
                        asRelativeSpecifier(shimSpecTsconfig, specTypes),
                    ],
                    include: sourcePaths.flatMap((sp) =>
                        SPEC_FILE_SUFFIXES.map(
                            (suffix) =>
                                `${asRelativeSpecifier(shimSpecTsconfig, path.resolve(ctx.projectRoot, sp))}/**/*.${suffix}`,
                        ),
                    ),
                },
                null,
                4,
            )}\n`,
            ctx.dryRun,
        ),
    );

    const shimModule = (shimPath: string, factoryPath: string, fnName: string, wrapperName: string, dirOpt: string) =>
        [
            `// ${GENERATED_MARKER} — machine-specific path into the installed Administration.`,
            "import path from 'node:path';",
            "import { fileURLToPath } from 'node:url';",
            `import { ${fnName} } from ${JSON.stringify(asRelativeSpecifier(shimPath, factoryPath))};`,
            '',
            'const adminFolder = path.dirname(path.dirname(fileURLToPath(import.meta.url)));',
            '',
            `export * from ${JSON.stringify(asRelativeSpecifier(shimPath, factoryPath))};`,
            '',
            `export function ${wrapperName}(options = {}) {`,
            `    return ${fnName}({ ${dirOpt}: adminFolder, ...options });`,
            '}',
            '',
            `export default ${wrapperName}();`,
            '',
        ].join('\n');

    recordWrite(
        ctx,
        writeManagedFile(
            shimEslint,
            shimModule(
                shimEslint,
                eslintFactory,
                'shopwareAdminExtension',
                'shopwareAdminExtensionConfig',
                'tsconfigRootDir',
            ),
            ctx.dryRun,
        ),
    );
    recordWrite(
        ctx,
        writeManagedFile(
            shimJest,
            shimModule(shimJest, jestFactory, 'shopwareAdminJest', 'shopwareAdminJestConfig', 'rootDir'),
            ctx.dryRun,
        ),
    );
}

function scaffoldExtensionConfigs(
    ctx: SetupContext,
    name: string,
    configDir: string,
    sourcePaths: string[],
    vendor: boolean,
): void {
    const include = sourcePaths.flatMap((sp) => {
        const rel = toPosix(path.relative(configDir, path.resolve(ctx.projectRoot, sp)));
        return SOURCE_EXTENSIONS.map((ext) => `${rel}/**/*.${ext}`);
    });
    const tsconfigPath = path.join(configDir, 'tsconfig.json');
    const eslintPath = path.join(configDir, 'eslint.config.mjs');
    const kind = vendor ? 'Local config' : 'Committed config';
    const tsNote = vendor
        ? 'A composer update removes this file; re-running setup restores it.'
        : 'Safe to edit and commit — keep the "extends".';
    const eslintNote = vendor
        ? 'A composer update removes this file; re-running setup restores it.'
        : 'Safe to edit and commit — keep the import and the ...spread.';

    const tsconfigContent =
        `// ${kind} for ${name}. Extends the generated Shopware bridge in ${SHIM_DIR_NAME}/\n` +
        `// (git-ignored, holds the machine-specific paths). ${tsNote}\n` +
        '// Spec files stay excluded here — the check type-checks them separately with jest types.\n' +
        `${JSON.stringify({ extends: BRIDGE_TSCONFIG_EXTENDS, include, exclude: SPEC_FILE_SUFFIXES.map((s) => `**/*.${s}`) }, null, 4)}\n`;

    const eslintContent = [
        `// ${kind} for ${name}. Composes the generated Shopware bridge in ${SHIM_DIR_NAME}/`,
        `// (git-ignored). ${eslintNote}`,
        `import shopware from '${BRIDGE_ESLINT_SPECIFIER}';`,
        '',
        'export default [',
        '    ...shopware,',
        '    // Add your own rules here.',
        '];',
        '',
    ].join('\n');

    const flatten = (fix: string[]) => fix.map((l) => l.trim()).join(' ');
    if (recordWrite(ctx, writeScaffoldFile(tsconfigPath, tsconfigContent, ctx.dryRun)) === 'skipped') {
        const verdict = tsconfigVerdict(tsconfigPath, relativePosix(ctx.projectRoot, tsconfigPath));
        if (!verdict.composes) {
            ctx.warnings.push({
                message:
                    `${tsconfigPath} already exists and was not touched — ${verdict.detail ?? 'it does not compose the Shopware preset.'} ` +
                    `Fix: ${flatten(describeConfigFix('TypeScript', verdict))}`,
                extension: name,
                typeCheckOrLintOnly: true,
            });
        }
    }

    if (recordWrite(ctx, writeScaffoldFile(eslintPath, eslintContent, ctx.dryRun)) === 'skipped') {
        const verdict = eslintConfigVerdict(eslintPath, relativePosix(ctx.projectRoot, eslintPath));
        if (!verdict.composes) {
            ctx.warnings.push({
                message:
                    `${eslintPath} already exists and was not touched — ${verdict.detail ?? 'it does not compose the Shopware factory.'} ` +
                    `Fix: ${flatten(describeConfigFix('ESLint', verdict))}`,
                extension: name,
                typeCheckOrLintOnly: true,
            });
        }
    }
}

function createBridges(
    ctx: SetupContext,
    projects: ExtensionToolingProject[],
    rootConfigDirs: Record<string, string>,
): void {
    for (const project of projects) {
        if (isPlatformProject(project)) continue;
        try {
            const grouped = new Map<string, string[]>();
            for (const target of project.targets) {
                const ownedDirs = [target.tsconfig, target.eslintConfig]
                    .filter((c): c is OwnedConfig => c !== null)
                    .map((c) => path.dirname(path.resolve(ctx.projectRoot, c.path)));
                const dirs =
                    rootConfigDirs[project.name] !== undefined
                        ? [path.resolve(ctx.projectRoot, project.basePath, rootConfigDirs[project.name])]
                        : [
                              ...new Set(
                                  ownedDirs.length > 0 ? ownedDirs : [path.resolve(ctx.projectRoot, target.adminFolder)],
                              ),
                          ];
                for (const dir of dirs) grouped.set(dir, [...(grouped.get(dir) ?? []), target.sourcePath]);
            }

            for (const [dir, sourcePaths] of grouped) {
                const aliasDirs = [dir, ...sourcePaths.map((sp) => path.dirname(path.resolve(ctx.projectRoot, sp)))];
                const aliasSources = [
                    ...new Map(
                        aliasDirs.map((baseDir) => {
                            const aliasesPath = path.join(baseDir, 'tsconfig.aliases.json');
                            return [aliasesPath, { aliasesPath, baseDir }] as const;
                        }),
                    ).values(),
                ];
                writeBridge(ctx, dir, aliasSources, sourcePaths);
                scaffoldExtensionConfigs(ctx, project.name, dir, sourcePaths, project.vendor);
            }
        } catch (error) {
            ctx.warnings.push({
                message:
                    `Could not write the bridge for ${project.name} into ${project.basePath} ` +
                    `(${error instanceof Error ? error.message : String(error)}) — falling back to the root projection.`,
                extension: project.name,
            });
        }
    }
}

// --- Root projections, IDE bootstraps & .gitignore ---

function ensureEntitySchema(ctx: SetupContext): boolean {
    const schemaPath = path.join(ctx.administrationRoot, 'src', 'entity-schema-definition.d.ts');
    if (fs.existsSync(schemaPath)) return !isGeneratedContent(fs.readFileSync(schemaPath, 'utf8'));

    const stub = [
        '/* eslint-disable */',
        `/* ${GENERATED_MARKER} — STUB.`,
        '   The installation-specific entity schema has not been generated yet, so',
        '   `EntitySchema.Entities` is empty and every entity name fails the type',
        '   check instead of silently degrading to `any`.',
        `   Generate the real file with: ${ctx.commands.generateSchema} */`,
        'declare namespace EntitySchema {',
        '    interface Entities {}',
        '}',
        '',
    ].join('\n');
    recordWrite(ctx, writeManagedFile(schemaPath, stub, ctx.dryRun));
    ctx.warnings.push({
        message:
            'The generated entity schema types are missing; a stub with an empty entity list was created. ' +
            `Run \`${ctx.commands.generateSchema}\` to get installation-specific entity types.`,
        typeCheckOrLintOnly: true,
    });
    return false;
}

function createRootConfigs(
    ctx: SetupContext,
    projects: ExtensionToolingProject[],
): { tsconfig: ManagedFileState; eslintConfig: ManagedFileState } {
    const rootTsPath = path.join(ctx.projectRoot, 'tsconfig.json');
    const uncovered = projects.flatMap((p) => p.targets.filter((t) => t.tsconfig === null));
    const globs = (exts: string[]) => uncovered.flatMap((t) => exts.map((ext) => `${t.sourcePath}/**/*.${ext}`));
    const projection = {
        extends: asRelativeSpecifier(rootTsPath, path.join(ctx.toolingRoot, 'tsconfig.base.json')),
        files: [asRelativeSpecifier(rootTsPath, path.join(ctx.toolingRoot, 'admin-types.d.ts'))],
        include: globs(SOURCE_EXTENSIONS),
        exclude: globs(SPEC_FILE_SUFFIXES),
    };
    const tsState = recordWrite(
        ctx,
        writeManagedFile(
            rootTsPath,
            `// ${GENERATED_MARKER} — covers extension sources no own config governs.\n${JSON.stringify(projection, null, 4)}\n`,
            ctx.dryRun,
        ),
    );
    if (tsState === 'conflict') {
        ctx.instructions.push(
            [
                `${relativePosix(ctx.projectRoot, rootTsPath)} exists and is not managed by this tool. To integrate, add these includes:`,
                ...projection.include.map((glob) => `    "${glob}"`),
                `or remove the file and re-run \`${ctx.commands.setup}\`.`,
            ].join('\n'),
        );
    }

    const extensionRoots = [...new Set(projects.flatMap((p) => p.targets.map((t) => t.sourcePath)))];
    if (extensionRoots.length === 0) return { tsconfig: tsState, eslintConfig: 'skipped' };

    const rootEslintPath = path.join(ctx.projectRoot, 'eslint.config.mjs');
    const factorySpecifier = asRelativeSpecifier(rootEslintPath, path.join(ctx.toolingRoot, 'eslint.mjs'));
    const eslintContent = [
        `// ${GENERATED_MARKER}`,
        `import { shopwareAdminExtension } from ${JSON.stringify(factorySpecifier)};`,
        '',
        'export default shopwareAdminExtension({',
        '    tsconfigRootDir: import.meta.dirname,',
        '    extensionRoots: [',
        ...extensionRoots.map((r) => `        ${JSON.stringify(r)},`),
        '    ],',
        '});',
        '',
    ].join('\n');
    const eslintState = recordWrite(ctx, writeManagedFile(rootEslintPath, eslintContent, ctx.dryRun));
    if (eslintState === 'conflict') {
        ctx.instructions.push(
            [
                `${relativePosix(ctx.projectRoot, rootEslintPath)} exists and is not managed by this tool. To integrate, compose the shared factory:`,
                `    import { shopwareAdminExtension } from ${JSON.stringify(factorySpecifier)};`,
                '    export default [',
                '        ...shopwareAdminExtension({ tsconfigRootDir: import.meta.dirname, extensionRoots: [/* … */] }),',
                '        // your own config',
                '    ];',
            ].join('\n'),
        );
    }

    return { tsconfig: tsState, eslintConfig: eslintState };
}

function nestKeys(settings: Record<string, unknown>): Record<string, unknown> {
    const nested: Record<string, unknown> = {};
    for (const [dotted, value] of Object.entries(settings)) {
        const parts = dotted.split('.');
        let cursor = nested;
        for (const part of parts.slice(0, -1)) {
            cursor[part] = cursor[part] ?? {};
            cursor = cursor[part] as Record<string, unknown>;
        }
        cursor[parts[parts.length - 1]] = value;
    }
    return nested;
}

function createIdeBootstraps(
    ctx: SetupContext,
    adminRelative: string,
    eslintMajor: number,
): Record<string, ManagedFileState> {
    const states: Record<string, ManagedFileState> = {};
    const tsdk = `${adminRelative}/node_modules/typescript/lib`;
    const nodePath = `${adminRelative}/node_modules`;
    const flags = eslintMajor < 10 ? ['v10_config_lookup_from_file'] : [];
    const bootstraps: Array<{ key: string; nested: boolean; settings: Record<string, unknown> }> = [
        {
            key: '.vscode/settings.json',
            nested: false,
            settings: {
                'js/ts.tsdk.path': tsdk,
                'eslint.nodePath': nodePath,
                ...(flags.length > 0 ? { 'eslint.options': { flags } } : {}),
                'eslint.validate': [
                    'javascript',
                    'typescript',
                    'vue',
                    'twig',
                ],
                'files.associations': { '*.html.twig': 'twig' },
            },
        },
        {
            key: '.zed/settings.json',
            nested: true,
            settings: {
                'lsp.vtsls.initialization_options.typescript.tsdk': tsdk,
                'lsp.eslint.settings.nodePath': nodePath,
                ...(flags.length > 0 ? { 'lsp.eslint.settings.options.flags': flags } : {}),
            },
        },
    ];

    for (const { key, nested, settings } of bootstraps) {
        const file = path.join(ctx.projectRoot, ...key.split('/'));
        const shaped = nested ? nestKeys(settings) : settings;
        if (fs.existsSync(file) && !isGeneratedContent(fs.readFileSync(file, 'utf8'))) {
            states[key] = 'skipped';
            recordWrite(ctx, { file, state: 'skipped' });
            const entries = Object.entries(shaped);
            ctx.instructions.push(
                [
                    `${key} is user-owned and was not touched. For IDE support add:`,
                    ...entries.map(([k, v], i) => `    "${k}": ${JSON.stringify(v)}${i < entries.length - 1 ? ',' : ''}`),
                ].join('\n'),
            );
            continue;
        }
        states[key] = recordWrite(
            ctx,
            writeManagedFile(file, `// ${GENERATED_MARKER}\n${JSON.stringify(shaped, null, 4)}\n`, ctx.dryRun),
        );
    }

    states['.idea'] = 'skipped';
    ctx.instructions.push(
        [
            'PhpStorm (configure once, Settings → Languages & Frameworks):',
            `    TypeScript → set "TypeScript" package to ${adminRelative}/node_modules/typescript`,
            '    JavaScript → Code Quality Tools → ESLint → Manual configuration:',
            `        ESLint package: ${adminRelative}/node_modules/eslint`,
            ...(eslintMajor < 10 ? ['        Extra eslint options: --flag v10_config_lookup_from_file'] : []),
        ].join('\n'),
    );

    return states;
}

function ensureGitignoreBlock(
    ctx: SetupContext,
    previouslyOptedOut: boolean,
    previousState: ManifestFileState | undefined,
    noGitignore: boolean,
): { state: ManifestFileState; optedOut: boolean } {
    if (noGitignore || previouslyOptedOut) return { state: 'skipped', optedOut: true };

    const gitignorePath = path.join(ctx.projectRoot, '.gitignore');
    const current = fs.existsSync(gitignorePath) ? fs.readFileSync(gitignorePath, 'utf8') : null;
    if (current !== null && !current.includes(MANAGED_BLOCK_BEGIN)) {
        const lines = current.split(/\r?\n/).map((line) => line.trim());
        if (GITIGNORE_ENTRIES.every((entry) => lines.includes(entry))) return { state: 'skipped', optedOut: false };
        if (previousState === 'managed') {
            ctx.instructions.push(
                'The managed ignore block was removed from .gitignore and is left alone. ' +
                    'Re-add it by re-running after deleting var/admin-extension-tooling/manifest.json, ' +
                    'or silence this with --no-gitignore.',
            );
            return { state: 'skipped', optedOut: false };
        }
    }

    const result = writeManagedBlock(
        gitignorePath,
        [`# Generated by ${ctx.commands.setup} — root projections and IDE bootstraps.`, ...GITIGNORE_ENTRIES],
        ctx.dryRun,
    );
    recordWrite(ctx, result);
    if (result.state === 'conflict') {
        ctx.instructions.push(
            '.gitignore contains a malformed managed block (begin marker without end) and was not touched. ' +
                `Remove or complete the block starting with "${MANAGED_BLOCK_BEGIN}".`,
        );
    }

    return { state: toManifestState(result.state), optedOut: false };
}

// --- Orchestrator & CLI ---

export function setupExtensionTooling(options: SetupExtensionToolingOptions): SetupExtensionToolingResult {
    const projectRoot = path.resolve(options.projectRoot);
    const administrationRoot = path.resolve(options.administrationRoot);
    const bundleDumpPath = pluginsConfigPath(projectRoot);
    const ctx: SetupContext = {
        projectRoot,
        administrationRoot,
        toolingRoot: path.join(administrationRoot, 'extension-tooling'),
        dryRun: options.checkOnly === true,
        commands: resolveToolingCommands(projectRoot, administrationRoot),
        writes: [],
        staleFiles: [],
        warnings: [],
        instructions: [],
    };

    const hostModules = (
        JSON.parse(fs.readFileSync(path.join(ctx.toolingRoot, 'host-modules.json'), 'utf8')) as {
            hostModules: Record<string, string>;
        }
    ).hostModules;
    for (const [moduleName, modulePath] of Object.entries(hostModules)) {
        if (!fs.existsSync(path.join(administrationRoot, modulePath))) {
            ctx.warnings.push({
                message:
                    `Host module "${moduleName}" is declared in host-modules.json but ${modulePath} does not exist ` +
                    'in the installed Administration.',
            });
        }
    }

    const entitySchemaAvailable = ensureEntitySchema(ctx);
    const previousManifest = readPreviousManifest(projectRoot);
    let discovered = discoverProjects(projectRoot, administrationRoot, bundleDumpPath);
    const rootConfigDirs: Record<string, string> = {};

    if (options.rootConfig) {
        if (discovered.some((p) => p.name === options.rootConfig?.extension)) {
            rootConfigDirs[options.rootConfig.extension] = options.rootConfig.dir;
        } else {
            ctx.warnings.push({
                message:
                    `--root-config names the unknown extension ${options.rootConfig.extension}. ` +
                    `Discovered extensions: ${
                        discovered
                            .map((p) => p.name)
                            .sort()
                            .join(', ') || '(none)'
                    }.`,
            });
        }
    }

    createBridges(ctx, discovered, rootConfigDirs);
    discovered = discoverProjects(projectRoot, administrationRoot, bundleDumpPath);

    const rootConfigs = createRootConfigs(ctx, discovered);
    const adminRelative = relativePosix(projectRoot, administrationRoot);
    const ideBootstraps = createIdeBootstraps(ctx, adminRelative, readEslintMajorVersion(administrationRoot));
    const gitignore = ensureGitignoreBlock(
        ctx,
        previousManifest?.gitignore?.optedOut === true,
        previousManifest?.gitignore?.state,
        options.noGitignore === true,
    );

    if (!entitySchemaAvailable) {
        ctx.warnings.push({
            message:
                'Entity schema types are not available — entity names cannot be type-checked. ' +
                `Run \`${ctx.commands.generateSchema}\`.`,
            typeCheckOrLintOnly: true,
        });
    }

    const manifest: ExtensionToolingManifest = {
        version: 3,
        adminRoot: adminRelative,
        entitySchemaAvailable,
        hostModules,
        rootConfigs: {
            tsconfig: toManifestState(rootConfigs.tsconfig),
            eslintConfig: toManifestState(rootConfigs.eslintConfig),
        },
        ideBootstraps: Object.fromEntries(Object.entries(ideBootstraps).map(([k, s]) => [k, toManifestState(s)])),
        gitignore,
        projects: discovered,
    };

    const manifestPath = path.join(projectRoot, STATE_DIR, 'manifest.json');
    recordWrite(ctx, writeStateFile(manifestPath, `${JSON.stringify(manifest, null, 4)}\n`, ctx.dryRun));

    return {
        manifest,
        manifestPath,
        writes: ctx.writes,
        staleFiles: ctx.staleFiles,
        warnings: ctx.warnings,
        instructions: ctx.instructions,
        changed: ctx.staleFiles.length > 0 || ctx.writes.some((w) => w.state === 'created' || w.state === 'updated'),
    };
}

const SETUP_COMMAND: CommandSpec = {
    command: 'admin:setup-extension-tooling',
    description:
        'Generate TypeScript/ESLint configs and IDE bootstraps for installed Administration extensions.\n' +
        'EXPERIMENTAL: not covered by the backwards-compatibility promise — the command name, the flags\n' +
        'below, the generated-file layout and the manifest format can change in any release.',
    flags: [
        { name: '--check', description: 'Report what would change, write nothing. Exit 1 on drift.' },
        { name: '--no-gitignore', description: 'Never manage the ignore block in the project .gitignore.' },
        {
            name: '--if-enabled',
            description:
                'Run only when the ADMIN_EXTENSION_TOOLING feature flag is enabled (e.g. in .env); otherwise ' +
                'exit 0 without touching anything. Used by the `composer setup` chain.',
        },
        {
            name: '--root-config',
            value: 'required',
            valueName: '<Extension>:<dir>',
            description:
                'Bridge the named extension once beside the package-level config in <dir> (relative to the ' +
                'extension root) instead of beside each config it owns.',
        },
        {
            name: '--project-root',
            value: 'required',
            valueName: '<path>',
            description:
                'Shop root to set up (defaults to the PROJECT_ROOT env). Set this when running from a ' +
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

export function runSetupCli(argv: string[]): number {
    let parsed;
    try {
        parsed = parseCli(argv, SETUP_COMMAND);
    } catch (error) {
        if (error instanceof CliUsageError) {
            console.error(`${error.message}\n\n${renderHelp(SETUP_COMMAND)}`);
            return 2;
        }
        throw error;
    }

    if (parsed.help) {
        console.log(renderHelp(SETUP_COMMAND));
        return 0;
    }

    const flagVal = process.env.ADMIN_EXTENSION_TOOLING;
    if (parsed.flags.has('--if-enabled') && !(flagVal && flagVal !== '0' && flagVal !== 'false')) {
        console.log(
            'Administration extension tooling: skipped — set ADMIN_EXTENSION_TOOLING=1 (e.g. in .env) to run ' +
                'this experimental step during composer setup.',
        );
        return 0;
    }

    const administrationRoot = path.resolve(parsed.values['--administration-root'] ?? path.resolve(__dirname, '../..'));
    const projectRoot = parsed.values['--project-root'] ?? process.env.PROJECT_ROOT;
    if (!projectRoot) {
        console.error(`PROJECT_ROOT or --project-root is required.\n\n${renderHelp(SETUP_COMMAND)}`);
        return 2;
    }

    const checkFlag = parsed.flags.has('--check');
    const rootConfigValue = parsed.values['--root-config'];
    let rootConfig: { extension: string; dir: string } | undefined;
    if (rootConfigValue !== undefined) {
        const sep = rootConfigValue.indexOf(':');
        if (sep <= 0 || sep === rootConfigValue.length - 1) {
            console.error(
                `--root-config expects <Extension>:<dir>, got "${rootConfigValue}".\n\n${renderHelp(SETUP_COMMAND)}`,
            );
            return 2;
        }
        rootConfig = { extension: rootConfigValue.slice(0, sep), dir: rootConfigValue.slice(sep + 1) };
    }

    try {
        const result = setupExtensionTooling({
            projectRoot,
            administrationRoot,
            rootConfig,
            checkOnly: checkFlag,
            noGitignore: parsed.flags.has('--no-gitignore'),
        });
        console.log(
            renderSetupReport(result, {
                checkOnly: checkFlag,
                showFlagHint: !checkFlag,
                commands: resolveToolingCommands(path.resolve(projectRoot), administrationRoot),
            }),
        );
        return checkFlag && result.changed ? 1 : 0;
    } catch (error) {
        console.error(error instanceof Error ? error.message : error);
        return 1;
    }
}

if (require.main === module) {
    process.exitCode = runSetupCli(process.argv.slice(2));
}
