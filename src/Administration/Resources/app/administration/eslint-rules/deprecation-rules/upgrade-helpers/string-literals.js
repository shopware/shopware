/**
 * @sw-package framework
 *
 * Visits every string of a script or template for the upgrade codemods `no-removed-image-assets` and
 * `no-removed-snippet-keys` and for the public API rules: string literals, the fixed parts of template literals,
 * static attribute values and, in `.html.twig` templates, the strings inside `{{ … }}`.
 */

const { isTwigFile } = require('./todo-comment');
const { walk } = require('./component-tags');
const { twigInterpolations } = require('./twig-interpolations');

function isString(node) {
    return (node.type === 'Literal' && typeof node.value === 'string') || node.type === 'TemplateElement';
}

const DATA_ATTRIBUTE = /^data-/;

/**
 * A fixed part of a template literal with expressions, or an operand of `+`, only starts or ends the string that
 * the code builds at runtime.
 */
function isWholeString(string) {
    if (string?.expressions?.length > 0) {
        return false;
    }

    return !(string?.parent?.type === 'BinaryExpression' && string.parent.operator === '+');
}

function isCriteria(node) {
    return (node?.type === 'MemberExpression' ? node.property.name : node?.name) === 'Criteria';
}

/**
 * Whether the string node can be a snippet key, position or data set id of the Administration. The value of a
 * static `data-*` attribute only reaches the DOM, and the arguments of `Criteria.equals('locale.code', …)` and its
 * siblings are field paths, which look like snippet keys.
 */
function canBeKey(node) {
    const string = node.type === 'TemplateElement' ? node.parent : node;
    const call = string?.parent;

    if (node.type === 'VLiteral') {
        return !DATA_ATTRIBUTE.test(node.parent.key.name);
    }

    return (
        isWholeString(string) &&
        !(call?.type === 'CallExpression' && call.arguments.includes(string) && isCriteria(call.callee.object))
    );
}

/**
 * The visitors: `handle(node, value, scope)` gets every string node (`Literal`, `TemplateElement` or `VLiteral`),
 * its value, and `'script'` or `'template'`.
 */
function defineStringVisitors(context, handle) {
    const sourceCode = context.sourceCode;
    const valueOf = (node) => (node.type === 'TemplateElement' ? node.value.cooked ?? '' : node.value);
    const visit = (scope) => (node) => {
        if (isString(node)) {
            handle(node, valueOf(node), scope);
        }
    };
    const scriptVisitors = {
        Literal: visit('script'),
        TemplateElement: visit('script'),
    };

    if (!sourceCode.parserServices?.defineTemplateBodyVisitor) {
        return scriptVisitors;
    }

    const templateVisitors = {
        Literal: visit('template'),
        TemplateElement: visit('template'),
        VLiteral(node) {
            if (node.parent.type === 'VAttribute' && !node.parent.directive) {
                handle(node, node.value, 'template');
            }
        },
    };

    if (isTwigFile(context)) {
        // `{{ … }}` is text in `.html.twig` templates
        templateVisitors.VText = (node) => {
            twigInterpolations(sourceCode, node).forEach(({ expression }) => walk(expression, visit('template')));
        };
    }

    return sourceCode.parserServices.defineTemplateBodyVisitor(templateVisitors, scriptVisitors);
}

module.exports = {
    canBeKey,
    defineStringVisitors,
};
