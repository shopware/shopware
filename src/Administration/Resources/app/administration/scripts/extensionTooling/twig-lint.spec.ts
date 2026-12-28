/**
 * @sw-package framework
 *
 * Behavioural guard for the legacy Twig linting the factory bakes into every
 * extension config. It lints real `.html.twig` fixtures through the generated
 * config, which exercises the committed `vue-eslint-parser` patch that teaches
 * the parser a `{%…%}` Twig token (`patches/vue-eslint-parser`). Admin templates
 * use only the block system (`{% block %}` / `{% endblock %}` / `{% parent %}`),
 * and the patch keeps those markers transparent to `vue/html-indent`: a block
 * whose markers sit at a different indent than the content they wrap must not
 * shift the indentation the rule expects. Without the patch the markers are
 * plain text and the rule flags them — verified: reversing the patch turns the
 * `blockIndent` fixture below from clean into two `vue/html-indent` errors, the
 * same failure that hits ~400 template lines across `src`. The factory is an
 * .mjs module Jest cannot import directly, so one node subprocess builds the
 * config, runs ESLint, and serializes the rule ids per fixture.
 */

import { execFileSync } from 'child_process';
import path from 'path';
import { pathToFileURL } from 'url';

const factoryUrl = pathToFileURL(path.resolve(__dirname, '../../extension-tooling/eslint.mjs')).href;
const codemodsUrl = pathToFileURL(path.resolve(__dirname, '../../extension-tooling/codemods.mjs')).href;

// A `{% block %}` wrapping one of several sibling elements: its markers stay at
// the container's indent while the wrapped element aligns with its siblings.
// The block markers must be transparent to the indent rule for this to be clean.
const blockIndentTwig = [
    '<div>',
    '    <span>a</span>',
    '{% block sw_middle %}',
    '    <span>b</span>',
    '{% endblock %}',
    '    <span>c</span>',
    '</div>',
    '',
].join('\n');

// `{% block %}` around element content with a keyless v-for: the rule only fires
// if the wrapped Twig parsed into a real element + directive AST, i.e. the
// tokenizer kept `{% %}` out of the element stream.
const contentTwig = [
    '{% block sw_list %}',
    '<ul>',
    '    {% block sw_list_items %}',
    '    <li v-for="item in items">{{ item.label }}</li>',
    '    {% endblock %}',
    '</ul>',
    '{% endblock %}',
    '',
].join('\n');

// A Vue-2 `{{ x | filter }}` in a Twig template: `{{ }}` there is Twig output,
// not a Vue interpolation, so the parser must leave it as opaque text. If it
// parsed the interpolation, `vue/no-deprecated-filter` (and every other
// mustache-scoped rule) would fire on Twig that was never linted before support
// for `.twig` was added — including downstream/theme templates.
const filterTwig = ['<p>{{ theme.description | truncate(140) }}</p>', ''].join('\n');

// An empty element the preset rewrites to a self-closing one, below a block marker
const selfClosingTwig = [
    '{% block sw_box %}',
    '<div class="box"></div>',
    '{% endblock %}',
    '',
].join('\n');

// The same element in a template that has its own `<template>` tag
const ownTemplateTagTwig = [
    '<template>',
    '<div class="box"></div>',
    '</template>',
    '',
].join('\n');

// An attribute bound to `true`, which the shorthand rule offers to rewrite as a suggestion
const suggestionTwig = [
    '{% block sw_box %}',
    '<sw-switch :disabled="true" />',
    '{% endblock %}',
    '',
].join('\n');

// A data grid column slot named after a property path
const slotModifierTwig = [
    '{% block sw_file_list_grid %}',
    '<sw-data-grid :data-source="files">',
    '    <template #column-file.size="{ item }">',
    '        <span>{{ item.size }}</span>',
    '    </template>',
    '</sw-data-grid>',
    '{% endblock %}',
    '',
].join('\n');

// A block override whose content is a slot of the component the parent template renders around it
const blockSlotTwig = [
    '{% block sw_example_page_header %}',
    '<template #smart-bar-header>',
    '    <h2>Title</h2>',
    '</template>',
    '{% endblock %}',
    '',
].join('\n');

