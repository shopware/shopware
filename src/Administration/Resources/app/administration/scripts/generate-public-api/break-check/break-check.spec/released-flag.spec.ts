/**
 * @sw-package framework
 *
 * The commit that switches the version flag of the next major on, before `feature.yaml` has the flag of the major
 * after it, and the cleanup of the legacy branches that follows. `EXAMPLE_REWORK` names the switched flag as its
 * `major`, so it is on with it.
 */
import { componentsTree, MAJOR } from '../../testing/example-components';
import type { Components } from '../../testing/example-components';
import { featureRegistryYaml } from '../../testing/feature-registry';
import { compareCommitTrees } from '../comparison';
import type { CommitComparison } from '../comparison';

const AFTER_THE_SWITCH = featureRegistryYaml([
    { name: 'v6.7.0.0', default: true },
    { name: 'v6.8.0.0', default: true },
    { name: 'EXAMPLE_REWORK', major: 'v6.8.0.0' },
]);

const NEW_CARD = '{% block sw_example_card %}{% block sw_example_card_title %}{% endblock %}{% endblock %}';

const BOTH_BRANCHES: Components = {
    'sw-example-card': {
        template: `
            {% block sw_example_card %}
            <template v-if="!${MAJOR}">{% block sw_example_card_legacy_title %}{% endblock %}</template>
            <template v-else>{% block sw_example_card_title %}{% endblock %}</template>
            <template v-if="!feature.isActive('EXAMPLE_REWORK')">{% block sw_example_card_legacy_badge %}{% endblock %}</template>
            {% endblock %}
        `,
    },
    'sw-example-legacy-card': {
        template: '{% block sw_example_legacy_card %}{% endblock %}',
        registeredBy: (call) => `if (!Shopware.Feature.isActive('v6.8.0.0')) { ${call} }`,
    },
};

function compare(base: Components, head: Components): CommitComparison {
    return compareCommitTrees(
        { base: 'base', head: 'head' },
        { baseTree: componentsTree(base), headTree: componentsTree(head) },
        AFTER_THE_SWITCH,
    );
}

describe('scripts/generate-public-api/break-check/break-check with a released version flag', () => {
    /** @characterization */
    it('reports nothing for the commit that switches the version flag on', () => {
        expect(compare(BOTH_BRANCHES, BOTH_BRANCHES)).toEqual(
            expect.objectContaining({ majorFlags: ['v6.9.0.0'], findings: [] }),
        );
    });

    /** @characterization */
    it('reports nothing when the same commit removes the legacy branches', () => {
        expect(compare(BOTH_BRANCHES, { 'sw-example-card': { template: NEW_CARD } }).findings).toEqual([]);
    });
});
