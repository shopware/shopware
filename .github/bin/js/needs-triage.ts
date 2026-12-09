/**
 * Keep the `needs-triage` label in step with the domain labels.
 *
 * An issue or pull request without a `domain/` or `service/` label needs triage, one with
 * such a label does not. The label is added when an item is opened (after the labeler had
 * its five minutes to apply a domain label) and removed the moment someone assigns a
 * `domain/` or `service/` label, so nobody has to remove it by hand. A label the labeler
 * adds with the workflow token fires no `labeled` event, which is why the opened run waits
 * and the nightly sweep stays as the safety net.
 *
 * One exception: a domain listed in `keepNeedsTriage` in `.github/domains.json` qualifies the
 * pull requests the domain labeler (`domain-label.ts`) routes to it by hand. A pull request
 * whose label from that list was set by a bot keeps `needs-triage` until someone removes it,
 * and a run never adds it back once someone has. A label assigned by a person is trusted and
 * removes `needs-triage` as before. Issues are not affected: the labeler only labels pull requests.
 *
 * Removing the last domain label adds it back. That run waits a minute first, so swapping
 * one domain label for another does not add and remove the label in quick succession. For
 * the same reason a run for an added label only ever removes `needs-triage`.
 *
 * Drafts, closed items and `[Test Plan]` issues never receive the label. Removal is not
 * gated the same way: a domain label makes `needs-triage` wrong wherever it sits.
 */

import { readFileSync } from 'node:fs';

export const NEEDS_TRIAGE_LABEL = 'needs-triage';

/** Read from `.github/domains.json` directly: `domain-label.ts` imports this file, not the other way round. */
export function loadKeepNeedsTriage(url: URL = new URL('../../domains.json', import.meta.url)): string[] {
    const config = JSON.parse(readFileSync(url, 'utf8')) as { keepNeedsTriage?: string[] };

    return config.keepNeedsTriage ?? [];
}

export type NeedsTriageVerdict =
    | { action: 'add' }
    | { action: 'remove' }
    | { action: 'keep' }
    | { action: 'skip'; reason: string };

export type NeedsTriageInput = {
    /** The label of a `labeled` or `unlabeled` event, absent for every other action. */
    changedLabel?: { name: string; removed: boolean };
    labels: string[];
    isDraft: boolean;
    isClosed: boolean;
    title: string;
    isPullRequest?: boolean;
    /** Domain labels whose pull requests keep `needs-triage` after a bot labelled them, from `domains.json`. */
    keepNeedsTriage?: string[];
    /** A bot set one of the `keepNeedsTriage` labels and nobody has removed `needs-triage` by hand since. */
    labelledByBot?: boolean;
};

export function isDomainLabel(name: string): boolean {
    return name.startsWith('domain/') || name.startsWith('service/');
}

export function evaluateNeedsTriage({
    changedLabel,
    labels,
    isDraft,
    isClosed,
    title,
    isPullRequest = false,
    keepNeedsTriage = [],
    labelledByBot = false,
}: NeedsTriageInput): NeedsTriageVerdict {
    if (changedLabel !== undefined && !isDomainLabel(changedLabel.name)) {
        return { action: 'skip', reason: `label ${changedLabel.name} is no domain label` };
    }

    const hasDomainLabel = labels.some(isDomainLabel);
    const hasNeedsTriage = labels.includes(NEEDS_TRIAGE_LABEL);

    if (hasDomainLabel) {
        // A domain label assigned by a person always counts as triaged.
        const assignedByHand = changedLabel?.removed === false;
        const awaitsDomain = !assignedByHand && isPullRequest && labels.some((label) => keepNeedsTriage.includes(label));

        if (!awaitsDomain) {
            return { action: hasNeedsTriage ? 'remove' : 'keep' };
        }

        if (hasNeedsTriage || !labelledByBot) {
            return { action: 'keep' };
        }
    }

    // The added domain label is gone again; the run for its removal decides after its wait.
    if (changedLabel?.removed === false) {
        return { action: 'keep' };
    }

    if (isDraft) {
        return { action: 'skip', reason: 'pull request is a draft' };
    }

    if (isClosed) {
        return { action: 'skip', reason: 'item is closed' };
    }

    if (title.startsWith('[Test Plan]')) {
        return { action: 'skip', reason: 'test plan issues are not triaged' };
    }

    return { action: hasNeedsTriage ? 'keep' : 'add' };
}

