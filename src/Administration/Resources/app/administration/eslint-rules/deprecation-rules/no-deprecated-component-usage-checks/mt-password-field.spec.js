/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-password-field', {
    valid: [
        {
            name: '"sw-password-field" usage is allowed',
            code: inTemplate('<sw-password-field />'),
        },
    ],
    invalid: [
        {
            name: '"mt-password-field" wrong "value" prop usage should be replaced with "model-value"',
            code: inTemplate('<mt-password-field value="Hello World" />'),
            output: inTemplate('<mt-password-field model-value="Hello World" />'),
            errors: ['[mt-password-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-password-field" wrong "value" prop usage should be replaced with "model-value" [expression]',
            code: inTemplate('<mt-password-field :value="myValue" />'),
            output: inTemplate('<mt-password-field :model-value="myValue" />'),
            errors: ['[mt-password-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-password-field" wrong "v-model:value" usage should be replaced with default v-model',
            code: inTemplate('<mt-password-field v-model:value="myValue" />'),
            output: inTemplate('<mt-password-field v-model="myValue" />'),
            errors: ['[mt-password-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-password-field" wrong "size" prop "medium" usage should be replaced with "default"',
            code: inTemplate('<mt-password-field size="medium" />'),
            output: inTemplate('<mt-password-field size="default" />'),
            errors: ['[mt-password-field] The "size" prop value "medium" is deprecated. Use "default" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-password-field" wrong "isInvalid" prop usage should be removed',
            code: inTemplate('<mt-password-field isInvalid />'),
            output: inTemplate('<mt-password-field  />'),
            errors: ['[mt-password-field] The "isInvalid" prop is deprecated. Remove it.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-password-field" wrong "isInvalid" prop expression usage should be removed',
            code: inTemplate('<mt-password-field :isInvalid="1 == 1" />'),
            output: inTemplate('<mt-password-field  />'),
            errors: ['[mt-password-field] The "isInvalid" prop is deprecated. Remove it.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-password-field" wrong "update:value" event usage should be replaced with "update:mode-value"',
            code: inTemplate('<mt-password-field @update:value="updateValue" />'),
            output: inTemplate('<mt-password-field @update:model-value="updateValue" />'),
            errors: ['[mt-password-field] The "update:value" event is deprecated. Use "update:mode-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-password-field" wrong "base-field-mounted" event usage should be removed',
            code: inTemplate('<mt-password-field @base-field-mounted="onFieldMounted" />'),
            output: inTemplate('<mt-password-field  />'),
            errors: ['[mt-password-field] The "base-field-mounted" event is deprecated. Remove it.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-password-field" wrong "label" slot usage should be removed [shorthand syntax]',
            code: inTemplate(`<mt-password-field>
    <template #label>
        My Label
    </template>
</mt-password-field>`),
            output: inTemplate(`<mt-password-field>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-password-field>`),
            errors: ['[mt-password-field] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-password-field" wrong "label" slot usage should be removed [v-slot syntax]',
            code: inTemplate(`<mt-password-field>
    <template v-slot:label>
        My Label
    </template>
</mt-password-field>`),
            output: inTemplate(`<mt-password-field>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-password-field>`),
            errors: ['[mt-password-field] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-password-field" wrong "hint" slot usage should be removed [shorthand syntax]',
            code: inTemplate(`<mt-password-field>
    <template #hint>
        My Hint
    </template>
</mt-password-field>`),
            output: inTemplate(`<mt-password-field>
    <!-- Slot "hint" was removed and should be replaced with "hint" prop. Previous value was:  My Hint  -->
</mt-password-field>`),
            errors: ['[mt-password-field] The "hint" slot is deprecated. Use the "hint" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-password-field" wrong "hint" slot usage should be removed [v-slot syntax]',
            code: inTemplate(`<mt-password-field>
    <template v-slot:hint>
        My Hint
    </template>
</mt-password-field>`),
            output: inTemplate(`<mt-password-field>
    <!-- Slot "hint" was removed and should be replaced with "hint" prop. Previous value was:  My Hint  -->
</mt-password-field>`),
            errors: ['[mt-password-field] The "hint" slot is deprecated. Use the "hint" prop instead.'],
            checkDisableFix: true,
        },
    ],
});
