// The Administration is formatted with oxfmt, see .oxfmtrc.json. This config is still used by the `format` scripts of
// src/Storefront/Resources/app/administration, tests/acceptance and .github/bin/js.
module.exports = {
    singleQuote: true,
    tabWidth: 4,
    printWidth: 125,
    trailingComma: 'all',
    multilineArraysWrapThreshold: 3,
    plugins: [
        require.resolve('prettier-plugin-multiline-arrays', {
            paths: [process.cwd(), __dirname],
        }),
    ],
}
