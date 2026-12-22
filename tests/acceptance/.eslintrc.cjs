/* eslint-env node */
module.exports = {
    extends: [
        'eslint:recommended',
        'plugin:@typescript-eslint/recommended',
        'plugin:@typescript-eslint/stylistic',
        'plugin:playwright/recommended',
    ],
    parser: '@typescript-eslint/parser',
    plugins: ['@typescript-eslint'],
    root: true,
    rules: {
        quotes: [
            'error',
            'single',
            { allowTemplateLiterals: true, avoidEscape: true },
        ],
        'no-console': [
            'error',
            {
                allow: [
                    'warn',
                    'error',
                ],
            },
        ],
        'comma-dangle': [
            'error',
            'always-multiline',
        ],
        // the TypeScript rule below replaces it, the base rule reports the parameters of function types
        'no-unused-vars': 'off',
        '@typescript-eslint/no-unused-vars': 'warn',
        'playwright/expect-expect': 'off',
        'playwright/no-skipped-test': [
            'error',
            { allowConditional: true },
        ],
    },
};
