/**
 * @sw-package framework
 *
 * What the break check reports for a module: one that is gone, new or private, and a change to its routes and
 * its navigation entries, which plugin code names without the module.
 */
import { buildModel } from '../../read/build-model';
import type { SourceTree } from '../../source/source-tree';
import { MAJOR, OPTIONS } from '../../testing/example-components';
import { moduleFile, modulesTree, moduleTree, routesTree } from '../../testing/example-modules';
import { classifyChanges, explainChanges } from '../break-check';
import type { Finding } from '../finding';

const NO_MODULE = modulesTree({});

const MAJOR_FLAG = `Shopware.${MAJOR.replace('feature', 'Feature')}`;

const INDEX = "index: { component: 'sw-example-list', path: 'index' }";

const DETAIL = "detail: { component: 'sw-example-detail', path: 'detail/:id' }";

const DEPRECATED = '/** @deprecated tag:v6.7.0 - Will be removed. */';

/** A route with a child that has a child of its own. */
const DETAIL_TREE = [
    "detail: { component: 'sw-example-detail', path: 'detail/:id', children: {",
    "    base: { component: 'sw-example-base', path: 'base', children: {",
    "        deep: { component: 'sw-example-deep', path: 'deep' },",
    '    } },',
    '} }',
].join('\n');

function check(before: SourceTree, after: SourceTree): Finding[] {
    return classifyChanges(buildModel(before, OPTIONS), buildModel(after, OPTIONS));
}

/** One line per finding: its group, its rule, its element and its flag states. */
function summary(findings: Finding[]): string[] {
    return findings.map(({ group, rule, element, states }) => `${group}  ${rule}  ${element}  ${states.join(', ')}`);
}

/** The example module with one route, written as its options besides the key. */
function detailRoute(options: string): SourceTree {
    return routesTree(INDEX, `detail: { ${options} }`);
}

function navigation(...entries: string[]): SourceTree {
    return moduleTree(`routes: { ${INDEX} }, navigation: [${entries.join(', ')}]`);
}

