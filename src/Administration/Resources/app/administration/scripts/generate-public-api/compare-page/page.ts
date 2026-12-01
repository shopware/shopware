/**
 * @sw-package framework
 *
 * The compare page. For a pull request it shows the report that the pipeline stored. Without one, or for two
 * revisions, it loads both commits from GitHub and runs the break check in the browser. `compare-request.ts`
 * decides what to show, and `index.html` holds the markup.
 */
import { FEATURE_REGISTRY_IN_REPOSITORY } from '../../feature-flags';
import { compareCommitTrees } from '../break-check/comparison';
import type { CommitComparison } from '../break-check/comparison';
import { shortCommit } from '../source/commit-hash';
import { outcomeOf, requestOf } from './compare-request';
import type { CompareRequest, Link, Notice, Outcome } from './compare-request';
import { browserContentCache } from './content-cache';
import { createGitHub } from './github';
import type { Comparison, GitHub } from './github';
import type { HttpFetch } from './http';
import { loadSourceTrees } from './remote-source-tree';
import { createReportStore } from './report-store';
import { renderReport } from './report-view';

/**
 * @private
 *
 * What the page needs from the browser.
 */
export interface PageEnvironment {
    document: Document;
    location: Pick<Location, 'search'>;
    history: Pick<History, 'replaceState'>;
    fetch: HttpFetch;
    caches?: CacheStorage;
    /** Runs `callback` after `delay` milliseconds, for asking again while the pipeline builds a report. */
    later: (callback: () => void, delay: number) => void;
    /** `<owner>/<name>` of the repository on GitHub. */
    repository: string;
    /** The path of the Administration folder in the repository. */
    administration: string;
}

/** How long the page waits before it asks again whether the pipeline finished a report. */
const ASK_AGAIN_AFTER = 15_000;

const FIELDS = [
    'pr',
    'base',
    'head',
] as const;

/**
 * @private
 *
 * Wires the form of the page and shows what the address names, if it names something.
 */
export function startPage(environment: PageEnvironment): void {
    const { document, repository, administration } = environment;
    const required = <Node extends HTMLElement>(selector: string): Node => {
        const node = document.querySelector<Node>(selector);

        if (node === null) {
            throw new Error(`The page has no ${selector}.`);
        }

        return node;
    };
    const form = required<HTMLFormElement>('#compare-form');
    const submit = required<HTMLButtonElement>('#compare-submit');
    const status = required('#compare-status');
    const compareHere = required<HTMLButtonElement>('#compare-here');
    const progress = required<HTMLProgressElement>('#compare-progress');
    const report = required('#compare-report');
    const cache = browserContentCache(environment.caches);
    const store = createReportStore(environment.fetch);
    // Each run gets a number, so a run that was replaced does not ask again.
    let currentRun = 0;
    let lastRequest: CompareRequest | null = null;

    const field = (name: string): HTMLInputElement => required<HTMLInputElement>(`#compare-form [name="${name}"]`);

    const anchor = ({ text, href }: Link): HTMLAnchorElement => {
        const node = document.createElement('a');

        node.href = href;
        node.textContent = text;

        return node;
    };

    const say = (notice: Notice | string): void => {
        const {
            text,
            failed = false,
            link,
            compareHere: offer = false,
        }: Notice = typeof notice === 'string' ? { text: notice } : notice;

        status.replaceChildren(text, ...(link === undefined ? [] : [' ', anchor(link)]));
        status.classList.toggle('is-error', failed);
        compareHere.hidden = !offer;
    };

    const showComparison = (comparison: CommitComparison, github: GitHub, summary: string): void => {
        renderReport(report, comparison.findings, { sourceUrl: (at) => github.sourceUrl(comparison.head, at) });
        say(summary);
    };

    const compareLive = async (commits: Comparison, github: GitHub): Promise<void> => {
        const { base, head } = commits;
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
                    onProgress(loaded, total) {
                        progress.hidden = false;
                        progress.max = total;
                        progress.value = loaded;
                        say(`Loading the sources, ${loaded} of ${total} files.`);
                    },
                },
            ),
        ]);

        say('Comparing.');
        // The check blocks the page while it runs, so the browser gets a turn to show the line above first.
        await new Promise((resolve) => {
            setTimeout(resolve);
        });

        showComparison(
            compareCommitTrees(commits, { baseTree, headTree }, headFeatureRegistry),
            github,
            `Compared ${shortCommit(base)} with ${shortCommit(head)} in this browser.`,
        );
    };

    /** Resolves to whether the page should ask again later. */
    const draw = async (outcome: Outcome, github: GitHub): Promise<boolean> => {
        if (outcome.show === 'live') {
            await compareLive(outcome.comparison, github);

            return false;
        }

        if (outcome.show === 'notice') {
            say(outcome.notice);

            return outcome.askAgain === true;
        }

        const { report: stored, note } = outcome;

        showComparison(
            stored,
            github,
            `Report of the pipeline from ${new Date(stored.generatedAt).toUTCString()}: compared ` +
                `${shortCommit(stored.base)} with ${shortCommit(stored.head)}, checked with ${shortCommit(stored.checker)}.`,
        );

        if (note !== undefined) {
            const line = document.createElement('p');

            line.className = 'compare-note';
            line.append(note.text, ...(note.link === undefined ? [] : [' ', anchor(note.link)]));
            report.prepend(line);
        }

        return false;
    };

    function run(request: CompareRequest | null, { live = false } = {}): void {
        if (request === null) {
            say({ text: 'Enter a pull request, or a base and a head.', failed: true });

            return;
        }

        currentRun += 1;
        lastRequest = request;

        const runNumber = currentRun;
        const github = createGitHub({
            repository,
            administration,
            fetch: environment.fetch,
            token: field('token').value.trim() || undefined,
        });

        submit.disabled = true;
        report.replaceChildren();
        say(live ? 'Asking GitHub for the commits.' : 'Looking for the report.');
        outcomeOf(request, { store, github, live })
            .then((outcome) => draw(outcome, github))
            .then((askAgain) => {
                if (askAgain) {
                    environment.later(() => {
                        if (runNumber === currentRun) {
                            run(request);
                        }
                    }, ASK_AGAIN_AFTER);
                }
            })
            .catch((error: unknown) => say({ text: error instanceof Error ? error.message : String(error), failed: true }))
            .finally(() => {
                submit.disabled = false;
                progress.hidden = true;
            });
    }

    compareHere.onclick = () => run(lastRequest, { live: true });

    form.onsubmit = (event) => {
        event.preventDefault();

        const values = new URLSearchParams(
            FIELDS.map((name): [string, string] => [name, field(name).value.trim()]).filter(([, value]) => value !== ''),
        );

        try {
            environment.history.replaceState(null, '', `?${values.toString()}`);
        } catch {
            // A page that is opened as a file may not change its address.
        }

        run(requestOf(values));
    };

    const fromAddress = new URLSearchParams(environment.location.search);

    FIELDS.forEach((name) => {
        field(name).value = fromAddress.get(name) ?? '';
    });

    if (FIELDS.some((name) => fromAddress.has(name))) {
        run(requestOf(fromAddress));
    }
}
