import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { parse } from 'yaml';
import { COMMANDS, decide, dispatchCommand, parseCommand, type Command } from './sw-command-dispatch.ts';

type Call = { method: string; params: Record<string, unknown> };

function fakeGitHub(permission: string, calls: Call[]) {
    const record = (method: string, data: unknown) => (params: Record<string, unknown>) => {
        calls.push({ method, params });

        return Promise.resolve({ data });
    };

    return {
        rest: {
            repos: { getCollaboratorPermissionLevel: record('permission', { permission }) },
            actions: { createWorkflowDispatch: record('dispatch', null) },
            reactions: {
                createForIssueComment: record('reaction', null),
                createForPullRequestReviewComment: record('review-comment-reaction', null),
            },
        },
    };
}

function fakeCore(notices: string[]) {
    return { info: () => {}, notice: (message: string) => void notices.push(message) };
}

const COMMENT_URL = 'https://github.com/shopware/shopware/pull/42#issuecomment-7';

function commentEvent(body: string, issue: { pull_request?: unknown } = {}) {
    return {
        repo: { owner: 'shopware', repo: 'shopware' },
        eventName: 'issue_comment',
        payload: {
            issue: { number: 42, ...issue },
            comment: { id: 7, body, html_url: COMMENT_URL, user: { login: 'octocat' } },
            repository: { default_branch: 'trunk' },
        },
    };
}

function reviewCommentEvent(body: string) {
    return {
        repo: { owner: 'shopware', repo: 'shopware' },
        eventName: 'pull_request_review_comment',
        payload: {
            pull_request: { number: 42 },
            comment: { id: 9, body, html_url: COMMENT_URL, user: { login: 'octocat' } },
            repository: { default_branch: 'trunk' },
        },
    };
}

test('parseCommand accepts a known command at the start of the comment only', () => {
    assert.equal(parseCommand('/sw-triage'), 'sw-triage');
    assert.equal(parseCommand('/sw-nightly please\nmore text'), 'sw-nightly');
    assert.equal(parseCommand('/sw-triagefoo'), null);
    assert.equal(parseCommand('please /sw-triage'), null);
    assert.equal(parseCommand('/sw-review'), 'sw-review');
    assert.equal(parseCommand('/sw-bugfixer fix the failing test'), 'sw-bugfixer');
    assert.equal(parseCommand('/sw-docs-impact'), null);
    assert.equal(parseCommand('/constructor'), null);
    assert.equal(parseCommand(null), null);
});

test('decide dispatches for an author with write access where the command is accepted', () => {
    assert.deepEqual(decide({ body: '/sw-triage', isPullRequest: false, permission: 'write' }), {
        command: COMMANDS['sw-triage'],
    });
    assert.deepEqual(decide({ body: '/sw-nightly', isPullRequest: false, permission: 'admin' }), {
        command: COMMANDS['sw-nightly'],
    });
    assert.deepEqual(decide({ body: '/sw-review', isPullRequest: true, permission: 'write' }), {
        command: COMMANDS['sw-review'],
    });
    assert.deepEqual(decide({ body: '/sw-bugfixer', isPullRequest: true, isReviewComment: true, permission: 'write' }), {
        command: COMMANDS['sw-bugfixer'],
    });
});

test('decide skips the wrong kind of item, authors without write access and other comments', () => {
    for (const input of [
        { body: '/sw-triage', isPullRequest: true, permission: 'admin' },
        { body: '/sw-review', isPullRequest: false, permission: 'admin' },
        { body: '/sw-review', isPullRequest: true, permission: 'read' },
        { body: '/sw-review', isPullRequest: true, isReviewComment: true, permission: 'admin' },
        { body: '/sw-bugfixer', isPullRequest: false, permission: 'admin' },
        { body: '/sw-triage', isPullRequest: false, permission: 'read' },
        { body: '/sw-triage', isPullRequest: false, permission: 'triage' },
        { body: '/sw-triage', isPullRequest: false, permission: 'none' },
        { body: 'Thanks!', isPullRequest: false, permission: 'admin' },
    ]) {
        assert.ok('skip' in decide(input), JSON.stringify(input));
    }
});

