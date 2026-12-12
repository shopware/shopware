import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { test, type TestContext } from 'node:test';
import { fileURLToPath } from 'node:url';
import { buildItems, headPr } from './run.ts';

const RUN_TS = join(dirname(fileURLToPath(import.meta.url)), 'run.ts');
const PR_LIST_ARGS = '--state open --json number,author,headRefOid';

// The shape `gh pr list --json number,author,headRefOid` prints.
function prJson(number: number, login: string, headRefOid: string): object {
    return { author: { id: `U_${login}`, is_bot: false, login, name: login }, headRefOid, number };
}

type Repo = {
    root: string;
    dir: string;
    git: (...args: string[]) => string;
    commit: (files: Record<string, string | null>, message: string) => string;
    run: (...args: string[]) => { status: number; stdout: string; stderr: string; json: () => any };
    ghPrList: (branch: string, reply: { stdout: string }) => void;
};

// A throwaway repository with isolated git configuration, fixed identities and strictly increasing
// commit dates, plus a gh stub that answers `api user` and the pull request lookups registered with ghPrList.
function createRepo(t: TestContext): Repo {
    const root = mkdtempSync(join(tmpdir(), 'sw-base-adoption-test-'));
    t.after(() => rmSync(root, { recursive: true, force: true }));
    const dir = join(root, 'repo');
    mkdirSync(dir);
    const emptyConfig = join(root, 'gitconfig');
    writeFileSync(emptyConfig, '');
    const gh = join(root, 'gh');
    const prCases: string[] = [];
    const writeGh = (): void => writeFileSync(gh, [
        '#!/bin/sh',
        'if [ "$*" = "api user --jq .login" ]; then echo viewer-alice; exit 0; fi',
        ...prCases,
        'echo "unexpected gh call: $*" >&2',
        'exit 64',
        '',
    ].join('\n'), { mode: 0o755 });
    writeGh();
    let tick = 0;
    const env = (): NodeJS.ProcessEnv => {
        const date = `@${1767225600 + tick} +0000`;
        return {
            PATH: process.env.PATH,
            HOME: root,
            GIT_CONFIG_GLOBAL: emptyConfig,
            GIT_CONFIG_SYSTEM: emptyConfig,
            GIT_AUTHOR_NAME: 'Author',
            GIT_AUTHOR_EMAIL: 'author@example.com',
            GIT_COMMITTER_NAME: 'Author',
            GIT_COMMITTER_EMAIL: 'author@example.com',
            GIT_AUTHOR_DATE: date,
            GIT_COMMITTER_DATE: date,
            SW_BASE_ADOPTION_GH: gh,
        };
    };
    const git = (...args: string[]): string => {
        tick++;
        return execFileSync('git', args, { cwd: dir, env: env(), encoding: 'utf8' }).trim();
    };
    git('init', '-q', '-b', 'trunk');

    return {
        root,
        dir,
        git,
        commit: (files, message) => {
            for (const [path, content] of Object.entries(files)) {
                if (content === null) {
                    rmSync(join(dir, path));
                    continue;
                }
                mkdirSync(dirname(join(dir, path)), { recursive: true });
                writeFileSync(join(dir, path), content);
            }
            git('add', '-A');
            git('commit', '-q', '--allow-empty', '-m', message);

            return git('rev-parse', 'HEAD');
        },
        run: (...args) => {
            const result = spawnSync(process.execPath, [RUN_TS, ...args], { cwd: dir, env: env(), encoding: 'utf8' });
            return {
                status: result.status ?? -1,
                stdout: result.stdout,
                stderr: result.stderr,
                json: () => JSON.parse(readFileSync(result.stdout.trim(), 'utf8')),
            };
        },
        ghPrList: (branch, reply) => {
            prCases.push(`if [ "$*" = "pr list --head ${branch} ${PR_LIST_ARGS}" ]; then printf '%s\\n' '${reply.stdout}'; exit 0; fi`);
            writeGh();
        },
    };
}

