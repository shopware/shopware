/**
 * @sw-package framework
 *
 * Guards the Jest factory contract: every harness path it hands to Jest
 * exists, an extension's options extend the harness instead of replacing it,
 * an option outside the allowlist is rejected, and a missing generated file
 * fails with the command that generates it. The factory is an .mjs module
 * Jest cannot import directly, so a node subprocess builds each config and
 * serializes it.
 */

import { execFileSync } from 'child_process';
import fs from 'fs';
import path from 'path';
import { pathToFileURL } from 'url';
import type { Config } from 'jest';
import { cleanupTempProject, createTempProject, realAdministrationRoot, writeFile } from './test-helpers';

const factoryPath = path.join(realAdministrationRoot, 'extension-tooling', 'jest.mjs');

/**
 * Builds a config with the factory at `factoryFile` in a fresh node process,
 * so the factory's environment writes stay out of this test process.
 */
function buildConfig(options: Record<string, unknown>, factoryFile = factoryPath): Config {
    const probeScript = [
        `const { shopwareAdminJest } = await import(${JSON.stringify(pathToFileURL(factoryFile).href)});`,
        `process.stdout.write(JSON.stringify(shopwareAdminJest(${JSON.stringify(options)})));`,
    ].join('\n');

    return JSON.parse(
        execFileSync(process.execPath, ['--input-type=module', '-e', probeScript], {
            encoding: 'utf8',
            stdio: ['ignore', 'pipe', 'pipe'],
        }),
    ) as Config;
}

/**
 * Builds a config like `buildConfig`, with `environment` added to the node process, and returns it with the
 * extension baseline and its update command the factory hands to the Jest workers.
 */
function buildBaselineRun(
    options: Record<string, unknown>,
    environment: Record<string, string> = {},
): { config: Config; workerBaseline: string | undefined; workerUpdateCommand: string | undefined } {
    const probeScript = [
        `const { shopwareAdminJest } = await import(${JSON.stringify(pathToFileURL(factoryPath).href)});`,
        `const config = shopwareAdminJest(${JSON.stringify(options)});`,
        'const workerBaseline = process.env.SHOPWARE_ADMIN_EXTENSION_DEPRECATION_BASELINE;',
        'const workerUpdateCommand = process.env.SHOPWARE_ADMIN_EXTENSION_DEPRECATION_UPDATE_COMMAND;',
        'process.stdout.write(JSON.stringify({ config, workerBaseline, workerUpdateCommand }));',
    ].join('\n');

    return JSON.parse(
        execFileSync(process.execPath, ['--input-type=module', '-e', probeScript], {
            encoding: 'utf8',
            stdio: ['ignore', 'pipe', 'pipe'],
            // Unset rather than empty: an empty `V6_8_0_0` switches the flag off, even under `FEATURE_ALL`.
            env: {
                ...process.env,
                DEPRECATION_BASELINE: undefined,
                DEPRECATION_BASELINE_SHARD_DIRECTORY: undefined,
                V6_8_0_0: undefined,
                FEATURE_ALL: undefined,
                SHOPWARE_ADMIN_EXTENSION_NAME: undefined,
                SHOPWARE_ADMIN_EXTENSION_TEST_COMMAND: undefined,
                ...environment,
            },
        }),
    ) as { config: Config; workerBaseline: string | undefined; workerUpdateCommand: string | undefined };
}

/** Runs `buildConfig` and returns the error message it fails with. */
function buildError(options: Record<string, unknown>, factoryFile = factoryPath): string {
    try {
        buildConfig(options, factoryFile);
    } catch (error) {
        return String((error as { stderr?: string }).stderr);
    }

    throw new Error('Expected the factory to throw.');
}

/** The file a `transform` entry runs, from both its string and its `[path, options]` form. */
function transformerPath(entry: unknown): string {
    return Array.isArray(entry) ? String(entry[0]) : String(entry);
}

