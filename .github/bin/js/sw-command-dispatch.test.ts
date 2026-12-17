import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { parse } from 'yaml';
import { COMMANDS, decide, dispatchCommand, parseCommand } from './sw-command-dispatch.ts';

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
            reactions: { createForIssueComment: record('reaction', null) },
        },
    };
}

function fakeCore(notices: string[]) {
    return { info: () => {}, notice: (message: string) => void notices.push(message) };
}

function commentEvent(body: string, issue: { pull_request?: unknown } = {}) {
    return {
        repo: { owner: 'shopware', repo: 'shopware' },
        payload: {
            issue: { number: 42, ...issue },
            comment: { id: 7, body, user: { login: 'octocat' } },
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
    assert.equal(parseCommand('/sw-bugfixer'), null);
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
});

test('decide skips the wrong kind of item, authors without write access and other comments', () => {
    for (const input of [
        { body: '/sw-triage', isPullRequest: true, permission: 'admin' },
        { body: '/sw-review', isPullRequest: false, permission: 'admin' },
        { body: '/sw-review', isPullRequest: true, permission: 'read' },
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
            context: { repo: { owner: 'shopware', repo: 'shopware' }, payload: {} },
            core: fakeCore([]),
        }),
        /no issue comment/,
    );
});

test('every command is in the job condition and starts a workflow that takes its number input', () => {
    const workflows = new URL('../../workflows/', import.meta.url);
    const dispatcher = parse(readFileSync(new URL('sw-command-dispatch.yml', workflows), 'utf8'));

    assert.deepEqual(dispatcher.on, { issue_comment: { types: ['created'] } });
    for (const step of dispatcher.jobs.dispatch.steps) {
        // a retried dispatch whose first attempt went through starts the agent twice
        assert.equal(step.with?.retries, undefined);
    }

    // the condition has one group per kind of item, each listing its commands
    const [issueGroup, pullRequestGroup] = dispatcher.jobs.dispatch.if.split('pull_request != null');
    assert.ok(pullRequestGroup, 'the job condition has a pull request group');

    for (const [command, { workflow, on, input }] of Object.entries(COMMANDS)) {
        const group = on === 'issue' ? issueGroup : pullRequestGroup;
        const otherGroup = on === 'issue' ? pullRequestGroup : issueGroup;
        assert.ok(group.includes(`'/${command}'`), command);
        assert.ok(!otherGroup.includes(`'/${command}'`), command);

        const target = parse(readFileSync(new URL(workflow, workflows), 'utf8'));
        assert.ok(target.on.workflow_dispatch.inputs[input], workflow);
        // the dispatcher is the only comment listener of the workflow
        assert.equal(target.on.issue_comment, undefined, workflow);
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
                steps.some((step) => step.name === 'Require the pull request context for a dispatched review'),
                workflow,
            );
        }
    }
});
