import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadDomainConfig } from './domain-label.ts';
import {
    type LabelEvent,
    NEEDS_TRIAGE_LABEL,
    type NeedsTriageInput,
    evaluateNeedsTriage,
    isLabelledByBot,
    loadKeepNeedsTriage,
    manageNeedsTriage,
    sweepNeedsTriage,
} from './needs-triage.ts';

const openItem = (overrides: Partial<NeedsTriageInput> = {}): NeedsTriageInput => ({
    labels: [],
    isDraft: false,
    isClosed: false,
    title: 'Bug',
    ...overrides,
});

const added = (name: string) => ({ name, removed: false });
const removed = (name: string) => ({ name, removed: true });

test('a domain or service label next to needs-triage removes needs-triage', () => {
    assert.deepEqual(evaluateNeedsTriage(openItem({ labels: ['domain/framework', NEEDS_TRIAGE_LABEL] })), {
        action: 'remove',
    });
    assert.deepEqual(evaluateNeedsTriage(openItem({ labels: ['service/storefront', 'bug', NEEDS_TRIAGE_LABEL] })), {
        action: 'remove',
    });
});

test('assigning a domain label removes needs-triage from drafts and closed items too', () => {
    const labels = ['domain/framework', NEEDS_TRIAGE_LABEL];

    assert.deepEqual(evaluateNeedsTriage(openItem({ changedLabel: added('domain/framework'), labels, isDraft: true })), {
        action: 'remove',
    });
    assert.deepEqual(evaluateNeedsTriage(openItem({ changedLabel: added('domain/framework'), labels, isClosed: true })), {
        action: 'remove',
    });
});

test('an open item without a domain label gets needs-triage', () => {
    assert.deepEqual(evaluateNeedsTriage(openItem()), { action: 'add' });
    assert.deepEqual(evaluateNeedsTriage(openItem({ labels: ['bug', 'external-contribution'] })), { action: 'add' });
});

test('an item already in the right state is kept', () => {
    assert.deepEqual(evaluateNeedsTriage(openItem({ labels: ['domain/framework'] })), { action: 'keep' });
    assert.deepEqual(evaluateNeedsTriage(openItem({ labels: [NEEDS_TRIAGE_LABEL] })), { action: 'keep' });
});

test('a label that is no domain label changes nothing', () => {
    assert.deepEqual(evaluateNeedsTriage(openItem({ changedLabel: added('bug'), labels: ['bug'] })), {
        action: 'skip',
        reason: 'label bug is no domain label',
    });
});

test('removing the last domain label adds needs-triage again', () => {
    assert.deepEqual(evaluateNeedsTriage(openItem({ changedLabel: removed('domain/framework'), labels: ['bug'] })), {
        action: 'add',
    });
});

test('an added domain label that is gone again adds nothing, its removal decides', () => {
    assert.deepEqual(evaluateNeedsTriage(openItem({ changedLabel: added('domain/framework'), labels: ['bug'] })), {
        action: 'keep',
    });
});

test('removing one of two domain labels keeps the item triaged', () => {
    assert.deepEqual(evaluateNeedsTriage(openItem({ changedLabel: removed('domain/framework'), labels: ['service/sbp'] })), {
        action: 'keep',
    });
});

test('removing the last domain label from a draft adds nothing', () => {
    assert.equal(evaluateNeedsTriage(openItem({ changedLabel: removed('domain/framework'), isDraft: true })).action, 'skip');
});

const FRAMEWORK = 'domain/framework';
const keepNeedsTriage = [FRAMEWORK];
const pullRequest = (overrides: Partial<NeedsTriageInput> = {}) =>
    openItem({ isPullRequest: true, keepNeedsTriage, ...overrides });

test('a pull request a bot labelled for a keepNeedsTriage domain gets needs-triage', () => {
    assert.deepEqual(evaluateNeedsTriage(pullRequest({ labels: [FRAMEWORK], labelledByBot: true })), { action: 'add' });
    assert.deepEqual(evaluateNeedsTriage(pullRequest({ labels: [FRAMEWORK, 'domain/checkout'], labelledByBot: true })), {
        action: 'add',
    });
});

