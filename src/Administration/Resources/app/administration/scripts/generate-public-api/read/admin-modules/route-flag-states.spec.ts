/**
 * @sw-package framework
 *
 * How the snapshot shows a route that a check of a major flag decides: its options, its children and the routes
 * it holds, and what it notes when the reader cannot follow such a check.
 */
import type { SourceTree } from '../../source/source-tree';
import { snapshotOf } from '../../snapshot/snapshot';
import { MAJOR, OPTIONS } from '../../testing/example-components';
import { MODULE_REPORT, routesTree } from '../../testing/example-modules';

const MAJOR_FLAG = `Shopware.${MAJOR.replace('feature', 'Feature')}`;

/** The lines of the outline in the report of the example module, without the empty ones. */
function outline(tree: SourceTree): string[] {
    const [, block = ''] = /```text\n([\s\S]*?)\n```/.exec(snapshotOf(tree, OPTIONS).files[MODULE_REPORT] ?? '') ?? [];

    return block.split('\n').filter((line) => line !== '');
}

describe('scripts/generate-public-api/read/admin-modules/routes in both flag states', () => {
    it('lists a route once per flag state when a major flag decides what it is', () => {
        const tree = routesTree(
            [
                "detail: { component: 'sw-example-detail', path: 'detail/:id', meta: {",
                `    parentPath: ${MAJOR_FLAG} ? 'sw.example.index.all' : 'sw.example.index',`,
                '} }',
            ].join('\n'),
        );

        expect(outline(tree).slice(4)).toEqual([
            'routes',
            '  sw.example.detail  /sw/example/detail/:id  -> sw-example-detail  parentPath=sw.example.index  [until v6.8.0]',
            '  sw.example.detail  /sw/example/detail/:id  -> sw-example-detail  parentPath=sw.example.index.all  [from v6.8.0]',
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

    /**
     * The children that a major flag added to the index route of sw-mail-template were missing from the snapshot.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23701
     */
    it('lists the children that only one flag state has, with the routes below them', () => {
        const tree = routesTree(
            [
                "detail: { component: 'sw-example-detail', path: 'detail/:id', children: " + MAJOR_FLAG + ' ? {',
                "    base: { component: 'sw-example-base', path: 'base', children: {",
                "        prices: { component: 'sw-example-prices', path: 'prices' },",
                '    } },',
                '} : undefined }',
            ].join('\n'),
        );

        expect(outline(tree).slice(4)).toEqual([
            'routes',
            '  sw.example.detail  /sw/example/detail/:id  -> sw-example-detail',
            '    sw.example.detail.base  /sw/example/detail/:id/base  -> sw-example-base  [from v6.8.0]',
            '      sw.example.detail.base.prices  /sw/example/detail/:id/base/prices  -> sw-example-prices  [from v6.8.0]',
        ]);
    });

    /** @characterization */
    it('notes children that a check of something other than a major flag decides', () => {
        const tree = routesTree(
            [
                "detail: { component: 'sw-example-detail', path: 'detail/:id', children: isCloud ? {",
                "    base: { component: 'sw-example-base', path: 'base' },",
                '} : undefined }',
            ].join('\n'),
        );

        expect(outline(tree).slice(4)).toEqual([
            'routes',
            '  sw.example.detail  /sw/example/detail/:id  -> sw-example-detail',
            'notes',
            "  unresolved routes isCloud ? { base: { component: 'sw-example-base', path: 'base' }, } : undefined",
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