// Slot templates whose owner in the template is not a component
const nonComponentSlotOwnersTwig = [
    '{% block sw_example_page_header %}',
    '<div>',
    '    <template #smart-bar-header>',
    '        <h2>Title</h2>',
    '    </template>',
    '</div>',
    '<template v-if="isNew">',
    '    <template #smart-bar-actions>',
    '        <h2>Title</h2>',
    '    </template>',
    '</template>',
    '{% endblock %}',
    '',
].join('\n');

const probeScript = `
import { ESLint } from 'eslint';

const { shopwareAdminExtension } = await import(${JSON.stringify(factoryUrl)});
const { shopwareAdminCodemods } = await import(${JSON.stringify(codemodsUrl)});
const config = shopwareAdminExtension({ tsconfigRootDir: process.cwd() });
// The factory leaves html-indent off on legacy Twig; the Administration's own
// config runs it as an error over the same templates, so turn it on here to
// guard the parser behaviour that keeps those 994 files clean.
config.push({
    files: ['**/*.html.twig'],
    rules: {
        'vue/html-indent': ['error', 4, { baseIndent: 0 }],
        'vue/no-deprecated-filter': 'error',
        'vue/prefer-true-attribute-shorthand': 'error',
    },
});
const eslint = new ESLint({ overrideConfigFile: true, overrideConfig: config });
const fixingEslint = new ESLint({ overrideConfigFile: true, overrideConfig: config, fix: true });

const cases = [
    ['blockIndent', ${JSON.stringify(blockIndentTwig)}],
    ['content', ${JSON.stringify(contentTwig)}],
    ['filterOpaque', ${JSON.stringify(filterTwig)}],
    ['selfClosing', ${JSON.stringify(selfClosingTwig)}],
    ['ownTemplateTag', ${JSON.stringify(ownTemplateTagTwig)}],
    ['suggestion', ${JSON.stringify(suggestionTwig)}],
    ['slotModifier', ${JSON.stringify(slotModifierTwig)}],
    ['blockSlot', ${JSON.stringify(blockSlotTwig)}],
    ['nonComponentSlotOwners', ${JSON.stringify(nonComponentSlotOwnersTwig)}],
];
const result = { messages: {}, fixed: {}, suggested: {}, linted: {} };
for (const [key, code] of cases) {
    const [report] = await eslint.lintText(code, { filePath: key + '.html.twig' });
    result.messages[key] = report.messages.map((message) => ({
        ruleId: message.ruleId ?? (message.fatal ? 'FATAL' : null),
        line: message.line,
    }));

    // Applies the suggestion of the shorthand rule the way an editor quick-fix does
    const fix = report.messages.find(({ ruleId }) => ruleId === 'vue/prefer-true-attribute-shorthand')?.suggestions?.[0].fix;
    if (fix) {
        result.suggested[key] = code.slice(0, fix.range[0]) + fix.text + code.slice(fix.range[1]);
    }
}
for (const [key, code] of cases.filter(([key]) => ['selfClosing', 'ownTemplateTag'].includes(key))) {
    const [fixed] = await fixingEslint.lintText(code, { filePath: key + '.html.twig' });
    result.fixed[key] = fixed.output;
}

const codemods = new ESLint({
    overrideConfigFile: true,
    overrideConfig: shopwareAdminCodemods({ templateRules: [{ rule: 'sw-core-rules/no-tc-translation' }] }),
});
for (const [label, eslintOf] of [['preset', eslint], ['codemods', codemods]]) {
    for (const filePath of ['component/index.twig', 'component/acme-card.vue.twig', 'export/body.xml.twig']) {
        const [report] = await eslintOf.lintText(${JSON.stringify(contentTwig)}, { filePath });
        result.linted[label + ' ' + filePath] = !report.messages.some((message) => message.message.startsWith('File ignored'));
    }
}

process.stdout.write(JSON.stringify(result));
`;

interface ProbeResult {
    messages: Record<string, Array<{ ruleId: string | null; line: number }>>;
    fixed: Record<string, string>;
    suggested: Record<string, string>;
    linted: Record<string, boolean>;
}