test('a pull request of a keepNeedsTriage domain keeps needs-triage until someone removes it', () => {
    assert.deepEqual(evaluateNeedsTriage(pullRequest({ labels: [FRAMEWORK, NEEDS_TRIAGE_LABEL] })), { action: 'keep' });
    assert.deepEqual(
        evaluateNeedsTriage(
            pullRequest({ changedLabel: removed('domain/checkout'), labels: [FRAMEWORK, NEEDS_TRIAGE_LABEL] }),
        ),
        { action: 'keep' },
    );
});

test('a keepNeedsTriage label set by hand, or after needs-triage was removed, adds nothing', () => {
    assert.deepEqual(evaluateNeedsTriage(pullRequest({ labels: [FRAMEWORK] })), { action: 'keep' });
});

test('a domain label assigned by hand removes needs-triage, also for a keepNeedsTriage domain', () => {
    assert.deepEqual(
        evaluateNeedsTriage(pullRequest({ changedLabel: added(FRAMEWORK), labels: [FRAMEWORK, NEEDS_TRIAGE_LABEL] })),
        { action: 'remove' },
    );
});

test('other domains and issues lose needs-triage as before', () => {
    assert.deepEqual(evaluateNeedsTriage(pullRequest({ labels: ['domain/checkout', NEEDS_TRIAGE_LABEL] })), {
        action: 'remove',
    });
    assert.deepEqual(evaluateNeedsTriage(openItem({ keepNeedsTriage, labels: [FRAMEWORK, NEEDS_TRIAGE_LABEL] })), {
        action: 'remove',
    });
});

test('a bot-labelled draft is not triaged', () => {
    assert.equal(
        evaluateNeedsTriage(pullRequest({ labels: [FRAMEWORK], labelledByBot: true, isDraft: true })).action,
        'skip',
    );
});

const bot = { type: 'Bot' };
const person = { type: 'User' };
const event = (name: string, label: string, actor: { type: string }): LabelEvent => ({
    event: name,
    label: { name: label },
    actor,
});

test('the latest assignment of a keepNeedsTriage label decides who labelled the pull request', () => {
    assert.equal(isLabelledByBot([event('labeled', FRAMEWORK, bot)], keepNeedsTriage), true);
    assert.equal(isLabelledByBot([event('labeled', FRAMEWORK, person)], keepNeedsTriage), false);
    assert.equal(
        isLabelledByBot(
            [event('labeled', FRAMEWORK, bot), event('unlabeled', FRAMEWORK, person), event('labeled', FRAMEWORK, person)],
            keepNeedsTriage,
        ),
        false,
    );
    assert.equal(isLabelledByBot([event('labeled', 'domain/checkout', bot)], keepNeedsTriage), false);
});

test('needs-triage removed by hand counts as triaged, removed by a bot does not', () => {
    const labelled = event('labeled', FRAMEWORK, bot);

    assert.equal(isLabelledByBot([labelled, event('unlabeled', NEEDS_TRIAGE_LABEL, person)], keepNeedsTriage), false);
    assert.equal(isLabelledByBot([labelled, event('unlabeled', NEEDS_TRIAGE_LABEL, bot)], keepNeedsTriage), true);
});

test('domains.json lists keepNeedsTriage labels from its catalogue', () => {
    const keep = loadKeepNeedsTriage();

    assert.deepEqual(keep, [FRAMEWORK]);
    assert.ok(keep.every((label) => loadDomainConfig().labels.includes(label)));
});

test('drafts, closed items and test plans are not triaged', () => {
    assert.equal(evaluateNeedsTriage(openItem({ isDraft: true })).action, 'skip');
    assert.equal(evaluateNeedsTriage(openItem({ isClosed: true })).action, 'skip');
    assert.equal(evaluateNeedsTriage(openItem({ title: '[Test Plan] 6.7.17.0' })).action, 'skip');
});

type Item = { number: number; state: string; title: string; draft?: boolean };

