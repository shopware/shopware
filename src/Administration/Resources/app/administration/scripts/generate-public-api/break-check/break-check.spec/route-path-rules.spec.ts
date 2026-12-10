/**
 * @sw-package framework
 *
 * What the break check reports for a change to the path of a route: a parameter that is lost or newly required,
 * and another path. The path of a child builds on the path of its parent, so the parent reports the change.
 */
import { moduleFile, routesTree } from '../../testing/example-modules';
import { check, detailRoute, detailTree, INDEX, summary } from './modules';

describe('scripts/generate-public-api/break-check/break-check route path rules', () => {
    it('reports a path parameter that is removed as a break', () => {
        const before = detailRoute("component: 'sw-example-detail', path: 'detail/:id'");
        const after = detailRoute("component: 'sw-example-detail', path: 'detail'");

        expect(check(before, after)).toEqual([
            {
                group: 'Break',
                rule: 'route_param_missing',
                element: 'module:sw-example/route:sw.example.detail',
                states: ['current', 'major'],
                explanation:
                    'The path of the route sw.example.detail is now /sw/example/detail and no longer has the parameter id, ' +
                    'so plugin code that opens the route with it passes a value that the route ignores.',
                fix: 'keep the parameter id in the path of the route.',
                at: `${moduleFile('sw-example')}:5`,
            },
        ]);
    });

    it.each([
        [
            'becomes required',
            'detail/:id?',
            'detail/:id',
            'the parameter id',
        ],
        [
            'becomes required with a pattern',
            'detail/:id([0-9a-f]+)*',
            'detail/:id([0-9a-f]+)+',
            'the parameter id',
        ],
        [
            'is new',
            'detail/:id',
            'detail/:id/:tab',
            'the parameter tab',
        ],
    ])(
        'reports a path parameter that %s as a break, because the router no longer resolves the route without it',
        (_change, from, to, required) => {
            const before = detailRoute(`component: 'sw-example-detail', path: '${from}'`);
            const after = detailRoute(`component: 'sw-example-detail', path: '${to}'`);

            expect(check(before, after)).toMatchObject([
                {
                    group: 'Break',
                    rule: 'route_param_required',
                    element: 'module:sw-example/route:sw.example.detail',
                    explanation:
                        `The path of the route sw.example.detail is now /sw/example/${to} and requires ${required}, ` +
                        'so plugin code that opens the route without it fails with "Missing required param".',
                    fix: `make ${required} optional with a ? after it.`,
                },
            ]);
        },
    );

    it('reports a renamed path parameter as lost and as newly required, because plugin code passes the old name', () => {
        const before = detailRoute("component: 'sw-example-detail', path: 'detail/:id'");
        const after = detailRoute("component: 'sw-example-detail', path: 'detail/:exampleId'");

        expect(summary(check(before, after))).toEqual([
            'Break  route_param_missing  module:sw-example/route:sw.example.detail  current, major',
            'Break  route_param_required  module:sw-example/route:sw.example.detail  current, major',
        ]);
    });

    it.each([
        [
            'loses a parameter',
            { detail: 'detail', deepBefore: 'deep/:tab?', deepAfter: 'deep' },
            'keep the parameter id in the path of the route.',
            'keep the parameter tab in the path of the route.',
        ],
        [
            'requires a new parameter',
            { detail: 'detail/:id/:variant', deepBefore: 'deep', deepAfter: 'deep/:tab' },
            'make the parameter variant optional with a ? after it.',
            'make the parameter tab optional with a ? after it.',
        ],
    ])(
        'reports the change once on a route that %s, and on a route below it only what it adds',
        (_change, paths, detailFix, deepFix) => {
            const before = routesTree(INDEX, detailTree('detail/:id', paths.deepBefore));
            const after = routesTree(INDEX, detailTree(paths.detail, paths.deepAfter));

            expect(check(before, after).map(({ element, fix }) => `${element}  ${fix}`)).toEqual([
                `module:sw-example/route:sw.example.detail  ${detailFix}`,
                `module:sw-example/route:sw.example.detail.base.deep  ${deepFix}`,
            ]);
        },
    );

    it('mentions a path that changes for the routes below it once, on the route that changed it', () => {
        const before = routesTree(INDEX, detailTree());
        const after = routesTree(INDEX, detailTree('show/:id'));

        expect(summary(check(before, after))).toEqual([
            'Info  route_path_changed  module:sw-example/route:sw.example.detail  current, major',
        ]);
    });

    it.each([
        ['a static part that changes', 'show/:id'],
        ['a new optional parameter', 'detail/:id/:tab?'],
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
});