test('dispatchCommand starts the workflow with the issue number and reacts to the comment', async () => {
    const calls: Call[] = [];
    await dispatchCommand({
        github: fakeGitHub('write', calls),
        context: commentEvent('/sw-nightly'),
        core: fakeCore([]),
    });

    assert.deepEqual(
        calls.map((call) => call.method),
        ['permission', 'dispatch', 'reaction'],
    );
    assert.deepEqual(calls[0].params.username, 'octocat');
    assert.deepEqual(calls[1].params, {
        owner: 'shopware',
        repo: 'shopware',
        workflow_id: 'sw-nightly.lock.yml',
        ref: 'trunk',
        inputs: { issue_number: '42' },
    });
    assert.equal(calls[2].params.comment_id, 7);
});

test('dispatchCommand starts the review with the pull request number', async () => {
    const calls: Call[] = [];
    await dispatchCommand({
        github: fakeGitHub('write', calls),
        context: commentEvent('/sw-review', { pull_request: {} }),
        core: fakeCore([]),
    });

    assert.deepEqual(
        calls.map((call) => call.method),
        ['permission', 'dispatch', 'reaction'],
    );
    assert.deepEqual(calls[1].params, {
        owner: 'shopware',
        repo: 'shopware',
        workflow_id: 'sw-review.lock.yml',
        ref: 'trunk',
        // without the context gh aw starts the agent with the agent config of the pull request head
        inputs: { pr_number: '42', aw_context: '{"item_type":"pull_request","item_number":42}' },
    });
    assert.equal(calls[2].params.comment_id, 7);
});

test('dispatchCommand passes the request of a checked author and the link of the comment to the bugfixer', async () => {
    const calls: Call[] = [];
    await dispatchCommand({
        github: fakeGitHub('write', calls),
        context: commentEvent('/sw-bugfixer  fix the failing test\nand the lint ', { pull_request: {} }),
        core: fakeCore([]),
    });

    assert.equal(calls[1].params.workflow_id, 'sw-bugfixer.lock.yml');
    assert.deepEqual(calls[1].params.inputs, {
        mode: 'improve-pr',
        pr_number: '42',
        // with the context gh aw checks out the branch of the pull request and takes the agent config from the base branch
        aw_context: '{"item_type":"pull_request","item_number":42,"comment_id":7}',
        instruction: 'fix the failing test\nand the lint',
        comment_url: COMMENT_URL,
    });
    assert.equal(calls[2].method, 'reaction');
});

test('dispatchCommand takes the pull request number and the reaction from a review comment event', async () => {
    const calls: Call[] = [];
    await dispatchCommand({
        github: fakeGitHub('write', calls),
        context: reviewCommentEvent('/sw-bugfixer'),
        core: fakeCore([]),
    });

    assert.deepEqual(calls[1].params.inputs, {
        mode: 'improve-pr',
        pr_number: '42',
        aw_context: '{"item_type":"pull_request","item_number":42,"comment_id":9}',
        instruction: '',
        comment_url: COMMENT_URL,
    });
    assert.equal(calls[2].method, 'review-comment-reaction');
    assert.equal(calls[2].params.comment_id, 9);
});

test('dispatchCommand dispatches nothing for an author without write access', async () => {
    const calls: Call[] = [];
    const notices: string[] = [];
    await dispatchCommand({
        github: fakeGitHub('read', calls),
        context: commentEvent('/sw-triage'),
        core: fakeCore(notices),
    });

    assert.deepEqual(
        calls.map((call) => call.method),
        ['permission'],
    );
    assert.match(notices[0], /needs write access/);
});

test('dispatchCommand makes no API call for a comment without a command', async () => {
    const calls: Call[] = [];
    await dispatchCommand({
        github: fakeGitHub('admin', calls),
        context: commentEvent('/sw-triagefoo'),
        core: fakeCore([]),
    });

    assert.deepEqual(calls, []);
});

