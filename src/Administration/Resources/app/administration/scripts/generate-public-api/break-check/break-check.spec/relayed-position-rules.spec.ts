/**
 * @sw-package framework
 *
 * What the break check reports for a position that a host renders from the position identifier it takes, as
 * `mt-card` renders `<id>__before` and `<id>__after`.
 */
import type { Card } from '../../testing/example-components';
import { checkComponents, explainComponents, summary } from './sources';

function position(id: string, host: string): string {
    return `<${host} position-identifier="${id}"></${host}>`;
}

describe('scripts/generate-public-api/break-check/break-check relayed positions', () => {
    const takesIdentifier = (fallback = 'null') =>
        `props: { positionIdentifier: { type: String, required: false, default: ${fallback} } }`;
    const section = (suffix: string) =>
        `<sw-extension-component-section :position-identifier="positionIdentifier + '${suffix}'" />`;
    const panel = (...suffixes: string[]): Card => ({
        options: takesIdentifier(),
        template: `{% block sw_example_panel %}${suffixes.map(section).join('')}<slot></slot>{% endblock %}`,
    });
    const onHost = (host: string): Card => ({
        template: `{% block sw_example_card %}${position('sw-example', host)}{% endblock %}`,
    });

    /**
     * Removing the section from mt-card dropped `<id>__before` of every card and passed the check.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23678
     */
    it('reports a break on the component with the position identifier when its host stops rendering a position', () => {
        const before = { 'sw-example-card': onHost('sw-example-panel'), 'sw-example-panel': panel('__before', '__after') };
        const after = { ...before, 'sw-example-panel': panel('__after') };

        expect(summary(checkComponents(before, after))).toEqual([
            'Break  position_missing  sw-example-card/position:sw-example__before  current, major',
        ]);
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/pull/23678
     */
    it('reports nothing when the position identifier moves to a host that hands it on to the same one', () => {
        const components = {
            'sw-example-panel': panel('__before', '__after'),
            'sw-example-wrapper': { template: '<sw-example-panel v-bind="$attrs"><slot></slot></sw-example-panel>' },
        };

        expect(
            checkComponents(
                { ...components, 'sw-example-card': onHost('sw-example-panel') },
                { ...components, 'sw-example-card': onHost('sw-example-wrapper') },
            ),
        ).toEqual([]);
    });

    /**
     * A card renders nothing at its position identifier, only at the positions it renders from it.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23678
     */
    it('shows the call for a position that the host renders when the host renders nothing at the identifier', () => {
        const panelAlone = { 'sw-example-panel': panel('__before') };
        const [finding] = explainComponents(
            { ...panelAlone, 'sw-example-card': onHost('sw-example-panel') },
            { ...panelAlone, 'sw-example-card': { template: '{% block sw_example_card %}{% endblock %}' } },
        );

        expect(finding.element).toBe('component:sw-example-card/position:sw-example');
        expect(finding.detail.example?.lines[4]).toBe("    positionId: 'sw-example__before',");
    });

    /**
     * The position identifier on a host that hands it on to a card took the kind of the host, `attribute`.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23678
     */
    it('reports nothing when a card gives way to a host that hands the position identifier on to that card', () => {
        const components = {
            'mt-card': panel('__before', '__after'),
            'sw-example-chart': {
                options: takesIdentifier(),
                template: '<mt-card :position-identifier="positionIdentifier"></mt-card>',
            },
        };

        expect(
            checkComponents(
                { ...components, 'sw-example-card': onHost('mt-card') },
                { ...components, 'sw-example-card': onHost('sw-example-chart') },
            ),
        ).toEqual([]);
    });

    /**
     * A host rendered without an identifier renders the default of its prop, as
     * `sw-order-line-items-grid-sales-channel` does.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23678
     */
    it('reports a break on the component that renders a host without identifier when the default of its prop changes', () => {
        const defaulted = (fallback: string): Card => ({ ...panel('__before'), options: takesIdentifier(fallback) });
        const card = { template: '{% block sw_example_card %}<sw-example-panel></sw-example-panel>{% endblock %}' };

        expect(
            summary(
                checkComponents(
                    { 'sw-example-card': card, 'sw-example-panel': defaulted("'sw-example-default'") },
                    { 'sw-example-card': card, 'sw-example-panel': defaulted("'sw-example-other'") },
                ),
            ),
        ).toEqual([
            'Break  position_missing  sw-example-card/position:sw-example-default__before  current, major',
            'Break  prop_default_changed  sw-example-panel/prop:positionIdentifier  current, major',
            'Addition  position_added  sw-example-card/position:sw-example-other__before  current, major',
        ]);
    });
});