describe('scripts/generate-public-api/break-check/break-check module rules', () => {
    describe('a module as a whole', () => {
        it('reports a module that is gone as a break, and every route it took with it', () => {
            expect(check(routesTree(INDEX), NO_MODULE)).toEqual([
                {
                    group: 'Break',
                    rule: 'module_missing',
                    element: 'module:sw-example',
                    states: ['current', 'major'],
                    explanation:
                        'The module is gone, so plugin code that reads ' +
                        "Shopware.Module.getModuleRegistry().get('sw-example') gets undefined.",
                    fix: 'pattern "Removal". Keep the module and mark it /** @deprecated tag:v6.8.0 - Will be removed. */.',
                },
                {
                    group: 'Break',
                    rule: 'route_missing',
                    element: 'module:sw-example/route:sw.example.index',
                    states: ['current', 'major'],
                    explanation:
                        'The route sw.example.index is gone, so plugin code that opens sw.example.index, links to it ' +
                        'or names it as a parentPath finds no route.',
                    fix: 'pattern "Removal". Keep the route and mark it /** @deprecated tag:v6.8.0 - Will be removed. */.',
                },
            ]);
        });

        it('allows the removal of a module that carried a released @deprecated marker, with its routes', () => {
            const deprecated = moduleTree(`${DEPRECATED} routes: { ${INDEX} }, navigation: [{ id: 'sw-example' }]`);

            expect(check(deprecated, NO_MODULE)).toMatchObject([
                { group: 'Allowed', rule: 'deprecated_removal', element: 'module:sw-example' },
                {
                    group: 'Allowed',
                    rule: 'deprecated_removal',
                    element: 'module:sw-example/navigation:sw-example',
                    explanation: 'The module carries @deprecated tag:v6.7.0, which announced that it goes away.',
                },
                { group: 'Allowed', rule: 'deprecated_removal', element: 'module:sw-example/route:sw.example.index' },
            ]);
        });

        it('keeps a route a break that a deprecated module loses while the module stays', () => {
            const before = moduleTree(`${DEPRECATED} routes: { ${INDEX}, ${DETAIL} }`);
            const after = moduleTree(`${DEPRECATED} routes: { ${INDEX} }`);

            expect(summary(check(before, after))).toEqual([
                'Break  route_missing  module:sw-example/route:sw.example.detail  current, major',
            ]);
        });

        it('reports a new module as an addition with its routes, and of a private one only the routes as public API', () => {
            const privateModule = moduleTree(`/** @private */ routes: { ${INDEX} }`);

            expect(summary(check(NO_MODULE, routesTree(INDEX)))).toEqual([
                'Addition  module_added  module:sw-example  current, major',
                'Addition  route_added  module:sw-example/route:sw.example.index  current, major',
            ]);
            expect(summary([...check(privateModule, NO_MODULE), ...check(NO_MODULE, privateModule)])).toEqual([
                'Break  route_missing  module:sw-example/route:sw.example.index  current, major',
                'Private  module_missing  module:sw-example  current, major',
                'Addition  route_added  module:sw-example/route:sw.example.index  current, major',
                'Private  module_added  module:sw-example  current, major',
            ]);
        });

        it('reports a module that becomes private, and a change to its routes in the same commit as a break', () => {
            const after = moduleTree('/** @private */ routes: {}');

            expect(summary(check(routesTree(INDEX), after))).toEqual([
                'Break  route_missing  module:sw-example/route:sw.example.index  current, major',
                'Break  visibility_became_private  module:sw-example  current, major',
            ]);
        });
    });

    describe('a route that comes or goes', () => {
        it('reports a removed route as a break and a new one as an addition, at the registration', () => {
            const one = routesTree(INDEX);
            const two = routesTree(INDEX, DETAIL);

            expect(check(two, one)).toMatchObject([
                {
                    group: 'Break',
                    rule: 'route_missing',
                    element: 'module:sw-example/route:sw.example.detail',
                    at: `${moduleFile('sw-example')}:2`,
                },
            ]);
            expect(check(one, two)).toMatchObject([
                {
                    group: 'Addition',
                    rule: 'route_added',
                    element: 'module:sw-example/route:sw.example.detail',
                    at: `${moduleFile('sw-example')}:5`,
                },
            ]);
        });

        it('reports the children of a removed route too, because plugin code opens them by their own name', () => {
            const before = routesTree(
                INDEX,
                "detail: { component: 'sw-example-detail', path: 'detail/:id', children: { base: { component: 'sw-example-base', path: 'base' } } }",
            );

            expect(summary(check(before, routesTree(INDEX)))).toEqual([
                'Break  route_missing  module:sw-example/route:sw.example.detail  current, major',
                'Break  route_missing  module:sw-example/route:sw.example.detail.base  current, major',
            ]);
        });

        it('allows the removal of a route that carried a released @deprecated marker', () => {
            const before = routesTree(INDEX, `${DEPRECATED}\n${DETAIL}`);

            expect(check(before, routesTree(INDEX))).toMatchObject([
                {
                    group: 'Allowed',
                    rule: 'deprecated_removal',
                    element: 'module:sw-example/route:sw.example.detail',
                    explanation: 'The route carries @deprecated tag:v6.7.0, which announced that it goes away.',
                },
            ]);
        });

        it('allows the removal of the routes below a route that carried a released @deprecated marker', () => {
            const before = routesTree(INDEX, `${DEPRECATED}\n${DETAIL_TREE}`);

            expect(summary(check(before, routesTree(INDEX)))).toEqual([
                'Allowed  deprecated_removal  module:sw-example/route:sw.example.detail  current, major',
                'Allowed  deprecated_removal  module:sw-example/route:sw.example.detail.base  current, major',
                'Allowed  deprecated_removal  module:sw-example/route:sw.example.detail.base.deep  current, major',
            ]);
        });

        it('reports nothing for a route that moves to another module and keeps its name', () => {
            const after = modulesTree({
                'sw-example': `routes: { ${INDEX} }`,
                'sw-example-detail': `routePrefixName: 'sw.example', routePrefixPath: 'sw/example', routes: { ${DETAIL} }`,
            });

            expect(summary(check(routesTree(INDEX, DETAIL), after))).toEqual([
                'Addition  module_added  module:sw-example-detail  current, major',
            ]);
        });

        it('reports a removed private route of a public module as private', () => {
            const before = routesTree(INDEX, `/** @private */\n${DETAIL}`);

            expect(summary(check(before, routesTree(INDEX)))).toEqual([
                'Private  route_missing  module:sw-example/route:sw.example.detail  current, major',
            ]);
        });

        it('lets the announcement that a route becomes private cover the routes below it', () => {
            const before = routesTree(INDEX, `/** @bc-change BecomesPrivate version:v6.7.0 */\n${DETAIL_TREE}`);
            const after = routesTree(INDEX, `/** @private */\n${DETAIL_TREE}`);

            expect(summary(check(before, after))).toEqual([
                'Allowed  announced_change  module:sw-example/route:sw.example.detail  current, major',
                'Allowed  announced_change  module:sw-example/route:sw.example.detail.base  current, major',
                'Allowed  announced_change  module:sw-example/route:sw.example.detail.base.deep  current, major',
            ]);
        });

        it('reports the removed routes below a private route as private, because they render inside it', () => {
            const before = routesTree(INDEX, `/** @private */\n${DETAIL_TREE}`);

            expect(summary(check(before, routesTree(INDEX)))).toEqual([
                'Private  route_missing  module:sw-example/route:sw.example.detail  current, major',
                'Private  route_missing  module:sw-example/route:sw.example.detail.base  current, major',
                'Private  route_missing  module:sw-example/route:sw.example.detail.base.deep  current, major',
            ]);
        });

        it('shows plugin code that opens the removed route with its parameters', () => {
            const [finding] = explainChanges(
                buildModel(routesTree(INDEX, DETAIL), OPTIONS),
                buildModel(routesTree(INDEX), OPTIONS),
            );

            expect(finding.detail).toMatchObject({
                headline: 'The route sw.example.detail is gone',
                example: {
                    language: 'javascript',
                    lines: ["this.$router.push({ name: 'sw.example.detail', params: { id } });"],
                    broken: 0,
                },
            });
        });
    });

    describe('a route that changes', () => {
        it('reports a top-level route that becomes a child, which a route middleware no longer gets', () => {
            const before = routesTree(INDEX, "base: { component: 'sw-example-base', path: 'base' }");
            const after = modulesTree({
                'sw-example': `routePrefixName: 'sw', routePrefixPath: 'sw', routes: { example: { component: 'sw-example-page', path: 'example', children: { ${INDEX}, base: { component: 'sw-example-base', path: 'base' } } } }`,
            });

            expect(check(before, after)).toMatchObject([
                {
                    group: 'Break',
                    rule: 'route_parent_changed',
                    element: 'module:sw-example/route:sw.example.base',
                    explanation:
                        'The route sw.example.base is now a child of sw.example and no longer a top-level route, ' +
                        'so the routeMiddleware of a plugin no longer gets it and cannot add child routes to it.',
                    fix: 'keep the route sw.example.base at the top level.',
                },
                { group: 'Break', rule: 'route_parent_changed', element: 'module:sw-example/route:sw.example.index' },
                { group: 'Addition', rule: 'route_added', element: 'module:sw-example/route:sw.example' },
            ]);
        });

        it('reports a child that becomes a top-level route, which no longer renders inside its parent', () => {
            const before = modulesTree({
                'sw-example': `routePrefixName: 'sw', routePrefixPath: 'sw', routes: { example: { component: 'sw-example-page', path: 'example', children: { ${INDEX} } } }`,
            });
            const after = modulesTree({
                'sw-example': `routePrefixName: 'sw', routePrefixPath: 'sw', routes: { example: { component: 'sw-example-page', path: 'example' }, 'example.index': { component: 'sw-example-list', path: 'example/index' } }`,
            });

            expect(check(before, after)).toMatchObject([
                {
                    group: 'Break',
                    rule: 'route_parent_changed',
                    element: 'module:sw-example/route:sw.example.index',
                    explanation:
                        'The route sw.example.index is now a top-level route and no longer a child of sw.example, ' +
                        'so it no longer renders inside the page of sw.example.',
                    fix: 'keep the route sw.example.index below sw.example.',
                },
            ]);
        });

        it.each([
            ['removed', 'detail', 'the parameter id'],
            ['renamed', 'detail/:exampleId', 'the parameter id'],
        ])('reports a path parameter that is %s as a break', (_change, path, lost) => {
            const before = detailRoute("component: 'sw-example-detail', path: 'detail/:id'");
            const after = detailRoute(`component: 'sw-example-detail', path: '${path}'`);

            expect(check(before, after)).toEqual([
                {
                    group: 'Break',
                    rule: 'route_param_missing',
                    element: 'module:sw-example/route:sw.example.detail',
                    states: ['current', 'major'],
                    explanation:
                        `The path of the route sw.example.detail is now /sw/example/${path} and no longer has ${lost}, ` +
                        'so plugin code that opens the route with it passes a value that the route ignores.',
                    fix: `keep ${lost} in the path of the route.`,
                    at: `${moduleFile('sw-example')}:5`,
                },
            ]);
        });

        it('reports the children of a route that loses a parameter, because their paths lose it too', () => {
            const child = "children: { base: { component: 'sw-example-base', path: 'base' } }";
            const before = detailRoute(`component: 'sw-example-detail', path: 'detail/:id', ${child}`);
            const after = detailRoute(`component: 'sw-example-detail', path: 'detail', ${child}`);

            expect(summary(check(before, after))).toEqual([
                'Break  route_param_missing  module:sw-example/route:sw.example.detail  current, major',
                'Break  route_param_missing  module:sw-example/route:sw.example.detail.base  current, major',
            ]);
        });

        it.each([
            ['a static part that changes', 'show/:id'],
            ['a new parameter', 'detail/:id/:tab'],
            ['a parameter that becomes optional', 'detail/:id?'],
        ])('mentions %s in the path as an info, because the route still takes what plugin code passes', (_change, path) => {
            const before = detailRoute("component: 'sw-example-detail', path: 'detail/:id'");
            const after = detailRoute(`component: 'sw-example-detail', path: '${path}'`);

            expect(check(before, after)).toMatchObject([
                {
                    group: 'Info',
                    rule: 'route_path_changed',
                    element: 'module:sw-example/route:sw.example.detail',
                    explanation:
                        `The path of the route sw.example.detail changed from /sw/example/detail/:id to /sw/example/${path}, ` +
                        'so links and bookmarks with the old path no longer open it.',
                },
            ]);
        });

        it('mentions a route that renders another component as an info', () => {
            const before = detailRoute("component: 'sw-example-detail', path: 'detail/:id'");
            const after = detailRoute("component: 'sw-example-page', path: 'detail/:id'");

            expect(check(before, after)).toMatchObject([
                {
                    group: 'Info',
                    rule: 'route_component_changed',
                    element: 'module:sw-example/route:sw.example.detail',
                    explanation:
                        'The route sw.example.detail now renders sw-example-page instead of sw-example-detail, ' +
                        'so plugin overrides of sw-example-detail no longer apply to this page.',
                },
            ]);
        });

        it('reports nothing for a change to the privilege, the parent path, the redirect or the alias of a route', () => {
            const before = detailRoute(
                "component: 'sw-example-detail', path: 'detail/:id', alias: 'show', redirect: { name: 'sw.example.index' }, meta: { privilege: 'example.viewer', parentPath: 'sw.example.index' }",
            );
            const after = detailRoute(
                "component: 'sw-example-detail', path: 'detail/:id', alias: 'view', redirect: { name: 'sw.example.detail' }, meta: { privilege: 'example.editor', parentPath: 'sw.settings.index' }",
            );

            expect(check(before, after)).toEqual([]);
        });

        it('reports a change behind the major flag for the major state only', () => {
            const before = detailRoute("component: 'sw-example-detail', path: 'detail/:id'");
            const after = detailRoute(
                `component: ${MAJOR_FLAG} ? 'sw-example-page' : 'sw-example-detail', path: 'detail/:id'`,
            );

            expect(summary(check(before, after))).toEqual([
                'Info  route_component_changed  module:sw-example/route:sw.example.detail  major',
            ]);
        });

        it('judges a route that outlives its module in another one, also when the old module announced its removal', () => {
            const routes = `routes: { ${DETAIL} }`;
            const after = modulesTree({
                'sw-other':
                    "routePrefixName: 'sw.example', routes: { detail: { component: 'sw-example-detail', path: 'detail' } }",
            });
            const lostParameter = 'Break  route_param_missing  module:sw-example/route:sw.example.detail  current, major';

            expect(summary(check(moduleTree(routes), after))).toEqual([
                'Break  module_missing  module:sw-example  current, major',
                lostParameter,
                'Addition  module_added  module:sw-other  current, major',
            ]);
            expect(summary(check(moduleTree(`${DEPRECATED} ${routes}`), after))).toEqual([
                lostParameter,
                'Addition  module_added  module:sw-other  current, major',
                'Allowed  deprecated_removal  module:sw-example  current, major',
            ]);
        });

        it('reports nothing for a route that gets its first component', () => {
            const before = detailRoute("path: 'detail/:id', redirect: { name: 'sw.example.index' }");
            const after = detailRoute(
                "component: 'sw-example-detail', path: 'detail/:id', redirect: { name: 'sw.example.index' }",
            );

            expect(check(before, after)).toEqual([]);
        });

        it('judges a route that moves to another module by what it is there', () => {
            const after = modulesTree({
                'sw-example': `routes: { ${INDEX} }`,
                'sw-example-detail':
                    "routePrefixName: 'sw.example', routePrefixPath: 'sw/example', routes: { detail: { component: 'sw-example-detail', path: 'detail' } }",
            });

            expect(summary(check(routesTree(INDEX, DETAIL), after))).toEqual([
                'Break  route_param_missing  module:sw-example/route:sw.example.detail  current, major',
                'Addition  module_added  module:sw-example-detail  current, major',
            ]);
        });
    });

    describe('navigation entries', () => {
        it('reports a removed navigation id as a break and a new one as an addition', () => {
            const one = navigation("{ id: 'sw-example' }");
            const two = navigation("{ id: 'sw-example' }", "{ id: 'sw-example-list', parent: 'sw-example' }");

            expect(check(two, one)).toMatchObject([
                {
                    group: 'Break',
                    rule: 'navigation_missing',
                    element: 'module:sw-example/navigation:sw-example-list',
                    explanation:
                        'The navigation entry sw-example-list is gone, so plugin navigation entries with the parent ' +
                        'sw-example-list lose their place in the main menu.',
                },
            ]);
            expect(summary(check(one, two))).toEqual([
                'Addition  navigation_added  module:sw-example/navigation:sw-example-list  current, major',
            ]);
        });

        it('reports nothing for an entry that moves to another module or changes its path, parent or privilege', () => {
            const before = navigation("{ id: 'sw-example', path: 'sw.example.index', parent: 'sw-catalogue' }");
            const after = modulesTree({
                'sw-example': `routes: { ${INDEX} }`,
                'sw-other':
                    "routes: {}, navigation: [{ id: 'sw-example', path: 'sw.other.index', parent: 'sw-content', privilege: 'example.viewer' }]",
            });

            expect(summary(check(before, after))).toEqual(['Addition  module_added  module:sw-other  current, major']);
        });

        it('reports nothing for an entry and a route that move into a private module, which still holds them for plugins', () => {
            const before = moduleTree(`routes: { ${INDEX}, ${DETAIL} }, navigation: [{ id: 'sw-example' }]`);
            const after = modulesTree({
                'sw-example': `routes: { ${INDEX} }`,
                'sw-hidden': `/** @private */ routePrefixName: 'sw.example', routePrefixPath: 'sw/example', routes: { ${DETAIL} }, navigation: [{ id: 'sw-example' }]`,
            });

            expect(summary(check(before, after))).toEqual(['Private  module_added  module:sw-hidden  current, major']);
        });

        it('reports a route and an entry of a private module that become private themselves as a break', () => {
            const before = moduleTree(`/** @private */ routes: { ${INDEX} }, navigation: [{ id: 'sw-example' }]`);
            const after = moduleTree(
                `/** @private */ routes: {\n/** @private */\n${INDEX} }, navigation: [\n/** @private */\n{ id: 'sw-example' }]`,
            );

            expect(summary(check(before, after))).toEqual([
                'Break  visibility_became_private  module:sw-example/navigation:sw-example  current, major',
                'Break  visibility_became_private  module:sw-example/route:sw.example.index  current, major',
            ]);
        });

        it('shows a plugin navigation entry below the removed one', () => {
            const [finding] = explainChanges(
                buildModel(navigation("{ id: 'sw-example' }"), OPTIONS),
                buildModel(navigation(), OPTIONS),
            );

            expect(finding.detail.example).toEqual({
                language: 'javascript',
                lines: [
                    "Shopware.Module.register('my-plugin', {",
                    '    navigation: [',
                    "        { id: 'my-plugin', label: 'my-plugin.title', path: 'my.plugin.index', parent: 'sw-example' },",
                    '    ],',
                    '});',
                ],
                broken: 2,
            });
        });
    });
});
