/**
 * @sw-package framework
 */

import { compile } from '@vue/compiler-dom';
import {
    MULTI_ROOT,
    SLOT_IN_BLOCK,
    TWIG_COMMENT_MARKER,
    assertBlockSlots,
    assertSingleRoot,
    hoistBlockSlots,
    moveRootTwigCommentsOutOfTemplate,
} from './transform-template';

/** Both inputs are the same markup unless a test needs the guard insertion to differ. */
function inspectRoots(converted: string, normalized: string = converted): string[] {
    return assertSingleRoot(converted, normalized);
}

describe('assert-single-root', () => {
    it('accepts a single block around a single element', () => {
        expect(inspectRoots('<sw-block name="a"><div>content</div></sw-block>')).toEqual([]);
    });

    it('accepts nested blocks around a single element', () => {
        expect(inspectRoots('<sw-block name="a"><sw-block name="b"><div>content</div></sw-block></sw-block>')).toEqual([]);
    });

    it('ignores whitespace and comments when counting roots', () => {
        expect(inspectRoots('\n<!-- note -->\n<sw-block name="a">\n<div>content</div>\n</sw-block>\n')).toEqual([]);
    });

    it('reports a second top-level block that used to render nothing', () => {
        expect(inspectRoots('<sw-block name="a"><div>a</div></sw-block><sw-block name="b"></sw-block>')).toEqual([
            MULTI_ROOT,
        ]);
    });

    it('accepts two top-level blocks that each rendered a root of their own', () => {
        expect(inspectRoots('<sw-block name="a"><div>a</div></sw-block><sw-block name="b"><div>b</div></sw-block>')).toEqual(
            [],
        );
    });

    it('reports a v-if chain the conversion split across two blocks', () => {
        const converted =
            '<sw-block name="a"><div v-if="on">a</div></sw-block><sw-block name="b"><div v-else>b</div></sw-block>';
        const normalized =
            '<sw-block name="a"><div v-if="on">a</div></sw-block><sw-block name="b"><template v-if="(on)"><!-- guard --></template><div v-else>b</div></sw-block>';

        expect(inspectRoots(converted, normalized)).toEqual([MULTI_ROOT]);
    });

    it('accepts a block that already held several elements', () => {
        expect(inspectRoots('<sw-block name="a"><div>a</div><div>b</div></sw-block>')).toEqual([]);
    });

    it('accepts a top-level v-if chain that a single block keeps together', () => {
        expect(inspectRoots('<sw-block name="a"><div v-if="on">a</div><div v-else>b</div></sw-block>')).toEqual([]);
    });

    it('accepts markup without any block', () => {
        expect(inspectRoots('<div>content</div>')).toEqual([]);
    });
});

/**
 * Pairs the verdict with Vue's own opinion of the markup, so an accepted template cannot pass for
 * the wrong reason — a typo Vue rejects would otherwise look like "no named slot found".
 */
function inspectSlots(template: string): { errors: string[]; blockers: string[] } {
    const errors: string[] = [];

    compile(template, { onError: (error) => errors.push(error.message) });

    return { errors, blockers: assertBlockSlots(template) };
}

const ACCEPTED = { errors: [], blockers: [] };

