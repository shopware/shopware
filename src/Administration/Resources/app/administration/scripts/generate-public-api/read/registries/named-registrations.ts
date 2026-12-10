/**
 * @sw-package framework
 *
 * Reads the filters and the directives core registers: the calls of `Shopware.Filter.register` and
 * `Shopware.Directive.register` with a literal name. The comment above a registration speaks for what it
 * registers.
 */
import ts from 'typescript';
import type { FlagContext } from '../../model/flag-states';
import type { Member } from '../../model/members';
import type { SourceTree } from '../../source/source-tree';
import type { Declarations } from '../declarations';
import { functionOf, signatureOf } from '../member-reading';
import type { Reading } from '../member-reading';
import { assertUniqueNames, findRegistrations, registerCallOn, unitDoc } from '../registered-units';
import type { Registered } from '../registered-units';
import { isFunctionNode, statementOf } from '../script-nodes';
import type { FunctionNode, MethodCall } from '../script-nodes';
import { membersByFile } from './registered-members';
import type { RegisteredMembers } from './registered-members';

/** One registration under a literal name, with the value it registers. */
interface NamedRegistration extends Registered {
    call: MethodCall;
    value: ts.Expression | undefined;
    source: ts.SourceFile;
}

/** The calls of `register` on the factory `accessor`, as `Shopware.Filter.register('date', ...)`. */
function namedRegistrations(
    word: string,
    accessor: string,
    tree: SourceTree,
    declarations: Declarations,
    flags: FlagContext,
): NamedRegistration[] {
    const registrations = findRegistrations(
        {
            mention: new RegExp(`\\b${accessor}\\s*\\.\\s*register\\s*\\(`),
            isCall: registerCallOn(new RegExp(`(?:^|\\.)${accessor}$`)),
            read: (call, source) => {
                const [name, value] = call.arguments;

                return name !== undefined && ts.isStringLiteralLike(name)
                    ? { name: name.text, call, value, source }
                    : undefined;
            },
            forwardingFiles: [],
            needs: `a ${word} needs a literal name`,
        },
        tree,
        declarations,
        flags,
    );

    // The factory keeps the first registration of a name and warns about the second.
    assertUniqueNames(word, registrations);

    return registrations;
}

/** What the name, the line, the comment and the flag states of a registration make of every member. */
function registeredMember({ name, at, states, call, source }: NamedRegistration) {
    const { isPrivate, markers } = unitDoc({ node: statementOf(call), source });

    return { name, at, states, isPrivate, markers };
}

/** The function a filter registers when the file declares it, noted otherwise. */
function filterFunction(
    { value, source }: NamedRegistration,
    declarations: Declarations,
    reading: Reading,
): FunctionNode | undefined {
    const written = value === undefined ? undefined : functionOf(value);

    if (written !== undefined || value === undefined) {
        return written;
    }

    const { node, source: declaredIn } = declarations.valueOf(value, source);

    if (isFunctionNode(node) && declaredIn === source) {
        return node;
    }

    reading.unresolved('filters', value);

    return undefined;
}

/**
 * @private
 *
 * The filters of the tree with the signature of their function, which plugin code calls through
 * `Shopware.Filter.getByName`.
 */
export function readFilters(tree: SourceTree, declarations: Declarations, flags: FlagContext): RegisteredMembers[] {
    return membersByFile(
        'filter',
        namedRegistrations('filter', 'Filter', tree, declarations, flags),
        (registration, reading): Member<'filter'>[] => [
            {
                kind: 'filter',
                ...registeredMember(registration),
                ...signatureOf(filterFunction(registration, declarations, reading), registration.name, reading),
            },
        ],
    );
}

/**
 * @private
 *
 * The directives of the tree by their name. What a directive does with its binding is not read.
 */
export function readDirectives(tree: SourceTree, declarations: Declarations, flags: FlagContext): RegisteredMembers[] {
    return membersByFile(
        'directive',
        namedRegistrations('directive', 'Directive', tree, declarations, flags),
        (registration): Member<'directive'>[] => [{ kind: 'directive', ...registeredMember(registration) }],
    );
}
