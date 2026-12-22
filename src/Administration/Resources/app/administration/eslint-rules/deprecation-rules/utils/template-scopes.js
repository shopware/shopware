/**
 * @sw-package framework
 *
 * Tells where an element of a template the Vue parser read renders relative to a major: whether a `v-if` chain of the
 * major flag removes it, and whether a `<sw-silence-deprecations>` silences it.
 */

const { majorVersionOf, directiveMajorTruth, removingMajors } = require('./flag-conditions');

/** The component that silences the deprecations of the components on its first level. */
const SILENCE_ELEMENT = 'sw-silence-deprecations';

/** Text that may stand between two links of a `v-if` chain: whitespace and Twig comments, which stay text. */
const BLANK_TEXT = /^(?:\s|\{#(?:[^#]|#(?!\}))*#\})*$/;

/**
 * The camelCase name of a kebab-case attribute, like `ruleFilter` for `rule-filter`.
 */
function camelCase(name) {
    return name.replace(/-([a-z0-9])/g, (match, letter) => letter.toUpperCase());
}

/**
 * The prop an attribute of an element passes: a plain attribute, `:prop`, `v-bind:prop` or `v-model:prop`.
 * `null` for any other attribute.
 */
function propNameOf(attribute) {
    if (!attribute.directive) {
        return camelCase(attribute.key.rawName);
    }

    const { name, argument } = attribute.key;

    if (name.name === 'model') {
        return argument?.type === 'VIdentifier' ? camelCase(argument.rawName) : 'modelValue';
    }

    return name.name === 'bind' && argument?.type === 'VIdentifier' ? camelCase(argument.rawName) : null;
}

/**
 * The directive `name` of an element, like its `v-if`. `undefined` when it has none.
 */
function directiveOf(element, name) {
    return element.startTag.attributes.find((attribute) => attribute.directive && attribute.key.name.name === name);
}

/**
 * Whether `node` is an element with a `v-if` or a `v-else-if`, which a later link of its chain may follow.
 */
function isOpenLink(node) {
    return node?.type === 'VElement' && Boolean(directiveOf(node, 'if') ?? directiveOf(node, 'else-if'));
}

/**
 * Whether `node` is an element with a `v-else-if` or a `v-else`, which continues the chain right before it.
 */
function isLaterLink(node) {
    return node?.type === 'VElement' && Boolean(directiveOf(node, 'else-if') ?? directiveOf(node, 'else'));
}

/**
 * The elements of the `v-if` chain `element` belongs to, from its `v-if` to its last `v-else-if` or `v-else`.
 * Only `element` itself when it belongs to no chain.
 */
function vIfChainOf(element) {
    const siblings = (element.parent?.children ?? [element]).filter(
        (node) => node.type !== 'VText' || !BLANK_TEXT.test(node.value),
    );
    let start = siblings.indexOf(element);

    while (isLaterLink(siblings[start]) && isOpenLink(siblings[start - 1])) {
        start -= 1;
    }

    if (!directiveOf(siblings[start], 'if')) {
        return [element];
    }

    let end = start;

    while (isOpenLink(siblings[end]) && isLaterLink(siblings[end + 1])) {
        end += 1;
    }

    return siblings.slice(start, end + 1);
}

/**
 * The major that removes a later link of a `v-if` chain: the one of the nearest earlier link that is always true once
 * it is active. `null` when no earlier link is.
 */
function chainRemovingMajor(element) {
    const chain = vIfChainOf(element);
    const truths = chain
        .slice(0, chain.indexOf(element))
        .map((link) => directiveMajorTruth(directiveOf(link, 'if') ?? directiveOf(link, 'else-if')));

    return truths.findLast((truth) => truth?.value === true)?.version ?? null;
}

/**
 * The major whose flag stops `element` from rendering: its own `v-if` or `v-else-if` is false once that major is
 * active, or an earlier link of its chain is always true. `v-show` still renders, so it removes nothing.
 */
function elementRemovingMajor(element) {
    const truth = directiveMajorTruth(directiveOf(element, 'if') ?? directiveOf(element, 'else-if'));

    return truth?.value === false ? truth.version : chainRemovingMajor(element);
}

/**
 * The majors whose flag stops `element` or an element around it from rendering.
 */
function templateRemovingMajors(element) {
    const majors = [];

    for (let current = element; current?.type === 'VElement'; current = current.parent) {
        const major = elementRemovingMajor(current);

        if (major) {
            majors.push(major);
        }
    }

    return majors;
}

/**
 * The majors whose flag stops `node` in the `v-if` or `v-else-if` condition of `element` itself from running: an
 * operand the condition reaches only after a check of the major decided it, an earlier link of the chain that is
 * always true, or an element around it. The condition runs before it decides, so it does not remove itself.
 */
function conditionRemovingMajors(element, node) {
    return [
        ...removingMajors(node),
        chainRemovingMajor(element),
        ...templateRemovingMajors(element.parent),
    ].filter(Boolean);
}

/**
 * Whether an element renders a component rather than a plain HTML element or a `<template>`.
 */
function isComponentElement(element) {
    return element.rawName.includes('-') || /^[A-Z]/.test(element.rawName);
}

/**
 * The major a `<sw-silence-deprecations>` silences for `element`, when `element` is a component on its first level.
 * Plain HTML elements and `<template>` in between do not count as a level. `null` otherwise.
 */
function silencingMajor(element) {
    for (let current = element.parent; current?.type === 'VElement'; current = current.parent) {
        if (current.rawName === SILENCE_ELEMENT) {
            const flag = current.startTag.attributes.find(
                (attribute) => !attribute.directive && attribute.key.rawName === 'flag',
            );

            return flag?.value ? majorVersionOf(flag.value.value) : null;
        }

        if (isComponentElement(current)) {
            return null;
        }
    }

    return null;
}

/**
 * Whether an element passes a prop with a value that may be truthy, like `use-meteor-component` or
 * `:use-meteor-component="isMeteor"`, but not `:use-meteor-component="false"`.
 */
function passesTruthy(element, prop) {
    const attribute = element.startTag.attributes.find((candidate) => propNameOf(candidate) === prop);
    const expression = attribute?.directive ? attribute.value?.expression : null;

    return attribute !== undefined && !(expression?.type === 'Literal' && !expression.value);
}

module.exports = {
    SILENCE_ELEMENT,
    propNameOf,
    directiveOf,
    vIfChainOf,
    templateRemovingMajors,
    conditionRemovingMajors,
    silencingMajor,
    passesTruthy,
};
