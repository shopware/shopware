/**
 * @sw-package framework
 *
 * How the snapshot shows what extensions reach through the Extension SDK: the position identifiers of a template
 * and the data sets a script publishes. `sources.spec.ts` checks the ids against the text of the real sources.
 * Two readers share these specs: `read/template/template-members.ts` and `read/data-sets.ts`.
 */
import { snapshotOf } from '../../snapshot/snapshot';
import { cardTree, componentsTree, exampleTree, MAJOR, OPTIONS, treeOf } from '../../testing/example-components';
import type { Components } from '../../testing/example-components';
import { buildModel } from '../build-model';
import { section } from '../options/option-members.spec/sources';

describe('scripts/generate-public-api/read Extension SDK ids in the snapshot', () => {
    describe('position identifiers', () => {
        it('lists a position identifier with the element that carries it and the block around it', () => {
            const template = `
                {% block sw_example_card %}
                <sw-tabs position-identifier="sw-example-card-tabs"></sw-tabs>
                {% block sw_example_card_content %}
                <mt-card :position-identifier="'sw-example-card-content'"></mt-card>
                <mt-card positionIdentifier="sw-example-card-footer"></mt-card>
                {% endblock %}
                {% endblock %}
            `;

            expect(section('position-ids', { template })).toEqual([
                'sw-example-card-content  card  host=mt-card  block=sw_example_card_content',
                'sw-example-card-footer  card  host=mt-card  block=sw_example_card_content',
                'sw-example-card-tabs  tabs  host=sw-tabs  block=sw_example_card',
            ]);
            expect(section('notes', { template })).toEqual([]);
        });

        it('notes a position identifier that gets its value at runtime, and skips one without a value', () => {
            const template = `
                {% block sw_example_card %}
                <mt-card :position-identifier="card.positionId"></mt-card>
                <sw-extension-component-section :position-identifier="positionIdentifier + '__before'" />
                <mt-card :position-identifier="null"></mt-card>
                <mt-card position-identifier=""></mt-card>
                {% endblock %}
            `;

            expect(section('position-ids', { template })).toEqual([]);
            expect(section('notes', { template })).toEqual([
                'dynamic-position-identifier card.positionId',
                "dynamic-position-identifier positionIdentifier + '__before'",
            ]);
        });

        it('lists a position identifier once per element and block that carries it', () => {
            const template = `
                {% block sw_example_card %}
                <sw-tabs v-if="!${MAJOR}" position-identifier="sw-example-card"></sw-tabs>
                <mt-tabs v-else position-identifier="sw-example-card"></mt-tabs>
                <mt-tabs position-identifier="sw-example-card-more"></mt-tabs>
                <mt-tabs position-identifier="sw-example-card-more"></mt-tabs>
                {% endblock %}
            `;

            expect(section('position-ids', { template })).toEqual([
                'sw-example-card  tabs  host=sw-tabs  block=sw_example_card  [until v6.8.0]',
                'sw-example-card  tabs  host=mt-tabs  block=sw_example_card  [from v6.8.0]',
                'sw-example-card-more  tabs  host=mt-tabs  block=sw_example_card',
            ]);
        });

        it('lists the position identifiers of the parent in an extend child', () => {
            const report = snapshotOf(
                exampleTree({
                    card: '{% block sw_example_card %}<mt-card position-identifier="sw-example-card"></mt-card>{% endblock %}',
                    tile: '{% block sw_example_card %}{% parent %}<mt-card position-identifier="sw-example-tile"></mt-card>{% endblock %}',
                }),
                OPTIONS,
            ).files['module/sw-example/component/sw-example-tile.api.md'];

            expect(report).toContain(
                [
                    'position-ids',
                    '  sw-example-card  card  host=mt-card  block=sw_example_card',
                    '  sw-example-tile  card  host=mt-card  block=sw_example_card',
                ].join('\n'),
            );
        });
    });

    describe('positions that a host renders from the position identifier it takes', () => {
        const takesIdentifier = 'props: { positionIdentifier: { type: String, required: false, default: null } }';
        const panel = {
            options: takesIdentifier,
            template: `{% block sw_example_panel %}
                <sw-extension-component-section v-if="positionIdentifier" :position-identifier="positionIdentifier + '__before'" />
                <div class="sw-example-panel"><slot></slot></div>
                <sw-extension-component-section v-if="!${MAJOR}" :position-identifier="positionIdentifier + \`__after\`" />
                {% endblock %}`,
        };

        function sectionOf(components: Components, component: string, heading: string): string[] {
            const report = snapshotOf(componentsTree(components), OPTIONS).files[
                `module/sw-example/component/${component}.api.md`
            ];
            const [, lines = ''] = new RegExp(`\\n${heading}\\n([\\s\\S]*?)\\n(?:\\n|\`\`\`)`).exec(report) ?? [];

            return lines === '' ? [] : lines.split('\n').map((line) => line.slice(2));
        }

        /**
         * `mt-card` renders `<id>__before` and `<id>__after`, which no template of core spells out.
         * @regression
         * @see https://github.com/shopware/shopware/pull/23678
         */
        it('lists them on the component that puts the position identifier on the host, in the states of both', () => {
            const components = {
                'sw-example-card': {
                    template:
                        '{% block sw_example_card %}<sw-example-panel position-identifier="sw-example-card"></sw-example-panel>{% endblock %}',
                },
                'sw-example-panel': panel,
            };

            expect(sectionOf(components, 'sw-example-card', 'position-ids')).toEqual([
                'sw-example-card  attribute  host=sw-example-panel  block=sw_example_card',
                'sw-example-card__after  componentSection  host=sw-example-panel>sw-extension-component-section  block=sw_example_card  [until v6.8.0]',
                'sw-example-card__before  componentSection  host=sw-example-panel>sw-extension-component-section  block=sw_example_card',
            ]);
            expect(sectionOf(components, 'sw-example-panel', 'position-ids')).toEqual([]);
            expect(sectionOf(components, 'sw-example-panel', 'notes')).toEqual([]);
        });

        /**
         * @regression
         * @see https://github.com/shopware/shopware/pull/23678
         */
        it('follows a host that hands the position identifier on as a prop or with its attributes', () => {
            const components = {
                'sw-example-card': {
                    template: `{% block sw_example_card %}
                        <sw-example-wrapper position-identifier="sw-example-wrapped"></sw-example-wrapper>
                        <sw-example-chart position-identifier="sw-example-chart"></sw-example-chart>
                        {% endblock %}`,
                },
                'sw-example-wrapper': { template: '<sw-example-panel v-bind="$attrs"><slot></slot></sw-example-panel>' },
                'sw-example-chart': {
                    options: takesIdentifier,
                    template: '<sw-example-panel :position-identifier="positionIdentifier"></sw-example-panel>',
                },
                'sw-example-panel': panel,
            };

            expect(
                sectionOf(components, 'sw-example-card', 'position-ids').filter((line) => line.includes('__before')),
            ).toEqual([
                'sw-example-chart__before  componentSection  host=sw-example-chart>sw-example-panel>sw-extension-component-section  block=sw_example_card',
                'sw-example-wrapped__before  componentSection  host=sw-example-wrapper>sw-example-panel>sw-extension-component-section  block=sw_example_card',
            ]);
        });

        /**
         * @regression
         * @see https://github.com/shopware/shopware/pull/23678
         */
        it('lists what a host renders from the default of its prop on the component that renders it without one', () => {
            const components = {
                'sw-example-card': {
                    template: '{% block sw_example_card %}<sw-example-chart></sw-example-chart>{% endblock %}',
                },
                'sw-example-chart': {
                    options: "props: { positionIdentifier: { type: String, required: false, default: 'sw-example-chart' } }",
                    template: '<mt-card :position-identifier="positionIdentifier"></mt-card>',
                },
                'mt-card': panel,
            };

            expect(sectionOf(components, 'sw-example-card', 'position-ids')).toEqual([
                'sw-example-chart  card  host=sw-example-chart>mt-card  block=sw_example_card',
                'sw-example-chart__after  componentSection  host=sw-example-chart>mt-card>sw-extension-component-section  block=sw_example_card  [until v6.8.0]',
                'sw-example-chart__before  componentSection  host=sw-example-chart>mt-card>sw-extension-component-section  block=sw_example_card',
            ]);
            expect(sectionOf(components, 'sw-example-chart', 'position-ids')).toEqual([]);
        });

        /** @characterization */
        it('follows hosts that hand the position identifier on to each other once', () => {
            const components = {
                'sw-example-card': {
                    template:
                        '{% block sw_example_card %}<sw-example-panel position-identifier="sw-example"></sw-example-panel>{% endblock %}',
                },
                'sw-example-panel': {
                    ...panel,
                    template: `${panel.template}<sw-example-tile :position-identifier="positionIdentifier + '__tile'" />`,
                },
                'sw-example-tile': {
                    options: takesIdentifier,
                    template: '<sw-example-panel :position-identifier="positionIdentifier" />',
                },
            };

            expect(sectionOf(components, 'sw-example-card', 'position-ids').map((line) => line.split('  ')[0])).toEqual([
                'sw-example',
                'sw-example__after',
                'sw-example__before',
                'sw-example__tile',
            ]);
        });

        /** @characterization */
        it('notes the binding of a component that does not take the position identifier as a prop', () => {
            const components = {
                'sw-example-card': {
                    template:
                        '{% block sw_example_card %}<sw-example-panel position-identifier="sw-example-card"></sw-example-panel>{% endblock %}',
                },
                'sw-example-panel': { ...panel, options: '' },
            };

            expect(sectionOf(components, 'sw-example-card', 'position-ids')).toEqual([
                'sw-example-card  attribute  host=sw-example-panel  block=sw_example_card',
            ]);
            expect(sectionOf(components, 'sw-example-panel', 'notes')).toEqual([
                "dynamic-position-identifier positionIdentifier + '__before'",
                'dynamic-position-identifier positionIdentifier + `__after`',
            ]);
        });
    });

    describe('data sets', () => {
        it('lists every data set a method publishes with its path, each one once', () => {
            const options = `methods: {
                createdComponent() {
                    Shopware.ExtensionAPI.publishData({ id: 'sw-example-card__item', path: 'item', scope: this });
                    this.unpublish = publishData({ id: \`sw-example-card__items\`, path: 'items', scope: this });
                },
                onReload() {
                    Shopware.ExtensionAPI.publishData({ id: 'sw-example-card__item', path: 'item', scope: this });
                },
            }`;

            expect(section('data-sets', { options })).toEqual([
                'sw-example-card__item  path=item',
                'sw-example-card__items  path=items',
            ]);
            expect(section('notes', { options })).toEqual([]);
        });

        it('notes a data set whose id gets its value at runtime', () => {
            const options = `methods: {
                createdComponent() {
                    Shopware.ExtensionAPI.publishData({ id: this.publishingKey, path: 'item', scope: this });
                    Shopware.ExtensionAPI.publishData({ id: \`\${this.publishingKey}__\${this.item.id}\`, scope: this });
                    Shopware.ExtensionAPI.publishData(this.dataSet);
                    this.unpublishData();
                },
            }`;

            expect(section('data-sets', { options })).toEqual([]);
            expect(section('notes', { options })).toEqual([
                'dynamic-data-set `${this.publishingKey}__${this.item.id}`',
                'dynamic-data-set this.publishingKey',
                'unresolved data-sets Shopware.ExtensionAPI.publishData(this.dataSet)',
            ]);
        });

        it('reads the markers of a data set from the comment above its call, which cannot make it private', () => {
            const options = `methods: {
                createdComponent() {
                    /** @deprecated tag:v6.8.0 - Will be removed. */
                    Shopware.ExtensionAPI.publishData({ id: 'sw-example-card__old', path: 'old', scope: this });
                    /** @private */
                    Shopware.ExtensionAPI.publishData({ id: 'sw-example-card__internal', path: 'internal', scope: this });
                },
            }`;

            expect(section('data-sets', { options })).toEqual([
                'sw-example-card__internal  path=internal',
                'sw-example-card__old  path=old  [deprecated tag:v6.8.0]',
            ]);
        });

        it('takes the markers of a data set from all its calls', () => {
            const options = `methods: {
                createdComponent() {
                    Shopware.ExtensionAPI.publishData({ id: 'sw-example-card__item', path: 'item', scope: this });
                },
                onReload() {
                    /** @deprecated tag:v6.8.0 - Will be removed. */
                    Shopware.ExtensionAPI.publishData({ id: 'sw-example-card__item', path: 'item', scope: this });
                },
            }`;

            expect(section('data-sets', { options })).toEqual(['sw-example-card__item  path=item  [deprecated tag:v6.8.0]']);
        });

        describe('in an extend child', () => {
            const publish = (id: string) => `Shopware.ExtensionAPI.publishData({ id: '${id}', path: 'item', scope: this });`;
            const cardOptions = `
                created() {
                    ${publish('sw-example-card__hook')}
                },
                methods: {
                    createdComponent() {
                        ${publish('sw-example-card__created')}
                    },
                    onReload() {
                        /** @deprecated tag:v6.8.0 - Will be removed. */
                        ${publish('sw-example-card__reload')}
                    },
                    onSave() {
                        ${publish('sw-example-card__saved')}
                    },
                },`;

            function tileDataSets(tileOptions: string): string[] {
                const report = snapshotOf(
                    exampleTree({ card: '{% block sw_example_card %}{% endblock %}', tile: '', cardOptions, tileOptions }),
                    OPTIONS,
                ).files['module/sw-example/component/sw-example-tile.api.md'];
                const [, lines = ''] = /\ndata-sets\n([\s\S]*?)\n(?:\n|```)/.exec(report) ?? [];

                return lines === '' ? [] : lines.split('\n').map((line) => line.slice(2));
            }

            /**
             * `sw-users-permissions-user-create` publishes the data sets of the detail page it extends.
             * @regression
             * @see https://github.com/shopware/shopware/pull/23678
             */
            it('lists the data sets that the child publishes with the code of its parent', () => {
                expect(tileDataSets('')).toEqual([
                    'sw-example-card__created  path=item',
                    'sw-example-card__hook  path=item',
                    'sw-example-card__reload  path=item  [deprecated tag:v6.8.0]',
                    'sw-example-card__saved  path=item',
                ]);
            });

            /**
             * `sw-mail-template-create` replaces `createdComponent` of the detail page, which publishes its data sets.
             * @regression
             * @see https://github.com/shopware/shopware/pull/23678
             */
            it('leaves out a data set of a method that the child replaces without calling it, but not of a hook', () => {
                const tileOptions = `methods: {
                    createdComponent() {
                        this.load();
                    },
                    onReload: function () {
                        return this.$super('onReload');
                    },
                    onSave: () => {},
                }`;

                expect(tileDataSets(tileOptions)).toEqual([
                    'sw-example-card__hook  path=item',
                    'sw-example-card__reload  path=item  [deprecated tag:v6.8.0]',
                ]);
            });
        });

        it('reads the data sets of a component that keeps its script in a .vue file', () => {
            const tree = treeOf({
                'src/module/sw-example/index.js':
                    "Shopware.Component.register('sw-example-card', () => import('./component/sw-example-card.vue'));",
                'src/module/sw-example/component/sw-example-card.vue': [
                    '<template><div></div></template>',
                    '<script setup lang="ts">',
                    "Shopware.ExtensionAPI.publishData({ id: 'sw-example-card__item', path: 'item', scope: this });",
                    '</script>',
                ].join('\n'),
            });
            const [unit] = buildModel(tree, OPTIONS).components;

            expect(unit.members.filter(({ kind }) => kind === 'dataset')).toEqual([
                expect.objectContaining({
                    name: 'sw-example-card__item',
                    at: { file: 'src/module/sw-example/component/sw-example-card.vue', line: 3 },
                }),
            ]);
        });
    });

    describe('members that extensions reach through the Extension SDK', () => {
        it('marks a position identifier and a data set of a private component as public, whatever a comment says', () => {
            const card = {
                preamble: '/** @private */',
                options: `methods: {
                    createdComponent() {
                        Shopware.ExtensionAPI.publishData({ id: 'sw-example-card__item', path: 'item', scope: this });
                        /** @private */
                        Shopware.ExtensionAPI.publishData({ id: 'sw-example-card__internal', scope: this });
                    },
                }`,
                template:
                    '{% block sw_example_card %}<mt-card position-identifier="sw-example-card"></mt-card>{% endblock %}',
            };

            expect(section('position-ids', card)).toEqual([
                'sw-example-card  card  host=mt-card  block=sw_example_card  [public]',
            ]);
            expect(section('data-sets', card)).toEqual([
                'sw-example-card__internal  [public]',
                'sw-example-card__item  path=item  [public]',
            ]);
            expect(section('methods', card)).toEqual(['createdComponent(): any  [private]']);
        });

        it('lists them in the index with the components that offer them, also those of a private component', () => {
            const { files } = snapshotOf(
                cardTree({
                    preamble: '/** @private */',
                    options: `methods: {
                        createdComponent() {
                            Shopware.ExtensionAPI.publishData({ id: 'sw-example-card__item', path: 'item', scope: this });
                        },
                    }`,
                    template:
                        '{% block sw_example_card %}<mt-card position-identifier="sw-example-card"></mt-card>{% endblock %}',
                }),
                OPTIONS,
            );

            expect(JSON.parse(files['index.json'])).toEqual(
                expect.objectContaining({
                    positionIdentifiers: { 'sw-example-card': ['sw-example-card'] },
                    dataSets: { 'sw-example-card__item': ['sw-example-card'] },
                }),
            );
        });
    });
});
