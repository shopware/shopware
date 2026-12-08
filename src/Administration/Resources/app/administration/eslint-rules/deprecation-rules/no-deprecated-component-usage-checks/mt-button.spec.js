/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-button', {
    valid: [
        {
            name: '"mt-button" usage is allowed',
            code: inTemplate('<mt-button variant="primary">Hello</mt-button>'),
        },
        {
            name: '"sw-button" usage is allowed',
            code: inTemplate('<sw-button>Hello</sw-button>'),
        },
        {
            name: '"mt-button" new ghost prop usage is allowed',
            code: inTemplate('<mt-button variant="primary" ghost>Hello</mt-button>'),
        },
        {
            name: 'Ignore wrong "sw-button" usage with old variant prop "ghost"',
            code: inTemplate('<sw-button variant="ghost">Hello</sw-button>'),
        },
        {
            name: '"mt-button" variant shouldn\'t be replaced with "secondary" when it is binded',
            code: inTemplate('<mt-button :variant="dynamicVariant">Hello</mt-button>'),
        },
    ],
    invalid: [
        {
            name: '"mt-button" wrong ghost prop usage',
            code: inTemplate('<mt-button variant="ghost">Hello</mt-button>'),
            output: inTemplate('<mt-button variant="primary" ghost>Hello</mt-button>'),
            errors: [
                '[mt-button] The "variant" prop with value "ghost" is deprecated. Please use the "primary" prop in combination with "ghost" prop instead.',
            ],
            checkDisableFix: true,
        },
        {
            name: '"mt-button" wrong danger prop usage in variant',
            code: inTemplate('<mt-button variant="danger">Hello</mt-button>'),
            output: inTemplate('<mt-button variant="critical">Hello</mt-button>'),
            errors: [
                '[mt-button] The "variant" prop with value "danger" is deprecated. Please use the "critical" prop instead.',
            ],
            checkDisableFix: true,
        },
        {
            name: '"mt-button" wrong ghost-danger prop usage in variant',
            code: inTemplate('<mt-button variant="ghost-danger">Hello</mt-button>'),
            output: inTemplate('<mt-button variant="critical" ghost>Hello</mt-button>'),
            errors: [
                '[mt-button] The "variant" prop with value "ghost-danger" is deprecated. Please use the "critical" prop in combination with "ghost" prop instead.',
            ],
            checkDisableFix: true,
        },
        {
            name: '"mt-button" wrong contrast prop usage in variant',
            code: inTemplate('<mt-button variant="contrast">Hello</mt-button>'),
            output: inTemplate('<mt-button variant="TODO-Codemod-Variant-Contrast-Was-Removed">Hello</mt-button>'),
            errors: ['[mt-button] The "variant" prop with value "contrast" is deprecated without replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-button" wrong contrast prop usage in variant [indented]',
            code: inTemplate(`<mt-button
    variant="contrast"
>
    Hello
</mt-button>`),
            output: inTemplate(`<mt-button
    variant="TODO-Codemod-Variant-Contrast-Was-Removed"
>
    Hello
</mt-button>`),
            errors: ['[mt-button] The "variant" prop with value "contrast" is deprecated without replacement.'],
        },
        {
            name: '"mt-button" wrong context prop usage in variant',
            code: inTemplate('<mt-button variant="context">Hello</mt-button>'),
            output: inTemplate('<mt-button variant="TODO-Codemod-Variant-Context-Was-Removed">Hello</mt-button>'),
            errors: ['[mt-button] The "variant" prop with value "context" is deprecated without replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-button" no variant defined will be replaced with secondary',
            code: inTemplate('<mt-button>Hello</mt-button>'),
            output: inTemplate('<mt-button variant="secondary">Hello</mt-button>'),
            errors: ['[mt-button] No variant defined. Please use the "secondary" prop instead.'],
        },
        {
            name: '"mt-button" no variant defined will be replaced with secondary [With more props]',
            code: inTemplate(`<mt-button
    v-tooltip.bottom="tooltipCancel"
    :disabled="isLoading"
    @click="onCancel"
>
    {{ $tc('global.default.cancel') }}
</mt-button>`),
            output: inTemplate(`<mt-button
    v-tooltip.bottom="tooltipCancel"
    :disabled="isLoading"
    @click="onCancel"
 variant="secondary">
    {{ $tc('global.default.cancel') }}
</mt-button>`),
            errors: ['[mt-button] No variant defined. Please use the "secondary" prop instead.'],
        },
        {
            name: '"mt-button" deprecated usage of "router-link" prop [string usage]',
            code: inTemplate('<mt-button variant="secondary" router-link="sw.example.link">Hello</mt-button>'),
            output: inTemplate(
                '<mt-button variant="secondary" @click="$router.push(\'sw.example.link\')">Hello</mt-button>',
            ),
            errors: ['[mt-button] The "router-link" prop is deprecated without replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-button" deprecated usage of "router-link" prop [string usage with indents]',
            code: inTemplate(`<mt-button
    router-link="sw.example.link"
    variant="secondary"
>
    Hello
</mt-button>`),
            output: inTemplate(`<mt-button
    @click="$router.push('sw.example.link')"
    variant="secondary"
>
    Hello
</mt-button>`),
            errors: ['[mt-button] The "router-link" prop is deprecated without replacement.'],
        },
        {
            name: '"mt-button" deprecated usage of "router-link" prop [bind usage]',
            code: inTemplate(
                '<mt-button variant="secondary" :router-link="{ name: \'sw.example.link\' }">Hello</mt-button>',
            ),
            output: inTemplate(
                '<mt-button variant="secondary" @click="$router.push({ name: \'sw.example.link\' })">Hello</mt-button>',
            ),
            errors: ['[mt-button] The "router-link" prop is deprecated without replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-button" deprecated usage of "router-link" prop [bind usage with indents]',
            code: inTemplate(`<mt-button
    :router-link="{ name: 'sw.example.link' }"
    variant="secondary"
>
    Hello
</mt-button>`),
            output: inTemplate(`<mt-button
    @click="$router.push({ name: 'sw.example.link' })"
    variant="secondary"
>
    Hello
</mt-button>`),
            errors: ['[mt-button] The "router-link" prop is deprecated without replacement.'],
        },
    ],
});