// trunk: README; feat/x branches off and adds its own file; trunk then moves on.
function branchedRepo(t: TestContext): Repo & { forkPoint: string } {
    const repo = createRepo(t);
    const forkPoint = repo.commit({ 'README.md': 'readme\n', 'src/Core/A.php': 'a\n', 'src/Core/B.php': 'b\n' }, 'initial');
    repo.git('checkout', '-q', '-b', 'feat/x');
    repo.commit({ 'src/Feature/Own.php': 'own\n' }, 'branch work');
    repo.git('checkout', '-q', 'trunk');

    return Object.assign(repo, { forkPoint });
}

// --- pure functions ---

const classCases: Array<[string, string, string, Array<{ class: string; detail: string }>]> = [
    ['PHPStan configuration', 'M', 'phpstan.neon.dist', [{ class: 'gate', detail: 'phpstan' }]],
    ['PHPStan baseline included by phpstan.neon.dist', 'M', 'phpstan-baseline.php', [{ class: 'gate', detail: 'phpstan' }]],
    ['PHPStan paths file included by phpstan.neon.dist', 'M', 'phpstan-paths.php', [{ class: 'gate', detail: 'phpstan' }]],
    ['custom PHPStan rule', 'A', 'src/Core/DevOps/StaticAnalyze/PHPStan/Rules/NewRule.php', [{ class: 'gate', detail: 'phpstan' }]],
    ['other static analysis code', 'M', 'src/Core/DevOps/StaticAnalyze/Danger/Rules/Check.php', [{ class: 'gate', detail: 'unmapped' }]],
    ['Storefront administration ESLint configuration', 'M', 'src/Storefront/Resources/app/administration/eslint.config.ts', [{ class: 'gate', detail: 'eslint-storefront-admin-modules' }]],
    ['Administration ESLint rule', 'A', 'src/Administration/Resources/app/administration/eslint-rules/core-rules/new-rule.js', [{ class: 'gate', detail: 'eslint-admin' }]],
    ['public API snapshot generator', 'M', 'src/Administration/Resources/app/administration/scripts/generate-public-api/generate.ts', [{ class: 'gate', detail: 'admin-public-api' }]],
    ['shopware-modules generator', 'M', 'src/Administration/Resources/app/administration/scripts/generate-shopware-modules/index.ts', [{ class: 'gate', detail: 'admin-shopware-modules' }]],
    ['CI workflow', 'M', '.github/workflows/php.yml', [{ class: 'gate', detail: 'unmapped' }]],
    ['GitHub automation script', 'A', '.github/bin/check.php', [{ class: 'gate', detail: 'unmapped' }]],
    ['devops test', 'A', 'tests/devops/Core/Framework/DataAbstractionLayer/Command/CreateHydratorCommandTest.php', [{ class: 'gate', detail: 'devops-tests' }]],
    ['unit test outside the devops suite', 'A', 'tests/unit/Core/Content/Product/ProductHydratorTest.php', []],
    ['devops test fixture that is no test', 'M', 'tests/devops/Core/DevOps/StaticAnalyse/PHPStan/Rules/data/CoversAttributeRule/Unit/ConfiguredUnitFixture.php', []],
    ['package.json under .github/bin', 'M', '.github/bin/js/package.json', [{ class: 'dependency', detail: 'M' }]],
    ['BC checker exclusions', 'M', '.bc-exclude.php', [{ class: 'bc-convention', detail: 'M' }]],
    ['release notes', 'M', 'RELEASE_INFO-6.7.md', [{ class: 'release-note', detail: 'M' }]],
    ['upgrade notes', 'M', 'UPGRADE-6.7.md', [{ class: 'release-note', detail: 'M' }]],
    ['deleted ADR', 'D', 'adr/2020-01-01-old.md', [{ class: 'guideline', detail: 'D' }]],
    ['agent skill instructions', 'M', '.agents/skills/sw-review/SKILL.md', [{ class: 'guideline', detail: 'M' }]],
    ['added test stub', 'A', 'src/Core/Test/Stub/Framework/StaticThing.php', [{ class: 'reusable-surface', detail: 'StaticThing' }]],
    ['added index module, named by its directory', 'A', 'src/Administration/Resources/app/administration/src/core/http-client/index.ts', [{ class: 'reusable-surface', detail: 'http-client' }]],
    ['fixture file', 'A', 'src/Core/Test/_fixtures/Thing.php', []],
    ['plain fixture directory', 'A', 'src/Core/Content/Test/Flow/fixtures/CustomerAwareEvent.php', []],
    ['snapshot file', 'M', 'tests/unit/__snapshots__/phpstan.neon', []],
    ['skill test', 'A', '.agents/skills/sw-review/tests/case.test.ts', []],
    ['skill script', 'M', '.agents/skills/sw-review/scripts/classify.ts', []],
    ['PHPStan configuration under a skill test directory', 'M', '.agents/skills/sw-review/tests/phpstan.neon', []],
    ['script directory outside a skill', 'A', 'src/Core/scripts/tool.ts', []],
    ['public API directory', 'A', 'src/Core/public-api/index.ts', []],
    ['package public resources', 'A', 'src/Core/Resources/public/thing.js', []],
    ['declaration file', 'A', 'src/Administration/Resources/app/administration/src/global.d.ts', []],
    ['added migration', 'A', 'src/Core/Migration/V6_7/Migration1700000000Thing.php', []],
    ['added spec file', 'A', 'src/Administration/Resources/app/administration/src/app/thing.spec.ts', []],
    ['modified source file', 'M', 'src/Core/Framework/Thing.php', []],
    ['unclassified path', 'A', 'docs/notes.txt', []],
];

