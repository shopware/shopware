/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-text-field', {
    valid: [
        {
            name: '"sw-text-field" usage is allowed',
            code: inTemplate('<sw-text-field />'),
        },
    ],
    invalid: [
        {
            name: '"mt-text-field" wrong "value" prop usage should be replaced with "model-value"',
            code: inTemplate('<mt-text-field value="Hello World" />'),
            output: inTemplate('<mt-text-field model-value="Hello World" />'),
            errors: ['[mt-text-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-text-field" wrong "value" prop usage should be replaced with "model-value" [expression]',
            code: inTemplate('<mt-text-field :value="myValue" />'),
            output: inTemplate('<mt-text-field :model-value="myValue" />'),
            errors: ['[mt-text-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-text-field" wrong "v-model:value" usage should be replaced with default v-model',
            code: inTemplate('<mt-text-field v-model:value="myValue" />'),
            output: inTemplate('<mt-text-field v-model="myValue" />'),
            errors: ['[mt-text-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-text-field" wrong "size" prop "medium" usage should be replaced with "default"',
            code: inTemplate('<mt-text-field size="medium" />'),
            output: inTemplate('<mt-text-field size="default" />'),
            errors: ['[mt-text-field] The "size" prop value "medium" is deprecated. Use "default" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-text-field" wrong "isInvalid" prop usage should be removed',
            code: inTemplate('<mt-text-field isInvalid />'),
            output: inTemplate('<mt-text-field  />'),
            errors: ['[mt-text-field] The "isInvalid" prop is deprecated. Remove it.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-text-field" wrong "isInvalid" prop expression usage should be removed',
            code: inTemplate('<mt-text-field :isInvalid="1 == 1" />'),
            output: inTemplate('<mt-text-field  />'),
            errors: ['[mt-text-field] The "isInvalid" prop is deprecated. Remove it.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-text-field" wrong "aiBadge" prop usage should be removed',
            code: inTemplate('<mt-text-field aiBadge />'),
            output: inTemplate('<mt-text-field  />'),
            errors: ['[mt-text-field] The "aiBadge" prop is deprecated. Remove it.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-text-field" wrong "aiBadge" prop expression usage should be removed',
            code: inTemplate('<mt-text-field :aiBadge="1 == 1" />'),
            output: inTemplate('<mt-text-field  />'),
            errors: ['[mt-text-field] The "aiBadge" prop is deprecated. Remove it.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-text-field" wrong "update:value" event usage should be replaced with "update:mode-value"',
            code: inTemplate('<mt-text-field @update:value="updateValue" />'),
            output: inTemplate('<mt-text-field @update:model-value="updateValue" />'),
            errors: ['[mt-text-field] The "update:value" event is deprecated. Use "update:mode-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-text-field" wrong "base-field-mounted" event usage should be removed',
            code: inTemplate('<mt-text-field @base-field-mounted="onFieldMounted" />'),
            output: inTemplate('<mt-text-field  />'),
            errors: ['[mt-text-field] The "base-field-mounted" event is deprecated. Remove it.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-text-field" wrong "label" slot usage should be removed [shorthand syntax]',
            code: inTemplate(`<mt-text-field>
    <template #label>
        My Label
    </template>
</mt-text-field>`),
            output: inTemplate(`<mt-text-field>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-text-field>`),
            errors: ['[mt-text-field] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-text-field" wrong "label" slot usage should be removed [v-slot syntax]',
            code: inTemplate(`<mt-text-field>
    <template v-slot:label>
        My Label
    </template>
</mt-text-field>`),
            output: inTemplate(`<mt-text-field>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-text-field>`),
            errors: ['[mt-text-field] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
    ],
});
