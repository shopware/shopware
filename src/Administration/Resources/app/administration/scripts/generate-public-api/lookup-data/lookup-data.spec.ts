/**
 * @sw-package framework
 *
 * The lookup data of small source trees and of the Administration itself.
 */
import { buildModel } from '../read/build-model';
import { generateCurrentSnapshot } from '../snapshot/committed-snapshot';
import type { SourceTree } from '../source/source-tree';
import { componentsTree, exampleTree, MAJOR, OPTIONS } from '../testing/example-components';
import type { ExampleSources } from '../testing/example-components';
import { exampleSnippets } from '../testing/example-snippets';
import { lookupDataOf } from './lookup-data';
import type { LookupData, LookupElement } from './lookup-data';

function dataOf(tree: SourceTree): LookupData {
    return lookupDataOf(buildModel(tree, OPTIONS));
}

function cardElement(sources: ExampleSources, name: string, unit = 'component:sw-example-card'): LookupElement[] {
    return dataOf(exampleTree(sources)).units[unit].elements[name];
}

const SWITCHED_BLOCKS = `
    {% block sw_example_card %}
    <div v-if="!${MAJOR}">{% block sw_example_card_legacy %}{% endblock %}</div>
    <div v-else>{% block sw_example_card_new %}{% endblock %}</div>
    {% endblock %}
`;

function deprecatedSave(version: string): ExampleSources {
    return {
        card: '{% block sw_example_card %}{% endblock %}',
        cardOptions: `methods: {\n/** @deprecated tag:${version} - Will be removed. */\nonSave() {},\n}`,
    };
}

