/**
 * @sw-package framework
 * @deprecated tag:v6.8.0 - Will be removed, use `administration:upgrade-extensions` instead.
 */

// `npm run code-mods` / `composer admin:code-mods`: copies a plugin's admin sources into this directory, so the
// Administration ESLint config applies to them, lints them with the codemod rules and, with --fix, copies the
// fixed files back.

const { ESLint } = require('eslint');
const process = require('process');
const commandLineArgs = require('command-line-args');
const getUsage = require('command-line-usage');
const fs = require('fs-extra');
const colors = require('picocolors');
const path = require('path');
const { globSync } = require('glob');

const shopwareVersions = [
    '6.6',
    '6.7',
    '6.8',
];

const optionDefinitions = [
    {
        description: 'Prints this help page.',
        name: 'help',
        alias: 'h',
        type: Boolean,
    },
    {
        description: 'Plugin folder name inside custom/plugins!',
        name: 'plugin-name',
        alias: 'p',
        type: String,
    },
    {
        description: 'Shopware root. Default ../../../../../',
        name: 'shopware-root',
        alias: 'r',
        type: String,
    },
    {
        description: 'Source files to fix. Default "src/Resources/app/administration/src"',
        name: 'src',
        alias: 's',
        multiple: true,
        type: String,
    },
    {
        description: 'Runs the automatic code fixer.',
        name: 'fix',
        alias: 'f',
        type: Boolean,
    },
    {
        description: 'Ignores that the folder is not a git repository.',
        name: 'ignore-git',
        alias: 'G',
        type: Boolean,
    },
    {
        description: `Define the Shopware version for loading the correct codemods. Available: ${shopwareVersions.join(', ')}`,
        name: 'shopware-version',
        alias: 'v',
        type: String,
    },
];

const sections = [
    {
        header: 'Shopware Admin code mods',
        content: 'Run shopware code mods in your plugin!',
    },
    {
        header: 'Synopsis',
        content: [
            '{bold Run as npm script inside <shopwareRoot>/src/Administration/Resources/app/administration}:',
            '$ npm run code-mods -- [{bold --fix}] {bold --plugin-name} {underline SwagExamplePlugin}',
            '$ npm run code-mods -- {bold --help}',
            '',
            '{bold Run as composer script inside <shopwareRoot>}:',
            '$ composer run admin:code-mods -- [{bold --fix}] {bold --plugin-name} {underline SwagExamplePlugin}',
            '$ composer run admin:code-mods -- {bold --help}',
        ],
    },
    {
        header: 'Options',
        optionList: optionDefinitions,
    },
];

/** The components whose `mt-*` replacement is a drop-in for extensions. */
const ACTIVATED_COMPONENTS = [
    'sw-button',
    'sw-alert',
    'sw-colorpicker',
    'sw-text-field',
    'sw-card',
    'sw-email-field',
    'sw-switch-field',
    'sw-textarea-field',
    'sw-datepicker',
    'sw-icon',
    'sw-url-field',
    'sw-select-field',
    'sw-checkbox-field',
    'sw-number-field',
    'sw-password-field',
];

/** Style and type-safety rules of the Administration config that plugin TypeScript is not held to. */
const TS_RULES_OFF = [
    '@typescript-eslint/no-unsafe-assignment',
    '@typescript-eslint/no-unsafe-member-access',
    '@typescript-eslint/no-unsafe-call',
    '@typescript-eslint/no-unsafe-return',
    '@typescript-eslint/no-unsafe-argument',
    '@typescript-eslint/no-unused-vars',
    'no-unused-vars',
    'import/extensions',
    '@typescript-eslint/consistent-type-imports',
    '@typescript-eslint/no-explicit-any',
    '@typescript-eslint/no-floating-promises',
    'object-curly-spacing',
    'rest-spread-spacing',
    'max-len',
    'prefer-object-spread',
    'array-callback-return',
    'semi',
    'eqeqeq',
    'camelcase',
    'indent',
    'comma-dangle',
    'no-multi-spaces',
    'consistent-return',
    '@typescript-eslint/require-await',
    '@typescript-eslint/no-redundant-type-constituents',
    'no-void',
    'no-tabs',
    'no-return-assign',
    '@typescript-eslint/unbound-method',
    'import/order',
    'radix',
    'no-restricted-syntax',
    'import/no-unresolved',
    'no-return-await',
    '@typescript-eslint/no-unsafe-enum-comparison',
    '@typescript-eslint/no-empty-object-type',
    '@typescript-eslint/await-thenable',
    'quotes',
    'padded-blocks',
    '@typescript-eslint/no-duplicate-type-constituents',
    'no-unsafe-optional-chaining',
    'no-useless-constructor',
    'lines-between-class-members',
    'no-undef',
    'default-param-last',
    'no-shadow',
    'keyword-spacing',
    'no-extra-semi',
    '@typescript-eslint/no-shadow',
    '@typescript-eslint/prefer-ts-expect-error',
    'quote-props',
    'comma-spacing',
    'no-use-before-define',
    '@typescript-eslint/prefer-promise-reject-errors',
    'function-paren-newline',
    'prefer-const',
    'dot-notation',
    'no-extra-boolean-cast',
    'import/prefer-default-export',
    'import/no-useless-path-segments',
    '@typescript-eslint/no-unnecessary-type-assertion',
    'no-unused-expressions',
    'brace-style',
    '@typescript-eslint/no-wrapper-object-types',
    'no-useless-catch',
    'no-self-assign',
    'no-unreachable',
    'func-names',
    'space-before-function-paren',
    'no-else-return',
    'no-continue',
    'no-plusplus',
    '@typescript-eslint/no-misused-promises',
    '@typescript-eslint/only-throw-error',
    '@typescript-eslint/restrict-template-expressions',
    '@typescript-eslint/restrict-plus-operands',
    'no-mixed-operators',
    'implicit-arrow-linebreak',
    'key-spacing',
    '@typescript-eslint/no-unused-expressions',
    'prefer-template',
    'curly',
    'default-case',
    'no-async-promise-executor',
    'no-nested-ternary',
    'space-infix-ops',
    'array-bracket-spacing',
    'func-call-spacing',
    'function-call-argument-newline',
    'no-useless-return',
    'import/no-duplicates',
    'space-in-parens',
    'eol-last',
    'spaced-comment',
    'no-unreachable-loop',
    'no-cond-assign',
    'no-await-in-loop',
    'new-cap',
    'import/first',
    'switch-colon-spacing',
    'arrow-spacing',
    'space-before-blocks',
    'newline-per-chained-call',
    'import/newline-after-import',
    'no-useless-computed-key',
    'nonblock-statement-body-position',
    'no-trailing-spaces',
    '@typescript-eslint/no-this-alias',
];

