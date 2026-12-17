/**
 * @sw-package framework
 *
 * `--format=json` at the command line: stdout holds exactly one JSON document,
 * also when a run fails, and `--extension` reads a relative folder from the
 * project root.
 */

import path from 'path';
import { runCheckCli } from './check';
import { runSetupCli } from './setup';
import { runTestCli } from './test';
import { runUpgradeCli } from './upgrade';
import {
    cleanupTempProject,
    createSkeletonAdmin,
    createTempProject,
    syntheticEntitySchema,
    writeFile,
} from './test-helpers';

describe('scripts/extensionTooling --format=json', () => {
    let projectRoot: string;
    let administrationRoot: string;
    let logSpy: jest.SpyInstance;
    let errorSpy: jest.SpyInstance;

    beforeEach(() => {
        projectRoot = createTempProject('sw-tooling-json-');
        administrationRoot = createSkeletonAdmin(projectRoot);
        writeFile(path.join(administrationRoot, 'src', 'entity-schema-definition.d.ts'), syntheticEntitySchema);
        logSpy = jest.spyOn(console, 'log').mockImplementation(() => {});
        errorSpy = jest.spyOn(console, 'error').mockImplementation(() => {});
    });

    afterEach(() => {
        logSpy.mockRestore();
        errorSpy.mockRestore();
        cleanupTempProject(projectRoot);
    });

    /** The one JSON document the run printed on stdout. */
    function document(): Record<string, unknown> {
        expect(logSpy).toHaveBeenCalledTimes(1);

        const [[output]] = logSpy.mock.calls as string[][];

        return JSON.parse(output) as Record<string, unknown>;
    }

    it.each([
        ['setup', (args: string[]) => Promise.resolve(runSetupCli(args))],
        ['check', runCheckCli],
        ['test', runTestCli],
        ['upgrade', runUpgradeCli],
    ])('prints a failure document when the %s run cannot start', async (command, run) => {
        const missing = path.join(projectRoot, 'custom', 'plugins', 'Missing');
        const exitCode = await run([
            `--project-root=${projectRoot}`,
            `--administration-root=${administrationRoot}`,
            '--extension=custom/plugins/Missing',
            '--format=json',
        ]);

        expect(exitCode).toBe(1);
        expect(document()).toEqual({
            schemaVersion: 1,
            command,
            exitCode: 1,
            fatalDiagnostics: [`The extension folder ${missing} given via --extension does not exist.`],
        });
    });

    it('reads a relative --extension from the project root and reports the extension', async () => {
        writeFile(path.join(projectRoot, 'custom/static-plugins/Probe/composer.json'), '{}\n');
        writeFile(path.join(projectRoot, 'custom/static-plugins/Probe/src/Resources/app/administration/src/main.ts'), [
            'export {};',
        ]);

        const exitCode = await Promise.resolve(
            runSetupCli([
                `--project-root=${projectRoot}`,
                `--administration-root=${administrationRoot}`,
                '--extension=custom/static-plugins/Probe',
                '--format=json',
            ]),
        );

        expect(exitCode).toBe(0);
        expect(document()).toMatchObject({
            schemaVersion: 1,
            command: 'setup',
            exitCode: 0,
            extensions: [
                {
                    name: 'Probe',
                    path: path.join(projectRoot, 'custom/static-plugins/Probe').split(path.sep).join('/'),
                    sources: [expect.objectContaining({ path: 'src/Resources/app/administration/src' })],
                },
            ],
        });
    });
});
