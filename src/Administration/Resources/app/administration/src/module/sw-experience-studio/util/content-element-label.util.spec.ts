import type { ContentElementNode } from 'src/core/service/content-element.types';
import { getContentElementLabelSegments, PREVIEW_LABEL_MAX_LENGTH } from './content-element-label.util';

const SYSTEM_LANGUAGE_ID = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';
const GERMAN_LANGUAGE_ID = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

function makeElement(properties: Record<string, unknown>): ContentElementNode {
    return {
        component: 'Sw:Product:Slider',
        properties,
    } as ContentElementNode;
}

type ElementType = Parameters<typeof getContentElementLabelSegments>[1];

/** The label as plain text, as tooltips and accessible names read it. */
function getContentElementLabel(
    element: ContentElementNode,
    elementType: ElementType,
    languageId: string,
    fallback?: string,
): string {
    return getContentElementLabelSegments(element, elementType, [languageId, SYSTEM_LANGUAGE_ID], { fallback })
        .map((segment) => segment.text)
        .join('');
}

function declare(declarations: Record<string, Record<string, unknown>>, previewProperty?: string): ElementType {
    return { properties: declarations, previewProperty } as unknown as ElementType;
}

describe('module/sw-experience-studio/util/content-element-label.util', () => {
    it('returns the selected entry of a declared translatable property as the label', () => {
        expect(
            getContentElementLabel(
                makeElement({
                    title: {
                        [GERMAN_LANGUAGE_ID]: 'Hallo',
                        [SYSTEM_LANGUAGE_ID]: 'Hello',
                    },
                }),
                declare({ title: { translatable: true } }),
                SYSTEM_LANGUAGE_ID,
            ),
        ).toBe('Hello');
    });

    it('reads the selected language even when the system-language entry comes first', () => {
        expect(
            getContentElementLabel(
                makeElement({ title: { [SYSTEM_LANGUAGE_ID]: 'Hello', [GERMAN_LANGUAGE_ID]: 'Hallo' } }),
                declare({ title: { translatable: true } }),
                GERMAN_LANGUAGE_ID,
            ),
        ).toBe('Hallo');
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468908
     */
    it('shows the system-language name when the selected translation is missing', () => {
        expect(
            getContentElementLabel(
                makeElement({
                    title: { [SYSTEM_LANGUAGE_ID]: 'Hello' },
                }),
                declare({ title: { translatable: true } }),
                GERMAN_LANGUAGE_ID,
            ),
        ).toBe('Hello');
    });

    it.each(['', '   '])('uses the Administration type label for an empty selected translation %j', (title) => {
        expect(
            getContentElementLabel(
                makeElement({ title: { [SYSTEM_LANGUAGE_ID]: 'Hello', [GERMAN_LANGUAGE_ID]: title } }),
                declare({ title: { translatable: true } }),
                GERMAN_LANGUAGE_ID,
                'Slider type',
            ),
        ).toBe('Slider type');
    });

    /** @characterization */
    it.each(['', '   '])('uses the type label for a blank title %j that is the preview property', (title) => {
        expect(
            getContentElementLabel(
                makeElement({ title: { [SYSTEM_LANGUAGE_ID]: title } }),
                declare({ title: { translatable: true } }, 'title'),
                SYSTEM_LANGUAGE_ID,
                'Text type',
            ),
        ).toBe('Text type');
    });

    it('falls through to the next key when the language map has no selected-language entry', () => {
        expect(
            getContentElementLabel(
                makeElement({
                    // the unresolvable map sits on the first key checked, so the fallback proves the fall-through
                    name: { [GERMAN_LANGUAGE_ID]: 'Hallo' },
                    title: 'Fallback title',
                }),
                declare({ name: { translatable: true }, title: { translatable: false } }),
                SYSTEM_LANGUAGE_ID,
            ),
        ).toBe('Fallback title');
    });

    it('falls back to the component name when the only language map has no selected-language entry', () => {
        expect(
            getContentElementLabel(
                makeElement({
                    title: { [GERMAN_LANGUAGE_ID]: 'Hallo' },
                }),
                declare({ title: { translatable: true } }),
                SYSTEM_LANGUAGE_ID,
            ),
        ).toBe('Slider');
    });

    it.each([
        [
            'boolean',
            true,
        ],
        [
            'number',
            42,
        ],
    ])('skips a key whose language map resolves to a %s entry', (_label, entry) => {
        expect(
            getContentElementLabel(
                makeElement({
                    name: { [SYSTEM_LANGUAGE_ID]: entry },
                    title: 'Fallback title',
                }),
                declare({ name: { translatable: true }, title: { translatable: false } }),
                SYSTEM_LANGUAGE_ID,
            ),
        ).toBe('Fallback title');
    });

    it('skips an object value of a non-translatable label key and uses the next key', () => {
        expect(
            getContentElementLabel(
                makeElement({
                    name: { first: 'Ada', last: 'Lovelace' },
                    title: 'Fallback title',
                }),
                declare({ name: { translatable: false }, title: { translatable: false } }),
                SYSTEM_LANGUAGE_ID,
            ),
        ).toBe('Fallback title');
    });

    it('uses only string values when the element type is not in the store', () => {
        expect(
            getContentElementLabel(
                makeElement({
                    name: { [SYSTEM_LANGUAGE_ID]: 'Hello' },
                    title: 'Fallback title',
                }),
                undefined,
                SYSTEM_LANGUAGE_ID,
            ),
        ).toBe('Fallback title');
    });

    it('returns a bare string property as the label', () => {
        expect(
            getContentElementLabel(
                makeElement({ name: 'Headline' }),
                declare({ name: { translatable: false } }),
                SYSTEM_LANGUAGE_ID,
            ),
        ).toBe('Headline');
    });

    it('prefers the label key over title', () => {
        expect(
            getContentElementLabel(
                makeElement({ label: 'Teaser label', title: 'Teaser title' }),
                declare({ label: { translatable: false }, title: { translatable: false } }),
                SYSTEM_LANGUAGE_ID,
            ),
        ).toBe('Teaser label');
    });

    it('returns the selected entry of a declared translatable label key', () => {
        expect(
            getContentElementLabel(
                makeElement({ label: { [SYSTEM_LANGUAGE_ID]: 'Teaser', [GERMAN_LANGUAGE_ID]: 'Anreißer' } }),
                declare({ label: { translatable: true } }),
                GERMAN_LANGUAGE_ID,
            ),
        ).toBe('Anreißer');
    });

    it('prefers the name key over title when both resolve to a non-blank value', () => {
        expect(
            getContentElementLabel(
                makeElement({
                    name: { [SYSTEM_LANGUAGE_ID]: 'System-language name' },
                    title: 'Title string',
                }),
                declare({ name: { translatable: true }, title: { translatable: false } }),
                SYSTEM_LANGUAGE_ID,
            ),
        ).toBe('System-language name');
    });

    it('returns the type-label fallback when the only language map has no selected-language entry', () => {
        expect(
            getContentElementLabel(
                makeElement({
                    title: { [GERMAN_LANGUAGE_ID]: 'Hallo' },
                }),
                declare({ title: { translatable: true } }),
                SYSTEM_LANGUAGE_ID,
                'Bild',
            ),
        ).toBe('Bild');
    });

    it('returns the type-label fallback for an element without an authored label', () => {
        expect(
            getContentElementLabel(
                { id: 'element-1', component: 'Sw:Media:Image', properties: {} },
                declare({ title: { translatable: false } }),
                SYSTEM_LANGUAGE_ID,
                'Bild',
            ),
        ).toBe('Bild');
    });

    it('prefers an authored label over the type-label fallback', () => {
        expect(
            getContentElementLabel(
                { id: 'element-1', component: 'Sw:Media:Image', properties: { title: 'Mein Bild' } },
                declare({ title: { translatable: false } }),
                SYSTEM_LANGUAGE_ID,
                'Bild',
            ),
        ).toBe('Mein Bild');
    });

    it('returns the type-label fallback for an element without properties', () => {
        expect(
            getContentElementLabel(
                { id: 'element-1', component: 'Sw:Media:Image' },
                declare({ title: { translatable: false } }),
                SYSTEM_LANGUAGE_ID,
                'Bild',
            ),
        ).toBe('Bild');
    });

    /** @characterization */
    it('shows the whole component name when it has no last segment', () => {
        expect(getContentElementLabel({ id: 'element-1', component: 'Sw:', properties: {} }, null, SYSTEM_LANGUAGE_ID)).toBe(
            'Sw:',
        );
    });

    it('keeps an empty type-label fallback instead of the component name', () => {
        expect(
            getContentElementLabel(
                { id: 'element-1', component: 'Sw:Media:Image', properties: {} },
                undefined,
                SYSTEM_LANGUAGE_ID,
                '',
            ),
        ).toBe('');
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932
     * @seeException Decided in this pull request: type names and technical slot names did not tell the rows apart,
     * so slots show a translatable title, elements their own content, and the type moves to the icon.
     */
    describe('preview property', () => {
        const RICH_TEXT = { type: 'string', translatable: false, adminUI: { component: 'text-editor' } };
        const PLAIN_TEXT = { type: 'string', translatable: false, adminUI: { component: 'text' } };

        function previewLabelOf(
            text: unknown,
            otherProperties: Record<string, unknown> = {},
            declaration: Record<string, unknown> = RICH_TEXT,
        ): string {
            return getContentElementLabel(
                makeElement({ text, ...otherProperties }),
                declare({ text: declaration, title: { translatable: false } }, 'text'),
                SYSTEM_LANGUAGE_ID,
                'Text type',
            );
        }

        /** @behavior */
        it('prefers the preview value over an authored name', () => {
            expect(previewLabelOf('Winter sale', { name: 'Internal name', title: 'Title' })).toBe('Winter sale');
        });

        /** @behavior */
        it.each([
            ['an empty value', ''],
            ['whitespace', ' \n\t '],
            ['tags without text', '<p><br></p><img src="x.png">'],
            ['entities that are whitespace', '<p>&nbsp;</p>'],
            ['a missing value', undefined],
            ['a value that is no string', 42],
        ])('falls through to the authored name for %s', (_label, text) => {
            expect(previewLabelOf(text, { title: 'Authored title' })).toBe('Authored title');
        });

        /** @behavior */
        it('falls through to the type label when neither a preview value nor a name exists', () => {
            expect(previewLabelOf('<p></p>')).toBe('Text type');
        });

        describe('translatable', () => {
            const elementType = declare({ text: { ...RICH_TEXT, translatable: true } }, 'text');

            function translatedLabelOf(text: unknown, languageId: string): string {
                return getContentElementLabel(makeElement({ text }), elementType, languageId, 'Text type');
            }

            /** @characterization */
            it('reads the selected language', () => {
                const text = { [SYSTEM_LANGUAGE_ID]: '<p>Hello</p>', [GERMAN_LANGUAGE_ID]: '<p>Hallo</p>' };

                expect(translatedLabelOf(text, GERMAN_LANGUAGE_ID)).toBe('Hallo');
            });

            /**
             * @behavior
             * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468908
             */
            it('shows the system-language entry for a language without an entry, as the storefront serves it', () => {
                expect(translatedLabelOf({ [SYSTEM_LANGUAGE_ID]: '<p>Hello</p>' }, GERMAN_LANGUAGE_ID)).toBe('Hello');
            });

            /** @characterization */
            it('keeps an empty entry of the selected language instead of another language', () => {
                const text = { [SYSTEM_LANGUAGE_ID]: '<p>Hello</p>', [GERMAN_LANGUAGE_ID]: '' };

                expect(translatedLabelOf(text, GERMAN_LANGUAGE_ID)).toBe('Text type');
            });

            /** @characterization */
            it('inherits no language other than the system language', () => {
                expect(translatedLabelOf({ [GERMAN_LANGUAGE_ID]: '<p>Hallo</p>' }, SYSTEM_LANGUAGE_ID)).toBe('Text type');
            });

            /** @characterization */
            it.each([
                ['no value', undefined],
                ['a number entry', { [SYSTEM_LANGUAGE_ID]: 7 }],
                ['a boolean entry', { [SYSTEM_LANGUAGE_ID]: true }],
            ])('falls through to the type label for %s', (_case, text) => {
                expect(translatedLabelOf(text, SYSTEM_LANGUAGE_ID)).toBe('Text type');
            });
        });

        describe('rich text', () => {
            /** @characterization */
            it('strips nested tags, decodes entities and collapses whitespace', () => {
                expect(
                    previewLabelOf(
                        '<h2>Tom &amp; Jerry</h2>\n<p>  5&nbsp;&lt;&nbsp;6, <em>said <b>the</b> cat</em>.<br>Really</p>',
                    ),
                ).toBe('Tom & Jerry 5 < 6, said the cat. Really');
            });

            /** @characterization */
            it('keeps inline markup from splitting a word', () => {
                expect(previewLabelOf('<p>Wel<b>come</b></p>')).toBe('Welcome');
            });

            /** @characterization */
            it('keeps inline mapping tokens as written', () => {
                expect(previewLabelOf('<p>Buy the {{map:product.name}} today</p>')).toBe(
                    'Buy the {{map:product.name}} today',
                );
            });

            /** @characterization */
            it('reads a property as HTML that allows inline mapping, whatever its control', () => {
                expect(previewLabelOf('<p>Mapped</p>', {}, { type: 'string', inlineMappable: true, adminUI: null })).toBe(
                    'Mapped',
                );
            });

            /** @characterization */
            it('drops script and style content and leaves the payload out of the live document', () => {
                // The script and style elements follow text, so the parser keeps them in the body.
                const label = previewLabelOf(
                    '<p onclick="alert(1)">Safe</p><script>window.previewLabelPwned = true</script>' +
                        '<div><style>p { color: red }</style><img src="x" onerror="alert(1)">text</div>',
                );

                expect(label).toBe('Safe text');
                expect(document.querySelector('script, style, img, p[onclick]')).toBeNull();
            });

            /** @characterization */
            it('parses the markup only through DOMParser, in a document of its own', () => {
                const parse = jest.spyOn(DOMParser.prototype, 'parseFromString');
                const html = '<p>Parsed <b>once</b></p>';

                expect(previewLabelOf(html)).toBe('Parsed once');
                expect(parse.mock.calls).toEqual([[html, 'text/html']]);
                expect(parse.mock.results[0].value).not.toBe(document);

                parse.mockRestore();
            });

            /** @characterization */
            it('returns escaped markup as text, for the caller to render as text', () => {
                expect(previewLabelOf('&lt;script&gt;alert(1)&lt;/script&gt;')).toBe('<script>alert(1)</script>');
            });
        });

        describe('plain text', () => {
            /** @characterization */
            it.each([
                ['a<b', 'a<b'],
                ['Sizes <M and >L', 'Sizes <M and >L'],
                ['R&D &copy 2026 &amp; later', 'R&D &copy 2026 &amp; later'],
                ['<b>Bold</b> offer', '<b>Bold</b> offer'],
                ['  two\n lines\t here ', 'two lines here'],
            ])('keeps %j as written apart from whitespace', (title, expected) => {
                expect(previewLabelOf(title, {}, PLAIN_TEXT)).toBe(expected);
            });

            /** @characterization */
            it('never parses a plain-text value', () => {
                const parse = jest.spyOn(DOMParser.prototype, 'parseFromString');

                previewLabelOf('<img src=x onerror=alert(1)>', {}, PLAIN_TEXT);
                previewLabelOf('<i>undeclared control</i>', {}, { type: 'string', adminUI: null });

                expect(parse).not.toHaveBeenCalled();

                parse.mockRestore();
            });

            /** @characterization */
            it('treats a preview property the type does not declare as plain text', () => {
                expect(
                    getContentElementLabel(makeElement({ text: 'a <b> c' }), declare({}, 'text'), SYSTEM_LANGUAGE_ID),
                ).toBe('a <b> c');
            });

            /** @characterization */
            it('caps a long value like rich text', () => {
                expect(previewLabelOf('x'.repeat(PREVIEW_LABEL_MAX_LENGTH + 1), {}, PLAIN_TEXT)).toBe(
                    `${'x'.repeat(PREVIEW_LABEL_MAX_LENGTH)}…`,
                );
            });
        });

        /** @characterization */
        it('caps a long value at the maximum length with an ellipsis', () => {
            const exact = 'a'.repeat(PREVIEW_LABEL_MAX_LENGTH);

            expect(previewLabelOf(`<p>${exact}</p>`)).toBe(exact);
            expect(previewLabelOf(`<p>${exact}b</p>`)).toBe(`${exact}…`);
        });

        /** @characterization */
        it('cuts between characters, not inside a surrogate pair, and leaves no space before the ellipsis', () => {
            const words = `${'😀'.repeat(PREVIEW_LABEL_MAX_LENGTH - 1)} tail`;

            expect(previewLabelOf(words)).toBe(`${'😀'.repeat(PREVIEW_LABEL_MAX_LENGTH - 1)}…`);
        });

        /** @characterization */
        it('shows the same label for a huge value as for its start', () => {
            const start = `<p>${'word '.repeat(40)}</p>`;

            expect(previewLabelOf(start + '<p>more</p>'.repeat(20000))).toBe(previewLabelOf(start + '<p>more</p>'));
            expect(previewLabelOf('word '.repeat(400000), {}, PLAIN_TEXT)).toBe(
                previewLabelOf('word '.repeat(40), {}, PLAIN_TEXT),
            );
        });

        /** @characterization */
        it('finds the visible text behind any amount of markup at the start of the value', () => {
            const inlineImage = `<img src="data:image/png;base64,${'A'.repeat(50000)}">`;
            const styledWrappers = '<span style="color: red; font-family: Arial"></span>'.repeat(500);

            const emptyBlocks = '<p></p>\n<p><br></p>\n'.repeat(6000);

            expect(previewLabelOf(`<p>${inlineImage}${styledWrappers}</p>${emptyBlocks}<p>Visible text</p>`)).toBe(
                'Visible text',
            );
        });

        /** @characterization */
        it('reads only the start of one huge run of text', () => {
            expect(previewLabelOf(`<p>${'word '.repeat(400000)}</p>`)).toBe(previewLabelOf(`<p>${'word '.repeat(40)}</p>`));
        });

        /** @characterization */
        it('ignores a preview property on an element whose type declares none', () => {
            expect(
                getContentElementLabel(
                    makeElement({ text: '<p>Content</p>', title: 'Authored title' }),
                    declare({ text: RICH_TEXT, title: { translatable: false } }),
                    SYSTEM_LANGUAGE_ID,
                ),
            ).toBe('Authored title');
        });
    });

    it('returns the trailing component segment for an unnamed element without a type-label fallback', () => {
        expect(
            getContentElementLabel(
                { id: 'element-1', component: 'Sw:Media:Image', properties: {} },
                undefined,
                SYSTEM_LANGUAGE_ID,
            ),
        ).toBe('Image');
    });
});
