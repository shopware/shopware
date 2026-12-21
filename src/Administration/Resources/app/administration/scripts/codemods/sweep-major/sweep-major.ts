/**
 * @sw-package framework
 *
 * Runs the sweep of a major over the Administration: `sw-deprecation-rules/sweep-major-deprecations` with a config of
 * its own, pass after pass until nothing changes, then once more on the changed files to remove the declarations the
 * sweep left unused. At the end it deletes the specs left without a test. Files still changing after `MAX_PASSES`
 * passes are listed as unfinished.
 *
 * It applies the fixes itself instead of `eslint --fix`, so it can count them and re-lint only what changed.
 */
import fs from 'node:fs';
import path from 'node:path';
import { ESLint, type Linter } from 'eslint';
import tseslint from 'typescript-eslint';
import vueParser from 'vue-eslint-parser';
import sweepRule from '../../../eslint-rules/deprecation-rules/sweep-major-deprecations';
import twigVue from '../../../twigVuePlugin/lib';

/** The id of the sweep rule in the config. */
const RULE_ID = 'sw-deprecation-rules/sweep-major-deprecations';

/** A major as the tag of a deprecation marker names it, like `v6.8.0`. */
const MAJOR = /^v\d+\.\d+\.0$/;

/** Enough passes for nested branches and chains of unused declarations; a run that needs more stops there. */
const MAX_PASSES = 20;

/** The byte order mark, which ESLint leaves out of the text its fix ranges count in. */
const BYTE_ORDER_MARK = '﻿';

/** The fixes that remove a test, after which a spec may be left with none. */
const TEST_REMOVALS = new Set(['deprecatedTest', 'emptyDescribe']);

/** The report of a spec whose tests may come from a helper, which matters only once the sweep removed some. */
const CALLS_WITHOUT_TEST = 'specWithoutTest';

/**
 * What the passes of a sweep collect: the applied fixes by kind, the changed files, the files the sweep removed a test
 * from, and the last messages of every linted file.
 */
interface SweepState {
    applied: Record<string, number>;
    changed: Set<string>;
    testsRemoved: Set<string>;
    messages: Map<string, Linter.LintMessage[]>;
}

/**
 * What a sweep did: the fixes it applied by kind, the files it changed and deleted, the files still changing after
 * its last pass, and the sites it left for a person, `fatal` for a file that does not parse. Paths are relative to
 * the root it ran in.
 */
export interface SweepResult {
    applied: Record<string, number>;
    changedFiles: string[];
    deletedSpecs: string[];
    unfinished: string[];
    left: { file: string; line: number; column: number; message: string; fatal: boolean }[];
}

/**
 * The flat config of one sweep pass: the rule alone on scripts, specs and Twig templates. Inline disable comments
 * do not count, so the sweep sees every site.
 */
function sweepConfig(version: string, removeUnused: boolean): Linter.Config[] {
    const plugins: Record<string, ESLint.Plugin> = {
        'sw-deprecation-rules': { rules: { 'sweep-major-deprecations': sweepRule } },
    };
    const rules: Linter.RulesRecord = { [RULE_ID]: ['error', { version, removeUnused }] };

    return [
        { ignores: ['**/*.d.ts'] },
        { linterOptions: { noInlineConfig: true, reportUnusedDisableDirectives: 'off' } },
        {
            files: ['**/*.js'],
            languageOptions: { ecmaVersion: 'latest', sourceType: 'module' },
            plugins,
            rules,
        },
        {
            files: ['**/*.ts'],
            languageOptions: { parser: tseslint.parser, sourceType: 'module' },
            plugins,
            rules,
        },
        {
            files: ['**/*.html.twig'],
            languageOptions: { parser: vueParser, sourceType: 'module' },
            processor: { meta: { name: 'twig-vue' }, ...twigVue.processors['twig-vue'] } as Linter.Processor,
            plugins,
            rules,
        },
    ];
}

/**
 * `text` with the fixes of `messages` that do not overlap applied, and those messages. Overlapping fixes come in the
 * next pass, like ESLint's own `--fix` does it.
 */
function applyFixes(text: string, messages: Linter.LintMessage[]): { output: string; applied: Linter.LintMessage[] } {
    const sorted = messages
        .flatMap((message) => (message.fix ? [{ message, fix: message.fix }] : []))
        .sort((a, b) => a.fix.range[0] - b.fix.range[0] || a.fix.range[1] - b.fix.range[1]);
    const applied: Linter.LintMessage[] = [];
    let output = '';
    let position = 0;

    sorted.forEach(({ message, fix }) => {
        const { range, text: replacement } = fix;

        if (range[0] < position) {
            return;
        }

        output += text.slice(position, range[0]) + replacement;
        position = range[1];
        applied.push(message);
    });

    return { output: output + text.slice(position), applied };
}

/**
 * Applies the fixes of the sweep to one linted file and returns the messages it applied.
 */
function fixFile(file: string, messages: Linter.LintMessage[]): Linter.LintMessage[] {
    const source = fs.readFileSync(file, 'utf8');
    const bom = source.startsWith(BYTE_ORDER_MARK) ? BYTE_ORDER_MARK : '';
    const { output, applied } = applyFixes(source.slice(bom.length), messages);

    if (applied.length > 0) {
        fs.writeFileSync(file, bom + output);
    }

    return applied;
}

