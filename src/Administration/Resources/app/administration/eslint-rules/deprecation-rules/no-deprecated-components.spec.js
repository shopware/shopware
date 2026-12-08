/**
 * @sw-package framework
 */

const { RuleTester } = require('eslint');
const rule = require('./no-deprecated-components');

const twig = (tag) => `\n<template>\n    ${tag}\n</template>`;
const indentedTwig = (tag) => `\n            <template>\n                ${tag}\n            </template>`;
const converted = (component, tag) =>
    twig(`<!-- TODO Codemod: Converted from ${component} - please check if everything works correctly -->\n    ${tag}`);
const deprecated = (component, replacement) => `"${component}" is deprecated. Please use "${replacement}" instead.`;
const DATA_GRID_COMMENT = '<!-- TODO Codemod: This component need to be manually replaced with mt-data-table -->';

const ALLOWED = [
    '<mt-button>Hello</mt-button>',
    '<mt-colorpicker>Hello</mt-colorpicker>',
    '<mt-icon>Hello</mt-icon>',
    '<mt-text-field />',
    '<mt-loader />',
    '<mt-tabs />',
    '<mt-checkbox />',
    '<mt-textarea />',
    '<mt-banner />',
    '<mt-email-field />',
    '<mt-url-field />',
    '<mt-select />',
    '<mt-skeleton-bar />',
    '<mt-switch />',
    '<mt-number-field />',
    '<mt-password-field />',
    '<mt-progress-bar />',
    '<mt-data-table />',
    '<mt-floating-ui />',
];

/** `[component, replacement, tag]`: each tag is converted by renaming it. */
const CONVERSIONS = [
    ['sw-button', 'mt-button', '<sw-button>Hello</sw-button>'],
    ['sw-icon', 'mt-icon', '<sw-icon name="regular-times-s" />'],
    ['sw-card', 'mt-card', '<sw-card>Hello</sw-card>'],
    ['sw-text-field', 'mt-text-field', '<sw-text-field />'],
    ['sw-colorpicker', 'mt-colorpicker', '<sw-colorpicker />'],
    ['sw-switch-field', 'mt-switch', '<sw-switch-field>Hello</sw-switch-field>'],
    ['sw-number-field', 'mt-number-field', '<sw-number-field />'],
    ['sw-loader', 'mt-loader', '<sw-loader />'],
    ['sw-checkbox-field', 'mt-checkbox', '<sw-checkbox-field />'],
    ['sw-tabs', 'mt-tabs', '<sw-tabs />'],
    ['sw-textarea-field', 'mt-textarea', '<sw-textarea-field />'],
    ['sw-select-field', 'mt-select', '<sw-select-field />'],
    ['sw-alert', 'mt-banner', '<sw-alert>Hello</sw-alert>'],
    ['sw-email-field', 'mt-email-field', '<sw-email-field />'],
    ['sw-skeleton-bar', 'mt-skeleton-bar', '<sw-skeleton-bar />'],
    ['sw-password-field', 'mt-password-field', '<sw-password-field />'],
    ['sw-url-field', 'mt-url-field', '<sw-url-field />'],
    ['sw-progress-bar', 'mt-progress-bar', '<sw-progress-bar />'],
    ['sw-popover', 'mt-floating-ui', '<sw-popover />'],
];

const SW_BUTTON = {
    filename: 'test.html.twig',
    code: twig('<sw-button>Hello</sw-button>'),
    output: converted('sw-button', '<mt-button>Hello</mt-button>'),
    errors: [{ message: deprecated('sw-button', 'mt-button') }],
};

new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2015 } }).run(
    'no-deprecated-components',
    rule,
    {
        valid: [
            { name: 'Empty file', filename: 'test.html.twig', code: '' },
            ...ALLOWED.map((tag) => ({
                name: `"${tag.slice(1, tag.search(/[ >]/))}" usage is allowed`,
                filename: 'test.html.twig',
                code: indentedTwig(tag),
            })),
            {
                name: '"sw-data-grid" usage is not allowed',
                filename: 'test.html.twig',
                code: `\n<template>\n    ${DATA_GRID_COMMENT}\n    <sw-data-grid />\n</template>`,
            },
            {
                // RuleTester ignores `output` and `errors` of valid cases
                ...SW_BUTTON,
                name: '"sw-button" usage is allowed when not in the activatedComponents list',
                options: [{ fix: true, activatedComponents: ['sw-icon'] }],
            },
        ],
        invalid: [
            {
                ...SW_BUTTON,
                name: '"sw-button" usage is not allowed when in the activatedComponents list',
                options: [{ fix: true, activatedComponents: ['sw-button'] }],
            },
            ...CONVERSIONS.flatMap(([component, replacement, tag]) => [
                {
                    name: `"${component}" usage is not allowed`,
                    filename: 'test.html.twig',
                    code: twig(tag),
                    output: converted(component, tag.replaceAll(component, replacement)),
                    errors: [{ message: deprecated(component, replacement) }],
                },
                {
                    name: `"${component}" usage is not allowed [disableFix]`,
                    filename: 'test.html.twig',
                    options: [{ fix: false }],
                    code: twig(tag),
                    errors: [{ message: deprecated(component, replacement) }],
                },
            ]),
            {
                name: '"sw-data-grid" usage is not allowed',
                filename: 'test.html.twig',
                code: twig('<sw-data-grid />'),
                output: twig(`${DATA_GRID_COMMENT}\n    <sw-data-grid />`),
                errors: [{ message: deprecated('sw-data-grid', 'mt-data-table') }],
            },
            {
                name: '"sw-data-grid" usage is not allowed [disableFix]',
                filename: 'test.html.twig',
                options: [{ fix: false }],
                code: twig('<sw-data-grid />'),
                errors: [{ message: deprecated('sw-data-grid', 'mt-data-table') }],
            },
        ],
    },
);