for (const [label, letter, path, expected] of classCases) {
    test(`buildItems classifies ${letter} ${path} (${label})`, () => {
        const items = buildItems([{ sha: 'c1'.padEnd(40, '0'), changes: [{ letter, path }] }]);

        assert.deepEqual(items.map((item) => ({ class: item.class, detail: item.detail })), expected);
    });
}

test('buildItems gives a path changed by two commits one item listing both commits newest first', () => {
    const newer = 'b'.repeat(40);
    const older = 'a'.repeat(40);

    const items = buildItems([
        { sha: newer, changes: [{ letter: 'M', path: 'coding-guidelines/core/x.md' }] },
        { sha: older, changes: [{ letter: 'A', path: 'coding-guidelines/core/x.md' }] },
    ]);

    assert.deepEqual(items, [{ id: 'guideline:coding-guidelines/core/x.md', class: 'guideline', path: 'coding-guidelines/core/x.md', commits: [newer, older], detail: 'M' }]);
});

test('buildItems groups the paths and commits of one gate into one item, ordered by gate id', () => {
    const newer = 'b'.repeat(40);
    const older = 'a'.repeat(40);
    const admin = 'src/Administration/Resources/app/administration';

    const items = buildItems([
        { sha: newer, changes: [{ letter: 'M', path: `${admin}/scripts/generate-public-api/z.ts` }, { letter: 'M', path: 'phpstan.neon.dist' }] },
        { sha: older, changes: [{ letter: 'A', path: `${admin}/scripts/generate-public-api/a.ts` }, { letter: 'M', path: `${admin}/scripts/generate-public-api/z.ts` }] },
    ]);

    assert.deepEqual(items, [
        { id: 'gate:admin-public-api', class: 'gate', paths: [`${admin}/scripts/generate-public-api/a.ts`, `${admin}/scripts/generate-public-api/z.ts`], commits: [newer, older], detail: 'admin-public-api' },
        { id: 'gate:phpstan', class: 'gate', paths: ['phpstan.neon.dist'], commits: [newer], detail: 'phpstan' },
    ]);
});

test('buildItems gives every unmapped gate path to one gate:unmapped item', () => {
    const sha = 'c'.repeat(40);

    const items = buildItems([{ sha, changes: [{ letter: 'M', path: '.github/workflows/php.yml' }, { letter: 'A', path: '.github/bin/check.php' }] }]);

    assert.deepEqual(items, [{ id: 'gate:unmapped', class: 'gate', paths: ['.github/bin/check.php', '.github/workflows/php.yml'], commits: [sha], detail: 'unmapped' }]);
});

