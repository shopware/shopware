/**
 * @sw-package framework
 */
import { explainSourceTrees } from './break-check';
import type { ExplainedFinding } from './finding';
import type { SourceTree } from '../source/source-tree';
import { cardTree, OPTIONS } from '../testing/example-components';
import { changedCode, fixCode } from './finding-code';
import type { CodeBlock } from './finding-code';

const SCRIPT = 'src/module/sw-example/component/sw-example-card/index.js';
const TEMPLATE = 'src/module/sw-example/component/sw-example-card/sw-example-card.html.twig';

/** One line per line of the block, as a diff prints it: both line numbers, the sign and the text. */
function printed(block: CodeBlock | undefined): string[] | undefined {
    return block?.lines.map(({ type, before, after, text }) =>
        `${String(before ?? '').padStart(2)} ${String(after ?? '').padStart(2)} ${type} ${text}`.trimEnd(),
    );
}

/** One line per line of the fix, as a diff prints it: the sign and the text. */
function fixed(block: CodeBlock | undefined): string[] | undefined {
    return block?.lines.map(({ type, text }) => `${type} ${text}`.trimEnd());
}

/** The code of the one finding of `rule` for the change from `base` to `head`. */
function codeOf(rule: string, base: SourceTree, head: SourceTree) {
    const findings = explainSourceTrees(base, head, OPTIONS.majorFlags).filter((finding) => finding.rule === rule);

    expect(findings).toHaveLength(1);

    const [finding]: ExplainedFinding[] = findings;

    return { finding, changed: changedCode(finding, base, head), fix: fixCode(finding, base, head) };
}

function methods(...declarations: string[]): SourceTree {
    return cardTree({ options: `methods: {\n${declarations.join('\n')}\n}` });
}

function template(...lines: string[]): SourceTree {
    return cardTree({ template: ['{% block sw_example_card %}', ...lines, '{% endblock %}'].join('\n') });
}

