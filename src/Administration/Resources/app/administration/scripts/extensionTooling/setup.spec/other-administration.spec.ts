/**
 * @sw-package framework
 *
 * Setup against an Administration other than the one running the tooling, for
 * example the lowest Shopware version an extension supports. The type surface
 * comes from that Administration, the tools and presets from the running one.
 */

import fs from 'fs';
import path from 'path';
import { setupExtensionTooling } from '../setup';
import { STATE_DIR } from '../shared';
import {
    cleanupTempProject,
    syntheticEntitySchema,
    writeFile,
    writeZeroConfigPlugin,
    writePluginsConfig,
} from '../test-helpers';
import { createSetupProject } from './fixtures';

/** An Administration from before extension-tooling/ existed: sources, schema and node_modules only. */
function createOlderAdministration(projectRoot: string): string {
    const administrationRoot = path.join(projectRoot, 'var/cache/shopware-6.7.0.0/administration');

    writeFile(path.join(administrationRoot, 'src/global.types.ts'), ['interface ServiceContainer {}', 'export {};']);
    writeFile(path.join(administrationRoot, 'src/entity-schema-definition.d.ts'), syntheticEntitySchema);
    writeFile(path.join(administrationRoot, 'src/module/sw-flow/service/index.ts'), [
        'declare global { interface ServiceContainer { flowBuilderService: unknown } }',
        'export {};',
    ]);
    writeFile(path.join(administrationRoot, 'src/module/sw-flow/service/index.spec.ts'), [
        'interface ServiceContainer {}',
    ]);
    writeFile(path.join(administrationRoot, 'node_modules/vue/package.json'), '{"name":"vue"}\n');

    return administrationRoot;
}

function readGenerated(file: string): string {
    return fs.readFileSync(file, 'utf8');
}

/** The target a relative specifier in `fromFile` points at. */
function resolveFrom(fromFile: string, specifier: string): string {
    return path.resolve(path.dirname(fromFile), specifier);
}

/**
 * Checking against another Shopware version needs the tooling and the Shopware
 * codebase decoupled, without relying on files only recent versions ship.
 * @behavior
 * @see https://github.com/shopware/shopware-cli/issues/1727#issuecomment-7549869720
 */
