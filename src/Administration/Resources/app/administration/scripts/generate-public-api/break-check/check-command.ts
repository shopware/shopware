/**
 * @sw-package framework
 *
 * The command behind `composer admin:check-public-api`: reads the arguments, runs the break check on two commits
 * and decides the exit code.
 */
import { parseArgs } from 'node:util';
import type { GitRepository } from '../source/git-source-tree';
import { compareCommits } from './commit-check';
import { breaksOf } from './finding';
import { printAnnotations, printJobSummary } from './github-report';
import type { AnnotationLevel } from './github-report';
import { printFindings } from './print-findings';
import { reportOf } from './report';

/** @private */
export const CHECK_USAGE =
    'Usage: composer admin:check-public-api -- [--github] [--report-only] [--json <file>] <base> <head>\n';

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
 * `jobSummary` is the Markdown for the summary of a GitHub Actions job, only with `--github`. `report` is the JSON
 * report and the file it belongs in, only with `--json`.
 */
export interface CheckResult {
    output: string;
    exitCode: number;
    jobSummary?: string;
    report?: { file: string; content: string };
}

interface CheckOptions {
    base: string;
    head: string;
    github: boolean;
    level: AnnotationLevel;
    json?: string;
}

function optionsOf(args: string[]): CheckOptions | null {
    try {
        const { values, positionals } = parseArgs({
            args,
            allowPositionals: true,
            options: {
                github: { type: 'boolean', default: false },
                'report-only': { type: 'boolean', default: false },
                json: { type: 'string' },
            },
        });
        const [base, head] = positionals;

        return positionals.length === 2 && base !== undefined && head !== undefined
            ? {
                  base,
                  head,
                  github: values.github,
                  level: values['report-only'] ? 'warning' : 'error',
                  json: values.json,
              }
            : null;
    } catch {
        return null;
    }
}

/**
 * @private
 *
 * `--github` adds an annotation per break and the summary of the job. `--report-only` keeps the exit code at 0
 * when the change has unannounced breaks, so the check can run on pull requests before it may block them. A
 * check that cannot read a commit still fails.
 */
export function runCheck(args: string[], { repository, checker, now }: CheckContext): CheckResult {
    const options = optionsOf(args);

    if (options === null) {
        return { output: CHECK_USAGE, exitCode: 2 };
    }

    const { base, head, github, level, json } = options;
    const comparison = compareCommits(repository, base, head);
    const { findings } = comparison;

    return {
        output: github
            ? `${printFindings(findings)}${printAnnotations(findings, level, repository.administration)}`
            : printFindings(findings),
        exitCode: breaksOf(findings).length > 0 && level === 'error' ? 1 : 0,
        ...(github ? { jobSummary: printJobSummary(findings, level) } : {}),
        ...(json === undefined
            ? {}
            : { report: { file: json, content: `${JSON.stringify(reportOf(comparison, checker, now()))}\n` } }),
    };
}
