/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-textarea', {
    valid: [
        {
            name: '"sw-textarea-field" usage is allowed',
            code: inTemplate('<sw-textarea-field />'),
        },
    ],
    invalid: [
        {
            name: '"mt-textarea" wrong "value" prop usage should be replaced with "model-value"',
            code: inTemplate('<mt-textarea value="yes" />'),
            output: inTemplate('<mt-textarea model-value="yes" />'),
            errors: ['[mt-textarea] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-textarea" wrong "value" prop usage should be replaced with "model-value" [expression]',
            code: inTemplate('<mt-textarea :value="myValue" />'),
            output: inTemplate('<mt-textarea :model-value="myValue" />'),
            errors: ['[mt-textarea] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-textarea" wrong "v-model:value" usage should be replaced with default v-model',
            code: inTemplate('<mt-textarea v-model:value="myValue" />'),
            output: inTemplate('<mt-textarea v-model="myValue" />'),
            errors: ['[mt-textarea] The "v-model:value" binding is deprecated. Use "v-model" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-textarea" wrong "update:value" event usage should be replaced with "update:mode-value"',
            code: inTemplate('<mt-textarea @update:value="updateValue" />'),
            output: inTemplate('<mt-textarea @update:model-value="updateValue" />'),
            errors: ['[mt-textarea] The "update:value" event is deprecated. Use "update:mode-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-textarea" wrong "label" slot usage should be removed [shorthand syntax]',
            code: inTemplate(`<mt-textarea>
    <template #label>
        My Label
    </template>
</mt-textarea>`),
            output: inTemplate(`<mt-textarea>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-textarea>`),
            errors: ['[mt-textarea] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-textarea" wrong "label" slot usage should be removed [v-slot syntax]',
            code: inTemplate(`<mt-textarea>
    <template v-slot:label>
        My Label
    </template>
</mt-textarea>`),
            output: inTemplate(`<mt-textarea>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-textarea>`),
            errors: ['[mt-textarea] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
    ],
});
