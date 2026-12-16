// Issue comment commands and the workflow each one starts.
export const COMMANDS: Record<string, string> = {
    'sw-triage': 'sw-triage.lock.yml',
    'sw-nightly': 'sw-nightly.lock.yml',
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

export type Decision = { workflow: string } | { skip: string };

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

    if (isPullRequest) {
        return { skip: `/${command} only runs on issues` };
    }

    if (!ALLOWED_PERMISSIONS.includes(permission)) {
        return { skip: `/${command} needs write access to the repository, the author has "${permission}"` };
    }

    return { workflow: COMMANDS[command] };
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

    await github.rest.actions.createWorkflowDispatch({
        ...context.repo,
        workflow_id: decision.workflow,
        ref: repository?.default_branch ?? 'trunk',
        inputs: { issue_number: String(issue.number) },
    });
    core.info(`Dispatched ${decision.workflow} for #${issue.number}`);

    await github.rest.reactions.createForIssueComment({ ...context.repo, comment_id: comment.id, content: 'eyes' });
}
