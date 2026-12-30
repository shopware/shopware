/**
 * @sw-package framework
 *
 * Runs the break check on two commits of this repository:
 *
 *     composer admin:check-public-api -- [--github] [--report-only] [--json <file>] [--details <url>] <base> <head>
 *
 * It prints the findings of the change and fails when it has unannounced breaks.
 */
import fs from 'node:fs';
import { runCheck } from './break-check/check-command';
import { ADMINISTRATION_ROOT } from './source/checkout';
import { repositoryOf, resolveCommit } from './source/git-source-tree';

const repository = repositoryOf(ADMINISTRATION_ROOT);
const { output, exitCode, jobSummary, report } = runCheck(process.argv.slice(2), {
    repository,
    checker: resolveCommit(repository, 'HEAD'),
    now: () => new Date(),
});
const jobSummaryFile = process.env.GITHUB_STEP_SUMMARY;

if (jobSummary !== undefined && jobSummaryFile !== undefined) {
    fs.appendFileSync(jobSummaryFile, jobSummary);
}

if (report !== undefined) {
    fs.writeFileSync(report.file, report.content);
}

(exitCode === 2 ? process.stderr : process.stdout).write(output);
process.exitCode = exitCode;
