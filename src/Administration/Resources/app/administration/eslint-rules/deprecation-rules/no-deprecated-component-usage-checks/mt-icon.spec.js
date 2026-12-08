/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-icon', {
    valid: [
        {
            name: '"sw-icon" usage is allowed',
            code: inTemplate('<sw-icon  name="regular-times-s"/>'),
        },
    ],
    invalid: [
        {
            name: '"mt-icon" wrong "small" prop usage should be replaced with size prop with value 16px',
            code: inTemplate('<mt-icon name="regular-times-s" small />'),
            output: inTemplate('<mt-icon name="regular-times-s" size="16px" />'),
            errors: ['[mt-icon] The "small" prop is deprecated. Please use the "size" prop with value "16px" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-icon" wrong "small" prop usage should be replaced with size prop with value 16px [nested]',
            code: inTemplate(`<mt-icon
    name="regular-times-s"
    small
/>`),
            output: inTemplate(`<mt-icon
    name="regular-times-s"
    size="16px"
/>`),
            errors: ['[mt-icon] The "small" prop is deprecated. Please use the "size" prop with value "16px" instead.'],
        },
        {
            name: '"mt-icon" wrong "small" prop usage should be removed when size prop already exists',
            code: inTemplate('<mt-icon name="regular-times-s" small size="32px" />'),
            output: inTemplate('<mt-icon name="regular-times-s"  size="32px" />'),
            errors: ['[mt-icon] The "small" prop is deprecated. Please use the "size" prop with value "16px" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-icon" wrong "small" prop with value inside (e.g. "true") usage should be replaced with size prop with value 16px',
            code: inTemplate('<mt-icon name="regular-times-s" :small="true" />'),
            output: inTemplate('<mt-icon name="regular-times-s" size="16px" />'),
            errors: ['[mt-icon] The "small" prop is deprecated. Please use the "size" prop with value "16px" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-icon" wrong "small" prop with value inside (e.g. "true") usage should be removed when size prop already exists',
            code: inTemplate('<mt-icon name="regular-times-s" :small="true" size="42px" />'),
            output: inTemplate('<mt-icon name="regular-times-s"  size="42px" />'),
            errors: ['[mt-icon] The "small" prop is deprecated. Please use the "size" prop with value "16px" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-icon" wrong "large" prop usage should be replaced with size prop with value 32px',
            code: inTemplate('<mt-icon name="regular-times-s" large />'),
            output: inTemplate('<mt-icon name="regular-times-s" size="32px" />'),
            errors: ['[mt-icon] The "large" prop is deprecated. Please use the "size" prop with value "32px" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-icon" wrong "large" prop usage should be replaced with size prop with value 32px [nested]',
            code: inTemplate(`<mt-icon
    name="regular-times-s"
    large
/>`),
            output: inTemplate(`<mt-icon
    name="regular-times-s"
    size="32px"
/>`),
            errors: ['[mt-icon] The "large" prop is deprecated. Please use the "size" prop with value "32px" instead.'],
        },
        {
            name: '"mt-icon" wrong "large" prop usage should be removed when size prop already exists',
            code: inTemplate('<mt-icon name="regular-times-s" large size="42px" />'),
            output: inTemplate('<mt-icon name="regular-times-s"  size="42px" />'),
            errors: ['[mt-icon] The "large" prop is deprecated. Please use the "size" prop with value "32px" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-icon" wrong "large" prop with value inside (e.g. "true") usage should be replaced with size prop with value 32px',
            code: inTemplate('<mt-icon name="regular-times-s" :large="true" />'),
            output: inTemplate('<mt-icon name="regular-times-s" size="32px" />'),
            errors: ['[mt-icon] The "large" prop is deprecated. Please use the "size" prop with value "32px" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-icon" wrong "large" prop with value inside (e.g. "true") usage should be removed when size prop already exists',
            code: inTemplate('<mt-icon name="regular-times-s" :large="true" size="42px" />'),
            output: inTemplate('<mt-icon name="regular-times-s"  size="42px" />'),
            errors: ['[mt-icon] The "large" prop is deprecated. Please use the "size" prop with value "32px" instead.'],
            checkDisableFix: true,
        },
    ],
});
