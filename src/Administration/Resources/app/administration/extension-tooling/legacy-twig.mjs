/**
 * @sw-package framework
 *
 * Transitional Twig linting for extensions that still use the legacy
 * component factory with Twig templates. New SFC-based extensions
 * can disable this preset via `shopwareAdminExtension({ legacyTwig: false })`.
 */

import pluginVue from 'eslint-plugin-vue';
import twigVue from 'eslint-plugin-twig-vue';

/**
 * Borrows the parser eslint-plugin-vue configures in its own internal
 * `vue/base/setup-for-vue` config. That name is private layout, not a
 * documented entry point, so a major eslint-plugin-vue bump can rename it away.
 * Throw with the reason instead of dereferencing `undefined` and surfacing a
 * bare TypeError in the editor.
 */
export function resolveVueParser() {
    const vueParserSetup = pluginVue.configs['flat/recommended'].find((config) => config.name === 'vue/base/setup-for-vue');

    if (!vueParserSetup) {
        throw new Error(
            'eslint-plugin-vue no longer exposes the internal "vue/base/setup-for-vue" config the Administration ' +
                'extension tooling borrows its Vue parser from. A major eslint-plugin-vue bump likely renamed it — ' +
                'update the lookup in extension-tooling/legacy-twig.mjs.',
        );
    }

    return vueParserSetup.languageOptions.parser;
}

const vueParser = resolveVueParser();

/**
 * Component templates: `.html.twig`, `.vue.twig` and a name with no other extension, such as `index.twig`. A name
 * like `body.xml.twig` is a server-side template, such as a product export, that the Vue parser cannot read.
 */
export const defaultTwigFiles = ['**/*.html.twig', '**/*.vue.twig', '**/+([!.]).twig'];

/** The options of `flat/recommended` rules that the Administration and the extension presets share. */
export const vueRuleOptions = {
    // The data grid names its column slots after property paths, such as `#column-file.size`
    'vue/valid-v-slot': ['error', { allowModifiers: true }],
};

/**
 * The `flat/recommended` rules of eslint-plugin-vue for `files`, with the shared rule options.
 * The blocks are named `<name>-<index>` and `<name>-options`.
 */
export function vueRecommendedConfig(files, name) {
    return [
        ...pluginVue.configs['flat/recommended'].map((config, index) => ({
            ...config,
            name: `${name}-${index}`,
            files,
        })),
        {
            name: `${name}-options`,
            files,
            rules: vueRuleOptions,
        },
    ];
}

export function legacyTwigConfig(files = defaultTwigFiles) {
    return [
        ...vueRecommendedConfig(files, 'shopware/admin-extension/legacy-twig-vue'),
        {
            name: 'shopware/admin-extension/legacy-twig',
            files,
            languageOptions: {
                parser: vueParser,
            },
            plugins: {
                twigVue,
            },
            processor: 'twigVue/twig-vue',
            rules: {
                'vue/html-indent': 'off',
                'vue/multiline-html-element-content-newline': 'off',
                'vue/no-multiple-template-root': 'off',
                'vue/no-template-shadow': 'off',
                'vue/no-unused-vars': 'off',
                'vue/no-v-html': 'off',
                'vue/valid-template-root': 'off',
                // Pure formatting rules stay warnings on legacy templates:
                // measured as the dominant noise class on existing plugins,
                // while functional and deprecation rules remain errors.
                'vue/attribute-hyphenation': 'warn',
                'vue/attributes-order': 'warn',
                'vue/html-closing-bracket-newline': 'warn',
                'vue/html-closing-bracket-spacing': 'warn',
                'vue/html-self-closing': 'warn',
                'vue/max-attributes-per-line': 'warn',
                'vue/singleline-html-element-content-newline': 'warn',
            },
        },
    ];
}

export default legacyTwigConfig();
