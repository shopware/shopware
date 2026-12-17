/**
 * @sw-package framework
 */

const eslintPluginVueModule = require('eslint-plugin-vue');
const eslintPluginVue = eslintPluginVueModule.default ?? eslintPluginVueModule;

/**
 * Borrows the parser eslint-plugin-vue configures in its own internal
 * `vue/base/setup-for-vue` config. That name is private layout, not a
 * documented entry point, so a major eslint-plugin-vue bump can rename it away.
 * Throw with the reason instead of dereferencing `undefined` and surfacing a
 * bare TypeError in the editor.
 */
function resolveVueParser() {
    const vueParserSetup = eslintPluginVue.configs['flat/recommended'].find(
        (config) => config.name === 'vue/base/setup-for-vue',
    );

    if (!vueParserSetup) {
        throw new Error(
            'eslint-plugin-vue no longer exposes the internal "vue/base/setup-for-vue" config the Administration ' +
                'lints its templates with. A major eslint-plugin-vue bump likely renamed it — ' +
                'update the lookup in twigVuePlugin/lib/vue-parser.js.',
        );
    }

    return vueParserSetup.languageOptions.parser;
}

module.exports = { resolveVueParser };
