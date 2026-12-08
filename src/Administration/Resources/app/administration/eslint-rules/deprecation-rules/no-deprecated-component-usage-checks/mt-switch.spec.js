/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-switch', {
    valid: [
        {
            name: '"sw-switch-field" usage is allowed',
            code: `
            <template>
                <sw-switch-field></sw-switch-field>
            </template>
        `,
        },
    ],
    invalid: [
        {
            name: '"mt-switch" wrong "noMarginTop" prop usage should be replaced with "removeTopMargin"',
            code: inTemplate('<mt-switch noMarginTop />'),
            output: inTemplate('<mt-switch removeTopMargin />'),
            errors: ['[mt-switch] The "noMarginTop" prop is removed. Use "removeTopMargin" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "noMarginTop" prop usage should be replaced with "removeTopMargin" [bindUsage]',
            code: inTemplate('<mt-switch :noMarginTop="true" />'),
            output: inTemplate('<mt-switch :removeTopMargin="true" />'),
            errors: ['[mt-switch] The "noMarginTop" prop is removed. Use "removeTopMargin" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "size" prop usage. Should be removed.',
            code: inTemplate('<mt-switch size="small" />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "size" prop is removed with no replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "size" prop usage. Should be removed. [noSelfClosing]',
            code: inTemplate('<mt-switch size="small">Test</mt-switch>'),
            output: inTemplate('<mt-switch >Test</mt-switch>'),
            errors: ['[mt-switch] The "size" prop is removed with no replacement.'],
        },
        {
            name: '"mt-switch" wrong "size" prop usage. Should be removed. [withoutBinding]',
            code: inTemplate('<mt-switch size />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "size" prop is removed with no replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "size" prop usage. Should be removed. [expression]',
            code: inTemplate('<mt-switch :size="mySize" />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "size" prop is removed with no replacement.'],
        },
        {
            name: '"mt-switch" wrong "id" prop usage. Should be removed.',
            code: inTemplate('<mt-switch id="example-identifier" />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "id" prop is removed with no replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "id" prop usage. Should be removed. [withoutBinding]',
            code: inTemplate('<mt-switch id />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "id" prop is removed with no replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "id" prop usage. Should be removed. [expression]',
            code: inTemplate('<mt-switch :id="myId" />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "id" prop is removed with no replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong v-model "value" usage. Should be replaced with "v-model"',
            code: inTemplate('<mt-switch v-model:value="myExampleValue" />'),
            output: inTemplate('<mt-switch v-model="myExampleValue" />'),
            errors: ['[mt-switch] The "value" prop is removed. Use "v-model" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "value" prop usage. Should be replaced with "model-value".',
            code: inTemplate('<mt-switch value="true" />'),
            output: inTemplate('<mt-switch model-value="true" />'),
            errors: ['[mt-switch] The "value" prop is removed. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "value" prop usage. Should be replaced with "model-value". [expression]',
            code: inTemplate('<mt-switch :value="myValue" />'),
            output: inTemplate('<mt-switch :model-value="myValue" />'),
            errors: ['[mt-switch] The "value" prop is removed. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "value" prop usage. Should be replaced with "model-value". [withoutBinding]',
            code: inTemplate('<mt-switch value />'),
            output: inTemplate('<mt-switch model-value />'),
            errors: ['[mt-switch] The "value" prop is removed. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "ghostValue" prop usage. Should be removed.',
            code: inTemplate('<mt-switch ghostValue="true" />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "ghostValue" prop is removed.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "ghostValue" prop usage. Should be removed. [withoutBinding]',
            code: inTemplate('<mt-switch ghostValue />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "ghostValue" prop is removed.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "ghostValue" prop usage. Should be removed. [expression]',
            code: inTemplate('<mt-switch :ghostValue="myValue" />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "ghostValue" prop is removed.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "padded" prop usage. Should be removed.',
            code: inTemplate('<mt-switch padded="true" />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "padded" prop is removed.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "padded" prop usage. Should be removed. [withoutBinding]',
            code: inTemplate('<mt-switch padded />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "padded" prop is removed.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "padded" prop usage. Should be removed. [expression]',
            code: inTemplate('<mt-switch :padded="myValue" />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "padded" prop is removed.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "partlyChecked" prop usage. Should be removed.',
            code: inTemplate('<mt-switch partlyChecked="true" />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "partlyChecked" prop is removed.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "partlyChecked" prop usage. Should be removed. [withoutBinding]',
            code: inTemplate('<mt-switch partlyChecked />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "partlyChecked" prop is removed.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "partlyChecked" prop usage. Should be removed. [expression]',
            code: inTemplate('<mt-switch :partlyChecked="myValue" />'),
            output: inTemplate('<mt-switch  />'),
            errors: ['[mt-switch] The "partlyChecked" prop is removed.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "label" slot usage. Should be replaced with "label" prop. [shorthandSyntax]',
            code: inTemplate(`<mt-switch>
    <template #label>
        Foobar
    </template>
</mt-switch>`),
            output: inTemplate(`<mt-switch>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  Foobar  -->
</mt-switch>`),
            errors: ['[mt-switch] The "label" slot is removed. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "label" slot usage. Should be replaced with "label" prop.',
            code: inTemplate(`<mt-switch>
    <template v-slot:label>
        Foobar
    </template>
</mt-switch>`),
            output: inTemplate(`<mt-switch>
    <!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was:  Foobar  -->
</mt-switch>`),
            errors: ['[mt-switch] The "label" slot is removed. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "hint" slot usage. Should be removed. [shorthandSyntax]',
            code: inTemplate(`<mt-switch>
    <template #hint>
        Foobar
    </template>
</mt-switch>`),
            output: inTemplate(`<mt-switch>
    <!-- Slot "hint" was removed with no replacement. -->
</mt-switch>`),
            errors: ['[mt-switch] The "hint" slot is removed with no replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-switch" wrong "hint" slot usage. Should be removed.',
            code: inTemplate(`<mt-switch>
    <template v-slot:hint>
        Foobar
    </template>
</mt-switch>`),
            output: inTemplate(`<mt-switch>
    <!-- Slot "hint" was removed with no replacement. -->
</mt-switch>`),
            errors: ['[mt-switch] The "hint" slot is removed with no replacement.'],
            checkDisableFix: true,
        },
    ],
});
