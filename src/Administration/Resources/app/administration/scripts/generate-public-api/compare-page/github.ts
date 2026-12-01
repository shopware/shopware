/**
 * @sw-package framework
 *
 * Reads commits of a repository from GitHub without a login. The REST API names the commits and lists their
 * files, raw.githubusercontent.com serves the contents, and both answer requests from any origin. A commit of a
 * fork is readable through the repository its pull request targets.
 */
import { isCommitHash } from '../source/commit-hash';
import { textOf } from './http';
import type { HttpFetch, HttpResponse } from './http';
import type { FileList, RemoteSource } from './remote-source-tree';

/** @private */
export interface GitHubOptions {
    /** `<owner>/<name>` */
    repository: string;
    /** The path of the Administration folder in the repository. */
    administration: string;
    fetch: HttpFetch;
    /** Lifts the limit of 60 API requests per hour. Only the API gets it. */
    token?: string;
}

/**
 * @private
 *
 * The two commits a comparison is about.
 */
export interface Comparison {
    base: string;
    head: string;
}

/**
 * @private
 *
 * A failure the page shows as it is.
 */
export class GitHubError extends Error {}

/** @private */
export interface GitHub extends RemoteSource {
    /** The head of the pull request against the commit it branched off its base branch. */
    comparisonOfPullRequest(number: number): Promise<Comparison>;
    /** The commit the pull request points at now. */
    headOfPullRequest(number: number): Promise<string>;
    /** A file of the commit by its path in the repository, not below the Administration folder. */
    readRepositoryFile(commit: string, file: string): Promise<string>;
    /** The commit a branch, a tag or a hash names. */
    commitOf(revision: string): Promise<string>;
    /** The page of the line that a finding names as `<file>:<line>`. */
    sourceUrl(commit: string, at: string): string;
}

interface PullRequest {
    head: { sha: string };
    base: { ref: string };
}

interface Tree {
    truncated: boolean;
    tree: Array<{ path: string; type: string; sha: string }>;
}

const READ_ATTEMPTS = 3;

const RATE_LIMITED = [
    403,
    429,
];

/** Each segment on its own, so a `#` or a `?` in a name stays part of the path. */
function encodePath(path: string): string {
    return path.split('/').map(encodeURIComponent).join('/');
}

/** A `.` or `..` segment would leave the address of the repository, because a browser resolves it. */
function encodeRevision(revision: string): string {
    if (revision.split('/').some((segment) => ['', '.', '..'].includes(segment))) {
        throw new GitHubError(`${revision} is no branch, tag or commit.`);
    }

    return encodePath(revision);
}

/** Every commit goes into addresses unencoded, so only a hash is taken from an answer of GitHub. */
function commitNamed(value: unknown, subject: string): string {
    if (!isCommitHash(value)) {
        throw new GitHubError(`GitHub named no commit for ${subject}.`);
    }

    return value;
}

function rateLimitText(response: HttpResponse, hasToken: boolean): string {
    const limit = hasToken
        ? 'GitHub allows a limited number of requests per hour with this token'
        : 'GitHub allows 60 requests per hour without a login';
    const reset = Number(response.headers.get('x-ratelimit-reset'));

    return reset > 0
        ? `${limit}, and they are used up until ${new Date(reset * 1000).toLocaleTimeString()}.`
        : `${limit}, and they are used up for now.`;
}

function apiFailure(response: HttpResponse, subject: string, hasToken: boolean): GitHubError {
    if (RATE_LIMITED.includes(response.status) && response.headers.get('x-ratelimit-remaining') === '0') {
        return new GitHubError(rateLimitText(response, hasToken));
    }

    return new GitHubError(
        response.status === 404 ? `GitHub does not know ${subject}.` : `GitHub answered ${response.status} for ${subject}.`,
    );
}

