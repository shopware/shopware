/**
 * @sw-package framework
 *
 * The type surface extension programs compile against. Checked against the
 * Administration running the tooling, it is the committed preset and type entry
 * in extension-tooling/. Checked against another Administration, for example
 * the lowest Shopware version an extension supports, both files are generated
 * into the state directory from that Administration's sources. It may predate
 * extension-tooling/ or ship an older one, so nothing is read from there.
 */

import fs from 'fs';
import path from 'path';
import { record } from './setup-context';
import type { GeneratorContext, TypeSurface } from './setup-context';
import { GENERATED_MARKER, STATE_DIR, asRelativeSpecifier, canonicalizePath, toPosix, writeManagedFile } from './shared';

const GLOBAL_TYPES = 'src/global.types.ts';
const ENTITY_SCHEMA = 'src/entity-schema-definition.d.ts';

/**
 * Surface files taken when the Administration has them, relative to its root.
 * Every Administration has global.types.ts, the entity schema is generated per
 * installation, and the others arrived in later Shopware versions.
 */
const SURFACE_FILES = [
    GLOBAL_TYPES,
    ENTITY_SCHEMA,
    'src/html-shim.d.ts',
    'src/shopware-virtual-modules.d.ts',
    'build/vue-setup-transform/shopware-setup-macros.d.ts',
];

/**
 * @private
 */
export function ownTypeSurface(toolingRoot: string): TypeSurface {
    return {
        preset: path.join(toolingRoot, 'tsconfig.base.json'),
        entry: path.join(toolingRoot, 'admin-types.d.ts'),
    };
}

function checksOtherAdministration(context: GeneratorContext): boolean {
    return canonicalizePath(context.checkedAdministrationRoot) !== canonicalizePath(context.administrationRoot);
}

/** TypeScript sources below `directory`, following linked folders, which a path repository install may contain. */
function listSources(directory: string, visited = new Set<string>()): string[] {
    const real = canonicalizePath(directory);

    if (visited.has(real) || !fs.existsSync(directory)) {
        return [];
    }

    visited.add(real);

    return fs
        .readdirSync(directory)
        .sort()
        .flatMap((name) => {
            const file = path.join(directory, name);

            if (fs.statSync(file).isDirectory()) {
                return name === 'node_modules' ? [] : listSources(file, visited);
            }

            return name.endsWith('.ts') && !name.includes('.spec.') ? [file] : [];
        });
}

/**
 * The files of the type surface of the given Administration, absolute. Besides
 * the fixed list, every module under src/ that augments `ServiceContainer`
 * belongs to it, the same criterion type-surface.spec.ts guards the committed
 * admin-types.d.ts with.
 *
 * @private
 */
export function discoverTypeSurfaceFiles(administrationRoot: string): string[] {
    const globalTypes = path.join(administrationRoot, GLOBAL_TYPES);

    if (!fs.existsSync(globalTypes)) {
        throw new Error(`${globalTypes} does not exist. Is ${administrationRoot} the root of a Shopware Administration?`);
    }

    const fixed = SURFACE_FILES.map((file) => path.join(administrationRoot, file)).filter((file) => fs.existsSync(file));
    const augmentations = listSources(path.join(administrationRoot, 'src')).filter(
        (file) => !file.endsWith('.d.ts') && fs.readFileSync(file, 'utf8').includes('interface ServiceContainer'),
    );

    return [...new Set([...fixed, ...augmentations])];
}

function importSpecifier(fromFile: string, targetFile: string): string {
    return asRelativeSpecifier(fromFile, targetFile)
        .replace(/\.d\.ts$/, '')
        .replace(/\.ts$/, '')
        .replace(/\/index$/, '');
}

/** The tooling preset with its host paths moved from the running Administration onto the checked one. */
function presetContent(context: GeneratorContext, presetPath: string): string {
    const toolingPresetPath = path.join(context.toolingRoot, 'tsconfig.base.json');
    const toolingPreset = JSON.parse(fs.readFileSync(toolingPresetPath, 'utf8')) as {
        compilerOptions?: { paths?: Record<string, string[]> };
    };
    const paths = Object.fromEntries(
        Object.entries(toolingPreset.compilerOptions?.paths ?? {}).map(([moduleName, targets]) => [
            moduleName,
            targets.map((target) => {
                const inTooling = path.resolve(path.dirname(toolingPresetPath), target);
                const inChecked = path.join(
                    context.checkedAdministrationRoot,
                    path.relative(context.administrationRoot, inTooling),
                );

                return asRelativeSpecifier(presetPath, inChecked);
            }),
        ]),
    );
    const preset = {
        ...toolingPreset,
        compilerOptions: { ...toolingPreset.compilerOptions, paths },
    };

    return `// ${GENERATED_MARKER} — the tooling preset, with host paths into ${toPosix(context.checkedAdministrationRoot)}.\n${JSON.stringify(
        preset,
        null,
        4,
    )}\n`;
}

function entryContent(context: GeneratorContext, entryPath: string, files: string[]): string {
    const nodeTypes = [context.checkedAdministrationRoot, context.administrationRoot]
        .map((root) => path.join(root, 'node_modules', '@types', 'node', 'index.d.ts'))
        .find((file) => fs.existsSync(file));

    return [
        `/* ${GENERATED_MARKER} — the type surface of ${toPosix(context.checkedAdministrationRoot)}. */`,
        '',
        ...(nodeTypes ? [`/// <reference path="${asRelativeSpecifier(entryPath, nodeTypes)}" />`, ''] : []),
        ...files.map((file) => `import '${importSpecifier(entryPath, file)}';`),
        '',
    ].join('\n');
}

/**
 * The type surface for this run. Checked against another Administration, it is
 * (re)generated into `<project>/var/admin-extension-tooling/type-surface/`.
 * That Administration must bring its own entity schema: a stub is only ever
 * written into the running one.
 *
 * @private
 */
export function resolveTypeSurface(context: GeneratorContext): TypeSurface {
    if (!checksOtherAdministration(context)) {
        return ownTypeSurface(context.toolingRoot);
    }

    const files = discoverTypeSurfaceFiles(context.checkedAdministrationRoot);
    const entitySchema = path.join(context.checkedAdministrationRoot, ENTITY_SCHEMA);

    if (!files.includes(entitySchema)) {
        throw new Error(
            `${entitySchema} does not exist. Generate it in an installation of that Shopware version, ` +
                'for example with "composer admin:generate-entity-schema-types" in its platform checkout.',
        );
    }

    const directory = path.join(context.projectRoot, STATE_DIR, 'type-surface');
    const surface = {
        preset: path.join(directory, 'tsconfig.base.json'),
        entry: path.join(directory, 'admin-types.d.ts'),
    };

    record(context, writeManagedFile(surface.preset, presetContent(context, surface.preset), context.dryRun));
    record(context, writeManagedFile(surface.entry, entryContent(context, surface.entry, files), context.dryRun));

    return surface;
}
