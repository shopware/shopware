/**
 * Posts a per-shard summary of the acceptance jobs of a workflow run to Slack.
 *
 * Required env:
 *   REPO                    owner/repo (github.repository)
 *   RUN_ID                  workflow run id (github.run_id)
 *   GH_TOKEN                token for the GitHub API (github.token)
 *   SLACK_ATS_WORKFLOW_URL  Slack incoming-webhook URL
 * Optional env:
 *   RUN_LABEL               first line of the message, to tell concurrent runs apart (e.g. "Major")
 */

import {
    HttpError,
    REQUEST_RETRY_DELAYS_MS,
    REQUEST_TIMEOUT_MS,
    describeError,
    withRetry,
} from './push-coverage-to-getdx.ts';

/**
 * The jobs endpoint answers 502 for some large runs at 100 jobs per page, on every attempt.
 */
export const JOBS_PER_PAGE = 50;

export interface WorkflowJob {
    id: number;
    name: string;
    conclusion: string | null;
}

type Sleep = (ms: number) => Promise<void>;

const ACCEPTANCE_JOB_MARKER = 'acceptance (';

// The optional major token distinguishes the major variant from the regular run.
const ACCEPTANCE_JOB_PATTERN =
    /acceptance \((?<name>[^,]+), (?:(?<major>major), )?(?<php>[^,]+), (?<shard>\d+), (?<shardCount>\d+), (?<currents>true|false)\)/;

export function runJobsUrl(apiUrl: string, repo: string, runId: string, page: number): string {
    return `${apiUrl}/repos/${repo}/actions/runs/${runId}/jobs?per_page=${JOBS_PER_PAGE}&page=${page}`;
}

async function fetchRunJobsPage(url: string, token: string, fetchImpl: typeof fetch): Promise<WorkflowJob[]> {
    const response = await fetchImpl(url, {
        headers: {
            Authorization: `Bearer ${token}`,
            Accept: 'application/vnd.github+json',
            'X-GitHub-Api-Version': '2022-11-28',
        },
        signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS),
    });

    if (!response.ok) {
        throw new HttpError(`GitHub API returned ${response.status} for ${url}: ${await response.text()}`, response.status);
    }

    const body = (await response.json()) as { jobs?: WorkflowJob[] };
    if (!Array.isArray(body.jobs)) {
        throw new Error(`GitHub API returned no job list for ${url}`);
    }

    return body.jobs;
}

/**
 * Collects every job of the run, page by page.
 */
export async function fetchRunJobs(
    apiUrl: string,
    repo: string,
    runId: string,
    token: string,
    sleep: Sleep,
    fetchImpl: typeof fetch = fetch,
): Promise<WorkflowJob[]> {
    const jobs: WorkflowJob[] = [];

    for (let page = 1; ; page++) {
        const url = runJobsUrl(apiUrl, repo, runId, page);
        // Reading is safe to repeat: retried on network errors, timeouts, 429 and 5xx.
        const pageJobs = await withRetry(
            `GitHub jobs request (page ${page})`,
            () => fetchRunJobsPage(url, token, fetchImpl),
            sleep,
        );
        jobs.push(...pageJobs);

        if (pageJobs.length < JOBS_PER_PAGE) {
            return jobs;
        }
    }
}

type SortKey = [boolean, boolean, string, number, boolean];

function sortKey(job: WorkflowJob): SortKey | null {
    const parsed = ACCEPTANCE_JOB_PATTERN.exec(job.name)?.groups;
    if (!parsed) {
        return null;
    }

    return [
        parsed.name === 'Install', // Install last
        parsed.major !== undefined, // non-major first
        parsed.php, // PHP version
        Number(parsed.shard), // shard order
        parsed.currents === 'false', // currents=false last
    ];
}

function compareSortKeys(a: SortKey | null, b: SortKey | null): number {
    // A job name the pattern does not know is still reported, after the ones it knows.
    if (a === null || b === null) {
        return Number(a === null) - Number(b === null);
    }

    for (let index = 0; index < a.length; index++) {
        if (a[index] !== b[index]) {
            return a[index] < b[index] ? -1 : 1;
        }
    }

    return 0;
}

