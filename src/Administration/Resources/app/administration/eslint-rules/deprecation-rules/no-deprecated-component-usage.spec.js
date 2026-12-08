/**
 * @sw-package framework
 *
 * The cases of each component are in `no-deprecated-component-usage-checks/<component>.spec.js`.
 */

const { testComponent } = require('./no-deprecated-component-usage-checks/spec-helper');

testComponent('any file', {
    valid: [
        {
            name: 'Empty file',
            code: '',
        },
    ],
    invalid: [],
});
