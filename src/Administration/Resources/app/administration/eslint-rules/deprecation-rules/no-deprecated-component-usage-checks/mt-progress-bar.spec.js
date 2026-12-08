/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-progress-bar', {
    valid: [
        {
            name: '"sw-progress-bar" usage is allowed',
            code: inTemplate('<sw-progress-bar />'),
        },
        {
            name: '"mt-progress-bar" with "max-value" is allowed',
            code: inTemplate(`<mt-progress-bar :model-value="done" max-value="10" />
<mt-progress-bar :model-value="done" :maxValue="total" />`),
        },
    ],
    invalid: [
        {
            name: '"mt-progress-bar" wrong "value" prop usage should be replaced with "model-value"',
            code: inTemplate('<mt-progress-bar value="Hello World" :max-value="100" />'),
            output: inTemplate('<mt-progress-bar model-value="Hello World" :max-value="100" />'),
            errors: ['[mt-progress-bar] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-progress-bar" wrong "value" prop usage should be replaced with "model-value" [expression]',
            code: inTemplate('<mt-progress-bar :value="myValue" :max-value="100" />'),
            output: inTemplate('<mt-progress-bar :model-value="myValue" :max-value="100" />'),
            errors: ['[mt-progress-bar] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-progress-bar" wrong "v-model:value" usage should be replaced with default v-model',
            code: inTemplate('<mt-progress-bar v-model:value="myValue" :max-value="100" />'),
            output: inTemplate('<mt-progress-bar v-model="myValue" :max-value="100" />'),
            errors: ['[mt-progress-bar] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-progress-bar" wrong "update:value" event usage should be replaced with "update:mode-value"',
            code: inTemplate('<mt-progress-bar @update:value="updateValue" :max-value="100" />'),
            output: inTemplate('<mt-progress-bar @update:model-value="updateValue" :max-value="100" />'),
            errors: ['[mt-progress-bar] The "update:value" event is deprecated. Use "update:mode-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-progress-bar" without "max-value" gets the previous default of 100',
            code: inTemplate(`<mt-progress-bar :value="done" />
<mt-progress-bar></mt-progress-bar>`),
            output: inTemplate(`<mt-progress-bar :model-value="done" :max-value="100" />
<mt-progress-bar :max-value="100"></mt-progress-bar>`),
            errors: [
                '[mt-progress-bar] The "max-value" prop has no default anymore. Set it to 100 to keep the previous behavior.',
                '[mt-progress-bar] The "value" prop is deprecated. Use "model-value" instead.',
                '[mt-progress-bar] The "max-value" prop has no default anymore. Set it to 100 to keep the previous behavior.',
            ],
        },
        {
            name: '"mt-progress-bar" without "max-value" gets the previous default of 100 [disableFix]',
            options: ['disableFix'],
            code: inTemplate('<mt-progress-bar :model-value="done" />'),
            errors: [
                '[mt-progress-bar] The "max-value" prop has no default anymore. Set it to 100 to keep the previous behavior.',
            ],
        },
    ],
});
