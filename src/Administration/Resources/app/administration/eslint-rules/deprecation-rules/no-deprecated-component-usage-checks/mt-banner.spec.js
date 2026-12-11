/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-banner', {
    valid: [
        {
            name: '"sw-alert" usage is allowed',
            code: inTemplate('<sw-alert />'),
        },
    ],
    invalid: [
        {
            name: '"mt-banner" wrong "notificationIndex" prop usage should be replaced with "bannerIndex"',
            code: inTemplate('<mt-banner notificationIndex="1" />'),
            output: inTemplate('<mt-banner bannerIndex="1" />'),
            errors: ['[mt-banner] The "notificationIndex" prop is deprecated. Use "bannerIndex" instead.'],
        },
        {
            name: '"mt-banner" wrong "appearance" prop usage should be removed',
            code: inTemplate('<mt-banner appearance="foobar" />'),
            output: inTemplate('<mt-banner  />'),
            errors: ['[mt-banner] The "appearance" prop is deprecated. Remove it.'],
        },
        {
            name: '"mt-banner" wrong "showIcon" prop usage should be removed',
            code: inTemplate('<mt-banner showIcon />'),
            output: inTemplate('<mt-banner  />'),
            errors: ['[mt-banner] The "showIcon" prop is deprecated. Use "hideIcon" instead.'],
        },
        {
            name: '"mt-banner" wrong "showIcon" prop usage with condition should be replaced with "hideIcon"',
            code: inTemplate('<mt-banner showIcon="condition" />'),
            output: inTemplate('<mt-banner hide-icon="!(condition)" />'),
            errors: ['[mt-banner] The "showIcon" prop is deprecated. Use "hideIcon" instead.'],
        },
        {
            name: '"mt-banner" wrong "variant" prop usage with value "warning" should be replaced with "attention"',
            code: inTemplate('<mt-banner variant="warning" />'),
            output: inTemplate('<mt-banner variant="attention" />'),
            errors: ['[mt-banner] The value "warning" for prop "variant" is deprecated. Use "attention" instead.'],
        },
        {
            name: '"mt-banner" wrong "variant" prop usage with value "error" should be replaced with "critical"',
            code: inTemplate('<mt-banner variant="error" />'),
            output: inTemplate('<mt-banner variant="critical" />'),
            errors: ['[mt-banner] The value "error" for prop "variant" is deprecated. Use "critical" instead.'],
        },
        {
            name: '"mt-banner" wrong "variant" prop usage with value "success" should be replaced with "positive"',
            code: inTemplate('<mt-banner variant="success" />'),
            output: inTemplate('<mt-banner variant="positive" />'),
            errors: ['[mt-banner] The value "success" for prop "variant" is deprecated. Use "positive" instead.'],
        },
        {
            name: '"mt-banner" deprecated "actions" slot usage should be removed',
            code: inTemplate(`<mt-banner>
    <template #actions>
        <sw-button />
    </template>
</mt-banner>`),
            output: inTemplate(`<mt-banner>
    <!-- Slot "actions" was removed and has no replacement. -->
</mt-banner>`),
            errors: ['[mt-banner] The "actions" slot is deprecated. Remove it.'],
        },
        {
            name: '"mt-banner" deprecated "actions" slot usage should be removed [v-slot syntax]',
            code: inTemplate(`<mt-banner>
    <template v-slot:actions>
        <sw-button />
    </template>
</mt-banner>`),
            output: inTemplate(`<mt-banner>
    <!-- Slot "actions" was removed and has no replacement. -->
</mt-banner>`),
            errors: ['[mt-banner] The "actions" slot is deprecated. Remove it.'],
        },
    ],
});
