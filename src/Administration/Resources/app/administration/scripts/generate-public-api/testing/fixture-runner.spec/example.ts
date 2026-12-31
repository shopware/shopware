/**
 * @sw-package framework
 *
 * The example case the specs of the fixture runner share: what one case expects, and the outputs that differ
 * from it in one place.
 */
import { isDeepStrictEqual } from 'node:util';
import type { Finding } from '../../break-check/finding';
import type { SnapshotFiles } from '../../snapshot/snapshot';
import { fixtureTests } from '../fixture-runner';
import type { CaseOutput, ExpectedFailures, FixtureCase } from '../fixture-runner';

const REPORT = [
    '# Component sw-example-card',
    '',
    '```text',
    'component sw-example-card  public  js',
    '',
    'inject',
    '  acl',
    '',
    'props',
    '  title?: string',
    '',
    'emits',
    '  close(...args: any[])',
    '',
    'slots',
    '  default  {}  block=sw_example_card',
    '',
    'data',
    '  isOpen: any',
    '',
    'computed',
    '  hasTitle: any',
    '',
    'methods',
    '  onClose(): any',
    '',
    'blocks',
    '  sw_example_card',
    '    sw_example_card_title  [until v6.8.0]  [scope: item]',
    '',
    'crossings',
    '  div  sw_example_card -> sw_example_card_title',
    '',
    'position-ids',
    '  sw-example-card  card  host=mt-card  block=sw_example_card',
    '',
    'data-sets',
    '  sw-example-card__item  path=item',
    '',
    'refs',
    '  title  -> h3',
    '```',
    '',
].join('\n');

const CONTRACT = [
    'declare namespace AdminApi {',
    '    interface Components {',
    "        'sw-example-card': {",
    '            props: {',
    "                title: Prop<string, false, 'literal'>;",
    '            };',
    '            emits: {};',
    '            slots: {};',
    '            mixins: readonly [];',
    '            inject: {};',
    '            provide: {};',
    '            data: {};',
    '            computed: {};',
    '            methods: {};',
    '            blocks: {',
    '                sw_example_card: Block<null>;',
    "                sw_example_card_title: Block<'sw_example_card', 'scope:item'>;",
    '            };',
    '            crossings: readonly [',
    "                readonly ['div', 'sw_example_card', 'sw_example_card_title'],",
    '            ];',
    '            refs: {};',
    '        };',
    '    }',
    '}',
    '',
].join('\n');

const SERVICE_REPORT = [
    '# Services of src/app/service/example.service.ts',
    '',
    '```text',
    'service exampleService  public  ts  typed  provider',
    '',
    'properties',
    '  limit: number',
    '',
    'methods',
    '  load(id: string): Promise<any>',
    '```',
    '',
].join('\n');

const STORE_REPORT = [
    '# Stores of src/app/store/example.store.ts',
    '',
    '```text',
    'store example  public  ts  typed  options',
    '',
    'state',
    '  items: string[]',
    '',
    'getters',
    '  hasItems: boolean',
    '',
    'actions',
    '  addItem(item: string): void',
    '```',
    '',
].join('\n');

const GLOBAL_REPORT = [
    '# Globals of src/core/shopware.ts',
    '',
    '```text',
    'global Shopware.Example  public  ts  object',
    '',
    'properties',
    '  limit: any',
    '',
    'methods',
    '  register(name: string): boolean',
    '```',
    '',
].join('\n');

const MODULE_REPORT = [
    '# Modules of src/module/sw-example/index.js',
    '',
    '```text',
    'module sw-example  public  js  core',
    '',
    'routes',
    '  sw.example.index  /sw/example/index  -> sw-example-list',
    '',
    'navigation',
    '  sw-example  path=sw.example.index',
    '```',
    '',
].join('\n');

const SNIPPET_REPORT = [
    '# Snippet keys of src/module/sw-example/snippet',
    '',
    '```text',
    'snippets sw-example',
    '  source src/module/sw-example/snippet/en.json',
    '',
    'keys',
    '  sw-example.list.productsCount  {count}  plural/2',
    '```',
    '',
].join('\n');

/** The report of a folder that registers one member. */
function folderReport(title: string, header: string, source: string, section: string, member: string): string {
    return [`# ${title}`, '', '```text', header, `  source ${source}`, '', section, `  ${member}`, '```', ''].join('\n');
}

const FILTER_REPORT = folderReport(
    'Filters of src/app/filter',
    'filters app',
    'src/app/filter/price.filter.ts',
    'signatures',
    'price(value: number): string',
);

const DIRECTIVE_REPORT = folderReport(
    'Directives of src/app/directive',
    'directives app',
    'src/app/directive/tooltip.directive.ts',
    'names',
    'tooltip',
);

