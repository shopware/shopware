/**
 * Suggest `domain/*`, `service/*` and `component/*` labels for a pull request from the files it changes.
 *
 * The rules live in `.github/domains.json`; `.agents/skills/sw-triage/references/DOMAINS.md` explains them.
 * Each changed file votes for one domain label:
 *
 * 1. Files matching `ignore` (changelog, Markdown, JSON) do not vote, unless a path rule with `includeIgnored`
 *    claims them: translation files vote for discovery with half a test file's weight.
 * 2. The package marker of the file wins: `#[Package('<key>')]` in PHP, `@sw-package <key>` in JS/TS.
 *    An Administration module file without a marker uses the marker of its module's `index.{ts,js}`.
 * 3. A file without a usable marker, or with a marker listed in the rule's `overridesPackages` (`*` for any), takes the
 *    label of the first matching `pathRules` entry. This is how Storefront resources, which are marked
 *    `framework`, end up in `domain/discovery`.
 *
 * Production files weigh 3, test files 1; a path rule can lower that, so a CI file changed next to
 * product code does not pull in `domain/product-ops`. Every label with at least half the weight of the top one
 * is suggested; when several domains are involved, each of them gets the pull request and can hand it on.
 *
 * The domain and component labels of the issues the pull request closes are suggested as well. A triager
 * already judged the issue, but it can name the area of the problem rather than of the fix, so the domains
 * from the files stay.
 *
 * `extraLabels` are added on top whenever a changed path matches, also paths `ignore` skips for the vote:
 * `dx-tooling-impact` marks changes to how Shopware is set up and to validate/fix tooling touchpoints.
 *
 * The scope of a conventional pull request title (`fix(checkout): …`) adds the domain it names, listed in
 * `scopes`, when at least one changed file voted for it, or when no file voted at all. Layer scopes such as
 * `core` or `administration` are not listed: they say nothing about the domain.
 *
 * Each suggested label gets at most one component: `domain/framework` always its layer component
 * (core, administration, storefront). Every other label gets the topical component from `componentRules`
 * that covers at least half of the label's weight, else the layer component under the same condition.
 *
 * The labeler is append-only: it never touches a pull request that already carries a domain label.
 */

import { readFileSync } from 'node:fs';

import { isDomainLabel } from './needs-triage.ts';

export type PathRule = {
    paths: string[];
    label: string;
    overridesPackages?: string[];
    weight?: number;
    /** The rule also claims files `ignore` would skip, such as the translation JSON files. */
    includeIgnored?: boolean;
};
export type ComponentRule = { paths: string[]; component: string };

export type DomainConfig = {
    labels: string[];
    /** Read by needs-triage.ts: pull requests a bot labelled for these domains keep `needs-triage`. */
    keepNeedsTriage?: string[];
    packages: Record<string, string | null>;
    ignore: string[];
    pathRules: PathRule[];
    componentRules: ComponentRule[];
    layerComponents: ComponentRule[];
    scopes: Record<string, string>;
    extraLabels: { label: string; paths: string[] }[];
};

export const DOMAIN_CONFIG_URL = new URL('../../domains.json', import.meta.url);
export const FRAMEWORK_LABEL = 'domain/framework';

const PRODUCTION_WEIGHT = 3;
const TEST_WEIGHT = 1;
const ADMIN_MODULE = /^(src\/Administration\/Resources\/app\/administration\/src\/module\/[^/]+)\//;
const PACKAGE_MARKER = /#\[Package\('([^']+)'\)\]|@sw-package\s+([\w@:-]+)/;

export function loadDomainConfig(url: URL = DOMAIN_CONFIG_URL): DomainConfig {
    return JSON.parse(readFileSync(url, 'utf8')) as DomainConfig;
}

