/**
 * @sw-package framework
 *
 * Builds one unit per snippet folder that the server loads: the keys of its English snippets with their
 * signatures, and the markers that its `deprecated.json` gives them.
 */
import ts from 'typescript';
import { parseMarkers } from '../../../../eslint-rules/deprecation-rules/utils/api-markers';
import type { Marker } from '../../../../eslint-rules/deprecation-rules/utils/api-markers';
import { ENGLISH_SNIPPET_FILES, SNIPPET_MARKER_FILE, snippetFolderOf } from '../../../public-api-source-files';
import { byCodePoint } from '../../helpers/code-point-order';
import { BOTH_STATES } from '../../model/flag-states';
import type { Member } from '../../model/members';
import type { SnippetUnit } from '../../model/model';
import type { SourceTree } from '../../source/source-tree';
import { markersIn } from '../member-reading';
import { snippetSignature } from './snippet-signature';
import type { SnippetSignature } from './snippet-signature';

function fileName(file: string): string {
    return file.slice(file.lastIndexOf('/') + 1);
}

/** One value of a snippet file with the line of its key. */
interface Entry {
    key: string;
    value: ts.Expression;
    line: number;
}

function parseJson(file: string, text: string): ts.JsonSourceFile {
    try {
        JSON.parse(text);
    } catch (error) {
        throw new Error(`${file} is no valid JSON, so the server skips it: ${(error as Error).message}`);
    }

    return ts.parseJsonText(file, text);
}

/** Every value that is no object, by its key flattened with dots. */
function entriesOf(file: string, text: string): Entry[] {
    const source = parseJson(file, text);
    const lineOf = (node: ts.Node): number => source.getLineAndCharacterOfPosition(node.getStart(source)).line + 1;
    const flatten = (object: ts.ObjectLiteralExpression, prefix: string): Entry[] =>
        object.properties.filter(ts.isPropertyAssignment).flatMap((property) => {
            const key = `${prefix}${(property.name as ts.StringLiteral).text}`;
            const value = property.initializer;

            return ts.isObjectLiteralExpression(value)
                ? flatten(value, `${key}.`)
                : [{ key, value, line: lineOf(property) }];
        });
    const [statement] = source.statements;

    return statement !== undefined && ts.isObjectLiteralExpression(statement.expression)
        ? flatten(statement.expression, '')
        : [];
}

/** The details of a key, or a note when its value is no text the Administration can show. */
function detailsOf({ key, value }: Entry): Pick<Member<'snippet'>, 'placeholders' | 'forms' | 'list'> | string {
    const texts = ts.isArrayLiteralExpression(value) ? [...value.elements] : [value];

    if (!texts.every(ts.isStringLiteral)) {
        return `no-text ${key}`;
    }

    const results = texts.map(({ text }) => snippetSignature(text));
    const signatures = results.filter((result): result is SnippetSignature => !('error' in result));
    const failed = results.find((result) => 'error' in result);

    if (failed !== undefined && 'error' in failed) {
        return `invalid-text ${key} ${failed.error}`;
    }

    return {
        placeholders: [...new Set(signatures.flatMap((signature) => signature.placeholders))].sort(byCodePoint),
        forms: Math.max(1, ...signatures.map((signature) => signature.forms)),
        list: ts.isArrayLiteralExpression(value),
    };
}

/** The markers of the keys of a folder, from the files `deprecated.json` in it. */
function markersOf(files: string[], tree: SourceTree): Map<string, Marker[]> {
    const markers = new Map<string, Marker[]>();

    files.forEach((file) => {
        const entries = JSON.parse(tree.read(file)) as unknown;

        if (typeof entries !== 'object' || entries === null || Array.isArray(entries)) {
            throw new Error(`${file} has to be an object of snippet keys and their markers.`);
        }

        Object.entries(entries).forEach(([key, comment]) => {
            const text = typeof comment === 'string' ? comment : '';
            const matches = parseMarkers(text);
            const errors = matches.flatMap((match) => ('errors' in match ? match.errors : []));

            if (errors.length > 0 || matches.length === 0) {
                throw new Error(
                    `${file} gives ${key} no valid marker: ${errors.join(' ') || 'write it as "@deprecated tag:vX.Y.Z - ...".'}`,
                );
            }

            markers.set(key, [
                ...(markers.get(key) ?? []),
                ...markersIn(text),
            ]);
        });
    });

    return markers;
}

