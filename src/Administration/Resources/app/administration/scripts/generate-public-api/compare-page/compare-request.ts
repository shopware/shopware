/**
 * @sw-package framework
 *
 * What the compare page shows for an address: a stored report, a notice, or a comparison in the browser.
 * `compare-session.ts` loads it, and `view/compare-page.vue` draws it.
 */
import { ReportError } from '../break-check/report';
import type { PullRequestPointer, Report } from '../break-check/report';
import { isCommitHash, shortCommit } from '../source/commit-hash';
import type { BrowserReportStore } from './browser-report-store';
import type { Comparison, GitHub } from './github';
import type { ReportStore } from './report-store';

/**
 * @private
 *
 * A pull request, maybe with the two commits of one of its reports, or two revisions: branches, tags or hashes.
 */
export type CompareRequest = { pullRequest: number; base?: string; head?: string } | { base: string; head: string };

type PullRequestRequest = Extract<CompareRequest, { pullRequest: number }>;

/** The reports of the comparisons in this browser. */
type KeptReports = Pick<BrowserReportStore, 'reportOf'>;

/** @private */
export interface Link {
    text: string;
    href: string;
}

/**
 * @private
 *
 * A status line, with a link and the offer to compare in the browser where the reader can go on.
 */
export interface Notice {
    text: string;
    failed?: boolean;
    link?: Link;
    compareHere?: boolean;
}

/**
 * @private
 *
 * A line above a stored report.
 */
export interface Note {
    text: string;
    link?: Link;
}

/**
 * @private
 *
 * Where a report comes from: the pipeline stored it, or this browser compared it.
 */
export type ReportSource = 'pipeline' | 'browser';

/**
 * @private
 *
 * `askAgain` means that the pipeline is still building the report.
 */
export type Outcome =
    | { show: 'report'; report: Report; from: ReportSource; note?: Note }
    | { show: 'notice'; notice: Notice; askAgain?: boolean }
    | { show: 'live'; comparison: Comparison };

interface Sources {
    store: ReportStore;
    github: GitHub;
    now: () => Date;
}

/**
 * The job of `public-api-report.yml` stops after 15 minutes. A report that is building for longer belongs to a run
 * that stopped without marking it as failed, for example on a lost runner.
 */
const BUILDING_AT_MOST = 30 * 60 * 1000;

/**
 * @private
 *
 * The entry of the report that an address opens: the id of its unit, the key of the entry and the tab it shows.
 */
export interface OpenedEntry {
    unit: string;
    line: string;
    tab?: string;
}

/** @private */
export function openedEntryOf(values: URLSearchParams): OpenedEntry | null {
    const unit = values.get('unit');
    const line = values.get('entry');
    const tab = values.get('tab');

    return unit && line ? { unit, line, ...(tab ? { tab } : {}) } : null;
}

/** @private */
export function requestOf(values: URLSearchParams): CompareRequest | null {
    const pullRequest = Number(values.get('pr'));
    const base = values.get('base')?.trim();
    const head = values.get('head')?.trim();

    if (Number.isInteger(pullRequest) && pullRequest > 0) {
        return base && head ? { pullRequest, base, head } : { pullRequest };
    }

    return base && head ? { base, head } : null;
}

/**
 * @private
 *
 * Reads what a person typed into the field: `20959`, `#20959`, a pull request link, or `base...head`.
 */
