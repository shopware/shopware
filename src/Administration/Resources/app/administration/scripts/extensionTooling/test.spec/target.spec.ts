/**
 * @sw-package framework
 *
 * `test --target`: the specs run with the version flag of the next major on,
 * which the Jest harness reads from the environment.
 */

import { CliUsageError } from '../cli';
import { createFlagContext } from '../../generate-public-api/model/flag-states';
import { currentSnapshotOptions } from '../../generate-public-api/source/checkout';
import { normalizeFeatureFlag } from '../../feature-flags';
import { cleanupTempProject, writeAdminComponents, writeFile } from '../test-helpers';
import type { TestFixture } from './helpers';
import { createTestFixture, zeroConfigAdmin } from './helpers';
import path from 'path';

const { majorFlag, majorVersion } = createFlagContext(currentSnapshotOptions());
const TARGET = majorVersion.slice(1, -2);

describe('scripts/extensionTooling/test --target', () => {
    let fixture: TestFixture;
    let environments: Array<Record<string, string> | undefined>;

    function run(target?: string) {
        return fixture.run({
            only: 'ZeroConfig',
            ...(target === undefined ? {} : { target }),
            runJest: (_configPath, _jestArgs, _ownJestBin, env) => {
                environments.push(env);

                return Promise.resolve({ exitCode: 0, testCount: 1 });
            },
        });
    }

    beforeEach(() => {
        fixture = createTestFixture();
        environments = [];
        writeFile(path.join(fixture.projectRoot, zeroConfigAdmin, 'jest.config.mjs'), 'export default {};');
    });

    afterEach(() => {
        cleanupTempProject(fixture.projectRoot);
    });

    /** @characterization */
    it('switches the version flag of the next major on for Jest', async () => {
        await expect(run(TARGET)).resolves.toMatchObject({ exitCode: 0 });

        expect(environments).toEqual([
            {
                [normalizeFeatureFlag(majorFlag)]: '1',
                SHOPWARE_ADMIN_EXTENSION_NAME: 'ZeroConfig',
                SHOPWARE_ADMIN_EXTENSION_TEST_COMMAND: 'bin/console administration:test-extensions',
            },
        ]);
    });

    /** @characterization */
    it('names the extension and the console command of a Composer install for the harness, without --target', async () => {
        await run();

        expect(environments).toEqual([
            {
                SHOPWARE_ADMIN_EXTENSION_NAME: 'ZeroConfig',
                SHOPWARE_ADMIN_EXTENSION_TEST_COMMAND: 'bin/console administration:test-extensions',
            },
        ]);
    });

    /** @characterization */
    it('runs nothing for another major and names the next one', async () => {
        await expect(run('6.7')).rejects.toThrow(
            new CliUsageError(`--target accepts only the next major of the installed Administration, ${TARGET}. Got "6.7".`),
        );

        expect(environments).toEqual([]);
    });

    /** @characterization */
    it('runs nothing when setup could not build the public API data', async () => {
        writeAdminComponents(fixture.administrationRoot, [
            { name: 'sw-example-card', template: '' },
            { name: 'sw-example-card', folder: 'sw-example-card-copy', template: '' },
        ]);

        await expect(run(TARGET)).rejects.toThrow(
            new CliUsageError(
                '--target needs the public API data of the Administration, which setup could not build (see the warning).',
            ),
        );

        expect(environments).toEqual([]);
    });
});
