/**
 * @sw-package framework
 *
 * The code a view shows for one finding, cut out of the sources of the base and the head commit: the lines that
 * changed, and the code as the fix leaves it.
 */
import { sourceLineOf } from './finding';
import type { ExplainedFinding } from './finding';
import type { SourceLine } from '../model/source-line';
import type { SourceTree } from '../source/source-tree';

/**
 * @private
 *
 * One line of a block of code. `-` is only in the base commit and `+` only in the head commit. `…` stands for
 * lines between two changes that the block leaves out. `before` and `after` are the numbers of the line in the
 * two commits.
 */
export interface CodeLine {
    type: ' ' | '-' | '+' | '…';
    before?: number;
    after?: number;
    text: string;
}

/** @private */
export interface CodeBlock {
    file: string;
    lines: CodeLine[];
}

/** Lines around a change that did not change. */
const CONTEXT = 2;
/** A change with more lines is cut down to the lines around the one the finding is about. */
const LONGEST_CHANGE = 16;
/** The lines above the line of an element that belong to it, as its comment does. */
const ABOVE = 3;
/** The lines below the line of an element that belong to its declaration, as the options of a prop do. */
const BELOW = 6;
/** A finding whose own lines did not change shows at most this many changes that name its element. */
const MOST_CHANGES = 2;
/** A change that names the element belongs to it when it is no further from its line than this. */
const NEARBY = 150;
/** Two files with more lines between their common start and end are not compared line by line. */
const LARGEST_TABLE = 6_000_000;

const LEFT_OUT: CodeLine = { type: '…', text: '' };

type Step = ' ' | '-' | '+';

function linesOf(tree: SourceTree, file: string): string[] {
    return tree.has(file) ? tree.read(file).split(/\r?\n/) : [];
}

/** `shared(row, column)` is the longest run of lines that `base` from `row` on and `head` from `column` on share. */
function sharedRuns(base: readonly string[], head: readonly string[]): (row: number, column: number) => number {
    const width = head.length + 1;
    const table = new Uint32Array((base.length + 1) * width);
    const shared = (row: number, column: number): number => table[row * width + column];

    for (let row = base.length - 1; row >= 0; row -= 1) {
        for (let column = head.length - 1; column >= 0; column -= 1) {
            table[row * width + column] =
                base[row] === head[column]
                    ? shared(row + 1, column + 1) + 1
                    : Math.max(shared(row + 1, column), shared(row, column + 1));
        }
    }

    return shared;
}

/**
 * The steps from `base` to `head` that keep the longest run of lines both share. Two texts that are too long
 * for the table of that run are taken apart as a whole.
 */
function stepsBetween(base: readonly string[], head: readonly string[]): Step[] {
    if (base.length * head.length > LARGEST_TABLE) {
        return [...base.map((): Step => '-'), ...head.map((): Step => '+')];
    }

    const shared = sharedRuns(base, head);
    const steps: Step[] = [];
    let row = 0;
    let column = 0;
    const takeFromBase = (): boolean =>
        row < base.length && (column === head.length || shared(row + 1, column) >= shared(row, column + 1));

    while (row < base.length || column < head.length) {
        if (row < base.length && column < head.length && base[row] === head[column]) {
            steps.push(' ');
            row += 1;
            column += 1;
        } else if (takeFromBase()) {
            steps.push('-');
            row += 1;
        } else {
            steps.push('+');
            column += 1;
        }
    }

    return steps;
}

/** The lines of both texts in the order of a diff, each with its number in the text it is from. */
function compared(base: readonly string[], head: readonly string[]): CodeLine[] {
    let start = 0;

    while (start < base.length && start < head.length && base[start] === head[start]) {
        start += 1;
    }

    let end = 0;

    while (end < base.length - start && end < head.length - start && base.at(-1 - end) === head.at(-1 - end)) {
        end += 1;
    }

    const kept = (count: number): Step[] => Array.from({ length: count }, (): Step => ' ');
    const steps = [
        ...kept(start),
        ...stepsBetween(base.slice(start, base.length - end), head.slice(start, head.length - end)),
        ...kept(end),
    ];
    let before = 0;
    let after = 0;

    return steps.map((type): CodeLine => {
        before += type === '+' ? 0 : 1;
        after += type === '-' ? 0 : 1;

        if (type === '+') {
            return { type, after, text: head[after - 1] };
        }

        return type === '-' ? { type, before, text: base[before - 1] } : { type, before, after, text: base[before - 1] };
    });
}

