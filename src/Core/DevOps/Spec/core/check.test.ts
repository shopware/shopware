import assert from 'node:assert/strict';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { afterEach, beforeEach, describe, it } from 'node:test';
import { check } from './check.ts';
import type { Report } from './model.ts';

let dir: string;

function write(path: string, content: string): void {
    const file = join(dir, path);
    mkdirSync(dirname(file), { recursive: true });
    writeFileSync(file, content);
}

function domain(name: string, frontMatter: string): void {
    write(`specs/${name}/README.md`, `---\n${frontMatter}---\n\n# Domain\n`);
}

function spec(file: string, id: string, status: string, exampleIds: string[]): void {
    let content = `---\nid: ${id}\ntitle: Demo\nstatus: ${status}\n---\n\n# Demo\n\n## Examples\n`;

    for (const exampleId of exampleIds) {
        content += `\n### ${exampleId}: Something happens\n\n- Given a state\n- Then an outcome\n`;
    }

    write(`specs/shop/demo-area/${file}`, content);
}

/** A spec file with front matter only, for checks about where specs live and how they are named */
function frontMatterOnly(id: string): string {
    return `---\nid: ${id}\ntitle: Demo\nstatus: exploring\n---\n`;
}

/** Writes a PHP test class whose first group attribute lands on line 7, on a test method */
function phpTest(file: string, exampleIds: string[]): void {
    let content = '<?php declare(strict_types=1);\n\nclass DemoTest\n{\n    // Demo\n\n';

    for (const exampleId of exampleIds) {
        content += `    #[Group('spec:${exampleId}')]\n`;
    }

    write(`tests/${file}`, `${content}    public function testIt(): void {}\n}\n`);
}

function run(excludedPaths: string[] = []): Report {
    return check({
        projectDir: dir,
        specDir: join(dir, 'specs'),
        testRoots: [join(dir, 'tests')],
        excludedPaths,
    });
}

beforeEach(() => {
    dir = mkdtempSync(join(tmpdir(), 'spec-check-'));
    mkdirSync(join(dir, 'tests'));
    domain('shop', 'title: Shop\nareas:\n  demo-area: Demo area\n');
});

afterEach(() => {
    rmSync(dir, { recursive: true, force: true });
});