function toolkitFor(
    action: string,
    labels: string[],
    payload: { issue?: Item; pull_request?: Item; label?: { name: string } },
    removeError?: unknown,
    events: LabelEvent[] = [],
) {
    const calls: string[] = [];
    const github = {
        async paginate() {
            calls.push('list events');

            return events;
        },
        rest: {
            issues: {
                async listLabelsOnIssue() {
                    return { data: labels.map((name) => ({ name })) };
                },
                async listEvents() {
                    return { data: events };
                },
                async addLabels(options: { issue_number: number; labels: string[] }) {
                    calls.push(`add ${options.labels.join(',')} to #${options.issue_number}`);
                },
                async removeLabel(options: { issue_number: number; name: string }) {
                    calls.push(`remove ${options.name} from #${options.issue_number}`);
                    if (removeError !== undefined) {
                        throw removeError;
                    }
                },
            },
        },
    };
    const context = { repo: { owner: 'shopware', repo: 'shopware' }, payload: { action, ...payload } };

    return { toolkit: { github, core: { info() {} }, context, keepNeedsTriage }, calls };
}

test('assigning a domain label to a pull request removes needs-triage', async () => {
    const { toolkit, calls } = toolkitFor('labeled', ['domain/framework', NEEDS_TRIAGE_LABEL], {
        pull_request: { number: 22233, state: 'open', title: 'feat: something', draft: false },
        label: { name: 'domain/framework' },
    });

    assert.deepEqual(await manageNeedsTriage(toolkit), { action: 'remove' });
    assert.deepEqual(calls, ['remove needs-triage from #22233']);
});

test('an opened issue without a domain label gets needs-triage', async () => {
    const { toolkit, calls } = toolkitFor('opened', ['bug'], { issue: { number: 7, state: 'open', title: 'Bug' } });

    assert.deepEqual(await manageNeedsTriage(toolkit), { action: 'add' });
    assert.deepEqual(calls, ['add needs-triage to #7']);
});

test('removing the last domain label from an issue adds needs-triage', async () => {
    const { toolkit, calls } = toolkitFor('unlabeled', ['bug'], {
        issue: { number: 7, state: 'open', title: 'Bug' },
        label: { name: 'domain/framework' },
    });

    assert.deepEqual(await manageNeedsTriage(toolkit), { action: 'add' });
    assert.deepEqual(calls, ['add needs-triage to #7']);
});

test('a skipped event touches no label', async () => {
    const { toolkit, calls } = toolkitFor('labeled', ['bug'], {
        issue: { number: 7, state: 'open', title: 'Bug' },
        label: { name: 'bug' },
    });

    assert.equal((await manageNeedsTriage(toolkit)).action, 'skip');
    assert.deepEqual(calls, []);
});

test('a label already removed by a concurrent run counts as removed', async () => {
    const { toolkit } = toolkitFor(
        'labeled',
        ['domain/framework', 'service/sbp', NEEDS_TRIAGE_LABEL],
        { issue: { number: 7, state: 'open', title: 'Bug' }, label: { name: 'service/sbp' } },
        Object.assign(new Error('Label does not exist'), { status: 404 }),
    );

    assert.deepEqual(await manageNeedsTriage(toolkit), { action: 'remove' });
});

test('any other failure to remove the label fails the run', async () => {
    const { toolkit } = toolkitFor(
        'labeled',
        ['domain/framework', NEEDS_TRIAGE_LABEL],
        { issue: { number: 7, state: 'open', title: 'Bug' }, label: { name: 'domain/framework' } },
        Object.assign(new Error('Server Error'), { status: 500 }),
    );

    await assert.rejects(manageNeedsTriage(toolkit), /Server Error/);
});

test('an opened pull request a bot labelled for a keepNeedsTriage domain gets needs-triage', async () => {
    const { toolkit, calls } = toolkitFor(
        'opened',
        [FRAMEWORK],
        { pull_request: { number: 23937, state: 'open', title: 'ci: label', draft: false } },
        undefined,
        [event('labeled', FRAMEWORK, bot)],
    );

    assert.deepEqual(await manageNeedsTriage(toolkit), { action: 'add' });
    assert.deepEqual(calls, ['list events', 'add needs-triage to #23937']);
});

