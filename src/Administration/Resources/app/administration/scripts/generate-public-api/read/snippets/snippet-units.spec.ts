/**
 * @sw-package framework
 *
 * What the snapshot says about the snippet keys of a folder: which folders count, how the keys and their
 * signatures read, which file wins, and what `deprecated.json` announces.
 */
import { version as PARSER_VERSION } from '@intlify/message-compiler/package.json';
import { version as VUE_I18N_VERSION } from 'vue-i18n/package.json';
import type { SourceTree } from '../../source/source-tree';
import { snapshotOf } from '../../snapshot/snapshot';
import { OPTIONS } from '../../testing/example-components';
import { exampleSnippets, SNIPPET_FOLDER, SNIPPET_REPORT, snippetsTree } from '../../testing/example-snippets';

function files(tree: SourceTree): Record<string, string> {
    return snapshotOf(tree, OPTIONS).files;
}

/** The lines of the outline in a report, without the empty ones. */
function outline(tree: SourceTree, report = SNIPPET_REPORT): string[] {
    const [, block = ''] = /```text\n([\s\S]*?)\n```/.exec(files(tree)[report] ?? '') ?? [];

    return block.split('\n').filter((line) => line !== '');
}

function keys(en: object): string[] {
    const lines = outline(exampleSnippets(en));

    return lines.slice(lines.indexOf('keys') + 1);
}

function index(tree: SourceTree): Record<string, unknown> {
    return JSON.parse(files(tree)['index.json']) as Record<string, unknown>;
}