/** A run of changed lines by the indexes of its first and last line. */
interface Run {
    first: number;
    last: number;
}

/** A run with the index of the line in it that the finding is about. */
interface Change extends Run {
    pivot: number;
}

function runsOf(lines: readonly CodeLine[]): Run[] {
    const runs: Run[] = [];

    lines.forEach((line, index) => {
        const open = index > 0 && lines[index - 1].type !== ' ' ? runs.at(-1) : undefined;

        if (line.type === ' ') {
            return;
        }

        if (open === undefined) {
            runs.push({ first: index, last: index });
        } else {
            open.last = index;
        }
    });

    return runs;
}

function mentions(name: string): (line: CodeLine) => boolean {
    const pattern = new RegExp(`(?<![\\w$])${name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(?![\\w$])`);

    return ({ text }) => pattern.test(text);
}

/** The name of the element itself, the last part of its id: `itemIndex` of `block:sw_card/scope:itemIndex`. */
function ownName({ element }: ExplainedFinding): string {
    const part = element.slice(element.lastIndexOf('/') + 1);

    return part.slice(part.indexOf(':') + 1);
}

/** The changes in the lines of the element, `own`, and in the few lines around them that belong to it. */
function changesOfElement(lines: readonly CodeLine[], own: readonly number[]): Change[] {
    return runsOf(lines).flatMap((run) => {
        const line = own.find((index) => run.first <= index + BELOW && run.last >= index - ABOVE);

        return line === undefined ? [] : [{ ...run, pivot: Math.min(Math.max(line, run.first), run.last) }];
    });
}

/** The closest changes that name the element, as a template variable goes away in the line of its slot. */
function changesNaming(finding: ExplainedFinding, lines: readonly CodeLine[], own: readonly number[]): Change[] {
    if (own.length === 0) {
        return [];
    }

    const names = mentions(ownName(finding));
    const distance = ({ first, last }: Run): number => Math.max(first - own[0], own[0] - last);

    return runsOf(lines)
        .flatMap((run) => {
            const offset = lines.slice(run.first, run.last + 1).findIndex(names);

            return offset === -1 || distance(run) > NEARBY ? [] : [{ ...run, pivot: run.first + offset }];
        })
        .sort((one, other) => distance(one) - distance(other))
        .slice(0, MOST_CHANGES);
}

/**
 * The changes that the finding is about: those of its element, or the closest ones that name it when the lines of
 * the element read the same in both commits, as a template variable goes away in the line of its slot and not in
 * the line of the block. Any other change of the file says nothing about the finding.
 */
function changesAbout(finding: ExplainedFinding, lines: readonly CodeLine[], own: readonly number[]): Change[] {
    const ofElement = changesOfElement(lines, own);

    return ofElement.length > 0 ? ofElement : changesNaming(finding, lines, own);
}

/** Lines of the file that the block shows, with whether the lines right before or after them are left out. */
interface Shown {
    from: number;
    to: number;
    isCutBefore: boolean;
    isCutAfter: boolean;
}

/**
 * The change with the lines around it. A long change is cut down to the lines around the one the finding is
 * about, and an end that is cut has no lines around it.
 */
function shown({ first, last, pivot }: Change, lines: readonly CodeLine[]): Shown {
    const isLong = last - first >= LONGEST_CHANGE;
    const from = isLong ? Math.max(first, pivot - LONGEST_CHANGE / 2) : first;
    const to = isLong ? Math.min(last, pivot + LONGEST_CHANGE / 2) : last;

    return {
        from: from === first ? Math.max(0, from - CONTEXT) : from,
        to: to === last ? Math.min(lines.length - 1, to + CONTEXT) : to,
        isCutBefore: from !== first,
        isCutAfter: to !== last,
    };
}