/** Supports `**` (any number of directories), `*` (within one path segment) and `{a,b}`. */
export function globToRegExp(glob: string): RegExp {
    let pattern = '';
    for (let i = 0; i < glob.length; i++) {
        const char = glob[i];
        if (glob.startsWith('**/', i)) {
            pattern += '(?:.*/)?';
            i += 2;
        } else if (glob.startsWith('**', i)) {
            pattern += '.*';
            i += 1;
        } else if (char === '*') {
            pattern += '[^/]*';
        } else if (char === '{') {
            const end = glob.indexOf('}', i);
            pattern += `(?:${glob
                .slice(i + 1, end)
                .split(',')
                .map(escapeRegExp)
                .join('|')})`;
            i = end;
        } else {
            pattern += escapeRegExp(char);
        }
    }

    return new RegExp(`^${pattern}$`);
}

function escapeRegExp(value: string): string {
    return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

const globCache = new Map<string, RegExp>();

export function matchesAny(path: string, globs: string[]): boolean {
    return globs.some((glob) => {
        let regExp = globCache.get(glob);
        if (!regExp) {
            regExp = globToRegExp(glob);
            globCache.set(glob, regExp);
        }

        return regExp.test(path);
    });
}

export function readPackageKey(content: string): string | null {
    const match = PACKAGE_MARKER.exec(content);

    return match ? (match[1] ?? match[2]) : null;
}

/** The files to read, in order, until one carries a package marker. */
export function markerSources(path: string): string[] {
    const sources = /\.(php|js|ts)$/.test(path) ? [path] : [];
    const module = ADMIN_MODULE.exec(path);
    if (module) {
        sources.push(`${module[1]}/index.ts`, `${module[1]}/index.js`);
    }

    return sources.filter((source, index) => sources.indexOf(source) === index);
}

export function isTestFile(path: string): boolean {
    return (
        path.startsWith('tests/') ||
        path.includes('.spec.') ||
        path.includes('.test.') ||
        path.includes('/test/') ||
        path.includes('/Test/')
    );
}

export type ChangedFile = { path: string; packageKey: string | null };

export type Vote = { path: string; label: string; weight: number };

/** Skipped by the vote: matches `ignore` and no path rule with `includeIgnored` claims it. */
export function isIgnored(path: string, config: DomainConfig): boolean {
    return (
        matchesAny(path, config.ignore) &&
        !config.pathRules.some((rule) => rule.includeIgnored === true && matchesAny(path, rule.paths))
    );
}

export function voteOf({ path, packageKey }: ChangedFile, config: DomainConfig): Vote | null {
    if (isIgnored(path, config)) {
        return null;
    }

    const weight = isTestFile(path) ? TEST_WEIGHT : PRODUCTION_WEIGHT;
    const rule = config.pathRules.find((candidate) => matchesAny(path, candidate.paths));
    const packageLabel = packageKey === null ? null : (config.packages[packageKey] ?? null);

    const overridden = rule?.overridesPackages?.some((key) => key === '*' || key === packageKey) ?? false;
    if (packageLabel !== null && !overridden) {
        return { path, label: packageLabel, weight };
    }

    return rule ? { path, label: rule.label, weight: Math.min(weight, rule.weight ?? weight) } : null;
}

export type Prediction =
    | { verdict: 'label'; labels: string[]; votes: Record<string, number>; source?: 'issue' }
    | { verdict: 'unsure'; reason: string; votes: Record<string, number> };

function topComponent(votes: Vote[], rules: ComponentRule[]): [string, number] | null {
    const weights = new Map<string, number>();
    for (const vote of votes) {
        const component = rules.find((rule) => matchesAny(vote.path, rule.paths))?.component;
        if (component) {
            weights.set(component, (weights.get(component) ?? 0) + vote.weight);
        }
    }

    return [...weights.entries()].sort((left, right) => right[1] - left[1])[0] ?? null;
}

export function componentOf(label: string, votes: Vote[], config: DomainConfig): string | null {
    const own = votes.filter((vote) => vote.label === label);
    const total = own.reduce((sum, vote) => sum + vote.weight, 0);
    const layer = topComponent(own, config.layerComponents);

    if (label === FRAMEWORK_LABEL) {
        return layer?.[0] ?? null;
    }

    const topic = topComponent(own, config.componentRules);
    for (const candidate of [topic, layer]) {
        if (candidate && candidate[1] * 2 >= total) {
            return candidate[0];
        }
    }

    return null;
}

/** The domain named by the scope of a conventional pull request title, such as `fix(checkout): …`. */
export function scopeLabel(title: string, config: DomainConfig): string | null {
    const scope = /^\w+\(([^)]+)\)!?:/.exec(title)?.[1];
    if (!scope) {
        return null;
    }

    for (const part of scope.split(',')) {
        const label = config.scopes[part.trim().toLowerCase()];
        if (label) {
            return label;
        }
    }

    return null;
}

