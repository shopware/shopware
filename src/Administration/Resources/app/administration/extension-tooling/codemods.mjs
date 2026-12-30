/**
 * @sw-package framework
 *
 * Flat-config factory for `admin:upgrade-extensions`. It parses every file kind
 * an Administration extension can contain but enables only the codemod rules it
 * is given, so an upgrade run never applies the formatting or code-quality fixes
 * of the regular lint preset.
 */

import tseslint from 'typescript-eslint';
import twigVue from 'eslint-plugin-twig-vue';
import swCoreRules from 'eslint-plugin-sw-core-rules';
import swDeprecationRules from 'eslint-plugin-sw-deprecation-rules';
import { defaultTwigFiles, resolveVueParser } from './legacy-twig.mjs';

const scriptFiles = ['**/*.js', '**/*.mjs', '**/*.cjs', '**/*.ts', '**/*.mts', '**/*.cts', '**/*.tsx'];
const vueFiles = ['**/*.vue'];

/** The plugin with the rules of the entries that have a `name` registered under it as well. */
function withRenamedRules(prefix, plugin, entries) {
    const local = (id) => id.slice(prefix.length + 1);
    const renamed = entries.filter(({ rule, name }) => name && rule.startsWith(`${prefix}/`));

    return {
        ...plugin,
        rules: {
            ...plugin.rules,
            ...Object.fromEntries(renamed.map(({ rule, name }) => [local(name), plugin.rules[local(rule)]])),
        },
    };
}

/**
 * Both lists hold `{ rule, options?, name? }` entries. `name` runs the rule under another name, which a rule needs that
 * runs more than once with different options: ESLint knows one set of options per name.
 *
 * - `scriptRules`: run on JavaScript, TypeScript and the script part of `.vue` files.
 * - `templateRules`: run on `.vue` templates and legacy `.html.twig` templates. Template rules need
 *   the Vue parser services, so they must never reach a plain script file.
 */
export function shopwareAdminCodemods({ scriptRules = [], templateRules = [] } = {}) {
    const vueParser = resolveVueParser();
    const allRules = [...scriptRules, ...templateRules];
    const plugins = {
        'sw-core-rules': withRenamedRules('sw-core-rules', swCoreRules, allRules),
        'sw-deprecation-rules': withRenamedRules('sw-deprecation-rules', swDeprecationRules, allRules),
    };
    const enable = (entries) =>
        Object.fromEntries(entries.map(({ rule, name = rule, options }) => [name, options ? ['error', options] : 'error']));

    return [
        {
            name: 'shopware/admin-codemods/ignores',
            ignores: [
                '**/node_modules/**',
                '**/Resources/public/**',
                '**/dist/**',
                '**/.shopware/**',
                '**/*.spec.js',
                '**/*.spec.mjs',
                '**/*.spec.cjs',
                '**/*.spec.ts',
                '**/*.spec.mts',
                '**/*.spec.cts',
                '**/*.spec.tsx',
            ],
        },
        {
            name: 'shopware/admin-codemods/linter-options',
            // An upgrade must not touch the extension's own disable comments for rules it does not run.
            linterOptions: { reportUnusedDisableDirectives: 'off' },
        },
        {
            name: 'shopware/admin-codemods/scripts',
            files: scriptFiles,
            languageOptions: { parser: tseslint.parser },
            plugins,
            rules: enable(scriptRules),
        },
        {
            name: 'shopware/admin-codemods/vue',
            files: vueFiles,
            languageOptions: {
                parser: vueParser,
                parserOptions: { parser: tseslint.parser, extraFileExtensions: ['.vue'] },
            },
            plugins,
            rules: enable([...scriptRules, ...templateRules]),
        },
        {
            name: 'shopware/admin-codemods/twig',
            files: defaultTwigFiles,
            languageOptions: { parser: vueParser },
            plugins: { ...plugins, twigVue },
            processor: 'twigVue/twig-vue',
            rules: enable(templateRules),
        },
    ];
}
