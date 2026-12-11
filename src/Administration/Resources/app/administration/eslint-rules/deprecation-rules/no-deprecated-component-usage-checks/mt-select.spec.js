/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-select', {
    valid: [
        {
            name: '"sw-select-field" usage is allowed',
            code: inTemplate('<sw-select-field />'),
        },
        {
            name: '"mt-select" fix already applied for: wrong "default" slot usage. Should be replaced with prop "options" [without declaration]',
            code: inTemplate(`<mt-select>
    <!-- TODO Codemod: Remove the "default" slot and use the "options" prop instead -->
    <option value="optionA">Option A</option>
    <option value="optionB">Option B</option>
</mt-select>`),
        },
        {
            name: '"mt-select" fix already applied for: wrong "default" slot usage. Should be replaced with prop "options" [short syntax]',
            code: inTemplate(`<mt-select>
    <!-- TODO Codemod: Remove the "default" slot and use the "options" prop instead -->
    <template #default>
        <option value="optionA">Option A</option>
        <option value="optionB">Option B</option>
    </template>
</mt-select>`),
        },
        {
            name: '"mt-select" fix already applied for: wrong "label" slot usage. Should be replaced with prop "label" [short syntax]',
            code: `
            <template>
                <mt-select>
                    <!-- TODO Codemod: Remove the "label" slot and use the "label" prop instead -->
<template #label>
                        My Label
                    </template>
                </mt-select>
            </template>`,
        },
    ],
    invalid: [
        {
            name: '"mt-select" wrong "value" prop usage should be replaced with "model-value"',
            code: inTemplate('<mt-select value="optionA" />'),
            output: inTemplate('<mt-select model-value="optionA" />'),
            errors: ['[mt-select] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-select" wrong "value" prop usage should be replaced with "model-value" [expression]',
            code: inTemplate('<mt-select :value="myValue" />'),
            output: inTemplate('<mt-select :model-value="myValue" />'),
            errors: ['[mt-select] The "value" prop is deprecated. Use "model-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-select" wrong "v-model:value" binding usage should be replaced with "v-model"',
            code: inTemplate('<mt-select v-model:value="myValue" />'),
            output: inTemplate('<mt-select v-model="myValue" />'),
            errors: ['[mt-select] The "v-model:value" binding is deprecated. Use "v-model" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-select" wrong "aside" prop usage. It was removed without a replacement',
            code: inTemplate('<mt-select aside />'),
            output: inTemplate('<mt-select  />'),
            errors: ['[mt-select] The "aside" prop was removed without a replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-select" wrong "aside" prop usage. It was removed without a replacement [expression]',
            code: inTemplate('<mt-select aside="true" />'),
            output: inTemplate('<mt-select  />'),
            errors: ['[mt-select] The "aside" prop was removed without a replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-select" wrong "aside" prop usage. It was removed without a replacement [expression binding]',
            code: inTemplate('<mt-select :aside="true" />'),
            output: inTemplate('<mt-select  />'),
            errors: ['[mt-select] The "aside" prop was removed without a replacement.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-select" wrong "default" slot usage. Should be replaced with prop "options" [without declaration]',
            code: inTemplate(`<mt-select>
    <option value="optionA">Option A</option>
    <option value="optionB">Option B</option>
</mt-select>`),
            output: `
            <template>
                <mt-select>
                    <!-- TODO Codemod: Remove the "default" slot and use the "options" prop instead -->
<option value="optionA">Option A</option>
                    <option value="optionB">Option B</option>
                </mt-select>
            </template>`,
            errors: ['[mt-select] The "default" slot is deprecated. Use the "options" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-select" wrong "default" slot usage. Should be replaced with prop "options" [short syntax]',
            code: inTemplate(`<mt-select>
    <template #default>
        <option value="optionA">Option A</option>
        <option value="optionB">Option B</option>
    </template>
</mt-select>`),
            output: `
            <template>
                <mt-select>
                    <!-- TODO Codemod: Remove the "default" slot and use the "options" prop instead -->
<template #default>
                        <option value="optionA">Option A</option>
                        <option value="optionB">Option B</option>
                    </template>
                </mt-select>
            </template>`,
            errors: ['[mt-select] The "default" slot is deprecated. Use the "options" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-select" wrong "label" slot usage. Should be replaced with prop "label" [short syntax]',
            code: inTemplate(`<mt-select>
    <template #label>
        My Label
    </template>
</mt-select>`),
            output: `
            <template>
                <mt-select>
                    <!-- TODO Codemod: Remove the "label" slot and use the "label" prop instead -->
<template #label>
                        My Label
                    </template>
                </mt-select>
            </template>`,
            errors: ['[mt-select] The "label" slot is deprecated. Use the "label" prop instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-select" event "update:value" was renamed to "update:mode-value"',
            code: inTemplate('<mt-select @update:value="onUpdateValue" />'),
            output: inTemplate('<mt-select @update:model-value="onUpdateValue" />'),
            errors: ['[mt-select] The "update:value" event is deprecated. Use "update:mode-value" instead.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-select" event "update:value" was renamed to "update:mode-value" [long syntax]',
            code: inTemplate('<mt-select v-on:update:value="onUpdateValue" />'),
            output: inTemplate('<mt-select v-on:update:model-value="onUpdateValue" />'),
            errors: ['[mt-select] The "update:value" event is deprecated. Use "update:mode-value" instead.'],
            checkDisableFix: true,
        },
    ],
});