describe('scripts/codemods/sfc-migration/assert-block-slots', () => {
    describe('blocked: the named slot is a direct child of a converted block', () => {
        it.each([
            ['shorthand', '<sw-block name="a"><template #footer>x</template></sw-block>'],
            ['v-slot longhand', '<sw-block name="a"><template v-slot:footer>x</template></sw-block>'],
            ['on a non-template element', '<sw-block name="a"><mt-button v-slot:footer="x">{{ x }}</mt-button></sw-block>'],
            ['dynamic slot argument', '<sw-block name="a"><template #[dynamicName]>x</template></sw-block>'],
            [
                'nested converted block',
                '<sw-block name="a"><sw-block name="b"><template #footer>x</template></sw-block></sw-block>',
            ],
        ])('reports a %s named slot', (_label, template) => {
            expect(assertBlockSlots(template)).toEqual([SLOT_IN_BLOCK]);
        });

        it('reports one blocker per template, not one per swallowed slot', () => {
            const template =
                '<sw-block name="a">' +
                '<template #header>h</template>' +
                '<template #footer>f</template>' +
                '<template #actions>a</template>' +
                '</sw-block>';

            expect(assertBlockSlots(template)).toEqual([SLOT_IN_BLOCK]);
        });
    });

    describe('allowed', () => {
        it('accepts a named slot on a child component inside the block', () => {
            expect(
                inspectSlots('<sw-block name="a"><sw-modal><template #footer>x</template></sw-modal></sw-block>'),
            ).toEqual(ACCEPTED);
        });

        it('accepts a converted block nested inside a named slot', () => {
            expect(
                inspectSlots('<sw-modal><template #footer><sw-block name="a">x</sw-block></template></sw-modal>'),
            ).toEqual(ACCEPTED);
        });

        // The build transform rejects an authored default slot on <sw-block>; reporting it here too
        // would produce two report entries for one cause.
        it.each([
            '<sw-block name="a"><template #default>x</template></sw-block>',
            '<sw-block name="a"><template v-slot>x</template></sw-block>',
            '<sw-block name="a"><template v-slot="{ item }">{{ item }}</template></sw-block>',
        ])('leaves the default slot to the build transform: %s', (template) => {
            expect(assertBlockSlots(template)).toEqual([]);
        });

        it('ignores a block whose name is bound dynamically', () => {
            expect(inspectSlots('<sw-block :name="dynamicName"><template #footer>x</template></sw-block>')).toEqual(
                ACCEPTED,
            );
        });

        it('returns no blocker for markup Vue cannot parse', () => {
            expect(assertBlockSlots('<sw-block name="a"><template #footer>x</sw-block>')).toEqual([]);
        });
    });
});

describe('scripts/codemods/sfc-migration/hoist-block-slots', () => {
    it('moves the block inside the named-slot template it wrapped', () => {
        const result = hoistBlockSlots('<sw-modal><sw-block name="a"><template #footer>X</template></sw-block></sw-modal>');

        expect(result.blockers).toEqual([]);
        expect(result.template).toBe(
            '<sw-modal><template #footer>\n<sw-block name="a">\nX\n</sw-block>\n</template></sw-modal>',
        );
    });

    // Nesting order is what an override chain resolves against, so it survives the inversion unchanged.
    it('keeps the order of every block the slot was hoisted through', () => {
        const result = hoistBlockSlots(
            '<sw-page><sw-block name="outer"><sw-block name="inner">' +
                '<template #actions>X</template></sw-block></sw-block></sw-page>',
        );

        expect(result.blockers).toEqual([]);
        expect(result.template).toContain('<template #actions>');
        expect(result.template.indexOf('name="outer"')).toBeLessThan(result.template.indexOf('name="inner"'));
        expect(result.template.indexOf('<template #actions>')).toBeLessThan(result.template.indexOf('name="outer"'));
    });

    it('carries the slot scope with the slot template', () => {
        const result = hoistBlockSlots(
            '<sw-data-grid><sw-block name="a"><template #column-name="{ item }">{{ item.name }}' +
                '</template></sw-block></sw-data-grid>',
        );

        expect(result.blockers).toEqual([]);
        expect(result.template).toContain('<template #column-name="{ item }">');
    });

    // A self-closing slot has neither children nor an end tag, so reconstructing it by subtracting
    // a literal `</template>` produced an unmatched closing tag the gate could only reject.
    it('re-opens a self-closing named slot around the block', () => {
        const result = hoistBlockSlots('<sw-modal><sw-block name="a"><template #footer /></sw-block></sw-modal>');

        expect(result.blockers).toEqual([]);
        expect(result.template).toBe(
            '<sw-modal><template #footer>\n<sw-block name="a">\n\n</sw-block>\n</template></sw-modal>',
        );
    });

    it('reads the slot content up to a spaced end tag', () => {
        const result = hoistBlockSlots('<sw-modal><sw-block name="a"><template #footer>X</template ></sw-block></sw-modal>');

        expect(result.blockers).toEqual([]);
        expect(result.template).toContain('<template #footer>\n<sw-block name="a">\nX\n</sw-block>\n</template>');
    });

    it('leaves a default slot alone', () => {
        const template = '<sw-modal><sw-block name="a"><template #default>X</template></sw-block></sw-modal>';

        expect(hoistBlockSlots(template)).toEqual({ template, blockers: [] });
    });

    // Splitting the block would need its name twice, and two blocks of one name render every override twice.
    it('refuses a block that wraps more than the slot', () => {
        const result = hoistBlockSlots(
            '<sw-modal><sw-block name="a"><p>kept</p><template #footer>X</template></sw-block></sw-modal>',
        );

        expect(result.blockers).toEqual([
            'named slot inside a twig block cannot be hoisted (the block wraps more than the slot)',
        ]);
    });

    it('refuses a dynamic slot name, which cannot be proven non-default', () => {
        const result = hoistBlockSlots(
            '<sw-data-grid><sw-block name="a"><template #[column]>X</template></sw-block></sw-data-grid>',
        );

        expect(result.blockers).toEqual(['named slot inside a twig block cannot be hoisted (dynamic slot name)']);
    });

    it('refuses a slot no component owns', () => {
        const result = hoistBlockSlots('<sw-block name="a"><template #footer>X</template></sw-block>');

        expect(result.blockers).toEqual(['named slot inside a twig block cannot be hoisted (no component owns the slot)']);
    });

    // Whether a tag owns slots is Vue's call, not a hyphen's: the build transform accepts a named
    // slot below every one of these owners, so the codemod must not refuse what its own gate allows.
    it.each(['sw-modal', 'ChildComponent', 'MtButton'])('hoists a slot owned by %s', (owner) => {
        const result = hoistBlockSlots(`<${owner}><sw-block name="a"><template #footer>X</template></sw-block></${owner}>`);

        expect(result.blockers).toEqual([]);
        expect(result.template).toBe(
            `<${owner}><template #footer>\n<sw-block name="a">\nX\n</sw-block>\n</template></${owner}>`,
        );
    });

    // A native element owns no slots, so the inversion would address a slot that does not exist.
    it.each(['div', 'span'])('still refuses a slot below the native element %s', (owner) => {
        const result = hoistBlockSlots(`<${owner}><sw-block name="a"><template #footer>X</template></sw-block></${owner}>`);

        expect(result.blockers).toEqual(['named slot inside a twig block cannot be hoisted (no component owns the slot)']);
    });
});

