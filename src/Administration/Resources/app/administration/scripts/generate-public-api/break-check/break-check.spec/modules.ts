/**
 * @sw-package framework
 *
 * The example module and its routes that the specs about the module rules share.
 */
import { buildModel } from '../../read/build-model';
import type { SourceTree } from '../../source/source-tree';
import { OPTIONS } from '../../testing/example-components';
import { routesTree } from '../../testing/example-modules';
import { classifyChanges } from '../break-check';
import type { Finding } from '../finding';

/** @private */
export const INDEX = "index: { component: 'sw-example-list', path: 'index' }";

/** @private */
export const DETAIL = "detail: { component: 'sw-example-detail', path: 'detail/:id' }";

/**
 * @private
 *
 * A route with a child that has a child of its own.
 */
export function detailTree(detailPath = 'detail/:id', deepPath = 'deep'): string {
    return [
        `detail: { component: 'sw-example-detail', path: '${detailPath}', children: {`,
        "    base: { component: 'sw-example-base', path: 'base', children: {",
        `        deep: { component: 'sw-example-deep', path: '${deepPath}' },`,
        '    } },',
        '} }',
    ].join('\n');
}

/** @private */
export const DETAIL_TREE = detailTree();

/** @private */
export function check(before: SourceTree, after: SourceTree): Finding[] {
    return classifyChanges(buildModel(before, OPTIONS), buildModel(after, OPTIONS));
}

/**
 * @private
 *
 * One line per finding: its group, its rule, its element and its flag states.
 */
export function summary(findings: Finding[]): string[] {
    return findings.map(({ group, rule, element, states }) => `${group}  ${rule}  ${element}  ${states.join(', ')}`);
}

/**
 * @private
 *
 * The example module with one route, written as its options besides the key.
 */
export function detailRoute(options: string): SourceTree {
    return routesTree(INDEX, `detail: { ${options} }`);
}
