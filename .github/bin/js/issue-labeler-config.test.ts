import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { parse } from 'yaml';

type TemplateField = { type: string; id?: string; attributes?: { options?: string[] } };
type LabelerRule = { label: string; body?: string };

const GITHUB_DIR = join(dirname(fileURLToPath(import.meta.url)), '..', '..');

const template = parse(readFileSync(join(GITHUB_DIR, 'ISSUE_TEMPLATE', 'bug_report.yml'), 'utf8')) as {
    body: TemplateField[];
};
const labeler = parse(readFileSync(join(GITHUB_DIR, 'labeler.yml'), 'utf8')) as { labels: LabelerRule[] };

const options = template.body.find((field) => field.type === 'dropdown' && field.id === 'extension')?.attributes?.options;
const bodyRules = labeler.labels.filter((rule): rule is Required<LabelerRule> => typeof rule.body === 'string');

const matches = (rule: Required<LabelerRule>, option: string): boolean => new RegExp(rule.body).test(option);

test('the bug report template offers areas and the labeler has body rules', () => {
    assert.ok(Array.isArray(options) && options.length > 0, 'bug_report.yml has no "extension" dropdown options');
    assert.ok(bodyRules.length > 0, 'labeler.yml has no rules that match the issue body');
});

for (const option of options ?? []) {
    test(`the template option "${option}" is matched by exactly one labeler rule`, () => {
        const labels = bodyRules.filter((rule) => matches(rule, option)).map((rule) => rule.label);

        assert.equal(labels.length, 1, `labeler.yml rules matching "${option}": [${labels.join(', ')}]`);
    });
}

for (const rule of bodyRules) {
    test(`the labeler rule for "${rule.label}" matches a template option`, () => {
        assert.ok(
            (options ?? []).some((option) => matches(rule, option)),
            `no option in bug_report.yml matches the pattern "${rule.body}"`,
        );
    });

    // The labeler evaluates the patterns in Go, this test in JavaScript: a literal pattern behaves the same in both.
    test(`the labeler rule for "${rule.label}" is a literal pattern`, () => {
        assert.match(rule.body, /^(?:[\w:-]|\\[()])+$/);
    });
}
