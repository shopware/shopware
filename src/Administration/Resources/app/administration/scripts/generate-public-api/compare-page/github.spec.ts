/**
 * @sw-package framework
 */
import { GitHubError, createGitHub } from './github';
import type { HttpResponse } from './http';
import {
    ADMINISTRATION,
    BASE_COMMIT,
    HEAD_COMMIT,
    PULL_REQUEST,
    REPOSITORY,
    fixtureCase,
    fixtureGitHub,
} from './testing/fixture-github';
import { respond } from './testing/http-response';

const API = `https://api.github.com/repos/${REPOSITORY}`;
const RAW = `https://raw.githubusercontent.com/${REPOSITORY}`;
const TEMPLATE = 'src/app/component/base/sw-example-state-card/sw-example-state-card.html.twig';

describe('createGitHub', () => {
    const blockMoved = fixtureCase('block-moved');

    function gitHubWith(overrides?: (url: string) => HttpResponse | undefined, token?: string) {
        const served = fixtureGitHub(blockMoved, overrides);

        return {
            served,
            github: createGitHub({ repository: REPOSITORY, administration: ADMINISTRATION, fetch: served.fetch, token }),
        };
    }

    it('compares the head of a pull request with the commit it branched off its base branch', async () => {
        const { github } = gitHubWith();

        await expect(github.comparisonOfPullRequest(PULL_REQUEST)).resolves.toEqual({
            base: BASE_COMMIT,
            head: HEAD_COMMIT,
        });
    });

    /**
     * A pull request merged with a merge commit was compared with itself and passed.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    it('refuses a pull request whose head its base branch already holds', async () => {
        const { github } = gitHubWith((url) =>
            url.startsWith(`${API}/compare/`) ? respond({ merge_base_commit: { sha: HEAD_COMMIT } }) : undefined,
        );

        await expect(github.comparisonOfPullRequest(PULL_REQUEST)).rejects.toThrow(
            new GitHubError(
                `The head of pull request #${PULL_REQUEST} is already part of trunk. Compare two revisions instead.`,
            ),
        );
    });

    /**
     * Commits from the answers of GitHub went into addresses unchecked.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    it('refuses a pull request for which GitHub names no head commit', async () => {
        const { github } = gitHubWith((url) =>
            url === `${API}/pulls/${PULL_REQUEST}`
                ? respond({ head: { sha: '../user' }, base: { ref: 'trunk' } })
                : undefined,
        );

        await expect(github.comparisonOfPullRequest(PULL_REQUEST)).rejects.toThrow(
            new GitHubError(`GitHub named no commit for the head of pull request #${PULL_REQUEST}.`),
        );
    });

    it('asks GitHub for the commit of a branch or a tag, and takes a hash as it is', async () => {
        const { github, served } = gitHubWith((url) =>
            url === `${API}/commits/release/6.7` ? respond(`${HEAD_COMMIT}\n`) : undefined,
        );

        await expect(github.commitOf('release/6.7')).resolves.toBe(HEAD_COMMIT);
        await expect(github.commitOf(BASE_COMMIT)).resolves.toBe(BASE_COMMIT);
        expect(served.requests).toEqual([`${API}/commits/release/6.7`]);
    });

    /**
     * A `..` in a revision made the page call another address of the API.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    it('refuses a revision that would leave the repository without asking GitHub', async () => {
        const { github, served } = gitHubWith();

        await expect(github.commitOf('../../../../user')).rejects.toThrow(
            new GitHubError('../../../../user is no branch, tag or commit.'),
        );
        expect(served.requests).toEqual([]);
    });

    /**
     * Commits from the answers of GitHub went into addresses unchecked.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    it('refuses an answer for a revision that names no commit', async () => {
        const { github } = gitHubWith((url) => (url === `${API}/commits/trunk` ? respond('<html></html>') : undefined));

        await expect(github.commitOf('trunk')).rejects.toThrow(
            new GitHubError('GitHub named no commit for the revision trunk.'),
        );
    });

    it('lists the files of the Administration by their path below it', async () => {
        const { github } = gitHubWith();

        const files = await github.listFiles(BASE_COMMIT);

        expect([...files.keys()].sort()).toEqual([
            'src/app/component/base/sw-example-state-card/index.js',
            TEMPLATE,
            'src/app/component/example.spec.js',
            'src/app/component/index.ts',
        ]);
    });

    it('refuses a file list that GitHub cut short', async () => {
        const { github } = gitHubWith((url) =>
            url.includes('/git/trees/') ? respond({ truncated: true, tree: [] }) : undefined,
        );

        await expect(github.listFiles(BASE_COMMIT)).rejects.toThrow('GitHub cut the file list');
    });

    it('reads a file of a commit and keeps its byte order mark', async () => {
        const { github } = gitHubWith((url) =>
            url === `${RAW}/${HEAD_COMMIT}/${ADMINISTRATION}/src/bom.js` ? respond('﻿export default {};') : undefined,
        );

        await expect(github.readFile(HEAD_COMMIT, 'src/bom.js')).resolves.toBe('﻿export default {};');
        await expect(github.readFile(HEAD_COMMIT, TEMPLATE)).resolves.toContain('{% block sw_example_state_card %}');
    });

    it('asks again when a file does not arrive', async () => {
        let failures = 2;
        const { github } = gitHubWith((url) => {
            if (!url.startsWith(RAW) || failures === 0) {
                return undefined;
            }

            failures -= 1;

            return respond('', 502);
        });

        await expect(github.readFile(HEAD_COMMIT, TEMPLATE)).resolves.toContain('{% block');
    });

    it('names the file that GitHub keeps failing to deliver', async () => {
        const { github } = gitHubWith((url) => (url.startsWith(RAW) ? respond('', 502) : undefined));

        await expect(github.readFile(HEAD_COMMIT, TEMPLATE)).rejects.toThrow(
            new GitHubError(`GitHub did not deliver ${TEMPLATE} of commit ${HEAD_COMMIT}.`),
        );
    });

    /**
     * A refused file was asked for again at once, and the error did not say that GitHub refused it.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    it('stops asking for files when GitHub refuses them, and says so', async () => {
        const { github, served } = gitHubWith((url) => (url.startsWith(RAW) ? respond('', 429) : undefined));

        await expect(github.readFile(HEAD_COMMIT, TEMPLATE)).rejects.toThrow(
            new GitHubError('GitHub refuses to deliver more files for now. Wait a while, then compare again.'),
        );
        expect(served.requests).toHaveLength(1);
    });

    it('says until when the requests without a login are used up', async () => {
        const reset = new Date(2026, 10, 27, 14, 30);
        const { github } = gitHubWith(() =>
            respond({ message: 'API rate limit exceeded' }, 403, {
                'x-ratelimit-remaining': '0',
                'x-ratelimit-reset': String(reset.getTime() / 1000),
            }),
        );

        await expect(github.comparisonOfPullRequest(PULL_REQUEST)).rejects.toThrow(
            `GitHub allows 60 requests per hour without a login, and they are used up until ${reset.toLocaleTimeString()}.`,
        );
    });

    /**
     * The message named the limit without a login for a token too, and a time of 1970 without a reset header.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    it('says that the requests of a token are used up, without a time GitHub did not send', async () => {
        const { github } = gitHubWith(
            () => respond({ message: 'API rate limit exceeded' }, 403, { 'x-ratelimit-remaining': '0' }),
            'secret',
        );

        await expect(github.comparisonOfPullRequest(PULL_REQUEST)).rejects.toThrow(
            new GitHubError(
                'GitHub allows a limited number of requests per hour with this token, and they are used up for now.',
            ),
        );
    });

    /**
     * An unknown pull request was reported as a rate limit when it was the last request of the hour.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    it('says which pull request GitHub does not know with the last request of the hour', async () => {
        const { github } = gitHubWith((url) =>
            url === `${API}/pulls/404`
                ? respond({ message: 'Not Found' }, 404, { 'x-ratelimit-remaining': '0' })
                : undefined,
        );

        await expect(github.comparisonOfPullRequest(404)).rejects.toThrow('GitHub does not know pull request #404.');
    });

    it('says which pull request GitHub does not know', async () => {
        const { github } = gitHubWith();

        await expect(github.comparisonOfPullRequest(404)).rejects.toThrow('GitHub does not know pull request #404.');
    });

    it('sends the token to the API only', async () => {
        const headers: Array<[string, string | undefined]> = [];
        const served = fixtureGitHub(blockMoved);
        const github = createGitHub({
            repository: REPOSITORY,
            administration: ADMINISTRATION,
            token: 'secret',
            fetch: (url, init) => {
                headers.push([
                    new URL(url).host,
                    init?.headers.Authorization,
                ]);

                return served.fetch(url, init);
            },
        });

        await github.listFiles(BASE_COMMIT);
        await github.readFile(BASE_COMMIT, TEMPLATE);

        expect(headers).toEqual([
            ['api.github.com', 'Bearer secret'],
            ['raw.githubusercontent.com', undefined],
        ]);
    });

    it('links the line a finding names in the commit', () => {
        const { github } = gitHubWith();

        expect(github.sourceUrl(HEAD_COMMIT, `${TEMPLATE}:28`)).toBe(
            `https://github.com/${REPOSITORY}/blob/${HEAD_COMMIT}/${ADMINISTRATION}/${TEMPLATE}#L28`,
        );
    });

    /**
     * A `#` in a path cut the address of the file short.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    it('keeps a # in the name of a file part of its path', async () => {
        const { github, served } = gitHubWith((url) =>
            url === `${RAW}/${HEAD_COMMIT}/${ADMINISTRATION}/src/odd%23name.js` ? respond('export default {};') : undefined,
        );

        await expect(github.readFile(HEAD_COMMIT, 'src/odd#name.js')).resolves.toBe('export default {};');
        expect(served.requests).toHaveLength(1);
        expect(github.sourceUrl(HEAD_COMMIT, 'src/odd#name.js:3')).toBe(
            `https://github.com/${REPOSITORY}/blob/${HEAD_COMMIT}/${ADMINISTRATION}/src/odd%23name.js#L3`,
        );
    });
});