export type LabelEvent = {
    event: string;
    label?: { name: string } | null;
    actor?: { type?: string } | null;
};

/**
 * Whether the latest assignment of one of the `keepNeedsTriage` labels came from a bot, and nobody has
 * removed `needs-triage` by hand since the pull request was opened. Events are in chronological order.
 */
export function isLabelledByBot(events: LabelEvent[], keepNeedsTriage: string[]): boolean {
    const assignedByBot = new Map<string, boolean>();
    let triagedByHand = false;

    for (const { event, label, actor } of events) {
        const byBot = actor?.type === 'Bot';
        if (event === 'labeled' && label && keepNeedsTriage.includes(label.name)) {
            assignedByBot.set(label.name, byBot);
        } else if (event === 'unlabeled' && label?.name === NEEDS_TRIAGE_LABEL && !byBot) {
            triagedByHand = true;
        }
    }

    return !triagedByHand && [...assignedByBot.values()].some(Boolean);
}

type Label = { name: string };

type Item = {
    number: number;
    state: string;
    title: string;
    draft?: boolean;
};

type NeedsTriageContext = {
    repo: { owner: string; repo: string };
    payload: {
        action?: string;
        label?: Label;
        issue?: Item;
        pull_request?: Item;
    };
};

type LabelOptions = { owner: string; repo: string; issue_number: number };

type ListEvents = (options: LabelOptions & { per_page: number }) => Promise<{ data: LabelEvent[] }>;

type IssuesClient = {
    rest: {
        issues: {
            listLabelsOnIssue(options: LabelOptions): Promise<{ data: Label[] }>;
            listEvents: ListEvents;
            addLabels(options: LabelOptions & { labels: string[] }): Promise<unknown>;
            removeLabel(options: LabelOptions & { name: string }): Promise<unknown>;
        };
    };
    paginate(method: ListEvents, options: LabelOptions & { per_page: number }): Promise<LabelEvent[]>;
};

type Logger = { info(message: string): void };

type Toolkit = { github: IssuesClient; core: Logger; context: NeedsTriageContext; keepNeedsTriage?: string[] };

function isNotFound(error: unknown): boolean {
    return typeof error === 'object' && error !== null && 'status' in error && error.status === 404;
}

function itemOf(context: NeedsTriageContext): Item {
    const item = context.payload.issue ?? context.payload.pull_request;
    if (!item) {
        throw new Error('The event carries neither an issue nor a pull request.');
    }

    return item;
}

async function applyVerdict(github: IssuesClient, options: LabelOptions, verdict: NeedsTriageVerdict): Promise<void> {
    if (verdict.action === 'add') {
        await github.rest.issues.addLabels({ ...options, labels: [NEEDS_TRIAGE_LABEL] });
    } else if (verdict.action === 'remove') {
        try {
            await github.rest.issues.removeLabel({ ...options, name: NEEDS_TRIAGE_LABEL });
        } catch (error) {
            // A run for another domain label added at the same time removed it first.
            if (!isNotFound(error)) {
                throw error;
            }
        }
    }
}

export async function manageNeedsTriage({
    github,
    core,
    context,
    keepNeedsTriage = loadKeepNeedsTriage(),
}: Toolkit): Promise<NeedsTriageVerdict> {
    const item = itemOf(context);
    const options = { owner: context.repo.owner, repo: context.repo.repo, issue_number: item.number };
    const isPullRequest = context.payload.pull_request !== undefined;

    // The payload carries labels too, but the API answer reflects what the labeler did meanwhile.
    const { data } = await github.rest.issues.listLabelsOnIssue(options);
    const labels = data.map((label) => label.name);
    const { action, label } = context.payload;
    const changedLabel =
        (action === 'labeled' || action === 'unlabeled') && label
            ? { name: label.name, removed: action === 'unlabeled' }
            : undefined;

    // Only the opened and ready-for-review runs can add the label for a bot-labelled pull request; skip the
    // extra request everywhere else.
    const lookUpEvents =
        isPullRequest &&
        changedLabel === undefined &&
        !labels.includes(NEEDS_TRIAGE_LABEL) &&
        labels.some((name) => keepNeedsTriage.includes(name));
    const labelledByBot =
        lookUpEvents &&
        isLabelledByBot(
            await github.paginate(github.rest.issues.listEvents, { ...options, per_page: 100 }),
            keepNeedsTriage,
        );

    const verdict = evaluateNeedsTriage({
        changedLabel,
        labels,
        isDraft: item.draft ?? false,
        isClosed: item.state === 'closed',
        title: item.title,
        isPullRequest,
        keepNeedsTriage,
        labelledByBot,
    });

    await applyVerdict(github, options, verdict);

    core.info(
        verdict.action === 'skip'
            ? `#${item.number}: skipped, ${verdict.reason}`
            : `#${item.number}: ${verdict.action} ${NEEDS_TRIAGE_LABEL}`,
    );

    return verdict;
}

