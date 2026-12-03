/**
 * @sw-package framework
 *
 * What the snapshot says about a registered module: its header, its routes with the names and paths the module
 * factory gives them, and its navigation entries.
 */
import { buildModel } from '../build-model';
import type { SourceTree } from '../../source/source-tree';
import { snapshotOf } from '../../snapshot/snapshot';
import { MAJOR, OPTIONS, treeOf } from '../../testing/example-components';
import { MODULE_REPORT, moduleFile, modulesTree, moduleTree, routesTree } from '../../testing/example-modules';

const INDEX_ROUTE = "index: { component: 'sw-example-list', path: 'index' }";

const MAJOR_FLAG = `Shopware.${MAJOR.replace('feature', 'Feature')}`;

function files(tree: SourceTree): Record<string, string> {
    return snapshotOf(tree, OPTIONS).files;
}

/** The lines of the outline in the report of the example module, without the empty ones. */
function outline(tree: SourceTree): string[] {
    const [, block = ''] = /```text\n([\s\S]*?)\n```/.exec(files(tree)[MODULE_REPORT] ?? '') ?? [];

    return block.split('\n').filter((line) => line !== '');
}

/** The lines of one section of the report, without its heading. */
function section(tree: SourceTree, heading: string): string[] {
    const lines = outline(tree);
    const start = lines.indexOf(heading);
    const end = lines.findIndex((line, position) => position > start && !line.startsWith(' '));

    return start === -1 ? [] : lines.slice(start + 1, end === -1 ? undefined : end);
}

function routes(tree: SourceTree): string[] {
    return section(tree, 'routes');
}

function index(tree: SourceTree): Record<string, unknown> {
    return JSON.parse(files(tree)['index.json']) as Record<string, unknown>;
}

