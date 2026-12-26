/**
 * @sw-package framework
 *
 * Upgrade codemod `sw-text-editor`: 6.8 removes `sw-text-editor` and its toolbar, button, table and link menu
 * components in favor of `mt-text-editor`.
 *
 * A `<sw-text-editor>` tag becomes `<mt-text-editor>` when every attribute on it has a known counterpart:
 *
 * - `v-model:value`, `:value` and `value` become `v-model`, `:model-value` and `model-value`, `@update:value` becomes
 *   `@update:model-value`.
 * - `label`, `placeholder`, `disabled`, `error` and `is-inline-edit` stay, as do `class`, `style`, `id`, `key`,
 *   `data-*` and the `v-if`/`v-else-if`/`v-else`/`v-show`/`v-for` directives.
 * - `vertical-align`, `sanitize-*` and `enable-transparent-background` have no replacement. They are removed, and a
 *   TODO above the tag names them. Later runs report that `mt-text-editor` without a fix, so the upgrade lists it under
 *   "Needs manual work" until the TODO is gone.
 *
 * Anything else keeps the tag and gets a TODO with the reason: `button-config` and `allow-inline-data-mapping` need
 * custom buttons from the component script, and other attributes, listeners, directives, refs and slots may rely on
 * what only `sw-text-editor` or an override of it does.
 *
 * A tag behind `!feature.isActive('METEOR_TEXT_EDITOR')` with an `<mt-text-editor v-else>` after it is already migrated.
 * It is kept with a TODO to remove that branch.
 *
 * The sub-components and `Component.override/extend` of all of them only get a TODO. The texts are in
 * `no-sw-text-editor.data.js`.
 */

const { createTodoRule } = require('./upgrade-helpers/create-todo-rule');
const {
    readComponentCall,
    elementName,
    attributeName,
    normalizedName,
    attributeRemovalRange,
    stringValue,
} = require('./upgrade-helpers/component-tags');
const { fail, attempt } = require('./upgrade-helpers/unconvertible');
const { todoInsertion, todoMessagesAbove } = require('./upgrade-helpers/todo-comment');
const { TWIG_PATTERN } = require('./utils/template-expressions');
const components = require('./no-sw-text-editor.data');

const ID = 'sw-text-editor';
const OLD_NAME = 'sw-text-editor';
const NEW_NAME = 'mt-text-editor';
const { [OLD_NAME]: EDITOR_MESSAGE, ...subComponents } = components;
const CONVERTED_NOTE = `Converted from ${OLD_NAME}.`;
const EDITOR_FLAG = 'METEOR_TEXT_EDITOR';
const OLD_BRANCH_MESSAGE = `${OLD_NAME} is removed. Remove this tag. The ${NEW_NAME} below replaces it and no longer `
    + `needs the ${EDITOR_FLAG} condition.`;

// Normalized names (see `normalizedName`) that mean the same on both components or are plain markup.
const KEPT = new Set(['label', 'placeholder', 'disabled', 'error', 'isinlineedit', 'class', 'style', 'id', 'key']);
const KEPT_DIRECTIVES = new Set(['if', 'else-if', 'else', 'show', 'for']);
// Props of `sw-text-editor` without a replacement, matched like Vue matches props: kebab-case or this camelCase only.
const DROPPED = new Set(['verticalAlign', 'sanitizeInput', 'sanitizeFieldName', 'sanitizeInfoWarn', 'enableTransparentBackground']);
const NEEDS_SCRIPT = {
    buttonconfig: 'button-config, which becomes custom-buttons with CustomButton objects',
    allowinlinedatamapping: 'allow-inline-data-mapping, which becomes a custom button the component script has to provide',
};

/**
 * The prop name Vue reads from an attribute name, like its `camelize`.
 */
function propName(name) {
    return name.replace(/-(\w)/g, (match, letter) => letter.toUpperCase());
}

/**
 * The text of a directive argument as written, or null for a dynamic one like `:[name]`.
 */
function argumentText(attribute) {
    const argument = attribute.key.argument;

    return argument?.type === 'VIdentifier' ? argument.rawName ?? argument.name : null;
}

/**
 * The edits that turn a `sw-text-editor` start tag into one of `mt-text-editor`, and the names of the attributes it
 * removes. Fails with the reason when one attribute or the content of the tag has no safe counterpart.
 */