type SweepNode = {
    number: number;
    title: string;
    isDraft?: boolean;
    labels: { nodes: Label[] };
};

type SweepPage = {
    repository: {
        items: { pageInfo: { hasNextPage: boolean; endCursor: string | null }; nodes: SweepNode[] };
    };
};

type SweepClient = Pick<IssuesClient, 'rest'> & {
    graphql(query: string, variables: Record<string, unknown>): Promise<SweepPage>;
};

const sweepQuery = (connection: 'issues' | 'pullRequests') => /* GraphQL */ `
    query ($owner: String!, $repo: String!, $cursor: String) {
        repository(owner: $owner, name: $repo) {
            items: ${connection}(first: 100, after: $cursor, states: OPEN) {
                pageInfo { hasNextPage endCursor }
                nodes {
                    number
                    title
                    ${connection === 'pullRequests' ? 'isDraft' : ''}
                    labels(first: 50) { nodes { name } }
                }
            }
        }
    }
`;

/**
 * The nightly safety net for labels a bot set without firing an event: the same rule as the event runs,
 * applied to every open issue and pull request. It never adds `needs-triage` to a bot-labelled pull request
 * of a `keepNeedsTriage` domain; that is the opened run's job, which can tell who set the label.
 */
export async function sweepNeedsTriage({
    github,
    core,
    context,
    keepNeedsTriage = loadKeepNeedsTriage(),
    dryRun = false,
}: {
    github: SweepClient;
    core: Logger;
    context: Pick<NeedsTriageContext, 'repo'>;
    keepNeedsTriage?: string[];
    /** Report what would change without touching a label. */
    dryRun?: boolean;
}): Promise<{ added: number[]; removed: number[] }> {
    const added: number[] = [];
    const removed: number[] = [];
    let seen = 0;

    for (const connection of ['issues', 'pullRequests'] as const) {
        let cursor: string | null = null;
        do {
            const page: SweepPage = await github.graphql(sweepQuery(connection), { ...context.repo, cursor });
            for (const node of page.repository.items.nodes) {
                seen++;
                const verdict = evaluateNeedsTriage({
                    labels: node.labels.nodes.map((label) => label.name),
                    isDraft: node.isDraft ?? false,
                    isClosed: false,
                    title: node.title,
                    isPullRequest: connection === 'pullRequests',
                    keepNeedsTriage,
                });
                if (!dryRun) {
                    await applyVerdict(github, { ...context.repo, issue_number: node.number }, verdict);
                }
                if (verdict.action === 'add') {
                    added.push(node.number);
                } else if (verdict.action === 'remove') {
                    removed.push(node.number);
                }
            }
            cursor = page.repository.items.pageInfo.hasNextPage ? page.repository.items.pageInfo.endCursor : null;
        } while (cursor !== null);
    }

    // The public repository always has open items; none means the query went wrong, not that all is triaged.
    if (seen === 0) {
        throw new Error('The sweep found no open issue or pull request.');
    }

    const verb = dryRun ? 'Would have ' : '';
    core.info(`Checked ${seen} open items${dryRun ? ' (dry run)' : ''}.`);
    core.info(
        `${verb}${dryRun ? 'added' : 'Added'} ${NEEDS_TRIAGE_LABEL} to ${added.length} items: ${added.join(', ') || '-'}`,
    );
    core.info(
        `${verb}${dryRun ? 'removed' : 'Removed'} ${NEEDS_TRIAGE_LABEL} from ${removed.length} items: ${removed.join(', ') || '-'}`,
    );

    return { added, removed };
}