(async function codeMods() {
    console.warn(colors.yellow(
        'admin:code-mods is deprecated and will be removed with Shopware 6.8. ' +
        'Use "bin/console administration:upgrade-extensions" or "composer admin:upgrade-extensions" instead.',
    ));

    const options = commandLineArgs(optionDefinitions);
    if (options.help || Object.keys(options).length === 0) {
        // eslint-disable-next-line no-console -- the help page is regular output
        console.log(getUsage(sections));
        process.exit();
    }

    const shopwareVersion = options['shopware-version'];
    if (shopwareVersion && !shopwareVersions.includes(shopwareVersion)) {
        console.error(colors.red(`Invalid Shopware version. Available: ${shopwareVersions.join(', ')}`));
        process.exit(1);
    }

    const pluginName = options['plugin-name'];
    if (!pluginName) {
        console.error(colors.red('You have to specify your plugin name.'));
        process.exit(1);
    }

    const shopwareRoot = options['shopware-root'] ? options['shopware-root'].replace(/\/$/, '') : '../../../../..';
    const customPluginsPath = path.resolve(`${shopwareRoot}/custom/plugins`);
    const pluginDir = `${customPluginsPath}/${pluginName}`;
    const srcDirectories = options.src || globSync(`${pluginDir}/src/**/Resources/app/administration/src/`, { nodir: false });

    if (!srcDirectories.length) {
        console.error(colors.red(`Unable to locate "${pluginName}" in "${customPluginsPath}"!`));
        // eslint-disable-next-line no-console -- kept on stdout, as it always was
        console.log(colors.red('You need to specify at least one src folder or use the default!'));
        process.exit(1);
    }

    if (!isGitRepository(pluginDir) && !options['ignore-git']) {
        console.error(
            colors.red('Plugin is no git repository. Make sure your plugin is in git and has a clean work space!'),
        );
        console.error(colors.red('If you feel adventurous you can ignore this with -G... You where warned!'));
        process.exit(1);
    }

    createPluginsTsConfigFile(pluginName);

    for (const [index, srcDir] of srcDirectories.entries()) {
        // eslint-disable-next-line no-console -- progress is regular output
        console.info(colors.green(`(${index + 1}/${srcDirectories.length}) Checking ${srcDir}...`));

        // The copy lives inside the Administration, so eslint.config.ts and its plugins apply to it.
        const workingDir = `./${pluginName}`;
        fs.rmSync(workingDir, { recursive: true, force: true });
        copyFolderRecursiveSync(srcDir, workingDir);

        try {
            await lintFiles([workingDir], options.fix, shopwareVersion);

            if (options.fix) {
                copyFolderRecursiveSync(workingDir, srcDir);
            }
        } catch (e) {
            console.error(colors.red(`Linting failed! ${srcDir}`));
            console.error(e);
        } finally {
            // Always removed: the next source folder could collide with these files.
            fs.rmSync(workingDir, { recursive: true, force: true });
        }
    }

    removePluginsTsConfigFile();
})();

function isGitRepository(pluginDir) {
    try {
        return fs.statSync(`${pluginDir}/.git`).isDirectory();
    } catch {
        return false;
    }
}

function copyFolderRecursiveSync(source, target) {
    // .git is skipped for permission problems.
    const excludeFolders = [
        '.git',
        'node_modules',
        'vendor',
    ];

    fs.ensureDirSync(target);
    fs.copySync(source, target, {
        filter: (src) => {
            const relativePath = path.relative(source, src);
            return !excludeFolders.some((folder) => relativePath.includes(folder));
        },
    });
}

