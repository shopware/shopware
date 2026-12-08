/**
 * @sw-package framework
 */

import path from 'path';
import { promptSelection } from '../select';
import { runTestCli } from '../test';
import { cleanupTempProject, writeFile } from '../test-helpers';
import type { TestFixture } from './helpers';
import { createTestFixture, stubConfigPaths, vendorAdmin, writeStubJestBin, zeroConfigAdmin } from './helpers';

jest.mock('../select');

const mockedPromptSelection = jest.mocked(promptSelection);

describe('scripts/extensionTooling/test CLI', () => {
    let fixture: TestFixture;

    beforeEach(() => {
        fixture = createTestFixture();
    });

    afterEach(() => {
        cleanupTempProject(fixture.projectRoot);
    });

    it('rejects an unknown tooling option without running anything', async () => {
        jest.spyOn(console, 'error').mockImplementation(() => {});

        await expect(fixture.runCli(['--onyl=ZeroConfig'])).resolves.toBe(2);
    });

    describe('runTestCli', () => {
        let consoleLog: jest.SpyInstance;

        beforeEach(() => {
            consoleLog = jest.spyOn(console, 'log').mockImplementation(() => {});
        });

        it('prints help with exit 0', async () => {
            await expect(runTestCli(['--help'])).resolves.toBe(0);
            expect(consoleLog.mock.calls.join('\n')).toContain('admin:test-extensions');
        });

        it('treats a missing PROJECT_ROOT as a usage error with exit 2', async () => {
            const consoleError = jest.spyOn(console, 'error').mockImplementation(() => {});
            const previousProjectRoot = process.env.PROJECT_ROOT;
            delete process.env.PROJECT_ROOT;

            try {
                await expect(runTestCli(['--all', '--administration-root', fixture.administrationRoot])).resolves.toBe(2);
            } finally {
                if (previousProjectRoot !== undefined) {
                    process.env.PROJECT_ROOT = previousProjectRoot;
                }
            }

            expect(consoleError.mock.calls.join('\n')).toContain('PROJECT_ROOT or --project-root is required.');
        });

        it('forwards the Jest options after the second -- to the Administration Jest', async () => {
            const stubJestRuns = writeStubJestBin(fixture.administrationRoot);
            fixture.writeJestConfig(zeroConfigAdmin);

            await expect(
                fixture.runCli([
                    '--only=ZeroConfig',
                    '--',
                    'main.spec',
                    '--ci',
                ]),
            ).resolves.toBe(0);

            expect(stubJestRuns()).toEqual([
                [
                    '--config',
                    path.join(fixture.projectRoot, zeroConfigAdmin, 'jest.config.mjs'),
                    'main.spec',
                    '--ci',
                    expect.stringMatching(/^--testResultsProcessor=.+jest-results-processor\.js$/),
                ],
            ]);
        });

        it.each([
            [['--testResultsProcessor=./own-processor.js']],
            [['--test-results-processor', './own-processor.js']],
        ])('leaves the results processor to a caller who passes %j', async (jestOptions) => {
            const stubJestRuns = writeStubJestBin(fixture.administrationRoot);
            fixture.writeJestConfig(zeroConfigAdmin);

            await expect(fixture.runCli(['--only=ZeroConfig', '--', ...jestOptions])).resolves.toBe(0);

            expect(stubJestRuns()[0].slice(2)).toEqual(jestOptions);
        });

        it('leaves the results processor to a Jest config that sets its own', async () => {
            const stubJestRuns = writeStubJestBin(fixture.administrationRoot);
            fixture.writeJestConfig(
                zeroConfigAdmin,
                'jest.config.mjs',
                "export default { testResultsProcessor: 'jest-sonar-reporter' };",
            );

            await expect(fixture.runCli(['--only=ZeroConfig', '--', '--ci'])).resolves.toBe(0);

            expect(stubJestRuns()).toEqual([
                [
                    '--config',
                    path.join(fixture.projectRoot, zeroConfigAdmin, 'jest.config.mjs'),
                    '--ci',
                ],
            ]);
        });

        it.each([
            [['--json']],
            [['--json', '--outputFile=results.json']],
        ])('still counts the specs when the caller asks for %j', async (jestOptions) => {
            writeStubJestBin(fixture.administrationRoot, 0);
            fixture.writeJestConfig(zeroConfigAdmin);

            await expect(fixture.runCli(['--only=ZeroConfig', '--', ...jestOptions])).resolves.toBe(1);
        });

        it('fails when the Jest results count no spec', async () => {
            writeStubJestBin(fixture.administrationRoot, 0);
            fixture.writeJestConfig(zeroConfigAdmin);

            await expect(fixture.runCli(['--only=ZeroConfig'])).resolves.toBe(1);
        });

        it("spawns the extension's own Jest for a config without the harness and labels the run", async () => {
            const administrationJestRuns = writeStubJestBin(fixture.administrationRoot, 1);
            const ownJestRuns = writeStubJestBin(path.join(fixture.projectRoot, 'custom/plugins/ZeroConfig'), 1);
            fixture.writeJestConfig(zeroConfigAdmin, 'jest.config.js');

            await expect(fixture.runCli(['--only=ZeroConfig'])).resolves.toBe(0);

            expect(stubConfigPaths(fixture.projectRoot, ownJestRuns())).toEqual([`${zeroConfigAdmin}/jest.config.js`]);
            expect(administrationJestRuns()).toEqual([]);
            const output = consoleLog.mock.calls.join('\n');
            expect(output).toContain(`▶ ZeroConfig · ${zeroConfigAdmin}/jest.config.js (own Jest)`);
            expect(output).toContain(`✓ ZeroConfig · ${zeroConfigAdmin}/jest.config.js (own Jest)`);
        });

        it('prints a line naming the extension and config before each Jest run', async () => {
            writeStubJestBin(fixture.administrationRoot, 1);
            fixture.writeJestConfig(zeroConfigAdmin);

            await expect(fixture.runCli(['--only=ZeroConfig'])).resolves.toBe(0);

            expect(consoleLog.mock.calls.join('\n')).toContain(`▶ ZeroConfig · ${zeroConfigAdmin}/jest.config.mjs`);
        });

        it('tests vendor extensions with --all', async () => {
            const stubJestRuns = writeStubJestBin(fixture.administrationRoot, 1);
            fixture.writeJestConfig(zeroConfigAdmin);
            fixture.writeJestConfig(vendorAdmin);

            await expect(fixture.runCli(['--all'])).resolves.toBe(0);
            expect(stubConfigPaths(fixture.projectRoot, stubJestRuns()).sort()).toEqual([
                `${zeroConfigAdmin}/jest.config.mjs`,
                `${vendorAdmin}/jest.config.mjs`,
            ]);
        });

        it('fails on a failing vendor Jest run only with --strict-vendor', async () => {
            writeFailingJestBin({ reportsResults: true });
            fixture.writeJestConfig(vendorAdmin);

            await expect(fixture.runCli(['--all'])).resolves.toBe(0);
            await expect(fixture.runCli(['--all', '--strict-vendor'])).resolves.toBe(1);
        });

        it('fails when the only Jest run is a vendor one that fails before reporting a result', async () => {
            writeFailingJestBin({ reportsResults: false });
            fixture.writeJestConfig(vendorAdmin);

            await expect(fixture.runCli(['--all'])).resolves.toBe(1);
            expect(consoleLog.mock.calls.join('\n')).toContain(
                'Nothing was tested: no Jest config ran a spec, see the non-fatal vendor runs above.',
            );
        });

        /** A Jest bin that exits 1, after one failed test or before Jest reports any result. */
        function writeFailingJestBin({ reportsResults }: { reportsResults: boolean }): void {
            writeFile(
                path.join(fixture.administrationRoot, 'node_modules/jest/bin/jest.js'),
                [
                    ...(reportsResults
                        ? [
                              "const processor = process.argv.find((arg) => arg.startsWith('--testResultsProcessor='));",
                              "require(processor.slice('--testResultsProcessor='.length))({ numPassedTests: 0, numFailedTests: 1 });",
                          ]
                        : []),
                    'process.exitCode = 1;',
                ].join('\n'),
            );
        }
    });

    describe('interactive picker', () => {
        let consoleLog: jest.SpyInstance;
        const ttyDescriptors = {
            stdin: Object.getOwnPropertyDescriptor(process.stdin, 'isTTY'),
            stdout: Object.getOwnPropertyDescriptor(process.stdout, 'isTTY'),
        };

        /** Makes runTestCli take the interactive branch; afterEach restores the real values. */
        function withInteractiveTerminal() {
            Object.defineProperty(process.stdin, 'isTTY', { value: true, configurable: true });
            Object.defineProperty(process.stdout, 'isTTY', { value: true, configurable: true });
        }

        beforeEach(() => {
            consoleLog = jest.spyOn(console, 'log').mockImplementation(() => {});
        });

        afterEach(() => {
            for (const [stream, descriptor] of [
                [process.stdin, ttyDescriptors.stdin],
                [process.stdout, ttyDescriptors.stdout],
            ] as const) {
                if (descriptor) {
                    Object.defineProperty(stream, 'isTTY', descriptor);
                } else {
                    delete (stream as { isTTY?: boolean }).isTTY;
                }
            }
        });

        it('lists only extensions with a Jest config and runs every listed one, vendor included, when all are chosen', async () => {
            withInteractiveTerminal();
            const stubJestRuns = writeStubJestBin(fixture.administrationRoot);
            fixture.writeJestConfig(zeroConfigAdmin);
            fixture.writeJestConfig('custom/plugins/ZeroConfig', 'jest.config.js');
            fixture.writeJestConfig(vendorAdmin);
            mockedPromptSelection.mockResolvedValue('all');

            await expect(fixture.runCli([])).resolves.toBe(0);

            expect(mockedPromptSelection).toHaveBeenCalledTimes(1);
            const [listed, title, describeProject] = mockedPromptSelection.mock.calls[0];
            expect(listed.map((project) => project.name).sort()).toEqual([
                'ZeroConfig',
                'custom-admin',
            ]);
            expect(title).toBe('Select extensions to test (Jest):');
            const zeroConfig = listed.find((project) => project.name === 'ZeroConfig');
            const customAdmin = listed.find((project) => project.name === 'custom-admin');
            expect(describeProject?.(zeroConfig!)).toBe('custom/plugins/ZeroConfig · 2 Jest configs');
            expect(describeProject?.(customAdmin!)).toBe('vendor · 1 Jest config');
            expect(stubConfigPaths(fixture.projectRoot, stubJestRuns()).sort()).toEqual([
                'custom/plugins/ZeroConfig/jest.config.js',
                `${zeroConfigAdmin}/jest.config.mjs`,
                `${vendorAdmin}/jest.config.mjs`,
            ]);
        });

        it('marks a listed extension whose own Jest is not installed yet', async () => {
            withInteractiveTerminal();
            fixture.writeJestConfig('custom/plugins/Suite', 'jest.config.js');
            writeFile(
                path.join(fixture.projectRoot, 'custom/plugins/Suite/package.json'),
                JSON.stringify({ devDependencies: { jest: '^29.7.0' } }),
            );
            mockedPromptSelection.mockResolvedValue('cancel');

            await expect(fixture.runCli([])).resolves.toBe(0);

            const [listed, , describeProject] = mockedPromptSelection.mock.calls[0];
            const suite = listed.find((project) => project.name === 'Suite');
            expect(describeProject?.(suite!)).toBe('custom/plugins/Suite · 1 Jest config · own Jest not installed');
        });

        it('tests every extension and says so without a selection in a non-interactive terminal', async () => {
            Object.defineProperty(process.stdin, 'isTTY', { value: false, configurable: true });
            const stubJestRuns = writeStubJestBin(fixture.administrationRoot, 1);
            fixture.writeJestConfig(zeroConfigAdmin);

            await expect(fixture.runCli([])).resolves.toBe(0);

            expect(mockedPromptSelection).not.toHaveBeenCalled();
            expect(stubConfigPaths(fixture.projectRoot, stubJestRuns())).toEqual([`${zeroConfigAdmin}/jest.config.mjs`]);
            expect(consoleLog.mock.calls.join('\n')).toContain(
                'Not an interactive terminal and no selection given — testing all extensions.',
            );
        });

        it('runs nothing and exits 0 when the picker is cancelled', async () => {
            withInteractiveTerminal();
            const stubJestRuns = writeStubJestBin(fixture.administrationRoot);
            fixture.writeJestConfig(zeroConfigAdmin);
            mockedPromptSelection.mockResolvedValue('cancel');

            await expect(fixture.runCli([])).resolves.toBe(0);

            expect(stubConfigPaths(fixture.projectRoot, stubJestRuns())).toEqual([]);
        });

        it('runs only the extensions the picker returns', async () => {
            withInteractiveTerminal();
            const stubJestRuns = writeStubJestBin(fixture.administrationRoot);
            fixture.writeJestConfig(zeroConfigAdmin);
            fixture.writeJestConfig(vendorAdmin);
            mockedPromptSelection.mockResolvedValue({ names: ['ZeroConfig'] });

            await expect(fixture.runCli([])).resolves.toBe(0);

            expect(stubConfigPaths(fixture.projectRoot, stubJestRuns())).toEqual([`${zeroConfigAdmin}/jest.config.mjs`]);
        });

        it('exits 0 with a message and no picker when no extension has a Jest config', async () => {
            withInteractiveTerminal();

            await expect(fixture.runCli([])).resolves.toBe(0);

            expect(consoleLog.mock.calls.join('\n')).toContain('No Administration extension has a Jest config');
            expect(mockedPromptSelection).not.toHaveBeenCalled();
        });
    });
});