/**
 * The files to lint again after `changed`: the changed ones, and the script of a component whose template changed,
 * because the sweep keeps a member while its template still uses it.
 */
function filesAfter(changed: string[]): string[] {
    const scripts = changed
        .filter((file) => file.endsWith('.html.twig'))
        .flatMap((file) => ['index.js', 'index.ts'].map((name) => path.join(path.dirname(file), name)))
        .filter((file) => fs.existsSync(file));

    return [...new Set([...changed, ...scripts])];
}

/**
 * Lints `patterns` with `eslint` and fixes them pass after pass until nothing changes, collecting into `state`.
 * Returns the files the last pass changed when it reached `MAX_PASSES`, which may need more passes.
 */
async function lintUntilStable(eslint: ESLint, patterns: string[], state: SweepState): Promise<string[]> {
    let targets = patterns;

    for (let pass = 0; pass < MAX_PASSES && targets.length > 0; pass += 1) {
        const results = await eslint.lintFiles(targets);
        const changedNow: string[] = [];

        results.forEach(({ filePath, messages }) => {
            const own = messages.filter((message) => message.ruleId === RULE_ID || message.fatal);
            const applied = fixFile(filePath, own);

            state.messages.set(filePath, own);
            applied.forEach(({ messageId = 'fix' }) => {
                state.applied[messageId] = (state.applied[messageId] ?? 0) + 1;

                if (TEST_REMOVALS.has(messageId)) {
                    state.testsRemoved.add(filePath);
                }
            });

            if (applied.length > 0) {
                changedNow.push(filePath);
                state.changed.add(filePath);
            }
        });

        targets = filesAfter(changedNow);
    }

    return targets;
}

/**
 * Deletes the specs the sweep removed the last test from, and their `.spec/` folder when it is empty then. A spec
 * that had no test before stays and is left for a person.
 */
function deleteEmptySpecs({ messages, testsRemoved }: SweepState): string[] {
    const empty = [...messages]
        .filter(([file]) => testsRemoved.has(file))
        .filter(([, fileMessages]) => fileMessages.some((message) => message.messageId === 'emptySpecFile'))
        .map(([file]) => file);

    empty.forEach((file) => {
        fs.rmSync(file);

        const folder = path.dirname(file);

        if (folder.endsWith('.spec') && fs.readdirSync(folder).length === 0) {
            fs.rmdirSync(folder);
        }
    });

    return empty;
}

/**
 * Sweeps the major `version`, like `v6.8.0`, from the files below `paths` of `root`, the Administration. It writes
 * the files and deletes the empty specs; review the result with `git diff`.
 */
export async function sweepMajor({
    root,
    version,
    paths,
}: {
    root: string;
    version: string;
    paths: string[];
}): Promise<SweepResult> {
    if (!MAJOR.test(version)) {
        throw new Error(`"${version}" is no major of the form vX.Y.0, for example v6.8.0.`);
    }

    const state: SweepState = { applied: {}, changed: new Set(), testsRemoved: new Set(), messages: new Map() };
    const options = { cwd: root, overrideConfigFile: true, errorOnUnmatchedPattern: false } as const;

    // The second phase lints every file the first one changed, so only its leftovers are unfinished.
    await lintUntilStable(new ESLint({ ...options, overrideConfig: sweepConfig(version, false) }), paths, state);
    const unfinished = await lintUntilStable(
        new ESLint({ ...options, overrideConfig: sweepConfig(version, true) }),
        [...state.changed],
        state,
    );

    const deleted = deleteEmptySpecs(state);
    const relative = (file: string) => path.relative(root, file).split(path.sep).join('/');
    const isLeft = (file: string, message: Linter.LintMessage) =>
        !message.fix && (message.messageId !== CALLS_WITHOUT_TEST || state.testsRemoved.has(file));
    const left = [...state.messages]
        .filter(([file]) => !deleted.includes(file))
        .flatMap(([file, messages]) =>
            messages
                .filter((message) => isLeft(file, message))
                .map(({ line, column, message, fatal = false }) => ({ file: relative(file), line, column, message, fatal })),
        );

    return {
        applied: state.applied,
        changedFiles: [...state.changed]
            .filter((file) => !deleted.includes(file))
            .map(relative)
            .sort(),
        deletedSpecs: deleted.map(relative).sort(),
        unfinished: unfinished.map(relative).sort(),
        left,
    };
}

/**
 * The summary of a sweep for the terminal: what it changed, and every site it left for a person.
 */
export function formatSummary(version: string, result: SweepResult): string {
    const total = Object.values(result.applied).reduce((sum, count) => sum + count, 0);
    const kinds = Object.entries(result.applied).map(([kind, count]) => `  ${kind.padEnd(20)} ${count}`);
    const left = result.left.map(({ file, line, column, message }) => `  ${file}:${line}:${column}  ${message}`);

    return [
        `Swept ${version}: ${total} changes in ${result.changedFiles.length} files.`,
        ...kinds,
        `Deleted specs without a test: ${result.deletedSpecs.length}`,
        ...result.deletedSpecs.map((file) => `  ${file}`),
        `Unfinished after ${MAX_PASSES} passes, run the sweep again: ${result.unfinished.length}`,
        ...result.unfinished.map((file) => `  ${file}`),
        `Left for a person: ${result.left.length}`,
        ...left,
        '',
    ].join('\n');
}
