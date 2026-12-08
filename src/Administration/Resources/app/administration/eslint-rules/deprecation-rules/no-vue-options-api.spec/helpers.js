/**
 * @sw-package framework
 *
 * The rule tester and expected errors shared by the `no-vue-options-api` specs.
 */

const { RuleTester } = require('eslint');
const rule = require('../no-vue-options-api');

const ruleTester = new RuleTester({
    languageOptions: {
        parser: require('@typescript-eslint/parser'),
    },
});

const optionsApiError = { message: "Vue 2 Options API shouldn't be used anymore. Convert to Vue 3 Composition API." };
const importsError = { message: 'Add all missing Vue composition API imports at the beginning of the file' };

module.exports = { ruleTester, rule, importsError, optionsApiError };