describe('coverage', () => {
    it('reports the tests that verify each example', () => {
        spec('demo.md', 'DEMO', 'implemented', ['DEMO-001', 'DEMO-002']);
        phpTest('DemoTest.php', ['DEMO-001']);
        write('tests/demo.spec.ts', "test('shows it', { tag: '@spec:DEMO-002' }, async () => {});\n");

        const report = run();

        assert.deepEqual(report.errors, []);
        assert.deepEqual(report.warnings, []);
        assert.deepEqual(report.references['DEMO-001'], [{ path: 'tests/DemoTest.php', line: 7 }]);
        assert.deepEqual(report.references['DEMO-002'], [{ path: 'tests/demo.spec.ts', line: 1 }]);
    });

    it('reports Jest tests named *.test.js, as in the Storefront', () => {
        spec('demo.md', 'DEMO', 'implemented', ['DEMO-001']);
        write('tests/demo.test.js', "it('shows it @spec:DEMO-001', () => {});\n");

        const report = run();

        assert.deepEqual(report.errors, []);
        assert.deepEqual(report.references['DEMO-001'], [{ path: 'tests/demo.test.js', line: 1 }]);
    });

    it('fails an implemented spec with an uncovered example', () => {
        spec('demo.md', 'DEMO', 'implemented', ['DEMO-001', 'DEMO-002']);
        phpTest('DemoTest.php', ['DEMO-001']);

        assert.deepEqual(run().errors, [
            'specs/shop/demo-area/demo.md: example DEMO-002 of an implemented spec has no test',
        ]);
    });

    it('only warns about an uncovered example of an agreed spec', () => {
        spec('demo.md', 'DEMO', 'agreed', ['DEMO-001']);

        const report = run();

        assert.deepEqual(report.errors, []);
        assert.deepEqual(report.warnings, [
            { kind: 'example-without-test', message: 'specs/shop/demo-area/demo.md: example DEMO-001 has no test yet' },
        ]);
    });

    it('does not check an exploring spec for coverage', () => {
        spec('demo.md', 'DEMO', 'exploring', ['DEMO-001']);

        const report = run();

        assert.deepEqual(report.errors, []);
        assert.deepEqual(report.warnings, []);
    });

    // A removed or renamed example must not leave a test behind that still claims to verify it.
    it('fails on a reference to an undeclared example', () => {
        spec('demo.md', 'DEMO', 'implemented', ['DEMO-001']);
        phpTest('DemoTest.php', ['DEMO-001', 'DEMO-007']);

        assert.deepEqual(run().errors, ['tests/DemoTest.php:8 references DEMO-007, which no spec declares']);
    });

    it('fails on a reference to a retired spec', () => {
        spec('demo.md', 'DEMO', 'retired', ['DEMO-001']);
        phpTest('DemoTest.php', ['DEMO-001']);

        assert.deepEqual(run().errors, ['tests/DemoTest.php:7 references DEMO-001 of the retired spec DEMO']);
    });

    it('ignores READMEs, templates and excluded paths', () => {
        write('specs/README.md', '# Specs\n');
        write('specs/_template.md', '---\nid: TEMPLATE\n---\n');
        write('specs/shop/demo-area/README.md', '# Demo area\n');
        phpTest('Excluded/DemoTest.php', ['DEMO-001']);

        const report = run([join(dir, 'tests/Excluded')]);

        assert.deepEqual(report.specs, []);
        assert.deepEqual(report.errors, []);
    });
});

describe('spec files', () => {
    it('rejects an example of another spec and duplicates', () => {
        spec('demo.md', 'DEMO', 'exploring', ['DEMO-001', 'OTHER-001', 'DEMO-001']);
        spec('copy.md', 'DEMO', 'exploring', ['DEMO-002']);

        assert.deepEqual(run().errors, [
            'specs/shop/demo-area/demo.md: example OTHER-001 does not belong to spec DEMO',
            'specs/shop/demo-area/demo.md: example DEMO-001 is declared twice',
            'specs/shop/demo-area/demo.md: spec ID DEMO is already used by specs/shop/demo-area/copy.md',
        ]);
    });

    it('rejects invalid front matter', () => {
        write('specs/shop/demo-area/none.md', '# No front matter\n');
        write('specs/shop/demo-area/status.md', '---\nid: DEMO\ntitle: Demo\nstatus: done\n---\n');

        assert.deepEqual(run().errors, [
            'specs/shop/demo-area/none.md: missing YAML front matter',
            'specs/shop/demo-area/status.md: front matter "status" must be one of exploring, agreed, implemented, retired',
        ]);
    });

    it('reads rules, examples, links and open questions', () => {
        write(
            'specs/shop/demo-area/demo.md',
            [
                '---',
                'id: DEMO',
                'title: Demo',
                'status: exploring',
                'links:',
                '  - https://example.com',
                '---',
                '',
                '## Business rules',
                '',
                '- **R1** First rule.',
                '  Why: a reason.',
                '',
                '## Examples',
                '',
                '### DEMO-001: Covers a rule',
                '',
                'Rule: R1',
                '',
                '## Open questions',
                '',
                '- **Q1** Is this enough?',
                '  A second line.',
                '',
            ].join('\n'),
        );

        const [demo] = run().specs;

        assert.deepEqual(demo.links, ['https://example.com']);
        assert.deepEqual(demo.rules, [{ id: 'R1', text: 'First rule.' }]);
        assert.deepEqual(demo.examples, [{ id: 'DEMO-001', title: 'Covers a rule', ruleIds: ['R1'] }]);
        assert.deepEqual(demo.openQuestions, [{ id: 'Q1', text: 'Is this enough?' }]);
        assert.equal(demo.domain, 'shop');
        assert.equal(demo.area, 'demo-area');
    });
});

