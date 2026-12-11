/**
 * @sw-package framework
 *
 * Everything setup writes outside the extensions: the entity-schema stub in the
 * Administration, and in the project root the tsconfig/eslint projections, the
 * IDE bootstraps and the managed `.gitignore` block. A file a human owns is never
 * overwritten; the run prints how to integrate with it instead.
 */

import fs from 'fs';
import path from 'path';
import { generatedJson, record, toManifestState, warnTypeCheckOrLint, writeGenerated } from './setup-context';
import type { GeneratorContext } from './setup-context';
import { SOURCE_EXTENSIONS, SPEC_FILE_SUFFIXES } from './setup-extension-files';
import {
    GENERATED_MARKER,
    MANAGED_BLOCK_BEGIN,
    asRelativeSpecifier,
    isGeneratedContent,
    relativePosix,
    writeManagedBlock,
} from './shared';
import type { ExtensionToolingProject, ManagedFileState, ManifestFileState } from './shared';

const GITIGNORE_ENTRIES = ['/tsconfig.json', '/eslint.config.mjs', '/.zed/'];

/**
 * Whether the real entity schema types exist. When the file is missing, a stub
 * with an empty entity list is written, so every entity name fails the type
 * check loudly instead of silently degrading to `any`.
 */
export function ensureEntitySchema(context: GeneratorContext): boolean {
    const entitySchemaPath = path.join(context.administrationRoot, 'src', 'entity-schema-definition.d.ts');

    if (fs.existsSync(entitySchemaPath)) {
        return !isGeneratedContent(fs.readFileSync(entitySchemaPath, 'utf8'));
    }

    const stubContent = [
        '/* eslint-disable */',
        `/* ${GENERATED_MARKER} — STUB.`,
        '   The installation-specific entity schema has not been generated yet, so',
        '   `EntitySchema.Entities` is empty and every entity name fails the type',
        '   check instead of silently degrading to `any`.',
        `   Generate the real file with: ${context.commands.generateSchema} */`,
        'declare namespace EntitySchema {',
        '    interface Entities {}',
        '}',
        '',
    ].join('\n');

    writeGenerated(context, entitySchemaPath, stubContent);
    warnTypeCheckOrLint(
        context,
        'The generated entity schema types are missing; a stub with an empty entity list was created. ' +
            `Run \`${context.commands.generateSchema}\` to get installation-specific entity types.`,
    );

    return false;
}

/**
 * The root tsconfig type-checks every source root no extension config governs —
 * normally none, because bridging scaffolds a config beside each root. It is
 * the fallback for a root whose bridge could not be written and for the --check
 * dry run, where no bridge exists yet.
 */
export function createRootTsconfig(context: GeneratorContext, projects: ExtensionToolingProject[]): ManagedFileState {
    const rootTsconfigPath = path.join(context.projectRoot, 'tsconfig.json');
    const uncovered = projects.flatMap((project) => project.targets.filter((target) => target.tsconfig === null));
    // The config sits at the project root, so the project-root-relative source
    // paths are already the right prefix for both globs.
    const globs = (extensions: string[]): string[] =>
        uncovered.flatMap((target) => extensions.map((extension) => `${target.sourcePath}/**/*.${extension}`));
    const projection = {
        extends: asRelativeSpecifier(rootTsconfigPath, path.join(context.toolingRoot, 'tsconfig.base.json')),
        files: [asRelativeSpecifier(rootTsconfigPath, path.join(context.toolingRoot, 'admin-types.d.ts'))],
        include: globs(SOURCE_EXTENSIONS),
        exclude: globs(SPEC_FILE_SUFFIXES),
    };
    const state = writeGenerated(
        context,
        rootTsconfigPath,
        generatedJson(projection, 'covers extension sources no own config governs.'),
    );

    if (state === 'conflict') {
        context.instructions.push(
            [
                `${relativePosix(context.projectRoot, rootTsconfigPath)} exists and is not managed by this tool. ` +
                    'To integrate, add these includes:',
                ...projection.include.map((glob) => `    "${glob}"`),
                `or remove the file and re-run \`${context.commands.setup}\`.`,
            ].join('\n'),
        );
    }

    return state;
}

