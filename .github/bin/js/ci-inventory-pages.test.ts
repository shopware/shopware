import assert from 'node:assert/strict';
import { test } from 'node:test';
import { parseCompositeAction, parseWorkflow, type Inventory } from './ci-inventory.ts';
import {
    classifyHistory,
    extractDiagrams,
    findNoteGaps,
    pageTitle,
    renderActionsPage,
    renderActors,
    renderConfluencePage,
    splitConfluencePage,
    renderAuditPage,
    renderJobGraph,
    renderJobsPage,
    renderMoments,
    renderOverviewPage,
    renderShortcuts,
    renderWorkflowsPage,
    styleDiagram,
    type Notes,
    type RunHistory,
} from './ci-inventory-pages.ts';

const inventory = (): Inventory => ({
    workflows: [
        parseWorkflow(
            'nightly.yml',
            "on:\n  schedule:\n    - cron: '0 2 * * *'\njobs:\n  php:\n    uses: ./.github/workflows/php.yml\n",
        ),
        parseWorkflow(
            'php.yml',
            'name: PHP checks\non:\n  pull_request:\n  merge_group:\n  workflow_call:\njobs:\n  lint:\n    name: PHP lint\n    runs-on: ubuntu-24.04\n    steps:\n      - uses: actions/checkout@abc123\n      - run: node .github/bin/js/php-lint-inputs.ts\n  php-check:\n    needs: [lint]\n    runs-on: ubuntu-24.04\n',
        ),
        parseWorkflow('php-major.yml', 'on: pull_request\njobs:\n  lint:\n    runs-on: ubuntu-24.04\n'),
        parseWorkflow('sync.yml', 'on:\n  push:\n    branches: [trunk]\njobs:\n  sync:\n    runs-on: ubuntu-24.04\n'),
        parseWorkflow(
            'stale.yml',
            "on:\n  schedule:\n    - cron: '0 5 * * 1'\njobs:\n  stale:\n    runs-on: ubuntu-24.04\n",
        ),
    ],
    actions: [],
});

const run = (file: string, lastRun: string | null, state = 'active'): RunHistory => ({
    file,
    state,
    runs: lastRun === null ? 0 : 12,
    lastRun,
    event: 'schedule',
    conclusion: 'success',
});

const notes = (overrides: Partial<Notes> = {}): Notes => ({
    target: 'trunk',
    title: 'shopware/shopware, trunk',
    commit: 'abc1234',
    date: '2026-12-18',
    staleAfterDays: 90,
    groups: [
        'Tests',
        'Housekeeping',
    ],
    workflows: {
        'nightly.yml': { group: 'Tests', purpose: 'Runs everything once a night.' },
        'php.yml': { group: 'Tests', purpose: 'PHP checks.' },
        'php-major.yml': { group: 'Tests', purpose: 'PHP checks for the next major.' },
        'sync.yml': { group: 'Housekeeping', purpose: 'Pushes the branch to the mirror.' },
        'stale.yml': { group: 'Housekeeping', purpose: 'Closes stale issues.' },
    },
    jobs: {
        'nightly.yml#php': 'Calls the PHP checks.',
        'php.yml#lint': 'Lints the PHP code.',
        'php.yml#php-check': 'Gate for the PHP checks.',
        'sync.yml#sync': 'Pushes the branch.',
        'stale.yml#stale': 'Closes stale issues.',
    },
    sharedJobs: { lint: 'Lints the code.' },
    requiredChecks: { 'php.yml': 'php-check' },
    labelOptIn: ['php-major.yml'],
    history: [],
    ...overrides,
});

test('findNoteGaps reports nothing when every workflow, job and action from outside is described', () => {
    const described = notes({ externalActions: { 'actions/checkout': 'Checks out the repository.' } });

    assert.deepEqual(findNoteGaps(inventory(), described), {
        undescribedWorkflows: [],
        undescribedJobs: [],
        undescribedActions: [],
        unknownNotes: [],
    });
});

test('findNoteGaps reports what the notes miss and what they describe without a file', () => {
    const gaps = findNoteGaps(
        inventory(),
        notes({
            workflows: {
                'php.yml': { group: 'Tests', purpose: 'PHP checks.' },
                'gone.yml': { group: 'Tests', purpose: '' },
            },
            jobs: { 'php.yml#php-check': 'Gate.', 'php.yml#removed': 'No longer there.' },
            sharedJobs: { lint: 'Lints the code.' },
        }),
    );

    assert.deepEqual(gaps.undescribedWorkflows, [
        'nightly.yml',
        'php-major.yml',
        'sync.yml',
        'stale.yml',
    ]);
    assert.deepEqual(gaps.undescribedJobs, [
        'nightly.yml#php',
        'sync.yml#sync',
        'stale.yml#stale',
    ]);
    assert.deepEqual(gaps.unknownNotes, [
        'gone.yml',
        'php.yml#removed',
    ]);
});

test('classifyHistory sorts the registered workflows by whether their file is present and when they last ran', () => {
    const classes = classifyHistory(
        inventory(),
        notes({
            history: [
                run('nightly.yml', '2026-12-18'),
                run('sync.yml', '2026-09-19'),
                run('stale.yml', '2026-09-18'),
                run('php-major.yml', '2026-12-01', 'disabled_manually'),
                run('old-probe.yml', '2026-01-10'),
                run('check-title.yml', '2026-12-17'),
            ],
        }),
    );

    assert.deepEqual(
        classes.disabled.map((entry) => entry.file),
        ['php-major.yml'],
    );
    // 2026-09-19 is exactly 90 days before the inventory date, 2026-09-18 is 91.
    assert.deepEqual(
        classes.stalled.map((entry) => entry.file),
        ['stale.yml'],
    );
    assert.deepEqual(
        classes.leftovers.map((entry) => entry.file),
        ['old-probe.yml'],
    );
    assert.deepEqual(
        classes.elsewhere.map((entry) => entry.file),
        ['check-title.yml'],
    );
});

