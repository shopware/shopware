/**
 * @sw-package framework
 *
 * End-to-end proof that an extension on the generated `.shopware/jest.mjs` bridge fails on the deprecations its
 * specs use until its baseline lists them: an update run writes the baseline, a run against it passes, and a new
 * deprecation fails again.
 */

import { spawnSync } from 'child_process';
import fs from 'fs';
import path from 'path';
import { setupExtensionTooling } from '../setup';
import {
    cleanupTempProject,
    createTempProject,
    realAdministrationRoot,
    writeFile,
    writePluginsConfig,
} from '../test-helpers';

const JEST_TIMEOUT = 180000;

const stateMessage = 'Shopware.State is deprecated. Use Shopware.Store instead.';

/**
 * A spec of an extension on the shared Jest config fails on a deprecation it does not assert and its baseline does
 * not list.
 * @behavior
 * @see adr/2026-12-15-administration-extension-deprecation-baseline.md
 */
describe('extension deprecation baseline (e2e)', () => {
    let projectRoot: string;
    let adminFolder: string;
    let baselinePath: string;

    /**
     * Runs the extension's specs with the Administration's Jest, `environment` and the Jest options `jestArgs` added,
     * like `composer admin:test-extensions` does.
     */
    function runJest(environment: Record<string, string>, jestArgs: string[] = []) {
        return spawnSync(
            process.execPath,
            [
                path.join(realAdministrationRoot, 'node_modules/jest/bin/jest.js'),
                '--config',
                'jest.config.mjs',
                '--ci',
                '--coverage=false',
                ...jestArgs,
            ],
            {
                cwd: adminFolder,
                encoding: 'utf8',
                env: {
                    ...process.env,
                    DEPRECATION_BASELINE: '',
                    DEPRECATION_BASELINE_SHARD_DIRECTORY: '',
                    V6_8_0_0: '',
                    FEATURE_ALL: '',
                    ...environment,
                },
            },
        );
    }

    beforeAll(() => {
        projectRoot = createTempProject('sw-tooling-deprecation-baseline-');
        adminFolder = path.join(projectRoot, 'custom/plugins/BaselinePlugin/src/Resources/app/administration');
        baselinePath = path.join(adminFolder, '.shopware-admin-deprecation-baseline.json');

        writeFile(path.join(projectRoot, 'custom/plugins/BaselinePlugin/composer.json'), '{}\n');
        writeFile(path.join(adminFolder, 'src/main.ts'), ['export {};']);
        writeFile(path.join(adminFolder, 'jest.config.mjs'), ["export { default } from './.shopware/jest.mjs';"]);
        writeFile(path.join(adminFolder, 'src/legacy-state.js'), ['export const legacyState = Shopware.State;']);
        writeFile(path.join(adminFolder, 'src/legacy-state.spec.js'), [
            "import { legacyState } from './legacy-state';",
            '',
            "describe('BaselinePlugin', () => {",
            "    it('reads the legacy state', () => {",
            '        expect(legacyState).toBe(Shopware.State);',
            '    });',
            '});',
        ]);
        writePluginsConfig(projectRoot, [
            {
                technicalName: 'BaselinePlugin',
                basePath: 'custom/plugins/BaselinePlugin/src',
                administrationPath: 'Resources/app/administration/src',
            },
        ]);

        setupExtensionTooling({ projectRoot, administrationRoot: realAdministrationRoot });
    }, JEST_TIMEOUT);

    afterAll(() => {
        cleanupTempProject(projectRoot);
    });

    /** @behavior */
    it(
        'fails on a deprecation a spec uses without asserting it, before the extension has a baseline',
        () => {
            const run = runJest({});

            expect(run.stderr).toContain('The test ran into deprecations it did not assert.');
            expect(run.status).not.toBe(0);
        },
        JEST_TIMEOUT,
    );

    /** @characterization */
    it(
        'fails while a spec file imports a module that uses a deprecated API in the major run without a baseline',
        () => {
            const run = runJest({ V6_8_0_0: '1' });

            expect(run.stderr).toContain(`Tried to access deprecated functionality: ${stateMessage}`);
            expect(run.status).not.toBe(0);
        },
        JEST_TIMEOUT,
    );

    /** @characterization */
    it(
        'writes the usages of both runs to the baseline beside the Jest config in update runs',
        () => {
            expect(runJest({ V6_8_0_0: '1', DEPRECATION_BASELINE: 'update' }).status).toBe(0);
            expect(runJest({ DEPRECATION_BASELINE: 'update' }).status).toBe(0);

            expect(JSON.parse(fs.readFileSync(baselinePath, 'utf8'))).toEqual({
                [stateMessage]: {
                    'src/legacy-state.js': ['default', 'major'],
                    'src/legacy-state.spec.js': ['default', 'major'],
                },
            });
        },
        JEST_TIMEOUT,
    );

    /** @characterization */
    it(
        'passes both runs against the baseline',
        () => {
            expect(runJest({ V6_8_0_0: '1' }).status).toBe(0);
            expect(runJest({}).status).toBe(0);
        },
        JEST_TIMEOUT,
    );

    /** @characterization */
    it(
        'checks the baseline across the shards of a split run',
        () => {
            const shardDirectory = path.join(projectRoot, 'deprecation-baseline-shards');
            const baselineBefore = fs.readFileSync(baselinePath, 'utf8');
            const checkShards = () =>
                spawnSync(
                    process.execPath,
                    [
                        path.join(realAdministrationRoot, 'test/_helper_/checkDeprecationBaselineShards.js'),
                        shardDirectory,
                        baselinePath,
                    ],
                    { encoding: 'utf8' },
                );

            [1, 2].forEach((shard) => {
                const run = runJest({ DEPRECATION_BASELINE_SHARD_DIRECTORY: shardDirectory }, [
                    `--shard=${shard}/2`,
                    '--passWithNoTests',
                ]);

                expect(run.status).toBe(0);
            });

            expect(checkShards().stdout).toContain('across 2 shards');

            try {
                fs.writeFileSync(
                    baselinePath,
                    JSON.stringify({
                        ...JSON.parse(baselineBefore),
                        'oldFunction() is deprecated.': { 'src/removed.js': ['default'] },
                    }),
                );

                const stale = checkShards();

                expect(stale.stderr).toContain('src/removed.js: oldFunction() is deprecated.');
                expect(stale.stderr).toContain(
                    'DEPRECATION_BASELINE=update composer admin:test-extensions -- --only=<extension>\n',
                );
                expect(stale.status).toBe(1);
            } finally {
                fs.writeFileSync(baselinePath, baselineBefore);
            }
        },
        JEST_TIMEOUT,
    );

    /** @behavior */
    it(
        'fails on a deprecation the baseline does not list',
        () => {
            writeFile(path.join(adminFolder, 'src/new-usage.spec.js'), [
                "describe('BaselinePlugin new usage', () => {",
                "    it('reads the legacy state again', () => {",
                '        expect(Shopware.State).toBeDefined();',
                '    });',
                '});',
            ]);

            const run = runJest({});

            expect(run.stderr).toContain('The test ran into deprecations it did not assert.');
            expect(run.stderr).toContain('used in src/new-usage.spec.js');
            expect(run.status).not.toBe(0);
        },
        JEST_TIMEOUT,
    );
});