const unique = (values: string[]) => values.filter((value, index) => values.indexOf(value) === index);

export function predictLabels(
    files: ChangedFile[],
    config: DomainConfig,
    title = '',
    issueLabels: string[] = [],
    changedPaths: string[] = files.map((file) => file.path),
): Prediction {
    // Labels that sit next to the domain, such as dx-tooling-impact, match every changed path, ignored ones too.
    const extra = config.extraLabels
        .filter((rule) => changedPaths.some((path) => matchesAny(path, rule.paths)))
        .map((rule) => rule.label);
    const votes = files.map((file) => voteOf(file, config)).filter((vote): vote is Vote => vote !== null);
    const totals: Record<string, number> = {};
    for (const vote of votes) {
        totals[vote.label] = (totals[vote.label] ?? 0) + vote.weight;
    }

    // A triaged issue the pull request closes names the owning domains; the files may add more.
    const issueDomains = unique(issueLabels.filter((label) => config.labels.includes(label)));
    const fromTitle = scopeLabel(title, config);
    const ranked = Object.entries(totals).sort((left, right) => right[1] - left[1]);
    const fileDomains = ranked.filter(([, weight]) => weight * 2 >= (ranked[0]?.[1] ?? 0)).map(([label]) => label);
    // The title is written by the author, so it can lift a domain the files voted for, never invent one.
    if (fromTitle && (totals[fromTitle] || (ranked.length === 0 && issueDomains.length === 0))) {
        fileDomains.push(fromTitle);
    }

    const domains = unique([...issueDomains, ...fileDomains]);
    if (domains.length === 0 && extra.length === 0) {
        return { verdict: 'unsure', reason: 'no changed file maps to a domain', votes: totals };
    }

    const known = [...config.componentRules, ...config.layerComponents].map((rule) => rule.component);
    const issueComponents = issueDomains.length > 0 ? unique(issueLabels.filter((label) => known.includes(label))) : [];
    // The issue's components stand for the domains it named; the other domains get theirs from the files.
    const components = domains
        .filter((label) => issueComponents.length === 0 || !issueDomains.includes(label))
        .map((label) =>
            // Every changed file counts for a domain only the issue named, whatever its own vote.
            componentOf(label, totals[label] ? votes : votes.map((vote) => ({ ...vote, label })), config),
        )
        .filter((c): c is string => c !== null);

    return {
        verdict: 'label',
        labels: [...domains, ...unique([...issueComponents, ...components]), ...extra],
        votes: totals,
        ...(issueDomains.length > 0 ? { source: 'issue' as const } : {}),
    };
}

type RepoOptions = { owner: string; repo: string };

type PullRequestFile = { filename: string; status: string };

type PullRequest = {
    number: number;
    title: string;
    draft?: boolean;
    head: { sha: string };
    base: { sha: string };
};

type DomainLabelContext = {
    repo: RepoOptions;
    payload: { pull_request?: PullRequest };
};

type GitHubClient = {
    paginate<T>(method: unknown, options: Record<string, unknown>): Promise<T[]>;
    graphql<T>(query: string, variables: Record<string, unknown>): Promise<T>;
    rest: {
        pulls: { listFiles: unknown };
        repos: {
            getContent(options: RepoOptions & { path: string; ref: string; mediaType: { format: 'raw' } }): Promise<{
                data: unknown;
            }>;
        };
        issues: {
            listLabelsOnIssue(options: RepoOptions & { issue_number: number }): Promise<{ data: { name: string }[] }>;
            addLabels(options: RepoOptions & { issue_number: number; labels: string[] }): Promise<unknown>;
        };
    };
};

type Core = {
    info(message: string): void;
    summary: { addRaw(text: string, addEOL?: boolean): Core['summary']; write(): Promise<unknown> };
};