test('buildItems ranks reusable-surface items by the modified files of their commit, then orders them by path', () => {
    const items = buildItems([
        { sha: 'c'.repeat(40), changes: [{ letter: 'A', path: 'src/Core/Alpha.php' }] },
        { sha: 'b'.repeat(40), changes: [{ letter: 'A', path: 'src/Core/Zeta.php' }, { letter: 'M', path: 'src/Core/One.php' }, { letter: 'M', path: 'src/Core/Two.php' }, { letter: 'D', path: 'src/Core/Gone.php' }] },
        { sha: 'a'.repeat(40), changes: [{ letter: 'A', path: 'src/Core/Beta.php' }] },
    ]);

    assert.deepEqual(items.map((item) => [item.path, item.rank]), [['src/Core/Zeta.php', 2], ['src/Core/Alpha.php', 0], ['src/Core/Beta.php', 0]]);
});

test('headPr reports the number, the author and whether the pull request head is the audited head', () => {
    const head = 'f'.repeat(40);

    assert.deepEqual(
        [headPr('feat/x', [prJson(12, 'alice', head)], head), headPr('feat/x', [prJson(12, 'alice', 'e'.repeat(40))], head)],
        [{ number: 12, author: 'alice', head_matches: true }, { number: 12, author: 'alice', head_matches: false }],
    );
});

// --- end to end ---

test('run.ts writes the pending range, the owned files, the items and the provenance of the head', (t) => {
    const repo = branchedRepo(t);
    const gate = repo.commit({ 'phpstan.neon.dist': 'rules\n' }, 'tighten phpstan');
    const helper = repo.commit({ 'src/Core/Helper.php': 'helper\n', 'src/Core/A.php': 'a uses helper\n', 'src/Core/B.php': 'b uses helper\n' }, 'add helper');
    const feat = repo.git('rev-parse', 'feat/x');
    repo.ghPrList('feat/x', { stdout: JSON.stringify([prJson(41, 'alice', feat)]) });

    const result = repo.run('--head', 'feat/x', '--base', 'trunk', '--out', join(repo.root, 'out'));

    assert.deepEqual(result.json(), {
        schema: 3,
        scope: {
            mode: 'pending',
            head: feat,
            base: helper,
            merge: null,
            range_from: repo.forkPoint,
            range_to: helper,
            commit_count: 2,
            owned_count: 1,
            head_pr: { number: 41, author: 'alice', head_matches: true },
            viewer: 'viewer-alice',
        },
        owned_files: ['src/Feature/Own.php'],
        items: [
            { id: 'gate:phpstan', class: 'gate', paths: ['phpstan.neon.dist'], commits: [gate], detail: 'phpstan' },
            { id: `reusable-surface:${helper.slice(0, 12)}:src/Core/Helper.php`, class: 'reusable-surface', path: 'src/Core/Helper.php', commits: [helper], detail: 'Helper', rank: 2 },
        ],
    });
});

test('run.ts gives pending, merge and last-merge mode the same range for the same base merge', (t) => {
    const repo = branchedRepo(t);
    const baseTip = repo.commit({ 'adr/2026-01-01-rule.md': 'rule\n' }, 'new rule');
    repo.git('checkout', '-q', 'feat/x');
    const beforeMerge = repo.git('rev-parse', 'HEAD');
    repo.git('merge', '-q', '--no-ff', '-m', 'Merge trunk', 'trunk');
    const merge = repo.git('rev-parse', 'HEAD');
    repo.ghPrList('feat/x', { stdout: '[]' });
    const out = (name: string): string => join(repo.root, name);

    const ranges = [
        repo.run('--head', beforeMerge, '--base', baseTip, '--out', out('pending')),
        repo.run('--merge', merge, '--base', 'trunk', '--out', out('merge')),
        repo.run('--head', 'feat/x', '--base', 'trunk', '--out', out('last-merge')),
    ].map((result) => result.json().scope).map((scope) => [scope.mode, scope.range_from, scope.range_to]);

    assert.deepEqual(ranges, [
        ['pending', repo.forkPoint, baseTip],
        ['merge', repo.forkPoint, baseTip],
        ['last-merge', repo.forkPoint, baseTip],
    ]);
});

