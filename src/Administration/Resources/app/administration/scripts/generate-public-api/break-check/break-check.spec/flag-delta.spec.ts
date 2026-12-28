/**
 * @sw-package framework
 *
 * What switching the major flags on changes in one model, by the rules that compare two commits. The plugin side
 * reads it to warn about uses that the next major breaks.
 */
import { buildModel } from '../../read/build-model';
import type { SourceTree } from '../../source/source-tree';
import { exampleTree, MAJOR, OPTIONS } from '../../testing/example-components';
import { classTree, MAIN, mainFile, REGISTRATION } from '../../testing/example-services';
import { explainFlagDelta } from '../break-check';
import { summary } from './sources';

function delta(tree: SourceTree): string[] {
    return summary(
        explainFlagDelta(buildModel(tree, OPTIONS)).map(({ unitId, finding }) => ({
            ...finding,
            element: [unitId, finding.element].filter(Boolean).join('/'),
        })),
    );
}

const LEGACY_BLOCK = `
    {% block sw_example_card %}
    <div v-if="!${MAJOR}">{% block sw_example_card_legacy %}{% endblock %}</div>
    {% endblock %}
`;

describe('scripts/generate-public-api/break-check/break-check flag delta', () => {
    /** @characterization */
    it('reports a block of the legacy branch on its component and on an extend child', () => {
        expect(delta(exampleTree({ card: LEGACY_BLOCK, tile: '' }))).toEqual([
            'Break  block_missing  sw-example-card/block:sw_example_card_legacy  major',
            'Break  block_missing  sw-example-tile/block:sw_example_card_legacy  major',
        ]);
    });

    /** @characterization */
    it('reports a ref that sits on another component with the major flags on', () => {
        const card = `
            {% block sw_example_card %}
            <sw-single-select v-if="!${MAJOR}" ref="select" />
            <sw-entity-single-select v-else ref="select" />
            {% endblock %}
        `;

        expect(delta(exampleTree({ card }))).toEqual([
            'Break  ref_target_changed  sw-example-card/ref:select  major',
        ]);
    });

    /** @characterization */
    it('reports a change to a private component in the group Private', () => {
        expect(delta(exampleTree({ card: LEGACY_BLOCK, privateCard: true }))).toEqual([
            'Private  block_missing  sw-example-card/block:sw_example_card_legacy  major',
        ]);
    });

    /** @characterization */
    it('allows a block of the legacy branch that carries a marker for the next major', () => {
        const card = `
            {% block sw_example_card %}
            <div v-if="!${MAJOR}">
            {# @deprecated tag:v6.8.0 - Will be removed. #}
            {% block sw_example_card_legacy %}{% endblock %}
            </div>
            {% endblock %}
        `;

        expect(delta(exampleTree({ card }))).toEqual([
            'Allowed  deprecated_removal  sw-example-card/block:sw_example_card_legacy  major',
        ]);
    });

    /** @characterization */
    it('reports a service that is only registered without the major flags', () => {
        const tree = classTree('save() {}', {
            [MAIN]: mainFile(`if (!Shopware.Feature.isActive('v6.8.0.0')) {\n${REGISTRATION}\n}`),
        });

        expect(delta(tree)).toEqual([
            'Break  service_missing  service:exampleService  major',
        ]);
    });

    /** @characterization */
    it('reports nothing for a component without a feature check', () => {
        expect(delta(exampleTree({ card: '{% block sw_example_card %}{% endblock %}', tile: '' }))).toEqual([]);
    });
});