type Toolkit = { github: GitHubClient; core: Core; context: DomainLabelContext; apply: boolean; config?: DomainConfig };

type ClosingIssues = {
    repository: {
        pullRequest: {
            closingIssuesReferences: { nodes: { number: number; labels: { nodes: { name: string }[] } }[] };
        };
    };
};

export const CLOSING_ISSUES_QUERY = `query ($owner: String!, $repo: String!, $number: Int!) {
  repository(owner: $owner, name: $repo) {
    pullRequest(number: $number) {
      closingIssuesReferences(first: 10) { nodes { number labels(first: 50) { nodes { name } } } }
    }
  }
}`;

/** Each read is one API call; files beyond the budget vote by path rules only. */
export const MAX_CONTENT_REQUESTS = 150;

function isNotFound(error: unknown): boolean {
    return typeof error === 'object' && error !== null && 'status' in error && error.status === 404;
}

export type LabelRun = { action: 'skip'; reason: string } | { action: 'dry-run' | 'apply'; prediction: Prediction };

export async function labelPullRequestDomain({ github, core, context, apply, config }: Toolkit): Promise<LabelRun> {
    const pullRequest = context.payload.pull_request;
    if (!pullRequest) {
        throw new Error('The event carries no pull request.');
    }

    const domainConfig = config ?? loadDomainConfig();
    const repo = { owner: context.repo.owner, repo: context.repo.repo };
    const issue = { ...repo, issue_number: pullRequest.number };

    const { data: currentLabels } = await github.rest.issues.listLabelsOnIssue(issue);
    const existing = currentLabels.map((label) => label.name).filter(isDomainLabel);
    // A dry run still predicts, so the suggestion can be compared with the labels a human set.
    if (apply && existing.length > 0) {
        core.info(`#${pullRequest.number}: skipped, already labelled ${existing.join(', ')}`);

        return { action: 'skip', reason: `already labelled ${existing.join(', ')}` };
    }

    const changed = await github.paginate<PullRequestFile>(github.rest.pulls.listFiles, {
        ...repo,
        pull_number: pullRequest.number,
        per_page: 100,
    });

    const contents = new Map<string, Promise<string | null>>();
    let requests = 0;
    let refused = false;
    const read = (path: string, ref: string): Promise<string | null> => {
        const key = `${ref}:${path}`;
        let content = contents.get(key);
        if (!content) {
            if (requests >= MAX_CONTENT_REQUESTS) {
                refused = true;
                return Promise.resolve(null);
            }
            requests++;
            content = github.rest.repos
                .getContent({ ...repo, path, ref, mediaType: { format: 'raw' } })
                .then(({ data }) => (typeof data === 'string' ? data : null))
                .catch((error: unknown) => {
                    if (isNotFound(error)) {
                        return null;
                    }
                    throw error;
                });
            contents.set(key, content);
        }

        return content;
    };

    const files: ChangedFile[] = [];
    for (const file of changed) {
        if (matchesAny(file.filename, domainConfig.ignore)) {
            // Ignored file types carry no marker; one a path rule still claims votes by its path alone.
            if (!isIgnored(file.filename, domainConfig)) {
                files.push({ path: file.filename, packageKey: null });
            }
            continue;
        }

        // A deleted file is still owned by someone; read its marker before the deletion.
        const ref = file.status === 'removed' ? pullRequest.base.sha : pullRequest.head.sha;
        let packageKey: string | null = null;
        for (const source of markerSources(file.filename)) {
            const content = await read(source, ref);
            packageKey = content === null ? null : readPackageKey(content);
            if (packageKey !== null) {
                break;
            }
        }
        files.push({ path: file.filename, packageKey });
    }

    const closing = await github.graphql<ClosingIssues>(CLOSING_ISSUES_QUERY, { ...repo, number: pullRequest.number });
    const issues = closing.repository.pullRequest.closingIssuesReferences.nodes;
    const issueLabels = issues.flatMap((closed) => closed.labels.nodes.map((label) => label.name));
    const prediction = predictLabels(
        files,
        domainConfig,
        pullRequest.title,
        issueLabels,
        changed.map((file) => file.filename),
    );
    const from =
        prediction.verdict === 'label' && prediction.source === 'issue'
            ? ` from closing issue ${issues.map((closed) => `#${closed.number}`).join(', ')}`
            : '';
    const outcome =
        prediction.verdict === 'label'
            ? `suggests ${prediction.labels.join(', ')}${from}`
            : `suggests nothing, ${prediction.reason}`;
    const labelled = existing.length > 0 ? `, labelled ${existing.join(', ')}` : '';
    const message = `#${pullRequest.number}: ${apply ? '' : '[dry run] '}${outcome} (votes ${JSON.stringify(prediction.votes)}${labelled})`;
    core.info(message);
    if (refused) {
        core.info(`Stopped reading markers after ${MAX_CONTENT_REQUESTS} requests; later files voted by path only.`);
    }
    await core.summary.addRaw(message, true).write();

    if (apply && prediction.verdict === 'label') {
        await github.rest.issues.addLabels({ ...issue, labels: prediction.labels });
    }

    return { action: apply ? 'apply' : 'dry-run', prediction };
}

