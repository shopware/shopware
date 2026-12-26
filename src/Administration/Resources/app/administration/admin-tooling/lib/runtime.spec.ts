/**
 * @sw-package framework
 *
 * npm and patch-package are replaced by small scripts that record how they were started.
 */

import fs from 'fs';
import os from 'os';
import path from 'path';
import { ToolingSetupError } from './errors';
import { applyPatches, installRuntime, npmCommand, patchedPackage, runUpgradeScript } from './runtime';

const LIST = {
    paths: { imported: [], readByPath: [], excluded: [] },
    packages: { imported: ['glob'], notImported: ['patch-package'] },
};

const UPSTREAM = {
    scripts: { 'extension-tooling:upgrade': 'ts-node --transpileOnly ./scripts/extensionTooling/upgrade.ts', build: 'vite' },
    dependencies: { vue: '3.5.0', 'patch-package': '8.0.1' },
    devDependencies: { glob: '14.0.7' },
};

/** Records its arguments, working directory and environment in `npm-call.json` of the folder it works on. */
const FAKE_NPM = `
const fs = require('node:fs');
const path = require('node:path');
const args = process.argv.slice(2);
const prefix = args[0] === '--prefix' ? args[1] : process.cwd();

fs.writeFileSync(path.join(prefix, 'npm-call.json'), JSON.stringify({
    args,
    cwd: process.cwd(),
    projectRoot: process.env.PROJECT_ROOT ?? null,
    manifest: JSON.parse(fs.readFileSync(path.join(prefix, 'package.json'), 'utf8')),
}));
process.stdout.write(process.env.FAKE_NPM_STDOUT ?? '');
process.stderr.write(process.env.FAKE_NPM_STDERR ?? '');
process.exitCode = Number(process.env.FAKE_NPM_STATUS ?? 0);
`;

/** Records its arguments in `patch-package-call.json`, and fails like patch-package when a patch says "broken". */
const FAKE_PATCH_PACKAGE = `
const fs = require('node:fs');
const patches = fs.readdirSync('patches');

fs.writeFileSync('patch-package-call.json', JSON.stringify({ args: process.argv.slice(2), patches }));

if (patches.some((file) => fs.readFileSync('patches/' + file, 'utf8') === 'broken')) {
    console.error('**ERROR** Failed to apply patch for package glob');
    process.exitCode = 1;
}
`;

function write(root: string, files: Record<string, string>): void {
    Object.entries(files).forEach(([file, content]) => {
        fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true });
        fs.writeFileSync(path.join(root, file), content);
    });
}

interface RecordedCall {
    args: string[];
    cwd?: string;
    projectRoot?: string | null;
    manifest?: { scripts: Record<string, string>; dependencies: Record<string, string> };
    patches?: string[];
}

function readJson(file: string): RecordedCall {
    return JSON.parse(fs.readFileSync(file, 'utf8')) as RecordedCall;
}

