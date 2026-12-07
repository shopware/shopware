/**
 * @sw-package framework
 *
 * The findings the page shows, and the ways the view slices them.
 */
import type { DetailedFinding } from '../../break-check/comparison';
import type { FindingGroup } from '../../break-check/finding';
import type { CodeBlock } from '../../break-check/finding-code';
import type { SourceLine } from '../../model/source-line';

/** @private */
export type Finding = DetailedFinding;

/** @private */
export type { CodeBlock, FindingGroup };

/** @private */
export const GROUP_ORDER: readonly FindingGroup[] = [
    'Break',
    'Addition',
    'Allowed',
    'Info',
    'Private',
];

/** @private */
export interface Unit {
    /** `component:sw-card` */
    id: string;
    kind: string;
    name: string;
}

/** @private */
export interface Part {
    kind: string;
    name: string;
}

function partOf(segment: string): Part {
    const colon = segment.indexOf(':');

    return { kind: segment.slice(0, colon), name: segment.slice(colon + 1) };
}

/** @private */
export function unitOf(finding: Finding): Unit {
    const id = finding.element.split('/')[0];

    return { id, ...partOf(id) };
}

/**
 * @private
 *
 * The parts of the element below its unit, for example the block and the scope variable.
 */
export function membersOf(finding: Finding): Part[] {
    return finding.element.split('/').slice(1).map(partOf);
}

/**
 * @private
 *
 * A line with the name of its file only, for example `sw-card.html.twig:28`.
 */
export function shortLine({ file, line }: SourceLine): string {
    return `${file.slice(file.lastIndexOf('/') + 1)}:${line}`;
}

/**
 * @private
 *
 * `null` when the finding holds with the major flags on and off, which is the common case.
 */
export function stateNote(finding: Finding): string | null {
    if (finding.states.length !== 1) {
        return null;
    }

    return finding.states[0] === 'major' ? 'only with the major flags on' : 'only with the major flags off';
}

/**
 * @private
 *
 * A text split into prose and code, as the fix without the name of its change pattern is split into prose and
 * its marker.
 */
export type FixText = Array<{ text: string; code: boolean }>;

/** `{# @bc-change ... #}` and `/** @bc-change ... *\/` hold the tag that a fix text may name on its own. */
function tagOf(marker: string): string {
    return marker.replace(/^(?:\{#|\/\*\*)\s*/, '').replace(/\s*(?:#\}|\*\/)$/, '');
}

/**
 * @private
 *
 * `marker` is the comment that the fix adds. The text names it as a whole or only by its tag, and a fix that
 * offers several markers has none.
 */
export function fixTextOf(fix: string, marker: string | undefined): FixText {
    const named = /^pattern "[^"]+"\. /.exec(fix);
    const rest = named === null ? fix : fix.slice(named[0].length);
    const text = rest.charAt(0).toUpperCase() + rest.slice(1);
    const shown = marker === undefined ? undefined : [marker, tagOf(marker)].find((form) => text.includes(form));

    if (shown === undefined) {
        return [{ text, code: false }];
    }

    const at = text.indexOf(shown);

    return [
        { text: text.slice(0, at), code: false },
        { text: shown, code: true },
        { text: text.slice(at + shown.length), code: false },
    ].filter((piece) => piece.text !== '');
}

/**
 * @private
 *
 * The names of the code that the texts of a finding mention: those in its element, the units it also affects and
 * the name it may have been renamed to.
 */
export function namesOf(finding: Finding): string[] {
    return [
        ...finding.element.split('/').flatMap((segment) => partOf(segment).name.split(/[@>]/)),
        ...(finding.alsoAffects ?? []),
        ...(finding.possibleRename === undefined ? [] : [finding.possibleRename]),
    ].filter((name) => name !== '');
}

/**
 * What reads as code in a text besides the names of the finding: Twig and comment syntax, tags, names with an
 * underscore, a hyphen or a capital inside, and versions.
 */
const CODE_FORMS = [
    /\{%[^%]*%\}/,
    /\{#[^#]*#\}/,
    /\{\{[^}]*\}\}/,
    /\/\*\*[^*]*\*\//,
    /@[a-z][\w-]*/,
    /[A-Za-z$][\w$]*_[\w$]*/,
    /[a-z$][a-z0-9$]*[A-Z][\w$]*/,
    /[a-z][a-z0-9]*(?:-[a-z0-9]+)+/,
    /v\d+(?:\.\d+)+/,
].map(({ source }) => source);

/**
 * @private
 *
 * A text split into prose and the code it names, as Markdown sets a name between backticks.
 */
export function codePieces(text: string, names: readonly string[]): FixText {
    const named = [...new Set(names)]
        .sort((one, other) => other.length - one.length)
        .map((name) => name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
    const code = new RegExp(`(?<![\\w$])(?:${[...named, ...CODE_FORMS].join('|')})(?![\\w$])`, 'g');
    const pieces: FixText = [];
    let reached = 0;

    for (const { 0: match, index } of text.matchAll(code)) {
        pieces.push({ text: text.slice(reached, index), code: false }, { text: match, code: true });
        reached = index + match.length;
    }

    pieces.push({ text: text.slice(reached), code: false });

    return pieces.filter((piece) => piece.text !== '');
}

/** @private */
export function groupBy<Key>(findings: readonly Finding[], key: (finding: Finding) => Key): Map<Key, Finding[]> {
    const groups = new Map<Key, Finding[]>();

    findings.forEach((finding) => {
        const members = groups.get(key(finding));

        if (members === undefined) {
            groups.set(key(finding), [finding]);
        } else {
            members.push(finding);
        }
    });

    return groups;
}

/** @private */
export function plural(count: number, word: string, many = `${word}s`): string {
    return `${count.toLocaleString('en')} ${count === 1 ? word : many}`;
}

/** @private */
export function matches(finding: Finding, query: string): boolean {
    const text = [
        finding.group,
        finding.rule,
        finding.element,
        finding.explanation,
        finding.fix ?? '',
        finding.at ?? '',
        ...(finding.alsoAffects ?? []),
    ]
        .join(' ')
        .toLowerCase();

    return query
        .toLowerCase()
        .split(/\s+/)
        .filter((word) => word !== '')
        .every((word) => text.includes(word));
}