describe('scripts/generate-public-api/compare-page/finding-code', () => {
    describe('the changed code', () => {
        it('shows the change of the line of the element with both line numbers and the lines around it', () => {
            const { changed } = codeOf(
                'param_missing',
                methods('    load(id, force) {', '        return id;', '    },', '    reset() {},'),
                methods('    load(id) {', '        return id;', '    },', '    reset() {},'),
            );

            expect(changed?.file).toBe(SCRIPT);
            expect(printed(changed)).toEqual([
                ' 3  3   export default { template, methods: {',
                ' 4    -     load(id, force) {',
                '    4 +     load(id) {',
                ' 5  5           return id;',
                ' 6  6       },',
            ]);
        });

        it('shows the lines of an element that is gone', () => {
            const { changed } = codeOf(
                'block_missing',
                template('<h2>', '{% block sw_example_card_title %}{{ title }}{% endblock %}', '</h2>'),
                template('<h2>', '{{ title }}', '</h2>'),
            );

            expect(printed(changed)).toEqual([
                ' 1  1   {% block sw_example_card %}',
                ' 2  2   <h2>',
                ' 3    - {% block sw_example_card_title %}{{ title }}{% endblock %}',
                '    3 + {{ title }}',
                ' 4  4   </h2>',
                ' 5  5   {% endblock %}',
            ]);
        });

        it('shows a change in the lines below the line of the element, which belong to its declaration', () => {
            const props = (required: boolean) =>
                cardTree({
                    options: [
                        'props: {',
                        '    title: {',
                        '        type: String,',
                        `        required: ${required},`,
                        '    },',
                        '}',
                    ].join('\n'),
                });
            const { changed } = codeOf('prop_now_required', props(false), props(true));

            expect(printed(changed)).toEqual([
                ' 4  4       title: {',
                ' 5  5           type: String,',
                ' 6    -         required: false,',
                '    6 +         required: true,',
                ' 7  7       },',
                ' 8  8   } };',
            ]);
        });

        it('shows the closest changes that name the element, and its own line between them, when nothing around it changed', () => {
            const item = '{% block sw_example_card_item %}{{ item.name }}{% endblock %}';
            const filler = Array.from({ length: 8 }, (_, index) => `<p>${index}</p>`);
            const { finding, changed } = codeOf(
                'block_scope_missing',
                template('<li v-for="(item, index) in items">', ...filler, item, ...filler, '<i>{{ index }}</i>', '</li>'),
                template('<li v-for="item in items">', ...filler, item, ...filler, '<i>{{ item.id }}</i>', '</li>'),
            );

            expect(finding.at).toBe(`${TEMPLATE}:11`);
            expect(printed(changed)).toEqual([
                ' 1  1   {% block sw_example_card %}',
                ' 2    - <li v-for="(item, index) in items">',
                '    2 + <li v-for="item in items">',
                ' 3  3   <p>0</p>',
                ' 4  4   <p>1</p>',
                '      …',
                `11 11   ${item}`,
                '      …',
                '18 18   <p>6</p>',
                '19 19   <p>7</p>',
                '20    - <i>{{ index }}</i>',
                '   20 + <i>{{ item.id }}</i>',
                '21 21   </li>',
                '22 22   {% endblock %}',
            ]);
        });

        it('cuts a long change down to the lines around the one of the element and says where it is cut', () => {
            const others = Array.from({ length: 40 }, (_, index) => `    other${index}() {},`);
            const base = methods(...others.slice(0, 20), '    load() {},', ...others.slice(20), '    reset() {},');
            const head = methods('    reset() {},');
            const load = explainSourceTrees(base, head, OPTIONS.majorFlags).find(({ element }) =>
                element.endsWith('method:load'),
            );
            const lines = printed(load && changedCode(load, base, head)) ?? [];

            expect(lines).toHaveLength(19);
            expect(lines[0]).toBe('      …');
            expect(lines[9]).toBe('24    -     load() {},');
            expect(lines[18]).toBe('      …');
        });

        it('is missing when the changes of the file are neither near the element nor name it', () => {
            const filler = Array.from({ length: 12 }, (_, index) => `<p>${index}</p>`);
            const base = template(
                '<li v-for="(item, index) in items">',
                '{% block sw_example_card_item %}{% endblock %}',
                '</li>',
                ...filler,
                '<b>old</b>',
            );
            const head = template(
                '<li v-for="(item, index) in items">',
                '{% block sw_example_card_item %}{% endblock %}',
                '</li>',
                ...filler,
                '<b>new</b>',
            );
            const [scope] = explainSourceTrees(
                base,
                template(
                    '<li v-for="item in items">',
                    '{% block sw_example_card_item %}{% endblock %}',
                    '</li>',
                    ...filler,
                    '<b>old</b>',
                ),
                OPTIONS.majorFlags,
            );

            expect(scope.rule).toBe('block_scope_missing');
            expect(changedCode(scope, base, head)).toBeUndefined();
        });
    });

    /**
     * The fix only put the comment above the line of the element as it reads at the head commit. So it showed the
     * code without what the change removed, while the fix is to keep it until the major.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    describe('the code of the fix', () => {
        /** @regression */
        it('brings back what the change removed from the line of the element and puts the comment above it', () => {
            const { fix } = codeOf('param_missing', methods('    load(id, force) {},'), methods('    load(id) {},'));

            expect(fix?.file).toBe(SCRIPT);
            expect(fixed(fix)).toEqual([
                '  export default { template, methods: {',
                '-     load(id) {},',
                '+     /** @bc-change ParameterRemoval version:v6.8.0 parameter:force */',
                '+     load(id, force) {},',
                '  } };',
            ]);
        });

        /** @regression */
        it('keeps a change beside the element that does not name it', () => {
            const { fix } = codeOf(
                'param_missing',
                methods('    load(id, force) {', '        return id;', '    },'),
                methods('    load(id) {', '        return id + 1;', '    },'),
            );

            expect(fixed(fix)).toEqual([
                '  export default { template, methods: {',
                '-     load(id) {',
                '+     /** @bc-change ParameterRemoval version:v6.8.0 parameter:force */',
                '+     load(id, force) {',
                '          return id + 1;',
                '      },',
            ]);
        });

        /** @regression */
        it('brings back a template variable where it went away, with the comment above the block that lost it', () => {
            const item = '    {% block sw_example_card_item %}{{ item.name }}{% endblock %}';
            const { fix } = codeOf(
                'block_scope_missing',
                template('<li v-for="(item, index) in items">', item, '</li>'),
                template('<li v-for="item in items">', item, '</li>'),
            );

            expect(fix?.file).toBe(TEMPLATE);
            expect(fixed(fix)).toEqual([
                '  {% block sw_example_card %}',
                '- <li v-for="item in items">',
                '+ <li v-for="(item, index) in items">',
                '+     {# @bc-change ScopeVariableRemoval version:v6.8.0 variable:index #}',
                `  ${item}`,
                '  </li>',
            ]);
        });

        /** @regression */
        it('brings back the closest changes that name the element when its own lines did not change', () => {
            const item = '{% block sw_example_card_item %}{{ item.name }}{% endblock %}';
            const filler = Array.from({ length: 8 }, (_, index) => `<p>${index}</p>`);
            const { fix } = codeOf(
                'block_scope_missing',
                template('<li v-for="(item, index) in items">', ...filler, item, ...filler, '<i>{{ index }}</i>', '</li>'),
                template('<li v-for="item in items">', ...filler, item, ...filler, '<i>{{ item.id }}</i>', '</li>'),
            );

            expect(fixed(fix)).toEqual([
                '  {% block sw_example_card %}',
                '- <li v-for="item in items">',
                '+ <li v-for="(item, index) in items">',
                '  <p>0</p>',
                '  <p>1</p>',
                '…',
                '  <p>6</p>',
                '  <p>7</p>',
                '+ {# @bc-change ScopeVariableRemoval version:v6.8.0 variable:index #}',
                `  ${item}`,
                '  <p>0</p>',
                '…',
                '  <p>6</p>',
                '  <p>7</p>',
                '- <i>{{ item.id }}</i>',
                '+ <i>{{ index }}</i>',
                '  </li>',
                '  {% endblock %}',
            ]);
        });

        /** @regression */
        it('brings back a change that names the element also when another change is right beside it', () => {
            const item = '{% block sw_example_card_item %}{{ item.name }}{% endblock %}';
            const filler = Array.from({ length: 5 }, (_, index) => `<p>${index}</p>`);
            const { fix } = codeOf(
                'block_scope_missing',
                template('<li v-for="(item, index) in items">', ...filler, '<b>old</b>', item, '</li>'),
                template('<li v-for="item in items">', ...filler, '<b>new</b>', item, '</li>'),
            );

            expect(fixed(fix)).toEqual([
                '  {% block sw_example_card %}',
                '- <li v-for="item in items">',
                '+ <li v-for="(item, index) in items">',
                '  <p>0</p>',
                '  <p>1</p>',
                '…',
                '  <p>4</p>',
                '  <b>new</b>',
                '+ {# @bc-change ScopeVariableRemoval version:v6.8.0 variable:index #}',
                `  ${item}`,
                '  </li>',
            ]);
        });

        /** @regression */
        it('brings a moved block back to where it was and takes it out of where it went', () => {
            const moved = '{% block sw_example_card_moved %}x{% endblock %}';
            const { fix } = codeOf(
                'block_moved_parent',
                template(
                    '{% block sw_example_card_from %}',
                    moved,
                    '{% endblock %}',
                    '{% block sw_example_card_to %}',
                    '{% endblock %}',
                ),
                template(
                    '{% block sw_example_card_from %}',
                    '{% endblock %}',
                    '{% block sw_example_card_to %}',
                    moved,
                    '{% endblock %}',
                ),
            );

            expect(fixed(fix)).toEqual([
                '  {% block sw_example_card %}',
                '  {% block sw_example_card_from %}',
                '+ {# @bc-change BlockMoved version:v6.8.0 parent:sw_example_card_to #}',
                `+ ${moved}`,
                '  {% endblock %}',
                '  {% block sw_example_card_to %}',
                `- ${moved}`,
                '  {% endblock %}',
                '  {% endblock %}',
            ]);
        });

        /** @regression */
        it('brings a moved block back whole after the block it followed, also when its new place is wrapped and indented', () => {
            const { fix } = codeOf(
                'block_moved_parent',
                template(
                    '{% block sw_example_card_state %}',
                    '    {% block sw_example_card_state_select %}',
                    '    <sw-select />',
                    '    {% endblock %}',
                    '',
                    '    {% block sw_example_card_history %}',
                    '    <p>history</p>',
                    '    {% endblock %}',
                    '{% endblock %}',
                ),
                template(
                    '{% block sw_example_card_state %}',
                    '    {% block sw_example_card_state_select %}',
                    '    <sw-select>',
                    '        <template #hint>',
                    '            {% block sw_example_card_history %}',
                    '            <p>history</p>',
                    '            {% endblock %}',
                    '        </template>',
                    '    </sw-select>',
                    '    {% endblock %}',
                    '{% endblock %}',
                ),
            );

            expect(fixed(fix)).toEqual([
                '      <sw-select>',
                '          <template #hint>',
                '-             {% block sw_example_card_history %}',
                '-             <p>history</p>',
                '-             {% endblock %}',
                '          </template>',
                '      </sw-select>',
                '      {% endblock %}',
                '+     {# @bc-change BlockMoved version:v6.8.0 parent:sw_example_card_state_select #}',
                '+     {% block sw_example_card_history %}',
                '+     <p>history</p>',
                '+     {% endblock %}',
                '  {% endblock %}',
                '  {% endblock %}',
            ]);
        });

        /** @regression */
        it('brings back an element that is gone, with the comment above it', () => {
            const { finding, fix } = codeOf(
                'method_missing',
                methods('    load() {},', '    reset() {},'),
                methods('    reset() {},'),
            );

            expect(finding.at).toBe(`${SCRIPT}:3`);
            expect(fixed(fix)).toEqual([
                '  export default { template, methods: {',
                '+     /** @deprecated tag:v6.8.0 - Will be removed. */',
                '+     load() {},',
                '      reset() {},',
                '  } };',
            ]);
        });

        /** @characterization */
        it('is missing for a break that no comment announces', () => {
            const { fix } = codeOf(
                'method_signature_changed',
                methods('    load() { return 1; },'),
                methods('    async load() { return 1; },'),
            );

            expect(fix).toBeUndefined();
        });
    });
});
