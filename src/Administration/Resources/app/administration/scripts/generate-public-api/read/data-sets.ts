/**
 * @sw-package framework
 *
 * Reads the data sets a component publishes for apps: every `publishData({ id: '...' })` call in its script,
 * whichever method holds it. An id that is no plain string gets its value at runtime and becomes a note. An extend
 * child runs the code of its parent, so it publishes the data sets of the parent too.
 */
import { parse as parseSfc } from '@vue/compiler-sfc';
import ts from 'typescript';
import { byCodePoint } from '../helpers/code-point-order';
import { existingIn, mergeStates } from '../model/flag-states';
import { isKind } from '../model/members';
import type { Member, UnitMembers } from '../model/members';
import type { ComponentUnit, Registration } from '../model/model';
import type { SourceTree } from '../source/source-tree';
import { distinctMarkers, Reading } from './member-reading';
import { collect, lineOf, memberName, statementOf } from './script-nodes';

const PUBLISH = 'publishData';

const METHODS = 'methods';

// Only saves parsing the scripts that publish nothing. The syntax tree decides what counts as a call.
const PUBLISH_CALL = new RegExp(`\\b${PUBLISH}\\s*\\(`);

/** A script of a component, with its lines numbered as in `file`. */
interface Script {
    file: string;
    text: string;
    firstLine: number;
}

/** The scripts of a `.vue` file keep their line numbers when the lines above them stay as empty lines. */
function scriptsOf(file: string, tree: SourceTree): Script[] {
    if (!file.endsWith('.vue')) {
        return [{ file, text: tree.read(file), firstLine: 1 }];
    }

    const { script, scriptSetup } = parseSfc(tree.read(file), { filename: file }).descriptor;

    return [
        script,
        scriptSetup,
    ].flatMap((block) =>
        block === null
            ? []
            : [
                  {
                      file,
                      text: `${'\n'.repeat(block.loc.start.line - 1)}${block.content}`,
                      firstLine: block.loc.start.line,
                  },
              ],
    );
}

function isPublishCall(node: ts.Node): node is ts.CallExpression {
    if (!ts.isCallExpression(node)) {
        return false;
    }

    const { expression } = node;
    const name = ts.isPropertyAccessExpression(expression) ? expression.name : expression;

    return ts.isIdentifier(name) && name.text === PUBLISH;
}

/** An entry of an object literal that holds a function: `name() {}` or `name: () => {}`. */
function isFunctionEntry(node: ts.Node): node is ts.MethodDeclaration | ts.PropertyAssignment {
    const holdsFunction =
        ts.isMethodDeclaration(node) ||
        (ts.isPropertyAssignment(node) &&
            (ts.isFunctionExpression(node.initializer) || ts.isArrowFunction(node.initializer)));

    return holdsFunction && ts.isObjectLiteralExpression(node.parent);
}

function isMethod(entry: ts.MethodDeclaration | ts.PropertyAssignment): boolean {
    const holder = entry.parent.parent;

    return ts.isPropertyAssignment(holder) && memberName(holder) === METHODS;
}

/** The entry of `methods` whose body holds the node, `null` when the closest function entry around it is another one. */
function methodAround(node: ts.Node): string | null {
    const entry = ts.findAncestor(node.parent, isFunctionEntry);

    return entry !== undefined && isMethod(entry) ? memberName(entry) : null;
}

function option(options: ts.ObjectLiteralExpression, name: string): ts.Expression | undefined {
    const property = options.properties.find((candidate) => memberName(candidate) === name);

    return property !== undefined && ts.isPropertyAssignment(property) ? property.initializer : undefined;
}

/** A plain string as its value, anything else as the source writes it. */
function pathText(path: ts.Expression | undefined, reading: Reading): string | null {
    if (path === undefined) {
        return null;
    }

    return ts.isStringLiteralLike(path) ? path.text : reading.text(path);
}

/**
 * The comment above the statement of the call carries the markers of the data set, as the comment above a method
 * does for the method. It cannot make the data set private: an extension reads it by its id from every component.
 */
