import assert from 'node:assert/strict';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    collectInventory,
    compareInventories,
    parseCompositeAction,
    parseWorkflow,
    readVersionLabels,
    type Inventory,
} from './ci-inventory.ts';

const NIGHTLY = `
name: Nightly
on:
  workflow_dispatch:
  schedule:
    - cron: '0 2 * * *'
jobs:
  php:
    uses: ./.github/workflows/php.yml
  report:
    name: Report failures
    needs: [php]
    runs-on: ubuntu-24.04
    steps:
      - uses: actions/checkout@abc123
      - uses: actions/github-script@def456
        with:
          script: |
            const { run } = await import('\${{ github.workspace }}/.github/bin/js/report.ts')
      - run: bash .github/bin/notify.bash
`;

const PHP = `
name: PHP
on:
  pull_request:
  workflow_call:
jobs:
  unit:
    runs-on:
      group: core
      labels: [ubuntu-24.04, large]
    steps:
      - run: composer phpunit
`;

const inventory = (): Inventory => ({
    workflows: [
        parseWorkflow('nightly.yml', NIGHTLY),
        parseWorkflow('php.yml', PHP),
    ],
    actions: [],
});

test('parseWorkflow reads the triggers and the schedule', () => {
    const workflow = parseWorkflow('nightly.yml', NIGHTLY);

    assert.equal(workflow.name, 'Nightly');
    assert.deepEqual(workflow.triggers, ['schedule', 'workflow_dispatch']);
    assert.deepEqual(workflow.schedules, ['0 2 * * *']);
    assert.deepEqual(workflow.pushBranches, []);
    assert.equal(workflow.compiled, false);
});

test('parseWorkflow reads the branch filters of the push trigger', () => {
    const workflow = parseWorkflow('sync.yml', "on:\n  push:\n    branches: [trunk, '6.*']\njobs: {}\n");

    assert.deepEqual(workflow.pushBranches, ['trunk', '6.*']);
});

test('parseWorkflow accepts a single trigger written as a string', () => {
    const workflow = parseWorkflow('push.yml', 'on: push\njobs: {}\n');

    assert.deepEqual(workflow.triggers, ['push']);
    assert.equal(workflow.name, 'push.yml');
});

test('parseWorkflow records the reusable workflow a job calls', () => {
    const [php] = parseWorkflow('nightly.yml', NIGHTLY).jobs;

    assert.deepEqual(php, {
        id: 'php',
        name: 'php',
        runsOn: '',
        needs: [],
        condition: null,
        calls: './.github/workflows/php.yml',
        actions: [],
        scripts: [],
        dispatches: [],
    });
});

test('parseWorkflow finds the actions and the scripts of a job, in run steps and inline scripts', () => {
    const [, report] = parseWorkflow('nightly.yml', NIGHTLY).jobs;

    assert.deepEqual(report, {
        id: 'report',
        name: 'Report failures',
        runsOn: 'ubuntu-24.04',
        needs: ['php'],
        condition: null,
        calls: null,
        actions: ['actions/checkout@abc123', 'actions/github-script@def456'],
        scripts: ['.github/bin/js/report.ts', '.github/bin/notify.bash'],
        dispatches: [],
    });
});

test('parseWorkflow describes a runner group by its labels', () => {
    const [unit] = parseWorkflow('php.yml', PHP).jobs;

    assert.equal(unit.runsOn, 'ubuntu-24.04, large');
});

test('parseWorkflow marks a compiled agentic workflow', () => {
    assert.equal(parseWorkflow('sw-review.lock.yml', 'on: issue_comment\njobs: {}\n').compiled, true);
});

test('parseCompositeAction reads the description, the actions and the scripts', () => {
    const action = parseCompositeAction(
        '.github/actions/setup',
        `
name: Setup
description: Installs PHP and the dependencies.
runs:
  using: composite
  steps:
    - uses: shopware/setup-shopware@main
    - run: node .github/bin/js/php-extensions.ts
      shell: bash
`,
    );

    assert.deepEqual(action, {
        path: '.github/actions/setup',
        name: 'Setup',
        description: 'Installs PHP and the dependencies.',
        actions: ['shopware/setup-shopware@main'],
        scripts: ['.github/bin/js/php-extensions.ts'],
    });
});