function isBlank({ type, text }: CodeLine): boolean {
    return type === ' ' && text.trim() === '';
}

/**
 * One block of the shown lines in the order of the file, with a `…` wherever lines are left out between them or
 * inside a change that is cut. An empty line at either end of the block says nothing, so it goes.
 */
function blockOf(shownLines: readonly Shown[], lines: readonly CodeLine[]): CodeLine[] {
    const block: CodeLine[] = [];
    const leaveOut = (): void => {
        if (block.at(-1) !== LEFT_OUT) {
            block.push(LEFT_OUT);
        }
    };
    let reached = -1;

    [...shownLines]
        .sort((one, other) => one.from - other.from)
        .forEach(({ from, to, isCutBefore, isCutAfter }) => {
            if (to <= reached) {
                return;
            }

            if (isCutBefore || (reached !== -1 && from > reached + 1)) {
                leaveOut();
            }

            block.push(...lines.slice(Math.max(from, reached + 1), to + 1));
            reached = to;

            if (isCutAfter) {
                leaveOut();
            }
        });

    const first = block.findIndex((line) => !isBlank(line));

    return block.slice(first, block.findLastIndex((line) => !isBlank(line)) + 1);
}

/** The lines of a file in both commits, and the indexes of the lines of the element. */
interface Comparison {
    lines: CodeLine[];
    own: number[];
}

function comparisonOf(finding: ExplainedFinding, file: string, base: SourceTree, head: SourceTree): Comparison {
    const { atBase, isGone } = finding.detail;
    const at = finding.at === undefined || isGone ? undefined : sourceLineOf(finding.at);
    const lines = compared(linesOf(base, file), linesOf(head, file));
    const own = lines.flatMap(({ before, after }, index) =>
        (before !== undefined && atBase?.file === file && before === atBase.line) ||
        (after !== undefined && at?.file === file && after === at.line)
            ? [index]
            : [],
    );

    return { lines, own };
}

/**
 * @private
 *
 * The lines that changed for the finding in the file of its element, with a few lines around them and with the
 * line of the element itself, so the reader sees where it is. `undefined` when no change of that file is about
 * the finding.
 */
export function changedCode(finding: ExplainedFinding, base: SourceTree, head: SourceTree): CodeBlock | undefined {
    const { atBase, isGone } = finding.detail;
    const file = atBase?.file ?? (finding.at === undefined || isGone ? undefined : sourceLineOf(finding.at).file);

    if (file === undefined) {
        return undefined;
    }

    const { lines, own } = comparisonOf(finding, file, base, head);
    const changes = changesAbout(finding, lines, own);

    if (changes.length === 0) {
        return undefined;
    }

    return {
        file,
        lines: blockOf(
            [
                ...changes.map((change) => shown(change, lines)),
                ...own.map((index) => ({ from: index, to: index, isCutBefore: false, isCutAfter: false })),
            ],
            lines,
        ),
    };
}

/** A line of the fix, by the index of the line of the comparison it comes from. */
interface FixLine {
    line: CodeLine;
    from: number;
}

/**
 * What the fix makes of a change: the lines of the head commit that replaced a line it brings back go, and the
 * line of the base commit comes back. A change that replaced as many lines as it removed pairs them up in order,
 * so a line beside the element that changed in the same run stays as it is.
 */
function fixedChange({ first, last }: Run, lines: readonly CodeLine[], isKept: (index: number) => boolean): FixLine[] {
    const indexes = Array.from({ length: last - first + 1 }, (_, offset) => first + offset);
    const removed = indexes.filter((index) => lines[index].type === '-');
    const added = indexes.filter((index) => lines[index].type === '+');
    const as =
        (type: CodeLine['type']) =>
        (index: number): FixLine => ({ line: { type, text: lines[index].text }, from: index });

    if (removed.length === added.length) {
        return removed.flatMap((index, pair) =>
            isKept(index) || isKept(added[pair]) ? [as('-')(added[pair]), as('+')(index)] : [as(' ')(added[pair])],
        );
    }

    return indexes.some(isKept) ? [...added.map(as('-')), ...removed.map(as('+'))] : added.map(as(' '));
}