test('classifyHistory does not call a workflow stalled when it never ran directly but another workflow calls it', () => {
    const classes = classifyHistory(
        inventory(),
        notes({
            history: [
                run('php.yml', null),
                run('stale.yml', null),
            ],
        }),
    );

    assert.deepEqual(
        classes.stalled.map((entry) => entry.file),
        ['stale.yml'],
    );
});

test('renderMoments keeps a scheduled pipeline out of the pull request diagram', () => {
    const lines = renderMoments(inventory(), notes());
    const section = (title: string): string[] => {
        const start = lines.indexOf(`### ${title}`);
        const length = lines.slice(start + 1).findIndex((line) => line.startsWith('### '));

        return lines.slice(start, length === -1 ? undefined : start + 1 + length);
    };

    assert.deepEqual(section('On a pull request'), [
        '### On a pull request',
        '',
        '```mermaid',
        'flowchart LR',
        '    On_a_pull_request_event(["Pull request opened or updated"])',
        '    subgraph On_a_pull_request_Tests["Tests"]',
        '        direction TB',
        '        On_a_pull_request_php_yml["php<br>required: php-check"]',
        '        On_a_pull_request_php_major_yml["php-major<br>on label"]',
        '    end',
        '    On_a_pull_request_event --> On_a_pull_request_Tests',
        '```',
        '',
    ]);
    assert.deepEqual(section('Scheduled pipelines'), [
        '### Scheduled pipelines',
        '',
        'Scheduled, not tied to any pull request.',
        '',
        '```mermaid',
        'flowchart LR',
        '    Scheduled_pipelines_nightly_yml_event(["schedule"]) --> Scheduled_pipelines_nightly_yml["nightly"]',
        '    Scheduled_pipelines_nightly_yml --> Scheduled_pipelines_nightly_yml_php_yml["php"]',
        '```',
        '',
    ]);
    assert.ok(section('On a push').includes('        On_a_push_sync_yml["sync<br>trunk"]'));
    assert.ok(section('Other scheduled work').includes('        Other_scheduled_work_stale_yml["stale"]'));
    assert.equal(lines.includes('### Other pipelines'), false);
});

test('renderWorkflowsPage names the jobs of a workflow without describing them', () => {
    const page = renderWorkflowsPage(inventory(), notes({ history: [run('php.yml', '2026-12-18')] }));

    assert.ok(page.startsWith('# Workflows (shopware/trunk)\n'));
    assert.ok(page.includes('5 workflows, by group.'));
    assert.ok(
        page.includes(
            [
                '### PHP checks (`php.yml`)',
                '',
                'PHP checks.',
                '',
                '- Triggers: merge_group, pull_request, workflow_call',
                '- Required check: `php-check`',
                '- Last run: 2026-12-18 (schedule, success)',
                '- Jobs: `lint`, `php-check`',
            ].join('\n'),
        ),
    );
    assert.ok(page.includes('- Push branches: `trunk`\n- Last run: not registered'));
    assert.equal(page.includes('Lints the PHP code.'), false);
});

test('renderWorkflowsPage says so when the purpose of a workflow is not established', () => {
    const page = renderWorkflowsPage(inventory(), notes({ workflows: {} }));

    assert.ok(page.includes('## Purpose not established\n\n### nightly.yml (`nightly.yml`)\n\nPurpose not established.'));
});

test('renderJobsPage lists a job name once in the index, with every workflow that has it', () => {
    const page = renderJobsPage(inventory(), notes());

    assert.ok(page.includes('6 jobs in 5 workflows.'));
    assert.ok(page.includes('| `lint` | `php.yml`<br>`php-major.yml` |'));
    assert.equal(page.split('| `lint` |').length, 2);
});

test('renderJobsPage describes every job once, preferring its own description over the shared one', () => {
    const page = renderJobsPage(inventory(), notes());

    assert.ok(
        page.includes(
            [
                '#### PHP lint (lint)',
                '',
                'Lints the PHP code.',
                '',
                '- Runs on: ubuntu-24.04',
                '- Scripts: `.github/bin/js/php-lint-inputs.ts`',
                '- Actions: `actions/checkout`',
            ].join('\n'),
        ),
    );
    assert.ok(page.includes('#### lint\n\nLints the code.\n\n- Runs on: ubuntu-24.04'));
    assert.ok(page.includes('#### php\n\nCalls the PHP checks.\n\n- Calls: `./.github/workflows/php.yml`'));
    assert.ok(page.includes('#### php-check\n\nGate for the PHP checks.\n\n- Runs on: ubuntu-24.04\n- Needs: `lint`'));
});

test('renderJobsPage says so when the purpose of a job is not established', () => {
    const page = renderJobsPage(inventory(), notes({ jobs: {}, sharedJobs: {} }));

    assert.ok(page.includes('#### sync\n\nPurpose not established.'));
});

test('renderJobsPage draws the decision of a job that has a flow, and lists those jobs after the index', () => {
    const page = renderJobsPage(
        inventory(),
        notes({ flows: { 'stale.yml#stale': ['open{Open for 60 days?} -- yes --> close[Close it]'] } }),
    );

    assert.ok(page.includes('## Jobs that take a decision'));
    assert.ok(page.includes('- `stale` in `stale.yml`'));
    assert.ok(
        page.includes(
            [
                '- Runs on: ubuntu-24.04',
                '',
                '```mermaid',
                'flowchart TD',
                '    open{Open for 60 days?} -- yes --> close[Close it]',
                '```',
            ].join('\n'),
        ),
    );
});

