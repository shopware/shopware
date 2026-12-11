/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-card', {
    valid: [
        {
            name: '"sw-card" usage is allowed',
            code: inTemplate('<sw-card>Hello World</sw-card>'),
        },
    ],
    invalid: [
        {
            name: '"mt-card" wrong "ai-badge" attribute usage',
            code: inTemplate('<mt-card ai-badge>Hello World</mt-card>'),
            output: inTemplate(`<mt-card >
    <slot name="title"><sw-ai-copilot-badge /></slot>
    Hello World</mt-card>`),
            errors: ['[mt-card] The "ai-badge" prop is deprecated. Please use the AI badge directly in the slot.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-card" wrong "ai-badge" attribute usage [with bind]',
            code: inTemplate('<mt-card :ai-badge="1 == 1">Hello World</mt-card>'),
            output: inTemplate(`<mt-card >
    <slot name="title"><sw-ai-copilot-badge v-if="1 == 1" /></slot>
    Hello World</mt-card>`),
            errors: ['[mt-card] The "ai-badge" prop is deprecated. Please use the AI badge directly in the slot.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-card" wrong "content-padding" attribute usage',
            code: inTemplate('<mt-card content-padding>Hello World</mt-card>'),
            output: inTemplate('<mt-card >Hello World</mt-card>'),
            errors: ['[mt-card] The "content-padding" prop was removed.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-card" wrong "content-padding" attribute usage [with bind]',
            code: inTemplate('<mt-card :content-padding="1 == 1">Hello World</mt-card>'),
            output: inTemplate('<mt-card >Hello World</mt-card>'),
            errors: ['[mt-card] The "content-padding" prop was removed.'],
            checkDisableFix: true,
        },
    ],
});