describe('scripts/generate-public-api/read/admin-modules/module-units', () => {
    describe('the header of a module', () => {
        it('names the type, the entity, the title and the prefix of its routes', () => {
            const tree = moduleTree(
                [
                    "type: 'core', name: 'example', entity: 'example',",
                    "title: 'sw-example.general.mainMenuItemGeneral',",
                    `routes: { ${INDEX_ROUTE} },`,
                ].join('\n'),
            );

            expect(outline(tree).slice(0, 6)).toEqual([
                'module sw-example  public  js  core',
                '  registered src/module/sw-example/index.js',
                '  source src/module/sw-example/index.js',
                '  entity example',
                '  title sw-example.general.mainMenuItemGeneral',
                '  routes sw.example.* -> /sw/example/*',
            ]);
        });

        it('builds the prefix of the routes from the id, one part per word', () => {
            const tree = modulesTree({ 'sw-example': '', 'sw-settings-example-list': `routes: { ${INDEX_ROUTE} }` });

            expect(files(tree)['module/sw-settings-example-list/module.api.md']).toContain(
                [
                    '  routes sw.settings.example.list.* -> /sw/settings/example/list/*',
                    '',
                    'routes',
                    '  sw.settings.example.list.index  /sw/settings/example/list/index  -> sw-example-list',
                ].join('\n'),
            );
        });

        it('takes the prefix that the manifest sets for the names and for the paths', () => {
            const tree = moduleTree(
                `routePrefixName: 'sw.custom', routePrefixPath: 'sw/custom-path', routes: { ${INDEX_ROUTE} }`,
            );

            expect(outline(tree)).toEqual(
                expect.arrayContaining([
                    '  routes sw.custom.* -> /sw/custom-path/*',
                    '  sw.custom.index  /sw/custom-path/index  -> sw-example-list',
                ]),
            );
        });

        it('keeps the routes and navigation ids of a private module public, because plugin code names them without it', () => {
            const tree = moduleTree(
                [
                    `/** @private */ routes: { ${INDEX_ROUTE},`,
                    '/** @private */',
                    "internal: { component: 'sw-example-internal', path: 'internal' } },",
                    "navigation: [{ id: 'sw-example' }]",
                ].join('\n'),
            );

            expect(outline(tree)).toEqual([
                'module sw-example  private  js  [private]',
                '  registered src/module/sw-example/index.js  [private]',
                '  source src/module/sw-example/index.js  [private]',
                '  visibility-source registration  [private]',
                '  routes sw.example.* -> /sw/example/*  [private]',
                'routes',
                '  sw.example.index  /sw/example/index  -> sw-example-list  [public]',
                '  sw.example.internal  /sw/example/internal  -> sw-example-internal  [private]',
                'navigation',
                '  sw-example  [public]',
            ]);
        });

        it.each([
            ['Shopware.Module.register', ''],
            ['Module.register', 'const { Module } = Shopware;'],
        ])('finds a registration written as %s', (register, before) => {
            const tree = treeOf({
                [moduleFile('sw-example')]: `${before}\n${register}('sw-example', { routes: { ${INDEX_ROUTE} } });`,
            });

            expect(routes(tree)).toEqual(['  sw.example.index  /sw/example/index  -> sw-example-list']);
        });

        it('reads a module without routes, which only has a route middleware', () => {
            expect(outline(moduleTree('routeMiddleware(next, currentRoute) { next(currentRoute); }'))).toEqual([
                'module sw-example  public  js',
                '  registered src/module/sw-example/index.js',
                '  source src/module/sw-example/index.js',
                '  routes sw.example.* -> /sw/example/*',
            ]);
        });

        it('fails for a module that two files register, because one of them would win at runtime', () => {
            const registration = `Shopware.Module.register('sw-example', { routes: { ${INDEX_ROUTE} } });`;
            const tree = treeOf({ [moduleFile('sw-example')]: registration, [moduleFile('sw-copy')]: registration });

            expect(() => buildModel(tree, OPTIONS)).toThrow(/sw-example/);
        });

        it('fails for a registration whose id or manifest it cannot read, instead of leaving the module out', () => {
            const tree = treeOf({ [moduleFile('sw-example')]: 'Shopware.Module.register(moduleId, manifest);' });

            expect(() => buildModel(tree, OPTIONS)).toThrow(
                /a module needs a literal id and a manifest that is an object literal of the same file/,
            );
        });
    });

    describe('the routes of a module', () => {
        it('lists a child below its parent, with the name and the path it has in the router', () => {
            const tree = routesTree(
                INDEX_ROUTE,
                [
                    "detail: { component: 'sw-example-detail', path: 'detail/:id?', children: {",
                    "    base: { component: 'sw-example-base', path: 'base', children: {",
                    "        deep: { component: 'sw-example-deep', path: 'deep' },",
                    '    } },',
                    "    advanced: { component: 'sw-example-advanced', path: 'advanced' },",
                    '} }',
                ].join('\n'),
            );

            expect(routes(tree)).toEqual([
                '  sw.example.detail  /sw/example/detail/:id?  -> sw-example-detail',
                '    sw.example.detail.advanced  /sw/example/detail/:id?/advanced  -> sw-example-advanced',
                '    sw.example.detail.base  /sw/example/detail/:id?/base  -> sw-example-base',
                '      sw.example.detail.base.deep  /sw/example/detail/:id?/base/deep  -> sw-example-deep',
                '  sw.example.index  /sw/example/index  -> sw-example-list',
            ]);
        });

        it('keeps the path of a core route, which gets no prefix', () => {
            const tree = routesTree("error: { component: 'sw-example-error', path: '/error', coreRoute: true }");

            expect(routes(tree)).toEqual(['  sw.example.error  /error  -> sw-example-error  coreRoute']);
        });

        it('says where a route redirects to, what it needs and what it hands to its component', () => {
            const tree = routesTree(
                [
                    'detail: {',
                    "    component: 'sw-example-detail', path: 'detail/:id', alias: 'show/:id',",
                    "    redirect: { name: 'sw.example.detail.base' },",
                    '    props: { default: (route) => ({ exampleId: route.params.id }) },',
                    "    meta: { privilege: 'example.viewer', parentPath: 'sw.example.index', appSystem: { view: 'detail' } },",
                    '}',
                ].join('\n'),
            );

            expect(routes(tree)).toEqual([
                [
                    '  sw.example.detail',
                    '/sw/example/detail/:id',
                    '-> sw-example-detail',
                    'redirect=sw.example.detail.base',
                    'alias=/sw/example/show/:id',
                    'privilege=example.viewer',
                    'parentPath=sw.example.index',
                    'appSystemView=detail',
                    'propsMapper',
                ].join('  '),
            ]);
        });

        it('leaves the alias of a child as it is, and builds the path of a child of a core route on its path', () => {
            const tree = routesTree(
                [
                    "error: { component: 'sw-example-error', path: '/error', coreRoute: true, alias: '/failed', children: {",
                    "    details: { component: 'sw-example-error-details', path: 'details', alias: 'more' },",
                    '} }',
                ].join('\n'),
            );

            expect(routes(tree)).toEqual([
                '  sw.example.error  /error  -> sw-example-error  alias=/failed  coreRoute',
                '    sw.example.error.details  /error/details  -> sw-example-error-details  alias=more',
            ]);
        });

        it('sees the props of a route that are written as a method', () => {
            const tree = routesTree(
                "detail: { component: 'sw-example-detail', path: 'detail/:id', props(route) { return route.params; } }",
            );

            expect(routes(tree)).toEqual(['  sw.example.detail  /sw/example/detail/:id  -> sw-example-detail  propsMapper']);
        });

        it('names the default component of a route that has several', () => {
            const tree = routesTree("index: { components: { default: 'sw-example-list' }, path: 'index' }");

            expect(routes(tree)).toEqual(['  sw.example.index  /sw/example/index  -> sw-example-list']);
        });

        it('reads the children that a function of the file returns', () => {
            const tree = treeOf({
                [moduleFile('sw-example')]: [
                    'function detailChildren() {',
                    "    return { base: { component: 'sw-example-base', path: 'base' } };",
                    '}',
                    "Shopware.Module.register('sw-example', { routes: {",
                    "    detail: { component: 'sw-example-detail', path: 'detail/:id', children: detailChildren() },",
                    '} });',
                ].join('\n'),
            });

            expect(routes(tree)).toEqual([
                '  sw.example.detail  /sw/example/detail/:id  -> sw-example-detail',
                '    sw.example.detail.base  /sw/example/detail/:id/base  -> sw-example-base',
            ]);
        });

        it('lists a route once per flag state when a major flag decides what it is', () => {
            const tree = routesTree(
                [
                    "detail: { component: 'sw-example-detail', path: 'detail/:id', meta: {",
                    `    parentPath: ${MAJOR_FLAG} ? 'sw.example.index.all' : 'sw.example.index',`,
                    '} }',
                ].join('\n'),
            );

            expect(routes(tree)).toEqual([
                '  sw.example.detail  /sw/example/detail/:id  -> sw-example-detail  parentPath=sw.example.index  [until v6.8.0]',
                '  sw.example.detail  /sw/example/detail/:id  -> sw-example-detail  parentPath=sw.example.index.all  [from v6.8.0]',
            ]);
        });

        it('carries the markers of the comment above a route', () => {
            const tree = routesTree(
                [
                    '/** @deprecated tag:v6.8.0 - Will be removed, use sw.example.index instead. */',
                    "list: { component: 'sw-example-list', path: 'list' }",
                ].join('\n'),
            );

            expect(routes(tree)).toEqual([
                '  sw.example.list  /sw/example/list  -> sw-example-list  [deprecated tag:v6.8.0]',
            ]);
        });

        it('notes what it cannot follow to a literal, and still lists the route it belongs to', () => {
            const tree = routesTree(
                "index: { component: isCloud ? 'sw-example-cloud' : 'sw-example-list', path: 'index' }",
                'imported: importedRoute',
                '...moreRoutes',
            );

            expect(outline(tree).slice(4)).toEqual([
                'routes',
                '  sw.example.index  /sw/example/index',
                'notes',
                '  unresolved routes ...moreRoutes',
                '  unresolved routes imported: importedRoute',
                "  unresolved routes isCloud ? 'sw-example-cloud' : 'sw-example-list'",
            ]);
        });

        it('reads a redirect that only one flag state has', () => {
            const redirect = `${MAJOR_FLAG} ? { name: 'sw.example.index' } : undefined`;
            const tree = routesTree(`detail: { component: 'sw-example-detail', path: 'detail/:id', redirect: ${redirect} }`);

            expect(outline(tree).slice(4)).toEqual([
                'routes',
                '  sw.example.detail  /sw/example/detail/:id  -> sw-example-detail  [until v6.8.0]',
                '  sw.example.detail  /sw/example/detail/:id  -> sw-example-detail  redirect=sw.example.index  [from v6.8.0]',
            ]);
        });

        it('notes the value of one flag state that is no plain string', () => {
            const tree = routesTree(
                `detail: { component: ${MAJOR_FLAG} ? NewDetail : 'sw-example-detail', path: 'detail/:id' }`,
            );

            expect(outline(tree).slice(4)).toEqual([
                'routes',
                '  sw.example.detail  /sw/example/detail/:id  -> sw-example-detail  [until v6.8.0]',
                '  sw.example.detail  /sw/example/detail/:id  [from v6.8.0]',
                'notes',
                '  unresolved routes NewDetail',
            ]);
        });

        it('notes what a route takes over from another place: a spread, a shorthand and a meta that is no literal', () => {
            const tree = routesTree("detail: { component, path: 'detail/:id', meta: DETAIL_META, ...shared }");

            expect(outline(tree).slice(4)).toEqual([
                'routes',
                '  sw.example.detail  /sw/example/detail/:id',
                'notes',
                '  unresolved routes ...shared',
                '  unresolved routes DETAIL_META',
                '  unresolved routes component',
            ]);
        });

        it('notes a manifest that takes its options over from another place', () => {
            const tree = moduleTree(`...base, navigation, routes: { ${INDEX_ROUTE} }`);

            expect(outline(tree).slice(4)).toEqual([
                'routes',
                '  sw.example.index  /sw/example/index  -> sw-example-list',
                'notes',
                '  unresolved module ...base',
                '  unresolved navigation navigation',
            ]);
        });

        it('notes a path that a major flag decides, and reads it as it is in the current state', () => {
            const path = `${MAJOR_FLAG} ? 'show/:id' : 'detail/:id'`;
            const tree = routesTree(`detail: { component: 'sw-example-detail', path: ${path} }`);

            expect(outline(tree).slice(4)).toEqual([
                'routes',
                '  sw.example.detail  /sw/example/detail/:id  -> sw-example-detail',
                'notes',
                "  unresolved routes Shopware.Feature.isActive('v6.8.0.0') ? 'show/:id' : 'detail/:id'",
            ]);
        });

        it('notes what a function does to a route besides returning it', () => {
            const tree = routesTree(
                [
                    'index: (() => {',
                    "    const route = { component: 'sw-example-list', path: 'index' };",
                    `    if (${MAJOR_FLAG}) { route.children = {}; }`,
                    '    return route;',
                    '})()',
                ].join('\n'),
            );

            expect(outline(tree).slice(4)).toEqual([
                'routes',
                '  sw.example.index  /sw/example/index  -> sw-example-list',
                'notes',
                "  unresolved routes if (Shopware.Feature.isActive('v6.8.0.0')) { route.children = {}; }",
            ]);
        });
    });

    describe('the navigation of a module', () => {
        it('lists the entries that have an id, because a plugin names an entry by it', () => {
            const tree = moduleTree(
                [
                    'routes: {},',
                    'navigation: [',
                    "    { id: 'sw-example', label: 'sw-example.general.mainMenuItemGeneral', position: 30, privilege: 'example.viewer' },",
                    "    { id: 'sw-example-list', path: 'sw.example.index', parent: 'sw-example', privilege: 'example.viewer' },",
                    "    { label: 'sw-example.general.mainMenuItemList', path: 'sw.example.index', parent: 'sw-example' },",
                    '],',
                ].join('\n'),
            );

            expect(section(tree, 'navigation')).toEqual([
                '  sw-example  privilege=example.viewer',
                '  sw-example-list  path=sw.example.index  parent=sw-example  privilege=example.viewer',
            ]);
        });

        it('notes an id and a prefix it cannot read as a string, instead of dropping them without a trace', () => {
            const tree = moduleTree(
                `routePrefixName: PREFIX, routes: { ${INDEX_ROUTE} }, navigation: [{ id: NAVIGATION_ID, path: 'sw.example.index' }]`,
            );

            expect(outline(tree).slice(4)).toEqual([
                'routes',
                '  sw.example.index  /sw/example/index  -> sw-example-list',
                'notes',
                '  unresolved module PREFIX',
                '  unresolved navigation NAVIGATION_ID',
            ]);
        });

        it('notes a navigation it cannot read as a list of literals', () => {
            const tree = moduleTree("routes: {}, navigation: [{ id: 'sw-example' }, ...moreEntries]");

            expect(outline(tree).slice(4)).toEqual([
                'navigation',
                '  sw-example',
                'notes',
                '  unresolved navigation ...moreEntries',
            ]);
        });
    });

    describe('index.json', () => {
        it('lists the modules, and the routes and navigation ids with the module that holds them', () => {
            const tree = moduleTree(
                [
                    `routes: { ${INDEX_ROUTE}, detail: { component: 'sw-example-detail', path: 'detail/:id', children: {`,
                    "    base: { component: 'sw-example-base', path: 'base' },",
                    '} } },',
                    "navigation: [{ id: 'sw-example' }],",
                ].join('\n'),
            );

            expect(index(tree)).toMatchObject({
                modules: { 'sw-example': { file: 'module/sw-example/module', visibility: 'public' } },
                routes: {
                    'sw.example.detail': ['sw-example'],
                    'sw.example.detail.base': ['sw-example'],
                    'sw.example.index': ['sw-example'],
                },
                navigation: { 'sw-example': ['sw-example'] },
            });
        });

        it('lists the routes and navigation ids of a private module, and leaves out a route that is private itself', () => {
            const tree = modulesTree({
                'sw-example': `routes: { ${INDEX_ROUTE},\n/** @private */\ninternal: { component: 'sw-example-internal', path: 'internal' } }`,
                'sw-hidden': `/** @private */ routes: { ${INDEX_ROUTE} }, navigation: [{ id: 'sw-hidden' }]`,
            });

            expect(index(tree)).toMatchObject({ modules: { 'sw-hidden': { visibility: 'private' } } });
            expect(index(tree).routes).toEqual({
                'sw.example.index': ['sw-example'],
                'sw.hidden.index': ['sw-hidden'],
            });
            expect(index(tree).navigation).toEqual({ 'sw-hidden': ['sw-hidden'] });
        });
    });
});