function readCall(call: ts.CallExpression, reading: Reading): Member<'dataset'>[] {
    const [argument] = call.arguments;
    const options = argument !== undefined && ts.isObjectLiteralExpression(argument) ? argument : undefined;
    const id = options && option(options, 'id');

    if (options === undefined || id === undefined) {
        reading.unresolved('data-sets', call);

        return [];
    }

    if (!ts.isStringLiteralLike(id)) {
        reading.notes.push(`dynamic-data-set ${reading.text(id)}`);

        return [];
    }

    const method = methodAround(call);

    return [
        {
            kind: 'dataset',
            ...reading.common(id.text, statementOf(call)),
            isPrivate: false,
            path: pathText(option(options, 'path'), reading),
            inMethods: method === null ? null : [method],
            at: lineOf(call, reading.source),
        },
    ];
}

function readScript({ file, text }: Script): { members: Member<'dataset'>[]; notes: string[] } {
    if (!PUBLISH_CALL.test(text)) {
        return { members: [], notes: [] };
    }

    const reading = new Reading(ts.createSourceFile(file, text, ts.ScriptTarget.Latest, true));
    const members = collect(reading.source, isPublishCall).flatMap((call) => readCall(call, reading));

    return { members, notes: reading.notes };
}

function placeKey({ name, path }: Member<'dataset'>): string {
    return JSON.stringify([name, path]);
}

function inMethodsOf(calls: Member<'dataset'>[]): string[] | null {
    return calls.some(({ inMethods }) => inMethods === null)
        ? null
        : [...new Set(calls.flatMap(({ inMethods }) => inMethods ?? []))].sort(byCodePoint);
}

/** One data set per id and path. The comment above any of its calls can carry a marker. */
function mergeCalls(calls: Member<'dataset'>[]): Member<'dataset'>[] {
    return mergeStates(calls, placeKey).map((dataSet) => {
        const same = calls.filter((call) => placeKey(call) === placeKey(dataSet));

        return {
            ...dataSet,
            markers: distinctMarkers(same.flatMap(({ markers }) => markers)),
            inMethods: inMethodsOf(same),
        };
    });
}

/**
 * @private
 *
 * The data sets the scripts of the component publish, each id once per path. A finding about a data set that is
 * gone points to the start of the script, because the call that published it has no line any more.
 */
export function readDataSets({ sfc, source }: Registration, tree: SourceTree): UnitMembers {
    const scripts = scriptsOf(sfc ?? source, tree);
    const readings = scripts.map(readScript);
    const [first] = scripts;

    return {
        members: mergeCalls(readings.flatMap(({ members }) => members)),
        notes: [...new Set(readings.flatMap(({ notes }) => notes))].sort(byCodePoint),
        sections: first === undefined ? {} : { dataset: { file: first.file, line: first.firstLine } },
    };
}

/**
 * @private
 *
 * The components with the data sets they inherit along their extend chain. A child publishes those of its parent,
 * unless it replaces every method that publishes one without calling it with `$super`. Its own markers and those of
 * the parent both count.
 */
export function withInheritedDataSets(units: ComponentUnit[]): ComponentUnit[] {
    const byName = new Map(units.map((unit) => [unit.name, unit]));
    const dataSetsOf = (unit: ComponentUnit, seen: ReadonlySet<string>): Member<'dataset'>[] => {
        const own = unit.members.filter(isKind('dataset'));
        const parent = unit.extends === null ? undefined : byName.get(unit.extends);
        const inherited =
            parent === undefined || seen.has(parent.name) ? [] : dataSetsOf(parent, new Set([...seen, parent.name]));

        if (inherited.length === 0) {
            return own;
        }

        const replaced = new Set(
            unit.members
                .filter(isKind('method'))
                .filter(({ callsSuper }) => !callsSuper)
                .map(({ name }) => name),
        );
        const kept = inherited.filter(
            ({ inMethods }) => inMethods === null || inMethods.some((method) => !replaced.has(method)),
        );

        return mergeCalls([
            ...own,
            ...existingIn(unit.states, kept),
        ]);
    };

    return units.map((unit) => ({
        ...unit,
        members: [
            ...unit.members.filter((member) => member.kind !== 'dataset'),
            ...dataSetsOf(unit, new Set([unit.name])),
        ],
    }));
}
