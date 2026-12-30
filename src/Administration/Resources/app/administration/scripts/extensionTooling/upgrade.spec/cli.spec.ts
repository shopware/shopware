/**
 * @sw-package framework
 *
 * CLI entry behavior of `admin:upgrade-extensions`: selection without a TTY,
 * usage errors, and the report hints after a write.
 */

import fs from 'fs';
import path from 'path';
import { runUpgradeCli } from '../upgrade';
import type { CodemodListJson, UpgradeReportJson } from '../upgrade-report';
import { cleanupTempProject, createTempProject } from '../test-helpers';
import { stripAnsi } from '../report.spec/helpers';
import { PLUGIN, commitAll, createUpgradeProject, readSource, writePlugin } from './fixtures';

jest.setTimeout(120_000);

const TERMINAL_STREAMS = [process.stdin, process.stdout];

describe('scripts/extensionTooling/upgrade runUpgradeCli', () => {
    let projectRoot: string;
    let administrationRoot: string;
    let output: string[];
    let terminalDescriptors: (PropertyDescriptor | undefined)[];

    beforeEach(() => {
        ({ projectRoot, administrationRoot } = createUpgradeProject('sw-tooling-upgrade-cli-'));
        output = [];
        jest.spyOn(console, 'log').mockImplementation((line: string) => output.push(stripAnsi(line)));
        jest.spyOn(console, 'error').mockImplementation((line: string) => output.push(stripAnsi(line)));

        // An in-band run from a terminal would otherwise open the interactive picker.
        terminalDescriptors = TERMINAL_STREAMS.map((stream) => Object.getOwnPropertyDescriptor(stream, 'isTTY'));
        TERMINAL_STREAMS.forEach((stream) => Object.defineProperty(stream, 'isTTY', { value: false, configurable: true }));
    });

    afterEach(() => {
        TERMINAL_STREAMS.forEach((stream, index) => {
            const descriptor = terminalDescriptors[index];

            if (descriptor) {
                Object.defineProperty(stream, 'isTTY', descriptor);
            } else {
                delete (stream as { isTTY?: boolean }).isTTY;
            }
        });
        jest.restoreAllMocks();
        cleanupTempProject(projectRoot);
    });

    it('prints the dry-run report with the command that applies it', async () => {
        const exitCode = await runUpgradeCli([
            `--project-root=${projectRoot}`,
            `--administration-root=${administrationRoot}`,
            '--only=AcmeUpgrade',
        ]);
        const report = output.join('\n');

        expect(exitCode).toBe(0);
        expect(report).toContain('Dry run, nothing was written.');
        expect(report).toContain('bin/console administration:upgrade-extensions -- --only=AcmeUpgrade --target=6.9 --write');
    });

    it('says so when a non-interactive run upgrades every writable extension', async () => {
        const exitCode = await runUpgradeCli([
            `--project-root=${projectRoot}`,
            `--administration-root=${administrationRoot}`,
        ]);

        expect(exitCode).toBe(0);
        expect(output[0]).toBe(
            'Not an interactive terminal and no selection given — upgrading all writable extensions. ' +
                'Pass --only=<name[,name]> or --all to be explicit.',
        );
        expect(output.join('\n')).toContain('AcmeUpgrade');
    });

    it('refuses to write without a selection outside an interactive terminal', async () => {
        const exitCode = await runUpgradeCli([
            `--project-root=${projectRoot}`,
            `--administration-root=${administrationRoot}`,
            '--write',
        ]);

        expect(exitCode).toBe(2);
        expect(output.join('\n')).toContain('--write needs --only=<name[,name]>, --all or --extension=<path>');
        expect(readSource(projectRoot, 'page/acme-list/acme-list.html.twig')).toContain('<sw-button');
    });

    it.each(['--only=', '--only=,'])('refuses %s instead of selecting every extension', async (only) => {
        const exitCode = await runUpgradeCli([
            `--project-root=${projectRoot}`,
            `--administration-root=${administrationRoot}`,
            only,
            '--write',
        ]);

        expect(exitCode).toBe(2);
        expect(output.join('\n')).toMatch(/--only (requires a value|needs at least one extension name)/);
        expect(readSource(projectRoot, 'page/acme-list/acme-list.html.twig')).toContain('<sw-button');
    });

    it('writes every writable extension with --all and explains how to review and undo it', async () => {
        const exitCode = await runUpgradeCli([
            `--project-root=${projectRoot}`,
            `--administration-root=${administrationRoot}`,
            '--all',
            '--write',
        ]);
        const report = output.join('\n');

        expect(exitCode).toBe(0);
        expect(readSource(projectRoot, 'page/acme-list/acme-list.html.twig')).toContain('<mt-button');
        expect(report).toContain('Review them with: git diff\n');
        expect(report).toContain('In each extension folder, undo them with: git checkout . && git clean -f');
    });

    it('points to git status when the SFC migration wrote new drafts', async () => {
        await runUpgradeCli([
            `--project-root=${projectRoot}`,
            `--administration-root=${administrationRoot}`,
            '--only=AcmeUpgrade',
            '--with=sfc-migration',
            '--write',
        ]);

        expect(output.join('\n')).toContain('Review them with: git diff, and git status for the new .vue drafts');
    });

    it('does not suggest git clean after the git check was skipped', async () => {
        fs.rmSync(path.join(projectRoot, PLUGIN, '.git'), { recursive: true, force: true });

        const exitCode = await runUpgradeCli([
            `--project-root=${projectRoot}`,
            `--administration-root=${administrationRoot}`,
            '--only=AcmeUpgrade',
            '--write',
            '--skip-git-check',
        ]);

        expect(exitCode).toBe(0);
        expect(output.join('\n')).toContain('Wrote ');
        expect(output.join('\n')).not.toContain('git clean');
    });

    it('exits with a usage error for an unknown target', async () => {
        const exitCode = await runUpgradeCli([
            `--project-root=${projectRoot}`,
            `--administration-root=${administrationRoot}`,
            '--only=AcmeUpgrade',
            '--target=7.0',
        ]);

        expect(exitCode).toBe(2);
        expect(output.join('\n')).toContain('ships codemods up to 6.9');
    });

    /** @characterization */
    it('names the codemods left out because they need a newer Shopware than --min-version', async () => {
        const exitCode = await runUpgradeCli([
            `--project-root=${projectRoot}`,
            `--administration-root=${administrationRoot}`,
            '--only=AcmeUpgrade',
            '--min-version=6.5.0.0',
        ]);
        const report = output.join('\n');

        expect(exitCode).toBe(0);
        expect(report).toContain('· lowest version 6.5.0.0 ·');
        expect(report).toMatch(
            /Left out, needs a newer Shopware than 6\.5\.0\.0:\n(.*\n)*\s+sw-\* components → mt-\*\s+needs 6\.6\.2\.0, 1 spot\n/,
        );
    });

    /** @characterization */
    it('exits with a usage error for a lowest version that is no Shopware version', async () => {
        const exitCode = await runUpgradeCli([
            `--project-root=${projectRoot}`,
            `--administration-root=${administrationRoot}`,
            '--only=AcmeUpgrade',
            '--min-version=latest',
        ]);

        expect(exitCode).toBe(2);
        expect(output.join('\n')).toContain('--min-version must be a Shopware version like "6.6.10.0", got "latest".');
    });

    describe('--extension', () => {
        let outside: string;
        let savedEnv: Record<string, string | undefined>;

        beforeEach(() => {
            outside = createTempProject('sw-tooling-upgrade-cli-standalone-');
            writePlugin(outside, 'AcmeStandalone');
            commitAll(path.join(outside, 'AcmeStandalone'));
            // npm sets INIT_CWD for the Jest run itself.
            savedEnv = { PROJECT_ROOT: process.env.PROJECT_ROOT, INIT_CWD: process.env.INIT_CWD };
            delete process.env.PROJECT_ROOT;
            delete process.env.INIT_CWD;
        });

        afterEach(() => {
            Object.entries(savedEnv).forEach(([name, value]) => {
                if (value === undefined) {
                    delete process.env[name];
                } else {
                    process.env[name] = value;
                }
            });

            cleanupTempProject(outside);
        });

        it('upgrades an extension without a shop and reads a relative path from the current directory', async () => {
            jest.spyOn(process, 'cwd').mockReturnValue(outside);

            const dryRun = await runUpgradeCli([
                `--administration-root=${administrationRoot}`,
                '--extension=AcmeStandalone',
            ]);

            expect(dryRun).toBe(0);
            expect(output.join('\n')).toContain('AcmeStandalone  AcmeStandalone');
            expect(output.join('\n')).toContain('Apply with: the same command plus --write');

            output.length = 0;

            const written = await runUpgradeCli([
                `--administration-root=${administrationRoot}`,
                '--extension=AcmeStandalone',
                '--write',
            ]);

            expect(written).toBe(0);
            expect(output.join('\n')).toContain('Wrote ');
            expect(output.join('\n')).not.toContain('Next:');
            expect(
                fs.readFileSync(
                    path.join(
                        outside,
                        'AcmeStandalone/src/Resources/app/administration/src/page/acme-list/acme-list.html.twig',
                    ),
                    'utf8',
                ),
            ).toContain('<mt-button');
        });

        /** @characterization */
        it('reads a relative path from the folder npm was started in, not from the one npm runs the script in', async () => {
            process.env.INIT_CWD = outside;
            jest.spyOn(process, 'cwd').mockReturnValue(administrationRoot);

            const exitCode = await runUpgradeCli([
                `--administration-root=${administrationRoot}`,
                '--extension=AcmeStandalone',
            ]);

            expect(exitCode).toBe(0);
            expect(output.join('\n')).toContain('AcmeStandalone  AcmeStandalone');
        });

        it('repeats every folder in the command that applies a dry run in a shop', async () => {
            const standalone = path.join(outside, 'AcmeStandalone');
            const exitCode = await runUpgradeCli([
                `--project-root=${projectRoot}`,
                `--administration-root=${administrationRoot}`,
                `--extension=${PLUGIN}`,
                `--extension=${standalone}`,
            ]);

            expect(exitCode).toBe(0);
            expect(output.join('\n')).toContain(
                `bin/console administration:upgrade-extensions -- --extension=${PLUGIN} --extension=${standalone} --target=6.9 --write`,
            );
        });

        it.each([['--only=AcmeUpgrade'], ['--all']])('cannot be combined with %s', async (selection) => {
            const exitCode = await runUpgradeCli([
                `--project-root=${projectRoot}`,
                `--administration-root=${administrationRoot}`,
                `--extension=${PLUGIN}`,
                selection,
            ]);

            expect(exitCode).toBe(2);
            expect(output.join('\n')).toContain('--extension already names the extensions');
        });
    });

    it('lists the codemods per target', async () => {
        expect(await runUpgradeCli(['--list'])).toBe(0);
        expect(output.join('\n')).toMatch(/Shopware 6\.8[\s\S]*Options API → SFC\s+opt-in, --with=sfc-migration/);
    });

    /**
     * shopware-cli runs the command and parses what it prints, so stdout holds the JSON document and nothing else.
     * @behavior
     * @see https://github.com/shopware/shopware-cli/issues/1727#issuecomment-7809952844
     */
    describe('--json', () => {
        const stdout = () =>
            jest
                .mocked(console.log)
                .mock.calls.map(([line]) => String(line))
                .join('\n');

        /** @characterization */
        it('prints the result as one JSON document with the extension path and the files inside it', async () => {
            const exitCode = await runUpgradeCli([
                `--project-root=${projectRoot}`,
                `--administration-root=${administrationRoot}`,
                '--only=AcmeUpgrade',
                '--json',
            ]);
            const document = JSON.parse(stdout()) as UpgradeReportJson;

            expect(exitCode).toBe(0);
            expect(document).toMatchObject({
                schemaVersion: 1,
                exitCode: 0,
                target: '6.9',
                write: false,
                fatalDiagnostics: [],
                extensions: [{ name: 'AcmeUpgrade', path: path.join(projectRoot, PLUGIN), skipped: null }],
            });
            expect(document.extensions[0].changedFiles).toContain(
                'src/Resources/app/administration/src/page/acme-list/acme-list.html.twig',
            );
            expect(document.extensions[0].codemods.find((codemod) => codemod.id === 'mt-components')).toMatchObject({
                enabled: true,
                changes: 1,
                files: 1,
                changedSpots: [
                    {
                        file: 'src/Resources/app/administration/src/page/acme-list/acme-list.html.twig',
                        line: 2,
                        column: 1,
                        message: expect.stringContaining('sw-button') as string,
                    },
                ],
                manual: [],
            });
            expect(readSource(projectRoot, 'page/acme-list/acme-list.html.twig')).toContain('<sw-button');
        });

        /** @behavior */
        it('previews every writable extension without a selection and prints no note around the JSON', async () => {
            const exitCode = await runUpgradeCli([
                `--project-root=${projectRoot}`,
                `--administration-root=${administrationRoot}`,
                '--json',
            ]);

            expect(exitCode).toBe(0);
            expect(JSON.parse(stdout())).toMatchObject({ extensions: [{ name: 'AcmeUpgrade' }] });
            expect(console.error).not.toHaveBeenCalled();
        });

        /** @behavior */
        it('refuses --write without a selection even in a terminal, because the picker would print into the JSON', async () => {
            TERMINAL_STREAMS.forEach((stream) =>
                Object.defineProperty(stream, 'isTTY', { value: true, configurable: true }),
            );

            const exitCode = await runUpgradeCli([
                `--project-root=${projectRoot}`,
                `--administration-root=${administrationRoot}`,
                '--write',
                '--json',
            ]);

            expect(exitCode).toBe(2);
            expect(stdout()).toBe('');
            expect(output.join('\n')).toContain(
                'With --json: --write needs --only=<name[,name]>, --all or --extension=<path>',
            );
            expect(readSource(projectRoot, 'page/acme-list/acme-list.html.twig')).toContain('<sw-button');
        });

        /** @behavior */
        it('puts what stops the run into fatalDiagnostics', async () => {
            const exitCode = await runUpgradeCli([
                `--project-root=${projectRoot}`,
                `--administration-root=${administrationRoot}`,
                '--extension=custom/plugins/Missing',
                '--json',
            ]);

            expect(exitCode).toBe(1);
            expect(JSON.parse(stdout())).toMatchObject({
                exitCode: 1,
                fatalDiagnostics: ['--extension names no folder: custom/plugins/Missing'],
                extensions: [],
            });
        });

        /** @behavior */
        it('puts an unexpected error into fatalDiagnostics', async () => {
            fs.rmSync(path.join(projectRoot, 'var/plugins.json'));

            const exitCode = await runUpgradeCli([
                `--project-root=${projectRoot}`,
                `--administration-root=${administrationRoot}`,
                '--json',
            ]);
            const document = JSON.parse(stdout()) as UpgradeReportJson;

            expect(exitCode).toBe(1);
            expect(document).toMatchObject({ exitCode: 1, extensions: [] });
            expect(document.fatalDiagnostics).toHaveLength(1);
            expect(document.fatalDiagnostics[0]).toContain('var/plugins.json');
        });

        /** @characterization */
        it('gives the lowest version and marks the codemods left out because they need a newer one', async () => {
            const exitCode = await runUpgradeCli([
                `--project-root=${projectRoot}`,
                `--administration-root=${administrationRoot}`,
                '--only=AcmeUpgrade',
                '--min-version=6.5.0.0',
                '--json',
            ]);
            const document = JSON.parse(stdout()) as UpgradeReportJson;

            expect(exitCode).toBe(0);
            expect(document.minVersion).toBe('6.5.0.0');
            expect(document.extensions[0].codemods.find((codemod) => codemod.id === 'mt-components')).toMatchObject({
                enabled: false,
                changes: 1,
                tooNew: true,
            });
        });

        /** @characterization */
        it('lists the codemods per target', async () => {
            expect(await runUpgradeCli(['--list', '--json'])).toBe(0);

            const list = JSON.parse(stdout()) as CodemodListJson;

            expect(list.schemaVersion).toBe(1);
            expect(list.codemods.find((codemod) => codemod.id === 'sfc-migration')).toMatchObject({
                target: '6.8',
                optIn: true,
                group: null,
            });
        });
    });
});
