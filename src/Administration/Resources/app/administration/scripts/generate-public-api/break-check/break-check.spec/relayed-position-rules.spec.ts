/**
 * @sw-package framework
 *
 * What the break check reports for a position that a host renders from the position identifier it takes, as
 * `mt-card` renders `<id>__before` and `<id>__after`.
 */
import { MAJOR } from '../../testing/example-components';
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
     * Each component reports the position, so each finding names the host that stops rendering it.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23678
     */
    it('names the host that stops rendering a position in the finding of every component that puts an id on it', () => {
        const wrapper = { template: '<sw-example-panel v-bind="$attrs"><slot></slot></sw-example-panel>' };
        const before = {
            'sw-example-card': onHost('sw-example-panel'),
            'sw-example-tile': { template: position('sw-example-tile', 'sw-example-wrapper') },
            'sw-example-panel': panel('__before', '__after'),
            'sw-example-wrapper': wrapper,
        };
        const findings = checkComponents(before, { ...before, 'sw-example-panel': panel('__after') });
        const fix =
            'keep the position identifier in sw-example-panel, or remove it with the block around it there once ' +
            'that block is marked {# @deprecated tag:v6.8.0 - Will be removed. #}.';

        expect(findings).toMatchObject([
            {
                element: 'component:sw-example-card/position:sw-example__before',
                explanation:
                    'The position identifier sw-example__before that sw-example-panel renders is gone, so what ' +
                    'extensions add at sw-example__before through the Extension SDK is no longer rendered.',
                fix,
            },
            {
                element: 'component:sw-example-tile/position:sw-example-tile__before',
                explanation:
                    'The position identifier sw-example-tile__before that sw-example-panel renders is gone, so what ' +
                    'extensions add at sw-example-tile__before through the Extension SDK is no longer rendered.',
                fix,
            },
        ]);
    });

    /**
     * The block around the section in the host announces the removal, not a block of each component that puts an
     * id on the host.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23678
     */
    it('allows a position to go away in the major state with a deprecated block around it in the host', () => {
        const deprecated = (suffix: string) =>
            `{# @deprecated tag:v6.8.0 - Will be removed. #}\n{% block sw_example_panel_before %}${section(suffix)}{% endblock %}`;
        const panelWith = (before: string): Card => ({
            options: takesIdentifier(),
            template: `{% block sw_example_panel %}${before}${section('__after')}<slot></slot>{% endblock %}`,
        });
        const card = { 'sw-example-card': onHost('sw-example-panel') };

        expect(
            summary(
                checkComponents(
                    { ...card, 'sw-example-panel': panelWith(deprecated('__before')) },
                    {
                        ...card,
                        'sw-example-panel': panelWith(`<template v-if="!${MAJOR}">${deprecated('__before')}</template>`),
                    },
                ),
            ),
        ).toEqual([
            'Allowed  deprecated_removal  sw-example-card/position:sw-example__before  major',
            'Allowed  deprecated_removal  sw-example-panel/block:sw_example_panel_before  major',
        ]);
    });

    /**
     * A card renders nothing at its position identifier, so only the positions it renders from it are gone.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23678
     */
    it('reports only the positions that a card renders when its position identifier moves to tabs', () => {
        const card = { 'mt-card': panel('__before', '__after') };

        expect(
            summary(
                checkComponents(
                    { ...card, 'sw-example-card': onHost('mt-card') },
                    { ...card, 'sw-example-card': onHost('mt-tabs') },
                ),
            ),
        ).toEqual([
            'Break  position_missing  sw-example-card/position:sw-example__after  current, major',
            'Break  position_missing  sw-example-card/position:sw-example__before  current, major',
        ]);
    });

    /**
     * The findings named mt-card, which did not change, and told to remove the positions of every card there.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23678#discussion_r4823332920
     */
    it.each([
        ['takes its position identifier away from', '{% block sw_example_card %}<mt-card></mt-card>{% endblock %}'],
        ['moves its position identifier to tabs from', onHost('mt-tabs').template],
    ])('names no host in the finding when the component %s a card', (_change, template) => {
        const card = { 'mt-card': panel('__before', '__after') };
        const findings = checkComponents(
            { ...card, 'sw-example-card': onHost('mt-card') },
            { ...card, 'sw-example-card': { template } },
        );

        expect(findings).toContainEqual(
            expect.objectContaining({
                element: 'component:sw-example-card/position:sw-example__before',
                explanation:
                    'The position identifier sw-example__before is gone, so what extensions add at ' +
                    'sw-example__before through the Extension SDK is no longer rendered.',
                fix:
                    'keep the position identifier, or remove it with the block around it once that block is ' +
                    'marked {# @deprecated tag:v6.8.0 - Will be removed. #}.',
            }),
        );
    });

    /** @characterization */
    it('names the host in the finding when the default of its prop changes for a component that renders it without identifier', () => {
        const defaulted = (fallback: string): Card => ({ ...panel('__before'), options: takesIdentifier(fallback) });
        const card = { template: '{% block sw_example_card %}<sw-example-panel></sw-example-panel>{% endblock %}' };
        const findings = checkComponents(
            { 'sw-example-card': card, 'sw-example-panel': defaulted("'sw-example-default'") },
            { 'sw-example-card': card, 'sw-example-panel': defaulted("'sw-example-other'") },
        );

        const finding = findings.find(
            ({ element }) => element === 'component:sw-example-card/position:sw-example-default__before',
        );

        expect(finding?.explanation).toContain('sw-example-default__before that sw-example-panel renders is gone');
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
