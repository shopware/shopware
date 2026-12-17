/**
 * @sw-package framework
 *
 * The opt-in steps of `check --with=prettier,stylelint`: formatting and SCSS
 * lint for the Administration sources of an extension, with the presets of the
 * Administration unless the extension brings its own config.
 */

'use strict';

const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');

const QUALITY_STEPS = ['prettier', 'stylelint'];

const PRETTIER_CONFIGS = [
    '.prettierrc',
    '.prettierrc.json',
    '.prettierrc.yaml',
    '.prettierrc.yml',
    '.prettierrc.js',
    '.prettierrc.cjs',
    '.prettierrc.mjs',
    'prettier.config.js',
    'prettier.config.cjs',
    'prettier.config.mjs',
];
const STYLELINT_CONFIGS = [
    '.stylelintrc',
    '.stylelintrc.json',
    '.stylelintrc.yaml',
    '.stylelintrc.yml',
    '.stylelintrc.js',
    '.stylelintrc.cjs',
    'stylelint.config.js',
    'stylelint.config.cjs',
    'stylelint.config.mjs',
];

/** Every Administration source root below the extension, like the commands discover them. */
function sourceRoots(extensionRoot) {
    const roots = [];

    const walk = (directory) => {
        for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
            if (
                !entry.isDirectory() ||
                [
                    'node_modules',
                    'vendor',
                    '.git',
                    '.shopware',
                ].includes(entry.name)
            ) {
                continue;
            }

            const folder = path.join(directory, entry.name);

            if (folder.endsWith(path.join('Resources', 'app', 'administration', 'src'))) {
                roots.push(folder);
            } else {
                walk(folder);
            }
        }
    };

    walk(extensionRoot);

    return roots.sort();
}

/** The nearest own config of a tool between a source root and the extension root, or null. */
function ownConfig(extensionRoot, sourceRoot, names, packageKey) {
    for (let current = sourceRoot; ; current = path.dirname(current)) {
        for (const name of names) {
            if (fs.existsSync(path.join(current, name))) {
                return path.join(current, name);
            }
        }

        const manifest = path.join(current, 'package.json');

        if (fs.existsSync(manifest)) {
            try {
                if (packageKey in JSON.parse(fs.readFileSync(manifest, 'utf8'))) {
                    return manifest;
                }
            } catch {
                // An unreadable package.json carries no config.
            }
        }

        if (current === extensionRoot || path.dirname(current) === current) {
            return null;
        }
    }
}

function relative(extensionRoot, file) {
    return path.relative(extensionRoot, file).split(path.sep).join('/');
}

/** Prettier in list mode: every file that is not formatted is one finding. */
function runPrettier({ extensionRoot, roots, admin }) {
    const started = Date.now();
    const results = roots.map((root) => {
        const config = ownConfig(extensionRoot, root, PRETTIER_CONFIGS, 'prettier');
        const args = [
            path.join(admin, 'node_modules', 'prettier', 'bin', 'prettier.cjs'),
            '--list-different',
            '--ignore-unknown',
            '--no-error-on-unmatched-pattern',
            ...(config ? [] : ['--config', path.join(admin, 'extension-tooling', 'prettier.config.cjs')]),
            `${relative(extensionRoot, root)}/**/*.{js,ts,mjs,cjs}`,
        ];
        const run = spawnSync(process.execPath, args, { cwd: extensionRoot, encoding: 'utf8' });

        return { run, config };
    });
    const crashed = results.find(({ run }) => run.status !== 0 && run.status !== 1);

    if (crashed) {
        return {
            status: 'tooling-error',
            durationMs: Date.now() - started,
            findings: 0,
            diagnostics: [],
            output: crashed.run.stderr,
        };
    }

    const diagnostics = results.flatMap(({ run }) =>
        run.stdout
            .split(/\r?\n/)
            .filter((line) => line.trim() !== '')
            .map((file) => ({
                file: file.trim(),
                rule: 'prettier',
                severity: 'error',
                message: 'File is not formatted with Prettier.',
            })),
    );

    return {
        status: diagnostics.length > 0 ? 'failed' : 'passed',
        durationMs: Date.now() - started,
        findings: diagnostics.length,
        diagnostics,
        configs: results.map(({ config }) => (config ? relative(extensionRoot, config) : 'preset')),
    };
}

