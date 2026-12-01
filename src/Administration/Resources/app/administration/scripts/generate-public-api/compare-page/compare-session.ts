/**
 * @sw-package framework
 *
 * What the page shows while it looks for a report or compares: `compare-request.ts` decides what an address
 * leads to, and this session loads it and keeps the state that `view/compare-page.vue` draws.
 */
import { shallowRef } from 'vue';
import type { ShallowRef } from 'vue';
import { FEATURE_REGISTRY_IN_REPOSITORY } from '../../feature-flags';
import { compareCommitTrees } from '../break-check/comparison';
import type { CommitComparison } from '../break-check/comparison';
import { shortCommit } from '../source/commit-hash';
import { outcomeOf } from './compare-request';
import type { CompareRequest, Note, Notice, Outcome } from './compare-request';
import { browserContentCache } from './content-cache';
import { RateLimitError, createGitHub } from './github';
import type { Comparison, GitHub } from './github';
import type { HttpFetch } from './http';
import { loadSourceTrees } from './remote-source-tree';
import { createReportStore } from './report-store';
import { ADMINISTRATION, REPOSITORY } from './repository';

/**
 * @private
 *
 * What the session needs from the browser.
 */
export interface SessionEnvironment {
    fetch: HttpFetch;
    caches?: CacheStorage;
    /** Runs `callback` after `delay` milliseconds, for asking again while the pipeline builds a report. */
    later: (callback: () => void, delay: number) => void;
    /** The commit of the checker that the page bundles, for comparisons in the browser. */
    checker: string;
}

/**
 * @private
 *
 * `rateLimited` means that a token would help. `origin` says where the findings come from.
 */
export type PageState =
    | { kind: 'start' }
    | { kind: 'loading'; message: string; loaded: number; total: number }
    | { kind: 'notice'; notice: Notice; rateLimited?: boolean }
    | { kind: 'report'; comparison: CommitComparison; origin: string; note?: Note };

/** @private */
export interface CompareOptions {
    /** Compare in the browser, without asking for a stored report. */
    live?: boolean;
    token?: string;
}

/** @private */
export interface ComparisonSession {
    state: ShallowRef<PageState>;
    compare(request: CompareRequest, options?: CompareOptions): void;
}

/** How long the page waits before it asks again whether the pipeline finished a report. */
const ASK_AGAIN_AFTER = 15_000;

/** @private */
export function createComparisonSession(environment: SessionEnvironment): ComparisonSession {
    const state = shallowRef<PageState>({ kind: 'start' });
    const cache = browserContentCache(environment.caches);
    const store = createReportStore(environment.fetch);
    // Each run gets a number, so a run that was replaced neither shows its result nor asks again.
    let currentRun = 0;

    const compareLive = async ({ base, head }: Comparison, github: GitHub, isCurrent: () => boolean): Promise<PageState> => {
        const loading = (message: string, loaded = 0, total = 0): void => {
            if (isCurrent()) {
                state.value = { kind: 'loading', message, loaded, total };
            }
        };
        const [headFeatureRegistry, [baseTree, headTree]] = await Promise.all([
            github.readRepositoryFile(head, FEATURE_REGISTRY_IN_REPOSITORY),
            loadSourceTrees(
                github,
                [
                    base,
                    head,
                ],
                {
                    cache,
                    onProgress: (loaded, total) =>
                        loading(`Loading the sources, ${loaded} of ${total} files.`, loaded, total),
                },
            ),
        ]);

        loading('Comparing.');
        // The check blocks the page while it runs, so the browser gets a turn to show the line above first.
        await new Promise((resolve) => {
            setTimeout(resolve);
        });

        return {
            kind: 'report',
            comparison: compareCommitTrees({ base, head }, { baseTree, headTree }, headFeatureRegistry),
            origin: `Compared ${shortCommit(base)} with ${shortCommit(head)} in this browser, with the checker of ${shortCommit(environment.checker)}.`,
        };
    };

    const stateOf = (outcome: Outcome, github: GitHub, isCurrent: () => boolean): Promise<PageState> | PageState => {
        switch (outcome.show) {
            case 'live':
                return compareLive(outcome.comparison, github, isCurrent);
            case 'notice':
                return { kind: 'notice', notice: outcome.notice };
            default: {
                const { report, note } = outcome;

                return {
                    kind: 'report',
                    comparison: report,
                    note,
                    origin:
                        `Report of the pipeline from ${new Date(report.generatedAt).toUTCString()}: compared ` +
                        `${shortCommit(report.base)} with ${shortCommit(report.head)}, checked with ${shortCommit(report.checker)}.`,
                };
            }
        }
    };

    function compare(request: CompareRequest, { live = false, token }: CompareOptions = {}): void {
        currentRun += 1;

        const run = currentRun;
        const isCurrent = (): boolean => run === currentRun;
        const github = createGitHub({
            repository: REPOSITORY,
            administration: ADMINISTRATION,
            fetch: environment.fetch,
            token,
        });

        state.value = {
            kind: 'loading',
            message: live ? 'Asking GitHub for the commits.' : 'Looking for the report.',
            loaded: 0,
            total: 0,
        };

        outcomeOf(request, { store, github, live })
            .then(async (outcome) => {
                const next = await stateOf(outcome, github, isCurrent);

                if (!isCurrent()) {
                    return;
                }

                state.value = next;

                if (outcome.show === 'notice' && outcome.askAgain === true) {
                    environment.later(() => {
                        if (isCurrent()) {
                            compare(request, { token });
                        }
                    }, ASK_AGAIN_AFTER);
                }
            })
            .catch((error: unknown) => {
                if (isCurrent()) {
                    state.value = {
                        kind: 'notice',
                        notice: { text: error instanceof Error ? error.message : String(error), failed: true },
                        rateLimited: error instanceof RateLimitError,
                    };
                }
            });
    }

    return { state, compare };
}
