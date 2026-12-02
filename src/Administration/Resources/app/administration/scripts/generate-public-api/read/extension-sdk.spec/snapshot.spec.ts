/**
 * @sw-package framework
 *
 * How the snapshot shows what extensions reach through the Extension SDK: the position identifiers of a template
 * and the data sets a script publishes. `sources.spec.ts` checks the ids against the text of the real sources.
 * Two readers share these specs: `read/template/template-members.ts` and `read/data-sets.ts`.
 */
import { snapshotOf } from '../../snapshot/snapshot';
import { cardTree, exampleTree, MAJOR, OPTIONS, treeOf } from '../../testing/example-components';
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

        it('reads the markers and the visibility of a data set from the comment above its call', () => {
            const options = `methods: {
                createdComponent() {
                    /** @deprecated tag:v6.8.0 - Will be removed. */
                    Shopware.ExtensionAPI.publishData({ id: 'sw-example-card__old', path: 'old', scope: this });
                    /** @private */
                    Shopware.ExtensionAPI.publishData({ id: 'sw-example-card__internal', path: 'internal', scope: this });
                },
            }`;

            expect(section('data-sets', { options })).toEqual([
                'sw-example-card__internal  path=internal  [private]',
                'sw-example-card__old  path=old  [deprecated tag:v6.8.0]',
            ]);
        });

        it('takes the markers of a data set from all its calls, and its visibility only when all agree', () => {
            const options = `methods: {
                createdComponent() {
                    /** @private */
                    Shopware.ExtensionAPI.publishData({ id: 'sw-example-card__item', path: 'item', scope: this });
                },
                onReload() {
                    /** @deprecated tag:v6.8.0 - Will be removed. */
                    Shopware.ExtensionAPI.publishData({ id: 'sw-example-card__item', path: 'item', scope: this });
                },
            }`;

            expect(section('data-sets', { options })).toEqual(['sw-example-card__item  path=item  [deprecated tag:v6.8.0]']);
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
        it('marks a position identifier and a data set of a private component as public', () => {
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
                'sw-example-card__internal  [private]',
                'sw-example-card__item  path=item  [public]',
            ]);
            expect(section('methods', card)).toEqual(['createdComponent(): any  [private]']);
        });

        it('lists them in the index with the components that offer them, without the private ones', () => {
            const { files } = snapshotOf(
                cardTree({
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
