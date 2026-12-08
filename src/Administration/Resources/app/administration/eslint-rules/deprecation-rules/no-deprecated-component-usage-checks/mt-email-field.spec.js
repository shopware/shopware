/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-email-field', {
    valid: [
        {
            name: '"sw-email-field" usage is allowed',
            code: inTemplate('<sw-email-field />'),
        },
    ],
    invalid: [
        {
            name: '"mt-email-field" wrong "value" prop usage should be replaced with "model-value"',
            code: inTemplate('<mt-email-field value="Hello World" />'),
            output: inTemplate('<mt-email-field model-value="Hello World" />'),
            errors: ['[mt-email-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-email-field" wrong "value" prop usage should be replaced with "model-value" [expression]',
            code: inTemplate('<mt-email-field :value="myValue" />'),
            output: inTemplate('<mt-email-field :model-value="myValue" />'),
            errors: ['[mt-email-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-email-field" wrong "v-model:value" usage should be replaced with default v-model',
            code: inTemplate('<mt-email-field v-model:value="myValue" />'),
            output: inTemplate('<mt-email-field v-model="myValue" />'),
            errors: ['[mt-email-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-email-field" wrong "size" prop "medium" usage should be replaced with "default"',
            code: inTemplate('<mt-email-field size="medium" />'),
            output: inTemplate('<mt-email-field size="default" />'),
            errors: ['[mt-email-field] The "size" prop value "medium" is deprecated. Use "default" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-email-field" wrong "isInvalid" prop usage should be removed',
            code: inTemplate('<mt-email-field isInvalid />'),
            output: inTemplate('<mt-email-field  />'),
            errors: ['[mt-email-field] The "isInvalid" prop is deprecated. Remove it.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-email-field" wrong "isInvalid" prop expression usage should be removed',
            code: inTemplate('<mt-email-field :isInvalid="1 == 1" />'),
            output: inTemplate('<mt-email-field  />'),
            errors: ['[mt-email-field] The "isInvalid" prop is deprecated. Remove it.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-email-field" wrong "aiBadge" prop usage should be removed',
            code: inTemplate('<mt-email-field aiBadge />'),
            output: inTemplate('<mt-email-field  />'),
            errors: ['[mt-email-field] The "aiBadge" prop is deprecated. Remove it.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-email-field" wrong "aiBadge" prop expression usage should be removed',
            code: inTemplate('<mt-email-field :aiBadge="1 == 1" />'),
            output: inTemplate('<mt-email-field  />'),
            errors: ['[mt-email-field] The "aiBadge" prop is deprecated. Remove it.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-email-field" wrong "update:value" event usage should be replaced with "update:mode-value"',
            code: inTemplate('<mt-email-field @update:value="updateValue" />'),
            output: inTemplate('<mt-email-field @update:model-value="updateValue" />'),
            errors: ['[mt-email-field] The "update:value" event is deprecated. Use "update:mode-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-email-field" wrong "base-field-mounted" event usage should be removed',
            code: inTemplate('<mt-email-field @base-field-mounted="onFieldMounted" />'),
            output: inTemplate('<mt-email-field  />'),
            errors: ['[mt-email-field] The "base-field-mounted" event is deprecated. Remove it.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-email-field" wrong "label" slot usage should be removed [shorthand syntax]',
            code: inTemplate(`<mt-email-field>
    <template #label>
        My Label
    </template>
</mt-text-field>`),
            output: inTemplate(`<mt-email-field>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-text-field>`),
            errors: ['[mt-email-field] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-email-field" wrong "label" slot usage should be removed [v-slot syntax]',
            code: inTemplate(`<mt-email-field>
    <template v-slot:label>
        My Label
    </template>
</mt-text-field>`),
            output: inTemplate(`<mt-email-field>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-text-field>`),
            errors: ['[mt-email-field] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
    ],
});