describe('extension-tooling legacy Twig lint behaviour', () => {
    let result: ProbeResult;
    const ruleIds = (key: string) => result.messages[key].map(({ ruleId }) => ruleId);

    beforeAll(() => {
        const output = execFileSync(process.execPath, ['--input-type=module', '-e', probeScript], {
            cwd: path.resolve(__dirname, '../..'),
            encoding: 'utf8',
        });

        result = JSON.parse(output) as ProbeResult;
    });

    it('keeps `{% block %}` markers transparent to vue/html-indent', () => {
        expect(ruleIds('blockIndent')).not.toContain('vue/html-indent');
    });

    it('parses Twig-wrapped content into a traversable AST so functional Vue rules fire', () => {
        expect(ruleIds('content')).toContain('vue/require-v-for-key');
        expect(ruleIds('content')).not.toContain('vue/no-parsing-error');
    });

    it('leaves Twig `{{ }}` opaque instead of parsing it as a Vue interpolation', () => {
        expect(ruleIds('filterOpaque')).not.toContain('vue/no-deprecated-filter');
    });

    /**
     * Findings in Twig templates were reported one line above the template line.
     * @regression
     * @see https://github.com/shopware/shopware/issues/22817
     */
    it('reports a finding at its line in the template', () => {
        expect(result.messages.content).toContainEqual({ ruleId: 'vue/require-v-for-key', line: 4 });
        expect(result.messages.selfClosing).toContainEqual({ ruleId: 'vue/html-self-closing', line: 2 });
        expect(result.messages.ownTemplateTag).toContainEqual({ ruleId: 'vue/html-self-closing', line: 2 });
    });

    /**
     * A template with its own `<template>` tag got its fixes applied eleven characters too early.
     * @regression
     * @see https://github.com/shopware/shopware/issues/22817
     */
    it('applies a fix at its place in the template', () => {
        expect(result.fixed.selfClosing).toBe(
            [
                '{% block sw_box %}',
                '<div class="box" />',
                '{% endblock %}',
                '',
            ].join('\n'),
        );
        expect(result.fixed.ownTemplateTag).toBe(
            [
                '<template>',
                '<div class="box" />',
                '</template>',
                '',
            ].join('\n'),
        );
    });

    /**
     * An editor applied the suggestion of a finding in a Twig template eleven characters too late.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24100
     */
    it('applies a suggestion at its place in the template', () => {
        expect(result.suggested.suggestion).toBe(
            [
                '{% block sw_box %}',
                '<sw-switch disabled />',
                '{% endblock %}',
                '',
            ].join('\n'),
        );
    });

    /**
     * A data grid column slot such as `#column-file.size` was reported as a `v-slot` with a modifier.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24100
     */
    it('accepts a slot name with a dot, such as a data grid column slot', () => {
        expect(ruleIds('slotModifier')).not.toContain('vue/valid-v-slot');
    });

    /**
     * A block override that starts with a slot template was reported, because the template the linter wraps the file
     * in looked like the owner of the slot.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24100
     */
    it('accepts a slot template at the top of a block override', () => {
        expect(ruleIds('blockSlot')).not.toContain('vue/valid-v-slot');
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/pull/24100
     */
    it('reports a slot template whose owner in the template is not a component', () => {
        expect(result.messages.nonComponentSlotOwners.filter(({ ruleId }) => ruleId === 'vue/valid-v-slot')).toEqual([
            { ruleId: 'vue/valid-v-slot', line: 3 },
            { ruleId: 'vue/valid-v-slot', line: 8 },
        ]);
    });

    /**
     * Component templates named `index.twig` or `<component>.twig` were never linted.
     * @regression
     * @see https://github.com/shopware/shopware/issues/22817
     */
    it('lints every Twig component template, but no server-side template such as a product export', () => {
        expect(result.linted).toEqual({
            'preset component/index.twig': true,
            'preset component/acme-card.vue.twig': true,
            'preset export/body.xml.twig': false,
            'codemods component/index.twig': true,
            'codemods component/acme-card.vue.twig': true,
            'codemods export/body.xml.twig': false,
        });
    });
});