describe('rules', () => {
    it('warns about a rule without example in an agreed spec', () => {
        write(
            'specs/shop/demo-area/demo.md',
            [
                '---',
                'id: DEMO',
                'title: Demo',
                'status: agreed',
                '---',
                '',
                '- **R1** First rule.',
                '- **R2** Second rule.',
                '- **R3** Third rule.',
                '',
                '### DEMO-001: Covers two rules',
                '',
                'Rules: R1, R3',
                '',
            ].join('\n'),
        );
        phpTest('DemoTest.php', ['DEMO-001']);

        const report = run();

        assert.deepEqual(report.errors, []);
        assert.deepEqual(report.warnings, [
            { kind: 'rule-without-example', message: 'specs/shop/demo-area/demo.md: rule R2 has no example' },
        ]);
    });

    it('does not check the rules of an exploring spec', () => {
        write('specs/shop/demo-area/demo.md', '---\nid: DEMO\ntitle: Demo\nstatus: exploring\n---\n\n- **R1** A rule.\n');

        assert.deepEqual(run().warnings, []);
    });

    it('fails on a duplicate rule and on an example naming an undeclared rule', () => {
        write(
            'specs/shop/demo-area/demo.md',
            [
                '---',
                'id: DEMO',
                'title: Demo',
                'status: exploring',
                '---',
                '',
                '- **R1** A rule.',
                '- **R1** The same rule again.',
                '',
                '### DEMO-001: Names a missing rule',
                '',
                'Rule: R7',
                '',
            ].join('\n'),
        );

        assert.deepEqual(run().errors, [
            'specs/shop/demo-area/demo.md: rule R1 is declared twice',
            'specs/shop/demo-area/demo.md: an example names rule R7, which the spec does not declare',
        ]);
    });
});

describe('layout', () => {
    it('requires specs at domain/area/feature with a kebab-case name', () => {
        write('specs/flat.md', frontMatterOnly('FLAT'));
        write('specs/shop/demo-area/deeper/deep.md', frontMatterOnly('DEEP'));
        write('specs/shop/demo-area/Bad_Name.md', frontMatterOnly('BAD'));

        assert.deepEqual(run().errors, [
            'specs/flat.md: a spec must be at specs/<domain>/<area>/<feature>.md',
            'specs/shop/demo-area/Bad_Name.md: the file name must be kebab-case',
            'specs/shop/demo-area/deeper/deep.md: a spec must be at specs/<domain>/<area>/<feature>.md',
        ]);
    });

    it('reports an unregistered domain once', () => {
        write('specs/unknown/demo-area/one.md', frontMatterOnly('ONE'));
        write('specs/unknown/demo-area/two.md', frontMatterOnly('TWO'));

        assert.deepEqual(run().errors, [
            'specs/unknown: domain "unknown" is not registered, add specs/unknown/README.md',
        ]);
    });

    it('requires the area to be listed by its domain', () => {
        write('specs/shop/other-area/demo.md', '---\nid: DEMO\ntitle: Demo\nstatus: exploring\n---\n');

        assert.deepEqual(run().errors, [
            'specs/shop/other-area/demo.md: area "other-area" is not listed in specs/shop/README.md',
        ]);
    });

    it('rejects an invalid domain registration', () => {
        domain('lists', 'title: Lists\nareas:\n  - demo-area\n');
        domain('untitled', 'areas:\n  demo-area: Demo\n');
        write('specs/lists/demo-area/demo.md', frontMatterOnly('LISTS'));
        write('specs/untitled/demo-area/demo.md', frontMatterOnly('UNTITLED'));

        const report = run();

        assert.deepEqual(report.errors, [
            'specs/lists/README.md: front matter "areas" must map each area directory to a description',
            'specs/untitled/README.md: front matter "title" is required',
        ]);
        assert.deepEqual(report.specs, []);
    });

    it('lists registered domains, including those without specs', () => {
        domain('empty', 'title: Empty\nareas:\n  some-area: Some area\n');

        assert.deepEqual(
            run().domains.map((d) => [
                d.name,
                d.title,
                d.areas,
            ]),
            [
                [
                    'empty',
                    'Empty',
                    { 'some-area': 'Some area' },
                ],
                [
                    'shop',
                    'Shop',
                    { 'demo-area': 'Demo area' },
                ],
            ],
        );
    });
});

