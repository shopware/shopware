/**
 * @sw-package framework
 *
 * Reads the signature of a snippet text with the parser of vue-i18n, so the snapshot sees the placeholders and
 * plural forms the way the Administration does at runtime.
 */
import { createParser } from '@intlify/message-compiler';
import type { Node, ResourceNode } from '@intlify/message-compiler';
import { byCodePoint } from '../../helpers/code-point-order';

/**
 * The node types of the parser that hold a placeholder. `NodeTypes` is a `const enum`, which the transpiler of the
 * scripts cannot inline from a declaration file.
 */
const NAMED = 4;
const LIST = 5;

/**
 * @private
 *
 * The placeholders of a text, sorted, and the number of its plural forms. A literal such as `{'@'}` is none.
 */
export interface SnippetSignature {
    placeholders: string[];
    forms: number;
}

type ParsedNode = Omit<Node, 'type'> & {
    type: number;
    key?: string | ParsedNode;
    index?: number;
    body?: ParsedNode;
    cases?: ParsedNode[];
    items?: ParsedNode[];
    modifier?: ParsedNode;
};

function placeholdersIn(node: ParsedNode): string[] {
    const own = node.type === NAMED && typeof node.key === 'string' ? [node.key] : [];
    const listed = node.type === LIST && node.index !== undefined ? [String(node.index)] : [];
    const children = [
        node.body,
        ...(node.cases ?? []),
        ...(node.items ?? []),
        typeof node.key === 'object' ? node.key : undefined,
    ].filter((child): child is ParsedNode => child !== undefined);

    return [...own, ...listed, ...children.flatMap(placeholdersIn)];
}

/**
 * @private
 *
 * The signature of a text, or the message of the first error of the parser, which vue-i18n reports for the text
 * at runtime too.
 */
export function snippetSignature(text: string): SnippetSignature | { error: string } {
    const errors: string[] = [];
    const resource: ResourceNode = createParser({ onError: (error) => errors.push(error.message) }).parse(text);

    if (errors.length > 0) {
        return { error: errors[0] };
    }

    const body = resource.body as ParsedNode;

    return {
        placeholders: [...new Set(placeholdersIn(body))].sort(byCodePoint),
        forms: body.cases?.length ?? 1,
    };
}
