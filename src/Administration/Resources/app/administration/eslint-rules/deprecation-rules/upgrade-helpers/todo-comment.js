/**
 * @sw-package framework
 *
 * Writes the `TODO Codemod(<version>, <id>): …` comments of the upgrade codemods.
 *
 * The comment goes on its own line directly above the finding, with the finding's indentation:
 * `// …` in scripts, `{# … #}` in `.html.twig` templates and `<!-- … -->` in `.vue` templates.
 *
 * A finding whose TODO is already in the comment block above it is reported without a fix, so a second run
 * changes nothing and the upgrade report lists the spot under "Needs manual work".
 */

const { walk } = require('./component-tags');

const TODO_PREFIX = 'TODO Codemod';
// Each of them ends a `//` comment, so a name with a lone `\r` would turn the rest of the comment into code.
const LINE_TERMINATORS = /\r\n|[\r\n\u2028\u2029]/g;

function todoTag(id, version = '6.8') {
    return `${TODO_PREFIX}(${version}, ${id})`;
}

function isTwigFile(context) {
    const filename = context.physicalFilename ?? context.filename ?? '';

    return /\.twig$/.test(filename);
}

function lineStartIndex(text, index) {
    return text.lastIndexOf('\n', index - 1) + 1;
}

function indentationAt(text, lineStart) {
    return /^[ \t]*/.exec(text.slice(lineStart))[0];
}

/**
 * The indentation of the line that contains `index`.
 */
function lineIndentation(text, index) {
    return indentationAt(text, lineStartIndex(text, index));
}

/**
 * The start of the line a template comment goes on: the line of `index`, or, when that line starts inside a
 * multi-line tag like `><child />`, the line where that tag starts, so the comment doesn't land between its attributes.
 */
function templateLineStart(sourceCode, index) {
    const tags = [];

    walk(sourceCode.ast.templateBody, (node) => {
        if (node.type === 'VStartTag' || node.type === 'VEndTag') {
            tags.push(node.range);
        }
    });

    const tagAround = (position) => tags.find(([start, end]) => start < position && position < end);
    let lineStart = lineStartIndex(sourceCode.text, index);

    for (let tag = tagAround(lineStart); tag; tag = tagAround(lineStart)) {
        lineStart = lineStartIndex(sourceCode.text, tag[0]);
    }

    return lineStart;
}

/**
 * The comment lines directly above the line that contains `index`, nearest first.
 */
function commentLinesAbove(text, index) {
    const lines = [];
    let lineStart = lineStartIndex(text, index);

    while (lineStart > 0) {
        const previousStart = lineStartIndex(text, lineStart - 1);
        const line = text.slice(previousStart, lineStart - 1).trim();

        if (!/^(\/\/|\{#|<!--|\/\*|\*)/.test(line)) {
            break;
        }

        lines.push(line);
        lineStart = previousStart;
    }

    return lines;
}

function wrapComment(syntax, text) {
    if (syntax === 'script') {
        return `// ${text.replace(LINE_TERMINATORS, ' ')}`;
    }

    if (syntax === 'twig') {
        return `{# ${text.replace(/#\}/g, '# }')} #}`;
    }

    return `<!-- ${text.replace(/--/g, '- -')} -->`;
}

/**
 * Whether inserting a line at `lineStart` would land inside a multi-line string, template literal or comment.
 */
function splitsScriptToken(sourceCode, lineStart) {
    if (lineStart === 0 || typeof sourceCode.getNodeByRangeIndex !== 'function') {
        return false;
    }

    const node = sourceCode.getNodeByRangeIndex(lineStart);

    const stringTypes = ['TemplateLiteral', 'TemplateElement', 'Literal'];

    if (node && stringTypes.includes(node.type) && node.range[0] < lineStart) {
        return true;
    }

    return sourceCode.getAllComments().some((comment) => comment.range[0] < lineStart && comment.range[1] > lineStart);
}

/**
 * The start of the line that the TODO of a finding at `range` goes above.
 */
function todoLineStart(sourceCode, range, scope) {
    return scope === 'template' ? templateLineStart(sourceCode, range[0]) : lineStartIndex(sourceCode.text, range[0]);
}

/**
 * The TODO text without its comment syntax. One line in every syntax, so a second run finds the comment it wrote.
 */
function todoText(id, message, version) {
    return `${todoTag(id, version)}: ${message}`.replace(LINE_TERMINATORS, ' ');
}

/**
 * The insertion that writes the TODO of a finding at `range`, for a fix that has to write it together with its own
 * edits: two separate reports may land in different passes of `--fix`, and a rewritten finding is not reported again.
 */
function todoInsertion(context, { id, message, range, scope, version = '6.8' }) {
    const sourceCode = context.sourceCode;
    const lineStart = todoLineStart(sourceCode, range, scope);
    let syntax = 'script';

    if (scope === 'template') {
        syntax = isTwigFile(context) ? 'twig' : 'vue';
    }

    return {
        range: [lineStart, lineStart],
        text: `${indentationAt(sourceCode.text, lineStart)}${wrapComment(syntax, todoText(id, message, version))}\n`,
    };
}

/**
 * The text of a template comment line without its closing `#}` or `-->`, which `wrapComment` writes.
 */
function withoutCommentEnd(text) {
    const end = ['#}', '-->'].find((suffix) => text.endsWith(suffix));

    return end ? text.slice(0, -end.length).trimEnd() : text;
}

/**
 * The messages of the `id` TODOs in the comment block above the line that the TODO of a finding at `range` goes on.
 */
function todoMessagesAbove(context, { id, range, scope, version = '6.8' }) {
    const sourceCode = context.sourceCode;
    const prefix = `${todoTag(id, version)}: `;

    return commentLinesAbove(sourceCode.text, todoLineStart(sourceCode, range, scope))
        .filter((line) => line.includes(prefix))
        .map((line) => withoutCommentEnd(line.slice(line.indexOf(prefix) + prefix.length)));
}

/**
 * Reports a finding and fixes it by writing a TODO comment above it.
 * `id` is the registry id of the codemod and part of the TODO tag, `scope` is `'script'` or `'template'`.
 * `seen` collects the findings of the file, so a line gets each TODO text once.
 */
function reportTodo(context, { id, message, range, scope, version = '6.8', seen }) {
    const sourceCode = context.sourceCode;
    const text = sourceCode.text;
    const insertion = todoInsertion(context, { id, message, range, scope, version });
    const lineStart = insertion.range[0];
    const comment = todoText(id, message, version);
    const loc = { start: sourceCode.getLocFromIndex(range[0]), end: sourceCode.getLocFromIndex(range[1]) };
    const key = `${lineStart}:${message}`;

    if (seen) {
        if (seen.has(key)) {
            return;
        }

        seen.add(key);
    }

    const alreadyMarked = commentLinesAbove(text, lineStart).some((line) => line.includes(comment));

    if (alreadyMarked || (scope === 'script' && splitsScriptToken(sourceCode, lineStart))) {
        context.report({ loc, message });

        return;
    }

    context.report({
        loc,
        message,
        fix: (fixer) => fixer.insertTextBeforeRange(insertion.range, insertion.text),
    });
}

module.exports = {
    TODO_PREFIX,
    todoTag,
    isTwigFile,
    wrapComment,
    lineIndentation,
    reportTodo,
    todoInsertion,
    todoMessagesAbove,
};