describe('open questions', () => {
    function specWithQuestions(questions: string[]): void {
        write(
            'specs/shop/demo-area/demo.md',
            `---\nid: DEMO\ntitle: Demo\nstatus: exploring\n---\n\n## Open questions\n\n${questions.join('\n')}\n`,
        );
    }

    // Without an ID, nobody can refer to a question from a rule, a review or a meeting note.
    it('fails on an open question without an ID', () => {
        specWithQuestions(['- **Q1** Is this enough?', '- Who decides?']);

        const report = run();

        assert.deepEqual(report.errors, [
            'specs/shop/demo-area/demo.md: the open question "Who decides?" must start with its ID, for example **Q1**',
        ]);
        assert.deepEqual(report.specs[0].openQuestions, [{ id: 'Q1', text: 'Is this enough?' }]);
    });

    it('fails on an open question ID that is used twice', () => {
        specWithQuestions(['- **Q1** Is this enough?', '- **Q1** Who decides?']);

        assert.deepEqual(run().errors, ['specs/shop/demo-area/demo.md: open question Q1 is declared twice']);
    });

    it('accepts IDs with gaps, because an answered question is removed', () => {
        specWithQuestions(['- **Q1** Is this enough?', '  Blocks R1.', '- **Q4** Who decides?']);

        const report = run();

        assert.deepEqual(report.errors, []);
        assert.deepEqual(
            report.specs[0].openQuestions.map((question) => question.id),
            ['Q1', 'Q4'],
        );
    });
});

describe('goal', () => {
    function specWithGoal(status: string, goal: string): void {
        write(
            'specs/shop/demo-area/demo.md',
            `---\nid: DEMO\ntitle: Demo\nstatus: ${status}\n---\n\n# Demo\n\n## Goal\n\n${goal}\n\n## Business rules\n`,
        );
    }

    // The current state stops being true once the feature ships, the need does not.
    it('warns about a goal that argues from the current state of the application', () => {
        specWithGoal(
            'exploring',
            'Merchants keep their pages in order.\nToday these tasks are spread over a wizard, and currently nothing says so.',
        );

        const report = run();

        assert.deepEqual(report.errors, []);
        assert.deepEqual(report.warnings, [
            {
                kind: 'goal-names-current-state',
                message:
                    'specs/shop/demo-area/demo.md: the goal says "today", "currently"; ' +
                    'state what the user needs instead of how the application works now',
            },
        ]);
    });

    it('accepts a goal that states what the user needs', () => {
        specWithGoal('exploring', 'Merchants need to see every page in one place, and what uses it.');

        assert.deepEqual(run().warnings, []);
    });

    it('only looks at the goal', () => {
        write(
            'specs/shop/demo-area/demo.md',
            '---\nid: DEMO\ntitle: Demo\nstatus: exploring\n---\n\n## Goal\n\nMerchants need an overview.\n\n' +
                '## Open questions\n\n- **Q1** Today the editor opens on a canvas, does that stay?\n',
        );

        assert.deepEqual(run().warnings, []);
    });

    it('does not check the goal of a retired spec', () => {
        specWithGoal('retired', 'Today merchants cannot do this.');

        assert.deepEqual(run().warnings, []);
    });
});
