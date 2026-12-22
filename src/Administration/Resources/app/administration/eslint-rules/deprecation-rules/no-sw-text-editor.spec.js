/**
 * @sw-package framework
 */

const { RuleTester } = require('eslint');
const rule = require('./no-sw-text-editor');
const components = require('./no-sw-text-editor.data');

const EDITOR = components['sw-text-editor'];
const TOOLBAR = components['sw-text-editor-toolbar'];
const LINK_MENU = components['sw-text-editor-link-menu'];
const CONVERTED = 'sw-text-editor is removed. Use mt-text-editor instead.';

const scriptTodo = (message) => `// TODO Codemod(6.8, sw-text-editor): ${message}`;
const twigTodo = (message) => `{# TODO Codemod(6.8, sw-text-editor): ${message} #}`;
const manual = (reason) => `${EDITOR} Not converted automatically because of ${reason}.`;
const droppedNote = (names) => `Converted from sw-text-editor. Removed ${names}: mt-text-editor has no replacement.`;
const OLD_BRANCH =
    'sw-text-editor is removed. Remove this tag. The mt-text-editor below replaces it and no longer needs the METEOR_TEXT_EDITOR condition.';
const template = (...lines) => ['<template>', ...lines, '</template>'].join('\n');

/**
 * Tags the rule keeps, as `[reason, tag]`: an attribute, listener, directive or content that may rely on what only
 * `sw-text-editor` or an override of it does.
 */
const UNCONVERTIBLE = [
    [
        'allow-inline-data-mapping, which becomes a custom button the component script has to provide',
        '<sw-text-editor v-model:value="element.config.content.value" :allow-inline-data-mapping="true" />',
    ],
    ['button-config, which becomes custom-buttons with CustomButton objects', '<sw-text-editor v-model:value="text" :button-config="buttons" />'],
    ['v-model without :value, which sw-text-editor does not read', '<sw-text-editor v-model="text" />'],
    ['the modifiers of v-model:value.trim', '<sw-text-editor v-model:value.trim="text" />'],
    ['v-model:content', '<sw-text-editor v-model:content="text" />'],
    ['the @blur listener', '<sw-text-editor v-model:value="text" @blur="save" />'],
    ['the @input listener', '<sw-text-editor :value="text" @input="onInput" />'],
    ['the @update:Value listener', '<sw-text-editor :value="text" @update:Value="onInput" />'],
    ['the v-on listener', '<sw-text-editor :value="text" v-on="listeners" />'],
    ['v-bind without an argument', '<sw-text-editor v-bind="editorProps" />'],
    ['a dynamic attribute name', '<sw-text-editor :[prop]="text" />'],
    ['the modifiers of :value.prop', '<sw-text-editor :value.prop="text" />'],
    ['the :Value attribute', '<sw-text-editor :Value="text" />'],
    ['the ref attribute', '<sw-text-editor ref="editor" v-model:value="text" />'],
    ['the :custom-buttons attribute', '<sw-text-editor v-model:value="text" :custom-buttons="buttons" />'],
    ['the :help-text attribute', '<sw-text-editor v-model:value="text" :help-text="helpText" />'],
    ['the required attribute', '<sw-text-editor v-model:value="text" required />'],
    ['the :VerticalAlign attribute', '<sw-text-editor v-model:value="text" :VerticalAlign="align" />'],
    ['the v-tooltip directive', '<sw-text-editor v-model:value="text" v-tooltip="tooltip" />'],
    ['more than one value binding', '<sw-text-editor v-model:value="text" :value="fallback" />'],
    ['content inside the tag', '<sw-text-editor v-model:value="text"><template #label>Text</template></sw-text-editor>'],
    ['Twig syntax in the tag', '<sw-text-editor v-model:value="text" {% if editable %}disabled{% endif %} />'],
];

/**
 * Old branches of a finished migration, as `[name, tag]`. Each is followed by `<mt-text-editor v-else>` in its test.
 */
const MIGRATED_BRANCHES = [
    ['a convertible tag', `<sw-text-editor v-if="!feature.isActive('METEOR_TEXT_EDITOR')" v-model:value="text" />`],
    ['a tag with a listener', `<sw-text-editor v-if="!feature.isActive('METEOR_TEXT_EDITOR')" v-model:value="text" @blur="save" />`],
    ['a v-else-if tag', `<sw-text-editor v-else-if="!feature.isActive('METEOR_TEXT_EDITOR')" v-model:value="text" />`],
];

/**
 * Conditional tags that are no old branch of a finished migration, as `[name, condition, next element]`.
 */