/** Lints the files and writes the fixes ESLint made. A lint crash reports this frame in its stack trace. */
async function lintAndFix(eslint, filePaths) {
    const results = await eslint.lintFiles(filePaths);
    await ESLint.outputFixes(results);

    return results;
}

/**
 * Lints (and with `fix`, fixes) the copied plugin sources. Base plugins and parsers come from eslint.config.ts;
 * these entries add the codemod rules and the Twig processor, which eslint.config.ts only registers for src/**.
 */
async function lintFiles(filePaths, fix, shopwareVersion) {
    const twigVuePlugin = require('eslint-plugin-twig-vue');
    const vueParser = require('vue-eslint-parser');

    const vite8Rules = isVersionNewerOrSame(shopwareVersion, '6.8')
        ? { 'sw-deprecation-rules/no-import-meta-glob-extglob': 'error' }
        : {};
    const componentRules = isVersionNewerOrSame(shopwareVersion, '6.7')
        ? {
            'sw-deprecation-rules/no-deprecated-components': ['error', {
                fix: true,
                activatedComponents: ACTIVATED_COMPONENTS,
            }],
            'sw-deprecation-rules/no-deprecated-component-usage': ['error'],
            'sw-deprecation-rules/no-sw-empty-state-usage': ['error'],
        }
        : {
            'sw-deprecation-rules/no-deprecated-components': 'off',
            'sw-deprecation-rules/no-deprecated-component-usage': 'off',
            'sw-deprecation-rules/no-sw-empty-state-usage': 'off',
        };
    const scriptRules = {
        'sw-deprecation-rules/no-compat-conditions': ['error'],
        'sw-deprecation-rules/no-empty-listeners': ['error'],
        ...vite8Rules,
        'sw-core-rules/require-explicit-emits': 'error',
        'sw-core-rules/require-package-annotation': 'off',
        'sw-deprecation-rules/private-feature-declarations': 'off',
    };

    const overrideConfig = [
        {
            files: ['**/*.html.twig'],
            plugins: {
                'twig-vue': twigVuePlugin,
            },
            languageOptions: {
                parser: vueParser,
                parserOptions: {
                    sourceType: 'module',
                },
            },
            processor: twigVuePlugin.processors['twig-vue'],
            rules: {
                ...componentRules,
                'eol-last': 'off',
                'no-multiple-empty-lines': 'off',
                'vue/comment-directive': 'off',
                'vue/jsx-uses-vars': 'off',
                'max-len': 'off',
                'comma-dangle': 'off',
                'linebreak-style': 'off',
                'no-tabs': 'off',
            },
        },
        {
            files: ['**/*.js'],
            ignores: ['**/*.spec.js', '**/*.spec.vue3.js'],
            rules: {
                'vue/no-deprecated-destroyed-lifecycle': 'error',
                'vue/no-deprecated-events-api': 'error',
                'vue/require-slots-as-functions': 'error',
                'vue/no-deprecated-props-default-this': 'error',
                ...scriptRules,
                'comma-dangle': 'off',
                'import/extensions': 'off',
                'max-len': 'off',
                'quote-props': 'off',
                'semi': 'off',
                'consistent-return': 'off',
            },
        },
        {
            files: [
                '**/*.ts',
                '**/*.tsx',
            ],
            languageOptions: {
                parserOptions: {
                    tsconfigRootDir: __dirname,
                    project: ['./tsconfig-plugins.json'],
                },
            },
            rules: {
                ...scriptRules,
                ...Object.fromEntries(TS_RULES_OFF.map((rule) => [rule, 'off'])),
            },
        },
    ];

    const eslint = new ESLint({ overrideConfig, fix });
    const results = await lintAndFix(eslint, filePaths);
    const formatter = await eslint.loadFormatter('stylish');
    // eslint-disable-next-line no-console -- the lint report is regular output
    console.log(formatter.format(results));
}

function createPluginsTsConfigFile(pluginName) {
    const tsConfig = {
        extends: './tsconfig.json',
        include: [
            `./${pluginName}/**/*`,
        ],
    };

    fs.writeFileSync('./tsconfig-plugins.json', JSON.stringify(tsConfig));
}

function removePluginsTsConfigFile() {
    fs.rmSync('./tsconfig-plugins.json', { force: true });
}

function isVersionNewerOrSame(version, compareVersion) {
    if (!version) {
        console.error(colors.redBright('Invalid version number. Please specify a version number using "-v". See help for more details.'));
        process.exit();
    }

    const versionParts = version.split('.');
    const compareVersionParts = compareVersion.split('.');

    for (let i = 0; i < versionParts.length; i++) {
        const versionPart = parseInt(versionParts[i], 10);
        const compareVersionPart = parseInt(compareVersionParts[i], 10);

        if (versionPart > compareVersionPart) {
            return true;
        }

        if (versionPart < compareVersionPart) {
            return false;
        }
    }

    return true;
}
