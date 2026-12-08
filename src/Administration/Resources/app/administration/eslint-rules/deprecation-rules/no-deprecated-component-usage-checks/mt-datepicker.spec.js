/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-datepicker', {
    valid: [
        {
            name: '"mt-datepicker" usage is allowed',
            code: inTemplate('<mt-datepicker>Hello</mt-datepicker>'),
        },
        {
            name: '"sw-datepicker" usage is allowed',
            code: inTemplate('<sw-datepicker>Hello</sw-datepicker>'),
        },
    ],
    invalid: [
        {
            name: '"mt-datepicker" wrong "value" prop usage should be replaced with "model-value"',
            code: inTemplate('<mt-datepicker value="yes" />'),
            output: inTemplate('<mt-datepicker model-value="yes" />'),
            errors: ['[mt-datepicker] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-datepicker" wrong "value" prop usage should be replaced with "model-value" [expression]',
            code: inTemplate('<mt-datepicker :value="myValue" />'),
            output: inTemplate('<mt-datepicker :model-value="myValue" />'),
            errors: ['[mt-datepicker] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-datepicker" wrong "v-model:value" usage should be replaced with default v-model',
            code: inTemplate('<mt-datepicker v-model:value="myValue" />'),
            output: inTemplate('<mt-datepicker v-model="myValue" />'),
            errors: ['[mt-datepicker] The "v-model:value" binding is deprecated. Use "v-model" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-datepicker" wrong "update:value" event usage should be replaced with "update:mode-value"',
            code: inTemplate('<mt-datepicker @update:value="updateValue" />'),
            output: inTemplate('<mt-datepicker @update:model-value="updateValue" />'),
            errors: ['[mt-datepicker] The "update:value" event is deprecated. Use "update:mode-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-datepicker" wrong "label" slot usage should be removed [shorthand syntax]',
            code: inTemplate(`<mt-datepicker>
    <template #label>
        My Label
    </template>
</mt-datepicker>`),
            output: inTemplate(`<mt-datepicker>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-datepicker>`),
            errors: ['[mt-datepicker] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-datepicker" wrong "label" slot usage should be removed [v-slot syntax]',
            code: inTemplate(`<mt-datepicker>
    <template v-slot:label>
        My Label
    </template>
</mt-datepicker>`),
            output: inTemplate(`<mt-datepicker>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-datepicker>`),
            errors: ['[mt-datepicker] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
    ],
});
