/**
 * @sw-package framework
 *
 * Runs the break check on the commits of a small repository that the tests create.
 */
import fs from 'node:fs';
import path from 'node:path';
import {
    ADMINISTRATION,
    CARD,
    WITHOUT_TITLE,
    WITH_TITLE,
    cardTemplate,
    createExampleRepository,
    featureRegistry,
} from '../testing/example-repository';
import type { ExampleRepository } from '../testing/example-repository';
import { compareCommits } from './commit-check';
import type { Finding } from './finding';

const DEPRECATED_IN_6_8 = WITH_TITLE.replace(
    '{% block sw_example_card_title',
    '{# @deprecated tag:v6.8.0 - Unused. #}{% block sw_example_card_title',
);

describe('scripts/generate-public-api/break-check/commit-check', () => {
    let example: ExampleRepository;
    const compare = (base: string, head: string): Finding[] => compareCommits(example.repository, base, head).findings;

    beforeEach(() => {
        example = createExampleRepository();
    });

    afterEach(() => {
        example.remove();
    });

    it('compares the sources of two commits, whatever the working tree holds', () => {
        const base = example.git('rev-parse', 'HEAD');
        const head = example.commit('feat: remove the title', cardTemplate(WITHOUT_TITLE));

        fs.writeFileSync(path.join(example.root, ADMINISTRATION, CARD, 'sw-example-card.html.twig'), WITH_TITLE);

        expect(compare(base, head)).toEqual([
            expect.objectContaining({
                group: 'Break',
                rule: 'block_missing',
                element: 'component:sw-example-card/block:sw_example_card_title',
                at: `${CARD}/sw-example-card.html.twig:1`,
            }),
        ]);
        expect(compare(head, base).map(({ rule }) => rule)).toEqual(['block_added']);
    });

    it('allows a removal that a marker for the version before the next major announced', () => {
        const base = example.commit(
            'chore: deprecate the title',
            cardTemplate(
                WITH_TITLE.replace(
                    '{% block sw_example_card_title',
                    '{# @deprecated tag:v6.7.0 - Unused. #}{% block sw_example_card_title',
                ),
            ),
        );
        const head = example.commit('feat: remove the title', cardTemplate(WITHOUT_TITLE));

        expect(compare(base, head).map(({ group, rule }) => `${group} ${rule}`)).toEqual([
            'Allowed deprecated_removal',
        ]);
    });

    /**
     * The check took the flags of the checkout that ran it. Run from trunk on a pull request that opens the next
     * major, it judged the change by the major before.
     * @characterization
     */
    it('judges a change by the major flags of its head', () => {
        const base = example.commit('chore: deprecate the title for 6.8', cardTemplate(DEPRECATED_IN_6_8));
        const withoutNewMajor = example.commit('feat: remove the title', cardTemplate(WITHOUT_TITLE));

        expect(compare(base, withoutNewMajor).map(({ group }) => group)).not.toContain('Allowed');

        example.git('reset', '--quiet', '--hard', base);
        const head = example.commit('feat: open 6.9 and remove the title', {
            ...cardTemplate(WITHOUT_TITLE),
            ...featureRegistry(['v6.7.0.0', 'v6.8.0.0'], 'v6.9.0.0'),
        });

        expect(compareCommits(example.repository, base, head)).toEqual(
            expect.objectContaining({
                majorFlags: ['v6.9.0.0'],
                findings: [expect.objectContaining({ group: 'Allowed', rule: 'deprecated_removal' })],
            }),
        );
    });

    it('names the commits it compared by their hashes', () => {
        const base = example.git('rev-parse', 'HEAD');
        const head = example.commit('feat: remove the title', cardTemplate(WITHOUT_TITLE));

        expect(compareCommits(example.repository, 'HEAD~1', 'HEAD')).toEqual(
            expect.objectContaining({ base, head, majorFlags: ['v6.8.0.0'] }),
        );
    });

    it('rejects a revision that git would read as an option', () => {
        expect(() => compare('--output=stolen', 'HEAD')).toThrow();
        expect(fs.existsSync(path.join(example.root, 'stolen'))).toBe(false);
    });

    it('ignores specs and a template that no component uses', () => {
        const base = example.git('rev-parse', 'HEAD');
        const head = example.commit('test: add a spec and an unused template', {
            [`${ADMINISTRATION}/${CARD}/sw-example-card.spec.js`]: "Shopware.Component.register('sw-spec-only', {});",
            [`${ADMINISTRATION}/${CARD}/unused.html.twig`]: '{% block sw_example_unused %}{% endblock %}',
        });

        expect(compare(base, head)).toEqual([]);
    });
});
