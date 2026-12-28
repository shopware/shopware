/**
 * Show which labels the pull request domain labeler would suggest for one pull request.
 * Reads only; it never adds a label.
 *
 * Usage, from the repository root:
 *   node .github/bin/js/domain-label-dry-run.ts <number> [owner/repo]
 *
 * The token comes from GITHUB_TOKEN, else from `gh auth token`.
 */

import { execFileSync } from 'node:child_process';

import { createRestClient, labelPullRequestDomain } from './domain-label.ts';

const [number, slug = 'shopware/shopware'] = process.argv.slice(2);
const [owner, repo] = slug.split('/');
if (!/^\d+$/.test(number ?? '') || !owner || !repo) {
    console.error('usage: domain-label-dry-run.ts <number> [owner/repo]');
    process.exit(2);
}

const token = process.env.GITHUB_TOKEN || execFileSync('gh', ['auth', 'token'], { encoding: 'utf8' }).trim();
const github = createRestClient(token);
const pullRequest = await github.getPullRequest({ owner, repo, pull_number: Number(number) });
const core = {
    info: (message: string) => console.log(message),
    summary: {
        addRaw: () => core.summary,
        write: async () => undefined,
    },
};

await labelPullRequestDomain({
    github,
    core,
    context: { repo: { owner, repo }, payload: { pull_request: pullRequest } },
    apply: false,
});
