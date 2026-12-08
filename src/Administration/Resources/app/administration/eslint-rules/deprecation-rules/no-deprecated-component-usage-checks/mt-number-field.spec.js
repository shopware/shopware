/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-number-field', {
    valid: [
        {
            name: '"sw-number-field" usage is allowed',
            code: inTemplate('<sw-number-field />'),
        },
    ],
    invalid: [
        {
            name: '"mt-number-field" wrong "value" prop usage should be replaced with "model-value"',
            code: inTemplate('<mt-number-field value="5" />'),
            output: inTemplate('<mt-number-field model-value="5" />'),
            errors: ['[mt-number-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-number-field" wrong "value" prop usage should be replaced with "model-value" [expression]',
            code: inTemplate('<mt-number-field :value="myValue" />'),
            output: inTemplate('<mt-number-field :model-value="myValue" />'),
            errors: ['[mt-number-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-number-field" wrong "v-model:value" usage should be replaced with default v-model',
            code: inTemplate('<mt-number-field v-model:value="myValue" />'),
            output: inTemplate('<mt-number-field v-model="myValue" />'),
            errors: ['[mt-number-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-number-field" wrong "label" slot usage should be removed [shorthand syntax]',
            code: inTemplate(`<mt-number-field>
    <template #label>
        My Label
    </template>
</mt-number-field>`),
            output: inTemplate(`<mt-number-field>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-number-field>`),
            errors: ['[mt-number-field] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-number-field" wrong "label" slot usage should be removed [v-slot syntax]',
            code: inTemplate(`<mt-number-field>
    <template v-slot:label>
        My Label
    </template>
</mt-number-field>`),
            output: inTemplate(`<mt-number-field>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-number-field>`),
            errors: ['[mt-number-field] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-number-field" wrong "update:value" event usage should be replaced with "update:mode-value"',
            code: inTemplate('<mt-number-field @update:value="updateValue" />'),
            output: inTemplate('<mt-number-field @update:model-value="updateValue" />'),
            errors: ['[mt-number-field] The "update:value" event is deprecated. Use "update:mode-value" instead.'],
            checkDisableFix: true,
        },
    ],
});
