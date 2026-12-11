/**
 * @sw-package framework
 */

const { createJiti } = require('jiti');

const { isEslintDirective } = createJiti(__filename)('./utils/eslint-directive.ts');

const EXPORT_MESSAGE = 'New exports need to be private. Old exports should be @deprecated tag:v6.X.0 - Will be private';
const FEATURE_MESSAGE = 'New features need to be private. Old features should be @deprecated tag:v6.X.0 - Will be private';

// `Component.register()`, also `Shopware.Component.register()`, but `Shopware.Service().register()`
const REGISTRIES = ['Component', 'Module', 'Service'];
const SHOPWARE_REGISTRIES = ['Component', 'Module'];

function findComments(node) {
    let current = node;

    while (current.comments === undefined && current.parent) {
        current = current.parent;
    }

    return current.comments;
}

/**
 * The comment on the line above `node`. ESLint directives in between are skipped,
 * so disabling another rule for the declaration keeps its declaration comment valid.
 */
function findLeadingComment(node) {
    const comments = findComments(node) ?? [];
    let line = node.loc.start.line;
    let comment;

    do {
        comment = comments.find((candidate) => candidate.loc.end.line === line - 1);
        line = comment?.loc.start.line;
    } while (comment && isEslintDirective(comment.value));

    return comment;
}

/**
 * Whether the block comment above `node` declares it `@private`, `@deprecated tag:` or, in a JSDoc
 * comment, `@public`.
 */
function isDeclared(node) {
    const comment = findLeadingComment(node);

    if (comment?.type !== 'Block') {
        return false;
    }

    const text = comment.value;

    return (
        text.includes('@private') || text.includes('@deprecated tag:') || (text.startsWith('*') && text.includes('@public'))
    );
}

function isFeatureRegistration(expression) {
    const callee = expression?.callee;

    if (callee?.property?.name !== 'register') {
        return false;
    }

    const root = callee.object;

    if (REGISTRIES.includes(root?.name)) {
        return true;
    }

    if (root?.object?.name === 'Shopware' && SHOPWARE_REGISTRIES.includes(root.property?.name)) {
        return true;
    }

    return root?.callee?.object?.name === 'Shopware' && root.callee.property?.name === 'Service';
}

/**
 * New exports and registrations have to be `@private`, `@deprecated tag:v6.X.0 - Will be private` or
 * explicitly public API with a JSDoc `@public` tag:
 *
 * \**
 *  * @private
 *  *\
 * Component.register('foo', {});
 */
/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: {
        type: 'problem',

        docs: {
            description: 'New features have to be private',
            recommended: true,
            url: 'https://handbook.shopware.com/Product/Product/Components/Admin/NewFeatures',
        },
    },
    create(context) {
        function checkExport(node) {
            if (!isDeclared(node)) {
                context.report({ node, message: EXPORT_MESSAGE });
            }
        }

        return {
            ExportDefaultDeclaration: checkExport,
            ExportNamedDeclaration: checkExport,
            ExpressionStatement(node) {
                if (isFeatureRegistration(node.expression) && !isDeclared(node)) {
                    context.report({ node, message: FEATURE_MESSAGE });
                }
            },
        };
    },
};
