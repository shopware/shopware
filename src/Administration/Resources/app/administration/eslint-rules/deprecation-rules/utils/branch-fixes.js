/**
 * @sw-package framework
 *
 * Text edits that remove one side of a branch and keep the other, for the rules that delete code mechanically:
 * removing a statement with its comments and lines, unwrapping the kept block of an `if` one indentation level up,
 * and replacing a ternary with one of its sides. They return ESLint fix objects, `{ range, text }`, which a rule can
 * return from its `fix()` or combine first. They work on the text, so templates use the line helpers too.
 */

/** Declarations besides `let` and `const` that are scoped to their block in a module. */
const LEXICAL_DECLARATIONS = new Set([
    'FunctionDeclaration',
    'ClassDeclaration',
]);

/** Sides of a ternary that would read as a block or a declaration at the start of a statement or an arrow body. */
const AMBIGUOUS_STARTS = new Set([
    'ObjectExpression',
    'FunctionExpression',
    'ClassExpression',
]);

/** Comments that belong to the file rather than to the statement below them: its package and file-wide disables. */
const FILE_COMMENT = /@sw-package\b|^\s*eslint-disable(?!-next-line|-line)\b/;

/** Text a line may start with to close what the line before a removal opened. */
const CLOSING_LINE = /^(?:[}\])]|<\/|\{%-?\s*end)/;

/**
 * The offset where the line that holds `offset` starts.
 */
function lineStart(text, offset) {
    return text.lastIndexOf('\n', offset - 1) + 1;
}

/**
 * The offset after the line break that ends the line holding `offset`, or the end of the text.
 */
function nextLineStart(text, offset) {
    const lineBreak = text.indexOf('\n', offset);

    return lineBreak === -1 ? text.length : lineBreak + 1;
}

/**
 * The text of the line that starts at `start`, without its line break.
 */
function lineAt(text, start) {
    return text.slice(start, nextLineStart(text, start)).replace(/\r?\n$/, '');
}

/**
 * The indentation of the line that holds `offset`.
 */
function indentAt(text, offset) {
    return /^[ \t]*/.exec(text.slice(lineStart(text, offset)))[0];
}

/**
 * Whether only whitespace stands between the start of its line and `offset`.
 */
function startsLine(text, offset) {
    return text.slice(lineStart(text, offset), offset).trim() === '';
}

/**
 * Whether a blank line stands in `text` between `start` and `end`, which parts a comment from the code below it.
 */
function hasBlankLine(text, start, end) {
    return /\n[ \t]*\r?\n/.test(text.slice(start, end));
}

/**
 * Whether a comment belongs to the file rather than to the code below it, like the `@sw-package` header.
 */
function isFileComment(comment) {
    return FILE_COMMENT.test(comment.value);
}

/**
 * Extends a removal of whole lines `[from, to)` by one blank line next to it, so the removal neither leaves two blank
 * lines in a row nor a blank line right after an opening or before a closing line.
 */