const OTHER_BRANCHES = [
    ['no mt-text-editor follows the flag condition', "!feature.isActive('METEOR_TEXT_EDITOR')", '<p v-else>{{ text }}</p>'],
    ['the mt-text-editor after it has no v-else', "!feature.isActive('METEOR_TEXT_EDITOR')", '<mt-text-editor v-model="other" />'],
    ['nothing follows the flag condition', "!feature.isActive('METEOR_TEXT_EDITOR')", ''],
    ['the condition is not negated', "feature.isActive('METEOR_TEXT_EDITOR')", '<mt-text-editor v-else v-model="text" />'],
    ['the condition reads another flag', "!feature.isActive('ACME')", '<mt-text-editor v-else v-model="text" />'],
    ['the condition reads no flag', 'editable', '<mt-text-editor v-else v-model="text" />'],
];

new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-sw-text-editor (script)', rule, {
    valid: [
        { name: 'ignores mt-text-editor', code: "Component.override('mt-text-editor', {});" },
        { name: 'ignores other components', code: "Component.override('sw-text-field', {});" },
    ],
    invalid: [
        {
            name: 'marks overrides and extensions',
            code: [
                "Component.override('sw-text-editor', {});",
                "Shopware.Component.extend('acme-link-menu', 'sw-text-editor-link-menu', {});",
            ].join('\n'),
            output: [
                scriptTodo(EDITOR),
                "Component.override('sw-text-editor', {});",
                scriptTodo(LINK_MENU),
                "Shopware.Component.extend('acme-link-menu', 'sw-text-editor-link-menu', {});",
            ].join('\n'),
            errors: [{ message: EDITOR }, { message: LINK_MENU }],
        },
    ],
});

