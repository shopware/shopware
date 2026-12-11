/**
 * @sw-package framework
 *
 * Runs the test cases of one component check (`<component>.spec.js`) against the `no-deprecated-component-usage` rule.
 */

const { RuleTester } = require('eslint');
const rule = require('../no-deprecated-component-usage');

const tester = new RuleTester({
    languageOptions: {
        parser: require('vue-eslint-parser'),
        ecmaVersion: 2015,
    },
});

/**
 * Wraps markup in the `<template>` that the test cases use.
 * Markup over several lines is written without indentation; every following line is indented here.
 *
 * @param {string} markup
 * @returns {string}
 */
function inTemplate(markup) {
    const indentedMarkup = markup
        .split('\n')
        .map((line, index) => (index === 0 || line === '' ? line : `${' '.repeat(16)}${line}`))
        .join('\n');

    return `\n            <template>\n                ${indentedMarkup}\n            </template>`;
}

function toRuleTesterCase({ checkDisableFix, errors, ...testCase }) {
    return {
        filename: 'test.html.twig',
        ...testCase,
        ...(errors && { errors: errors.map((message) => ({ message })) }),
    };
}

/**
 * Runs the cases of one component. Unlike plain RuleTester cases:
 * - `filename` defaults to a Twig template,
 * - `errors` lists the expected messages,
 * - `checkDisableFix: true` adds a case that expects the same errors but no fix with the 'disableFix' option.
 *
 * @param {string} componentName
 * @param {{ valid: object[], invalid: object[] }} cases
 */
function testComponent(componentName, { valid, invalid }) {
    tester.run(`no-deprecated-component-usage: ${componentName}`, rule, {
        valid: valid.map(toRuleTesterCase),
        invalid: invalid.flatMap((testCase) => {
            if (!testCase.checkDisableFix) {
                return [toRuleTesterCase(testCase)];
            }

            const { output, ...withoutOutput } = testCase;

            return [
                toRuleTesterCase(testCase),
                toRuleTesterCase({ ...withoutOutput, name: `${testCase.name} [disableFix]`, options: ['disableFix'] }),
            ];
        }),
    });
}

module.exports = { inTemplate, testComponent };
