/**
 * @sw-package framework
 *
 * Tells where an element of a template the Vue parser read renders relative to a major: whether a `v-if` chain of the
 * major flag removes it, and whether a `<sw-silence-deprecations>` silences it.
 */

const { majorVersionOf, directiveMajorTruth, removingMajors } = require('./flag-conditions');

/** The component that silences the deprecations of the components on its first level. */
const SILENCE_ELEMENT = 'sw-silence-deprecations';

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
 * The element before `element` among its siblings, skipping text and comments.
 */
function previousElement(element) {
    const siblings = element.parent?.children ?? [];
    const before = siblings.slice(0, siblings.indexOf(element)).filter((sibling) => sibling.type === 'VElement');

    return before.at(-1) ?? null;
}

/**
 * The major that removes a later link of a `v-if` chain: the one of an earlier link that is always true once it is
 * active. `null` when no earlier link is.
 */
function chainRemovingMajor(element) {
    for (let link = previousElement(element); link; link = previousElement(link)) {
        const condition = directiveOf(link, 'if') ?? directiveOf(link, 'else-if');
        const truth = directiveMajorTruth(condition);

        if (truth?.value === true) {
            return truth.version;
        }

        if (!condition || directiveOf(link, 'if')) {
            return null;
        }
    }

    return null;
}

/**
 * The major whose flag stops `element` from rendering: its own `v-if` or `v-else-if` is false once that major is
 * active, or an earlier link of its chain is always true. `v-show` still renders, so it removes nothing.
 */
function elementRemovingMajor(element) {
    const condition = directiveOf(element, 'if') ?? directiveOf(element, 'else-if');
    const truth = directiveMajorTruth(condition);

    if (truth?.value === false) {
        return truth.version;
    }

    const isLaterLink = directiveOf(element, 'else') || directiveOf(element, 'else-if');

    return isLaterLink ? chainRemovingMajor(element) : null;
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
        directiveOf(element, 'else-if') ? chainRemovingMajor(element) : null,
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
    templateRemovingMajors,
    conditionRemovingMajors,
    silencingMajor,
    passesTruthy,
};
