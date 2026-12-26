#!/usr/bin/env node

/**
 * Checks the JSON that `admin-tooling upgrade --write --json` printed, for the `admin-tooling-package` job of `admin.yml`.
 *
 * The package exits with 0 without running a codemod when it finds nothing to do, and the upgrade script does so
 * for an extension it skips. The exit code therefore does not prove that the codemods ran: the result has to
 * show that the named codemods changed the extension and that the changes were written.
 * `--target` names the codemod group the package has to pick for the `--max-version` of the run.
 */

import { readFileSync } from 'node:fs';
import { parseArgs } from 'node:util';

type Codemod = { id?: unknown; changes?: unknown };

type Extension = { skipped?: unknown; errors?: unknown; codemods?: unknown };

type UpgradeResult = {
    exitCode?: unknown;
    target?: unknown;
    write?: unknown;
    fatalDiagnostics?: unknown;
    extensions?: unknown;
};

const isNonEmptyList = (value: unknown): boolean => Array.isArray(value) && value.length > 0;

/** What keeps the result from proving that every named codemod changed the one extension. Empty when it does. */
export function upgradeProblems(result: unknown, changedCodemods: readonly string[], expectedTarget?: string): string[] {
    if (typeof result !== 'object' || result === null) {
        return ['the output is not a JSON object'];
    }

    const { exitCode, target, write, fatalDiagnostics, extensions } = result as UpgradeResult;
    const problems: string[] = [];

    if (exitCode !== 0) {
        problems.push(`exitCode is ${JSON.stringify(exitCode)} instead of 0`);
    }

    if (expectedTarget !== undefined && target !== expectedTarget) {
        problems.push(`target is ${JSON.stringify(target)} instead of "${expectedTarget}"`);
    }

    if (write !== true) {
        problems.push('the run did not write (write is not true)');
    }

    if (isNonEmptyList(fatalDiagnostics)) {
        problems.push(`fatalDiagnostics: ${JSON.stringify(fatalDiagnostics)}`);
    }

    if (!Array.isArray(extensions) || extensions.length !== 1) {
        return [...problems, `expected one extension, got ${Array.isArray(extensions) ? extensions.length : 'none'}`];
    }

    const { skipped, errors, codemods } = extensions[0] as Extension;

    if (skipped !== null && skipped !== undefined) {
        problems.push(`the extension was skipped: ${JSON.stringify(skipped)}`);
    }

    if (isNonEmptyList(errors)) {
        problems.push(`the extension has errors: ${JSON.stringify(errors)}`);
    }

    const reports = Array.isArray(codemods) ? (codemods as Codemod[]) : [];

    for (const id of changedCodemods) {
        const report = reports.find((codemod) => codemod.id === id);

        if (report === undefined) {
            problems.push(`codemod "${id}" did not run`);
        } else if (typeof report.changes !== 'number' || report.changes < 1) {
            problems.push(`codemod "${id}" changed nothing (changes is ${JSON.stringify(report.changes)})`);
        }
    }

    return problems;
}

function main(): void {
    const { values, positionals } = parseArgs({
        options: { changed: { type: 'string', multiple: true }, target: { type: 'string' } },
        allowPositionals: true,
    });
    const changed = values.changed ?? [];

    if (positionals.length !== 1 || changed.length === 0) {
        process.stderr.write('usage: admin-tooling-result.ts <result.json> [--target <group>] --changed <codemod id>...\n');
        process.exit(2);
    }

    let result: unknown;

    try {
        result = JSON.parse(readFileSync(positionals[0], 'utf8'));
    } catch (error) {
        process.stderr.write(`${positionals[0]} holds no JSON: ${error instanceof Error ? error.message : String(error)}\n`);
        process.exit(1);
    }

    const problems = upgradeProblems(result, changed, values.target);

    if (problems.length > 0) {
        process.stderr.write(
            `The result does not show that the codemods ran:\n${problems.map((problem) => `- ${problem}`).join('\n')}\n`,
        );
        process.exit(1);
    }

    process.stdout.write(`The codemods ${changed.join(', ')} changed the extension and the changes were written.\n`);
}

// Run the script if called directly
if (import.meta.url === `file://${process.argv[1]}`) {
    main();
}
