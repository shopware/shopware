/**
 * Recall check: runs run.ts against real base merges of the shopware/shopware repository and asserts
 * items known to be in them. Needs the full history and an authenticated gh, so it is not part of the
 * node:test suite.
 *
 *   node .agents/skills/sw-base-adoption/tests/recall.ts <repository>
 *
 * Exits 1 when any check fails.
 */

import { execFileSync, spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

type Item = { class: string; path?: string; paths?: string[]; detail: string; rank?: number };
type Input = { scope: { mode: string; commit_count: number }; items: Item[] };

const RUN_TS = join(dirname(fileURLToPath(import.meta.url)), '..', 'scripts', 'run.ts');

const repository = process.argv[2];
if (repository === undefined || process.argv.length !== 3) {
    process.stderr.write('usage: node recall.ts <repository>\n');
    process.exit(2);
}
const out = mkdtempSync(join(tmpdir(), 'sw-base-adoption-recall-'));
let failures = 0;

// Runs run.ts in merge mode for the merge, with the base at its second parent.
function runMerge(merge: string, ...extra: string[]): Input {
    const secondParent = execFileSync('git', ['-C', repository, 'rev-parse', '--verify', `${merge}^2`], { encoding: 'utf8' }).trim();
    const started = Date.now();
    const result = spawnSync(process.execPath, [RUN_TS, '--merge', merge, '--head', merge, '--base', secondParent, '--out', join(out, [merge, ...extra].join('-')), ...extra], { cwd: repository, encoding: 'utf8' });
    if (result.status !== 0) {
        throw new Error(`run.ts failed for ${merge} ${extra.join(' ')} with exit ${result.status}: ${result.stderr}`);
    }
    process.stdout.write(`TIME ${merge} ${extra.join(' ')} ${Date.now() - started}ms\n`);

    return JSON.parse(readFileSync(result.stdout.trim(), 'utf8')) as Input;
}

function check(description: string, passed: boolean): void {
    process.stdout.write(`${passed ? 'PASS' : 'FAIL'} ${description}\n`);
    if (!passed) {
        failures++;
    }
}

try {
    const small = runMerge('739cc2fcc10');
    check('739cc2fcc10 mode is merge', small.scope.mode === 'merge');
    check('739cc2fcc10 has 3 commits', small.scope.commit_count === 3);
    check('739cc2fcc10 gate item eslint-admin for the Administration eslint.config.ts', small.items.some((item) =>
        item.class === 'gate' && item.detail === 'eslint-admin' && item.paths?.includes('src/Administration/Resources/app/administration/eslint.config.ts') === true));
    check('739cc2fcc10 dependency item for composer.json', small.items.some((item) => item.class === 'dependency' && item.path === 'composer.json'));

    const xml = runMerge('db71347e88d');
    check('db71347e88d has 189 commits', xml.scope.commit_count === 189);
    check('db71347e88d reusable-surface item XmlParser whose commit modified other files', xml.items.some((item) =>
        item.class === 'reusable-surface' && item.detail === 'XmlParser' && (item.rank ?? 0) > 0));

    const adr = runMerge('6bb4604ce31');
    check('6bb4604ce31 has 368 commits', adr.scope.commit_count === 368);
    check('6bb4604ce31 guideline item for the ADR of 2026-07-23', adr.items.some((item) =>
        item.class === 'guideline' && item.path === 'adr/2026-07-23-administration-http-client-compatibility-facade.md'));

    const wide = runMerge('739cc2fcc10', '--since', '7147377736a');
    check('739cc2fcc10 since 7147377736a has 1554 commits', wide.scope.commit_count === 1554);
    const perPath = wide.items
        .filter((item) => ['guideline', 'bc-convention', 'migration-tooling'].includes(item.class))
        .map((item) => `${item.class}\t${item.path}`);
    check('739cc2fcc10 since 7147377736a has one item per class and path for guideline, bc-convention and migration-tooling',
        perPath.length === new Set(perPath).size && new Set(perPath.map((key) => key.split('\t')[0])).size === 3);
    const gateDetails = wide.items.filter((item) => item.class === 'gate').map((item) => item.detail);
    check('739cc2fcc10 since 7147377736a has one gate item per gate id', gateDetails.length > 0 && gateDetails.length === new Set(gateDetails).size);
    process.stdout.write(`INFO items ${wide.items.length}\n`);
} finally {
    rmSync(out, { recursive: true, force: true });
}

process.exitCode = failures === 0 ? 0 : 1;