const ACL_REPORT = folderReport(
    'ACL privileges of src/module/sw-example/acl',
    'acl sw-example',
    'src/module/sw-example/acl/index.js',
    'privileges',
    'example.viewer  category=permissions  parent=examples',
);

const INDEX = `${JSON.stringify(
    {
        components: {
            'sw-example-card': { visibility: 'public', blocks: ['sw_example_card', 'sw_example_card_title'] },
        },
        services: {
            exampleService: { file: 'app/service/example.service', visibility: 'public' },
        },
        stores: {
            example: { file: 'app/store/example.store', visibility: 'public' },
        },
        globals: {
            'Shopware.Example': { file: 'core/shopware', visibility: 'public' },
        },
        modules: {
            'sw-example': { file: 'module/sw-example/module', visibility: 'public' },
        },
        snippetFiles: {
            'sw-example': { file: 'module/sw-example/snippet', sources: ['src/module/sw-example/snippet/en.json'] },
        },
        filterFiles: { app: { file: 'app/filter', sources: ['src/app/filter/price.filter.ts'] } },
        directiveFiles: { app: { file: 'app/directive', sources: ['src/app/directive/tooltip.directive.ts'] } },
        aclFiles: { 'sw-example': { file: 'module/sw-example/acl', sources: ['src/module/sw-example/acl/index.js'] } },
        mixins: {},
    },
    null,
    4,
)}\n`;

/** @private */
export const BLOCK_FINDING: Finding = {
    group: 'Break',
    rule: 'block_moved_parent',
    element: 'component:sw-example-card/block:sw_example_card_title',
    states: ['current', 'major'],
    explanation: 'The block moved from sw_example_card_header to sw_example_card.',
    at: 'src/app/component/base/sw-example-card/sw-example-card.html.twig:4',
};

/** @private */
export const CROSSING_FINDING: Finding = {
    group: 'Break',
    rule: 'element_crosses_block',
    element: 'component:sw-example-card/crossing:div@sw_example_card>sw_example_card_title',
    states: ['current', 'major'],
    explanation: 'The div opens in block sw_example_card and closes in block sw_example_card_title.',
};

/**
 * @private
 *
 * One finding per kind of member that the cases expect findings on.
 */
export const MEMBER_FINDINGS: Finding[] = [
    'prop:title',
    'computed:hasTitle',
    'method:onClose',
    'position:sw-example-card',
    'dataset:sw-example-card__item',
    'ref:title',
].map((member) => ({
    group: 'Break',
    rule: `${member.split(':')[0]}_missing`,
    element: `component:sw-example-card/${member}`,
    states: ['current', 'major'],
    explanation: 'The member is gone.',
}));

/**
 * @private
 *
 * One finding about the service itself, and one per kind of its members.
 */
export const [SERVICE_FINDING, SERVICE_METHOD_FINDING]: Finding[] = [
    'service:exampleService',
    'service:exampleService/method:load',
    'service:exampleService/property:limit',
].map((element) => ({
    group: 'Break',
    rule: 'visibility_became_private',
    element,
    states: ['current', 'major'],
    explanation: 'It became private.',
}));

const SERVICE_FINDINGS = [
    SERVICE_FINDING,
    SERVICE_METHOD_FINDING,
    { ...SERVICE_METHOD_FINDING, element: 'service:exampleService/property:limit' },
];

/** One finding per kind of member of an object of the Shopware object. */
const GLOBAL_FINDINGS: Finding[] = ['global:Shopware.Example/method:register', 'global:Shopware.Example/property:limit'].map(
    (element) => ({
        group: 'Break',
        rule: 'visibility_became_private',
        element,
        states: ['current', 'major'],
        explanation: 'It became private.',
    }),
);

/** @private */
export const [GLOBAL_METHOD_FINDING] = GLOBAL_FINDINGS;

/** One finding about the store itself, and one per kind of its members. */
const STORE_FINDINGS: Finding[] = [
    'store:example',
    'store:example/action:addItem',
    'store:example/state:items',
    'store:example/getter:hasItems',
].map((element) => ({
    group: 'Break',
    rule: 'visibility_became_private',
    element,
    states: ['current', 'major'],
    explanation: 'It became private.',
}));

/** One finding about the module itself, and one per kind of its members. */
const MODULE_FINDINGS: Finding[] = [
    'module:sw-example',
    'module:sw-example/route:sw.example.index',
    'module:sw-example/navigation:sw-example',
].map((element) => ({
    group: 'Break',
    rule: 'visibility_became_private',
    element,
    states: ['current', 'major'],
    explanation: 'It became private.',
}));

/** @private */
export const SNIPPET_FINDING: Finding = {
    group: 'Break',
    rule: 'snippet_missing',
    element: 'snippets:sw-example/snippet:sw-example.list.title',
    states: ['current', 'major'],
    explanation: 'The snippet key sw-example.list.title is gone.',
};

