/**
 * @sw-package framework
 *
 * Small source trees for the specs about the filters, directives and ACL privileges that core registers.
 */
import type { SourceTree } from '../source/source-tree';
import { treeOf } from './example-components';

/** @private */
export const FILTER_FILE = 'src/app/filter/example.filter.ts';

/** @private */
export const DIRECTIVE_FILE = 'src/app/directive/example.directive.ts';

/** @private */
export const ACL_FILE = 'src/module/sw-example/acl/index.js';

/** @private */
export const FILTER_REPORT = 'app/filter.api.md';

/** @private */
export const DIRECTIVE_REPORT = 'app/directive.api.md';

/** @private */
export const ACL_REPORT = 'module/sw-example/acl.api.md';

/**
 * @private
 *
 * A tree with the example file of each registry that is given.
 */
export function registriesTree({
    filters,
    directives,
    acl,
}: {
    filters?: string;
    directives?: string;
    acl?: string;
}): SourceTree {
    return treeOf({
        ...(filters === undefined ? {} : { [FILTER_FILE]: filters }),
        ...(directives === undefined ? {} : { [DIRECTIVE_FILE]: directives }),
        ...(acl === undefined ? {} : { [ACL_FILE]: acl }),
    });
}

/**
 * @private
 *
 * The ACL file of `sw-example` with one entry for the key `example`, below the parent `examples`. `roles` is the
 * body of its roles object.
 */
export function exampleAcl(roles: string, entry = "category: 'permissions',\n    parent: 'examples',"): SourceTree {
    return registriesTree({
        acl: [
            "Shopware.Service('privileges').addPrivilegeMappingEntry({",
            `    ${entry}`,
            "    key: 'example',",
            `    roles: {\n${roles}\n    },`,
            '});',
        ].join('\n'),
    });
}

/** @private */
export function role(name: string, comment = ''): string {
    return `${comment}        ${name}: { privileges: ['example:read'], dependencies: [] },`;
}
