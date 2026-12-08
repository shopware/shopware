// Checks the path tables of run.ts and the gate table of SKILL.md against this repository's checkout.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { CLASS_RULES, GATE_IDS, GATE_RULES } from './run.ts';

const SKILL_DIR = join(dirname(fileURLToPath(import.meta.url)), '..');
const REPO_ROOT = execFileSync('git', ['-C', SKILL_DIR, 'rev-parse', '--show-toplevel'], { encoding: 'utf8' }).trim();
const TRACKED = execFileSync('git', ['-C', REPO_ROOT, 'ls-files', '-z'], { encoding: 'utf8', maxBuffer: 1024 ** 3 })
    .split('\0')
    .filter((path) => path !== '');

// Rows of the SKILL.md table under the header `| Gate | dev-tooling MCP tool | Composer script |`.
function skillGateRows(): string[][] {
    const lines = readFileSync(join(SKILL_DIR, 'SKILL.md'), 'utf8').split('\n');
    const header = lines.indexOf('| Gate | dev-tooling MCP tool | Composer script |');
    assert.notEqual(header, -1, 'SKILL.md has no gate table');
    const rows: string[][] = [];
    for (const line of lines.slice(header + 2)) {
        if (!line.startsWith('|')) {
            break;
        }
        rows.push(line.split('|').slice(1, -1).map((cell) => cell.trim()));
    }

    return rows;
}

// The script names of the Composer commands in a gate-table cell: the first token after `composer `,
// so a command that carries arguments still yields its script.
function composerScripts(cell: string): string[] {
    return [...cell.matchAll(/`composer\s+([^\s`]+)[^`]*`/g)].map((match) => match[1]);
}

const patterns: Array<[string, RegExp]> = [
    ...CLASS_RULES.flatMap((rule): Array<[string, RegExp]> => ('pattern' in rule ? [[`class ${rule.class}`, rule.pattern]] : [])),
    ...GATE_RULES.map((rule): [string, RegExp] => [`gate ${rule.gate}`, rule.pattern]),
];

for (const [owner, pattern] of patterns) {
    test(`${owner} pattern ${pattern} matches a tracked file`, () => {
        assert.notEqual(TRACKED.find((path) => pattern.test(path)), undefined);
    });
}

test('the gate ids of run.ts are exactly the gate ids of the SKILL.md gate table', () => {
    const skillIds = skillGateRows().map((row) => row[0].replace(/^`|`$/g, ''));

    assert.deepEqual([...skillIds].sort(), [...GATE_IDS].sort());
});

test('every Composer script the SKILL.md gate table names exists in composer.json', () => {
    const scripts = JSON.parse(readFileSync(join(REPO_ROOT, 'composer.json'), 'utf8')).scripts as Record<string, unknown>;
    const named = skillGateRows().flatMap((row) => composerScripts(row[2]));

    assert.deepEqual(
        { named: named.length > 0, missing: named.filter((name) => !(name in scripts)) },
        { named: true, missing: [] },
    );
});

test('every gate-table row that names a Composer command yields a script name', () => {
    const unnamed = skillGateRows()
        .filter((row) => row[2].includes('composer'))
        .filter((row) => composerScripts(row[2]).length === 0)
        .map((row) => row[0]);

    assert.deepEqual(unnamed, []);
});
