import assert from 'node:assert/strict';
import { chmodSync, mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import {
    browserDirectories,
    collectLddTargets,
    evaluateDepsInstall,
    findInstalledExecutable,
    missingSharedLibraries,
    parseOnlyShell,
    playwrightVersion,
    resolveBrowsersPath,
} from './playwright-browser.ts';

test('playwrightVersion reads playwright-core from the lockfile and fails when absent', () => {
    assert.equal(playwrightVersion({ packages: { 'node_modules/playwright-core': { version: '1.62.1' } } }), '1.62.1');
    assert.throws(() => playwrightVersion({ packages: {} }), /no node_modules\/playwright-core package/);
    assert.throws(() => playwrightVersion({}), /no node_modules\/playwright-core package/);
});

test('parseOnlyShell accepts true and false and rejects other strings', () => {
    assert.equal(parseOnlyShell('true'), true);
    assert.equal(parseOnlyShell('false'), false);
    assert.throws(() => parseOnlyShell(''), /Invalid only-shell value/);
    assert.throws(() => parseOnlyShell('yes'), /Invalid only-shell value/);
});

test('resolveBrowsersPath follows Playwright defaults and PLAYWRIGHT_BROWSERS_PATH overrides', () => {
    assert.equal(
        resolveBrowsersPath('/repo/tests/acceptance', {}, '/home/runner', 'linux'),
        '/home/runner/.cache/ms-playwright',
    );
    assert.equal(
        resolveBrowsersPath('/repo/tests/acceptance', { XDG_CACHE_HOME: '/custom/cache' }, '/home/runner', 'linux'),
        '/custom/cache/ms-playwright',
    );
    assert.equal(
        resolveBrowsersPath('/repo/tests/acceptance', { PLAYWRIGHT_BROWSERS_PATH: '0' }, '/home/runner', 'linux'),
        '/repo/tests/acceptance/node_modules/playwright-core/.local-browsers',
    );
    assert.equal(
        resolveBrowsersPath('/repo/tests/acceptance', { PLAYWRIGHT_BROWSERS_PATH: '/opt/pw' }, '/home/runner', 'linux'),
        '/opt/pw',
    );
    assert.equal(
        resolveBrowsersPath('/repo/tests/acceptance', { PLAYWRIGHT_BROWSERS_PATH: 'local-pw' }, '/home/runner', 'linux'),
        '/repo/tests/acceptance/local-pw',
    );
    assert.equal(
        resolveBrowsersPath('/repo/tests/acceptance', {}, '/Users/dev', 'darwin'),
        '/Users/dev/Library/Caches/ms-playwright',
    );
});

test('browserDirectories maps default and revisionOverride entries to Playwright directory names', () => {
    const browsersJson = {
        browsers: [
            { name: 'chromium-headless-shell', revision: '1234' },
            {
                name: 'chromium',
                revision: '1234',
                revisionOverrides: { 'ubuntu24.04-x64': '1299' },
            },
        ],
    };

    assert.deepEqual(browserDirectories(browsersJson, 'chromium-headless-shell'), ['chromium_headless_shell-1234']);
    assert.deepEqual(browserDirectories(browsersJson, 'chromium'), [
        'chromium-1234',
        'chromium_ubuntu24.04_x64_special-1299',
    ]);
    assert.throws(() => browserDirectories(browsersJson, 'webkit'), /has no "webkit" entry/);
});

test('findInstalledExecutable requires INSTALLATION_COMPLETE and finds x64, arm64, and override installs', () => {
    const root = mkdtempSync(join(tmpdir(), 'playwright-browser-test-'));
    try {
        const incompleteDir = join(root, 'chromium_headless_shell-1000', 'chrome-headless-shell-linux64');
        mkdirSync(incompleteDir, { recursive: true });
        const incompleteBin = join(incompleteDir, 'chrome-headless-shell');
        writeFileSync(incompleteBin, '#!/bin/sh\n');
        chmodSync(incompleteBin, 0o755);

        // Missing INSTALLATION_COMPLETE marker must not count as installed
        assert.equal(findInstalledExecutable(root, 'chromium-headless-shell', ['chromium_headless_shell-1000']), null);

        const nonExecDir = join(root, 'chromium_headless_shell-1001', 'chrome-headless-shell-linux64');
        mkdirSync(nonExecDir, { recursive: true });
        writeFileSync(join(root, 'chromium_headless_shell-1001', 'INSTALLATION_COMPLETE'), '');
        const nonExecBin = join(nonExecDir, 'chrome-headless-shell');
        writeFileSync(nonExecBin, '#!/bin/sh\n');
        chmodSync(nonExecBin, 0o644);

        assert.equal(findInstalledExecutable(root, 'chromium-headless-shell', ['chromium_headless_shell-1001']), null);

        // Complete x64 install
        const completeX64Dir = join(root, 'chromium_headless_shell-1234', 'chrome-headless-shell-linux64');
        mkdirSync(completeX64Dir, { recursive: true });
        writeFileSync(join(root, 'chromium_headless_shell-1234', 'INSTALLATION_COMPLETE'), '');
        const x64Bin = join(completeX64Dir, 'chrome-headless-shell');
        writeFileSync(x64Bin, '#!/bin/sh\n');
        chmodSync(x64Bin, 0o755);

        assert.equal(findInstalledExecutable(root, 'chromium-headless-shell', ['chromium_headless_shell-1234']), x64Bin);

        // Complete arm64 install uses `headless_shell`
        const completeArmDir = join(root, 'chromium_headless_shell-1235', 'chrome-linux');
        mkdirSync(completeArmDir, { recursive: true });
        writeFileSync(join(root, 'chromium_headless_shell-1235', 'INSTALLATION_COMPLETE'), '');
        const armBin = join(completeArmDir, 'headless_shell');
        writeFileSync(armBin, '#!/bin/sh\n');
        chmodSync(armBin, 0o755);

        assert.equal(findInstalledExecutable(root, 'chromium-headless-shell', ['chromium_headless_shell-1235']), armBin);

        // Override install under `_special-` directory
        const specialDir = join(
            root,
            'chromium_headless_shell_ubuntu24.04_x64_special-1299',
            'chrome-headless-shell-linux64',
        );
        mkdirSync(specialDir, { recursive: true });
        writeFileSync(join(root, 'chromium_headless_shell_ubuntu24.04_x64_special-1299', 'INSTALLATION_COMPLETE'), '');
        const specialBin = join(specialDir, 'chrome-headless-shell');
        writeFileSync(specialBin, '#!/bin/sh\n');
        chmodSync(specialBin, 0o755);

        assert.equal(
            findInstalledExecutable(root, 'chromium-headless-shell', [
                'chromium_headless_shell-9999',
                'chromium_headless_shell_ubuntu24.04_x64_special-1299',
            ]),
            specialBin,
        );
    } finally {
        rmSync(root, { recursive: true, force: true });
    }
});

test('collectLddTargets returns the executable and sibling shared libraries in sorted order', () => {
    const root = mkdtempSync(join(tmpdir(), 'playwright-ldd-targets-'));
    try {
        const bin = join(root, 'chrome-headless-shell');
        writeFileSync(bin, '');
        writeFileSync(join(root, 'libvk_swiftshader.so'), '');
        writeFileSync(join(root, 'libEGL.so'), '');
        writeFileSync(join(root, 'libGLESv2.so.2'), '');
        writeFileSync(join(root, 'icudtl.dat'), '');
        writeFileSync(join(root, 'resources.pak'), '');

        assert.deepEqual(collectLddTargets(bin), [
            bin,
            join(root, 'libEGL.so'),
            join(root, 'libGLESv2.so.2'),
            join(root, 'libvk_swiftshader.so'),
        ]);
    } finally {
        rmSync(root, { recursive: true, force: true });
    }
});

test('missingSharedLibraries parses resolved, missing, and unrecognized ldd output', () => {
    const allPresent = [
        '\tlinux-vdso.so.1 (0x00007fff12340000)',
        '\tlibnss3.so => /lib/x86_64-linux-gnu/libnss3.so (0x00007f0000001000)',
        '\tlibgbm.so.1 => /lib/x86_64-linux-gnu/libgbm.so.1 (0x00007f0000002000)',
        '\t/lib64/ld-linux-x86-64.so.2 (0x00007f0000003000)',
    ].join('\n');

    assert.deepEqual(missingSharedLibraries(allPresent), []);

    const someMissing = [
        '\tlibnss3.so => /lib/x86_64-linux-gnu/libnss3.so (0x00007f0000001000)',
        '\tlibxcb-dri3.so.0 => not found',
        '\tlibatk-bridge-2.0.so.0 => not found',
        '\tlibxcb-dri3.so.0 => not found',
    ].join('\n');

    assert.deepEqual(missingSharedLibraries(someMissing), [
        'libatk-bridge-2.0.so.0',
        'libxcb-dri3.so.0',
    ]);
    assert.equal(missingSharedLibraries(''), null);
    assert.equal(missingSharedLibraries('not a dynamic executable'), null);
});

test('evaluateDepsInstall skips apt only when only-shell is true and ldd resolves every library', () => {
    const resolvedLdd = {
        ok: true,
        output: '\tlibnss3.so => /lib/x86_64-linux-gnu/libnss3.so (0x00007f0000001000)\n',
    };

    assert.equal(evaluateDepsInstall(true, resolvedLdd).needsDeps, false);
    assert.equal(evaluateDepsInstall(false, resolvedLdd).needsDeps, true);
    assert.equal(evaluateDepsInstall(true, null).needsDeps, true);
    assert.equal(evaluateDepsInstall(true, { ok: false, output: resolvedLdd.output }).needsDeps, true);
    assert.equal(evaluateDepsInstall(true, { ok: true, output: '' }).needsDeps, true);

    const missingDecision = evaluateDepsInstall(true, {
        ok: true,
        output: '\tlibnss3.so => /lib/x86_64-linux-gnu/libnss3.so\n\tlibgbm.so.1 => not found\n',
    });
    assert.equal(missingDecision.needsDeps, true);
    assert.match(missingDecision.reason, /libgbm\.so\.1/);
});
