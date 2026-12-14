/**
 * @sw-package framework
 *
 * Which views of a case fail for a difference between the expected and the actual output.
 */
import { fixtureTests } from '../fixture-runner';
import {
    BLOCK_FINDING,
    DIRECTIVE_FINDING,
    EXPECTED,
    FILTER_FINDING,
    FINDINGS,
    GLOBAL_METHOD_FINDING,
    MODULE_FINDING,
    MODULE_ROUTE_FINDING,
    FIXTURE,
    MEMBER_FINDINGS,
    NO_FAILURES,
    PRIVILEGE_FINDING,
    SERVICE_FINDING,
    SNIPPET_FINDING,
    SERVICE_METHOD_FINDING,
    STORE_ACTION_FINDING,
    STORE_FINDING,
    VIEWS,
    failingViews,
    withBlockFinding,
    withFile,
    withFinding,
} from './example';

describe('fixtureTests views', () => {
    it('compares every case per unit kind and as a whole', () => {
        const names = fixtureTests([FIXTURE], NO_FAILURES, {
            generateSnapshot: () => ({ files: {} }),
            classifyChanges: () => [],
        }).map((test) => test.name);

        expect(names).toEqual(VIEWS.map((view) => `example/${view}`));
    });

    it('passes every unit kind and the complete output when they match', () => {
        expect(failingViews(EXPECTED)).toEqual([]);
    });

    it.each([
        [
            'the nesting in the report',
            withFile('app/component/base/sw-example-card.api.md', '    sw_example_card_title', '  sw_example_card_title'),
            ['block-tree', 'complete'],
        ],
        [
            'a flag state marker in the report',
            withFile('app/component/base/sw-example-card.api.md', '[until v6.8.0]', '[from v6.8.0]'),
            ['block-tree', 'complete'],
        ],
        [
            'the origin of a block in the report',
            withFile('app/component/base/sw-example-card.api.md', '  sw_example_card\n', '  sw_example_card  [inherited]\n'),
            ['block-tree', 'complete'],
        ],
        [
            'the parent in the contract',
            withFile('app/component/base/sw-example-card.d.ts', "Block<'sw_example_card', ", 'Block<null, '),
            ['block-contract', 'complete'],
        ],
        [
            'the origin of a block in the contract',
            withFile(
                'app/component/base/sw-example-card.d.ts',
                'sw_example_card: Block<null>;',
                "sw_example_card: Block<null, 'inherited'>;",
            ),
            ['block-contract', 'complete'],
        ],
        [
            'the index',
            withFile('index.json', '"sw_example_card_title"', '"sw_example_card_headline"'),
            ['block-tree', 'complete'],
        ],
        [
            'a scope marker in the report',
            withFile('app/component/base/sw-example-card.api.md', '[scope: item]', '[after v-if]'),
            ['block-structure', 'complete'],
        ],
        [
            'another kind of block context in the report',
            withFile('app/component/base/sw-example-card.api.md', '[scope: item]', '[scope: item]  [slot: default]'),
            ['block-structure', 'complete'],
        ],
        [
            'a scope in the contract',
            withFile('app/component/base/sw-example-card.d.ts', "'scope:item'", "'afterIf'"),
            ['block-contract', 'complete'],
        ],
        [
            'a crossing in the report',
            withFile('app/component/base/sw-example-card.api.md', 'div  sw_example_card', 'span  sw_example_card'),
            ['block-structure', 'complete'],
        ],
        [
            'a crossing in the contract',
            withFile('app/component/base/sw-example-card.d.ts', "'div'", "'span'"),
            ['block-contract', 'complete'],
        ],
        ['the rule of a finding', withBlockFinding({ rule: 'block_missing' }), ['block-findings', 'complete']],
        ['the group of a finding', withBlockFinding({ group: 'Info' }), ['block-findings', 'complete']],
        [
            'the details of a finding',
            withBlockFinding({ at: 'sw-example-card.html.twig:9' }),
            ['block-findings', 'complete'],
        ],
        [
            'a finding on a block scope',
            {
                ...EXPECTED,
                findings: [
                    ...FINDINGS,
                    { ...BLOCK_FINDING, element: `${BLOCK_FINDING.element}/scope:item`, rule: 'block_scope_missing' },
                ],
            },
            ['block-findings', 'complete'],
        ],
        [
            'a missing snapshot',
            { ...EXPECTED, before: {} },
            [
                'block-tree',
                'block-contract',
                'block-structure',
                'component-members',
                'member-contract',
                'service-units',
                'service-members',
                'store-units',
                'store-members',
                'global-units',
                'global-members',
                'module-units',
                'module-members',
                'snippet-units',
                'snippet-members',
                'filter-units',
                'filter-members',
                'directive-units',
                'directive-members',
                'privilege-units',
                'privilege-members',
                'complete',
            ],
        ],
        [
            'the props in the report',
            withFile('app/component/base/sw-example-card.api.md', 'title?: string', 'title: string'),
            ['component-members', 'complete'],
        ],
        [
            'a template ref in the report',
            withFile('app/component/base/sw-example-card.api.md', 'title  -> h3', 'title  -> h4'),
            ['component-members', 'complete'],
        ],
        [
            'a position identifier in the report',
            withFile('app/component/base/sw-example-card.api.md', 'card  host=mt-card', 'tabs  host=mt-tabs'),
            ['component-members', 'complete'],
        ],
        [
            'a data set in the report',
            withFile('app/component/base/sw-example-card.api.md', 'path=item', 'path=items'),
            ['component-members', 'complete'],
        ],
        [
            'the emits in the contract',
            withFile('app/component/base/sw-example-card.d.ts', 'emits: {};', 'emits: { change: [] };'),
            ['member-contract', 'complete'],
        ],
        [
            'the header of the report',
            withFile('app/component/base/sw-example-card.api.md', 'public  js', 'private  js'),
            ['complete'],
        ],
        ['the visibility in the index', withFile('index.json', '"public"', '"private"'), ['complete']],
        [
            'a finding on a method parameter',
            withFinding(MEMBER_FINDINGS[2], { element: `${MEMBER_FINDINGS[2].element}/param:event` }),
            ['member-findings', 'complete'],
        ],
        ['an entry point', withFile('current.d.ts', 'sw-example-card.d.ts', 'sw-example-panel.d.ts'), ['complete']],
        [
            'the header of a service in the report',
            withFile('app/service/example.service.api.md', 'typed  provider', 'any  provider'),
            ['service-units', 'complete'],
        ],
        [
            'a method of a service in the report',
            withFile('app/service/example.service.api.md', 'load(id: string)', 'load()'),
            ['service-members', 'complete'],
        ],
        [
            'a service in the index',
            withFile('index.json', '"app/service/example.service"', '"app/service/other.service"'),
            ['service-units', 'complete'],
        ],
        ['a finding on a service', withFinding(SERVICE_FINDING, { group: 'Private' }), ['service-units', 'complete']],
        [
            'a finding on a method of a service',
            withFinding(SERVICE_METHOD_FINDING, { group: 'Private' }),
            ['service-members', 'complete'],
        ],
        [
            'the header of a store in the report',
            withFile('app/store/example.store.api.md', 'typed  options', 'typed  setup'),
            ['store-units', 'complete'],
        ],
        [
            'an action of a store in the report',
            withFile('app/store/example.store.api.md', 'addItem(item: string)', 'addItem()'),
            ['store-members', 'complete'],
        ],
        [
            'a store in the index',
            withFile('index.json', '"app/store/example.store"', '"app/store/other.store"'),
            ['store-units', 'complete'],
        ],
        ['a finding on a store', withFinding(STORE_FINDING, { group: 'Private' }), ['store-units', 'complete']],
        [
            'a finding on an action of a store',
            withFinding(STORE_ACTION_FINDING, { group: 'Private' }),
            ['store-members', 'complete'],
        ],
        [
            'the header of an object of the Shopware object in the report',
            withFile('core/shopware.api.md', 'ts  object', 'ts  instance'),
            ['global-units', 'complete'],
        ],
        [
            'a method of an object of the Shopware object in the report',
            withFile('core/shopware.api.md', 'register(name: string)', 'register()'),
            ['global-members', 'complete'],
        ],
        [
            'a finding on a method of an object of the Shopware object',
            withFinding(GLOBAL_METHOD_FINDING, { group: 'Private' }),
            ['global-members', 'complete'],
        ],
        [
            'the header of a module in the report',
            withFile('module/sw-example/module.api.md', 'js  core', 'js  plugin'),
            ['module-units', 'complete'],
        ],
        [
            'a route of a module in the report',
            withFile('module/sw-example/module.api.md', '-> sw-example-list', '-> sw-example-grid'),
            ['module-members', 'complete'],
        ],
        [
            'a navigation entry of a module in the report',
            withFile('module/sw-example/module.api.md', 'path=sw.example.index', 'path=sw.example.list'),
            ['module-members', 'complete'],
        ],
        [
            'a module in the index',
            withFile('index.json', '"module/sw-example/module"', '"module/sw-other/module"'),
            ['module-units', 'complete'],
        ],
        ['a finding on a module', withFinding(MODULE_FINDING, { group: 'Private' }), ['module-units', 'complete']],
        [
            'a finding on a route of a module',
            withFinding(MODULE_ROUTE_FINDING, { group: 'Private' }),
            ['module-members', 'complete'],
        ],
        [
            'the source of a snippet folder in the report',
            withFile('module/sw-example/snippet.api.md', 'snippet/en.json', 'snippet/en-GB.json'),
            ['snippet-units', 'complete'],
        ],
        [
            'the signature of a snippet key in the report',
            withFile('module/sw-example/snippet.api.md', 'plural/2', 'plural/3'),
            ['snippet-members', 'complete'],
        ],
        [
            'a snippet folder in the index',
            withFile('index.json', '"module/sw-example/snippet"', '"module/sw-other/snippet"'),
            ['snippet-units', 'complete'],
        ],
        [
            'a finding on a snippet key',
            withFinding(SNIPPET_FINDING, { group: 'Allowed' }),
            ['snippet-members', 'complete'],
        ],
        [
            'the source of a filter folder in the report',
            withFile('app/filter.api.md', 'price.filter.ts', 'currency.filter.ts'),
            ['filter-units', 'complete'],
        ],
        [
            'the signature of a filter in the report',
            withFile('app/filter.api.md', 'value: number', 'value: string'),
            ['filter-members', 'complete'],
        ],
        [
            'a filter folder in the index',
            withFile('index.json', '"app/filter"', '"app/filters"'),
            ['filter-units', 'complete'],
        ],
        ['a finding on a filter', withFinding(FILTER_FINDING, { group: 'Allowed' }), ['filter-members', 'complete']],
        [
            'a directive in the report',
            withFile('app/directive.api.md', '  tooltip', '  popover'),
            ['directive-members', 'complete'],
        ],
        [
            'a directive folder in the index',
            withFile('index.json', '"app/directive"', '"app/directives"'),
            ['directive-units', 'complete'],
        ],
        [
            'a finding on a directive',
            withFinding(DIRECTIVE_FINDING, { group: 'Allowed' }),
            ['directive-members', 'complete'],
        ],
        [
            'the parent of a privilege in the report',
            withFile('module/sw-example/acl.api.md', 'parent=examples', 'parent=settings'),
            ['privilege-members', 'complete'],
        ],
        [
            'an ACL folder in the index',
            withFile('index.json', '"module/sw-example/acl"', '"module/sw-other/acl"'),
            ['privilege-units', 'complete'],
        ],
        [
            'a finding on a privilege',
            withFinding(PRIVILEGE_FINDING, { group: 'Allowed' }),
            ['privilege-members', 'complete'],
        ],
    ])('fails only the views that cover a difference in %s', (_, output, expectedFailingViews) => {
        expect(failingViews(output)).toEqual(expectedFailingViews);
    });
});
