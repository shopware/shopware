/**
 * @sw-package framework
 *
 * Reads the ACL privileges core registers: the roles of every `addPrivilegeMappingEntry` call, named
 * `<key>.<role>` as `acl.can` and the dependencies of other roles name them.
 */
import ts from 'typescript';
import type { FlagContext } from '../../model/flag-states';
import type { Member, RoleItem } from '../../model/members';
import type { SourceTree } from '../../source/source-tree';
import type { Declarations } from '../declarations';
import type { Reading } from '../member-reading';
import { docOf, findRegistrations, unitDoc } from '../registered-units';
import type { Registered, UnitDoc } from '../registered-units';
import { commentsAt, isMethodCall, memberName, optionValue, statementOf } from '../script-nodes';
import type { MethodCall } from '../script-nodes';
import { membersByFile } from './registered-members';
import type { RegisteredMembers } from './registered-members';

const ADD_ENTRY = 'addPrivilegeMappingEntry';

/** One entry by its key, with the object the call gets. */
interface PrivilegeEntry extends Registered {
    call: MethodCall;
    entry: ts.ObjectLiteralExpression;
    source: ts.SourceFile;
}

function isAddEntryCall(node: ts.Node): node is MethodCall {
    return isMethodCall(node) && node.expression.name.text === ADD_ENTRY;
}

/**
 * The comment above an entry: in a chain of calls the one in front of its `.addPrivilegeMappingEntry(`, and for
 * the first call of the chain the one above the statement.
 */
function entryDoc(call: MethodCall, source: ts.SourceFile): UnitDoc {
    const receiver = call.expression.expression;

    if (!isAddEntryCall(receiver)) {
        return unitDoc({ node: statementOf(call), source });
    }

    return docOf(commentsAt(receiver.end, source));
}

/** A plain string or `null` as it is, and anything else as `null` with a note. */
function plainString(entry: ts.ObjectLiteralExpression, key: string, reading: Reading): string | null {
    const value = optionValue(entry, key);

    if (value === undefined || value.kind === ts.SyntaxKind.NullKeyword) {
        return null;
    }

    if (ts.isStringLiteralLike(value)) {
        return value.text;
    }

    reading.unresolved('privileges', value);

    return null;
}

/** `Shopware.Service('privileges').getPrivileges('media.viewer')`, which grants what that role grants. */
function referencedRole(element: ts.Expression): string | null {
    if (!isMethodCall(element) || element.expression.name.text !== 'getPrivileges') {
        return null;
    }

    const [role] = element.arguments;

    return role !== undefined && ts.isStringLiteralLike(role) ? role.text : null;
}

function itemOf(element: ts.Expression): Pick<RoleItem, 'name' | 'grantsOf'> | null {
    if (ts.isStringLiteralLike(element)) {
        return { name: element.text, grantsOf: null };
    }

    const role = referencedRole(element);

    return role === null ? null : { name: `getPrivileges(${role})`, grantsOf: role };
}

/** The items of a list of the role, in source order and once each. A list the role leaves out is empty. */
function roleItems(role: ts.ObjectLiteralExpression, list: string, source: ts.SourceFile, reading: Reading): RoleItem[] {
    const value = optionValue(role, list);

    if (value === undefined) {
        return [];
    }

    if (!ts.isArrayLiteralExpression(value)) {
        reading.unresolved('privileges', value);

        return [];
    }

    const items = new Map<string, RoleItem>();

    value.elements.forEach((element) => {
        const item = itemOf(element);

        if (item === null) {
            reading.unresolved('privileges', element);

            return;
        }

        const { markers } = docOf(commentsAt(element.getFullStart(), source));

        items.set(item.name, { ...item, markers: [...(items.get(item.name)?.markers ?? []), ...markers] });
    });

    return [...items.values()];
}

/** What a role selects and grants, empty with a note when the role is no object literal. */
function roleLists(
    property: ts.ObjectLiteralElementLike,
    source: ts.SourceFile,
    reading: Reading,
): Pick<Member<'privilege'>, 'dependencies' | 'privileges'> {
    const role = ts.isPropertyAssignment(property) ? property.initializer : property;

    if (!ts.isObjectLiteralExpression(role)) {
        reading.unresolved('privileges', role);

        return { dependencies: [], privileges: [] };
    }

    return {
        dependencies: roleItems(role, 'dependencies', source, reading),
        privileges: roleItems(role, 'privileges', source, reading),
    };
}

/** One privilege per role of the entry. The comment above the entry speaks for each of them. */
function privilegesOf({ name: key, states, call, entry, source }: PrivilegeEntry, reading: Reading): Member<'privilege'>[] {
    const roles = optionValue(entry, 'roles');

    if (roles === undefined || !ts.isObjectLiteralExpression(roles)) {
        reading.unresolved('privileges', roles ?? entry);

        return [];
    }

    const doc = entryDoc(call, source);
    const category = plainString(entry, 'category', reading);
    const parent = plainString(entry, 'parent', reading);

    return roles.properties.flatMap((property): Member<'privilege'>[] => {
        const role = ts.isSpreadAssignment(property) ? null : memberName(property);

        if (role === null) {
            reading.unresolved('privileges', property);

            return [];
        }

        const common = reading.common(`${key}.${role}`, property);

        return [
            {
                kind: 'privilege',
                ...common,
                isPrivate: doc.isPrivate || common.isPrivate,
                markers: [...doc.markers, ...common.markers],
                states,
                category,
                parent,
                ...roleLists(property, source, reading),
            },
        ];
    });
}

/**
 * @private
 *
 * The privileges of the tree.
 */
export function readPrivileges(tree: SourceTree, declarations: Declarations, flags: FlagContext): RegisteredMembers[] {
    const entries = findRegistrations(
        {
            mention: new RegExp(`\\b${ADD_ENTRY}\\s*\\(`),
            isCall: isAddEntryCall,
            read: (call, source) => {
                const [entry] = call.arguments;

                if (entry === undefined || !ts.isObjectLiteralExpression(entry)) {
                    return undefined;
                }

                const key = optionValue(entry, 'key');

                return key !== undefined && ts.isStringLiteralLike(key)
                    ? { name: key.text, call, entry, source }
                    : undefined;
            },
            // The service passes on every entry of `addPrivilegeMappingEntries`, which apps send at runtime.
            forwardingFiles: ['src/app/service/privileges.service.ts'],
            needs: 'a privilege entry needs an object literal with a literal key',
        },
        tree,
        declarations,
        flags,
    );

    return membersByFile('privilege', entries, privilegesOf);
}
