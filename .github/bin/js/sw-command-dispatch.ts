export type Command = {
    workflow: string;
    // where the command is accepted, and the workflow input that takes the number
    on: 'issue' | 'pull_request';
    input: string;
    // fixed inputs of the dispatched run
    inputs?: Record<string, string>;
    // workflow input that takes the request, the text after the command
    requestInput?: string;
    // workflow input that takes the link to the comment, which tells where the request was made
    commentInput?: string;
    // also accepted in an inline review comment
    reviewComments?: boolean;
};

// Comment commands and the workflow each one starts.
export const COMMANDS: Record<string, Command> = {
    'sw-triage': { workflow: 'sw-triage.lock.yml', on: 'issue', input: 'issue_number' },
    'sw-nightly': { workflow: 'sw-nightly.lock.yml', on: 'issue', input: 'issue_number' },
    'sw-review': { workflow: 'sw-review.lock.yml', on: 'pull_request', input: 'pr_number' },
    'sw-bugfixer': {
        workflow: 'sw-bugfixer.lock.yml',
        on: 'pull_request',
        input: 'pr_number',
        inputs: { mode: 'improve-pr' },
        requestInput: 'instruction',
        commentInput: 'comment_url',
        reviewComments: true,
    },
};

// gh aw accepted a slash command from the roles admin, maintainer and write; `permission` maps maintain to write.
const ALLOWED_PERMISSIONS = ['admin', 'write'];

type Repo = { owner: string; repo: string };

type GitHub = {
    rest: {
        repos: {
            getCollaboratorPermissionLevel(params: Repo & { username: string }): Promise<{
                data: { permission: string };
            }>;
        };
        actions: {
            createWorkflowDispatch(
                params: Repo & { workflow_id: string; ref: string; inputs: Record<string, string> },
            ): Promise<unknown>;
        };
        reactions: {
            createForIssueComment(params: Repo & { comment_id: number; content: string }): Promise<unknown>;
            createForPullRequestReviewComment(params: Repo & { comment_id: number; content: string }): Promise<unknown>;
        };
    };
};

type Core = {
    info(message: string): void;
    notice(message: string): void;
};

type Context = {
    repo: Repo;
    eventName: string;
    payload: {
        issue?: { number: number; pull_request?: unknown };
        pull_request?: { number: number };
        comment?: { id: number; body?: string | null; html_url?: string; user?: { login: string } | null };
        repository?: { default_branch?: string };
    };
};

export type Decision = { command: Command } | { skip: string };

export function parseCommand(body: string | null | undefined): string | null {
    const match = /^\/([a-z-]+)(?:\s|$)/.exec(body ?? '');

    return match !== null && Object.hasOwn(COMMANDS, match[1]) ? match[1] : null;
}

export function decide({
    body,
    isPullRequest,
    isReviewComment = false,
    permission,
}: {
    body: string | null | undefined;
    isPullRequest: boolean;
    isReviewComment?: boolean;
    permission: string;
}): Decision {
    const name = parseCommand(body);
    if (name === null) {
        return { skip: 'the comment does not start with a known command' };
    }

    const command = COMMANDS[name];
    if ((command.on === 'pull_request') !== isPullRequest) {
        return { skip: `/${name} only runs on ${isPullRequest ? 'issues' : 'pull requests'}` };
    }

    if (isReviewComment && command.reviewComments !== true) {
        return { skip: `/${name} does not run from a review comment` };
    }

    if (!ALLOWED_PERMISSIONS.includes(permission)) {
        return { skip: `/${name} needs write access to the repository, the author has "${permission}"` };
    }

    return { command };
}

export async function dispatchCommand({
    github,
    context,
    core,
}: {
    github: GitHub;
    context: Context;
    core: Core;
}): Promise<void> {
    const { issue, pull_request: pullRequest, comment, repository } = context.payload;
    const isReviewComment = context.eventName === 'pull_request_review_comment';
    const number = isReviewComment ? pullRequest?.number : issue?.number;
    if (number === undefined || !comment) {
        throw new Error('The event carries no issue or pull request comment');
    }

    // Parse first, so a comment without a command costs no API call.
    let permission = 'none';
    if (parseCommand(comment.body) !== null && comment.user) {
        const { data } = await github.rest.repos.getCollaboratorPermissionLevel({
            ...context.repo,
            username: comment.user.login,
        });
        permission = data.permission;
    }

    const decision = decide({
        body: comment.body,
        isPullRequest: isReviewComment || issue?.pull_request != null,
        isReviewComment,
        permission,
    });
    if ('skip' in decision) {
        core.notice(`Nothing dispatched: ${decision.skip}`);

        return;
    }

    const { workflow, on, input, inputs: fixedInputs = {}, requestInput, commentInput } = decision.command;
    if (commentInput !== undefined && !comment.html_url) {
        throw new Error('The comment has no link to pass on');
    }

    const inputs: Record<string, string> = { ...fixedInputs, [input]: String(number) };
    if (on === 'pull_request') {
        // gh aw only replaces the agent config of the pull request head with the one of the base branch for a known pull request
        inputs.aw_context = JSON.stringify({
            item_type: 'pull_request',
            item_number: number,
            ...(requestInput !== undefined ? { comment_id: comment.id } : {}),
        });
    }
    if (requestInput !== undefined) {
        // the author was checked above: the agent must not have to find the request among the comments of the pull request
        inputs[requestInput] = (comment.body ?? '').replace(/^\/[a-z-]+/, '').trim();
    }
    if (commentInput !== undefined) {
        inputs[commentInput] = String(comment.html_url);
    }
    await github.rest.actions.createWorkflowDispatch({
        ...context.repo,
        workflow_id: workflow,
        ref: repository?.default_branch ?? 'trunk',
        inputs,
    });
    core.info(`Dispatched ${workflow} for #${number}`);

    const reaction = { ...context.repo, comment_id: comment.id, content: 'eyes' };
    await (isReviewComment
        ? github.rest.reactions.createForPullRequestReviewComment(reaction)
        : github.rest.reactions.createForIssueComment(reaction));
}