export function createRootEslintConfig(context: GeneratorContext, projects: ExtensionToolingProject[]): ManagedFileState {
    const rootEslintPath = path.join(context.projectRoot, 'eslint.config.mjs');
    const extensionRoots = [...new Set(projects.flatMap((project) => project.targets.map((target) => target.sourcePath)))];

    // Without extension roots the factory would fall back to project-wide globs
    // and lint files outside the Administration (e.g. real server-side Twig), so
    // the root config is skipped instead of written empty.
    if (extensionRoots.length === 0) {
        return 'skipped';
    }

    const factorySpecifier = JSON.stringify(
        asRelativeSpecifier(rootEslintPath, path.join(context.toolingRoot, 'eslint.mjs')),
    );
    const content = [
        `// ${GENERATED_MARKER}`,
        `import { shopwareAdminExtension } from ${factorySpecifier};`,
        '',
        'export default shopwareAdminExtension({',
        '    tsconfigRootDir: import.meta.dirname,',
        '    extensionRoots: [',
        ...extensionRoots.map((extensionRoot) => `        ${JSON.stringify(extensionRoot)},`),
        '    ],',
        '});',
        '',
    ].join('\n');
    const state = writeGenerated(context, rootEslintPath, content);

    if (state === 'conflict') {
        context.instructions.push(
            [
                `${relativePosix(context.projectRoot, rootEslintPath)} exists and is not managed by this tool. ` +
                    'To integrate, compose the shared factory:',
                `    import { shopwareAdminExtension } from ${factorySpecifier};`,
                '    export default [',
                '        ...shopwareAdminExtension({ tsconfigRootDir: import.meta.dirname, extensionRoots: [/* … */] }),',
                '        // your own config',
                '    ];',
            ].join('\n'),
        );
    }

    return state;
}

/**
 * VS Code and Zed settings that point the editor at the Administration's
 * TypeScript and ESLint, plus printed PhpStorm steps (its settings live in .idea
 * internals we never write). A user-owned settings file is left alone and the
 * settings are printed as a paste-ready fragment instead.
 */