/** `src/module/sw-order/snippet` is named `sw-order`, `src/app/snippet` is named `app`. */
function unitName(folder: string): string {
    return folder.split('/').at(-2) ?? folder;
}

function snippetUnit(folder: string, files: string[], tree: SourceTree): SnippetUnit {
    const sources = ENGLISH_SNIPPET_FILES.flatMap((name) =>
        files.filter((file) => fileName(file) === name).sort(byCodePoint),
    );
    const markers = markersOf(
        files.filter((file) => fileName(file) === SNIPPET_MARKER_FILE),
        tree,
    );
    const notes: string[] = [];
    const members = new Map<string, Member<'snippet'>>();

    sources.forEach((file) =>
        entriesOf(file, tree.read(file)).forEach((entry) => {
            const details = detailsOf(entry);

            if (typeof details === 'string') {
                notes.push(details);

                return;
            }

            members.set(entry.key, {
                kind: 'snippet',
                name: entry.key,
                at: { file, line: entry.line },
                markers: [],
                isPrivate: false,
                states: BOTH_STATES,
                ...details,
            });
        }),
    );

    markers.forEach((keyMarkers, key) => {
        const member = members.get(key);

        if (member === undefined) {
            throw new Error(`${folder}/${SNIPPET_MARKER_FILE} marks the key ${key}, which the folder does not define.`);
        }

        members.set(key, { ...member, markers: keyMarkers });
    });

    return {
        name: unitName(folder),
        folder,
        sources,
        file: folder.replace(/^src\//, ''),
        visibility: 'public',
        states: BOTH_STATES,
        members: [...members.values()],
        notes,
        sections: sources.length === 0 ? {} : { snippet: { file: sources[0], line: 1 } },
    };
}

function signatureText({ placeholders, forms, list }: Member<'snippet'>): string {
    return JSON.stringify({ placeholders, forms, list });
}

/**
 * The server merges all folders into one set of keys, in an order no snippet file decides. A key that two folders
 * define with different signatures has whichever signature wins there.
 */
function assertOneSignaturePerKey(units: SnippetUnit[]): void {
    const firsts = new Map<string, { folder: string; signature: string }>();

    units.forEach(({ folder, members }) =>
        members.forEach((member) => {
            if (member.kind !== 'snippet') {
                return;
            }

            const first = firsts.get(member.name);
            const signature = signatureText(member);

            if (first === undefined) {
                firsts.set(member.name, { folder, signature });
            } else if (first.signature !== signature) {
                throw new Error(
                    `The snippet key ${member.name} has different placeholders or plural forms in ${first.folder} and in ${folder}.`,
                );
            }
        }),
    );
}

function assertUniqueNames(units: SnippetUnit[]): void {
    const folders = new Map<string, string>();

    units.forEach(({ name, folder }) => {
        const first = folders.get(name);

        if (first !== undefined) {
            throw new Error(`The snippet folders ${first} and ${folder} would both be named ${name}.`);
        }

        folders.set(name, folder);
    });
}

/**
 * @private
 *
 * The snippet folders of the tree, sorted by name.
 */
export function snippetUnits(tree: SourceTree): SnippetUnit[] {
    const filesByFolder = new Map<string, string[]>();

    tree.files.forEach((file) => {
        const folder = snippetFolderOf(file);

        if (folder !== null) {
            filesByFolder.set(folder, [...(filesByFolder.get(folder) ?? []), file]);
        }
    });

    const units = [...filesByFolder]
        .map(([folder, files]) => snippetUnit(folder, files, tree))
        .sort((a, b) => byCodePoint(a.name, b.name));

    assertUniqueNames(units);
    assertOneSignaturePerKey(units);

    return units;
}
