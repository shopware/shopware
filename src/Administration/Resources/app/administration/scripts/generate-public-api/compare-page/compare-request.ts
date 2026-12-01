/**
 * @sw-package framework
 *
 * What the compare page shows for an address: a stored report, a notice, or a comparison in the browser.
 * `compare-session.ts` loads it, and `view/compare-page.vue` draws it.
 */
import { ReportError } from '../break-check/report';
import type { PullRequestPointer, Report } from '../break-check/report';
import { isCommitHash, shortCommit } from '../source/commit-hash';
import type { Comparison, GitHub } from './github';
import type { ReportStore } from './report-store';

/**
 * @private
 *
 * A pull request, maybe with the two commits of one of its reports, or two revisions: branches, tags or hashes.
 */
export type CompareRequest = { pullRequest: number; base?: string; head?: string } | { base: string; head: string };

type PullRequestRequest = Extract<CompareRequest, { pullRequest: number }>;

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
 * `askAgain` means that the pipeline is still building the report.
 */
export type Outcome =
    | { show: 'report'; report: Report; note?: Note }
    | { show: 'notice'; notice: Notice; askAgain?: boolean }
    | { show: 'live'; comparison: Comparison };

interface Sources {
    store: ReportStore;
    github: GitHub;
}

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

async function liveOutcome(request: PullRequestRequest, github: GitHub): Promise<Outcome> {
    return {
        show: 'live',
        comparison: commitsOf(request) ?? (await github.comparisonOfPullRequest(request.pullRequest)),
    };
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
        ? { show: 'report', report }
        : {
              show: 'report',
              report,
              note: {
                  text: 'This report is of an older push.',
                  link: { text: 'Show the latest report', href: addressOf({ pullRequest }) },
              },
          };
}

async function latestReport(pullRequest: number, pointer: PullRequestPointer, { store, github }: Sources): Promise<Outcome> {
    switch (pointer.state) {
        case 'none':
            return offer(
                `The pipeline has no report of pull request #${pullRequest}. It reports on pull requests into trunk that change the Administration, and keeps a report for 30 days.`,
            );
        case 'building':
            return {
                show: 'notice',
                notice: {
                    text: `The pipeline is building the report of ${shortCommit(pointer.head)}.`,
                    link: { text: 'Open the run', href: pointer.runUrl },
                },
                askAgain: true,
            };
        case 'failed':
            return {
                show: 'notice',
                notice: {
                    text: `The pipeline failed to build the report of ${shortCommit(pointer.head)}.`,
                    failed: true,
                    link: { text: 'Open the run', href: pointer.runUrl },
                    compareHere: true,
                },
            };
        default: {
            const report = await store.reportOf(pointer.base, pointer.head);

            return report === null
                ? offer('The report of the pipeline expired after 30 days.')
                : { show: 'report', report, note: await newerPushNote(pullRequest, report.head, github) };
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

async function revisionsOutcome(
    request: { base: string; head: string },
    { store, github }: Sources,
    live: boolean,
): Promise<Outcome> {
    const [base, head] = await Promise.all([
        github.commitOf(request.base),
        github.commitOf(request.head),
    ]);
    const report = live ? null : await store.reportOf(base, head);

    return report === null ? { show: 'live', comparison: { base, head } } : { show: 'report', report };
}

function outcomeByKind(request: CompareRequest, sources: Sources, live: boolean): Promise<Outcome> {
    if (!('pullRequest' in request)) {
        return revisionsOutcome(request, sources, live);
    }

    return live ? liveOutcome(request, sources.github) : pullRequestOutcome(request, sources);
}

/**
 * @private
 *
 * With `live`, the page compares in the browser and asks the store nothing. A stored report or pointer that the
 * page can't read becomes the offer to compare in the browser.
 */
export async function outcomeOf(
    request: CompareRequest,
    { live, ...sources }: Sources & { live: boolean },
): Promise<Outcome> {
    try {
        return await outcomeByKind(request, sources, live);
    } catch (error) {
        if (error instanceof ReportError) {
            return { show: 'notice', notice: { text: error.message, failed: true, compareHere: true } };
        }

        throw error;
    }
}
