/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-url-field', {
    valid: [
        {
            name: '"sw-url-field" usage is allowed',
            code: inTemplate('<sw-url-field />'),
        },
    ],
    invalid: [
        {
            name: '"mt-url-field" wrong "value" prop usage should be replaced with "model-value"',
            code: inTemplate('<mt-url-field value="Hello World" />'),
            output: inTemplate('<mt-url-field model-value="Hello World" />'),
            errors: ['[mt-url-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-url-field" wrong "value" prop usage should be replaced with "model-value" [expression]',
            code: inTemplate('<mt-url-field :value="myValue" />'),
            output: inTemplate('<mt-url-field :model-value="myValue" />'),
            errors: ['[mt-url-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-url-field" wrong "v-model:value" usage should be replaced with default v-model',
            code: inTemplate('<mt-url-field v-model:value="myValue" />'),
            output: inTemplate('<mt-url-field v-model="myValue" />'),
            errors: ['[mt-url-field] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-url-field" wrong "update:value" event usage should be replaced with "update:mode-value"',
            code: inTemplate('<mt-url-field @update:value="updateValue" />'),
            output: inTemplate('<mt-url-field @update:model-value="updateValue" />'),
            errors: ['[mt-url-field] The "update:value" event is deprecated. Use "update:mode-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-url-field" wrong "label" slot usage should be removed [shorthand syntax]',
            code: inTemplate(`<mt-url-field>
    <template #label>
        My Label
    </template>
</mt-url-field>`),
            output: inTemplate(`<mt-url-field>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-url-field>`),
            errors: ['[mt-url-field] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-url-field" wrong "label" slot usage should be removed [v-slot syntax]',
            code: inTemplate(`<mt-url-field>
    <template v-slot:label>
        My Label
    </template>
</mt-url-field>`),
            output: inTemplate(`<mt-url-field>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  My Label  -->
</mt-url-field>`),
            errors: ['[mt-url-field] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-url-field" wrong "hint" slot usage should be removed [shorthand syntax]',
            code: inTemplate(`<mt-url-field>
    <template #hint>
        My Hint
    </template>
</mt-url-field>`),
            output: inTemplate(`<mt-url-field>
    <!-- Slot "hint" was removed without replacement. Previous value was:  My Hint  -->
</mt-url-field>`),
            errors: ['[mt-url-field] The "hint" slot is deprecated.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-url-field" wrong "hint" slot usage should be removed [v-slot syntax]',
            code: inTemplate(`<mt-url-field>
    <template v-slot:hint>
        My Hint
    </template>
</mt-url-field>`),
            output: inTemplate(`<mt-url-field>
    <!-- Slot "hint" was removed without replacement. Previous value was:  My Hint  -->
</mt-url-field>`),
            errors: ['[mt-url-field] The "hint" slot is deprecated.'],
            checkDisableFix: true,
        },
    ],
});

// mt-url-field has no "size" and "isInvalid" checks like mt-text-field. These cases expect them but were never run,
// so they stay skipped to document the gap.
// eslint-disable-next-line jest/no-disabled-tests -- documents checks that mt-url-field doesn't have
describe.skip('not implemented', () => {
    testComponent('mt-url-field', {
        valid: [],
        invalid: [
            {
                name: '"mt-url-field" wrong "size" prop "medium" usage should be replaced with "default"',
                code: inTemplate('<mt-url-field size="medium" />'),
                output: inTemplate('<mt-url-field size="default" />'),
                errors: ['[mt-url-field] The "size" prop value "medium" is deprecated. Use "default" instead.'],
                checkDisableFix: true,
            },
            {
                name: '"mt-url-field" wrong "isInvalid" prop usage should be removed',
                code: inTemplate('<mt-url-field isInvalid />'),
                output: inTemplate('<mt-url-field  />'),
                errors: ['[mt-url-field] The "isInvalid" prop is deprecated. Remove it.'],
                checkDisableFix: true,
            },
            {
                name: '"mt-url-field" wrong "isInvalid" prop expression usage should be removed',
                code: inTemplate('<mt-url-field :isInvalid="1 == 1" />'),
                output: inTemplate('<mt-url-field  />'),
                errors: ['[mt-url-field] The "isInvalid" prop is deprecated. Remove it.'],
                checkDisableFix: true,
            },
        ],
    });
});
