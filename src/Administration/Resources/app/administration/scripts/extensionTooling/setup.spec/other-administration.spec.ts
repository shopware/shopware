/**
 * @sw-package framework
 *
 * Setup checked against the Administration of another Shopware version, for
 * example the lowest one an extension supports. The type surface comes from
 * that Administration, the tools and presets from the running one.
 */

import fs from 'fs';
import path from 'path';
import { runSetupCli, setupExtensionTooling } from '../setup';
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
    const checkedAdministrationRoot = path.join(projectRoot, 'var/cache/shopware-6.7.0.0/administration');

    writeFile(path.join(checkedAdministrationRoot, 'src/global.types.ts'), [
        'interface ServiceContainer {}',
        'export {};',
    ]);
    writeFile(path.join(checkedAdministrationRoot, 'src/entity-schema-definition.d.ts'), syntheticEntitySchema);
    writeFile(path.join(checkedAdministrationRoot, 'src/module/sw-flow/service/index.ts'), [
        'declare global { interface ServiceContainer { flowBuilderService: unknown } }',
        'export {};',
    ]);
    writeFile(path.join(checkedAdministrationRoot, 'src/module/sw-flow/service/index.spec.ts'), [
        'interface ServiceContainer {}',
    ]);
    writeFile(path.join(checkedAdministrationRoot, 'node_modules/vue/package.json'), '{"name":"vue"}\n');

    return checkedAdministrationRoot;
}