/**
 * Keeps only the acceptance jobs (named "acceptance (...)") and sorts them for stable, readable output:
 * non-major before major, then PHP/shard, Install last.
 */
export function selectAcceptanceJobs(jobs: readonly WorkflowJob[]): WorkflowJob[] {
    return jobs
        .filter((job) => job.name.includes(ACCEPTANCE_JOB_MARKER))
        .map((job) => ({ job, key: sortKey(job) }))
        .sort((a, b) => compareSortKeys(a.key, b.key))
        .map(({ job }) => job);
}

function jobLine(job: WorkflowJob, repo: string, runId: string): string {
    const link = `( https://github.com/${repo}/actions/runs/${runId}/job/${job.id} )`;

    switch (job.conclusion) {
        case 'success':
            return `✅ ${job.name}`;
        case 'failure':
        case 'cancelled':
            return `❌ ${job.name} ${link}`;
        case 'skipped':
            return `⏭️ ${job.name}`;
        default:
            return `❓ ${job.name} ${link}`;
    }
}

export function buildMessage(jobs: readonly WorkflowJob[], repo: string, runId: string, runLabel = ''): string {
    const lines = jobs.map((job) => jobLine(job, repo, runId));
    if (runLabel !== '') {
        lines.unshift(`*${runLabel}*`);
    }

    return lines.join('\n');
}

export async function postToSlack(webhookUrl: string, message: string, fetchImpl: typeof fetch = fetch): Promise<void> {
    const response = await fetchImpl(webhookUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ message }),
        signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS),
    });

    if (!response.ok) {
        throw new HttpError(`Slack webhook POST failed with ${response.status}: ${await response.text()}`, response.status);
    }
}

function isRateLimited(error: unknown): boolean {
    return error instanceof HttpError && error.status === 429;
}

export interface ReportOptions {
    apiUrl: string;
    repo: string;
    runId: string;
    token: string;
    webhookUrl: string;
    runLabel?: string;
}

export async function reportAcceptanceStatus(
    options: ReportOptions,
    sleep: Sleep,
    fetchImpl: typeof fetch = fetch,
): Promise<string> {
    const jobs = await fetchRunJobs(options.apiUrl, options.repo, options.runId, options.token, sleep, fetchImpl);
    const acceptanceJobs = selectAcceptanceJobs(jobs);

    // A summary without a single shard would look like a report but say nothing.
    if (acceptanceJobs.length === 0) {
        throw new Error(`run ${options.runId} has no acceptance job among its ${jobs.length} job(s)`);
    }

    const message = buildMessage(acceptanceJobs, options.repo, options.runId, options.runLabel);
    // Retried on 429 only: after a timeout or a 5xx Slack may have taken the message, and a retry would post it twice.
    await withRetry(
        'Slack webhook request',
        () => postToSlack(options.webhookUrl, message, fetchImpl),
        sleep,
        REQUEST_RETRY_DELAYS_MS,
        console.warn,
        isRateLimited,
    );

    return message;
}

function requireEnv(name: string): string {
    const value = process.env[name];
    if (!value) {
        throw new Error(`missing required environment variable ${name}`);
    }

    return value;
}

async function run(): Promise<void> {
    const message = await reportAcceptanceStatus(
        {
            apiUrl: process.env.GITHUB_API_URL || 'https://api.github.com',
            repo: requireEnv('REPO'),
            runId: requireEnv('RUN_ID'),
            token: requireEnv('GH_TOKEN'),
            webhookUrl: requireEnv('SLACK_ATS_WORKFLOW_URL'),
            runLabel: process.env.RUN_LABEL,
        },
        (ms) => new Promise<void>((resolve) => setTimeout(resolve, ms)),
    );

    console.log(`Posted the acceptance status to Slack:\n${message}`);
}

if (import.meta.url === `file://${process.argv[1]}`) {
    run().catch((error: unknown) => {
        console.error(`::error title=Acceptance status to Slack::${describeError(error)}`);
        process.exit(1);
    });
}
