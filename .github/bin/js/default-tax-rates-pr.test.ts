import assert from 'node:assert/strict';
import { existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { isDeepStrictEqual } from 'node:util';
import { dirname, join } from 'node:path';
import { afterEach, beforeEach, describe, test } from 'node:test';
import {
    BRANCH,
    DATASET,
    isGeneratedFile,
    MIGRATION_DIRECTORY,
    prepare,
    publish,
    type Context,
    type PullRequest,
    type Runner,
    TEST_DIRECTORY,
} from './default-tax-rates-pr.ts';

const TRUNK_SHA = 'a'.repeat(40);
const BRANCH_SHA = 'b'.repeat(40);
const PUSHED_SHA = 'c'.repeat(40);
const REMOTE_SHA = 'd'.repeat(40);
const URL = 'https://github.com/shopware/shopware/pull/1';

const SHIPPED = `${MIGRATION_DIRECTORY}/Migration1600000000DefaultTaxRates.php`;
const OTHER = `${MIGRATION_DIRECTORY}/Migration1600000001UpdateDefaultTaxRules.php`;
const MIGRATION = `${MIGRATION_DIRECTORY}/Migration1700000001DefaultTaxRates.php`;
const MIGRATION_TEST = `${TEST_DIRECTORY}/Migration1700000001DefaultTaxRatesTest.php`;

type Tree = Record<string, string>;

type Scenario = {
    /** the checkout, trunk at the time of the run */
    trunk: Tree;
    branch?: Tree;
    pullRequests?: Partial<PullRequest>[];
    remoteSha?: string;
    view?: Partial<{ state: string; isCrossRepository: boolean; headRefOid: string }>;
    /** the first views still show the head from before the publication */
    laggingViews?: number;
    /** HEAD of the worktree if nothing is committed */
    worktreeHead?: string;
};

const TRUNK: Tree = { [DATASET]: '{"DE":19}', [SHIPPED]: 'shipped', [OTHER]: 'other' };

const inScope = (path: string, scopes: readonly string[]): boolean =>
    scopes.some((scope) => path === scope || path.startsWith(`${scope}/`));

const subcommand = (args: readonly string[]): string[] => {
    const rest = [...args];
    while (rest[0] === '-c') {
        rest.splice(0, 2);
    }

    return rest;
};

let checkout: string;
let temp: string;

beforeEach(() => {
    checkout = mkdtempSync(join(tmpdir(), 'tax-pr-checkout-'));
    temp = mkdtempSync(join(tmpdir(), 'tax-pr-temp-'));
});

afterEach(() => {
    rmSync(checkout, { recursive: true, force: true });
    rmSync(temp, { recursive: true, force: true });
});

const put = (root: string, tree: Tree): void => {
    for (const [path, content] of Object.entries(tree)) {
        mkdirSync(dirname(join(root, path)), { recursive: true });
        writeFileSync(join(root, path), content);
    }
};

const filesUnder = (root: string, scopes: readonly string[]): Tree => {
    const result: Tree = {};
    const walk = (directory: string): void => {
        if (!existsSync(join(root, directory))) {
            return;
        }
        for (const entry of readdirSync(join(root, directory), { withFileTypes: true })) {
            const path = directory === '' ? entry.name : `${directory}/${entry.name}`;
            if (entry.isDirectory()) {
                walk(path);
            } else if (inScope(path, scopes)) {
                result[path] = readFileSync(join(root, path), 'utf8');
            }
        }
    };
    walk('');

    return result;
};

/** git and gh over in-memory trees: trunk, the branch and what the worktree and the working tree hold on disk. */
function createRunner(scenario: Scenario) {
    const calls: string[] = [];
    const pullRequests = (scenario.pullRequests ?? []).map((pullRequest, index) => ({
        number: index + 1,
        url: URL,
        isCrossRepository: false,
        headRefOid: BRANCH_SHA,
        ...pullRequest,
    }));
    const trees: Record<string, Tree> = { [TRUNK_SHA]: scenario.trunk, [BRANCH_SHA]: scenario.branch ?? {} };
    const refs: Record<string, string> = {
        HEAD: TRUNK_SHA,
        [`refs/remotes/origin/${BRANCH}`]: BRANCH_SHA,
    };
    const baseOfWorktree: { sha?: string } = {};
    const state = { pushed: false, pushArgs: [] as string[], pushEnv: {} as Record<string, string>, views: 0 };
    let committed = false;

    const treeOf = (ref: string): Tree => trees[refs[ref] ?? ref] ?? {};

    const runner: Runner = (command, args, options = {}) => {
        calls.push(`${command} ${args.join(' ')}`);
        const [name, ...rest] = subcommand(args);

        if (command === 'gh') {
            if (name === 'pr' && rest[0] === 'list') {
                return JSON.stringify(pullRequests);
            }
            if (name === 'pr' && rest[0] === 'create') {
                return `${URL}\n`;
            }
            if (name === 'pr' && rest[0] === 'view') {
                state.views++;

                return JSON.stringify({
                    state: 'OPEN',
                    isCrossRepository: false,
                    headRefOid: state.pushed && state.views > (scenario.laggingViews ?? 0) ? PUSHED_SHA : BRANCH_SHA,
                    ...scenario.view,
                });
            }
            throw new Error(`unexpected gh ${args.join(' ')}`);
        }

        switch (name) {
            case 'ls-remote':
                return scenario.remoteSha === undefined ? '' : `${scenario.remoteSha}\trefs/heads/${BRANCH}\n`;
            case 'fetch':
                return '';
            case 'rev-parse':
                if (rest[0] === 'HEAD' && options.cwd !== checkout) {
                    return `${committed ? PUSHED_SHA : (scenario.worktreeHead ?? PUSHED_SHA)}\n`;
                }

                return `${refs[rest[0]]}\n`;
            case 'show': {
                const [ref, path] = rest[0].split(/:(.*)/s);

                return treeOf(ref)[path] ?? assert.fail(`no ${rest[0]}`);
            }
            case 'ls-tree': {
                const separator = rest.indexOf('--');

                return Object.keys(treeOf(rest[separator - 1]))
                    .filter((path) => inScope(path, rest.slice(separator + 1)))
                    .map((path) => `${path}\n`)
                    .join('');
            }
            case 'diff': {
                const separator = rest.indexOf('--');
                const scopes = rest.slice(separator + 1);
                if (rest.includes('--cached')) {
                    const staged = [DATASET, MIGRATION_DIRECTORY, TEST_DIRECTORY];
                    const base = trees[baseOfWorktree.sha ?? ''] ?? {};
                    const inBase = Object.fromEntries(Object.entries(base).filter(([path]) => inScope(path, staged)));
                    if (!isDeepStrictEqual(filesUnder(options.cwd ?? '', staged), inBase)) {
                        throw new Error('exit status 1');
                    }

                    return '';
                }

                const onTrunk = treeOf(rest[separator - 1]);
                const working = filesUnder(checkout, scopes);

                return Object.keys(onTrunk)
                    .filter((path) => inScope(path, scopes) && working[path] !== onTrunk[path])
                    .map((path) => `${path}\n`)
                    .join('');
            }
            case 'ls-files': {
                const scopes = rest.slice(rest.indexOf('--') + 1);

                return Object.keys(filesUnder(checkout, scopes))
                    .filter((path) => !(path in scenario.trunk))
                    .map((path) => `${path}\n`)
                    .join('');
            }
            case 'worktree': {
                const [
                    ,
                    ,
                    path,
                    sha,
                ] = rest;
                if (rest[0] === 'remove') {
                    return '';
                }
                baseOfWorktree.sha = sha;
                put(path, trees[sha]);

                return '';
            }
            case 'commit':
                committed = true;

                return '';
            case 'add':
                return '';
            case 'push':
                state.pushed = true;
                state.pushArgs = rest;
                state.pushEnv = options.env ?? {};

                return '';
            default:
                throw new Error(`unexpected git ${args.join(' ')}`);
        }
    };

    return { runner, calls, state };
}

function setUp(scenario: Scenario) {
    put(checkout, scenario.trunk);
    const fake = createRunner(scenario);
    const summary: string[] = [];
    const logged: string[] = [];
    const sleeps: number[] = [];
    const context: Context = {
        run: fake.runner,
        cwd: checkout,
        tempDirectory: temp,
        token: 'secret-token',
        appendSummary: (markdown) => summary.push(markdown),
        log: (message) => logged.push(message),
        sleep: (milliseconds) => sleeps.push(milliseconds),
    };
    writeFileSync(join(temp, 'sync.log'), 'sync output\n');
    writeFileSync(join(temp, 'migration.log'), 'migration output\n');

    return { ...fake, context, summary, logged, sleeps };
}

const working = (path: string): string => readFileSync(join(checkout, path), 'utf8');

describe('isGeneratedFile', () => {
    test('matches only the generated migrations and their tests', () => {
        assert.ok(isGeneratedFile(MIGRATION));
        assert.ok(isGeneratedFile(MIGRATION_TEST));
        assert.ok(!isGeneratedFile(OTHER));
        assert.ok(!isGeneratedFile(`${MIGRATION_DIRECTORY}/Migration1700000001DefaultTaxRatesTest.php`));
        assert.ok(!isGeneratedFile(DATASET));
    });
});

describe('prepare', () => {
    test('without an open pull request nothing is overlaid and the remote sha is kept for the lease', () => {
        const { context, calls } = setUp({ trunk: TRUNK, remoteSha: REMOTE_SHA });

        prepare(context);

        assert.equal(working(DATASET), '{"DE":19}');
        assert.ok(!calls.some((call) => call.startsWith('git fetch')));
        assert.deepEqual(JSON.parse(readFileSync(join(temp, 'default-tax-rates-pr.json'), 'utf8')), {
            pullRequest: null,
            remoteSha: REMOTE_SHA,
        });
    });

    test('one pull request overlays the dataset and only the generated files the branch added', () => {
        const branch: Tree = {
            ...TRUNK,
            [DATASET]: '{"DE":20}',
            [SHIPPED]: 'changed on the branch',
            [MIGRATION]: 'branch migration',
            [MIGRATION_TEST]: 'branch test',
            [`${MIGRATION_DIRECTORY}/Migration1700000002UpdateDefaultTaxRules.php`]: 'not generated',
            [`${TEST_DIRECTORY}/SomethingElseTest.php`]: 'not generated',
        };
        const { context, calls } = setUp({ trunk: TRUNK, branch, pullRequests: [{}], remoteSha: BRANCH_SHA });

        prepare(context);

        assert.equal(working(DATASET), '{"DE":20}');
        assert.equal(working(MIGRATION), 'branch migration');
        assert.equal(working(MIGRATION_TEST), 'branch test');
        assert.equal(working(SHIPPED), 'shipped');
        assert.ok(!existsSync(join(checkout, `${MIGRATION_DIRECTORY}/Migration1700000002UpdateDefaultTaxRules.php`)));
        assert.ok(!existsSync(join(checkout, `${TEST_DIRECTORY}/SomethingElseTest.php`)));
        assert.ok(
            calls.includes(`git fetch --no-tags --depth=1 origin +refs/heads/${BRANCH}:refs/remotes/origin/${BRANCH}`),
        );
        assert.deepEqual(JSON.parse(readFileSync(join(temp, 'default-tax-rates-pr.json'), 'utf8')), {
            pullRequest: { number: 1, url: URL, sha: BRANCH_SHA },
            remoteSha: BRANCH_SHA,
        });
    });

    test('a pull request from a fork is ignored', () => {
        const { context, calls } = setUp({
            trunk: TRUNK,
            branch: { ...TRUNK, [MIGRATION]: 'fork' },
            pullRequests: [{ isCrossRepository: true }],
        });

        prepare(context);

        assert.ok(!existsSync(join(checkout, MIGRATION)));
        assert.ok(!calls.some((call) => call.startsWith('git fetch')));
    });

    test('a pull request from a fork next to one of this repository leaves the own one', () => {
        const { context } = setUp({
            trunk: TRUNK,
            branch: { ...TRUNK, [MIGRATION]: 'own' },
            pullRequests: [{ isCrossRepository: true, number: 7 }, { number: 8 }],
        });

        prepare(context);

        assert.equal(working(MIGRATION), 'own');
        assert.equal(JSON.parse(readFileSync(join(temp, 'default-tax-rates-pr.json'), 'utf8')).pullRequest.number, 8);
    });

    test('two pull requests of this repository fail', () => {
        const { context } = setUp({ trunk: TRUNK, pullRequests: [{ number: 1 }, { number: 2 }] });

        assert.throws(() => prepare(context), /more than one open pull request/);
    });
});

describe('publish', () => {
    const prepared = (scenario: Scenario) => {
        const environment = setUp(scenario);
        prepare(environment.context);

        return environment;
    };

    test('a tree equal to trunk pushes nothing', () => {
        const { context, calls, summary } = prepared({ trunk: TRUNK });

        publish(context);

        assert.ok(
            !calls.some((call) => call.includes('push') || call.includes('worktree') || call.startsWith('gh pr create')),
        );
        assert.match(summary.join('\n'), /Trunk is current, nothing was pushed\./);
        assert.match(summary.join('\n'), /sync output/);
        assert.match(summary.join('\n'), /migration output/);
    });

    test('a tree equal to trunk names an open pull request as possibly obsolete', () => {
        const { context, summary, calls } = prepared({ trunk: TRUNK, branch: TRUNK, pullRequests: [{}] });

        publish(context);

        assert.ok(!calls.some((call) => call.includes('push')));
        assert.match(summary.join('\n'), new RegExp(`${URL} may be obsolete`));
    });

    test('a file only trunk has is no difference', () => {
        const { context, calls } = prepared({ trunk: TRUNK });
        rmSync(join(checkout, SHIPPED));

        publish(context);

        assert.ok(!calls.some((call) => call.includes('push')));
    });

    test('a difference with an open pull request pushes plainly onto its branch', () => {
        const { context, calls, state, summary } = prepared({
            trunk: TRUNK,
            branch: { ...TRUNK, [MIGRATION]: 'branch migration', [MIGRATION_TEST]: 'branch test' },
            pullRequests: [{}],
            remoteSha: BRANCH_SHA,
        });
        writeFileSync(join(checkout, DATASET), '{"DE":21}');

        publish(context);

        assert.ok(calls.includes(`git worktree add --detach ${join(temp, 'pr-worktree')} ${BRANCH_SHA}`));
        assert.ok(calls.some((call) => call.includes('commit --message chore(checkout): update default tax rates')));
        assert.deepEqual(state.pushArgs, ['origin', `HEAD:refs/heads/${BRANCH}`]);
        assert.ok(!calls.some((call) => call.startsWith('gh pr create')));
        assert.ok(calls.includes(`gh pr view ${URL} --json state,isCrossRepository,headRefOid`));
        assert.match(summary.join('\n'), new RegExp(`Pushed a commit\\. Pull request: ${URL}`));
        assert.equal(readFileSync(join(temp, 'pr-worktree', DATASET), 'utf8'), '{"DE":21}');
    });

    test('branch-only generated files absent from the working tree are deleted, files of trunk stay', () => {
        const { context } = prepared({
            trunk: TRUNK,
            branch: { ...TRUNK, [MIGRATION]: 'stale', [MIGRATION_TEST]: 'stale' },
            pullRequests: [{}],
        });
        // regeneration replaced the branch files and the checkout lost a file trunk has meanwhile
        rmSync(join(checkout, MIGRATION));
        rmSync(join(checkout, MIGRATION_TEST));
        rmSync(join(checkout, SHIPPED));
        writeFileSync(join(checkout, DATASET), '{"DE":21}');

        publish(context);

        const worktree = join(temp, 'pr-worktree');
        assert.ok(!existsSync(join(worktree, MIGRATION)));
        assert.ok(!existsSync(join(worktree, MIGRATION_TEST)));
        assert.ok(existsSync(join(worktree, SHIPPED)));
        assert.ok(existsSync(join(worktree, OTHER)));
    });

    test('a difference without a pull request resets the branch under a lease and opens one', () => {
        const { context, calls, state, summary } = prepared({ trunk: TRUNK, remoteSha: REMOTE_SHA });
        put(checkout, { [MIGRATION]: 'new migration', [MIGRATION_TEST]: 'new test' });
        writeFileSync(join(checkout, DATASET), '{"DE":20}');

        publish(context);

        assert.ok(calls.includes(`git worktree add --detach ${join(temp, 'pr-worktree')} ${TRUNK_SHA}`));
        assert.deepEqual(state.pushArgs, [
            `--force-with-lease=${BRANCH}:${REMOTE_SHA}`,
            'origin',
            `HEAD:refs/heads/${BRANCH}`,
        ]);
        assert.ok(
            calls.some((call) =>
                call.startsWith(
                    'gh pr create --base trunk --head automation/default-tax-rates --title chore(checkout): update default tax rates',
                ),
            ),
        );
        assert.ok(calls.some((call) => call.endsWith('--label domain/checkout')));
        assert.equal(readFileSync(join(temp, 'pr-worktree', MIGRATION), 'utf8'), 'new migration');
        assert.match(summary.join('\n'), new RegExp(`Pushed a commit\\. Pull request: ${URL}`));
    });

    test('a lease on an absent branch expects it to be absent', () => {
        const { context, state } = prepared({ trunk: TRUNK });
        writeFileSync(join(checkout, DATASET), '{"DE":20}');

        publish(context);

        assert.ok(state.pushArgs.includes(`--force-with-lease=${BRANCH}:`));
    });

    test('the token is masked and sent as the only Authorization header', () => {
        const { context, calls, logged, state } = prepared({ trunk: TRUNK });
        writeFileSync(join(checkout, DATASET), '{"DE":20}');

        publish(context);

        const auth = Buffer.from('x-access-token:secret-token').toString('base64');
        assert.ok(logged.includes(`::add-mask::${auth}`));
        const push = calls.find((call) => call.includes(' push '));
        assert.ok(push?.startsWith(`${'git'} ${'push'} --force-with-lease=`));
        assert.ok(!push?.includes('Authorization'));
        assert.ok(!calls.some((call) => call.includes(auth) || call.includes('secret-token')));
        assert.deepEqual(state.pushEnv, {
            GIT_CONFIG_COUNT: '2',
            GIT_CONFIG_KEY_0: 'http.https://github.com/.extraheader',
            GIT_CONFIG_VALUE_0: '',
            GIT_CONFIG_KEY_1: 'http.https://github.com/.extraheader',
            GIT_CONFIG_VALUE_1: `Authorization: basic ${auth}`,
        });
    });

    for (const [name, view, message] of [
        ['a closed pull request', { state: 'CLOSED' }, /state is CLOSED/],
        ['a pull request from another repository', { isCrossRepository: true }, /another repository/],
        ['a head that is not the pushed commit', { headRefOid: 'e'.repeat(40) }, /head is e+/],
    ] as const) {
        test(`verification fails for ${name}`, () => {
            const { context, summary } = prepared({ trunk: TRUNK, remoteSha: REMOTE_SHA, view });
            writeFileSync(join(checkout, DATASET), '{"DE":20}');

            assert.throws(() => publish(context), message);
            assert.ok(!summary.join('\n').includes('Pushed a commit'));
        });
    }

    test('a failing push fails and opens no pull request', () => {
        const { context, calls } = prepared({ trunk: TRUNK, remoteSha: REMOTE_SHA });
        writeFileSync(join(checkout, DATASET), '{"DE":20}');
        const run = context.run;
        context.run = (command, args, options) => {
            if (args.includes('push')) {
                throw new Error('stale info');
            }

            return run(command, args, options);
        };

        assert.throws(() => publish(context), /stale info/);
        assert.ok(!calls.some((call) => call.startsWith('gh pr create')));
    });

    test('a branch that already carries the changes is verified against its own sha without a new commit', () => {
        const { context, calls, summary } = prepared({
            trunk: TRUNK,
            branch: { ...TRUNK, [DATASET]: '{"DE":21}' },
            pullRequests: [{}],
            worktreeHead: BRANCH_SHA,
        });
        writeFileSync(join(checkout, DATASET), '{"DE":21}');

        publish(context);

        assert.ok(!calls.some((call) => call.includes(' push ') || call.includes(' commit ')));
        assert.match(summary.join('\n'), /No commit pushed, the branch already carries these changes/);
    });

    test('a changed tree without a pull request and nothing to commit fails', () => {
        const { context, calls } = prepared({ trunk: TRUNK, worktreeHead: TRUNK_SHA });
        writeFileSync(join(checkout, DATASET), '{"DE":20}');
        const run = context.run;
        // the worktree already equals what would be committed
        context.run = (command, args, options) => (args.includes('--cached') ? '' : run(command, args, options));

        assert.throws(() => publish(context), /nothing to push and no open pull request/);
        assert.ok(!calls.some((call) => call.startsWith('gh pr create')));
    });

    test('a head that lags behind the publication is polled until it catches up', () => {
        const { context, sleeps } = prepared({ trunk: TRUNK, remoteSha: REMOTE_SHA, laggingViews: 3 });
        writeFileSync(join(checkout, DATASET), '{"DE":20}');

        publish(context);

        assert.deepEqual(sleeps, [3000, 3000, 3000]);
    });

    test('a head that never catches up fails after ten attempts', () => {
        const { context, sleeps, state } = prepared({ trunk: TRUNK, remoteSha: REMOTE_SHA, laggingViews: 99 });
        writeFileSync(join(checkout, DATASET), '{"DE":20}');

        assert.throws(() => publish(context), /head is b+, the branch is at c+, after 10 attempts/);
        assert.equal(state.views, 10);
        assert.equal(sleeps.length, 9);
    });

    test('a closed pull request is not polled', () => {
        const { context, sleeps } = prepared({ trunk: TRUNK, remoteSha: REMOTE_SHA, view: { state: 'CLOSED' } });
        writeFileSync(join(checkout, DATASET), '{"DE":20}');

        assert.throws(() => publish(context), /CLOSED/);
        assert.deepEqual(sleeps, []);
    });

    test('the worktree is removed, also when publishing fails', () => {
        const { context, calls } = prepared({ trunk: TRUNK, remoteSha: REMOTE_SHA, view: { state: 'CLOSED' } });
        writeFileSync(join(checkout, DATASET), '{"DE":20}');

        assert.throws(() => publish(context));
        assert.ok(calls.includes(`git worktree remove --force ${join(temp, 'pr-worktree')}`));
    });
});
