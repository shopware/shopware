/**
 * @sw-package framework
 *
 * Reports `listeners()` methods that return an empty object, which Vue 3 no longer needs, and removes them.
 * Unless the fix is disabled, it also removes `v-on="listeners"` from the imported template while linting,
 * by writing the template file directly.
 */

const fs = require('fs');
const path = require('path');

function isEmptyObject(node) {
    return node.type === 'ObjectExpression' && node.properties.length === 0;
}

// `listeners() { return {}; }` or `listeners: () => ({})`
function returnsEmptyObject(fn) {
    const { body } = fn;

    if (isEmptyObject(body)) {
        return true;
    }

    return (
        body.type === 'BlockStatement' &&
        body.body.length === 1 &&
        body.body[0].type === 'ReturnStatement' &&
        isEmptyObject(body.body[0].argument)
    );
}

/**
 * Removes the property together with the comma that separates it from its neighbour.
 */
function removeProperty(fixer, sourceCode, property) {
    const object = property.parent;

    if (object.properties.length === 1) {
        return fixer.replaceText(object, '{}');
    }

    const previous = sourceCode.getTokenBefore(property);
    const next = sourceCode.getTokenAfter(property);

    if (next.value === ',') {
        return fixer.replaceTextRange([previous.range[1], next.range[1]], '');
    }

    // The last property: the comma before it goes, and the closing brace moves to its own line
    const beforeComma = sourceCode.getTokenBefore(previous);

    return fixer.replaceTextRange([beforeComma.range[1], next.range[0]], `\n${' '.repeat(next.loc.start.column)}`);
}

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: {
        type: 'suggestion',
        docs: {
            description: 'Remove empty listeners() methods',
            category: 'Vue 3 Migration',
            recommended: true,
        },
        fixable: 'code',
        schema: [
            {
                enum: [
                    'disableFix',
                    'enableFix',
                ],
            },
        ],
    },
    create(context) {
        const { sourceCode } = context;
        const fixDisabled = context.options.includes('disableFix');
        let hasEmptyListeners = false;
        let templatePath = null;

        function removeTemplateListeners() {
            const fullTemplatePath = path.resolve(path.dirname(context.filename), templatePath);

            if (!fs.existsSync(fullTemplatePath)) {
                return;
            }

            const templateContent = fs.readFileSync(fullTemplatePath, 'utf-8');
            const updatedContent = templateContent.replace(/\s*v-on="listeners"\s*/g, ' ');

            if (templateContent === updatedContent) {
                return;
            }

            // The report has no fix, the template is written right away instead
            context.report({
                loc: { line: 1, column: 0 },
                message: `Remove v-on="listeners" from ${templatePath}`,
            });

            if (!fixDisabled) {
                fs.writeFileSync(fullTemplatePath, updatedContent);
            }
        }

        return {
            ImportDeclaration(node) {
                const importsTemplate = node.specifiers.some(
                    (specifier) => specifier.type === 'ImportDefaultSpecifier' && specifier.local.name === 'template',
                );

                if (importsTemplate) {
                    templatePath = node.source.value;
                }
            },
            'Property[key.name="listeners"][value.type=/FunctionExpression|ArrowFunctionExpression/]'(node) {
                if (!returnsEmptyObject(node.value)) {
                    return;
                }

                hasEmptyListeners = true;

                context.report({
                    node,
                    message: 'Empty listeners() method should be removed for Vue 3 migration',
                    fix: (fixer) => (fixDisabled ? undefined : removeProperty(fixer, sourceCode, node)),
                });
            },
            'Program:exit'() {
                if (hasEmptyListeners && templatePath) {
                    removeTemplateListeners();
                }
            },
        };
    },
};
