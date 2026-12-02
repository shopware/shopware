/**
 * @sw-package framework
 *
 * The generator reads position identifiers from the parsed template of every registered component, and data sets
 * from the syntax tree of its script. This spec searches the text of every source file of the Administration with
 * one pattern each, as the two lists did that the snapshot replaced. An id in a file that no registered component
 * reaches, or in a construct a reader skips, shows up here instead of as a line that is missing in the snapshot.
 */
import { isTemplateSourceFile } from '../../../public-api-source-files';
import { byCodePoint } from '../../helpers/code-point-order';
import type { Model } from '../../model/model';
import { ADMINISTRATION_ROOT, currentMajorFlags } from '../../source/checkout';
import { readSourceTree } from '../../source/source-tree';
import type { SourceTree } from '../../source/source-tree';
import { buildModel } from '../build-model';

const POSITION_ATTRIBUTE = /(:|v-bind:)?(?:position-identifier|positionIdentifier)="([^"]*)"/g;
const PUBLISHED_ID = /\bpublishData\(\s*\{[^}]*?\bid\s*:\s*(['"`])([^'"`$]+)\1/g;
const QUOTED = /^(['`])([^'`$]*)\1$/;
const NO_VALUE = ['', 'null', 'undefined'];
const DYNAMIC = 'dynamic-position-identifier ';

/** A bound attribute that holds anything but a plain string gets its value at runtime, which the snapshot notes. */
function positionOf([, bound, value]: RegExpMatchArray): string[] {
    const expression = value.replace(/\s+/g, ' ').trim();
    const literal = bound === undefined ? expression : QUOTED.exec(expression)?.[2];

    if (NO_VALUE.includes(literal ?? expression)) {
        return [];
    }

    return [literal ?? `${DYNAMIC}${expression}`];
}

function inText(tree: SourceTree, files: readonly string[], pattern: RegExp, read: (match: RegExpMatchArray) => string[]) {
    return files.flatMap((file) => [...tree.read(file).matchAll(pattern)].flatMap(read));
}

function namesOf(model: Model, kind: 'position' | 'dataset'): string[] {
    return model.components
        .flatMap(({ members }) => members.filter((member) => member.kind === kind))
        .map(({ name }) => name);
}

function difference(inSources: string[], inSnapshot: string[]): string[] {
    const sources = new Set(inSources);
    const snapshot = new Set(inSnapshot);

    return [
        ...[...sources].filter((id) => !snapshot.has(id)).map((id) => `${id} is in the sources, not in the snapshot`),
        ...[...snapshot].filter((id) => !sources.has(id)).map((id) => `${id} is in the snapshot, not in the sources`),
    ].sort(byCodePoint);
}

describe('scripts/generate-public-api/read Extension SDK ids against the text of the sources', () => {
    const tree = readSourceTree(ADMINISTRATION_ROOT);
    const model = buildModel(tree, { majorFlags: currentMajorFlags() });

    it('lists every position identifier that a template of the Administration holds', () => {
        const inSources = inText(tree, tree.files.filter(isTemplateSourceFile), POSITION_ATTRIBUTE, positionOf);
        const noted = model.components.flatMap(({ notes }) => notes).filter((note) => note.startsWith(DYNAMIC));

        expect(inSources.length).toBeGreaterThan(0);
        expect(
            difference(inSources, [
                ...namesOf(model, 'position'),
                ...noted,
            ]),
        ).toEqual([]);
    });

    it('lists every data set that a script of the Administration publishes with a plain id', () => {
        const inSources = inText(tree, tree.files, PUBLISHED_ID, ([, , id]) => [id]);

        expect(inSources.length).toBeGreaterThan(0);
        expect(difference(inSources, namesOf(model, 'dataset'))).toEqual([]);
    });
});
