/**
 * @sw-package framework
 *
 * The `--format=json` documents: the envelope every command shares, and the
 * path rule — files inside the extension relative to its `path`, every other
 * file (such as a diagnostic in the Administration's type surface) absolute.
 */

import type { CheckExtensionsResult, ExtensionCheckResult, ToolRunResult } from './check-types';
import { checkReportJson, codemodListJson, failureJson, testReportJson, upgradeReportJson } from './report-json';
import type { ExtensionToolingProject } from './shared';
import { CODEMODS } from './upgrade-codemods';

const PROJECT_ROOT = '/cache/workspaces/abc';

const project: ExtensionToolingProject = {
    name: 'SwagProbe',
    technicalNames: ['SwagProbe'],
    basePath: '../../../dev/SwagProbe',
    vendor: false,
    external: true,
    targets: [
        {
            technicalNames: ['SwagProbe'],
            sourcePath: '../../../dev/SwagProbe/src/Resources/app/administration/src',
            adminFolder: '../../../dev/SwagProbe/src/Resources/app/administration',
            bridgePresent: true,
            tsconfig: { path: '../../../dev/SwagProbe/src/Resources/app/administration/tsconfig.json', composes: true },
            eslintConfig: null,
        },
    ],
};

function run(fields: Partial<ToolRunResult>): ToolRunResult {
    return { status: 'passed', output: '', durationMs: 5, findings: 0, ...fields } as ToolRunResult;
}

function checkResult(fields: Partial<ExtensionCheckResult>): CheckExtensionsResult {
    return {
        results: [
            {
                project,
                tsResolution: null,
                eslintResolution: null,
                typescript: run({}),
                typescriptSpecs: run({ status: 'no-files' }),
                eslint: run({}),
                commands: {},
                coverage: [],
                ...fields,
            },
        ],
        fatalDiagnostics: [],
        warnings: [],
        baselineUpdates: [],
        exitCode: 1,
        apiTarget: '6.8',
    };
}

describe('scripts/extensionTooling/report-json', () => {
    it('reports check findings with positions, relative to the extension or absolute outside of it', () => {
        const document = checkReportJson(
            checkResult({
                typescript: run({
                    status: 'failed',
                    findings: 2,
                    newFindings: 2,
                    surfaceDiagnostics: 1,
                    typeScriptFindings: [
                        {
                            file: '../../../dev/SwagProbe/src/Resources/app/administration/src/main.ts',
                            code: 'TS2322',
                            message: 'Nope.',
                            line: 3,
                            column: 7,
                        },
                        { file: '../../admins/x/src/global.types.ts', code: 'TS2300', message: 'Duplicate.' },
                    ],
                }),
                eslint: run({
                    status: 'tooling-error',
                    output: 'ESLint crashed.',
                    eslintFindings: [],
                }),
            }),
            PROJECT_ROOT,
        );

        expect(document).toMatchObject({ schemaVersion: 1, command: 'check', exitCode: 1, apiTarget: '6.8' });

        const [extension] = document.extensions;

        expect(extension.path).toBe('/dev/SwagProbe');
        expect(extension.sources).toEqual([
            {
                path: 'src/Resources/app/administration/src',
                tsconfig: { path: 'src/Resources/app/administration/tsconfig.json', composes: true },
                eslintConfig: null,
            },
        ]);
        expect(extension.tools.typescript.diagnostics).toEqual([
            {
                file: 'src/Resources/app/administration/src/main.ts',
                line: 3,
                column: 7,
                code: 'TS2322',
                severity: 'error',
                message: 'Nope.',
            },
            { file: '/cache/admins/x/src/global.types.ts', code: 'TS2300', severity: 'error', message: 'Duplicate.' },
        ]);
        expect(extension.tools.typescript).toMatchObject({ status: 'failed', surfaceDiagnostics: 1, newFindings: 2 });
        // The output explains a run without diagnostics; a run with diagnostics does not repeat it.
        expect(extension.tools.typescript).not.toHaveProperty('output');
        expect(extension.tools.eslint).toMatchObject({ status: 'tooling-error', output: 'ESLint crashed.' });
    });

    it('reports Jest runs with absolute paths and their failures', () => {
        const document = testReportJson(
            {
                runs: [
                    {
                        extension: 'SwagProbe',
                        config: '../../../dev/SwagProbe/src/Resources/app/administration/jest.config.mjs',
                        exitCode: 1,
                        testCount: 2,
                        failures: [{ file: '/dev/SwagProbe/a.spec.ts', test: 'a fails', message: 'Expected 1' }],
                    },
                ],
                notRunnable: [],
                withoutConfig: [],
                setupWarnings: [],
                fatalDiagnostics: [],
                exitCode: 1,
            },
            PROJECT_ROOT,
        );

        expect(document.runs).toEqual([
            {
                extension: 'SwagProbe',
                config: '/dev/SwagProbe/src/Resources/app/administration/jest.config.mjs',
                exitCode: 1,
                testCount: 2,
                ownJest: false,
                nonFatal: false,
                failures: [{ file: '/dev/SwagProbe/a.spec.ts', test: 'a fails', message: 'Expected 1' }],
            },
        ]);
    });

    it('reports upgrades and the codemod list with the major each codemod prepares for', () => {
        const codemod = CODEMODS.find((entry) => entry.id === 'mt-components') ?? CODEMODS[0];
        const document = upgradeReportJson(
            {
                target: '6.8',
                write: false,
                skipGitCheck: false,
                optIns: [],
                fatalDiagnostics: [],
                exitCode: 0,
                extensions: [
                    {
                        name: 'SwagProbe',
                        basePath: '../../../dev/SwagProbe',
                        codemods: [{ codemod, enabled: true, changes: 2, files: 1, manual: [] }],
                        changedFiles: ['src/Resources/app/administration/src/main.ts'],
                        warnings: [],
                        errors: [],
                    },
                ],
            },
            PROJECT_ROOT,
        );

        expect(document.extensions[0]).toMatchObject({
            name: 'SwagProbe',
            path: '/dev/SwagProbe',
            changedFiles: ['src/Resources/app/administration/src/main.ts'],
        });
        expect(document.extensions[0].codemods[0]).toMatchObject({
            id: codemod.id,
            target: codemod.target,
            enabled: true,
            changes: 2,
        });
        expect(codemodListJson(CODEMODS).codemods).toHaveLength(CODEMODS.length);
    });

    it('turns an unexpected error into a document', () => {
        expect(failureJson('setup', new Error('Broken.'))).toEqual({
            schemaVersion: 1,
            command: 'setup',
            exitCode: 1,
            fatalDiagnostics: ['Broken.'],
        });
    });
});
