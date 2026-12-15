/**
 * @sw-package framework
 *
 * Finds the modules core registers: the calls of `Shopware.Module.register` with the manifest each one gets.
 */
import ts from 'typescript';
import type { FlagContext } from '../../model/flag-states';
import type { SourceTree } from '../../source/source-tree';
import type { Declarations, Located } from '../declarations';
import { findRegistrations, registerCallOn } from '../registered-units';
import type { Registered } from '../registered-units';
import { statementOf } from '../script-nodes';

/**
 * @private
 *
 * One registered module. `holder` is the statement of the registration, whose comment speaks for the module.
 */
export interface ModuleRegistration extends Registered {
    manifest: Located<ts.ObjectLiteralExpression>;
    holder: Located;
}

/**
 * @private
 *
 * Every module registration of the tree.
 */
export function moduleRegistrations(tree: SourceTree, declarations: Declarations, flags: FlagContext): ModuleRegistration[] {
    return findRegistrations(
        {
            mention: /\bModule\s*\.\s*register\s*\(/,
            isCall: registerCallOn(/(?:^|\.)Module$/),
            read: (call, source) => {
                const [id, manifest] = call.arguments;
                const { node } = manifest === undefined ? { node: undefined } : declarations.valueOf(manifest, source);

                // A manifest of another file would be read with the lines and comments of this one.
                return id !== undefined &&
                    ts.isStringLiteralLike(id) &&
                    node !== undefined &&
                    ts.isObjectLiteralExpression(node) &&
                    node.getSourceFile() === source
                    ? { name: id.text, manifest: { node, source }, holder: { node: statementOf(call), source } }
                    : undefined;
            },
            forwardingFiles: [],
            needs: 'a module needs a literal id and a manifest that is an object literal of the same file',
        },
        tree,
        declarations,
        flags,
    );
}