test('dispatchCommand fails on an event without a comment', async () => {
    await assert.rejects(
        dispatchCommand({
            github: fakeGitHub('admin', []),
            context: { repo: { owner: 'shopware', repo: 'shopware' }, eventName: 'issue_comment', payload: {} },
            core: fakeCore([]),
        }),
        /no issue or pull request comment/,
    );
});

test('every command is in the job condition and starts a workflow that takes its inputs', () => {
    const workflows = new URL('../../workflows/', import.meta.url);
    const dispatcher = parse(readFileSync(new URL('sw-command-dispatch.yml', workflows), 'utf8'));

    assert.deepEqual(dispatcher.on, {
        issue_comment: { types: ['created'] },
        pull_request_review_comment: { types: ['created'] },
    });
    for (const step of dispatcher.jobs.dispatch.steps) {
        // a retried dispatch whose first attempt went through starts the agent twice
        assert.equal(step.with?.retries, undefined);
    }
    // a review comment event would otherwise check out the pull request and run its copy of the script
    assert.equal(dispatcher.jobs.dispatch.steps[0].with.ref, '${{ github.event.repository.default_branch }}');

    // the condition lists the commands per place: issue comment, pull request comment, review comment
    const condition: string = dispatcher.jobs.dispatch.if;
    const [issues, rest] = condition.split('github.event.issue.pull_request != null');
    const [pullRequests, reviewComments] = rest.split("github.event_name == 'pull_request_review_comment'");
    const listed = (group: string) => [...group.matchAll(/'\/(sw-[a-z-]+)'/g)].map((match) => match[1]).sort();
    const accepted = (filter: (command: Command) => boolean) =>
        Object.entries(COMMANDS)
            .filter(([, command]) => filter(command))
            .map(([name]) => name)
            .sort();

    assert.deepEqual(
        listed(issues),
        accepted((command) => command.on === 'issue'),
    );
    assert.deepEqual(
        listed(pullRequests),
        accepted((command) => command.on === 'pull_request'),
    );
    assert.deepEqual(
        listed(reviewComments),
        accepted((command) => command.reviewComments === true),
    );
    // a review comment on a fork pull request runs with a read-only token and cannot dispatch
    assert.ok(reviewComments.includes('github.event.pull_request.head.repo.id == github.repository_id'));

    for (const { workflow, on, input, inputs = {}, requestInput, commentInput } of Object.values(COMMANDS)) {
        const target = parse(readFileSync(new URL(workflow, workflows), 'utf8'));
        const declared = target.on.workflow_dispatch.inputs;
        for (const name of [
            input,
            ...Object.keys(inputs),
            requestInput,
            commentInput,
        ]) {
            assert.ok(name === undefined || declared[name], `${workflow}: ${name}`);
        }
        for (const [name, value] of Object.entries(inputs)) {
            // a value that is not among the options fails the dispatch with a 422
            assert.ok(declared[name].type !== 'choice' || declared[name].options.includes(value), `${workflow}: ${name}`);
        }
        // the dispatcher is the only comment listener of the workflow
        assert.equal(target.on.issue_comment, undefined, workflow);
        assert.equal(target.on.pull_request_review_comment, undefined, workflow);
        // gh aw refuses the run of the dispatcher unless its actor is an allowed bot
        const allowedBots = target.jobs.pre_activation.steps.flatMap((step: { env?: Record<string, string> }) =>
            (step.env?.GH_AW_ALLOWED_BOTS ?? '').split(','),
        );
        assert.ok(allowedBots.includes('github-actions[bot]'), workflow);

        if (on === 'pull_request') {
            // the run checks out the pull request head, so its agent config has to come from the base branch
            const steps: { name?: string; if?: string }[] = target.jobs.agent.steps;
            const checkout = steps.find((step) => step.name === 'Checkout PR branch');
            assert.match(checkout?.if ?? '', /inputs\.aw_context/, workflow);
            const restore = steps.find((step) => step.name === 'Restore agent config folders from base branch');
            assert.equal(restore?.if, "steps.checkout-pr.outcome == 'success'", workflow);
            assert.ok(
                steps.some((step) => step.name?.startsWith('Require the pull request context')),
                workflow,
            );
        }
    }
});