test('renderJobsPage draws nothing for jobs without a flow', () => {
    const page = renderJobsPage(inventory(), notes());

    assert.equal(page.includes('mermaid'), false);
    assert.equal(page.includes('## Jobs that take a decision'), false);
});

test('findNoteGaps reports a flow for a job that does not exist', () => {
    const gaps = findNoteGaps(inventory(), notes({ flows: { 'stale.yml#gone': [] } }));

    assert.deepEqual(gaps.unknownNotes, ['stale.yml#gone']);
});

const withActions = (): Inventory => ({
    workflows: [
        parseWorkflow(
            'php.yml',
            'on: pull_request\njobs:\n  unit:\n    runs-on: ubuntu-24.04\n    steps:\n      - uses: actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1\n      - uses: ./.github/actions/setup\n  lint:\n    runs-on: ubuntu-24.04\n    steps:\n      - uses: actions/checkout@9c091bb0000000000000000000000000000000aa\n      - uses: shopware/octo-sts-action@main\n  downstream:\n    uses: shopware/github-actions/.github/workflows/build.yml@main\n',
        ),
    ],
    actions: [
        parseCompositeAction(
            '.github/actions/setup',
            'name: Setup\ndescription: Installs PHP.\nruns:\n  using: composite\n  steps:\n    - uses: shivammathur/setup-php@v2\n    - run: node .github/bin/js/php-extensions.ts\n',
        ),
        parseCompositeAction('.github/actions/unused', 'name: Unused\nruns:\n  using: composite\n  steps: []\n'),
    ],
});

test('renderActionsPage lists each composite action with the jobs that use it', () => {
    const page = renderActionsPage(withActions(), notes());

    assert.ok(page.includes('2 composite actions in the repository, 4 actions and reusable workflows from outside.'));
    assert.ok(
        page.includes(
            [
                '### Setup (`.github/actions/setup`)',
                '',
                'Installs PHP.',
                '',
                '- Used by: `php.yml#unit`',
                '- Uses: `shivammathur/setup-php`',
                '- Scripts: `.github/bin/js/php-extensions.ts`',
            ].join('\n'),
        ),
    );
    assert.ok(
        page.includes(
            '### Unused (`.github/actions/unused`)\n\nPurpose not established.\n\n- Used by: nothing in this checkout',
        ),
    );
});

test('renderActionsPage describes every action from outside, with the own ones apart from the third parties', () => {
    const page = renderActionsPage(
        {
            ...withActions(),
            versions: {
                'actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1': 'v7.0.1',
                'actions/checkout@9c091bb0000000000000000000000000000000aa': 'main',
            },
        },
        notes({ externalActions: { 'actions/checkout': 'Checks out the repository.' } }),
    );
    const own = page.slice(page.indexOf('### From shopware'), page.indexOf('### From third parties'));
    const foreign = page.slice(page.indexOf('### From third parties'), page.indexOf('### Not pinned to a commit'));

    assert.ok(
        own.includes('| `shopware/octo-sts-action` | Purpose not established. | `main`, not pinned | `php.yml#lint` |'),
    );
    assert.equal(own.includes('actions/checkout'), false);
    assert.ok(
        foreign.includes(
            '| `actions/checkout` | Checks out the repository. | `9c091bb` (1)<br>`v7.0.1` (1) | `php.yml#lint`<br>`php.yml#unit` |',
        ),
    );
});

test('renderActionsPage counts the users of an action used in many places', () => {
    const jobs = [
        'a',
        'b',
        'c',
        'd',
    ]
        .map((id) => `  ${id}:\n    steps:\n      - uses: actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1\n`)
        .join('');
    const page = renderActionsPage(
        { workflows: [parseWorkflow('php.yml', `on: push\njobs:\n${jobs}`)], actions: [] },
        notes(),
    );

    assert.ok(page.includes('| `3d3c42e` | 4 jobs in 1 workflow |'));
});

test('renderActionsPage draws the decision of a composite action that has one', () => {
    const page = renderActionsPage(
        withActions(),
        notes({ actionFlows: { '.github/actions/setup': ['start([Called]) --> php{Is PHP installed?}'] } }),
    );

    assert.ok(
        page.includes(
            '- Scripts: `.github/bin/js/php-extensions.ts`\n\n```mermaid\nflowchart TD\n    start([Called]) --> php{Is PHP installed?}\n```\n',
        ),
    );
});

test('renderActionsPage singles out the actions not pinned to a commit and those used at several versions', () => {
    const page = renderActionsPage(withActions(), notes());
    const notPinned = page.slice(page.indexOf('### Not pinned to a commit'), page.indexOf('### Used at several versions'));
    const several = page.slice(page.indexOf('### Used at several versions'));

    assert.ok(notPinned.includes('- `shopware/octo-sts-action` at `main`'));
    assert.ok(notPinned.includes('- `shivammathur/setup-php` at `v2`'));
    assert.equal(notPinned.includes('actions/checkout'), false);
    assert.ok(several.includes('- `actions/checkout`: `3d3c42e` in 1 place, `9c091bb` in 1 place'));
    assert.equal(several.includes('octo-sts'), false);
});

test('findNoteGaps reports the actions from outside without a description, and notes for actions that are gone', () => {
    const gaps = findNoteGaps(
        withActions(),
        notes({
            externalActions: { 'actions/checkout': 'Checks out the repository.', 'gone/action': 'Gone.' },
            actionFlows: { '.github/actions/gone': [] },
        }),
    );

    assert.deepEqual(gaps.undescribedActions, [
        'shivammathur/setup-php',
        'shopware/github-actions/.github/workflows/build.yml',
        'shopware/octo-sts-action',
    ]);
    assert.ok(gaps.unknownNotes.includes('gone/action'));
    assert.ok(gaps.unknownNotes.includes('.github/actions/gone'));
});

