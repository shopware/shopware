/**
 * @sw-package framework
 *
 * What the break check reports for a change to what extensions reach through the Extension SDK: the position
 * identifiers of a template and the data sets a script publishes.
 */
import { CARD_FILE, MAJOR } from '../../testing/example-components';
import type { Card, ExampleSources } from '../../testing/example-components';
import { check, checkComponents, explain, memberSummary, methods, summary, template } from './sources';

const SCRIPT_FILE = 'src/module/sw-example/component/sw-example-card/index.js';

function position(id: string, host = 'mt-card'): string {
    return `<${host} position-identifier="${id}"></${host}>`;
}

/** The statements of the method that publishes the data sets of the card. A comment belongs to the call below it. */
function publishing(...statements: string[]): Card {
    return methods(`createdComponent() {\n${statements.join('\n')}\n}`);
}

function publish(id: string): string {
    return `Shopware.ExtensionAPI.publishData({ id: '${id}', path: 'item', scope: this });`;
}

function privateCard(card: Card): Card {
    return { ...card, preamble: '/** @private */' };
}

describe('scripts/generate-public-api/break-check/break-check Extension SDK rules', () => {
    describe('position identifiers', () => {
        it('reports a removed position identifier as a break and a new one as an addition', () => {
            const one = template(position('sw-example-card'));
            const two = template(`${position('sw-example-card')}${position('sw-example-card-footer')}`);

            expect(check(two, one)).toMatchObject([
                {
                    group: 'Break',
                    rule: 'position_missing',
                    element: 'component:sw-example-card/position:sw-example-card-footer',
                    explanation:
                        'The position identifier sw-example-card-footer is gone, so what extensions add at ' +
                        'sw-example-card-footer through the Extension SDK is no longer rendered.',
                    at: `${CARD_FILE}:1`,
                },
            ]);
            expect(memberSummary(check(one, two))).toEqual(['Addition  position_added  position:sw-example-card-footer']);
        });

        it('reports nothing when the element only gets the name of its Meteor or deprecated twin', () => {
            const before = template(`${position('sw-example-tabs', 'sw-tabs')}${position('sw-example-card', 'sw-card')}`);
            const after = template(
                `${position('sw-example-tabs', 'mt-tabs')}${position('sw-example-card', 'sw-card-deprecated')}`,
            );

            expect(check(before, after)).toEqual([]);
        });

        it('reports a position identifier that moves to another kind of element', () => {
            const before = template(position('sw-example-card', 'sw-tabs'));
            const after = template(position('sw-example-card', 'mt-card'));

            expect(check(before, after)).toMatchObject([
                {
                    group: 'Break',
                    rule: 'position_kind_changed',
                    element: 'component:sw-example-card/position:sw-example-card',
                    explanation:
                        'The position identifier sw-example-card now sits on mt-card and no longer on sw-tabs, so ' +
                        'what extensions add there for sw-tabs is no longer rendered.',
                    fix: 'pattern "Rename". Keep the position identifier sw-example-card on sw-tabs and give mt-card another one.',
                },
            ]);
        });

        it('names only the kind of element that a position identifier loses, and reports no kind it gains', () => {
            const tabs = position('sw-example-card', 'mt-tabs');
            const both = template(`${tabs}${position('sw-example-card', 'sw-extension-component-section')}`);

            expect(check(both, template(tabs))).toMatchObject([
                {
                    rule: 'position_kind_changed',
                    explanation:
                        'The position identifier sw-example-card now sits on mt-tabs and no longer on ' +
                        'sw-extension-component-section, so what extensions add there for sw-extension-component-section ' +
                        'is no longer rendered.',
                    fix: 'pattern "Rename". Keep the position identifier sw-example-card on sw-extension-component-section.',
                },
            ]);
            expect(check(template(tabs), both)).toEqual([]);
        });

        it.each([
            ['div', 'mt-card'],
            ['mt-card', 'mt-tabs'],
            ['mt-card', 'div'],
        ])(
            'reports no kind of element when a position identifier moves from %s, which renders nothing at it, to %s',
            (from, to) => {
                expect(
                    check(template(position('sw-example-card', from)), template(position('sw-example-card', to))),
                ).toEqual([]);
            },
        );

        it('reports a position identifier that only the major state loses in that state', () => {
            const before = template(position('sw-example-card'));
            const after = template(`<template v-if="!${MAJOR}">${position('sw-example-card')}</template>`);

            expect(check(before, after)).toMatchObject([{ rule: 'position_missing', states: ['major'] }]);
        });

        it('allows a position identifier to go away in the major state with a deprecated block around it', () => {
            const block = `{# @deprecated tag:v6.8.0 - Will be removed. #}\n{% block sw_example_card_footer %}${position('sw-example-card-footer')}{% endblock %}`;
            const before = template(block);
            const after = template(`<template v-if="!${MAJOR}">${block}</template>`);

            expect(memberSummary(check(before, after))).toEqual([
                'Allowed  deprecated_removal  block:sw_example_card_footer',
                'Allowed  deprecated_removal  position:sw-example-card-footer',
            ]);
        });

        /** @characterization */
        it('reports nothing for an extend child that comes or goes with the position identifier of its parent', () => {
            const card = `{% block sw_example_card %}${position('sw-example-card')}{% endblock %}`;
            const withTile: ExampleSources = { card, tile: '{% block sw_example_card %}{% parent %}{% endblock %}' };

            expect(check(withTile, { card })).toEqual([]);
            expect(check({ card }, withTile)).toEqual([]);
        });

        it('reports a position identifier that the parent loses once, with the child that renders it too', () => {
            const tile: ExampleSources = {
                card: `{% block sw_example_card %}${position('sw-example-card')}{% endblock %}`,
                tile: '{% block sw_example_card %}{% parent %}{% endblock %}',
            };

            expect(check(tile, { ...tile, card: '{% block sw_example_card %}{% endblock %}' })).toMatchObject([
                {
                    rule: 'position_missing',
                    element: 'component:sw-example-card/position:sw-example-card',
                    alsoAffects: ['sw-example-tile'],
                },
            ]);
        });
    });

    describe('data sets', () => {
        it('reports a removed data set as a break and a new one as an addition', () => {
            const one = publishing(publish('sw-example-card__item'));
            const two = publishing(publish('sw-example-card__item'), publish('sw-example-card__price'));

            expect(check(two, one)).toMatchObject([
                {
                    group: 'Break',
                    rule: 'dataset_missing',
                    element: 'component:sw-example-card/dataset:sw-example-card__price',
                    explanation:
                        'The data set sw-example-card__price is gone, so extensions that get, subscribe to or update ' +
                        'sw-example-card__price through the Extension SDK receive no data.',
                    fix: 'pattern "Removal". Keep the data set and mark it /** @deprecated tag:v6.8.0 - Will be removed. */.',
                    at: `${SCRIPT_FILE}:1`,
                },
            ]);
            expect(memberSummary(check(one, two))).toEqual(['Addition  dataset_added  dataset:sw-example-card__price']);
        });

        it('reports only the methods when another method publishes the data set', () => {
            const before = publishing(publish('sw-example-card__item'));
            const after = methods(`onReload() {\n${publish('sw-example-card__item')}\n}`);

            expect(memberSummary(check(before, after))).toEqual([
                'Break  method_missing  method:createdComponent',
                'Addition  method_added  method:onReload',
            ]);
        });

        it('names the new id when a data set looks renamed', () => {
            const before = publishing(publish('sw-example-card__item'));
            const after = publishing(publish('sw-example-card__entity'));

            expect(check(before, after)).toMatchObject([
                { rule: 'dataset_missing', possibleRename: 'sw-example-card__entity' },
                { rule: 'dataset_added' },
            ]);
        });

        it('allows the removal of a data set once the @deprecated version above its call is released', () => {
            const deprecated = (version: string) =>
                publishing(`/** @deprecated tag:${version} - Will be removed. */`, publish('sw-example-card__item'));

            expect(memberSummary(check(deprecated('v6.7.0'), publishing()))).toEqual([
                'Allowed  deprecated_removal  dataset:sw-example-card__item',
            ]);
            expect(memberSummary(check(deprecated('v6.8.0'), publishing()))).toEqual([
                'Break  dataset_missing  dataset:sw-example-card__item',
            ]);
        });

        it('reports a new marker above the call of a data set as a hint', () => {
            const before = publishing(publish('sw-example-card__item'));
            const after = publishing('/** @deprecated tag:v6.8.0 - Will be removed. */', publish('sw-example-card__item'));

            expect(memberSummary(check(before, after))).toEqual(['Info  deprecation_added  dataset:sw-example-card__item']);
        });
    });

    describe('in a private component', () => {
        it('keeps a removed position identifier and a removed data set a break, unlike a removed method', () => {
            const before = privateCard({
                ...publishing(publish('sw-example-card__item')),
                ...template(position('sw-example-card')),
            });
            const after = privateCard({ ...methods(), ...template('') });

            expect(memberSummary(check(before, after))).toEqual([
                'Break  dataset_missing  dataset:sw-example-card__item',
                'Break  position_missing  position:sw-example-card',
                'Private  method_missing  method:createdComponent',
            ]);
        });

        it('keeps a removed data set a break when the comment above its call says private', () => {
            const before = privateCard(publishing('/** @private */', publish('sw-example-card__item')));
            const after = privateCard(publishing());

            expect(memberSummary(check(before, after))).toEqual(['Break  dataset_missing  dataset:sw-example-card__item']);
        });
    });

    describe('across components', () => {
        const offering: Card = { template: position('sw-example'), ...publishing(publish('sw-example__item')) };
        const offeringNothing = publishing();

        it('reports what a removed component offered as breaks, also a private one, and what a new one offers', () => {
            const before = { 'sw-example-card': privateCard(offering), 'sw-example-panel': {} };
            const after = { 'sw-example-panel': {} };

            expect(summary(checkComponents(before, after))).toEqual([
                'Break  dataset_missing  sw-example-card/dataset:sw-example__item  current, major',
                'Break  position_missing  sw-example-card/position:sw-example  current, major',
            ]);
            expect(summary(checkComponents(after, before))).toEqual([
                'Addition  dataset_added  sw-example-card/dataset:sw-example__item  current, major',
                'Addition  position_added  sw-example-card/position:sw-example  current, major',
            ]);
        });

        it('reports what a component offered in the flag state that no longer registers it', () => {
            const before = { 'sw-example-card': offering };
            const after = {
                'sw-example-card': { ...offering, registeredBy: (call: string) => `if (!${MAJOR}) {\n${call}\n}` },
            };

            expect(summary(checkComponents(before, after))).toEqual([
                'Break  dataset_missing  sw-example-card/dataset:sw-example__item  major',
                'Break  position_missing  sw-example-card/position:sw-example  major',
            ]);
        });

        it('allows a position identifier to go away with its component in the major state, behind a deprecated block', () => {
            const card: Card = {
                template: `{# @deprecated tag:v6.8.0 - Will be removed. #}\n{% block sw_example_card %}${position('sw-example')}{% endblock %}`,
            };
            const after = { 'sw-example-card': { ...card, registeredBy: (call: string) => `if (!${MAJOR}) {\n${call}\n}` } };

            expect(summary(checkComponents({ 'sw-example-card': card }, after))).toEqual([
                'Allowed  deprecated_removal  sw-example-card/position:sw-example  major',
            ]);
        });

        it('reports nothing when another component takes over a position identifier and a data set', () => {
            const before = { 'sw-example-card': offering, 'sw-example-panel': offeringNothing };
            const after = { 'sw-example-card': offeringNothing, 'sw-example-panel': offering };

            expect(checkComponents(before, after)).toEqual([]);
            expect(checkComponents(before, { 'sw-example-panel': offering })).toEqual([]);
        });

        it('reports nothing when another component takes over a data set below an @private comment, which extensions still reach', () => {
            const before = { 'sw-example-card': offering, 'sw-example-panel': offeringNothing };
            const after = {
                'sw-example-card': offeringNothing,
                'sw-example-panel': {
                    template: offering.template,
                    ...publishing('/** @private */', publish('sw-example__item')),
                },
            };

            expect(checkComponents(before, after)).toEqual([]);
        });

        /**
         * An extension's content left the page of a component that dropped a position identifier, as long as
         * another component still offered it.
         * @regression
         * @see https://github.com/shopware/shopware/pull/23678
         */
        it('reports a break on the component that drops what another component still offers', () => {
            const before = { 'sw-example-card': offering, 'sw-example-panel': offering };
            const after = { 'sw-example-card': offering, 'sw-example-panel': offeringNothing };

            expect(summary(checkComponents(before, after))).toEqual([
                'Break  dataset_missing  sw-example-panel/dataset:sw-example__item  current, major',
                'Break  position_missing  sw-example-panel/position:sw-example  current, major',
            ]);
        });

        /**
         * @regression
         * @see https://github.com/shopware/shopware/pull/23678
         */
        it('keeps a dropped position identifier a break in a private component that shares it', () => {
            const before = { 'sw-example-card': offering, 'sw-example-panel': privateCard(offering) };
            const after = { 'sw-example-card': offering, 'sw-example-panel': privateCard(offeringNothing) };

            expect(summary(checkComponents(before, after))).toEqual([
                'Break  dataset_missing  sw-example-panel/dataset:sw-example__item  current, major',
                'Break  position_missing  sw-example-panel/position:sw-example  current, major',
            ]);
        });

        /**
         * @regression
         * @see https://github.com/shopware/shopware/pull/23678
         */
        it('allows a component to drop what another component still offers once a deprecated block announces it', () => {
            const deprecated: Card = {
                template: `{# @deprecated tag:v6.8.0 - Will be removed. #}\n{% block sw_example_panel %}${position('sw-example')}{% endblock %}`,
            };
            const before = { 'sw-example-card': offering, 'sw-example-panel': deprecated };
            const after = {
                'sw-example-card': offering,
                'sw-example-panel': { template: `<template v-if="!${MAJOR}">${deprecated.template}</template>` },
            };

            expect(summary(checkComponents(before, after))).toEqual([
                'Allowed  deprecated_removal  sw-example-panel/block:sw_example_panel  major',
                'Allowed  deprecated_removal  sw-example-panel/position:sw-example  major',
            ]);
        });

        /**
         * @regression
         * @see https://github.com/shopware/shopware/pull/23678
         */
        it('reports nothing when a component drops what another component picks up, while a third keeps it', () => {
            const before = {
                'sw-example-card': offering,
                'sw-example-panel': offering,
                'sw-example-tile': offeringNothing,
            };
            const after = { 'sw-example-card': offering, 'sw-example-panel': offeringNothing, 'sw-example-tile': offering };

            expect(checkComponents(before, after)).toEqual([]);
        });

        /** @characterization */
        it('reports nothing for what a removed component offered when another component still offers it', () => {
            const before = { 'sw-example-card': offering, 'sw-example-panel': offering };

            expect(checkComponents(before, { 'sw-example-card': offering })).toEqual([]);
            expect(checkComponents({ 'sw-example-card': offering }, before)).toEqual([]);
        });

        /** @characterization */
        it('reports nothing for what a component offered in the flag state that no longer registers it, while another one offers it', () => {
            const before = { 'sw-example-card': offering, 'sw-example-panel': offering };
            const after = {
                'sw-example-card': offering,
                'sw-example-panel': { ...offering, registeredBy: (call: string) => `if (!${MAJOR}) {\n${call}\n}` },
            };

            expect(checkComponents(before, after)).toEqual([]);
        });

        /** @characterization */
        it('reports what a component starts to offer as an addition, also when another component offers it already', () => {
            const before = { 'sw-example-card': offering, 'sw-example-panel': offeringNothing };

            expect(summary(checkComponents(before, { 'sw-example-card': offering, 'sw-example-panel': offering }))).toEqual([
                'Addition  dataset_added  sw-example-panel/dataset:sw-example__item  current, major',
                'Addition  position_added  sw-example-panel/position:sw-example  current, major',
            ]);
        });

        it('reports a break on each component when both drop what they offered', () => {
            const before = { 'sw-example-card': offering, 'sw-example-panel': offering };
            const after = { 'sw-example-card': offeringNothing, 'sw-example-panel': offeringNothing };

            expect(summary(checkComponents(before, after)).filter((line) => line.includes('position'))).toEqual([
                'Break  position_missing  sw-example-card/position:sw-example  current, major',
                'Break  position_missing  sw-example-panel/position:sw-example  current, major',
            ]);
        });

        it('reports the kind of element a position identifier loses on its way to another component', () => {
            const before = { 'sw-example-card': { template: position('sw-example', 'sw-tabs') }, 'sw-example-panel': {} };
            const after = { 'sw-example-card': {}, 'sw-example-panel': { template: position('sw-example', 'mt-card') } };

            expect(checkComponents(before, after)).toMatchObject([
                {
                    group: 'Break',
                    rule: 'position_kind_changed',
                    element: 'component:sw-example-card/position:sw-example',
                    explanation:
                        'The position identifier sw-example now sits on mt-card and no longer on sw-tabs, so what ' +
                        'extensions add there for sw-tabs is no longer rendered.',
                    at: `${CARD_FILE.replaceAll('sw-example-card', 'sw-example-panel')}:1`,
                },
            ]);
        });

        it('reports a lost kind of element only on the component that had it', () => {
            const tabs = { template: position('sw-example', 'sw-tabs') };
            const card = { template: position('sw-example', 'mt-card') };

            expect(
                summary(
                    checkComponents(
                        { 'sw-example-card': tabs, 'sw-example-panel': card, 'sw-example-tile': {} },
                        { 'sw-example-card': {}, 'sw-example-panel': card, 'sw-example-tile': card },
                    ),
                ),
            ).toEqual(['Break  position_kind_changed  sw-example-card/position:sw-example  current, major']);
        });
    });

    describe('the detail of a finding', () => {
        it('shows the Extension SDK call of an extension that adds a component section at the position', () => {
            const host = 'sw-extension-component-section';
            const [finding] = explain(template(position('sw-example-card', host)), template(''));

            expect(finding.detail).toMatchObject({
                headline: 'The position identifier sw-example-card is gone',
                atBase: { file: CARD_FILE, line: 1 },
                example: {
                    language: 'javascript',
                    lines: [
                        "import { ui } from '@shopware-ag/meteor-admin-sdk';",
                        '',
                        'ui.componentSection.add({',
                        "    component: 'card',",
                        "    positionId: 'sw-example-card',",
                        "    props: { title: 'My extension', locationId: 'my-extension-card' },",
                        '});',
                    ],
                    broken: 4,
                },
            });
        });

        it('shows the call that adds a tab when the position is on tabs', () => {
            const before = template(position('sw-example-card', 'sw-tabs'));
            const [finding] = explain(before, template(position('sw-example-card', 'mt-card')));

            expect(finding.detail).toMatchObject({
                headline: 'The position identifier sw-example-card no longer sits on sw-tabs',
                example: {
                    lines: [
                        "import { ui } from '@shopware-ag/meteor-admin-sdk';",
                        '',
                        "ui.tabs('sw-example-card').addTabItem({",
                        "    label: 'My extension',",
                        "    componentSectionId: 'my-extension-tab',",
                        '});',
                    ],
                    broken: 2,
                },
            });
        });

        it('shows the Extension SDK call of an extension that reads the data set', () => {
            const [finding] = explain(publishing(publish('sw-example-card__item')), publishing());

            expect(finding.detail).toMatchObject({
                headline: 'The data set sw-example-card__item is gone',
                atBase: { file: SCRIPT_FILE, line: 5 },
                marker: '/** @deprecated tag:v6.8.0 - Will be removed. */',
                example: {
                    lines: [
                        "import { data } from '@shopware-ag/meteor-admin-sdk';",
                        '',
                        "const value = await data.get({ id: 'sw-example-card__item' });",
                    ],
                    broken: 2,
                },
            });
        });
    });
});