const twigComment = (body: string): string => `<!--${TWIG_COMMENT_MARKER}${body}-->`;

describe('move-root-comments', () => {
    it('moves a leading root Twig comment outside the template', () => {
        expect(
            moveRootTwigCommentsOutOfTemplate(
                `${twigComment(' @deprecated tag:v6.8.0 ')}\n<sw-block name="a"><div>content</div></sw-block>`,
            ),
        ).toEqual({
            template: '\n<sw-block name="a"><div>content</div></sw-block>',
            sfcComments: ['<!-- @deprecated tag:v6.8.0 -->'],
        });
    });

    it('moves a trailing root Twig comment outside the template', () => {
        expect(
            moveRootTwigCommentsOutOfTemplate(`<sw-block name="a"><div>content</div></sw-block>\n${twigComment(' note ')}`),
        ).toEqual({
            template: '<sw-block name="a"><div>content</div></sw-block>\n',
            sfcComments: ['<!-- note -->'],
        });
    });

    it('keeps several root Twig comments in source order', () => {
        expect(
            moveRootTwigCommentsOutOfTemplate(`${twigComment(' one ')}\n<div>content</div>\n${twigComment(' two ')}`),
        ).toEqual({
            template: '\n<div>content</div>\n',
            sfcComments: ['<!-- one -->', '<!-- two -->'],
        });
    });

    it.each(['<div>content</div>', '<some-component />'])('keeps a non-block root single-rooted: %s', (root) => {
        expect(moveRootTwigCommentsOutOfTemplate(`${twigComment(' note ')}\n${root}`)).toEqual({
            template: `\n${root}`,
            sfcComments: ['<!-- note -->'],
        });
    });

    it('keeps nested Twig comments in the template without their provenance marker', () => {
        expect(
            moveRootTwigCommentsOutOfTemplate(`<div>${twigComment(' one ')}<span />${twigComment(' two ')}</div>`),
        ).toEqual({
            template: '<div><!-- one --><span /><!-- two --></div>',
            sfcComments: [],
        });
    });

    it('leaves authored HTML comments where they were', () => {
        const template = '<!-- eslint-disable-next-line vue/no-v-html -->\n<div>content</div>';

        expect(moveRootTwigCommentsOutOfTemplate(template)).toEqual({ template, sfcComments: [] });
    });

    it('only removes the marker when Vue cannot parse the template', () => {
        expect(moveRootTwigCommentsOutOfTemplate(`${twigComment(' note ')}<div>`)).toEqual({
            template: '<!-- note --><div>',
            sfcComments: [],
        });
    });
});