describe('scripts/generate-public-api/lookup-data/lookup-data', () => {
    /** @characterization */
    it('names the major flag and its version', () => {
        expect(dataOf(exampleTree({ card: '' }))).toEqual(
            expect.objectContaining({ version: 1, majorFlag: 'v6.8.0.0', majorVersion: 'v6.8.0' }),
        );
    });

    /** @characterization */
    it('reports a block of the legacy branch as gone in the target', () => {
        const [legacy] = cardElement({ card: SWITCHED_BLOCKS }, 'sw_example_card_legacy');

        expect(legacy).toEqual({
            kind: 'block',
            existsNow: true,
            isPrivate: false,
            inTarget: [
                expect.objectContaining({
                    rule: 'block_missing',
                    text: 'The block is gone in the major state, so plugin template overrides of sw_example_card_legacy render nothing with v6.8.0.0 on.',
                }),
            ],
        });
        expect(legacy.inTarget[0].at).toMatch(
            /^src\/module\/sw-example\/component\/sw-example-card\/sw-example-card\.html\.twig:\d+$/,
        );
    });

    /** @characterization */
    it('lists the block that replaces it as not existing now, without a change', () => {
        expect(cardElement({ card: SWITCHED_BLOCKS }, 'sw_example_card_new')).toEqual([
            { kind: 'block', existsNow: false, isPrivate: false, inTarget: [] },
        ]);
    });

    /** @characterization */
    it('reports a method marked for the next major with the line of the marker', () => {
        expect(cardElement(deprecatedSave('v6.8.0'), 'onSave')).toEqual([
            {
                kind: 'method',
                existsNow: true,
                isPrivate: false,
                inTarget: [
                    {
                        rule: 'deprecated_removal',
                        text: 'The method onSave carries @deprecated tag:v6.8.0, so it goes away with v6.8.0.',
                        at: 'src/module/sw-example/component/sw-example-card/index.js:5',
                    },
                ],
            },
        ]);
    });

    /** @characterization */
    it('reports nothing for a method marked for the major after the next one', () => {
        expect(cardElement(deprecatedSave('v6.9.0'), 'onSave')).toEqual([
            expect.objectContaining({ kind: 'method', existsNow: true, inTarget: [] }),
        ]);
    });

    /** @characterization */
    it('does not report a method that only loses a parameter with the next major as removed', () => {
        const sources = {
            card: '{% block sw_example_card %}{% endblock %}',
            cardOptions: `methods: {
/**
 * @bc-change ParameterRemoval version:v6.8.0 parameter:fallback
 *   The fallback will be removed.
 */
getSnippet(key, fallback = '') { return fallback; },
}`,
        };

        const [method] = cardElement(sources, 'getSnippet');

        expect(method).toEqual(expect.objectContaining({ kind: 'method', existsNow: true }));
        expect(method.inTarget).not.toContainEqual(expect.objectContaining({ rule: 'deprecated_removal' }));
    });

    /** @characterization */
    it('lists a member that an extend child inherits on the child', () => {
        expect(cardElement({ ...deprecatedSave('v6.8.0'), tile: '' }, 'onSave', 'component:sw-example-tile')).toEqual([
            expect.objectContaining({
                kind: 'method',
                existsNow: true,
                inTarget: [expect.objectContaining({ rule: 'deprecated_removal' })],
            }),
        ]);
    });

    /** @characterization */
    it('limits a scope variable that the block loses to the uses that name it', () => {
        const card = `
            <li v-if="!${MAJOR}" v-for="(item, index) in items">{% block sw_example_card_item %}{% endblock %}</li>
            <li v-else v-for="item in items">{% block sw_example_card_item %}{% endblock %}</li>
        `;

        expect(cardElement({ card }, 'sw_example_card_item')).toEqual([
            expect.objectContaining({
                existsNow: true,
                inTarget: [expect.objectContaining({ rule: 'block_scope_missing', mentions: 'index' })],
            }),
        ]);
    });

    /** @characterization */
    it('reports a component that is only registered without the major flags as a whole', () => {
        const legacy = dataOf(
            componentsTree({
                'sw-example-tile': { registeredBy: (call) => `if (!Shopware.Feature.isActive('v6.8.0.0')) { ${call} }` },
            }),
        );

        expect(legacy.units['component:sw-example-tile']).toEqual(
            expect.objectContaining({
                existsNow: true,
                inTarget: [
                    {
                        rule: 'component_missing',
                        text: 'The component sw-example-tile is gone with v6.8.0.0 on.',
                    },
                ],
            }),
        );
    });

    /** @characterization */
    it('reports a component marked for removal with the next major as a whole', () => {
        const data = dataOf(
            componentsTree({ 'sw-example-card': { preamble: '/** @deprecated tag:v6.8.0 - Will be removed. */' } }),
        );

        expect(data.units['component:sw-example-card'].inTarget).toEqual([
            expect.objectContaining({
                rule: 'deprecated_removal',
                text: 'The component sw-example-card carries @deprecated tag:v6.8.0, so it goes away with v6.8.0.',
            }),
        ]);
    });

    /**
     * A plugin that overrides a component which only becomes private was told that the component goes away.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24073
     */
    it('reports no change for a component that only becomes private with the next major', () => {
        const data = dataOf(
            componentsTree({ 'sw-example-card': { preamble: '/** @deprecated tag:v6.8.0 - Will be private */' } }),
        );

        expect(data.units['component:sw-example-card']).toEqual(expect.objectContaining({ existsNow: true, inTarget: [] }));
    });

    /** @characterization */
    it('lists a snippet key among the names that every unit shares', () => {
        const { shared } = dataOf(exampleSnippets({ 'sw-example': { title: 'Title' } }));

        expect(shared.snippet['sw-example.title']).toEqual({
            kind: 'snippet',
            existsNow: true,
            isPrivate: false,
            inTarget: [],
        });
    });

    /** @characterization */
    it('keeps a member named like a property of Object.prototype a plain name', () => {
        const { units } = dataOf(exampleTree({ card: '', cardOptions: 'methods: { constructor() {} }' }));

        expect(Object.hasOwn(units['component:sw-example-card'].elements, 'toString')).toBe(false);
        expect(units['component:sw-example-card'].elements.constructor).toEqual([
            expect.objectContaining({ kind: 'method' }),
        ]);
    });
});

describe('scripts/generate-public-api/lookup-data/lookup-data of the Administration', () => {
    /**
     * The block is removed with the legacy branch of the order detail page, so this test names its own end.
     * @characterization
     */
    it('reports a block of the order detail page that the next major removes', () => {
        const { units } = lookupDataOf(generateCurrentSnapshot().model);

        expect(units['component:sw-order-detail'].elements.sw_order_detail_content_tabs_general).toEqual([
            expect.objectContaining({
                kind: 'block',
                existsNow: true,
                inTarget: [expect.objectContaining({ rule: 'block_missing' })],
            }),
        ]);
    });
});