export function createIdeBootstraps(
    context: GeneratorContext,
    adminRelative: string,
    eslintMajorVersion: number,
): Record<string, ManagedFileState> {
    const states: Record<string, ManagedFileState> = {};
    const tsdk = `${adminRelative}/node_modules/typescript/lib`;
    const nodePath = `${adminRelative}/node_modules`;
    const flags = eslintMajorVersion < 10 ? ['v10_config_lookup_from_file'] : [];
    // VS Code takes the dotted keys literally, Zed nests them.
    const bootstraps: Array<{ key: string; settings: Record<string, unknown> }> = [
        {
            key: '.vscode/settings.json',
            settings: {
                // `typescript.tsdk` is deprecated in favour of this key.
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
            settings: nestKeys({
                'lsp.vtsls.initialization_options.typescript.tsdk': tsdk,
                'lsp.eslint.settings.nodePath': nodePath,
                ...(flags.length > 0 ? { 'lsp.eslint.settings.options.flags': flags } : {}),
            }),
        },
    ];

    for (const { key, settings } of bootstraps) {
        const file = path.join(context.projectRoot, ...key.split('/'));

        if (fs.existsSync(file) && !isGeneratedContent(fs.readFileSync(file, 'utf8'))) {
            states[key] = 'skipped';
            record(context, { file, state: 'skipped' });
            // The project-relative `key`, not the absolute `file`: a path printed
            // from inside a container is only clickable when it resolves against
            // the workspace root.
            context.instructions.push(
                [`${key} is user-owned and was not touched. For IDE support add:`, ...settingsFragment(settings)].join('\n'),
            );

            continue;
        }

        states[key] = writeGenerated(context, file, generatedJson(settings));
    }

    states['.idea'] = 'skipped';
    context.instructions.push(
        [
            'PhpStorm (configure once, Settings → Languages & Frameworks):',
            `    TypeScript → set "TypeScript" package to ${adminRelative}/node_modules/typescript`,
            '    JavaScript → Code Quality Tools → ESLint → Manual configuration:',
            `        ESLint package: ${adminRelative}/node_modules/eslint`,
            ...(eslintMajorVersion < 10 ? ['        Extra eslint options: --flag v10_config_lookup_from_file'] : []),
        ].join('\n'),
    );

    return states;
}

/**
 * The settings as a paste-ready JSON fragment: one `"key": value,` per line,
 * indented to sit inside an existing object, without a comma after the last
 * entry so it is valid wherever it is pasted.
 */
function settingsFragment(settings: Record<string, unknown>): string[] {
    const entries = Object.entries(settings);

    return entries.map(
        ([name, value], index) => `    "${name}": ${JSON.stringify(value)}${index < entries.length - 1 ? ',' : ''}`,
    );
}

/** Expands dotted setting keys into the nested objects Zed expects. */
function nestKeys(settings: Record<string, unknown>): Record<string, unknown> {
    const nested: Record<string, unknown> = {};

    for (const [dottedKey, value] of Object.entries(settings)) {
        const segments = dottedKey.split('.');
        let cursor = nested;

        for (const segment of segments.slice(0, -1)) {
            cursor[segment] = cursor[segment] ?? {};
            cursor = cursor[segment] as Record<string, unknown>;
        }

        cursor[segments[segments.length - 1]] = value;
    }

    return nested;
}

/**
 * Keeps the generated root files out of git through a fenced block in the
 * project .gitignore. The block is ours, every other line the user's: a user
 * who deleted the block keeps it deleted, entries the file already covers (the
 * platform monorepo commits its own) make the block unnecessary, and
 * --no-gitignore opts out for good (persisted in the manifest).
 */
export function ensureGitignoreBlock(
    context: GeneratorContext,
    previouslyOptedOut: boolean,
    previousState: ManifestFileState | undefined,
    noGitignore: boolean,
): { state: ManifestFileState; optedOut: boolean } {
    if (noGitignore || previouslyOptedOut) {
        return { state: 'skipped', optedOut: true };
    }

    const gitignorePath = path.join(context.projectRoot, '.gitignore');
    const currentContent = fs.existsSync(gitignorePath) ? fs.readFileSync(gitignorePath, 'utf8') : null;

    if (currentContent !== null && !currentContent.includes(MANAGED_BLOCK_BEGIN)) {
        const lines = currentContent.split(/\r?\n/).map((line) => line.trim());

        if (GITIGNORE_ENTRIES.every((entry) => lines.includes(entry))) {
            return { state: 'skipped', optedOut: false };
        }

        if (previousState === 'managed') {
            context.instructions.push(
                'The managed ignore block was removed from .gitignore and is left alone. ' +
                    'Re-add it by re-running after deleting var/admin-extension-tooling/manifest.json, ' +
                    'or silence this with --no-gitignore.',
            );

            return { state: 'skipped', optedOut: false };
        }
    }

    const state = record(
        context,
        writeManagedBlock(
            gitignorePath,
            [`# Generated by ${context.commands.setup} — root projections and IDE bootstraps.`, ...GITIGNORE_ENTRIES],
            context.dryRun,
        ),
    );

    if (state === 'conflict') {
        context.instructions.push(
            '.gitignore contains a malformed managed block (begin marker without end) and was not touched. ' +
                `Remove or complete the block starting with "${MANAGED_BLOCK_BEGIN}".`,
        );
    }

    return { state: toManifestState(state), optedOut: false };
}
