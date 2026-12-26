import assert from 'node:assert/strict';
import { test } from 'node:test';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import type { Notes } from './ci-inventory-pages.ts';
import {
    collectInventory,
    compareInventories,
    parseCompositeAction,
    parseWorkflow,
    readVersionLabels,
    renderConfluenceParts,
    renderOutputFiles,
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
        packages: [],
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
        packages: [],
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
        packages: [],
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

test('parseWorkflow keeps a condition that YAML reads as a boolean', () => {
    const workflow = parseWorkflow('off.yml', 'on: push\njobs:\n  off:\n    if: false\n    runs-on: ubuntu-24.04\n');

    assert.equal(workflow.jobs[0].condition, 'false');
});

test('parseWorkflow keeps a condition made of several expression blocks as it is written', () => {
    const workflow = parseWorkflow(
        'both.yml',
        "on: push\njobs:\n  one:\n    if: ${{ github.ref == 'main' }}\n    runs-on: ubuntu-24.04\n  both:\n    if: ${{ a }} || ${{ b }}\n    runs-on: ubuntu-24.04\n",
    );

    assert.deepEqual(
        workflow.jobs.map((job) => job.condition),
        ["github.ref == 'main'", '${{ a }} || ${{ b }}'],
    );
});

test('parseWorkflow and parseCompositeAction keep names and descriptions on one line', () => {
    const workflow = parseWorkflow(
        'x.yml',
        'name: "A\\n\\n```mermaid\\nflowchart TD\\n```"\non: push\njobs:\n  j:\n    name: "J\\n# heading"\n    runs-on: ubuntu-24.04\n',
    );
    const action = parseCompositeAction(
        '.github/actions/a/action.yml',
        'name: "B\\n## heading"\ndescription: |\n  First line.\n  Second line.\nruns:\n  using: composite\n  steps: []\n',
    );

    assert.deepEqual(
        [
            workflow.name,
            workflow.jobs[0].name,
            action.name,
            action.description,
        ],
        [
            'A ```mermaid flowchart TD ```',
            'J # heading',
            'B ## heading',
            'First line. Second line.',
        ],
    );
});

test('parseWorkflow and parseCompositeAction name the file they cannot parse', () => {
    assert.throws(() => parseWorkflow('broken.yml', 'jobs: [\n'), /^Error: Cannot parse broken\.yml: /);
    assert.throws(
        () => parseCompositeAction('.github/actions/broken/action.yml', 'runs: {\n'),
        /^Error: Cannot parse \.github\/actions\/broken\/action\.yml: /,
    );
});

const FIXTURE_CHECKOUT = fileURLToPath(new URL('./fixtures/ci-inventory/checkout', import.meta.url));

const fixtureNotes: Notes = {
    target: 'fixture',
    title: 'acme/fixture, trunk',
    commit: 'abc1234',
    date: '2026-12-19',
    staleAfterDays: 90,
    groups: ['Tests'],
    workflows: {
        'a-lint.yaml': { group: 'Tests', purpose: 'Lints.' },
        'b-tests.yml': { group: 'Tests', purpose: 'Runs the tests.' },
    },
    jobs: { 'a-lint.yaml#lint': 'Lints.', 'b-tests.yml#unit': 'Runs the tests.' },
    flows: { 'b-tests.yml#unit': ['green{"Tests green?"} -->|yes| done["Done"]'] },
    sharedJobs: {},
    requiredChecks: {},
    labelOptIn: [],
    history: [],
};

test('renderOutputFiles writes the five pages, the snapshot, the drawing style and one file per diagram in page order', () => {
    const files = renderOutputFiles(collectInventory(FIXTURE_CHECKOUT), fixtureNotes);

    assert.deepEqual(Object.keys(files).sort(), [
        'diagrams/fixture-1.mmd',
        'diagrams/fixture-2.mmd',
        'diagrams/fixture-3.mmd',
        'diagrams/fixture-jobs-1.mmd',
        'diagrams/mermaid.json',
        'fixture-actions.md',
        'fixture-audit.md',
        'fixture-jobs.md',
        'fixture-workflows.md',
        'fixture.json',
        'fixture.md',
    ]);
    assert.ok(files['diagrams/fixture-jobs-1.mmd'].includes('Tests green?'));
    assert.deepEqual(JSON.parse(files['fixture.json']), collectInventory(FIXTURE_CHECKOUT));
});

test('renderConfluenceParts shows each diagram as its uploaded image at half the width it was drawn at', () => {
    const page = '# Jobs\n\n```mermaid\nflowchart TD\n    a --> b\n```\n';
    const png = Buffer.alloc(24);
    png.writeUInt32BE(400, 16);

    const parts = renderConfluenceParts('jobs', page, '42', { 'jobs-1.png': 'file-1' }, () => png);

    assert.equal(parts.length, 1);
    assert.equal(parts[0].after, null);
    assert.ok(parts[0].html.includes("data-width='200'"));
    assert.ok(parts[0].html.includes("data-id='file-1' data-collection='contentId-42'"));
});

test('renderConfluenceParts refuses a page whose diagram has no uploaded image', () => {
    const page = '# Jobs\n\n```mermaid\nflowchart TD\n    a --> b\n```\n';

    assert.throws(() => renderConfluenceParts('jobs', page, '42', {}, () => Buffer.alloc(24)), {
        message: 'No uploaded file for jobs-1.png.',
    });
});

test('the json mode prints the inventory of the checkout, and an unknown mode fails', () => {
    const script = fileURLToPath(new URL('./ci-inventory.ts', import.meta.url));
    const json = spawnSync(process.execPath, [script, FIXTURE_CHECKOUT, 'json'], { encoding: 'utf8' });
    const unknown = spawnSync(process.execPath, [script, FIXTURE_CHECKOUT, 'draw'], { encoding: 'utf8' });

    assert.equal(json.status, 0);
    assert.deepEqual(JSON.parse(json.stdout), collectInventory(FIXTURE_CHECKOUT));
    assert.equal(unknown.status, 1);
    assert.ok(unknown.stderr.includes('Unknown mode "draw", expected one of: json, compare, pages, confluence'));
});

test('the pages, confluence and compare modes write and read the files of an output directory', () => {
    const script = fileURLToPath(new URL('./ci-inventory.ts', import.meta.url));
    const run = (...args: string[]) =>
        spawnSync(process.execPath, [script, FIXTURE_CHECKOUT, ...args], { encoding: 'utf8' });
    const directory = mkdtempSync(join(tmpdir(), 'ci-inventory-'));
    const png = Buffer.alloc(24);
    png.writeUInt32BE(400, 16);

    try {
        writeFileSync(join(directory, 'notes.json'), JSON.stringify(fixtureNotes));
        const pages = run('pages', join(directory, 'notes.json'), directory);

        assert.equal(pages.status, 0);
        assert.equal(
            readFileSync(join(directory, 'fixture-jobs.md'), 'utf8'),
            renderOutputFiles(collectInventory(FIXTURE_CHECKOUT), fixtureNotes)['fixture-jobs.md'],
        );
        assert.ok('undescribedWorkflows' in JSON.parse(pages.stderr));

        writeFileSync(join(directory, 'diagrams', 'fixture-jobs-1.png'), png);
        writeFileSync(
            join(directory, 'media.json'),
            JSON.stringify({ 'fixture-jobs': { contentId: '42', files: { 'fixture-jobs-1.png': 'file-1' } } }),
        );
        const confluence = run('confluence', join(directory, 'media.json'), directory);

        assert.equal(confluence.status, 0);
        assert.ok(confluence.stdout.includes('fixture-jobs: 1 images, 1 parts'));
        assert.ok(
            readFileSync(join(directory, 'confluence', 'fixture-jobs.part1.html'), 'utf8').includes("data-id='file-1'"),
        );

        const current = collectInventory(FIXTURE_CHECKOUT);
        const earlier: Inventory = { ...current, workflows: current.workflows.slice(1) };
        writeFileSync(join(directory, 'earlier.json'), JSON.stringify(earlier));
        const compare = run('compare', join(directory, 'earlier.json'));

        assert.equal(compare.status, 0);
        assert.deepEqual(JSON.parse(compare.stdout).added, [
            current.workflows[0].file,
            ...current.workflows[0].jobs.map((job) => `${current.workflows[0].file}#${job.id}`),
        ]);
        assert.deepEqual(JSON.parse(compare.stdout), compareInventories(earlier, current));
    } finally {
        rmSync(directory, { recursive: true, force: true });
    }
});

test('a mode that misses an argument prints its usage and writes nothing', () => {
    const script = fileURLToPath(new URL('./ci-inventory.ts', import.meta.url));
    const pages = spawnSync(
        process.execPath,
        [
            script,
            FIXTURE_CHECKOUT,
            'pages',
            'notes.json',
        ],
        { encoding: 'utf8' },
    );
    const compare = spawnSync(process.execPath, [script, FIXTURE_CHECKOUT, 'compare'], { encoding: 'utf8' });

    assert.equal(pages.status, 1);
    assert.equal(pages.stderr.trim(), 'Usage: node ci-inventory.ts <checkout> pages <notes.json> <output directory>');
    assert.equal(compare.status, 1);
    assert.equal(compare.stderr.trim(), 'Usage: node ci-inventory.ts <checkout> compare <earlier inventory.json>');
});

test('parseWorkflow records the installed package a job imports its logic from, not as a script', () => {
    const source = [
        'on: issues',
        'jobs:',
        '  label:',
        '    steps:',
        '      - uses: actions/github-script@def456',
        '        with:',
        '          script: |',
        "            const { markStaleIssues } = await import('${{ github.workspace }}/.github/bin/js/node_modules/@shopware-ag/gh-project-automation/dist/index.mjs');",
        '      - run: node .github/bin/js/node_modules/tsx/dist/cli.mjs .github/bin/js/report.ts',
        '',
    ].join('\n');
    const [label] = parseWorkflow('labeler.yml', source).jobs;

    assert.deepEqual(label.packages, ['@shopware-ag/gh-project-automation', 'tsx']);
    assert.deepEqual(label.scripts, ['.github/bin/js/report.ts']);
});

test('collectInventory refuses a path without workflows, and the script fails for it', () => {
    const missing = fileURLToPath(new URL('./fixtures/ci-inventory/no-such-checkout', import.meta.url));
    const script = fileURLToPath(new URL('./ci-inventory.ts', import.meta.url));
    const json = spawnSync(process.execPath, [script, missing, 'json'], { encoding: 'utf8' });

    assert.throws(() => collectInventory(missing), /No \.github\/workflows directory in ".*no-such-checkout"\./);
    assert.notEqual(json.status, 0);
    assert.equal(json.stdout, '');
});

test('compareInventories reports no change against a snapshot taken before the packages were recorded', () => {
    const current = collectInventory(FIXTURE_CHECKOUT);
    const earlier = JSON.parse(JSON.stringify(current)) as Inventory;
    for (const entry of [...earlier.workflows.flatMap((workflow) => workflow.jobs), ...earlier.actions]) {
        delete (entry as { packages?: string[] }).packages;
    }

    assert.deepEqual(compareInventories(earlier, current), { added: [], removed: [], changed: [] });
});