function withTidyBlankLines(text, from, to) {
    const previousStart = from > 0 ? lineStart(text, from - 1) : null;
    const previous = previousStart === null ? null : lineAt(text, previousStart);
    const next = to < text.length ? lineAt(text, to) : null;
    const previousBlank = previous !== null && previous.trim() === '';
    const nextBlank = next !== null && next.trim() === '';

    if (nextBlank && (previousBlank || previous === null || /[{[(>]$/.test(previous.trimEnd()))) {
        return [from, nextLineStart(text, to)];
    }

    if (previousBlank && (next === null || CLOSING_LINE.test(next.trim()))) {
        return [previousStart, to];
    }

    return [from, to];
}

/**
 * The range that removes `[start, end)` of `text`: its whole lines when nothing else stands on them, see
 * `withTidyBlankLines()`, or else the range itself with the spaces after it.
 */
function removalRange(text, start, end) {
    const lineEnd = nextLineStart(text, end);
    const endsLine = text.slice(end, lineEnd).trim() === '';

    if (startsLine(text, start) && endsLine) {
        return withTidyBlankLines(text, lineStart(text, start), lineEnd);
    }

    return [start, end + /^[ \t]*/.exec(text.slice(end))[0].length];
}

/**
 * The fix that deletes the comment at `[start, end)` of `text` and nothing else: its lines when nothing else stands on
 * them, or else the comment with the spaces between it and the code on its line, so no two lines join.
 */
function removeComment(text, start, end) {
    const lineEnd = nextLineStart(text, end);
    const endsLine = text.slice(end, lineEnd).trim() === '';

    if (endsLine && startsLine(text, start)) {
        return { range: [lineStart(text, start), lineEnd], text: '' };
    }

    if (endsLine) {
        return { range: [text.slice(0, start).trimEnd().length, end], text: '' };
    }

    return { range: [start, end + /^[ \t]*/.exec(text.slice(end))[0].length], text: '' };
}

/**
 * Moves the lines of `block` from `fromIndent` to `toIndent`. The first line keeps its own start, and lines that
 * start inside one of `literalRanges`, like a multi-line template literal, stay as they are.
 */
function reindent(block, blockStart, fromIndent, toIndent, literalRanges) {
    let offset = blockStart;

    return block
        .split('\n')
        .map((line, index) => {
            const lineOffset = offset;

            offset += line.length + 1;

            if (index === 0 || literalRanges.some(([start, end]) => start < lineOffset && lineOffset < end)) {
                return line;
            }

            if (line.trim() === '') {
                return '';
            }

            return line.startsWith(fromIndent) ? toIndent + line.slice(fromIndent.length) : line;
        })
        .join('\n');
}

/**
 * The ranges of the template literals of a script that span lines, whose text a new indentation must not touch.
 */
function multiLineLiterals(sourceCode) {
    return sourceCode.ast.tokens
        .filter((token) => token.type === 'Template' && token.loc.start.line !== token.loc.end.line)
        .map((token) => token.range);
}

/**
 * Where the comments directly above `node` start, each on its own line with no blank line in between.
 * `node`'s own start when none stands there. These go when the statement goes, unless they belong to the file.
 */
function attachedCommentsStart(sourceCode, node) {
    const { text } = sourceCode;
    let start = node.range[0];

    for (const comment of sourceCode.getCommentsBefore(node).reverse()) {
        if (hasBlankLine(text, comment.range[1], start) || !startsLine(text, comment.range[0]) || isFileComment(comment)) {
            break;
        }

        start = comment.range[0];
    }

    return start;
}

/**
 * The fix that removes `statements`, consecutive ones of the same statement list, with their comments and lines.
 */
function removeStatements(sourceCode, statements) {
    const start = attachedCommentsStart(sourceCode, statements[0]);

    return { range: removalRange(sourceCode.text, start, statements.at(-1).range[1]), text: '' };
}

/**
 * The names `block` declares on its own level with `let`, `const`, `class` or `function`, which would move into the
 * enclosing scope when the block is unwrapped.
 */
function lexicalNames(block) {
    return block.body.flatMap((statement) => {
        if (LEXICAL_DECLARATIONS.has(statement.type)) {
            return statement.id ? [statement.id.name] : [];
        }

        if (statement.type !== 'VariableDeclaration' || statement.kind === 'var') {
            return [];
        }

        return statement.declarations.filter((declarator) => declarator.id.type === 'Identifier').map((d) => d.id.name);
    });
}

/**
 * Whether unwrapping `block` in place of `replaced` lets one of its declarations clash with a name the code
 * around it uses: the same name appears in `container` outside `[replaced.range[0], keptUntil)`.
 */
function clashes(sourceCode, block, replaced, container, keptUntil) {
    const names = new Set(lexicalNames(block));

    if (names.size === 0) {
        return false;
    }

    return sourceCode
        .getTokens(container)
        .some(
            (token) =>
                token.type === 'Identifier' &&
                names.has(token.value) &&
                (token.range[1] <= replaced.range[0] || token.range[0] >= keptUntil),
        );
}

/**
 * The statement list that holds `statement`, like the body of a block. `null` when `statement` stands alone, like
 * the body of a loop without braces.
 */
function statementListOf(statement) {
    const { parent } = statement;

    switch (parent.type) {
        case 'SwitchCase':
            return parent.consequent;
        case 'BlockStatement':
        case 'StaticBlock':
        case 'Program':
            return parent.body;
        default:
            return null;
    }
}

/**
 * The text that stands for `kept` where it is unwrapped at `indent`: the statements of a block one level up, any
 * other statement as it is. `statements` limits a block to some of its statements.
 */
function keptText(sourceCode, kept, indent, statements = kept.body) {
    if (kept.type !== 'BlockStatement') {
        return sourceCode.getText(kept);
    }

    const { text } = sourceCode;
    const [firstComment] = sourceCode.getCommentsBefore(statements[0]);
    const start = (firstComment ?? statements[0]).range[0];
    const end = statements.at(-1).range[1];

    if (!startsLine(text, start)) {
        return text.slice(start, end);
    }

    return reindent(text.slice(start, end), start, indentAt(text, start), indent, multiLineLiterals(sourceCode));
}

/**
 * The fix that replaces `statement` with what `kept` holds: unwrapped one level up, or with its braces when one of
 * its declarations would clash with the code around it. `null` for `kept`, or an empty block, removes `statement`
 * with its comments, or leaves `{}` where a statement has to stand, like the body of a loop without braces.
 * `statements` limits a kept block to some of its statements, like without a trailing `return;`.
 */
function replaceStatement(sourceCode, statement, kept, { statements } = {}) {
    const { text } = sourceCode;
    const keptStatements = statements ?? (kept?.type === 'BlockStatement' ? kept.body : null);
    const list = statementListOf(statement);
    const keepsNothing = !kept || keptStatements?.length === 0;

    if (keepsNothing && !list) {
        return { range: statement.range, text: '{}' };
    }

    if (keepsNothing) {
        return removeStatements(sourceCode, [statement]);
    }

    const indent = indentAt(text, statement.range[0]);
    const container = list ? statement.parent : null;
    const keepsBraces =
        kept.type === 'BlockStatement' &&
        (!container || clashes(sourceCode, kept, statement, container, statement.range[1]));
    const replacement = keepsBraces ? sourceCode.getText(kept) : keptText(sourceCode, kept, indent, keptStatements);
    const ownsLine = startsLine(text, statement.range[0]);
    const start = ownsLine ? lineStart(text, statement.range[0]) : statement.range[0];
    const prefix = ownsLine ? indent : '';

    return { range: [start, statement.range[1]], text: `${prefix}${replacement}` };
}

/**
 * The range of `node` with the parentheses around it that belong to it, like `(a, b)` of `x ? (a, b) : c`.
 */
function parenthesizedRange(text, node, outer) {
    let [start, end] = node.range;

    for (;;) {
        const before = text.slice(outer[0], start).trimEnd();
        const after = text.slice(end, outer[1]).trimStart();

        if (!before.endsWith('(') || !after.startsWith(')')) {
            return [start, end];
        }

        start = outer[0] + before.length - 1;
        end = outer[1] - after.length + 1;
    }
}

/**
 * The text that replaces `ternary` with its side `side`, with the parentheses `side` had or needs where the ternary
 * stood. Works on the text alone, so it serves template expressions too.
 */
function ternarySideText(text, ternary, side) {
    const [start, end] = parenthesizedRange(text, side, ternary.range);
    const sideText = text.slice(start, end);
    const isParenthesized = start !== side.range[0];
    const { parent } = ternary;
    const startsStatement =
        parent?.type === 'ExpressionStatement' || (parent?.type === 'ArrowFunctionExpression' && parent.body === ternary);
    const needsParentheses =
        side.type === 'SequenceExpression' || (startsStatement && AMBIGUOUS_STARTS.has(side.type));

    return needsParentheses && !isParenthesized ? `(${sideText})` : sideText;
}

module.exports = {
    lineStart,
    indentAt,
    startsLine,
    hasBlankLine,
    isFileComment,
    removalRange,
    removeComment,
    reindent,
    attachedCommentsStart,
    removeStatements,
    statementListOf,
    replaceStatement,
    ternarySideText,
};