/**
 * The index of the line of the element in the fix, which the comment goes above: the line it had at the base
 * commit when the fix brings it back, as for an element that is gone or moved, and otherwise its line at the head
 * commit. A line at the head commit that the fix replaces comes back as a line of the base commit after it.
 */
function elementInFix(
    fix: readonly FixLine[],
    lines: readonly CodeLine[],
    place: SourceLine,
    atBase: SourceLine | undefined,
    isKept: (index: number) => boolean,
): number {
    const atBaseIndex = atBase?.file === place.file ? lines.findIndex(({ before }) => before === atBase.line) : -1;
    const restored = fix.findIndex(({ line, from }) => line.type === '+' && from === atBaseIndex);
    const at = fix.findIndex(({ from }) =>
        place === atBase ? lines[from].before === place.line : lines[from].after === place.line,
    );

    if (restored !== -1 || fix[at]?.line.type !== '-') {
        return restored !== -1 ? restored : at;
    }

    return fix.findIndex(({ line, from }, index) => index > at && line.type === '+' && isKept(from));
}

/** The changes of the element and the closest changes that name it, each once. */
function changesToUndo(finding: ExplainedFinding, lines: readonly CodeLine[], own: readonly number[]): Change[] {
    const naming = changesNaming(finding, lines, own);

    return [
        ...changesOfElement(lines, own).filter(({ first }) => !naming.some((change) => change.first === first)),
        ...naming,
    ];
}

/** The file as the fix leaves it: the lines of the head commit, with the changes to undo undone. */
function fixedFile(lines: readonly CodeLine[], changes: readonly Change[], isKept: (index: number) => boolean): FixLine[] {
    const fix: FixLine[] = [];

    for (let index = 0; index < lines.length; index += 1) {
        const change = changes.find(({ first }) => first === index);

        if (change !== undefined) {
            fix.push(...fixedChange(change, lines, isKept));
            index = change.last;
        } else if (lines[index].type !== '-') {
            fix.push({ line: { type: ' ', text: lines[index].text }, from: index });
        }
    }

    return fix;
}

/** The lines of the fix with the comment above the line at `above`, in the indentation of that line. */
function withComment(fix: readonly FixLine[], above: number, comment: string): CodeLine[] {
    const indentation = /^\s*/.exec(fix[above].line.text)?.[0] ?? '';

    return [
        ...fix.slice(0, above).map(({ line }) => line),
        { type: '+', text: `${indentation}${comment}` },
        ...fix.slice(above).map(({ line }) => line),
    ];
}

/** The lines of a fix and the index of the comment in them. */
interface Fix {
    lines: CodeLine[];
    comment: number;
}

/**
 * The fix that undoes the changes of the element and the closest changes that name it, with the comment above the
 * element as it comes back.
 */
function undoingFix(
    finding: ExplainedFinding,
    place: SourceLine,
    { base, head }: { base: SourceTree; head: SourceTree },
    comment: string,
): Fix | undefined {
    const { lines, own } = comparisonOf(finding, place.file, base, head);
    const names = mentions(ownName(finding));
    const isKept = (index: number): boolean => own.includes(index) || (lines[index].type === '-' && names(lines[index]));
    const fix = fixedFile(lines, changesToUndo(finding, lines, own), isKept);
    const above = elementInFix(fix, lines, place, finding.detail.atBase, isKept);

    return above === -1 ? undefined : { lines: withComment(fix, above, comment), comment: above };
}

/** A Twig block of a file by the indexes of its first and last line, and the name of the block around it. */
interface TwigBlock {
    name: string;
    start: number;
    end: number;
    parent: string | undefined;
}

const BLOCK_TAG = /\{%-?\s*(?:block\s+([\w.-]+)|endblock)\b[^%]*%\}/g;

function twigBlocks(texts: readonly string[]): Map<string, TwigBlock> {
    const blocks = new Map<string, TwigBlock>();
    const open: Array<{ name: string; start: number }> = [];

    texts.forEach((text, index) => {
        for (const [, name] of text.matchAll(BLOCK_TAG)) {
            const closed = name === undefined ? open.pop() : undefined;

            if (name !== undefined) {
                open.push({ name, start: index });
            } else if (closed !== undefined) {
                blocks.set(closed.name, { ...closed, end: index, parent: open.at(-1)?.name });
            }
        }
    });

    return blocks;
}