test('renderActionsPage reads the tag or the digest of a container image as its version', () => {
    const withImages: Inventory = {
        workflows: [
            parseWorkflow(
                'danger.yml',
                [
                    'on: pull_request',
                    'jobs:',
                    '  danger:',
                    '    steps:',
                    '      - uses: docker://ghcr.io/acme/danger:latest',
                    '      - uses: docker://registry.example:5000/acme/lint',
                    `      - uses: docker://ghcr.io/acme/scan@sha256:${'a'.repeat(64)}`,
                    `      - uses: docker://ghcr.io/acme/build@sha256:${'b'.repeat(64)}`,
                    '      - uses: docker://ghcr.io/acme/build:main',
                    '',
                ].join('\n'),
            ),
        ],
        actions: [],
    };
    const page = renderActionsPage(withImages, notes());
    const notPinned = page.slice(page.indexOf('### Not pinned to a commit'), page.indexOf('### Used at several versions'));

    assert.ok(page.includes('| `docker://ghcr.io/acme/danger` | Purpose not established. | `latest`, not pinned |'));
    assert.ok(notPinned.includes('- `docker://ghcr.io/acme/danger` at `latest`'));
    assert.ok(notPinned.includes('- `docker://registry.example:5000/acme/lint` at `latest`'));
    assert.ok(page.includes('| `docker://ghcr.io/acme/scan` | Purpose not established. | `sha256:aaaaaaa` |'));
    assert.equal(notPinned.includes('acme/scan'), false);
    assert.ok(notPinned.includes('- `docker://ghcr.io/acme/build` at `main`\n'));
});

test('renderActionsPage says none when every action is pinned to one commit', () => {
    const inventoryWithPins: Inventory = {
        workflows: [
            parseWorkflow(
                'php.yml',
                'on: push\njobs:\n  unit:\n    steps:\n      - uses: actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1\n',
            ),
        ],
        actions: [],
    };
    const page = renderActionsPage(inventoryWithPins, notes());

    assert.ok(page.includes('### Not pinned to a commit\n\nA branch or tag can move'));
    assert.ok(page.includes('this repository.\n\nNone.\n\n### Used at several versions\n\nNone.'));
});

test('renderOverviewPage says at the top which major the branch is heading to', () => {
    const page = renderOverviewPage(inventory(), notes({ headingTo: '6.8' }));

    assert.ok(page.includes('on 2026-12-18.\n\nThis branch is heading to the major 6.8.\n\n## At a glance'));
    assert.equal(renderOverviewPage(inventory(), notes()).includes('heading to'), false);
});

test('renderConfluencePage escapes a tab and a carriage return for the JSON string the body is sent in', () => {
    const html = renderConfluencePage('# T\n\nA\tB\rC\n', [], 'contentId-7');

    assert.ok(html.includes('A&#9;B&#13;C'));
});

test('renderOverviewPage leaves the workflows to their own page', () => {
    const page = renderOverviewPage(inventory(), notes());

    assert.ok(page.startsWith('# Overview (shopware/trunk)\n'));
    assert.ok(page.includes('- 5 workflow files, 6 jobs, 0 composite actions.'));
    assert.ok(page.includes('| `php-check` | `php.yml` |'));
    assert.equal(page.includes('- Triggers:'), false);
});

test('renderOverviewPage leaves the audit results to their own page and points to its sub-pages', () => {
    const page = renderOverviewPage(
        inventory(),
        notes({ findings: [{ title: 'Stale jobs only log.', detail: 'Both run with a hardcoded dry run.' }] }),
    );

    assert.equal(page.includes('Stale jobs only log.'), false);
    assert.ok(page.includes('Sub-pages:\n\n- Actions: '));
    assert.ok(page.includes('on the audit results page of this target, under "CI pipeline audit".'));
    assert.ok(page.includes('\n- Jobs: every job'));
    assert.ok(page.includes('\n- Workflows: every workflow by group'));
    assert.equal(page.includes('.md'), false);
});

test('renderAuditPage gives each result a section with where it is, why it matters and what to do', () => {
    const page = renderAuditPage(
        notes({
            findings: [
                {
                    title: 'Stale jobs only log.',
                    detail: 'Both run with a hardcoded dry run.',
                    where: ['labeler.yml#mark-stale', 'labeler.yml#close-stale'],
                    impact: 'Stale issues pile up.',
                    action: 'Switch the dry run off, or remove the jobs.',
                },
                { title: 'A workflow never ran', detail: 'It is disabled in the settings.' },
            ],
        }),
    );

    assert.ok(page.startsWith('# Audit results (shopware/trunk)\n'));
    assert.ok(
        page.includes(
            [
                '## Stale jobs only log',
                '',
                'Both run with a hardcoded dry run.',
                '',
                '- Where: `labeler.yml#mark-stale`, `labeler.yml#close-stale`',
                '- Why it matters: Stale issues pile up.',
                '- Suggested action: Switch the dry run off, or remove the jobs.',
                '',
                '## A workflow never ran',
                '',
                'It is disabled in the settings.',
                '',
            ].join('\n'),
        ),
    );
});

test('renderAuditPage says so when the audit turned up nothing', () => {
    assert.ok(renderAuditPage(notes()).includes('The audit turned up nothing to act on.'));
});

test('renderAuditPage states the scope of a reduced audit before the results', () => {
    const page = renderAuditPage(notes({ auditScope: 'This audit is reduced: the branch is retired next.' }));

    assert.ok(
        page.includes(
            'on 2026-12-18.\n\nThis audit is reduced: the branch is retired next.\n\nThe audit turned up nothing to act on.',
        ),
    );
});

