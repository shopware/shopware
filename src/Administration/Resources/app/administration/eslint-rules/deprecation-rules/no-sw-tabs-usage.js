/**
 * @sw-package framework
 *
 * Reports `sw-tabs` in templates, unless it is the legacy fallback of the `v6.8.0.0` feature flag:
 * inside `v-if="!feature.isActive('v6.8.0.0')"` or inside the `v-else` of a `<template>` whose condition
 * checks the flag.
 */

const FEATURE_FLAG = 'v6.8.0.0';

function getDirective(element, name) {
    return element.startTag?.attributes.find((attribute) => {
        return attribute.directive === true && attribute.key?.name?.name === name;
    });
}

// `feature.isActive('v6.8.0.0')`
function isFeatureActiveCall(expression) {
    if (expression?.type !== 'CallExpression') {
        return false;
    }

    const { callee } = expression;
    const [argument] = expression.arguments;

    return (
        callee?.type === 'MemberExpression' &&
        callee.computed === false &&
        callee.object?.type === 'Identifier' &&
        callee.object.name === 'feature' &&
        callee.property?.type === 'Identifier' &&
        callee.property.name === 'isActive' &&
        expression.arguments.length === 1 &&
        argument?.type === 'Literal' &&
        argument.value === FEATURE_FLAG
    );
}

// The flag check itself or a logical expression that contains it, like `hasTabs && feature.isActive(…)`
function checksFeature(expression) {
    if (expression?.type === 'LogicalExpression') {
        return checksFeature(expression.left) || checksFeature(expression.right);
    }

    return isFeatureActiveCall(expression);
}

function checksFeatureIsInactive(expression) {
    return expression?.type === 'UnaryExpression' && expression.operator === '!' && isFeatureActiveCall(expression.argument);
}

// The element before `element`, skipping whitespace. `null` when text or an interpolation comes first.
function previousSiblingElement(element) {
    const siblings = element.parent?.children ?? [];

    for (let index = siblings.indexOf(element) - 1; index >= 0; index -= 1) {
        const sibling = siblings[index];

        if (sibling.type !== 'VText' || sibling.value.trim() !== '') {
            return sibling.type === 'VElement' ? sibling : null;
        }
    }

    return null;
}

function isFallbackOfFeatureTemplate(element) {
    if (!getDirective(element, 'else')) {
        return false;
    }

    const previous = previousSiblingElement(element);

    if (previous?.name !== 'template') {
        return false;
    }

    const condition = getDirective(previous, 'if') ?? getDirective(previous, 'else-if');

    return checksFeature(condition?.value?.expression);
}

function isLegacyFallback(element) {
    return (
        element.type === 'VElement' &&
        (checksFeatureIsInactive(getDirective(element, 'if')?.value?.expression) || isFallbackOfFeatureTemplate(element))
    );
}

function isInsideLegacyFallback(element) {
    for (let current = element; current; current = current.parent) {
        if (isLegacyFallback(current)) {
            return true;
        }
    }

    return false;
}

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: {
        type: 'problem',
        docs: {
            description: 'Disallow unguarded sw-tabs usage',
            recommended: true,
        },
        messages: {
            noSwTabsUsage: `"sw-tabs" may only be used as the legacy fallback for the "${FEATURE_FLAG}" feature flag. Use "mt-tabs" for new code.`,
        },
        schema: [],
    },

    create(context) {
        return context.sourceCode.parserServices.defineTemplateBodyVisitor({
            VElement(node) {
                if (node.name === 'sw-tabs' && !isInsideLegacyFallback(node)) {
                    context.report({ node, messageId: 'noSwTabsUsage' });
                }
            },
        });
    },
};
