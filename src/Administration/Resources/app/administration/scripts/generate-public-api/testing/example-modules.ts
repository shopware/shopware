/**
 * @sw-package framework
 *
 * Small source trees for the specs about modules: every module stands in `src/module/<id>/index.js`, given by
 * the manifest its registration gets.
 */
import type { SourceTree } from '../source/source-tree';
import { treeOf } from './example-components';

/** @private */
export const MODULE_REPORT = 'module/sw-example/module.api.md';

/** @private */
export function moduleFile(id: string): string {
    return `src/module/${id}/index.js`;
}

/**
 * @private
 *
 * A tree with one module per id, each registered with the manifest the id maps to. A manifest that starts with
 * a comment has it above its registration.
 */
export function modulesTree(manifests: Record<string, string>): SourceTree {
    return treeOf(
        Object.fromEntries(
            Object.entries(manifests).map(([id, manifest]) => {
                const [, comment = '', options] = /^(\/\*\*.*?\*\/)?\s*([\s\S]*)$/.exec(manifest) ?? [];

                return [moduleFile(id), `${comment}\nShopware.Module.register('${id}', {\n${options}\n});\n`];
            }),
        ),
    );
}

/**
 * @private
 *
 * A tree that registers the module `sw-example` with these options of its manifest.
 */
export function moduleTree(manifest: string): SourceTree {
    return modulesTree({ 'sw-example': manifest });
}

/**
 * @private
 *
 * The same for a manifest that only has these routes, one per line.
 */
export function routesTree(...routes: string[]): SourceTree {
    return moduleTree(`routes: {\n${routes.join(',\n')}\n}`);
}
