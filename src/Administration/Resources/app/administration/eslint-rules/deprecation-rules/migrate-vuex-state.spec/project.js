/**
 * @sw-package framework
 *
 * A throwaway extension for the `vuex-migration` specs. `run()` lints every file of it like the upgrade runner
 * does: the ESLint CLI fixes all files in memory and writes them only at the end, so the project index of every file
 * reads the files as they were before the run. A `.html.twig` file reaches the rules wrapped in `<template>`, as
 * the `twig-vue` processor of the codemod config does.
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const { Linter } = require('eslint');
const tsParser = require('@typescript-eslint/parser');
const vueParser = require('vue-eslint-parser');
const { clearVuexIndexCache } = require('../upgrade-helpers/vuex-index');

const plugin = {
    rules: {
        'migrate-vuex-state': require('../migrate-vuex-state'),
        'no-vuex-state': require('../no-vuex-state'),
    },
};
const TWIG_START = '<template>\n';
const TWIG_END = '</template>';

const text = (lines) => (Array.isArray(lines) ? `${lines.join('\n')}\n` : lines);

function filesBelow(directory) {
    return fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const file = path.join(directory, entry.name);

        return entry.isDirectory() ? filesBelow(file) : [file];
    });
}

/**
 * Creates an extension whose source folder holds `files` (path → lines). `run({ withState })` applies
 * `vuex-migration`, with `withState` also `vuex-state`, and returns the messages per file.
 */
function createProject(files) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'sw-vuex-migration-'));
    const src = path.join(root, 'src');
    const write = (file, lines) => {
        fs.mkdirSync(path.dirname(path.join(src, file)), { recursive: true });
        fs.writeFileSync(path.join(src, file), text(lines));
    };

    Object.entries(files).forEach(([file, lines]) => write(file, lines));

    return {
        root,
        src,
        write,
        read: (file) => fs.readFileSync(path.join(src, file), 'utf8'),
        cleanup: () => fs.rmSync(root, { recursive: true, force: true }),
        run({ withState = false, sourceDirectories = [src] } = {}) {
            clearVuexIndexCache();

            const options = { sourceDirectories };
            const rules = {
                'sw/migrate-vuex-state': ['error', options],
                ...(withState ? { 'sw/no-vuex-state': ['error', options] } : {}),
            };
            const config = [
                { files: ['**/*.js', '**/*.ts'], languageOptions: { parser: tsParser }, plugins: { sw: plugin }, rules },
                {
                    files: ['**/*.vue', '**/*.twig'],
                    languageOptions: { parser: vueParser, parserOptions: { parser: tsParser } },
                    plugins: { sw: plugin },
                    rules,
                },
            ];
            const linter = new Linter({ cwd: root });
            const results = filesBelow(src).map((file) => {
                const isTwig = file.endsWith('.twig');
                const source = fs.readFileSync(file, 'utf8');
                const code = isTwig ? `${TWIG_START}${source}${TWIG_END}` : source;
                const fixed = linter.verifyAndFix(code, config, { filename: file });
                const output = isTwig ? fixed.output.slice(TWIG_START.length, -TWIG_END.length) : fixed.output;

                return { file: path.relative(src, file), output, changed: output !== source, messages: fixed.messages };
            });

            results.forEach(({ file, output, changed }) => changed && fs.writeFileSync(path.join(src, file), output));

            return results;
        },
    };
}

module.exports = {
    createProject,
    text,
};
