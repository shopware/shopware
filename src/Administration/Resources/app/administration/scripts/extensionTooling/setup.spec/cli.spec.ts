/**
 * @sw-package framework
 *
 * CLI entry behavior of `admin:setup-extension-tooling`: usage errors and
 * help must exit before anything is written.
 */

import fs from 'fs';
import path from 'path';
import { runSetupCli } from '../setup';
import { cleanupTempProject, writePluginsConfig, writeZeroConfigPlugin } from '../test-helpers';
import { captureConsole, createSetupProject, withoutEnv } from './fixtures';

describe('scripts/extensionTooling/setup runSetupCli', () => {
    let projectRoot: string;
    let administrationRoot: string;

    beforeEach(() => {
        ({ projectRoot, administrationRoot } = createSetupProject('sw-tooling-setup-cli-'));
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

    function listTree(root: string): string[] {
        return (fs.readdirSync(root, { recursive: true }) as string[]).sort();
    }

    function runInProject(...flags: string[]): number {
        return runSetupCli([
            ...flags,
            `--project-root=${projectRoot}`,
            `--administration-root=${administrationRoot}`,
        ]);
    }

    it.each([
        ['a mistyped flag', '--chekc', 'Unknown option --chekc. See --help'],
        ['a malformed --root-config value', '--root-config=just-a-dir', '--root-config expects <Extension>:<dir>'],
    ])('rejects %s with exit 2 and writes nothing', async (_case, flag, message) => {
        const treeBefore = listTree(projectRoot);
        const { result, printed } = await captureConsole('error', () => runInProject(flag));

        expect(result).toBe(2);
        expect(listTree(projectRoot)).toEqual(treeBefore);
        expect(printed).toContain(message);
    });

    it('prints help with exit 0 before resolving PROJECT_ROOT and writes nothing', async () => {
        const treeBefore = listTree(projectRoot);
        const { result, printed } = await withoutEnv(['PROJECT_ROOT'], () =>
            captureConsole('log', () => runSetupCli(['--help'])),
        );

        expect(result).toBe(0);
        expect(listTree(projectRoot)).toEqual(treeBefore);
        expect(printed).toContain('composer admin:setup-extension-tooling -- [options]');
        // --help is the flag reference, so it must carry the caveat that the flags
        // it documents are not a stable contract.
        expect(printed).toContain('EXPERIMENTAL');
    });

    it('treats a missing PROJECT_ROOT as a usage error with exit 2', async () => {
        const { result, printed } = await withoutEnv(['PROJECT_ROOT'], () =>
            captureConsole('error', () => runSetupCli(['--check'])),
        );

        expect(result).toBe(2);
        expect(printed).toContain('PROJECT_ROOT or --project-root is required.');
    });

    describe('--if-enabled feature-flag gate', () => {
        const previousFlag = process.env.ADMIN_EXTENSION_TOOLING;

        afterEach(() => {
            if (previousFlag === undefined) {
                delete process.env.ADMIN_EXTENSION_TOOLING;
            } else {
                process.env.ADMIN_EXTENSION_TOOLING = previousFlag;
            }
        });

        it('skips with exit 0 and writes nothing when the flag is unset', async () => {
            delete process.env.ADMIN_EXTENSION_TOOLING;
            const treeBefore = listTree(projectRoot);
            const { result, printed } = await captureConsole('log', () => runInProject('--if-enabled'));

            expect(result).toBe(0);
            expect(listTree(projectRoot)).toEqual(treeBefore);
            expect(printed).toContain('ADMIN_EXTENSION_TOOLING');
        });

        it.each(['', '0', 'false'])(
            'treats ADMIN_EXTENSION_TOOLING=%j as disabled, mirroring Feature::isTrue',
            async (value) => {
                process.env.ADMIN_EXTENSION_TOOLING = value;
                const treeBefore = listTree(projectRoot);
                const { result } = await captureConsole('log', () => runInProject('--if-enabled'));

                expect(result).toBe(0);
                expect(listTree(projectRoot)).toEqual(treeBefore);
            },
        );

        it.each(['1', 'true'])('runs the full setup when ADMIN_EXTENSION_TOOLING=%j', async (value) => {
            process.env.ADMIN_EXTENSION_TOOLING = value;
            const { result } = await captureConsole('log', () => runInProject('--if-enabled'));

            expect(result).toBe(0);
            expect(fs.existsSync(path.join(projectRoot, 'var/admin-extension-tooling/manifest.json'))).toBe(true);
        });

        it('skips before root resolution: no PROJECT_ROOT plus a disabled flag is not an error', async () => {
            // The exit-2 "PROJECT_ROOT required" path must never fire for a
            // disabled flag — composer setup must stay green without any env.
            const { result } = await withoutEnv(['ADMIN_EXTENSION_TOOLING', 'PROJECT_ROOT'], () =>
                captureConsole('log', () => runSetupCli(['--if-enabled'])),
            );

            expect(result).toBe(0);
        });

        it('documents the flag in --help', async () => {
            const { printed } = await captureConsole('log', () => runSetupCli(['--help']));

            expect(printed).toContain('--if-enabled');
        });
    });
});