/** The Twig blocks and the lines of a file in one commit. */
interface Template {
    blocks: Map<string, TwigBlock>;
    texts: readonly string[];
}

function templateOf(texts: readonly string[]): Template {
    return { blocks: twigBlocks(texts), texts };
}

/**
 * The line of the head commit that a block which moved away goes back after: the end of the block it followed
 * under its old parent, or the start of that parent, and then the lines that followed there and still do.
 */
function oldPlaceOf(was: TwigBlock, base: Template, head: Template): number | undefined {
    const sibling = [...base.blocks.values()]
        .filter(({ parent, end, name }) => parent === was.parent && end < was.start && head.blocks.has(name))
        .sort((one, other) => other.end - one.end)[0];
    const parent = was.parent === undefined ? undefined : base.blocks.get(was.parent);
    const anchor = sibling ?? parent;
    const anchorInHead = sibling ? head.blocks.get(sibling.name)?.end : parent && head.blocks.get(parent.name)?.start;

    if (anchor === undefined || anchorInHead === undefined) {
        return undefined;
    }

    let after = anchorInHead;

    for (
        let line = (sibling?.end ?? anchor.start) + 1;
        line < was.start && base.texts[line] === head.texts[after + 1];
        line += 1
    ) {
        after += 1;
    }

    return after;
}

/**
 * The fix of a block that moved under another parent: it stays where it was until the major, so it goes back
 * there as a whole with the comment above it and leaves its new place. A line diff can't say this, because the
 * markup around both places changes with the move. `undefined` when the element is no block that moved.
 */
function movedBlockFix(name: string, base: Template, head: Template, comment: string): Fix | undefined {
    const was = base.blocks.get(name);
    const now = head.blocks.get(name);
    const back = was && now && was.parent !== now.parent ? oldPlaceOf(was, base, head) : undefined;

    if (was === undefined || now === undefined || back === undefined || (back >= now.start && back <= now.end)) {
        return undefined;
    }

    const isMoved = (index: number): boolean => index >= now.start && index <= now.end;
    const indentation = /^\s*/.exec(base.texts[was.start])?.[0] ?? '';
    const returned: CodeLine[] = [
        { type: '+', text: `${indentation}${comment}` },
        ...base.texts.slice(was.start, was.end + 1).map((text): CodeLine => ({ type: '+', text })),
    ];
    const lines = head.texts.flatMap((text, index): CodeLine[] => [
        { type: isMoved(index) ? '-' : ' ', text },
        ...(index === back ? returned : []),
    ]);

    return { lines, comment: lines.indexOf(returned[0]) };
}

/** The lines of a fix around its changes, with the comment in view when a change is cut down. */
function shownFix({ lines, comment }: Fix): CodeLine[] {
    return blockOf(
        runsOf(lines).map((run) => shown({ ...run, pivot: Math.min(Math.max(comment, run.first), run.last) }, lines)),
        lines,
    );
}

/**
 * @private
 *
 * The code as the fix leaves it: what the change took away from the element comes back, and the comment goes
 * above the line of the element, with its indentation. The change takes away the element or its own lines, or
 * the lines nearby that name it, as a template variable goes away in the line of its slot. So the fix looks at
 * the changes of the element and at the closest changes that name it. A block that moved goes back as a whole.
 */
export function fixCode(finding: ExplainedFinding, base: SourceTree, head: SourceTree): CodeBlock | undefined {
    const { atBase, isGone, marker } = finding.detail;
    const place = isGone || finding.at === undefined ? atBase : sourceLineOf(finding.at);

    if (marker === undefined || place === undefined) {
        return undefined;
    }

    const templates = [base, head].map((tree) => templateOf(linesOf(tree, place.file)));
    const fix =
        movedBlockFix(ownName(finding), templates[0], templates[1], marker) ??
        undoingFix(finding, place, { base, head }, marker);

    return fix && { file: place.file, lines: shownFix(fix) };
}
