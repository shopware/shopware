import { EXAMPLE_ID_PATTERN } from './parse.ts';

/**
 * Finds the spec references in a test file that actually select a test.
 *
 * Only references that a test runner can select count:
 * - PHPUnit: a `#[Group('spec:…')]` attribute on a method or a class, not one in a comment or a stray attribute.
 * - Jest and Playwright: `@spec:…` in a string argument of an `it`, `test` or `describe` call, such as the title or the tag option,
 *   not one in a comment, in a test body, or in a skipped test (`it.skip`, `xit`, `test.fixme`, …).
 *
 * The files are read as text, not parsed, so a test that is skipped at runtime, such as with `markTestSkipped()`, still counts.
 */

export interface FoundReference {
    exampleId: string;
    /** Offset of the reference in the file content */
    offset: number;
}

/** PHPUnit: `#[Group('spec:ES-PRESETS-001')]`, runnable with `--group spec:ES-PRESETS-001` */
const PHP_REFERENCE = new RegExp(`#\\[Group\\(\\s*['"]spec:(${EXAMPLE_ID_PATTERN})['"]\\s*\\)\\]`, 'g');

/** Jest and Playwright: `@spec:ES-PRESETS-001` in a test title or tag, runnable with `-t` or `--grep` */
const JS_REFERENCE = new RegExp(`@spec:(${EXAMPLE_ID_PATTERN})\\b`, 'g');

const PHP_TARGET = /^(?:(?:public|protected|private|static|final|abstract|readonly)\s+)*(?:function|class)\b/;

const TEST_CALLEE = /^(?:x|f)?(?:it|test|describe)(?:\.[\w$]+)*$/;

const SKIPPED_CALLEE = /^x|\.(?:skip|todo|fixme)\b/;

export function findPhpReferences(content: string): FoundReference[] {
    const code = blankPhpComments(content);
    const found: FoundReference[] = [];

    for (const match of code.matchAll(PHP_REFERENCE)) {
        if (PHP_TARGET.test(code.slice(skipAttributes(code, match.index + match[0].length)))) {
            found.push({ exampleId: match[1], offset: match.index });
        }
    }

    return found;
}

export function findJsReferences(content: string): FoundReference[] {
    const strings = jsStrings(content);
    const found: FoundReference[] = [];

    for (const match of content.matchAll(JS_REFERENCE)) {
        const string = strings.find((candidate) => candidate.start < match.index && match.index < candidate.end);

        if (string !== undefined && selectsTest(string.stack)) {
            found.push({ exampleId: match[1], offset: match.index });
        }
    }

    return found;
}

/** Skips whitespace and further attributes after an attribute */
function skipAttributes(code: string, offset: number): number {
    let position = offset;

    for (;;) {
        while (/\s/.test(code[position] ?? '')) {
            position++;
        }

        if (!code.startsWith('#[', position)) {
            return position;
        }

        // Start on the `[`, so the loop runs until its matching `]`
        position++;
        let depth = 0;
        do {
            if (code[position] === '[') {
                depth++;
            } else if (code[position] === ']') {
                depth--;
            }
            position++;
        } while (depth > 0 && position < code.length);
    }
}

interface Bracket {
    char: '(' | '[' | '{';
    /** For `(`: the called expression, such as `it.each` */
    callee: string;
    /** For `{`: whether it opens a function body */
    body: boolean;
}

interface StringLiteral {
    start: number;
    end: number;
    /** The open brackets around the string, outermost first */
    stack: Bracket[];
}

/**
 * A string selects a test when its innermost enclosing call is a test call and no enclosing call skips it.
 * Object and array literals in between are fine, such as `{ tag: ['@spec:…'] }`; a function body is not.
 */
function selectsTest(stack: Bracket[]): boolean {
    let selected = false;

    for (let index = stack.length - 1; index >= 0; index--) {
        const bracket = stack[index];

        if (bracket.char === '{' && bracket.body) {
            return false;
        }

        if (bracket.char === '(') {
            selected = TEST_CALLEE.test(bracket.callee);
            break;
        }
    }

    return (
        selected &&
        !stack.some(
            (bracket) => bracket.char === '(' && TEST_CALLEE.test(bracket.callee) && SKIPPED_CALLEE.test(bracket.callee),
        )
    );
}