const withDownstream = (): Inventory => ({
    workflows: [
        parseWorkflow(
            'nightly.yml',
            "on:\n  schedule:\n    - cron: '0 2 * * *'\njobs:\n  downstream:\n    uses: ./.github/workflows/downstream.yml\n",
        ),
        parseWorkflow(
            'downstream.yml',
            'on:\n  pull_request:\n  workflow_call:\njobs:\n  commercial:\n    runs-on: ubuntu-24.04\n    steps:\n      - uses: shopware/github-actions/downstream@main\n        with:\n          repo: shopware/SwagCommercial\n          workflow: Downstream\n',
        ),
    ],
    actions: [],
});

test('renderMoments leaves the downstream diagram to its own section', () => {
    assert.equal(renderMoments(withDownstream(), notes()).includes('### Downstream'), false);
});

test('renderActors escapes the text of a workflow file in a diagram label', () => {
    const inventory = withDownstream();
    inventory.workflows
        .flatMap((workflow) => workflow.jobs)
        .flatMap((job) => job.dispatches)
        .forEach((dispatch) => {
            dispatch.repository = 'acme/"x"] --> y<b>`\nend';
        });

    const label = renderActors(inventory, notes()).find((line) => line.includes('starts and waits'));

    assert.ok(label?.endsWith('[["acme/#quot;x#quot;] --#gt; y#lt;b#gt;#96; end"]]'));
});

test('renderActors draws who starts the pipeline and what it reaches, without naming a workflow', () => {
    const lines = renderActors(withDownstream(), notes({ requiredChecks: { 'downstream.yml': 'downstream-check' } }));

    assert.deepEqual(lines.slice(lines.indexOf('```mermaid')), [
        '```mermaid',
        'flowchart LR',
        '    Actors_Pull_request(["Pull request"]) -- "1 workflow" --> Actors_pipeline',
        '    Actors_Schedule(["Schedule"]) -- "1 workflow" --> Actors_pipeline',
        '    Actors_pipeline["CI pipeline<br>2 workflows"]',
        '    Actors_pipeline --> Actors_checks["1 required checks<br>decide the merge"]',
        '    Actors_pipeline -. "starts and waits" .-> Actors_shopware_SwagCommercial[["shopware/SwagCommercial"]]',
        '```',
        '',
    ]);
});

const dispatchedHere = (): Inventory => ({
    workflows: [
        parseWorkflow('downstream.yml', 'on: workflow_dispatch\njobs:\n  unit:\n    uses: ./.github/workflows/unit.yml\n'),
        parseWorkflow('unit.yml', 'on:\n  pull_request:\n  workflow_call:\njobs:\n  phpunit:\n    runs-on: ubuntu-24.04\n'),
    ],
    actions: [],
});

const dispatchedBy = {
    'downstream.yml': ['shopware/shopware: downstream.yml#rufus', 'shopware/shopware: nightly.yml#rufus'],
};

test('renderActors draws the repository that starts workflows here, counting each workflow once', () => {
    const lines = renderActors(dispatchedHere(), notes({ dispatchedBy }));

    assert.ok(
        lines.includes(
            '    Actors_from_shopware_shopware[["shopware/shopware"]] -. "starts 1 workflow" .-> Actors_pipeline',
        ),
    );
});

test('renderMoments draws a workflow another repository starts with the jobs that start it and the workflows it calls', () => {
    const lines = renderMoments(dispatchedHere(), notes({ dispatchedBy }));

    assert.deepEqual(lines.slice(lines.indexOf('### Started by another repository') + 5, -1), [
        '```mermaid',
        'flowchart LR',
        '    Dispatched_downstream_yml["downstream"]',
        '    Dispatched_from_shopware_shopware__downstream_yml_rufus[["shopware/shopware<br>downstream.yml#rufus"]] -.-> Dispatched_downstream_yml',
        '    Dispatched_from_shopware_shopware__nightly_yml_rufus[["shopware/shopware<br>nightly.yml#rufus"]] -.-> Dispatched_downstream_yml',
        '    Dispatched_downstream_yml --> Dispatched_downstream_yml_unit_yml["unit"]',
        '```',
    ]);
    assert.equal(lines.includes('### Other pipelines'), false);
});

test('renderMoments has no section for another repository when none starts a workflow here', () => {
    assert.equal(renderMoments(dispatchedHere(), notes()).includes('### Started by another repository'), false);
});

test('findNoteGaps reports a workflow another repository is said to start that no longer exists', () => {
    const gaps = findNoteGaps(dispatchedHere(), notes({ dispatchedBy: { 'gone.yml': ['shopware/shopware: a.yml#b'] } }));

    assert.ok(gaps.unknownNotes.includes('gone.yml'));
});

test('renderOverviewPage follows workflow calls at every depth and stops at a cycle', () => {
    const calling = (file: string, trigger: string, callee: string) =>
        parseWorkflow(file, `on:\n${trigger}\njobs:\n  next:\n    uses: ./.github/workflows/${callee}\n`);
    const page = renderOverviewPage(
        {
            workflows: [
                calling('nightly.yml', "  schedule:\n    - cron: '0 2 * * *'", 'a.yml'),
                calling('a.yml', '  workflow_call:', 'b.yml'),
                calling('b.yml', '  workflow_call:', 'c.yml'),
                calling('c.yml', '  workflow_call:', 'a.yml'),
            ],
            actions: [],
        },
        notes(),
    );
    const root = 'Scheduled_pipelines_nightly_yml';

    assert.ok(page.includes(`    ${root} --> ${root}_a_yml["a"]\n`));
    assert.ok(page.includes(`    ${root}_a_yml_b_yml --> ${root}_a_yml_b_yml_c_yml["c"]\n`));
    assert.ok(page.includes(`    ${root}_a_yml_b_yml_c_yml --> ${root}_a_yml_b_yml_c_yml_a_yml["a"]\n`));
    assert.equal(page.includes(`${root}_a_yml_b_yml_c_yml_a_yml -->`), false);
});

