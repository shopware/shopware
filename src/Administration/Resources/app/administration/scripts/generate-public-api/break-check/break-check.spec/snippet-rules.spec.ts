/**
 * @sw-package framework
 *
 * What the break check reports for a snippet key: one that is gone, new, announced or moved to another folder,
 * and a change to its placeholders or plural forms.
 */
import { buildModel } from '../../read/build-model';
import type { SourceTree } from '../../source/source-tree';
import { OPTIONS } from '../../testing/example-components';
import { exampleSnippets, SNIPPET_FOLDER, snippetsTree } from '../../testing/example-snippets';
import { classifyChanges, explainChanges } from '../break-check';
import type { Finding } from '../finding';

const KEY = 'sw-example.title';

function check(before: SourceTree, after: SourceTree): Finding[] {
    return classifyChanges(buildModel(before, OPTIONS), buildModel(after, OPTIONS));
}

/** The folder of `sw-example` with these texts below `sw-example`. */
function texts(snippets: Record<string, unknown>, deprecated?: object): SourceTree {
    return exampleSnippets({ 'sw-example': snippets }, deprecated);
}

/** One line per finding: its group, its rule and its element. */
function summary(findings: Finding[]): string[] {
    return findings.map(({ group, rule, element }) => `${group}  ${rule}  ${element}`);
}

/** The plugin code that the finding of a change shows. */
function example(before: SourceTree, after: SourceTree): string[] {
    const [finding] = explainChanges(buildModel(before, OPTIONS), buildModel(after, OPTIONS));

    return finding.detail.example?.lines ?? [];
}

