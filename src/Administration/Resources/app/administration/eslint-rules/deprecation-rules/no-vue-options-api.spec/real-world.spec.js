/**
 * @sw-package framework
 */

const { ruleTester, rule, importsError, optionsApiError } = require('./helpers');
const realWorldComponents = require('./real-world.fixtures');

ruleTester.run('vue2-to-vue3-composition', rule, {
    valid: [],
    invalid: realWorldComponents.map((component) => ({
        ...component,
        errors: [importsError, optionsApiError],
    })),
});