test('renderOverviewPage says so when nothing runs on a schedule', () => {
    assert.ok(
        renderOverviewPage(dispatchedHere(), notes()).includes(
            '## Schedules\n\nNone: nothing in this repository runs on a schedule.\n',
        ),
    );
});

test('renderActors draws nothing when nothing starts a workflow', () => {
    assert.deepEqual(renderActors({ workflows: [], actions: [] }, notes()), []);
});

test('renderJobsPage names the downstream workflow a job starts', () => {
    const page = renderJobsPage(withDownstream(), notes());

    assert.ok(page.includes('- Starts downstream: `Downstream` in `shopware/SwagCommercial`'));
});

test('renderOverviewPage draws the dependency on downstream before the required checks, with the required check it feeds', () => {
    const page = renderOverviewPage(
        withDownstream(),
        notes({ requiredChecks: { 'downstream.yml': 'downstream-check' }, findings: [{ title: 'A.', detail: 'B.' }] }),
    );
    const section = page.slice(page.indexOf('## Depends on downstream'), page.indexOf('## Required checks'));

    assert.ok(section.includes('it starts workflows in `shopware/SwagCommercial` and waits for their result.'));
    assert.ok(section.includes('    Downstream_downstream_yml["downstream<br>pull_request<br>required: downstream-check"]'));
    assert.ok(section.includes('    Downstream_caller_nightly_yml["nightly"] --> Downstream_downstream_yml'));
    assert.ok(
        section.includes(
            '    Downstream_downstream_yml -.-> Downstream_shopware_SwagCommercial_Downstream[["shopware/SwagCommercial<br>Downstream"]]',
        ),
    );
    assert.equal(section.includes('| Repository |'), false);
    assert.ok(page.indexOf('## Who starts what') < page.indexOf('## Depends on downstream'));
});

test('renderOverviewPage names no required check a downstream workflow does not feed, and has no section without downstream', () => {
    assert.ok(
        renderOverviewPage(withDownstream(), notes()).includes(
            '    Downstream_downstream_yml["downstream<br>pull_request"]',
        ),
    );
    assert.equal(renderOverviewPage(inventory(), notes()).includes('## Depends on downstream'), false);
});

test('extractDiagrams returns the diagrams of a page in order, without their fences', () => {
    const page = [
        '# Page',
        '',
        '```mermaid',
        'flowchart LR',
        '    a --> b',
        '```',
        '',
        '```mermaid',
        'flowchart TD',
        '```',
        '',
    ];

    assert.deepEqual(extractDiagrams(page.join('\n')), ['flowchart LR\n    a --> b', 'flowchart TD']);
    assert.deepEqual(extractDiagrams('# Page without diagram'), []);
});

test('styleDiagram draws every decision as a coloured hexagon and leaves the other boxes alone', () => {
    const diagram = [
        'flowchart TD',
        '    start(["Merged"]) --> label{"Label?"}',
        '    label -- no --> none["Nothing"]',
        '    label -- yes --> issue{"Issue?"}',
    ];

    assert.equal(
        styleDiagram(diagram.join('\n')),
        [
            'flowchart TD',
            '    start(["Merged"]) --> label{{"Label?"}}',
            '    label -- no --> none["Nothing"]',
            '    label -- yes --> issue{{"Issue?"}}',
            '    classDef decision fill:#fff7d6,stroke:#7f5f01',
            '    class label,issue decision',
        ].join('\n'),
    );
});

test('styleDiagram leaves a diagram without decision unchanged', () => {
    assert.equal(styleDiagram('flowchart LR\n    a["nightly"] --> b["php"]'), 'flowchart LR\n    a["nightly"] --> b["php"]');
});

const markdownPage = [
    '# shopware/shopware, trunk',
    '',
    'Commit `abc` & date.',
    '',
    '## Required checks',
    '',
    '| Check | Workflows |',
    '|---|---|',
    '| `php-check` | `php.yml`<br>`nightly.yml` |',
    '| `a \\|\\| b` | **required** |',
    '',
    '- Triggers: pull_request',
    '- Jobs: `lint`',
    '- **`doc.yml` is disabled.** It never ran.',
    '',
    '#### set_milestone',
    '',
    '```mermaid',
    'flowchart TD',
    '    a{"Label?"} --> b["Nothing"]',
    '```',
    '',
].join('\n');

test('pageTitle reads the title a page starts with', () => {
    assert.equal(pageTitle(markdownPage), 'shopware/shopware, trunk');
    assert.equal(pageTitle('No title'), '');
});