function convertTextEditor(sourceCode, element) {
    const edits = [];
    const dropped = [];
    let valueBindings = 0;
    const startTagText = sourceCode.getText(element.startTag);

    // `{{ … }}` in an attribute of a `.html.twig` file is Twig, not part of the Vue expression.
    if (TWIG_PATTERN.test(startTagText) || /{{|}}/.test(startTagText)) {
        fail('Twig syntax in the tag');
    }

    if (element.children.some((child) => child.type !== 'VText' || child.value.trim() !== '')) {
        fail('content inside the tag');
    }

    element.startTag.attributes.forEach((attribute) => {
        const directive = attribute.directive ? attribute.key.name.name : null;

        if (directive === 'model' || directive === 'on') {
            const argument = argumentText(attribute);
            const written = sourceCode.getText(attribute.key);

            if (attribute.key.modifiers.length > 0 && directive === 'model') {
                fail(`the modifiers of ${written}`);
            }

            // Exact names only: Vue matches props and events case-sensitively, so `v-model:Value` never reached `value`.
            if (directive === 'model' && argument === 'value') {
                valueBindings += 1;
                edits.push({ range: attribute.key.range, text: 'v-model' });

                return;
            }

            if (directive === 'on' && argument === 'update:value') {
                edits.push({ range: attribute.key.argument.range, text: 'update:model-value' });

                return;
            }

            if (directive === 'model') {
                fail(argument === null ? 'v-model without :value, which sw-text-editor does not read' : written);
            }

            fail(`the ${written} listener`);
        }

        if (directive !== null && directive !== 'bind') {
            if (KEPT_DIRECTIVES.has(directive)) {
                return;
            }

            fail(`the ${sourceCode.getText(attribute.key)} directive`);
        }

        const name = attributeName(attribute);

        if (name === null) {
            fail(argumentText(attribute) === null && attribute.key.argument ? 'a dynamic attribute name' : 'v-bind without an argument');
        }

        const key = normalizedName(name);

        if (directive === 'bind' && attribute.key.modifiers.length > 0) {
            fail(`the modifiers of ${sourceCode.getText(attribute.key)}`);
        }

        if (name === 'value') {
            valueBindings += 1;
            edits.push({ range: directive ? attribute.key.argument.range : attribute.key.range, text: 'model-value' });

            return;
        }

        if (KEPT.has(key) || (!directive && name.startsWith('data-'))) {
            return;
        }

        if (DROPPED.has(propName(name))) {
            dropped.push(name);
            edits.push({ range: attributeRemovalRange(sourceCode, attribute), text: '' });

            return;
        }

        fail(NEEDS_SCRIPT[key] ?? `the ${sourceCode.getText(attribute.key)} attribute`);
    });

    if (valueBindings > 1) {
        fail('more than one value binding');
    }

    return { edits, dropped };
}

/**
 * The directive `name` of an element, like `else` for `v-else`, or undefined.
 */
function findDirective(element, name) {
    return element.startTag.attributes.find((attribute) => attribute.directive && attribute.key.name.name === name);
}

/**
 * Whether an expression is `!feature.isActive('METEOR_TEXT_EDITOR')`, on any object that has `isActive`.
 */
function isEditorFlagInactive(expression) {
    if (expression?.type !== 'UnaryExpression' || expression.operator !== '!' || expression.argument.type !== 'CallExpression') {
        return false;
    }

    const { callee, arguments: [flag] } = expression.argument;

    return callee.type === 'MemberExpression' && callee.property.name === 'isActive' && stringValue(flag) === EDITOR_FLAG;
}

/**
 * Whether a `sw-text-editor` tag is the old branch of a finished migration: it only renders while the editor flag is
 * inactive, and the next element is the `mt-text-editor` with `v-else`.
 */
function isMigratedBranch(element) {
    const condition = findDirective(element, 'if') ?? findDirective(element, 'else-if');

    if (!isEditorFlagInactive(condition?.value?.expression)) {
        return false;
    }

    const siblings = element.parent.children.filter((child) => child.type === 'VElement');
    const next = siblings[siblings.indexOf(element) + 1];

    return next !== undefined && elementName(next) === NEW_NAME && findDirective(next, 'else') !== undefined;
}

/**
 * Rewrites a `sw-text-editor` tag to `mt-text-editor`, or writes a TODO with the reason it can't.
 */
function migrateTag(context, element, todo) {
    if (isMigratedBranch(element)) {
        todo(element, OLD_BRANCH_MESSAGE, 'template');

        return;
    }

    const sourceCode = context.sourceCode;
    const { result, reason } = attempt(() => convertTextEditor(sourceCode, element));

    if (reason !== null) {
        todo(element, `${EDITOR_MESSAGE} Not converted automatically because of ${reason}.`, 'template');

        return;
    }

    const nameStart = element.startTag.range[0] + 1;
    const nameEnd = nameStart + (element.rawName ?? element.name).length;
    const edits = [
        { range: [nameStart, nameEnd], text: NEW_NAME },
        ...result.edits,
        ...(element.endTag ? [{ range: element.endTag.range, text: `</${NEW_NAME}>` }] : []),
    ];

    if (result.dropped.length > 0) {
        const message = `${CONVERTED_NOTE} Removed ${result.dropped.join(', ')}: ${NEW_NAME} has no replacement.`;

        edits.push(todoInsertion(context, { id: ID, message, range: element.range, scope: 'template' }));
    }

    context.report({
        node: element.startTag,
        message: `${OLD_NAME} is removed. Use ${NEW_NAME} instead.`,
        fix: (fixer) => edits.map((edit) => fixer.replaceTextRange(edit.range, edit.text)),
    });
}

/**
 * Keeps the TODO about removed props of a converted tag in the upgrade report until someone deletes it.
 */
function remindRemovedProps(context, element, todo) {
    todoMessagesAbove(context, { id: ID, range: element.range, scope: 'template' })
        .filter((message) => message.startsWith(CONVERTED_NOTE))
        .forEach((message) => todo(element, message, 'template'));
}

module.exports = createTodoRule({
    id: ID,
    description: 'Migrates sw-text-editor to mt-text-editor and marks what it cannot migrate, and its sub-components',
    components: subComponents,
    visitors: (context, api) => ({
        CallExpression(node) {
            const call = readComponentCall(node);
            const name = call?.method === 'extend' ? call.target : call?.name;

            if (name === OLD_NAME) {
                api.todo(node, EDITOR_MESSAGE);
            }
        },
    }),
    templateVisitors: (context, api) => ({
        VElement(node) {
            const name = elementName(node);

            if (name === OLD_NAME) {
                migrateTag(context, node, api.todo);
            } else if (name === NEW_NAME) {
                remindRemovedProps(context, node, api.todo);
            }
        },
    }),
});
