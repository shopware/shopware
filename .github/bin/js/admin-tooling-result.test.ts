import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { upgradeProblems } from './admin-tooling-result.ts';

const SCRIPT = join(dirname(fileURLToPath(import.meta.url)), 'admin-tooling-result.ts');
const CHANGED = ['tc-translation', 'mt-loader'];

const codemod = (id: string, changes: number) => ({ id, changes, files: changes, manual: [], enabled: true });

const result = (overrides: Record<string, unknown> = {}, extension: Record<string, unknown> = {}) => ({
    schemaVersion: 1,
    exitCode: 0,
    target: '6.8',
    write: true,
    fatalDiagnostics: [],
    extensions: [
        {
            name: 'SwagSampleExtension',
            skipped: null,
            codemods: [codemod('explicit-emits', 0), codemod('mt-loader', 1), codemod('tc-translation', 2)],
            warnings: [],
            errors: [],
            ...extension,
        },
    ],
    ...overrides,
});

test('accepts a written result in which every named codemod changed the extension', () => {
    assert.deepEqual(upgradeProblems(result(), CHANGED), []);
});

test('rejects a run for another codemod group than the one the highest version maps to', () => {
    assert.deepEqual(upgradeProblems(result(), CHANGED, '6.8'), []);
    assert.deepEqual(upgradeProblems(result({ target: '6.7' }), CHANGED, '6.8'), ['target is "6.7" instead of "6.8"']);
});

test('rejects a dry run', () => {
    assert.deepEqual(upgradeProblems(result({ write: false }), CHANGED), ['the run did not write (write is not true)']);
});

test('rejects a run that failed', () => {
    assert.deepEqual(upgradeProblems(result({ exitCode: 1, fatalDiagnostics: ['var/plugins.json is missing'] }), CHANGED), [
        'exitCode is 1 instead of 0',
        'fatalDiagnostics: ["var/plugins.json is missing"]',
    ]);
});

test('rejects a result without the extension', () => {
    assert.deepEqual(upgradeProblems(result({ extensions: [] }), CHANGED), ['expected one extension, got 0']);
    assert.deepEqual(upgradeProblems({ exitCode: 0, write: true }, CHANGED), ['expected one extension, got none']);
});

test('rejects an extension that was skipped or has errors', () => {
    assert.deepEqual(upgradeProblems(result({}, { skipped: 'no Administration sources', codemods: [] }), ['mt-loader']), [
        'the extension was skipped: "no Administration sources"',
        'codemod "mt-loader" did not run',
    ]);
    assert.deepEqual(upgradeProblems(result({}, { errors: ['ESLint crashed'] }), CHANGED), [
        'the extension has errors: ["ESLint crashed"]',
    ]);
});

test('rejects a codemod that changed nothing, such as a Twig codemod without the patched parser', () => {
    assert.deepEqual(
        upgradeProblems(result({}, { codemods: [codemod('mt-loader', 0), codemod('tc-translation', 1)] }), CHANGED),
        ['codemod "mt-loader" changed nothing (changes is 0)'],
    );
});

test('rejects output that is no result', () => {
    assert.deepEqual(upgradeProblems(null, CHANGED), ['the output is not a JSON object']);
    assert.deepEqual(upgradeProblems('Nothing to do', CHANGED), ['the output is not a JSON object']);
});

test('the command fails with the problems, and for a file without JSON', () => {
    const directory = mkdtempSync(join(tmpdir(), 'admin-tooling-result-'));
    const run = (content: string, ...args: string[]) => {
        const file = join(directory, 'result.json');

        writeFileSync(file, content);

        return spawnSync(process.execPath, [SCRIPT, file, ...args], { encoding: 'utf8' });
    };

    try {
        const passed = run(
            JSON.stringify(result()),
            '--target',
            '6.8',
            '--changed',
            'mt-loader',
            '--changed',
            'tc-translation',
        );

        assert.equal(passed.status, 0, passed.stderr);
        assert.match(passed.stdout, /The codemods mt-loader, tc-translation changed the extension/);

        const dryRun = run(JSON.stringify(result({ write: false })), '--target', '6.9', '--changed', 'mt-loader');

        assert.equal(dryRun.status, 1);
        assert.match(dryRun.stderr, /- target is "6.8" instead of "6.9"\n- the run did not write/);

        // What the package leaves on stdout when every codemod group is newer than --max-version.
        const empty = run('', '--changed', 'mt-loader');

        assert.equal(empty.status, 1);
        assert.match(empty.stderr, /holds no JSON/);

        assert.equal(run(JSON.stringify(result())).status, 2);
    } finally {
        rmSync(directory, { recursive: true, force: true });
    }
});