/**
 * @private
 *
 * One finding per kind of member that a folder registers.
 */
export const [FILTER_FINDING, DIRECTIVE_FINDING, PRIVILEGE_FINDING]: Finding[] = [
    'filters:app/filter:price',
    'directives:app/directive:tooltip',
    'acl:sw-example/privilege:example.viewer',
].map((element) => ({
    group: 'Break',
    rule: 'visibility_became_private',
    element,
    states: ['current', 'major'],
    explanation: 'It became private.',
}));

/** @private */
export const FINDINGS = [
    BLOCK_FINDING,
    CROSSING_FINDING,
    ...MEMBER_FINDINGS,
    ...SERVICE_FINDINGS,
    ...STORE_FINDINGS,
    ...GLOBAL_FINDINGS,
    ...MODULE_FINDINGS,
    SNIPPET_FINDING,
    FILTER_FINDING,
    DIRECTIVE_FINDING,
    PRIVILEGE_FINDING,
];

/** @private */
export const [MODULE_FINDING, MODULE_ROUTE_FINDING] = MODULE_FINDINGS;

/** @private */
export const [STORE_FINDING, STORE_ACTION_FINDING] = STORE_FINDINGS;

/** @private */
export const FILES = {
    'app/component/base/sw-example-card.api.md': REPORT,
    'app/component/base/sw-example-card.d.ts': CONTRACT,
    'app/service/example.service.api.md': SERVICE_REPORT,
    'app/store/example.store.api.md': STORE_REPORT,
    'core/shopware.api.md': GLOBAL_REPORT,
    'module/sw-example/module.api.md': MODULE_REPORT,
    'module/sw-example/snippet.api.md': SNIPPET_REPORT,
    'app/filter.api.md': FILTER_REPORT,
    'app/directive.api.md': DIRECTIVE_REPORT,
    'module/sw-example/acl.api.md': ACL_REPORT,
    'index.json': INDEX,
    'current.d.ts': '/// <reference path="./app/component/base/sw-example-card.d.ts" />\n',
};

/** @private */
export const EXPECTED: CaseOutput = { before: FILES, after: FILES, findings: FINDINGS };

/** @private */
export const FIXTURE: FixtureCase = {
    name: 'example',
    beforeRoot: '/fixtures/example/before',
    afterRoot: '/fixtures/example/after',
    options: { majorFlags: ['v6.8.0.0'] },
    expected: EXPECTED,
};

/** @private */
export const NO_FAILURES: ExpectedFailures = { views: [], comparisons: [] };

function comparisons(output: CaseOutput, expectedFailures = NO_FAILURES) {
    const snapshots: Record<string, SnapshotFiles> = {
        [FIXTURE.beforeRoot]: { files: output.before },
        [FIXTURE.afterRoot]: { files: output.after },
    };

    return fixtureTests([FIXTURE], expectedFailures, {
        generateSnapshot: (administrationRoot) => snapshots[administrationRoot],
        classifyChanges: () => output.findings,
    });
}

/**
 * @private
 *
 * The comparison `name` of the example case, against a generator and a break check that produce `output`.
 */
export function comparison(name: string, output: CaseOutput, expectedFailures = NO_FAILURES) {
    const test = comparisons(output, expectedFailures).find((candidate) => candidate.name === name);

    if (test === undefined) {
        throw new Error(`No comparison is named ${name}`);
    }

    return test;
}

/** @private */
export const VIEWS = [
    'block-tree',
    'block-contract',
    'block-structure',
    'block-findings',
    'component-members',
    'member-contract',
    'member-findings',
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
];

/** @private */
export function failingViews(output: CaseOutput): string[] {
    const tests = new Map(comparisons(output).map((test) => [test.name, test]));

    return VIEWS.filter((view) => {
        const test = tests.get(`example/${view}`);

        if (test === undefined) {
            throw new Error(`No comparison is named example/${view}`);
        }

        return !isDeepStrictEqual(test.actual(), test.expected);
    });
}

/** @private */
export function withFile(file: keyof typeof FILES, search: string, replacement: string): CaseOutput {
    const after = { ...FILES, [file]: FILES[file].replace(search, replacement) };

    if (after[file] === FILES[file]) {
        throw new Error(`"${search}" does not occur in ${file}`);
    }

    return { ...EXPECTED, after };
}

/** @private */
export function withFinding(finding: Finding, changes: Partial<Finding>): CaseOutput {
    return {
        ...EXPECTED,
        findings: FINDINGS.map((candidate) => (candidate === finding ? { ...candidate, ...changes } : candidate)),
    };
}

/** @private */
export function withBlockFinding(changes: Partial<Finding>): CaseOutput {
    return withFinding(BLOCK_FINDING, changes);
}

/** @private */
export function inBothSnapshots(output: CaseOutput): CaseOutput {
    return { ...output, before: output.after };
}
