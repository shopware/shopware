/**
 * @sw-package framework
 *
 * Small source trees for the specs about snippet keys. A file is given by its path below `src/` and its content,
 * which is written as JSON unless it is a string already.
 */
import type { SourceTree } from '../source/source-tree';
import { treeOf } from './example-components';

/** @private */
export const SNIPPET_REPORT = 'module/sw-example/snippet.api.md';

/** @private */
export const SNIPPET_FOLDER = 'module/sw-example/snippet';

/**
 * @private
 *
 * A tree with these snippet files.
 */
export function snippetsTree(files: Record<string, unknown>): SourceTree {
    return treeOf(
        Object.fromEntries(
            Object.entries(files).map(([file, content]) => [
                `src/${file}`,
                typeof content === 'string' ? content : JSON.stringify(content, null, 4),
            ]),
        ),
    );
}

/**
 * @private
 *
 * A tree with the snippet folder of the module `sw-example`: its `en.json` and, when given, its `deprecated.json`.
 */
export function exampleSnippets(en: object, deprecated?: object): SourceTree {
    return snippetsTree({
        [`${SNIPPET_FOLDER}/en.json`]: en,
        ...(deprecated === undefined ? {} : { [`${SNIPPET_FOLDER}/deprecated.json`]: deprecated }),
    });
}