describe('scripts/generate-public-api/break-check/break-check snippet rules', () => {
    describe('a key that comes or goes', () => {
        it('reports a removed key as a break and tells how to announce it in deprecated.json', () => {
            expect(check(texts({ title: 'Example', list: 'List' }), texts({ list: 'List' }))).toEqual([
                {
                    group: 'Break',
                    rule: 'snippet_missing',
                    element: `snippets:sw-example/snippet:${KEY}`,
                    states: ['current', 'major'],
                    at: `src/${SNIPPET_FOLDER}/en.json:1`,
                    explanation: `The snippet key ${KEY} is gone, so plugin code that translates ${KEY} shows the key instead of a text.`,
                    fix:
                        'pattern "Removal". Keep the snippet key and add ' +
                        `"${KEY}": "@deprecated tag:v6.8.0 - Will be removed." to deprecated.json in its snippet folder.`,
                },
            ]);
        });

        it('reports a new key as an addition', () => {
            expect(summary(check(texts({ list: 'List' }), texts({ title: 'Example', list: 'List' })))).toEqual([
                `Addition  snippet_added  snippets:sw-example/snippet:${KEY}`,
            ]);
        });

        it('proposes the rename to a new key with the same placeholders', () => {
            const [missing] = check(texts({ title: 'Example' }), texts({ heading: 'Example' }));

            expect(missing).toMatchObject({
                rule: 'snippet_missing',
                fix:
                    `pattern "Rename". Keep ${KEY} and add "${KEY}": "@deprecated tag:v6.8.0 - ` +
                    'Use {@link sw-example.heading} instead." to deprecated.json in its snippet folder.',
            });
        });

        it('reports nothing for a key that moves to another folder', () => {
            const before = snippetsTree({
                'app/snippet/en.json': { global: { save: 'Save' } },
                [`${SNIPPET_FOLDER}/en.json`]: { global: { title: 'Example' } },
            });
            const after = snippetsTree({
                'app/snippet/en.json': { global: { save: 'Save', title: 'Example' } },
                [`${SNIPPET_FOLDER}/en.json`]: {},
            });

            expect(check(before, after)).toEqual([]);
        });

        it('allows the removal of a key that deprecated.json announced in a released version', () => {
            const before = texts({ title: 'Example', list: 'List' }, { [KEY]: '@deprecated tag:v6.7.0 - Will be removed.' });

            expect(check(before, texts({ list: 'List' }))).toMatchObject([
                {
                    group: 'Allowed',
                    rule: 'deprecated_removal',
                    element: `snippets:sw-example/snippet:${KEY}`,
                },
            ]);
        });

        it('reports a new announcement as information', () => {
            const after = texts({ title: 'Example' }, { [KEY]: '@deprecated tag:v6.8.0 - Will be removed.' });

            expect(summary(check(texts({ title: 'Example' }), after))).toEqual([
                `Info  deprecation_added  snippets:sw-example/snippet:${KEY}`,
            ]);
        });
    });

    describe('a key whose text changes', () => {
        it('reports nothing for a new wording with the same placeholders', () => {
            expect(check(texts({ title: 'Example of {name}' }), texts({ title: '{name} example' }))).toEqual([]);
        });

        it('reports a new placeholder as a break, because callers pass no value for it', () => {
            expect(check(texts({ title: 'Example' }), texts({ title: 'Example of {name}' }))).toMatchObject([
                {
                    group: 'Break',
                    rule: 'snippet_param_added',
                    element: `snippets:sw-example/snippet:${KEY}`,
                    explanation:
                        `The English text of ${KEY} now has the placeholder {name}, so plugin code that translates ` +
                        `${KEY} passes no value for it and shows the text with a gap.`,
                },
            ]);
        });

        it.each(['count', 'n'])('takes {%s} in a text with plural forms as filled by the count', (placeholder) => {
            const before = texts({ title: 'One example | Many examples' });

            expect(check(before, texts({ title: `One example | {${placeholder}} examples` }))).toEqual([]);
        });

        it('reports {count} as a new placeholder of a text that had no plural forms, whose callers pass no count', () => {
            expect(summary(check(texts({ title: 'Examples' }), texts({ title: 'One example | {count} examples' })))).toEqual(
                [
                    `Break  snippet_param_added  snippets:sw-example/snippet:${KEY}`,
                    `Info  snippet_plural_forms_changed  snippets:sw-example/snippet:${KEY}`,
                ],
            );
        });

        it('tells that callers of a text without plural forms get the first of its new forms', () => {
            expect(check(texts({ title: 'Examples' }), texts({ title: 'One example | Many examples' }))).toMatchObject([
                {
                    group: 'Info',
                    rule: 'snippet_plural_forms_changed',
                    explanation:
                        `The English text of ${KEY} now has 2 plural forms instead of none, so plugin code that ` +
                        `translates ${KEY} without a plural count shows its first form, and plugin texts that ` +
                        `override ${KEY} no longer have the same forms.`,
                },
            ]);
        });

        it('reports a text that becomes a list as a break, because $t shows the key of a list', () => {
            expect(check(texts({ title: 'Open' }), texts({ title: ['Open', 'Save'] }))).toMatchObject([
                {
                    group: 'Break',
                    rule: 'snippet_list_changed',
                    explanation:
                        `The English text of ${KEY} is a list of texts now, so plugin code that translates ${KEY} ` +
                        'with $t shows the key instead of a text.',
                    fix:
                        `pattern "Rename". Keep ${KEY} as it was, add the new text under a new key, and add ` +
                        `"${KEY}": "@deprecated tag:v6.8.0 - Use {@link <new key>} instead." to deprecated.json in its snippet folder.`,
                },
            ]);
        });

        it('reports a list that becomes a text as a break, because $tm returns a text then', () => {
            expect(summary(check(texts({ title: ['Open', 'Save'] }), texts({ title: 'Open' })))).toEqual([
                `Break  snippet_list_changed  snippets:sw-example/snippet:${KEY}`,
            ]);
        });

        it('reports placeholders that the text no longer has as information for texts that override it', () => {
            expect(check(texts({ title: 'Example of {firstname} {lastname}' }), texts({ title: 'Example' }))).toMatchObject([
                {
                    group: 'Info',
                    rule: 'snippet_param_missing',
                    explanation:
                        `The English text of ${KEY} no longer has the placeholders {firstname}, {lastname}, so plugin ` +
                        `texts that override ${KEY} and use them show nothing for them.`,
                },
            ]);
        });

        it('reports a new number of plural forms as information', () => {
            const before = texts({ title: 'No examples | One example | {count} examples' });

            expect(check(before, texts({ title: 'One example | {count} examples' }))).toMatchObject([
                {
                    group: 'Info',
                    rule: 'snippet_plural_forms_changed',
                    explanation:
                        `The English text of ${KEY} now has 2 plural forms instead of 3, so a count can select ` +
                        `another form than before, and plugin texts that override ${KEY} no longer have the same forms.`,
                },
            ]);
        });
    });

    describe('the plugin code of a finding', () => {
        it.each([
            [{ title: 'Example' }, ["const text = this.$t('sw-example.title');"]],
            [{ title: 'Example of {name}' }, ["const text = this.$t('sw-example.title', { name });"]],
            [{ title: 'Row {0} of {1}' }, ["const text = this.$t('sw-example.title', [value0, value1]);"]],
            [{ title: 'One | {count} of {name}' }, ["const text = this.$t('sw-example.title', { name }, count);"]],
            [{ title: 'One | {n} examples' }, ["const text = this.$t('sw-example.title', count);"]],
            [{ title: ['Open', 'Save'] }, ["const texts = this.$tm('sw-example.title');"]],
        ])('translates %j as plugin code does', (snippets, lines) => {
            expect(example(texts(snippets), texts({}))).toEqual(lines);
        });
    });
});