/** A generated tsconfig without its leading comment line. */
function readGeneratedJson<T>(file: string): T {
    return JSON.parse(fs.readFileSync(file, 'utf8').replace(/^\/\/.*\n/, '')) as T;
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
    let administrationRoot: string;
    let checkedAdministrationRoot: string;
    let surfaceDir: string;
    let adminFolder: string;

    beforeEach(() => {
        ({ projectRoot, administrationRoot } = createSetupProject('sw-tooling-other-admin-'));
        checkedAdministrationRoot = createOlderAdministration(projectRoot);
        surfaceDir = path.join(projectRoot, STATE_DIR, 'type-surface');
        adminFolder = path.join(projectRoot, 'custom/plugins/ZeroConfig/src/Resources/app/administration');
        writeZeroConfigPlugin({ projectRoot, pluginPath: 'custom/plugins/ZeroConfig' });
        writePluginsConfig(projectRoot, [
            {
                technicalName: 'administration',
                basePath: 'vendor/shopware/administration',
                administrationPath: 'Resources/app/administration/src',
            },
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
        setupExtensionTooling({ projectRoot, administrationRoot, checkedAdministrationRoot });

        const presetPath = path.join(surfaceDir, 'tsconfig.base.json');
        const preset = readGeneratedJson<{ compilerOptions: { paths: Record<string, string[]> } }>(presetPath);

        expect(preset.compilerOptions.paths.vue.map((target) => resolveFrom(presetPath, target))).toEqual([
            path.join(checkedAdministrationRoot, 'node_modules/vue'),
        ]);
    });

    /** @behavior */
    it('imports the surface files the checked Administration has, including its ServiceContainer augmentations', () => {
        setupExtensionTooling({ projectRoot, administrationRoot, checkedAdministrationRoot });

        const entryPath = path.join(surfaceDir, 'admin-types.d.ts');
        const imported = [...fs.readFileSync(entryPath, 'utf8').matchAll(/^import '(.+)';$/gm)].map((match) =>
            resolveFrom(entryPath, match[1]),
        );

        expect(imported).toEqual([
            path.join(checkedAdministrationRoot, 'src/global.types'),
            path.join(checkedAdministrationRoot, 'src/entity-schema-definition'),
            path.join(checkedAdministrationRoot, 'src/module/sw-flow/service'),
        ]);
    });

    /** @behavior */
    it('points the bridge at the generated surface and the factories of the running Administration', () => {
        setupExtensionTooling({ projectRoot, administrationRoot, checkedAdministrationRoot });

        const shimTsconfigPath = path.join(adminFolder, '.shopware/tsconfig.json');
        const shimTsconfig = readGeneratedJson<{ extends: string; files: string[] }>(shimTsconfigPath);
        const shimEslint = fs.readFileSync(path.join(adminFolder, '.shopware/eslint.mjs'), 'utf8');
        const factorySpecifier = /from "(.+\/eslint\.mjs)"/.exec(shimEslint)?.[1] ?? '';

        expect(resolveFrom(shimTsconfigPath, shimTsconfig.extends)).toBe(path.join(surfaceDir, 'tsconfig.base.json'));
        expect(shimTsconfig.files.map((file) => resolveFrom(shimTsconfigPath, file))).toEqual([
            path.join(surfaceDir, 'admin-types.d.ts'),
        ]);
        expect(path.resolve(adminFolder, '.shopware', factorySpecifier)).toBe(
            path.join(administrationRoot, 'extension-tooling', 'eslint.mjs'),
        );
    });

    /** @behavior */
    it('merges extension aliases with host paths into the checked Administration', () => {
        writeFile(path.join(adminFolder, 'tsconfig.aliases.json'), '{ "ZeroConfig/*": ["./src/*"] }\n');

        const result = setupExtensionTooling({ projectRoot, administrationRoot, checkedAdministrationRoot });

        const shimTsconfigPath = path.join(adminFolder, '.shopware/tsconfig.json');
        const shimTsconfig = readGeneratedJson<{ compilerOptions: { paths: Record<string, string[]> } }>(shimTsconfigPath);
        const resolved = (alias: string): string[] =>
            shimTsconfig.compilerOptions.paths[alias].map((target) => resolveFrom(shimTsconfigPath, target));

        expect(result.warnings).toEqual([]);
        expect(resolved('vue')).toEqual([path.join(checkedAdministrationRoot, 'node_modules/vue')]);
        expect(resolved('ZeroConfig/*')).toEqual([path.join(adminFolder, 'src/*')]);
    });

    /** @behavior */
    it('discovers extensions against the running Administration, so its own bundle is no extension', () => {
        const result = setupExtensionTooling({ projectRoot, administrationRoot, checkedAdministrationRoot });

        expect(result.manifest.projects.map((project) => project.name)).toEqual(['ZeroConfig']);
        expect(result.manifest.adminRoot).toBe('vendor/shopware/administration/Resources/app/administration');
    });

    /** @behavior */
    it('refuses a checked Administration without its entity schema and writes no stub into it', () => {
        const entitySchema = path.join(checkedAdministrationRoot, 'src/entity-schema-definition.d.ts');
        fs.rmSync(entitySchema);

        expect(() => setupExtensionTooling({ projectRoot, administrationRoot, checkedAdministrationRoot })).toThrow(
            `${entitySchema} does not exist`,
        );
        expect(fs.existsSync(entitySchema)).toBe(false);
    });

    /** @characterization */
    it('names the root it expected when the checked directory is not an Administration', () => {
        expect(() =>
            setupExtensionTooling({
                projectRoot,
                administrationRoot,
                checkedAdministrationRoot: path.join(projectRoot, 'var/cache/empty'),
            }),
        ).toThrow('global.types.ts does not exist');
    });

    /** @characterization */
    it('keeps the committed surface and generates nothing when the checked Administration is the running one', () => {
        setupExtensionTooling({ projectRoot, administrationRoot, checkedAdministrationRoot: administrationRoot });

        const shimTsconfig = fs.readFileSync(path.join(adminFolder, '.shopware/tsconfig.json'), 'utf8');

        expect(shimTsconfig).toContain('extension-tooling/tsconfig.base.json');
        expect(shimTsconfig).toContain('extension-tooling/admin-types.d.ts');
        expect(fs.existsSync(surfaceDir)).toBe(false);
    });

    /** @behavior */
    it('takes the checked Administration from --check-against', () => {
        jest.spyOn(console, 'log').mockImplementation(() => {});

        const exitCode = runSetupCli([
            `--project-root=${projectRoot}`,
            `--administration-root=${administrationRoot}`,
            `--check-against=${checkedAdministrationRoot}`,
        ]);

        expect(exitCode).toBe(0);
        expect(fs.readFileSync(path.join(surfaceDir, 'admin-types.d.ts'), 'utf8')).toContain(
            'shopware-6.7.0.0/administration/src/global.types',
        );
    });
});