describe('scripts/generate-public-api/read/snippets/snippet-units', () => {
    it('reads the texts with the parser of the vue-i18n version that the Administration uses', () => {
        expect(PARSER_VERSION).toBe(VUE_I18N_VERSION);
    });

    describe('the folders', () => {
        it('reports every folder the server loads, named by the folder above it', () => {
            const tree = snippetsTree({
                'app/snippet/en.json': { global: { default: { save: 'Save' } } },
                'module/sw-example/snippet/en.json': { 'sw-example': { title: 'Example' } },
                'app/component/base/sw-example-card/snippet/en.json': { 'sw-example-card': { title: 'Card' } },
            });

            expect(Object.keys(files(tree)).filter((file) => file.endsWith('snippet.api.md'))).toEqual([
                'app/snippet.api.md',
                'module/sw-example/snippet.api.md',
                'app/component/base/sw-example-card/snippet.api.md',
            ]);
            expect(outline(tree, 'app/snippet.api.md').slice(0, 2)).toEqual([
                'snippets app',
                '  source src/app/snippet/en.json',
            ]);
            expect(index(tree).snippetFiles).toEqual({
                app: { file: 'app/snippet', sources: ['src/app/snippet/en.json'] },
                'sw-example': { file: 'module/sw-example/snippet', sources: ['src/module/sw-example/snippet/en.json'] },
                'sw-example-card': {
                    file: 'app/component/base/sw-example-card/snippet',
                    sources: ['src/app/component/base/sw-example-card/snippet/en.json'],
                },
            });
        });

        it('reads the files in folders below a snippet folder as part of it', () => {
            const tree = snippetsTree({
                [`${SNIPPET_FOLDER}/en.json`]: { 'sw-example': { title: 'Example' } },
                [`${SNIPPET_FOLDER}/detail/en.json`]: { 'sw-example': { detail: { title: 'Detail' } } },
            });

            expect(outline(tree)).toEqual([
                'snippets sw-example',
                `  source src/${SNIPPET_FOLDER}/detail/en.json`,
                `  source src/${SNIPPET_FOLDER}/en.json`,
                'keys',
                '  sw-example.detail.title',
                '  sw-example.title',
            ]);
        });

        it('skips folders the server does not load and languages other than English', () => {
            const tree = snippetsTree({
                [`${SNIPPET_FOLDER}/de.json`]: { 'sw-example': { title: 'Beispiel' } },
                'module/sw-example/page/sw-example-list/snippet/en.json': { 'sw-example': { list: 'List' } },
                'app/component/base/snippet/en.json': { base: { title: 'Base' } },
                'app/snippet/sw-example.spec/__fixtures__/en.json': { fixture: 'Fixture' },
            });

            expect(Object.keys(files(tree)).filter((file) => file.endsWith('snippet.api.md'))).toEqual([]);
        });
    });

    describe('the keys', () => {
        it('flattens the keys with dots and sorts them', () => {
            expect(keys({ 'sw-example': { list: { title: 'List' }, detail: { title: 'Detail' } } })).toEqual([
                '  sw-example.detail.title',
                '  sw-example.list.title',
            ]);
        });

        it('shows the named and positional placeholders of a key, but no literal', () => {
            expect(
                keys({
                    'sw-example': {
                        greeting: 'Hello {lastname}, {firstname}!',
                        position: 'Row {0} of {1}',
                        mail: "Write to info{'@'}example.com",
                    },
                }),
            ).toEqual([
                '  sw-example.greeting  {firstname, lastname}',
                '  sw-example.mail',
                '  sw-example.position  {0, 1}',
            ]);
        });

        it('shows the number of plural forms with the placeholders of all forms', () => {
            expect(keys({ 'sw-example': { products: 'No products | One product | {count} products' } })).toEqual([
                '  sw-example.products  {count}  plural/3',
            ]);
        });

        it('shows an array of texts as a list with the placeholders of all of them', () => {
            expect(keys({ 'sw-example': { steps: ['Open {page}', 'Click {button}'] } })).toEqual([
                '  sw-example.steps  {button, page}  list',
            ]);
        });

        it('notes a key whose value the Administration cannot show and keeps it out of the keys', () => {
            const tree = exampleSnippets({ 'sw-example': { count: 3, broken: 'Hello {name', title: 'Example' } });

            expect(outline(tree).slice(2)).toEqual([
                'keys',
                '  sw-example.title',
                'notes',
                expect.stringMatching(/^ {2}invalid-text sw-example\.broken /),
                '  no-text sw-example.count',
            ]);
        });

        it('fails on a file that is no valid JSON, because the server skips it', () => {
            const tree = snippetsTree({ [`${SNIPPET_FOLDER}/en.json`]: '{ "sw-example": { "title": "Example", } }' });

            expect(() => files(tree)).toThrow(`src/${SNIPPET_FOLDER}/en.json is no valid JSON, so the server skips it`);
        });
    });

    describe('en.json and en-GB.json', () => {
        it('reads the keys of en-GB.json, which older versions used', () => {
            const tree = snippetsTree({ [`${SNIPPET_FOLDER}/en-GB.json`]: { 'sw-example': { title: 'Example' } } });

            expect(outline(tree)).toEqual([
                'snippets sw-example',
                `  source src/${SNIPPET_FOLDER}/en-GB.json`,
                'keys',
                '  sw-example.title',
            ]);
        });

        it('lets a key of en-GB.json win over the same key of en.json, as the server merges them', () => {
            const tree = snippetsTree({
                [`${SNIPPET_FOLDER}/en.json`]: { 'sw-example': { title: 'Example', list: 'List' } },
                [`${SNIPPET_FOLDER}/en-GB.json`]: { 'sw-example': { title: 'Example of {name}' } },
            });

            expect(outline(tree)).toEqual([
                'snippets sw-example',
                `  source src/${SNIPPET_FOLDER}/en.json`,
                `  source src/${SNIPPET_FOLDER}/en-GB.json`,
                'keys',
                '  sw-example.list',
                '  sw-example.title  {name}',
            ]);
        });
    });

    describe('a key in two folders', () => {
        it('maps the key to both folders in the index', () => {
            const tree = snippetsTree({
                'app/snippet/en.json': { global: { title: 'Shopware' } },
                [`${SNIPPET_FOLDER}/en.json`]: { global: { title: 'Shopware' } },
            });

            expect(index(tree).snippets).toEqual({ 'global.title': ['app', 'sw-example'] });
        });

        it('fails when the two folders give the key different placeholders, as the result depends on the order', () => {
            const tree = snippetsTree({
                'app/snippet/en.json': { global: { title: 'Shopware' } },
                [`${SNIPPET_FOLDER}/en.json`]: { global: { title: 'Shopware {version}' } },
            });

            expect(() => files(tree)).toThrow(
                `The snippet key global.title has different placeholders or plural forms in src/app/snippet and in src/${SNIPPET_FOLDER}.`,
            );
        });
    });

    describe('deprecated.json', () => {
        it('marks a key with the marker that deprecated.json gives it', () => {
            const tree = exampleSnippets(
                { 'sw-example': { title: 'Example', legacy: 'Legacy' } },
                { 'sw-example.legacy': '@deprecated tag:v6.8.0 - Will be removed.' },
            );

            expect(outline(tree).slice(-2)).toEqual([
                '  sw-example.legacy  [deprecated tag:v6.8.0]',
                '  sw-example.title',
            ]);
        });

        it.each([
            [
                { 'sw-example.gone': '@deprecated tag:v6.8.0 - Will be removed.' },
                `src/${SNIPPET_FOLDER}/deprecated.json marks the key sw-example.gone, which the folder does not define.`,
            ],
            [
                { 'sw-example.title': 'Will be removed.' },
                `src/${SNIPPET_FOLDER}/deprecated.json gives sw-example.title no valid marker`,
            ],
            [
                { 'sw-example.title': '@experimental stableVersion:v6.8.0' },
                `src/${SNIPPET_FOLDER}/deprecated.json gives sw-example.title no valid marker`,
            ],
            [
                ['sw-example.title'],
                `src/${SNIPPET_FOLDER}/deprecated.json has to be an object of snippet keys and their markers.`,
            ],
        ])('fails on a deprecated.json that is %j', (deprecated, message) => {
            expect(() => files(exampleSnippets({ 'sw-example': { title: 'Example' } }, deprecated))).toThrow(message);
        });
    });
});