test('an opened pull request labelled by hand for a keepNeedsTriage domain stays triaged', async () => {
    const { toolkit, calls } = toolkitFor(
        'opened',
        [FRAMEWORK],
        { pull_request: { number: 23937, state: 'open', title: 'ci: label', draft: false } },
        undefined,
        [event('labeled', FRAMEWORK, person)],
    );

    assert.deepEqual(await manageNeedsTriage(toolkit), { action: 'keep' });
    assert.deepEqual(calls, ['list events']);
});

test('a label event reads no events', async () => {
    const { toolkit, calls } = toolkitFor('labeled', [FRAMEWORK, NEEDS_TRIAGE_LABEL], {
        pull_request: { number: 23937, state: 'open', title: 'ci: label', draft: false },
        label: { name: FRAMEWORK },
    });

    assert.deepEqual(await manageNeedsTriage(toolkit), { action: 'remove' });
    assert.deepEqual(calls, ['remove needs-triage from #23937']);
});

type Node = { number: number; title: string; isDraft?: boolean; labels: string[] };

function sweepToolkit(pages: Record<'issues' | 'pullRequests', Node[][]>) {
    const calls: string[] = [];
    const github = {
        async graphql(query: string, variables: Record<string, unknown>) {
            const connection = query.includes('pullRequests(') ? 'pullRequests' : 'issues';
            const index = variables.cursor === null ? 0 : Number(variables.cursor);
            const nodes = pages[connection][index] ?? [];
            const hasNextPage = index + 1 < pages[connection].length;

            return {
                repository: {
                    items: {
                        pageInfo: { hasNextPage, endCursor: hasNextPage ? String(index + 1) : null },
                        nodes: nodes.map((node) => ({ ...node, labels: { nodes: node.labels.map((name) => ({ name })) } })),
                    },
                },
            };
        },
        rest: {
            issues: {
                async listLabelsOnIssue() {
                    return { data: [] };
                },
                async listEvents() {
                    return { data: [] };
                },
                async addLabels(options: { issue_number: number; labels: string[] }) {
                    calls.push(`add ${options.labels.join(',')} to #${options.issue_number}`);
                },
                async removeLabel(options: { issue_number: number; name: string }) {
                    calls.push(`remove ${options.name} from #${options.issue_number}`);
                },
            },
        },
    };

    return {
        toolkit: {
            github,
            core: { info() {} },
            context: { repo: { owner: 'shopware', repo: 'shopware' } },
            keepNeedsTriage,
        },
        calls,
    };
}

test('the nightly sweep applies the rule to every page of open issues and pull requests', async () => {
    const { toolkit, calls } = sweepToolkit({
        issues: [
            [{ number: 1, title: 'Bug', labels: [FRAMEWORK, NEEDS_TRIAGE_LABEL] }],
            [{ number: 2, title: 'Bug', labels: [] }],
        ],
        pullRequests: [
            [
                { number: 10, title: 'fix: a', isDraft: false, labels: [FRAMEWORK, NEEDS_TRIAGE_LABEL] },
                { number: 11, title: 'fix: b', isDraft: false, labels: ['domain/checkout', NEEDS_TRIAGE_LABEL] },
                { number: 12, title: 'fix: c', isDraft: false, labels: [FRAMEWORK] },
                { number: 13, title: 'fix: d', isDraft: true, labels: [] },
            ],
        ],
    });

    assert.deepEqual(await sweepNeedsTriage(toolkit), { added: [2], removed: [1, 11] });
    assert.deepEqual(calls, ['remove needs-triage from #1', 'add needs-triage to #2', 'remove needs-triage from #11']);
});

test('a sweep that finds no open item fails', async () => {
    const { toolkit } = sweepToolkit({ issues: [], pullRequests: [] });

    await assert.rejects(sweepNeedsTriage(toolkit), /found no open issue or pull request/);
});

test('a dry run of the sweep reports the changes without touching a label', async () => {
    const { toolkit, calls } = sweepToolkit({
        issues: [
            [
                { number: 1, title: 'Bug', labels: ['domain/checkout', NEEDS_TRIAGE_LABEL] },
                { number: 2, title: 'Bug', labels: [] },
            ],
        ],
        pullRequests: [],
    });

    assert.deepEqual(await sweepNeedsTriage({ ...toolkit, dryRun: true }), { added: [2], removed: [1] });
    assert.deepEqual(calls, []);
});