/**
 * Walks JavaScript or TypeScript code and records every string literal with the brackets around it.
 * Regular expression literals are not recognised; a quote or bracket inside one can confuse the walk.
 */
function jsStrings(content: string): StringLiteral[] {
    const strings: StringLiteral[] = [];
    const stack: Bracket[] = [];
    /** Callee of the call or tagged template that ended at an offset, for `it.each([...])(…)` and `it.each`…`(…)` */
    const calleeEndingAt = new Map<number, string>();
    let position = 0;

    const calleeBefore = (offset: number): string => {
        let end = offset;
        while (end > 0 && /\s/.test(content[end - 1])) {
            end--;
        }

        return calleeEndingAt.get(end) ?? /[\w$.]+$/.exec(content.slice(Math.max(0, end - 200), end))?.[0] ?? '';
    };

    const skipString = (quote: string, start: number): number => {
        let index = start + 1;

        while (index < content.length && content[index] !== quote) {
            if (content[index] === '\\') {
                index++;
            } else if (quote === '`' && content.startsWith('${', index)) {
                index = skipCode(index + 2, '}');
                continue;
            }
            index++;
        }

        return index + 1;
    };

    // Walks code until the closer of an interpolation, or to the end; returns the offset of the closer
    const skipCode = (start: number, closer: string | null): number => {
        let depth = 0;
        position = start;

        while (position < content.length) {
            const char = content[position];

            if (content.startsWith('//', position)) {
                position = content.indexOf('\n', position);
                if (position === -1) {
                    return content.length;
                }
                continue;
            }

            if (content.startsWith('/*', position)) {
                const end = content.indexOf('*/', position + 2);
                position = end === -1 ? content.length : end + 2;
                continue;
            }

            if (char === "'" || char === '"' || char === '`') {
                const tag = char === '`' ? calleeBefore(position) : '';
                const start = position;
                const end = skipString(char, position);
                strings.push({ start, end, stack: [...stack] });
                if (tag !== '') {
                    calleeEndingAt.set(end, tag);
                }
                position = end;
                continue;
            }

            if (char === '(') {
                stack.push({ char, callee: calleeBefore(position), body: false });
            } else if (char === '[') {
                stack.push({ char, callee: '', body: false });
            } else if (char === '{') {
                depth++;
                stack.push({
                    char,
                    callee: '',
                    body: /(=>|\))\s*$/.test(content.slice(Math.max(0, position - 20), position)),
                });
            } else if (char === ')' || char === ']' || char === '}') {
                if (char === '}' && closer === '}' && depth === 0) {
                    return position;
                }
                if (char === '}') {
                    depth--;
                }
                const bracket = stack.pop();
                if (char === ')' && bracket !== undefined) {
                    calleeEndingAt.set(position + 1, bracket.callee);
                }
            }

            position++;
        }

        return position;
    };

    skipCode(0, null);

    return strings;
}

/** Replaces PHP comments with spaces, keeping offsets and line breaks; strings are kept as they are */
function blankPhpComments(content: string): string {
    // UTF-16 code units, so offsets match the string's own indexes
    const chars = content.split('');
    let index = 0;

    const blank = (from: number, to: number): void => {
        for (let position = from; position < to; position++) {
            if (chars[position] !== '\n') {
                chars[position] = ' ';
            }
        }
    };

    while (index < content.length) {
        const char = content[index];

        if (char === "'" || char === '"') {
            index++;
            while (index < content.length && content[index] !== char) {
                index += content[index] === '\\' ? 2 : 1;
            }
            index++;
            continue;
        }

        const lineComment = content.startsWith('//', index) || (char === '#' && content[index + 1] !== '[');
        if (lineComment) {
            const end = content.indexOf('\n', index);
            const to = end === -1 ? content.length : end;
            blank(index, to);
            index = to;
            continue;
        }

        if (content.startsWith('/*', index)) {
            const end = content.indexOf('*/', index + 2);
            const to = end === -1 ? content.length : end + 2;
            blank(index, to);
            index = to;
            continue;
        }

        index++;
    }

    return chars.join('');
}
