/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-colorpicker', {
    valid: [
        {
            name: '"sw-colorpicker" usage is allowed',
            code: inTemplate('<sw-colorpicker />'),
        },
    ],
    invalid: [
        {
            name: '"mt-colorpicker" wrong "value" prop usage should be replaced with "model-value"',
            code: inTemplate('<mt-colorpicker value="Hello World" />'),
            output: inTemplate('<mt-colorpicker model-value="Hello World" />'),
            errors: ['[mt-colorpicker] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-colorpicker" wrong "value" prop usage should be replaced with "model-value" [expression]',
            code: inTemplate('<mt-colorpicker :value="myValue" />'),
            output: inTemplate('<mt-colorpicker :model-value="myValue" />'),
            errors: ['[mt-colorpicker] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-colorpicker" wrong "v-model:value" usage should be replaced with default v-model',
            code: inTemplate('<mt-colorpicker v-model:value="myValue" />'),
            output: inTemplate('<mt-colorpicker v-model="myValue" />'),
            errors: ['[mt-colorpicker] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-colorpicker" wrong "update:value" event usage should be replaced with "update:mode-value"',
            code: inTemplate('<mt-colorpicker @update:value="updateValue" />'),
            output: inTemplate('<mt-colorpicker @update:model-value="updateValue" />'),
            errors: ['[mt-colorpicker] The "update:value" event is deprecated. Use "update:mode-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-colorpicker" wrong "label" slot usage should be removed [shorthand syntax]',
            code: inTemplate(`<mt-colorpicker>
    <template #label>
        My Label
    </template>
</mt-colorpicker>`),
            output: inTemplate(`<mt-colorpicker>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-colorpicker>`),
            errors: ['[mt-colorpicker] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-colorpicker" wrong "label" slot usage should be removed [v-slot syntax]',
            code: inTemplate(`<mt-colorpicker>
    <template v-slot:label>
        My Label
    </template>
</mt-colorpicker>`),
            output: inTemplate(`<mt-colorpicker>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-colorpicker>`),
            errors: ['[mt-colorpicker] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
    ],
});
