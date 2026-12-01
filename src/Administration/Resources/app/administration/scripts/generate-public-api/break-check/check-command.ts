/**
 * @sw-package framework
 *
 * The command behind `composer admin:check-public-api`: reads the arguments, runs the break check on two commits
 * and decides the exit code.
 */
import { parseArgs } from 'node:util';
import type { GitRepository } from '../source/git-source-tree';
import { compareCommits } from './commit-check';
import { printFindings } from './print-findings';
import { reportOf } from './report';

/** @private */
export const CHECK_USAGE = 'Usage: composer admin:check-public-api -- [--report-only] [--json <file>] <base> <head>\n';

/** @private */
export interface CheckContext {
    repository: GitRepository;
    /** The commit of the checkout that runs the check. */
    checker: string;
    now: () => Date;
}

/**
 * @private
 *
 * `report` is the JSON report and the file it belongs in, only with `--json`.
 */
export interface CheckResult {
    output: string;
    exitCode: number;
    report?: { file: string; content: string };
}

interface CheckOptions {
    base: string;
    head: string;
    reportOnly: boolean;
    json?: string;
}

function optionsOf(args: string[]): CheckOptions | null {
    try {
        const { values, positionals } = parseArgs({
            args,
            allowPositionals: true,
            options: {
                'report-only': { type: 'boolean', default: false },
                json: { type: 'string' },
            },
        });
        const [base, head] = positionals;

        return positionals.length === 2 && base !== undefined && head !== undefined
            ? { base, head, reportOnly: values['report-only'], json: values.json }
            : null;
    } catch {
        return null;
    }
}

/**
 * @private
 *
 * `--report-only` keeps the exit code at 0 when the change has unannounced breaks, so the check can run on pull
 * requests before it may block them. A check that cannot read a commit still fails.
 */
export function runCheck(args: string[], { repository, checker, now }: CheckContext): CheckResult {
    const options = optionsOf(args);

    if (options === null) {
        return { output: CHECK_USAGE, exitCode: 2 };
    }

    const comparison = compareCommits(repository, options.base, options.head);
    const hasBreaks = comparison.findings.some(({ group }) => group === 'Break');

    return {
        output: printFindings(comparison.findings),
        exitCode: hasBreaks && !options.reportOnly ? 1 : 0,
        ...(options.json === undefined
            ? {}
            : {
                  report: {
                      file: options.json,
                      content: `${JSON.stringify(reportOf(comparison, checker, now()))}\n`,
                  },
              }),
    };
}