test('run.ts reports a noop without a range and with an empty audit when the base has nothing new and the branch never merged it', (t) => {
    const repo = branchedRepo(t);
    repo.ghPrList('feat/x', { stdout: '[]' });

    const json = repo.run('--head', 'feat/x', '--base', 'trunk', '--out', join(repo.root, 'out')).json();

    assert.deepEqual(
        [json.scope.mode, json.scope.range_from, json.scope.range_to, json.scope.commit_count, json.scope.head_pr, json.owned_files, json.items],
        ['noop', null, null, 0, null, [], []],
    );
});

test('run.ts reports noop with no owned files for a --merge whose second parent is its merge base', (t) => {
    const repo = branchedRepo(t);
    repo.git('checkout', '-q', 'feat/x');
    const tree = repo.git('rev-parse', 'HEAD^{tree}');
    const merge = repo.git('commit-tree', tree, '-p', 'HEAD', '-p', repo.forkPoint, '-m', 'Merge the fork point');

    const json = repo.run('--merge', merge, '--base', 'trunk', '--out', join(repo.root, 'out')).json();

    assert.deepEqual([json.scope.mode, json.owned_files], ['noop', []]);
});

test('run.ts owns the files the branch and its merge commit created, not the files the merge brought from the base', (t) => {
    const repo = branchedRepo(t);
    repo.commit({ 'src/Core/FromBase.php': 'base\n' }, 'base file');
    repo.git('checkout', '-q', 'feat/x');
    repo.git('merge', '-q', '--no-ff', '--no-commit', 'trunk');
    writeFileSync(join(repo.dir, 'src/Feature/InMerge.php'), 'created in the merge\n');
    repo.git('add', 'src/Feature/InMerge.php');
    repo.git('commit', '-q', '-m', 'Merge trunk');
    repo.ghPrList('feat/x', { stdout: '[]' });

    const json = repo.run('--head', 'feat/x', '--base', 'trunk', '--out', join(repo.root, 'out')).json();

    assert.deepEqual(json.owned_files, ['src/Feature/InMerge.php', 'src/Feature/Own.php']);
});

test('run.ts starts the range at --since and drops the items of earlier commits', (t) => {
    const repo = branchedRepo(t);
    const first = repo.commit({ 'phpstan.neon.dist': 'rules\n' }, 'gate');
    repo.commit({ 'adr/2026-01-01-rule.md': 'rule\n' }, 'guideline');
    repo.ghPrList('feat/x', { stdout: '[]' });

    const json = repo.run('--head', 'feat/x', '--base', 'trunk', '--since', first, '--out', join(repo.root, 'out')).json();

    assert.deepEqual([json.scope.range_from, json.scope.commit_count, json.items.map((item: { path: string }) => item.path)], [first, 1, ['adr/2026-01-01-rule.md']]);
});

test('run.ts refuses a --since that is not an ancestor of the range end', (t) => {
    const repo = branchedRepo(t);
    repo.commit({ 'adr/2026-01-01-rule.md': 'rule\n' }, 'guideline');
    repo.ghPrList('feat/x', { stdout: '[]' });

    const result = repo.run('--head', 'feat/x', '--base', 'trunk', '--since', 'feat/x', '--out', join(repo.root, 'out'));

    assert.deepEqual([result.status, result.stderr], [1, `error: --since feat/x is not an ancestor of the range end ${repo.git('rev-parse', 'trunk')}\n`]);
});

test('run.ts refuses a merge whose second parent the base does not contain', (t) => {
    const repo = branchedRepo(t);
    repo.git('checkout', '-q', '-b', 'other', repo.forkPoint);
    repo.commit({ 'other.txt': 'other\n' }, 'other work');
    repo.git('checkout', '-q', 'feat/x');
    repo.git('merge', '-q', '--no-ff', '-m', 'Merge other', 'other');
    const merge = repo.git('rev-parse', 'HEAD');

    const result = repo.run('--merge', merge, '--base', 'trunk', '--out', join(repo.root, 'out'));

    assert.deepEqual([result.status, result.stderr], [1, `error: the second parent of merge ${merge} is not an ancestor of base trunk\n`]);
});