test('compareInventories reports added, removed and changed workflows and jobs', () => {
    const after: Inventory = {
        workflows: [
            parseWorkflow('nightly.yml', NIGHTLY.replace("'0 2 * * *'", "'0 3 * * *'").replace('needs: [php]', '')),
            parseWorkflow('lint.yml', 'on: pull_request\njobs:\n  eslint:\n    runs-on: ubuntu-24.04\n'),
        ],
        actions: [],
    };

    assert.deepEqual(compareInventories(inventory(), after), {
        added: ['lint.yml', 'lint.yml#eslint'],
        removed: ['php.yml', 'php.yml#unit'],
        changed: ['nightly.yml', 'nightly.yml#report'],
    });
});

test('compareInventories reports nothing for identical inventories', () => {
    assert.deepEqual(compareInventories(inventory(), inventory()), { added: [], removed: [], changed: [] });
});

test('parseWorkflow records the workflow of another repository a job starts', () => {
    const [job] = parseWorkflow(
        'downstream.yml',
        'on: pull_request\njobs:\n  commercial:\n    runs-on: ubuntu-24.04\n    steps:\n      - uses: shopware/octo-sts-action@main\n      - uses: shopware/github-actions/downstream@main\n        with:\n          repo: shopware/SwagCommercial\n          workflow: Downstream\n',
    ).jobs;

    assert.deepEqual(job.dispatches, [{ repository: 'shopware/SwagCommercial', workflow: 'Downstream' }]);
});

test('parseWorkflow records the condition of a job and the path filters of the triggers', () => {
    const workflow = parseWorkflow(
        'php.yml',
        [
            'on:',
            '  pull_request:',
            "    paths: ['src/**']",
            '  push:',
            "    paths-ignore: ['**/*.md']",
            '  workflow_dispatch:',
            'jobs:',
            '  gate:',
            '    runs-on: ubuntu-24.04',
            '  lint:',
            '    needs: gate',
            "    if: ${{ needs.gate.outputs.docs_only != 'true' }}",
            '    runs-on: ubuntu-24.04',
        ].join('\n'),
    );

    assert.deepEqual(workflow.pathFilters, [
        { event: 'pull_request', paths: ['src/**'], ignored: [] },
        { event: 'push', paths: [], ignored: ['**/*.md'] },
    ]);
    assert.deepEqual(
        workflow.jobs.map((job) => job.condition),
        [null, "needs.gate.outputs.docs_only != 'true'"],
    );
});

test('readVersionLabels reads the version from the comment after a pinned action', () => {
    assert.deepEqual(
        readVersionLabels(
            '      - uses: actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1 # v7.0.1\n      - uses: shopware/setup-shopware@main\n      - uses: actions/cache@55cc8345863c7cc4c66a329aec7e433d2d1c52a9\n',
        ),
        { 'actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1': 'v7.0.1' },
    );
});

test('collectInventory reads the YAML workflows in name order, the composite actions and their pinned versions', () => {
    const inventory = collectInventory(fileURLToPath(new URL('./fixtures/ci-inventory/checkout', import.meta.url)));

    assert.deepEqual(
        inventory.workflows.map((workflow) => workflow.file),
        [
            'a-lint.yaml',
            'b-tests.yml',
        ],
    );
    assert.deepEqual(
        inventory.actions.map((action) => action.path),
        ['.github/actions/build'],
    );
    assert.deepEqual(inventory.versions, { 'actions/checkout@11bd71901bbe5b1630ceea73d27597364c9af683': 'v4.2.2' });
});

test('collectInventory accepts a checkout without composite actions', () => {
    const inventory = collectInventory(fileURLToPath(new URL('./fixtures/ci-inventory/without-actions', import.meta.url)));

    assert.deepEqual(
        inventory.workflows.map((workflow) => workflow.file),
        ['only.yml'],
    );
    assert.deepEqual(inventory.actions, []);
});