describe('scripts/extensionTooling/setup against another Administration', () => {
    let projectRoot: string;
    let toolingAdministrationRoot: string;
    let administrationRoot: string;
    let surfaceDir: string;

    beforeEach(() => {
        ({ projectRoot, administrationRoot: toolingAdministrationRoot } = createSetupProject('sw-tooling-other-admin-'));
        administrationRoot = createOlderAdministration(projectRoot);
        surfaceDir = path.join(projectRoot, STATE_DIR, 'type-surface');
        writeZeroConfigPlugin({ projectRoot, pluginPath: 'custom/plugins/ZeroConfig' });
        writePluginsConfig(projectRoot, [
            {
                technicalName: 'ZeroConfig',
                basePath: 'custom/plugins/ZeroConfig/src',
                administrationPath: 'Resources/app/administration/src',
            },
        ]);
    });

    afterEach(() => {
        cleanupTempProject(projectRoot);
    });

    /** @behavior */
    it('generates a preset whose host paths point into the checked Administration', () => {
        setupExtensionTooling({ projectRoot, administrationRoot, toolingAdministrationRoot });

        const presetPath = path.join(surfaceDir, 'tsconfig.base.json');
        const preset = JSON.parse(readGenerated(presetPath).replace(/^\/\/.*\n/, '')) as {
            compilerOptions: { paths: Record<string, string[]> };
        };

        expect(preset.compilerOptions.paths.vue.map((target) => resolveFrom(presetPath, target))).toEqual([
            path.join(administrationRoot, 'node_modules/vue'),
        ]);
    });

    /** @behavior */
    it('imports the surface files the checked Administration has, including its ServiceContainer augmentations', () => {
        setupExtensionTooling({ projectRoot, administrationRoot, toolingAdministrationRoot });

        const entryPath = path.join(surfaceDir, 'admin-types.d.ts');
        const imported = [...readGenerated(entryPath).matchAll(/^import '(.+)';$/gm)].map((match) =>
            resolveFrom(entryPath, match[1]),
        );

        expect(imported).toEqual([
            path.join(administrationRoot, 'src/global.types'),
            path.join(administrationRoot, 'src/entity-schema-definition'),
            path.join(administrationRoot, 'src/module/sw-flow/service'),
        ]);
    });

    /** @behavior */
    it('points the bridge at the generated surface and the tooling factories', () => {
        setupExtensionTooling({ projectRoot, administrationRoot, toolingAdministrationRoot });

        const shimDir = path.join(projectRoot, 'custom/plugins/ZeroConfig/src/Resources/app/administration/.shopware');
        const shimTsconfigPath = path.join(shimDir, 'tsconfig.json');
        const shimTsconfig = JSON.parse(readGenerated(shimTsconfigPath).replace(/^\/\/.*\n/, '')) as {
            extends: string;
            files: string[];
        };
        const shimEslint = readGenerated(path.join(shimDir, 'eslint.mjs'));
        const factorySpecifier = /from "(.+\/eslint\.mjs)"/.exec(shimEslint)?.[1] ?? '';

        expect(resolveFrom(shimTsconfigPath, shimTsconfig.extends)).toBe(path.join(surfaceDir, 'tsconfig.base.json'));
        expect(shimTsconfig.files.map((file) => resolveFrom(shimTsconfigPath, file))).toEqual([
            path.join(surfaceDir, 'admin-types.d.ts'),
        ]);
        expect(path.resolve(shimDir, factorySpecifier)).toBe(
            path.join(toolingAdministrationRoot, 'extension-tooling', 'eslint.mjs'),
        );
    });

    /** @behavior */
    it('merges extension aliases with host paths into the checked Administration', () => {
        const adminFolder = path.join(projectRoot, 'custom/plugins/ZeroConfig/src/Resources/app/administration');
        writeFile(path.join(adminFolder, 'tsconfig.aliases.json'), '{ "ZeroConfig/*": ["./src/*"] }\n');

        const result = setupExtensionTooling({ projectRoot, administrationRoot, toolingAdministrationRoot });

        const shimTsconfigPath = path.join(adminFolder, '.shopware/tsconfig.json');
        const shimTsconfig = JSON.parse(readGenerated(shimTsconfigPath).replace(/^\/\/.*\n/, '')) as {
            compilerOptions: { paths: Record<string, string[]> };
        };
        const resolved = (alias: string): string[] =>
            shimTsconfig.compilerOptions.paths[alias].map((target) => resolveFrom(shimTsconfigPath, target));

        expect(result.warnings).toEqual([]);
        expect(resolved('vue')).toEqual([path.join(administrationRoot, 'node_modules/vue')]);
        expect(resolved('ZeroConfig/*')).toEqual([path.join(adminFolder, 'src/*')]);
    });

    /** @characterization */
    it('points the IDE at the TypeScript of the Administration running the tooling', () => {
        setupExtensionTooling({ projectRoot, administrationRoot, toolingAdministrationRoot });

        const vscode = readGenerated(path.join(projectRoot, '.vscode/settings.json'));

        expect(vscode).toContain(
            '"vendor/shopware/administration/Resources/app/administration/node_modules/typescript/lib"',
        );
    });

    /** @characterization */
    it('keeps the committed surface and generates nothing when both Administrations are the same', () => {
        setupExtensionTooling({ projectRoot, administrationRoot: toolingAdministrationRoot });

        const shimTsconfig = readGenerated(
            path.join(projectRoot, 'custom/plugins/ZeroConfig/src/Resources/app/administration/.shopware/tsconfig.json'),
        );

        expect(shimTsconfig).toContain('extension-tooling/tsconfig.base.json');
        expect(shimTsconfig).toContain('extension-tooling/admin-types.d.ts');
        expect(fs.existsSync(surfaceDir)).toBe(false);
    });

    /** @characterization */
    it('names the root it expected when the checked directory is not an Administration', () => {
        expect(() =>
            setupExtensionTooling({
                projectRoot,
                administrationRoot: path.join(projectRoot, 'var/cache/empty'),
                toolingAdministrationRoot,
            }),
        ).toThrow('global.types.ts does not exist');
    });
});