const usageCases: Array<[string, string[], string]> = [
    ['an unknown option', ['--base', 'trunk', '--bogus', 'x'], 'error: unknown argument --bogus'],
    ['an option without a value', ['--head'], 'error: missing value for --head'],
    ['a missing --base', ['--head', 'trunk'], 'error: missing required argument --base'],
    ['a ref with a quote', ['--base', 'trunk', '--head', "feat'x"], `error: invalid ref feat'x: a ref may contain only letters, digits, ".", "_", "/" and "-", and may not start with "-"`],
    ['a revision expression', ['--base', 'trunk', '--head', 'HEAD~1'], 'error: invalid ref HEAD~1: a ref may contain only letters, digits, ".", "_", "/" and "-", and may not start with "-"'],
];

for (const [label, args, message] of usageCases) {
    test(`run.ts exits 2 and names the problem for ${label}`, (t) => {
        const repo = createRepo(t);
        repo.commit({ 'README.md': 'readme\n' }, 'initial');

        const result = repo.run(...args);

        assert.deepEqual([result.status, result.stderr.split('\n')[0]], [2, message]);
    });
}

test('run.ts resolves --head HEAD to the checked-out branch and reports its pull request', (t) => {
    const repo = branchedRepo(t);
    repo.git('checkout', '-q', 'feat/x');
    const feat = repo.git('rev-parse', 'feat/x');
    repo.ghPrList('feat/x', { stdout: JSON.stringify([prJson(5, 'carol', feat)]) });

    const scope = repo.run('--head', 'HEAD', '--base', 'trunk', '--out', join(repo.root, 'out')).json().scope;

    assert.deepEqual([scope.head, scope.head_pr], [feat, { number: 5, author: 'carol', head_matches: true }]);
});

test('run.ts reports no pull request when HEAD is detached', (t) => {
    const repo = branchedRepo(t);
    repo.git('checkout', '-q', 'feat/x');
    repo.git('checkout', '-q', '--detach');
    const head = repo.git('rev-parse', 'HEAD');
    // A pull request exists for the branch that points at the detached head; the run must not use it.
    repo.ghPrList('feat/x', { stdout: JSON.stringify([prJson(9, 'dave', head)]) });

    const result = repo.run('--head', 'HEAD', '--base', 'trunk', '--out', join(repo.root, 'out'));

    assert.deepEqual([result.status, result.json().scope.head, result.json().scope.head_pr], [0, head, null]);
});

test('run.ts gives both paths of a rename a guideline item', (t) => {
    const repo = createRepo(t);
    repo.commit({ 'coding-guidelines/foo.md': 'rule\n' }, 'initial');
    repo.git('checkout', '-q', '-b', 'feat/x');
    repo.git('checkout', '-q', 'trunk');
    repo.commit({ 'coding-guidelines/foo.md': null, 'adr/foo.md': 'rule\n' }, 'move rule');
    repo.ghPrList('feat/x', { stdout: '[]' });

    const json = repo.run('--head', 'feat/x', '--base', 'trunk', '--out', join(repo.root, 'out')).json();

    assert.deepEqual(json.items.map((item: { class: string; path: string; detail: string }) => [item.class, item.path, item.detail]), [['guideline', 'adr/foo.md', 'R'], ['guideline', 'coding-guidelines/foo.md', 'R']]);
});

test('run.ts fails and names the pull requests when more than one open pull request has the head branch', (t) => {
    const repo = branchedRepo(t);
    const feat = repo.git('rev-parse', 'feat/x');
    repo.ghPrList('feat/x', { stdout: JSON.stringify([prJson(1, 'alice', feat), prJson(2, 'mallory', feat)]) });
    const out = join(repo.root, 'out');

    const result = repo.run('--head', 'feat/x', '--base', 'trunk', '--out', out);

    assert.deepEqual([result.status, result.stderr, existsSync(out)], [1, 'error: 2 open pull requests have the head branch feat/x: #1, #2\n', false]);
});
