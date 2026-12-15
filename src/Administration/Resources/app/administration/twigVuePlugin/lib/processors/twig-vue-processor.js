/**
 * @package admin
 */

// eslint-plugin-vue 10 ships as ESM under dist/ (the processor sits on the
// module's `default` export); older layouts exported it directly.
const eslintPluginVueProcessorModule = require('eslint-plugin-vue/dist/processor');
const eslintPluginVueProcessor = eslintPluginVueProcessorModule.default ?? eslintPluginVueProcessorModule;

const templateTagBefore = '<template>\n';
const templateTagAfter = '</template>';
const byteOrderMark = '\uFEFF';

/**
 * The files whose text preprocess wrapped in a `<template>` tag. ESLint runs the wrapped text through this processor
 * once more as a virtual `.html.twig` file, so a pass that gets text with the tag only moves the messages back when
 * it added the tag itself.
 */
const wrappedFiles = new Set();

function twigPreParser(code) {
    // ESLint applies fixes to the text without its byte order mark, so the fix ranges must not count it
    const text = code.startsWith(byteOrderMark) ? code.slice(byteOrderMark.length) : code;

    return `${templateTagBefore}${text}${templateTagAfter}`;
}

function isFakeBlockElementMessage(message) {
    return message.ruleId === 'vue/html-self-closing' && message.message.includes('<bloc>');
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

                wrappedFiles.add(filename);

                return [{ text: twigPreParser(text), filename }];
            },

            postprocess(messages, filename) {
                const finalMessages = eslintPluginVueProcessor
                    .postprocess(messages)
                    .filter((message) => !isFakeBlockElementMessage(message));

                if (wrappedFiles.delete(filename)) {
                    finalMessages.forEach(moveToTemplatePosition);
                }

                return finalMessages;
            },

            supportsAutofix: true,
        },
    },
};
