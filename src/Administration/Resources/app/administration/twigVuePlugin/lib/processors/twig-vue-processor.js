/**
 * @package admin
 */

// eslint-plugin-vue 10 ships as ESM under dist/ (the processor sits on the
// module's `default` export); older layouts exported it directly.
const eslintPluginVueProcessorModule = require('eslint-plugin-vue/dist/processor');
const eslintPluginVueProcessor = eslintPluginVueProcessorModule.default ?? eslintPluginVueProcessorModule;
const vueParser = require('../vue-parser').resolveVueParser();

const templateTagBefore = '<template>\n';
const templateTagAfter = '</template>';
const byteOrderMark = '\uFEFF';

/**
 * The wrapped texts of the files whose text preprocess wrapped in a `<template>` tag. ESLint runs the wrapped text
 * through this processor once more as a virtual `.html.twig` file, so a pass that gets text with the tag only moves
 * the messages back when it added the tag itself.
 */
const wrappedTexts = new Map();

function twigPreParser(code) {
    // ESLint applies fixes to the text without its byte order mark, so the fix ranges must not count it
    const text = code.startsWith(byteOrderMark) ? code.slice(byteOrderMark.length) : code;

    return `${templateTagBefore}${text}${templateTagAfter}`;
}

function isFakeBlockElementMessage(message) {
    return message.ruleId === 'vue/html-self-closing' && message.message.includes('<bloc>');
}

function isSlotOwnerMessage(message) {
    return message.ruleId === 'vue/valid-v-slot' && message.messageId === 'ownerMustBeCustomElement';
}

function slotDirectivePositions(element) {
    return element.startTag.attributes
        .filter((attribute) => attribute.directive && attribute.key.name.name === 'slot')
        .map(({ loc }) => `${loc.start.line}:${loc.start.column + 1}`);
}

/**
 * A slot template at the top of the file is owned by the added `<template>` tag in the linted text. In the rendered
 * page it sits inside the component the parent template renders around the block, so it is no finding.
 */
function withoutSlotsOfAddedTemplate(messages, wrappedText, filename) {
    if (!messages.some(isSlotOwnerMessage)) {
        return messages;
    }

    const { templateBody } = vueParser.parse(wrappedText, { filePath: filename, ecmaVersion: 'latest' });
    const positions = new Set(
        templateBody.children
            .filter((child) => child.type === 'VElement' && child.name === 'template')
            .flatMap(slotDirectivePositions),
    );

    return messages.filter((message) => !isSlotOwnerMessage(message) || !positions.has(`${message.line}:${message.column}`));
}

function moveToTemplateOffset(fix) {
    fix.range = fix.range.map((offset) => offset - templateTagBefore.length);
}

function moveToTemplatePosition(message) {
    message.line -= 1;
    if (message.endLine !== undefined) {
        message.endLine -= 1;
    }
    if (message.fix) {
        moveToTemplateOffset(message.fix);
    }
    message.suggestions?.forEach(({ fix }) => moveToTemplateOffset(fix));
}

module.exports = {
    processors: {
        'twig-vue': {
            preprocess(text, filename) {
                if (text.startsWith(templateTagBefore)) {
                    return [{ text, filename }];
                }

                const wrappedText = twigPreParser(text);
                wrappedTexts.set(filename, wrappedText);

                return [{ text: wrappedText, filename }];
            },

            postprocess(messages, filename) {
                const fileMessages = eslintPluginVueProcessor
                    .postprocess(messages)
                    .filter((message) => !isFakeBlockElementMessage(message));
                const wrappedText = wrappedTexts.get(filename);

                if (!wrappedTexts.delete(filename)) {
                    return fileMessages;
                }

                const finalMessages = withoutSlotsOfAddedTemplate(fileMessages, wrappedText, filename);
                finalMessages.forEach(moveToTemplatePosition);

                return finalMessages;
            },

            supportsAutofix: true,
        },
    },
};