test('renderConfluencePage turns a page into Confluence HTML, without its title', () => {
    const html = renderConfluencePage(markdownPage, [{ id: 'file-1', width: 480 }], 'contentId-7');

    assert.deepEqual(html.split('\n'), [
        '<p>Commit <code>abc</code> &amp; date.</p>',
        '<h1>Required checks</h1>',
        '<table><thead><tr><th>Check</th><th>Workflows</th></tr></thead><tbody>' +
            '<tr><td><code>php-check</code></td><td><code>php.yml</code><br><code>nightly.yml</code></td></tr>' +
            '<tr><td><code>a &#92;|&#92;| b</code></td><td><strong>required</strong></td></tr></tbody></table>',
        '<ul><li>Triggers: pull_request</li><li>Jobs: <code>lint</code></li>' +
            '<li><strong><code>doc.yml</code> is disabled.</strong> It never ran.</li></ul>',
        '<h3>set_milestone</h3>',
        "<figure data-type='media-single' data-layout='center' data-width='480' data-width-type='pixel'>" +
            "<div data-type='media' data-media-type='file' data-id='file-1' data-collection='contentId-7' data-alt='Diagram 1'></div>" +
            '</figure>' +
            "<details><summary>Diagram source (Mermaid)</summary><pre><code class='language-mermaid'>" +
            'flowchart TD&#10;    a{&quot;Label?&quot;} --&gt; b[&quot;Nothing&quot;]</code></pre></details>',
    ]);
    assert.equal(/["\\]/.test(html), false);
});

test('splitConfluencePage cuts a body after a block that can be named, never after a diagram', () => {
    const html = [
        '<p>one</p>',
        "<figure data-type='media-single'></figure><details></details>",
        '<h2>two</h2>',
        '<ul><li>3</li></ul>',
    ].join('\n');

    assert.deepEqual(splitConfluencePage(html, 15), [
        { html: "<p data-local-id='c1a000000000'>one</p>", after: null },
        {
            html: "<figure data-type='media-single'></figure><details></details><h2 data-local-id='c1a000000001'>two</h2>",
            after: 'c1a000000000',
        },
        { html: '<ul><li>3</li></ul>', after: 'c1a000000001' },
    ]);
    assert.deepEqual(splitConfluencePage(html, 1000), [{ html: html.replaceAll('\n', ''), after: null }]);
});

test('renderConfluencePage never shows an image wider than the page', () => {
    const html = renderConfluencePage(markdownPage, [{ id: 'file-1', width: 1200 }], 'contentId-7');

    assert.ok(html.includes("data-width='760' data-width-type='pixel'"));
});

test('renderConfluencePage refuses a page whose diagrams do not all have an image', () => {
    assert.throws(() => renderConfluencePage(markdownPage, [], 'contentId-7'), /The page has 1 diagrams, got 0 images\./);
});

const withShortcuts = (): Inventory => ({
    workflows: [
        parseWorkflow(
            'php.yml',
            [
                'on:',
                '  pull_request:',
                'jobs:',
                '  gate:',
                '    runs-on: ubuntu-24.04',
                '  lint:',
                '    needs: gate',
                "    if: ${{ needs.gate.outputs.docs_only != 'true' && needs.gate.outputs.skip_lint != 'true' }}",
                '    runs-on: ubuntu-24.04',
                '  unit:',
                '    needs: gate',
                "    if: needs.gate.outputs.docs_only != 'true'",
                '    runs-on: ubuntu-24.04',
            ].join('\n'),
        ),
        parseWorkflow(
            'lint-actions.yml',
            "on:\n  pull_request:\n    paths: ['.github/**']\n  push:\n    paths-ignore: ['docs/**']\njobs:\n  lint:\n    runs-on: ubuntu-24.04\n",
        ),
    ],
    actions: [],
});

test('renderShortcuts draws what a change skips: jobs on the output of an earlier job, workflows on their paths', () => {
    const lines = renderShortcuts(withShortcuts(), notes({ shortcuts: { docs_only: 'only changes Markdown' } }));

    assert.deepEqual(lines.slice(lines.indexOf('```mermaid') + 2, -2), [
        '    Shortcuts_docs_only(["A pull request that only changes Markdown"])',
        '    subgraph Shortcuts_docs_only_box["Skips jobs"]',
        '        direction TB',
        '        Shortcuts_docs_only_0["php<br>2 of 3 jobs"]',
        '    end',
        '    Shortcuts_docs_only --> Shortcuts_docs_only_box',
        '    Shortcuts_skip_lint(["A pull request that sets skip_lint"])',
        '    subgraph Shortcuts_skip_lint_box["Skips jobs"]',
        '        direction TB',
        '        Shortcuts_skip_lint_0["php<br>1 of 3 jobs"]',
        '    end',
        '    Shortcuts_skip_lint --> Shortcuts_skip_lint_box',
        '    Shortcuts_paths(["A change outside the paths a workflow watches"])',
        '    subgraph Shortcuts_paths_box["Does not start"]',
        '        direction TB',
        '        Shortcuts_paths_0["lint-actions<br>pull_request"]',
        '    end',
        '    Shortcuts_paths --> Shortcuts_paths_box',
        '    Shortcuts_ignored(["A change only in the paths a workflow ignores"])',
        '    subgraph Shortcuts_ignored_box["Does not start"]',
        '        direction TB',
        '        Shortcuts_ignored_0["lint-actions<br>push"]',
        '    end',
        '    Shortcuts_ignored --> Shortcuts_ignored_box',
    ]);
});

test('renderShortcuts draws nothing when every change runs everything', () => {
    assert.deepEqual(renderShortcuts(inventory(), notes()), []);
});

test('renderWorkflowsPage lists the paths a trigger is limited to', () => {
    const page = renderWorkflowsPage(withShortcuts(), notes());

    assert.ok(
        page.includes(
            '- On pull_request, only for a change in: `.github/**`\n- On push, not for a change only in: `docs/**`',
        ),
    );
});

test('renderJobsPage states the condition of a job on one line, and points at the file when it is too long', () => {
    const page = renderJobsPage(
        {
            workflows: [
                parseWorkflow(
                    'php.yml',
                    `on: pull_request\njobs:\n  lint:\n    if: |\n      needs.changes.outputs.docs_only != 'true' &&\n      github.event_name == 'pull_request'\n    needs: [changes]\n    runs-on: ubuntu-24.04\n  long:\n    if: ${Array.from({ length: 40 }, () => "github.actor != 'bot'").join(' && ')}\n    runs-on: ubuntu-24.04\n`,
                ),
            ],
            actions: [],
        },
        notes(),
    );

    assert.ok(
        page.includes(
            "- Needs: `changes`\n- Runs only if: `needs.changes.outputs.docs_only != 'true' && github.event_name == 'pull_request'`",
        ),
    );
    assert.ok(page.includes('- Runs only if: a condition of 996 characters, see the workflow file'));
});

test('styleDiagram also draws a decision written without quotes as a hexagon', () => {
    assert.equal(
        styleDiagram('flowchart TD\n    start([Opened]) --> has{Has a label?}\n    has -- yes --> done[Done]'),
        'flowchart TD\n    start([Opened]) --> has{{Has a label?}}\n    has -- yes --> done[Done]\n    classDef decision fill:#fff7d6,stroke:#7f5f01\n    class has decision',
    );
});

test('renderJobGraph draws the jobs in the order of their needs, with a dotted arrow to a conditional job', () => {
    const workflow = parseWorkflow(
        'php.yml',
        "on: pull_request\njobs:\n  changes:\n    steps: []\n  unit:\n    needs: changes\n    if: needs.changes.outputs.docs_only != 'true'\n    steps: []\n  check:\n    needs: [unit]\n    uses: ./.github/workflows/gate.yml\n",
    );

    assert.deepEqual(renderJobGraph(workflow), [
        '```mermaid',
        'flowchart LR',
        '    php_yml_event(["pull_request"])',
        '    php_yml_changes["changes"]',
        '    php_yml_event --> php_yml_changes',
        '    php_yml_unit["unit"]',
        '    php_yml_changes -.-> php_yml_unit',
        '    php_yml_check["check<br>calls gate.yml"]',
        '    php_yml_unit --> php_yml_check',
        '```',
        '',
    ]);
});

test('renderJobGraph draws nothing for a workflow with a single job', () => {
    assert.deepEqual(renderJobGraph(parseWorkflow('one.yml', 'on: push\njobs:\n  only:\n    steps: []\n')), []);
});

test('renderWorkflowsPage draws the decision of a workflow instead of its jobs when the notes have one', () => {
    const page = renderWorkflowsPage(
        inventory(),
        notes({ workflowFlows: { 'php.yml': ['start([Opened]) --> edited{Was the title edited?}'] } }),
    );

    assert.ok(page.includes('```mermaid\nflowchart TD\n    start([Opened]) --> edited{Was the title edited?}\n```'));
    assert.equal(page.includes('php_yml_event'), false);
});

test('findNoteGaps reports a workflow flow for a workflow that does not exist', () => {
    assert.ok(findNoteGaps(inventory(), notes({ workflowFlows: { 'gone.yml': [] } })).unknownNotes.includes('gone.yml'));
});

test('renderActionsPage counts a use from a subdirectory checkout and by the outside address', () => {
    const inventory = withActions();
    const [workflow] = inventory.workflows;

    workflow.jobs.push(
        { ...workflow.jobs[0], id: 'nested', actions: ['./custom/plugins/Core/.github/actions/unused'] },
        { ...workflow.jobs[0], id: 'outside', actions: ['shopware/shopware/.github/actions/unused@trunk'] },
        { ...workflow.jobs[0], id: 'foreign', actions: ['shopware/other/.github/actions/unused@trunk'] },
    );

    const page = renderActionsPage(inventory, notes());

    assert.ok(page.includes(`- Used by: \`${workflow.file}#nested\`, \`${workflow.file}#outside\`\n`));
});

test('renderOverviewPage says so when the branch has no required check', () => {
    const page = renderOverviewPage(inventory(), { ...notes(), requiredChecks: {} });

    assert.ok(page.includes('## Required checks\n\nNo status check is required on the branch'));
    assert.ok(!page.includes('| Check | Workflow |'));
    assert.ok(!page.includes('"required" names'));
    assert.ok(page.includes('"on label" marks a workflow'));
});

test('renderMoments draws the workflows a release or another workflow starts', () => {
    const started: Inventory = {
        workflows: [
            parseWorkflow('publish.yml', 'on:\n  release:\n    types: [published]\njobs:\n  publish:\n    steps: []\n'),
            parseWorkflow('report.yml', 'on:\n  workflow_run:\n    workflows: [Nightly]\njobs:\n  report:\n    steps: []\n'),
        ],
        actions: [],
    };
    const lines = renderMoments(started, notes());

    assert.ok(lines.includes('### On a release'));
    assert.ok(lines.includes('### After another workflow'));
    assert.ok(lines.some((line) => line.includes('["publish')));
    assert.ok(lines.some((line) => line.includes('["report')));
});

test('renderJobsPage and renderActionsPage name the installed packages a job or an action imports', () => {
    const script = "await import('.github/bin/js/node_modules/@shopware-ag/gh-project-automation/dist/index.mjs')";
    const withPackages: Inventory = {
        workflows: [
            parseWorkflow(
                'labeler.yml',
                `on: issues\njobs:\n  label:\n    steps:\n      - uses: actions/github-script@def456\n        with:\n          script: ${script}\n`,
            ),
        ],
        actions: [
            parseCompositeAction(
                '.github/actions/label',
                `name: Label\nruns:\n  using: composite\n  steps:\n    - uses: actions/github-script@def456\n      with:\n        script: ${script}\n`,
            ),
        ],
    };

    assert.ok(renderJobsPage(withPackages, notes()).includes('- Packages: `@shopware-ag/gh-project-automation`'));
    assert.ok(renderActionsPage(withPackages, notes()).includes('- Packages: `@shopware-ag/gh-project-automation`'));
});