/**
 * The fixed part of a `moduleNameMapper` target, before its first capture-group reference.
 * Lets a spec check where `<admin>/src/$1` points by checking `<admin>/src`.
 */
function mappingPrefix(target: string): string {
    return target.split('$')[0].replace(/\/$/, '');
}

describe('extension-tooling jest factory', () => {
    let defaults: Config;

    beforeAll(() => {
        defaults = buildConfig({ rootDir: '/extension' });
    });

    it('requires rootDir', () => {
        expect(buildError({})).toContain('shopwareAdminJest requires the "rootDir" option.');
    });

    it('points every harness entry at a file in the installed Administration', () => {
        const harnessFiles = [
            defaults.resolver,
            defaults.testEnvironment,
            ...(defaults.setupFiles ?? []),
            ...(defaults.setupFilesAfterEnv ?? []),
            ...Object.values(defaults.transform ?? {}).map(transformerPath),
            ...Object.values(defaults.moduleNameMapper ?? {})
                .flat()
                .filter((target) => !target.includes('$')),
        ];

        expect(harnessFiles.filter((file) => !file || !path.isAbsolute(file) || !fs.existsSync(file))).toEqual([]);
    });

    it('sends every JS/TS file through the meta-glob-aware transformer, which picks Babel or SWC by content', () => {
        const scriptRules = Object.entries(defaults.transform ?? {}).filter(([pattern]) =>
            ['/admin/src/module/index.js', '/extension/src/module/index.ts'].some((file) => new RegExp(pattern).test(file)),
        );

        expect(scriptRules.map(([pattern, entry]) => [pattern, transformerPath(entry)])).toEqual([
            ['^.+\\.[jt]sx?$', path.join(realAdministrationRoot, 'test', 'transformer', 'metaGlobAwareTransformer.js')],
        ]);
    });

    it('resolves the presets and plugins of the meta-glob Babel transform into the installed Administration', () => {
        const scriptEntry = defaults.transform?.['^.+\\.[jt]sx?$'];
        const babelOptions = (
            (Array.isArray(scriptEntry) ? scriptEntry[1] : {}) as {
                babel?: { presets?: unknown[]; plugins?: unknown[] };
            }
        ).babel;
        const babelFiles = [...(babelOptions?.presets ?? []), ...(babelOptions?.plugins ?? [])].map(transformerPath);

        expect(babelFiles).toHaveLength(3);
        expect(babelFiles.filter((file) => !path.isAbsolute(file) || !fs.existsSync(file))).toEqual([]);
    });

    it('maps src/ imports into the Administration and leaves packages whose name starts with "src" alone', () => {
        expect(defaults.moduleNameMapper?.['^src/(.*)$']).toBe(`${path.join(realAdministrationRoot, 'src')}/$1`);
        expect(
            Object.keys(defaults.moduleNameMapper ?? {}).filter((key) => new RegExp(key).test('srcdoc-polyfill')),
        ).toEqual([]);
    });

    it('resolves every capture-group mapping prefix into the installed Administration', () => {
        const prefixes = Object.values(defaults.moduleNameMapper ?? {})
            .flat()
            .filter((target) => target.includes('$'))
            .map(mappingPrefix);

        expect(prefixes).not.toEqual([]);
        expect(
            prefixes.filter((prefix) => !path.isAbsolute(prefix) || !prefix.startsWith(`${realAdministrationRoot}/`)),
        ).toEqual([]);
    });

    it.each([
        'vue',
        '@vue/test-utils',
        'pinia',
        'vue-i18n',
        'vue-router',
    ])("pins %s to the Administration's copy, so an extension cannot load a second instance", (packageName) => {
        const target = defaults.moduleNameMapper?.[`^${packageName}$`];
        const packageRoot = path.join(realAdministrationRoot, 'node_modules', packageName);

        expect(`${String(target)}/`.startsWith(`${packageRoot}/`)).toBe(true);
    });

    it('runs the setup files of an extension after the harness', () => {
        const config = buildConfig({
            rootDir: '/extension',
            setupFiles: ['<rootDir>/polyfills.js'],
            setupFilesAfterEnv: ['<rootDir>/setup.js'],
        });

        expect(config.setupFiles).toEqual([
            ...(defaults.setupFiles ?? []),
            '<rootDir>/polyfills.js',
        ]);
        expect(config.setupFilesAfterEnv).toEqual([
            ...(defaults.setupFilesAfterEnv ?? []),
            '<rootDir>/setup.js',
        ]);
    });

    it('matches the mappings, transforms and module directories of an extension before the harness', () => {
        const config = buildConfig({
            rootDir: '/extension',
            moduleNameMapper: { '^MyPlugin/(.*)$': '<rootDir>/src/$1', '^vue$': '<rootDir>/vue.js' },
            transform: { '^.+\\.yaml$': '<rootDir>/yaml-transformer.js' },
            moduleDirectories: ['node_modules', '<rootDir>/tests/node_modules'],
        });

        expect(Object.keys(config.moduleNameMapper ?? {}).slice(0, 2)).toEqual([
            '^MyPlugin/(.*)$',
            '^vue$',
        ]);
        expect(config.moduleNameMapper?.['^vue$']).toBe('<rootDir>/vue.js');
        expect(Object.keys(config.moduleNameMapper ?? {})).toEqual(
            expect.arrayContaining(Object.keys(defaults.moduleNameMapper ?? {})),
        );
        expect(Object.keys(config.transform ?? {})).toEqual([
            '^.+\\.yaml$',
            ...Object.keys(defaults.transform ?? {}),
        ]);
        expect(config.moduleDirectories).toEqual([
            'node_modules',
            '<rootDir>/tests/node_modules',
            path.join(realAdministrationRoot, 'node_modules'),
        ]);
    });

    it('merges the globals and test environment options of an extension into the defaults', () => {
        const config = buildConfig({
            rootDir: '/extension',
            globals: { pluginName: 'MyPlugin' },
            testEnvironmentOptions: { url: 'http://localhost/admin' },
        });

        expect(config.globals).toEqual({ ...defaults.globals, pluginName: 'MyPlugin' });
        expect(config.testEnvironmentOptions).toEqual({
            ...defaults.testEnvironmentOptions,
            url: 'http://localhost/admin',
        });
    });

    it('pins globals.adminPath to its own Administration and keeps the other globals of an extension', () => {
        const config = buildConfig({
            rootDir: '/extension',
            globals: { adminPath: '/other/administration', pluginName: 'MyPlugin' },
        });

        expect(config.globals).toEqual({
            ...defaults.globals,
            adminPath: realAdministrationRoot,
            pluginName: 'MyPlugin',
        });
    });

    it("pins the vue-jest tsConfig to the Administration's tsconfig and keeps the other vue-jest options of an extension", () => {
        const config = buildConfig({
            rootDir: '/extension',
            globals: { 'vue-jest': { tsConfig: '/extension/tsconfig.json', compilerOptions: { isProduction: true } } },
        });

        expect(config.globals?.['vue-jest']).toEqual({
            tsConfig: path.join(realAdministrationRoot, 'tsconfig.json'),
            compilerOptions: { isProduction: true },
        });
    });

    it('leaves node_modules to the JS/TS transformer instead of ignoring packages by name', () => {
        expect(defaults.transformIgnorePatterns).toEqual([]);
    });

    it('lets an allowlisted option replace the default', () => {
        const config = buildConfig({
            rootDir: '/extension',
            testTimeout: 20000,
            transformIgnorePatterns: ['/node_modules/(?!my-esm-package/)'],
        });

        expect(config.testTimeout).toBe(20000);
        expect(config.transformIgnorePatterns).toEqual(['/node_modules/(?!my-esm-package/)']);
    });

    it.each([
        'testEnvironment',
        'resolver',
        'preset',
    ])('rejects the "%s" option, which is not on the allowlist', (option) => {
        const message = buildError({ rootDir: '/extension', [option]: 'anything' });

        expect(message).toContain(`shopwareAdminJest does not accept the option "${option}".`);
        expect(message).toContain('Accepted options: rootDir, setupFiles,');
    });

    describe('extension deprecation baseline', () => {
        const reporterPath = path.join(realAdministrationRoot, 'test', '_helper_', 'deprecationBaselineReporter.js');
        let extensionRoot: string;
        let baselinePath: string;

        beforeEach(() => {
            extensionRoot = createTempProject('sw-tooling-jest-deprecation-baseline-');
            baselinePath = path.join(extensionRoot, '.shopware-admin-deprecation-baseline.json');
        });

        afterEach(() => {
            cleanupTempProject(extensionRoot);
        });

        /** @characterization */
        it('checks the baseline beside the config and hands it to the workers', () => {
            writeFile(baselinePath, '{}');

            const { config, workerBaseline, workerUpdateCommand } = buildBaselineRun(
                { rootDir: extensionRoot },
                { V6_8_0_0: '1' },
            );

            expect(workerBaseline).toBe(baselinePath);
            expect(workerUpdateCommand).toBe('composer admin:test-extensions -- --only=<extension> --target=6.8');
            expect(config.reporters).toEqual([
                'default',
                [
                    reporterPath,
                    {
                        baselinePath,
                        run: 'major',
                        updateCommand: 'composer admin:test-extensions -- --only=<extension> --target=6.8',
                    },
                ],
            ]);
        });

        /**
         * The printed update command rewrites the markings of the run that found the stale usage.
         * @characterization
         */
        it.each([
            [
                'the default run',
                {},
                'default',
                'composer admin:test-extensions -- --only=<extension>',
            ],
            [
                'a major run through FEATURE_ALL',
                { FEATURE_ALL: '1' },
                'major',
                'composer admin:test-extensions -- --only=<extension> --target=6.8',
            ],
        ])('names the update command of %s', (_run, environment, run, updateCommand) => {
            const { config } = buildBaselineRun({ rootDir: extensionRoot }, environment);

            expect(config.reporters?.[1]).toEqual([reporterPath, expect.objectContaining({ run, updateCommand })]);
        });

        /**
         * `test-extensions` names the extension it runs and the command of the install layout, since a Composer
         * install has no `composer admin:test-extensions`. Jest run on its own keeps the placeholder.
         * @characterization
         */
        it.each([
            ['a platform checkout', 'composer admin:test-extensions'],
            ['a Composer install', 'bin/console administration:test-extensions'],
        ])('names the extension and the command of %s when test-extensions runs it', (_layout, testCommand) => {
            const updateCommand = `${testCommand} -- --only=MyPlugin --target=6.8`;
            const { config, workerUpdateCommand } = buildBaselineRun(
                { rootDir: extensionRoot },
                {
                    SHOPWARE_ADMIN_EXTENSION_NAME: 'MyPlugin',
                    SHOPWARE_ADMIN_EXTENSION_TEST_COMMAND: testCommand,
                    V6_8_0_0: '1',
                },
            );

            expect(workerUpdateCommand).toBe(updateCommand);
            expect(config.reporters?.[1]).toEqual([reporterPath, expect.objectContaining({ updateCommand })]);
        });

        /** @characterization */
        it.each([
            ['relative to the baseline', 'build/shards', () => path.join(extensionRoot, 'build/shards')],
            ['as an absolute path', '/tmp/shards', () => '/tmp/shards'],
        ])(
            'lets a shard write its used entries to DEPRECATION_BASELINE_SHARD_DIRECTORY %s',
            (_case, directory, expected) => {
                const { config } = buildBaselineRun(
                    { rootDir: extensionRoot },
                    { DEPRECATION_BASELINE_SHARD_DIRECTORY: directory },
                );

                expect(config.reporters?.[1]).toEqual([
                    reporterPath,
                    expect.objectContaining({ shardUsedEntriesDirectory: expected() }),
                ]);
            },
        );

        /** @characterization */
        it('adds its reporter after the reporters of the extension', () => {
            writeFile(baselinePath, '{}');

            const { config } = buildBaselineRun({ rootDir: extensionRoot, reporters: ['summary'] });

            expect(config.reporters?.[0]).toBe('summary');
            expect(config.reporters?.[1]).toEqual([reporterPath, expect.objectContaining({ run: 'default' })]);
        });

        /** @characterization */
        it('checks an extension without a baseline file against the file its update run creates', () => {
            const { config, workerBaseline } = buildBaselineRun({ rootDir: extensionRoot });

            expect(workerBaseline).toBe(baselinePath);
            expect(config.reporters?.[1]).toEqual([reporterPath, expect.objectContaining({ baselinePath })]);
        });

        /**
         * A config that imports the bridge, whose default export builds the config of the bridge's folder, and passes
         * its own `rootDir` checks against its own baseline.
         * @characterization
         */
        it('hands the workers the baseline of the config built last in the process', () => {
            const otherRoot = path.join(extensionRoot, 'other');
            const probeScript = [
                `const { shopwareAdminJest } = await import(${JSON.stringify(pathToFileURL(factoryPath).href)});`,
                'shopwareAdminJest({ rootDir: process.argv[1] });',
                'shopwareAdminJest({ rootDir: process.argv[2] });',
                'process.stdout.write(process.env.SHOPWARE_ADMIN_EXTENSION_DEPRECATION_BASELINE);',
            ].join('\n');

            const workerBaseline = execFileSync(
                process.execPath,
                [
                    '--input-type=module',
                    '-e',
                    probeScript,
                    extensionRoot,
                    otherRoot,
                ],
                {
                    encoding: 'utf8',
                    stdio: ['ignore', 'pipe', 'pipe'],
                },
            );

            expect(workerBaseline).toBe(path.join(otherRoot, '.shopware-admin-deprecation-baseline.json'));
        });

        /** @characterization */
        it("keeps the Administration's own run on core's baseline", () => {
            const { config, workerBaseline, workerUpdateCommand } = buildBaselineRun(
                { rootDir: realAdministrationRoot },
                {
                    DEPRECATION_BASELINE: 'update',
                    SHOPWARE_ADMIN_EXTENSION_DEPRECATION_BASELINE: baselinePath,
                    SHOPWARE_ADMIN_EXTENSION_DEPRECATION_UPDATE_COMMAND: 'composer admin:test-extensions',
                },
            );

            expect(workerBaseline).toBeUndefined();
            expect(workerUpdateCommand).toBeUndefined();
            expect(config.reporters).toBeUndefined();
        });
    });

    describe('without the generated files', () => {
        let projectRoot: string;
        let copiedFactoryPath: string;

        beforeEach(() => {
            projectRoot = createTempProject('sw-tooling-jest-factory-');
            copiedFactoryPath = path.join(projectRoot, 'administration', 'extension-tooling', 'jest.mjs');
            writeFile(copiedFactoryPath, fs.readFileSync(factoryPath, 'utf8'));
        });

        afterEach(() => {
            cleanupTempProject(projectRoot);
        });

        it('names the command for every missing file', () => {
            const error = buildError({ rootDir: '/extension' }, copiedFactoryPath);

            expect(error).toContain(
                `component-imports.js: run \`npm run unit-setup\` in ${path.join(projectRoot, 'administration')}`,
            );
            expect(error).toContain('entity-schema.json: run `bin/console administration:generate-entity-schema-types`');
        });

        it('only names the files that are missing', () => {
            writeFile(path.join(projectRoot, 'administration', 'test', '_mocks_', 'entity-schema.json'), '{}');

            const error = buildError({ rootDir: '/extension' }, copiedFactoryPath);

            expect(error).toContain('component-imports.js');
            expect(error).not.toContain('entity-schema.json');
        });
    });
});