/** @private */
export function createGitHub({ repository, administration, fetch: request, token }: GitHubOptions): GitHub {
    const prefix = `${administration}/`;
    const repositoryPath = (commit: string, file: string): string => `${commit}/${encodePath(file)}`;

    const api = async (path: string, subject: string, accept: string): Promise<HttpResponse> => {
        const response = await request(`https://api.github.com/repos/${repository}/${path}`, {
            headers: { Accept: accept, ...(token ? { Authorization: `Bearer ${token}` } : {}) },
        });

        if (!response.ok) {
            throw apiFailure(response, subject, token !== undefined);
        }

        return response;
    };

    const json = async <Body>(path: string, subject: string): Promise<Body> =>
        (await (await api(path, subject, 'application/vnd.github+json')).json()) as Body;

    /** `name` is how a failure names the file. */
    const readFile = async (commit: string, file: string, name: string, attempt = 1): Promise<string> => {
        const response = await request(
            `https://raw.githubusercontent.com/${repository}/${repositoryPath(commit, file)}`,
        ).catch(() => /* A request without an answer is asked again like one with a bad answer. */ null);

        if (response?.ok) {
            return textOf(response);
        }

        if (response?.status === 429) {
            throw new GitHubError('GitHub refuses to deliver more files for now. Wait a while, then compare again.');
        }

        if (attempt < READ_ATTEMPTS) {
            return readFile(commit, file, name, attempt + 1);
        }

        throw new GitHubError(`GitHub did not deliver ${name} of commit ${commit}.`);
    };

    const pullRequestOf = async (number: number): Promise<{ subject: string; head: string; baseBranch: string }> => {
        const subject = `pull request #${number}`;
        const { head, base } = await json<PullRequest>(`pulls/${number}`, subject);

        return { subject, head: commitNamed(head.sha, `the head of ${subject}`), baseBranch: base.ref };
    };

    return {
        async comparisonOfPullRequest(number) {
            const { subject, head, baseBranch } = await pullRequestOf(number);
            // The changed files are only on the first page, and the merge base is on every page.
            const comparison = await json<{ merge_base_commit: { sha: string } }>(
                `compare/${encodeRevision(baseBranch)}...${head}?per_page=1&page=2`,
                subject,
            );
            const base = commitNamed(comparison.merge_base_commit.sha, `the merge base of ${subject}`);

            // After a merge with a merge commit, the base branch holds the head, so the head is its own merge base.
            if (base === head) {
                throw new GitHubError(
                    `The head of ${subject} is already part of ${baseBranch}. Compare two revisions instead.`,
                );
            }

            return { base, head };
        },

        async headOfPullRequest(number) {
            return (await pullRequestOf(number)).head;
        },

        async commitOf(revision) {
            if (isCommitHash(revision)) {
                return revision;
            }

            const response = await api(
                `commits/${encodeRevision(revision)}`,
                `the revision ${revision}`,
                'application/vnd.github.sha',
            );
            return commitNamed((await response.text()).trim(), `the revision ${revision}`);
        },

        async listFiles(commit): Promise<FileList> {
            const { tree, truncated } = await json<Tree>(`git/trees/${commit}?recursive=1`, `commit ${commit}`);

            if (truncated) {
                throw new GitHubError(`GitHub cut the file list of commit ${commit} short.`);
            }

            return new Map(
                tree
                    .filter(({ type, path }) => type === 'blob' && path.startsWith(prefix))
                    .map(({ path, sha }): [string, string] => [path.slice(prefix.length), sha]),
            );
        },

        readFile: (commit, file) => readFile(commit, `${prefix}${file}`, file),

        readRepositoryFile: (commit, file) => readFile(commit, file, file),

        sourceUrl(commit, at) {
            const separator = at.lastIndexOf(':');

            return `https://github.com/${repository}/blob/${repositoryPath(commit, `${prefix}${at.slice(0, separator)}`)}#L${at.slice(separator + 1)}`;
        },
    };
}