export function requestFromText(text: string): CompareRequest | null {
    const value = text.trim();
    const pullRequest = /^(?:#|.*\/pull\/)?(\d+)\/?$/.exec(value);

    if (pullRequest !== null) {
        return Number(pullRequest[1]) > 0 ? { pullRequest: Number(pullRequest[1]) } : null;
    }

    const revisions = /^(\S+?)\s*(?:\.{2,3}|\s)\s*(\S+)$/.exec(value);

    return revisions === null ? null : { base: revisions[1], head: revisions[2] };
}

/**
 * @private
 *
 * How the field shows a request. The commits of a stored report stay in the address only.
 */
export function requestText(request: CompareRequest): string {
    return 'pullRequest' in request ? `#${request.pullRequest}` : `${request.base}...${request.head}`;
}

/**
 * @private
 *
 * The address of a request, and of the entry of its report that is open, so a link opens the same entry.
 */
export function addressOf(request: CompareRequest, opened: OpenedEntry | null = null): string {
    const values =
        'pullRequest' in request
            ? {
                  pr: String(request.pullRequest),
                  ...(request.base && request.head ? { base: request.base, head: request.head } : {}),
              }
            : { base: request.base, head: request.head };
    const entry = opened && { unit: opened.unit, entry: opened.line, ...(opened.tab ? { tab: opened.tab } : {}) };

    return `?${new URLSearchParams({ ...values, ...entry }).toString()}`;
}

function offer(text: string): Outcome {
    return { show: 'notice', notice: { text, compareHere: true } };
}

/** The two commits of a report that a commit status links to. */
function commitsOf({ base, head }: PullRequestRequest): Comparison | null {
    return isCommitHash(base) && isCommitHash(head) ? { base, head } : null;
}

/** The commits that a comparison in the browser compares. */
async function commitsToCompare(request: CompareRequest, github: GitHub): Promise<Comparison> {
    if ('pullRequest' in request) {
        return commitsOf(request) ?? github.comparisonOfPullRequest(request.pullRequest);
    }

    const [base, head] = await Promise.all([
        github.commitOf(request.base),
        github.commitOf(request.head),
    ]);

    return { base, head };
}

async function liveOutcome(request: CompareRequest, github: GitHub): Promise<Outcome> {
    return { show: 'live', comparison: await commitsToCompare(request, github) };
}

async function newerPushNote(pullRequest: number, shownHead: string, github: GitHub): Promise<Note | undefined> {
    const head = await github
        .headOfPullRequest(pullRequest)
        .catch(() => /* Only a hint: without an answer of GitHub, the report stays as it is. */ shownHead);

    return head === shownHead ? undefined : { text: `A newer push, ${shortCommit(head)}, has no report yet.` };
}

async function linkedReport(
    pullRequest: number,
    commits: Comparison,
    pointer: PullRequestPointer,
    store: ReportStore,
): Promise<Outcome> {
    const report = await store.reportOf(commits.base, commits.head);

    if (report === null) {
        return offer('The pipeline has no report of these commits. Reports expire after 30 days.');
    }

    return pointer.state === 'none' || pointer.head === commits.head
        ? { show: 'report', report, from: 'pipeline' }
        : {
              show: 'report',
              report,
              from: 'pipeline',
              note: {
                  text: 'This report is of an older push.',
                  link: { text: 'Show the latest report', href: addressOf({ pullRequest }) },
              },
          };
}

function failedRun(text: string, runUrl: string): Outcome {
    return {
        show: 'notice',
        notice: { text, failed: true, link: { text: 'Open the run', href: runUrl }, compareHere: true },
    };
}

async function latestReport(
    pullRequest: number,
    pointer: PullRequestPointer,
    { store, github, now }: Sources,
): Promise<Outcome> {
    switch (pointer.state) {
        case 'none':
            return offer(
                `The pipeline has no report of pull request #${pullRequest}. It reports on pull requests into trunk that change the Administration, and keeps a report for 30 days.`,
            );
        case 'building':
            if (now().getTime() - new Date(pointer.updatedAt).getTime() > BUILDING_AT_MOST) {
                return failedRun(`The pipeline did not finish the report of ${shortCommit(pointer.head)}.`, pointer.runUrl);
            }

            return {
                show: 'notice',
                notice: {
                    text: `The pipeline is building the report of ${shortCommit(pointer.head)}.`,
                    link: { text: 'Open the run', href: pointer.runUrl },
                },
                askAgain: true,
            };
        case 'failed':
            return failedRun(`The pipeline failed to build the report of ${shortCommit(pointer.head)}.`, pointer.runUrl);
        default: {
            const report = await store.reportOf(pointer.base, pointer.head);

            return report === null
                ? offer('The report of the pipeline expired after 30 days.')
                : {
                      show: 'report',
                      report,
                      from: 'pipeline',
                      note: await newerPushNote(pullRequest, report.head, github),
                  };
        }
    }
}

async function pullRequestOutcome(request: PullRequestRequest, sources: Sources): Promise<Outcome> {
    const pointer = await sources.store.pointerOf(request.pullRequest);
    const commits = commitsOf(request);

    if (pointer === null) {
        return liveOutcome(request, sources.github);
    }

    return commits === null
        ? latestReport(request.pullRequest, pointer, sources)
        : linkedReport(request.pullRequest, commits, pointer, sources.store);
}

async function revisionsOutcome(request: { base: string; head: string }, sources: Sources): Promise<Outcome> {
    const comparison = await commitsToCompare(request, sources.github);
    const report = await sources.store.reportOf(comparison.base, comparison.head);

    return report === null ? { show: 'live', comparison } : { show: 'report', report, from: 'pipeline' };
}

async function storedOutcome(request: CompareRequest, sources: Sources, live: boolean): Promise<Outcome> {
    try {
        if (live) {
            return await liveOutcome(request, sources.github);
        }

        return await ('pullRequest' in request ? pullRequestOutcome(request, sources) : revisionsOutcome(request, sources));
    } catch (error) {
        if (error instanceof ReportError) {
            return { show: 'notice', notice: { text: error.message, failed: true, compareHere: true } };
        }

        throw error;
    }
}

/** A comparison of the same commits with the same checker finds the same, so a kept report spares the work. */
async function keptReportOr(otherwise: Outcome, comparison: Comparison, kept: KeptReports): Promise<Outcome> {
    const report = await kept.reportOf(comparison.base, comparison.head);

    return report === null ? otherwise : { show: 'report', report, from: 'browser' };
}

/**
 * @private
 *
 * With `live`, the page compares in the browser and asks the store nothing. A stored report or pointer that the
 * page can't read becomes the offer to compare in the browser. Where `kept` holds a report of the commits that
 * the page would compare or offer to compare, the page shows it instead.
 */
export async function outcomeOf(
    request: CompareRequest,
    { live, kept, ...sources }: Sources & { live: boolean; kept: KeptReports },
): Promise<Outcome> {
    const outcome = await storedOutcome(request, sources, live);

    if (outcome.show === 'live') {
        return keptReportOr(outcome, outcome.comparison, kept);
    }

    if (outcome.show !== 'notice' || outcome.notice.compareHere !== true) {
        return outcome;
    }

    const comparison = await commitsToCompare(request, sources.github).catch(
        () => /* Without the commits, the reader can still compare here. */ null,
    );

    return comparison === null ? outcome : keptReportOr(outcome, comparison, kept);
}
