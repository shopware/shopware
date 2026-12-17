export type Command = {
    workflow: string;
    // where the command is accepted, and the workflow input that takes the number
    on: 'issue' | 'pull_request';
    input: string;
};

// Comment commands and the workflow each one starts.
export const COMMANDS: Record<string, Command> = {
    'sw-triage': { workflow: 'sw-triage.lock.yml', on: 'issue', input: 'issue_number' },
    'sw-nightly': { workflow: 'sw-nightly.lock.yml', on: 'issue', input: 'issue_number' },
    'sw-review': { workflow: 'sw-review.lock.yml', on: 'pull_request', input: 'pr_number' },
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
        };
    };
};

type Core = {
    info(message: string): void;
    notice(message: string): void;
};

type Context = {
    repo: Repo;
    payload: {
        issue?: { number: number; pull_request?: unknown };
        comment?: { id: number; body?: string | null; user?: { login: string } | null };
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
    permission,
}: {
    body: string | null | undefined;
    isPullRequest: boolean;
    permission: string;
}): Decision {
    const command = parseCommand(body);
    if (command === null) {
        return { skip: 'the comment does not start with a known command' };
    }

    if ((COMMANDS[command].on === 'pull_request') !== isPullRequest) {
        return { skip: `/${command} only runs on ${isPullRequest ? 'issues' : 'pull requests'}` };
    }

    if (!ALLOWED_PERMISSIONS.includes(permission)) {
        return { skip: `/${command} needs write access to the repository, the author has "${permission}"` };
    }

    return { command: COMMANDS[command] };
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
    const { issue, comment, repository } = context.payload;
    if (!issue || !comment) {
        throw new Error('The event carries no issue comment');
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

    const decision = decide({ body: comment.body, isPullRequest: issue.pull_request != null, permission });
    if ('skip' in decision) {
        core.notice(`Nothing dispatched: ${decision.skip}`);

        return;
    }

    const { workflow, on, input } = decision.command;
    const inputs: Record<string, string> = { [input]: String(issue.number) };
    if (on === 'pull_request') {
        // gh aw only replaces the agent config of the pull request head with the one of the base branch for a known pull request
        inputs.aw_context = JSON.stringify({ item_type: 'pull_request', item_number: issue.number });
    }
    await github.rest.actions.createWorkflowDispatch({
        ...context.repo,
        workflow_id: workflow,
        ref: repository?.default_branch ?? 'trunk',
        inputs,
    });
    core.info(`Dispatched ${workflow} for #${issue.number}`);

    await github.rest.reactions.createForIssueComment({ ...context.repo, comment_id: comment.id, content: 'eyes' });
}
