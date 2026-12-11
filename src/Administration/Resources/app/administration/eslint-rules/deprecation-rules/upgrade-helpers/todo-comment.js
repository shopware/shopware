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

/**
 * The path of the linted file on disk; the processor of `.html.twig` files lints a virtual file with another name.
 */
function physicalFilename(context) {
    return context.physicalFilename ?? context.filename ?? '';
}

function isTwigFile(context) {
    return /\.twig$/.test(physicalFilename(context));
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
 * Reports a finding and fixes it by writing a codemod comment above it.
 * `id` is the registry id of the codemod and part of the comment tag, `scope` is `'script'` or `'template'`.
 * `seen` collects the findings of the file, so a line gets each comment text once.
 */
function reportTodo(context, { id, message, range, scope, version = '6.8', seen }) {
    const sourceCode = context.sourceCode;
    const text = sourceCode.text;
    const lineStart = scope === 'template' ? templateLineStart(sourceCode, range[0]) : lineStartIndex(text, range[0]);
    // One line in every syntax, so a second run finds the comment it wrote.
    const comment = `${todoTag(id, version)}: ${message}`.replace(LINE_TERMINATORS, ' ');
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

    let syntax = 'script';

    if (scope === 'template') {
        syntax = isTwigFile(context) ? 'twig' : 'vue';
    }

    const line = `${indentationAt(text, lineStart)}${wrapComment(syntax, comment)}\n`;

    context.report({
        loc,
        message,
        fix: (fixer) => fixer.insertTextBeforeRange([lineStart, lineStart], line),
    });
}

/**
 * Where a template codemod comment goes: above the element for an expression in an attribute (a comment may not sit inside
 * a start tag), above the expression for interpolations in text.
 */
function templateAnchor(node) {
    for (let current = node; current; current = current.parent) {
        if (current.type === 'VStartTag') {
            return current.parent;
        }

        if (current.type === 'VExpressionContainer' && current.parent?.type === 'VElement') {
            return current;
        }
    }

    return node;
}

/**
 * The reporter function `(node, message, scope)` of codemod `id`: reports `node` with a codemod comment above it,
 * once per line and text. `scope` is `'script'` (the default) or `'template'`.
 */
function createTodoReporter(context, id) {
    const seen = new Set();

    return (node, message, scope = 'script') => {
        const range = (scope === 'template' ? templateAnchor(node) : node).range;

        reportTodo(context, { id, message, range, scope, seen });
    };
}

module.exports = {
    TODO_PREFIX,
    todoTag,
    physicalFilename,
    isTwigFile,
    wrapComment,
    lineIndentation,
    reportTodo,
    templateAnchor,
    createTodoReporter,
};