describe('admin-tooling/lib/runtime', () => {
    let temporary: string;
    let administrationRoot: string;
    let savedEnv: NodeJS.ProcessEnv;

    beforeEach(() => {
        temporary = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'sw-admin-tooling-runtime-')));
        administrationRoot = path.join(temporary, 'administration');
        savedEnv = { ...process.env };

        write(temporary, { 'npm/bin/npm-cli.js': FAKE_NPM });
        write(administrationRoot, {
            'package.json': JSON.stringify(UPSTREAM),
            'node_modules/glob/package.json': '{}',
            'node_modules/patch-package/package.json': JSON.stringify({ bin: { 'patch-package': 'index.js' } }),
            'node_modules/patch-package/index.js': FAKE_PATCH_PACKAGE,
        });
        process.env.npm_execpath = path.join(temporary, 'npm', 'bin', 'npm-cli.js');
    });

    afterEach(() => {
        process.env = savedEnv;
        fs.rmSync(temporary, { recursive: true, force: true });
    });

    describe('npmCommand', () => {
        const npmCli = () => path.join(temporary, 'npm', 'bin', 'npm-cli.js');

        /** @characterization */
        it('starts the npm that started the package with node, so that no shell reads the arguments', () => {
            expect(npmCommand(['run', 'a b'])).toEqual({
                command: process.execPath,
                args: [
                    npmCli(),
                    'run',
                    'a b',
                ],
                shell: false,
            });
        });

        /** @characterization */
        it.each([
            [
                'another package manager started the package',
                '/usr/lib/node_modules/pnpm/bin/pnpm.cjs',
            ],
            [
                'no package manager started the package',
                undefined,
            ],
            [
                'the npm that started the package is gone',
                '/missing/npm/bin/npm-cli.js',
            ],
        ])('starts npm from the PATH when %s', (_, npmExecPath) => {
            const host = { env: { npm_execpath: npmExecPath }, platform: 'linux' as const };

            expect(npmCommand(['install'], host)).toEqual({ command: 'npm', args: ['install'], shell: false });
        });

        /** @characterization */
        it('starts the npm next to node.exe on Windows when no npm started the package', () => {
            const execPath = path.join(temporary, 'node.exe');

            write(temporary, { 'node_modules/npm/bin/npm-cli.js': '' });

            expect(npmCommand(['run', 'a b'], { env: {}, platform: 'win32', execPath })).toEqual({
                command: execPath,
                args: [
                    path.join(temporary, 'node_modules', 'npm', 'bin', 'npm-cli.js'),
                    'run',
                    'a b',
                ],
                shell: false,
            });
        });

        /**
         * cmd.exe gets the arguments as one line and would run `calc` for a folder named `Foo&calc`.
         * @characterization
         */
        it('quotes every argument when only cmd.exe can start npm, and refuses what quotes cannot protect', () => {
            const host = { env: {}, platform: 'win32' as const, execPath: path.join(temporary, 'missing', 'node.exe') };

            expect(npmCommand(['run', '--extension=C:\\My Plugins\\Foo&calc'], host)).toEqual({
                command: 'npm',
                args: [
                    '"run"',
                    '"--extension=C:\\My Plugins\\Foo&calc"',
                ],
                shell: true,
            });
            expect(() => npmCommand(['--with=%COMSPEC%'], host)).toThrow(ToolingSetupError);
            expect(() => npmCommand(['--extension=a" & calc & "'], host)).toThrow(
                'npm could only be started through cmd.exe, which cannot take the argument',
            );
        });
    });

    /** @characterization */
    it('reads the package name from the file name of a patch', () => {
        expect(patchedPackage('vue-eslint-parser+10.4.1.patch')).toBe('vue-eslint-parser');
        expect(patchedPackage('@vue+test-utils+2.4.6.patch')).toBe('@vue/test-utils');
    });

    describe('applyPatches', () => {
        /**
         * The Administration also patches packages that are no part of the tooling, such as jest-expect-message.
         * @characterization
         */
        it('removes the patches of packages that are not installed, and applies the rest with --error-on-fail', () => {
            write(administrationRoot, {
                'patches/glob+14.0.7.patch': 'diff',
                'patches/jest-expect-message+1.1.3.patch': 'diff',
                'patches/@vue+test-utils+2.4.6.patch': 'diff',
            });

            applyPatches(administrationRoot);

            expect(readJson(path.join(administrationRoot, 'patch-package-call.json'))).toEqual({
                args: ['--error-on-fail'],
                patches: ['glob+14.0.7.patch'],
            });
        });

        /** @characterization */
        it('stops the setup when a patch does not apply', () => {
            write(administrationRoot, { 'patches/glob+14.0.7.patch': 'broken' });

            expect(() => applyPatches(administrationRoot)).toThrow(ToolingSetupError);
            expect(() => applyPatches(administrationRoot)).toThrow(
                'Could not apply the patches of the Administration:\n**ERROR** Failed to apply patch for package glob',
            );
        });

        /** @characterization */
        it('stops the setup when patch-package is not installed', () => {
            write(administrationRoot, { 'patches/glob+14.0.7.patch': 'diff' });
            fs.rmSync(path.join(administrationRoot, 'node_modules', 'patch-package'), { recursive: true });

            expect(() => applyPatches(administrationRoot)).toThrow(
                'The Administration ships patches but no patch-package to apply them with.',
            );
        });

        /** @characterization */
        it.each([
            [
                'the Administration has no patches',
                {},
            ],
            [
                'every patch is for a package that is not installed',
                { 'patches/jest-expect-message+1.1.3.patch': 'diff' },
            ],
        ])('does not start patch-package when %s', (_, files) => {
            write(administrationRoot, files);

            applyPatches(administrationRoot);

            expect(fs.existsSync(path.join(administrationRoot, 'patch-package-call.json'))).toBe(false);
        });
    });

    describe('installRuntime', () => {
        /** @characterization */
        it('installs only the listed packages without their install scripts, then applies the patches', () => {
            write(administrationRoot, { 'patches/glob+14.0.7.patch': 'diff' });

            installRuntime(administrationRoot, LIST);

            const call = readJson(path.join(administrationRoot, 'npm-call.json'));

            expect(call.args).toEqual([
                'install',
                '--no-audit',
                '--no-fund',
                '--ignore-scripts',
                '--loglevel=error',
            ]);
            expect(call.cwd).toBe(administrationRoot);
            expect(call.manifest?.dependencies).toEqual({ glob: '14.0.7', 'patch-package': '8.0.1' });
            expect(call.manifest?.scripts).toEqual({
                'extension-tooling:upgrade': UPSTREAM.scripts['extension-tooling:upgrade'],
            });
            expect(fs.existsSync(path.join(administrationRoot, 'patch-package-call.json'))).toBe(true);
        });

        /** @characterization */
        it('stops the setup with the output of npm when the installation fails', () => {
            process.env.FAKE_NPM_STATUS = '1';
            process.env.FAKE_NPM_STDERR = 'npm error code ETARGET';
            write(administrationRoot, { 'patches/glob+14.0.7.patch': 'diff' });

            expect(() => installRuntime(administrationRoot, LIST)).toThrow(
                new ToolingSetupError('npm install failed for the tooling:\nnpm error code ETARGET'),
            );
            expect(fs.existsSync(path.join(administrationRoot, 'patch-package-call.json'))).toBe(false);
        });
    });

    describe('runUpgradeScript', () => {
        /**
         * The upgrade script reads relative paths from the folder npm was started in, and looks for a shop
         * when PROJECT_ROOT is set.
         * @characterization
         */
        it('runs the npm script of the fetched Administration from the folder of the caller, without a shop root', () => {
            process.env.PROJECT_ROOT = '/srv/shop';
            process.env.FAKE_NPM_STDOUT = '{"schemaVersion":1}';
            process.env.FAKE_NPM_STATUS = '1';

            const run = runUpgradeScript(
                administrationRoot,
                [
                    '--extension=/dev/My Plugin',
                    '--json',
                ],
                { captureOutput: true },
            );

            expect(run.status).toBe(1);
            expect(run.stdout).toBe('{"schemaVersion":1}');
            expect(readJson(path.join(administrationRoot, 'npm-call.json'))).toEqual(
                expect.objectContaining({
                    args: [
                        '--prefix',
                        administrationRoot,
                        'run',
                        '--silent',
                        'extension-tooling:upgrade',
                        '--',
                        '--extension=/dev/My Plugin',
                        '--json',
                    ],
                    cwd: process.cwd(),
                    projectRoot: null,
                }),
            );
        });
    });
});