new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('no-sw-text-editor (template)', rule, {
    valid: [
        {
            name: 'ignores mt-text-editor',
            filename: 'test.html.twig',
            code: '<template>\n    <mt-text-editor v-model="item.text" />\n</template>',
        },
    ],
    invalid: [
        {
            name: 'converts v-model:value and keeps the props both components share',
            filename: 'test.html.twig',
            code: template(
                '    <sw-text-editor',
                '        v-if="showDescription"',
                '        v-model:value="product.description"',
                '        class="acme-description"',
                '        :label="$t(\'acme.description\')"',
                '        :placeholder="placeholder"',
                '        :disabled="!acl.can(\'product.editor\')"',
                '        :error="productDescriptionError"',
                '        :isInlineEdit="true"',
                '        data-testid="acme-description"',
                '    />',
            ),
            output: template(
                '    <mt-text-editor',
                '        v-if="showDescription"',
                '        v-model="product.description"',
                '        class="acme-description"',
                '        :label="$t(\'acme.description\')"',
                '        :placeholder="placeholder"',
                '        :disabled="!acl.can(\'product.editor\')"',
                '        :error="productDescriptionError"',
                '        :isInlineEdit="true"',
                '        data-testid="acme-description"',
                '    />',
            ),
            errors: [{ message: CONVERTED }],
        },
        {
            name: 'converts :value, value and @update:value, also with an end tag and in PascalCase',
            filename: 'test.vue',
            code: template(
                '    <SwTextEditor :value="text" @update:value="onChange"></SwTextEditor>',
                '    <sw-text-editor value="<p>Hello</p>" disabled />',
            ),
            output: template(
                '    <mt-text-editor :model-value="text" @update:model-value="onChange"></mt-text-editor>',
                '    <mt-text-editor model-value="<p>Hello</p>" disabled />',
            ),
            errors: [{ message: CONVERTED }, { message: CONVERTED }],
        },
        {
            name: 'removes the props without replacement and names them in a TODO',
            filename: 'test.html.twig',
            code: template(
                '    <sw-text-editor',
                '        v-model:value="item.text"',
                '        sanitize-input',
                '        :vertical-align="verticalAlign"',
                '    />',
            ),
            output: template(
                `    ${twigTodo(droppedNote('sanitize-input, vertical-align'))}`,
                '    <mt-text-editor',
                '        v-model="item.text"',
                '    />',
            ),
            errors: [{ message: CONVERTED }],
        },
        {
            name: 'converts a removed prop right after the tag name, v-bind:value, v-for with key and modifiers of the listener',
            filename: 'test.html.twig',
            code: template(
                '    <sw-text-editor sanitize-input v-for="field in fields" :key="field.id" v-bind:value="field.text" @update:value.once="onChange"></sw-text-editor>',
                '    <sw-text-editor v-else-if="other" v-model:value="text" />',
                '    <sw-text-editor v-else v-show="visible" value="" />',
            ),
            output: template(
                `    ${twigTodo(droppedNote('sanitize-input'))}`,
                '    <mt-text-editor v-for="field in fields" :key="field.id" v-bind:model-value="field.text" @update:model-value.once="onChange"></mt-text-editor>',
                '    <mt-text-editor v-else-if="other" v-model="text" />',
                '    <mt-text-editor v-else v-show="visible" model-value="" />',
            ),
            errors: [{ message: CONVERTED }, { message: CONVERTED }, { message: CONVERTED }],
        },
        {
            // ESLint applies only one fix per position in a pass. The removal waits for the pass that can write its TODO.
            name: 'never removes props without writing their TODO in the same pass',
            filename: 'test.html.twig',
            code: template('    <sw-text-editor-toolbar :editor="editor" /><sw-text-editor v-model:value="text" sanitize-input />'),
            output: template(
                `    ${twigTodo(TOOLBAR)}`,
                '    <sw-text-editor-toolbar :editor="editor" /><sw-text-editor v-model:value="text" sanitize-input />',
            ),
            errors: [{ message: TOOLBAR }, { message: CONVERTED }],
        },
        {
            name: 'reports a converted tag with removed props until its TODO is gone',
            filename: 'test.html.twig',
            code: template(`    ${twigTodo(droppedNote('sanitize-input'))}`, '    <mt-text-editor v-model="text" />'),
            output: null,
            errors: [{ message: droppedNote('sanitize-input') }],
        },
        {
            name: 'reports a converted tag with removed props in a .vue file until its TODO is gone',
            filename: 'test.vue',
            code: template('    <!-- TODO Codemod(6.8, sw-text-editor): ' + droppedNote('sanitizeInput') + ' -->', '    <mt-text-editor v-model="text" />'),
            output: null,
            errors: [{ message: droppedNote('sanitizeInput') }],
        },
        ...UNCONVERTIBLE.map(([reason, tag]) => ({
            name: `keeps the tag with a TODO because of ${reason}`,
            filename: 'test.html.twig',
            code: template(`    ${tag}`),
            output: template(`    ${twigTodo(manual(reason))}`, `    ${tag}`),
            errors: [{ message: manual(reason) }],
        })),
        ...MIGRATED_BRANCHES.map(([name, tag]) => ({
            name: `asks to remove the old branch of a finished migration: ${name}`,
            filename: 'test.html.twig',
            code: template(`    ${tag}`, '    <mt-text-editor v-else v-model="text" />'),
            output: template(`    ${twigTodo(OLD_BRANCH)}`, `    ${tag}`, '    <mt-text-editor v-else v-model="text" />'),
            errors: [{ message: OLD_BRANCH }],
        })),
        {
            name: 'reports a marked old branch again without writing a second TODO',
            filename: 'test.html.twig',
            code: template(`    ${twigTodo(OLD_BRANCH)}`, `    ${MIGRATED_BRANCHES[0][1]}`, '    <mt-text-editor v-else v-model="text" />'),
            output: null,
            errors: [{ message: OLD_BRANCH }],
        },
        ...OTHER_BRANCHES.map(([name, condition, next]) => ({
            name: `converts a conditional tag when ${name}`,
            filename: 'test.html.twig',
            code: template(`    <sw-text-editor v-if="${condition}" v-model:value="text" />`, `    ${next}`),
            output: template(`    <mt-text-editor v-if="${condition}" v-model="text" />`, `    ${next}`),
            errors: [{ message: CONVERTED }],
        })),
        {
            name: 'reports a marked tag again without writing a second TODO',
            filename: 'test.html.twig',
            code: template(`    ${twigTodo(manual('the @blur listener'))}`, '    <sw-text-editor v-model:value="text" @blur="save" />'),
            output: null,
            errors: [{ message: manual('the @blur listener') }],
        },
        {
            name: 'marks the sub-component tags',
            filename: 'test.html.twig',
            code: template('    <sw-text-editor-toolbar :editor="editor" />'),
            output: template(`    ${twigTodo(TOOLBAR)}`, '    <sw-text-editor-toolbar :editor="editor" />'),
            errors: [{ message: TOOLBAR }],
        },
        {
            name: 'converts the tag and marks the script of .vue files',
            filename: 'test.vue',
            code: [
                '<template>',
                '    <SwTextEditor v-model:value="text" />',
                '</template>',
                '<script>',
                "Component.extend('acme-editor', 'sw-text-editor', {});",
                '</script>',
            ].join('\n'),
            output: [
                '<template>',
                '    <mt-text-editor v-model="text" />',
                '</template>',
                '<script>',
                scriptTodo(EDITOR),
                "Component.extend('acme-editor', 'sw-text-editor', {});",
                '</script>',
            ].join('\n'),
            errors: [{ message: CONVERTED }, { message: EDITOR }],
        },
    ],
});
