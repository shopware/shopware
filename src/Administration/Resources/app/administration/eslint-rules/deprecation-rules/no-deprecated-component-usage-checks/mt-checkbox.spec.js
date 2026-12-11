/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-checkbox', {
    valid: [
        {
            name: '"sw-checkbox-field" usage is allowed',
            code: inTemplate('<sw-checkbox-field />'),
        },
        {
            name: '"mt-checkbox" with "v-model:checked" is still allowed until the mass migration',
            code: inTemplate('<mt-checkbox v-model:checked="isCheckedValue" />'),
        },
        {
            name: '"mt-checkbox" with plain "v-model" is allowed',
            code: inTemplate('<mt-checkbox v-model="isCheckedValue" />'),
        },
    ],
    invalid: [
        {
            name: '"mt-checkbox" wrong "value" prop usage should be reported',
            code: inTemplate('<mt-checkbox value="yes" />'),
            output: null,
            errors: ['[mt-checkbox] The "value" prop is deprecated. Use "v-model" instead.'],
        },
        {
            name: '"mt-checkbox" wrong "value" prop usage should be reported [expression]',
            code: inTemplate('<mt-checkbox :value="myValue" />'),
            output: null,
            errors: ['[mt-checkbox] The "value" prop is deprecated. Use "v-model" instead.'],
        },
        {
            name: '"mt-checkbox" wrong slot "hint" usage. Was removed without replacement',
            code: inTemplate(`<mt-checkbox>
    <template v-slot:hint>
        Hello Shopware
    </template>
</mt-checkbox>`),
            output: inTemplate(`<mt-checkbox>
    <!-- Slot "hint" was removed and should be replaced with "label" prop. Previous value was:  Hello Shopware  -->
</mt-checkbox>`),
            errors: ['[mt-checkbox] The "hint" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-checkbox" wrong slot "hint" usage. Was removed without replacement [shorthandSyntax]',
            code: inTemplate(`<mt-checkbox>
    <template #hint>
        Hello Shopware
    </template>
</mt-checkbox>`),
            output: inTemplate(`<mt-checkbox>
    <!-- Slot "hint" was removed and should be replaced with "label" prop. Previous value was:  Hello Shopware  -->
</mt-checkbox>`),
            errors: ['[mt-checkbox] The "hint" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-checkbox" wrong property "id" usage should be removed without replacement',
            code: inTemplate('<mt-checkbox id="checkbox-id" />'),
            output: inTemplate('<mt-checkbox  />'),
            errors: ['[mt-checkbox] The "id" prop is deprecated. Remove it without replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-checkbox" wrong property "id" usage should be removed without replacement [expression]',
            code: inTemplate('<mt-checkbox :id="checkboxId" />'),
            output: inTemplate('<mt-checkbox  />'),
            errors: ['[mt-checkbox] The "id" prop is deprecated. Remove it without replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-checkbox" wrong property "ghostValue" usage should be removed without replacement',
            code: inTemplate('<mt-checkbox ghostValue="yes" />'),
            output: inTemplate('<mt-checkbox  />'),
            errors: ['[mt-checkbox] The "ghostValue" prop is deprecated. Remove it without replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-checkbox" wrong property "ghostValue" usage should be removed without replacement [expression]',
            code: inTemplate('<mt-checkbox :ghostValue="yes" />'),
            output: inTemplate('<mt-checkbox  />'),
            errors: ['[mt-checkbox] The "ghostValue" prop is deprecated. Remove it without replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-checkbox" wrong property "partlyChecked" usage should be replaced with "partial"',
            code: inTemplate('<mt-checkbox partlyChecked />'),
            output: inTemplate('<mt-checkbox partial />'),
            errors: ['[mt-checkbox] The "partlyChecked" prop is deprecated. Use "partial" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-checkbox" wrong property "partlyChecked" usage should be replaced with "partial" [expression]',
            code: inTemplate('<mt-checkbox :partlyChecked="isChecked" />'),
            output: inTemplate('<mt-checkbox :partial="isChecked" />'),
            errors: ['[mt-checkbox] The "partlyChecked" prop is deprecated. Use "partial" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-checkbox" wrong property "padded" usage should be removed without replacement',
            code: inTemplate('<mt-checkbox padded />'),
            output: inTemplate('<mt-checkbox  />'),
            errors: ['[mt-checkbox] The "padded" prop is deprecated. Remove it without replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-checkbox" wrong event "update:value" usage should be replaced with "update:modelValue"',
            code: inTemplate('<mt-checkbox @update:value="updateValue" />'),
            output: inTemplate('<mt-checkbox @update:modelValue="updateValue" />'),
            errors: ['[mt-checkbox] The "update:value" event is deprecated. Use "update:modelValue" instead.'],
            checkDisableFix: true,
        },
    ],
});