/** Stylelint on the SCSS files; warnings are reported, only errors fail. */
function runStylelint({ extensionRoot, roots, admin }) {
    const started = Date.now();
    const diagnostics = [];
    const configs = [];

    for (const root of roots) {
        const config = ownConfig(extensionRoot, root, STYLELINT_CONFIGS, 'stylelint');
        const run = spawnSync(
            process.execPath,
            [
                path.join(admin, 'node_modules', 'stylelint', 'bin', 'stylelint.js'),
                `${relative(extensionRoot, root)}/**/*.scss`,
                '--formatter',
                'json',
                '--allow-empty-input',
                ...(config ? [] : ['--config', path.join(admin, 'extension-tooling', 'stylelint.config.json')]),
            ],
            { cwd: extensionRoot, encoding: 'utf8' },
        );

        configs.push(config ? relative(extensionRoot, config) : 'preset');

        let parsed;

        try {
            // Stylelint 14 prints its JSON to stdout, newer versions to stderr.
            parsed = JSON.parse(run.stdout.trim() || run.stderr.trim() || '[]');
        } catch {
            return {
                status: 'tooling-error',
                durationMs: Date.now() - started,
                findings: 0,
                diagnostics: [],
                output: run.stderr || run.stdout,
            };
        }

        for (const file of parsed) {
            for (const warning of file.warnings ?? []) {
                diagnostics.push({
                    file: relative(extensionRoot, file.source),
                    line: warning.line,
                    column: warning.column,
                    rule: warning.rule,
                    severity: warning.severity === 'error' ? 'error' : 'warning',
                    message: warning.text,
                });
            }
        }
    }

    return {
        status: diagnostics.some((diagnostic) => diagnostic.severity === 'error') ? 'failed' : 'passed',
        durationMs: Date.now() - started,
        findings: diagnostics.length,
        diagnostics,
        configs,
    };
}

/**
 * Runs the requested steps for one extension.
 *
 * @returns {Record<string, object>} step name → result in the shape of the check report's tools
 */
function runQualitySteps(steps, { extensionRoot, admin }) {
    const roots = sourceRoots(extensionRoot);
    const results = {};

    for (const step of steps) {
        if (roots.length === 0) {
            results[step] = { status: 'no-files', durationMs: 0, findings: 0, diagnostics: [] };
        } else {
            results[step] = (step === 'prettier' ? runPrettier : runStylelint)({ extensionRoot, roots, admin });
        }
    }

    return results;
}

/** The text report of the steps, for runs without --format=json. */
function renderQualitySteps(results) {
    const lines = [];

    for (const [step, result] of Object.entries(results)) {
        const errors = result.diagnostics.filter((diagnostic) => diagnostic.severity === 'error').length;

        lines.push(
            `${result.status === 'failed' ? '✖' : result.status === 'passed' ? '✔' : '•'} ${step}: ${result.status}` +
                (result.findings ? ` (${result.findings} finding(s), ${errors} error(s))` : ''),
        );

        for (const diagnostic of result.diagnostics) {
            const position = diagnostic.line === undefined ? '' : `:${diagnostic.line}:${diagnostic.column}`;

            lines.push(
                `    ${diagnostic.file}${position}  ${diagnostic.severity}  ${diagnostic.message}${diagnostic.rule === step ? '' : `  ${diagnostic.rule}`}`,
            );
        }

        if (result.output) {
            lines.push(result.output.trim());
        }
    }

    return lines.join('\n');
}

module.exports = { QUALITY_STEPS, renderQualitySteps, runQualitySteps };