type FetchLike = (
    url: string,
    init: { method?: string; body?: string; headers: Record<string, string> },
) => Promise<{
    ok: boolean;
    status: number;
    json(): Promise<unknown>;
    text(): Promise<string>;
}>;

/**
 * The few REST calls the labeler needs, over plain fetch, for a dry run outside GitHub Actions.
 * It refuses to add labels.
 */
export function createRestClient(token: string, fetchImpl: FetchLike = fetch as unknown as FetchLike) {
    const request = async (path: string, accept = 'application/vnd.github+json') => {
        const response = await fetchImpl(`https://api.github.com${path}`, {
            headers: { Accept: accept, Authorization: `Bearer ${token}`, 'X-GitHub-Api-Version': '2022-11-28' },
        });
        if (!response.ok) {
            throw Object.assign(new Error(`GitHub API ${path} answered ${response.status}`), { status: response.status });
        }

        return response;
    };
    const listFiles = Symbol('listFiles');

    return {
        async graphql<T>(query: string, variables: Record<string, unknown>): Promise<T> {
            const response = await fetchImpl('https://api.github.com/graphql', {
                method: 'POST',
                body: JSON.stringify({ query, variables }),
                headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' },
            });
            const answer = (await response.json()) as { data?: T; errors?: { message: string }[] };
            if (!response.ok || !answer.data) {
                throw new Error(`GitHub GraphQL answered ${response.status}: ${answer.errors?.[0]?.message ?? 'no data'}`);
            }

            return answer.data;
        },
        async getPullRequest({ owner, repo, pull_number }: RepoOptions & { pull_number: number }) {
            return (await (await request(`/repos/${owner}/${repo}/pulls/${pull_number}`)).json()) as PullRequest;
        },
        async paginate<T>(_method: unknown, options: Record<string, unknown>): Promise<T[]> {
            const { owner, repo, pull_number } = options as RepoOptions & { pull_number: number };
            const items: T[] = [];
            for (let page = 1; ; page++) {
                const path = `/repos/${owner}/${repo}/pulls/${pull_number}/files?per_page=100&page=${page}`;
                const batch = (await (await request(path)).json()) as T[];
                items.push(...batch);
                if (batch.length < 100) {
                    return items;
                }
            }
        },
        rest: {
            pulls: { listFiles },
            repos: {
                async getContent({ owner, repo, path, ref }: RepoOptions & { path: string; ref: string }) {
                    const encoded = path.split('/').map(encodeURIComponent).join('/');
                    const response = await request(
                        `/repos/${owner}/${repo}/contents/${encoded}?ref=${ref}`,
                        'application/vnd.github.raw',
                    );

                    return { data: await response.text() };
                },
            },
            issues: {
                async listLabelsOnIssue({ owner, repo, issue_number }: RepoOptions & { issue_number: number }) {
                    const path = `/repos/${owner}/${repo}/issues/${issue_number}/labels?per_page=100`;

                    return { data: (await (await request(path)).json()) as { name: string }[] };
                },
                addLabels(): Promise<unknown> {
                    throw new Error('The dry-run client never adds labels.');
                },
            },
        },
    };
}
