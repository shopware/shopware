/**
 * Files the tracking issues of a failed nightly from the payload report-phpunit-nightly-failures.ts wrote.
 * Called by .github/workflows/report-phpunit-failures.yml.
 */

import { readFileSync } from 'node:fs';

type IssueContent = {
    issueTitle: string;
    issueMarker: string;
    issueBody: string;
    commentBody: string;
    label: string | null;
};
type TrackedIssue = { number: number; node_id: string; title: string; body?: string | null; type?: unknown };
type StatusOption = { id: string; name: string };
type ProjectItem = { id: string; project: { id: string; title: string }; fieldValueByName: unknown };
// The subset of the github-script arguments this script uses
/* eslint-disable @typescript-eslint/no-explicit-any */
type Toolkit = {
    github: any;
    core: { info(message: string): void; warning(message: string): void };
    context: { repo: { owner: string; repo: string } };
    getOctokit(token: string): any;
};
/* eslint-enable @typescript-eslint/no-explicit-any */

const PROJECT_ITEM_ATTEMPTS = 6;
const PROJECT_ITEM_DELAY_MS = 10000;

// The intake column has a different name on each board; the leftmost option is the intake lane by convention
export function pickIntakeOption(options: StatusOption[]): StatusOption | undefined {
    return (
        options.find((candidate) => /refine/i.test(candidate.name)) ??
        options.find((candidate) => /triage/i.test(candidate.name)) ??
        options[0]
    );
}

export function findTrackedIssue(openIssues: TrackedIssue[], content: IssueContent): TrackedIssue | undefined {
    return openIssues.find(
        (issue) =>
            issue.title === content.issueTitle && typeof issue.body === 'string' && issue.body.includes(content.issueMarker),
    );
}

export async function publishNightlyFailureIssues({ github, core, context, getOctokit }: Toolkit): Promise<void> {
    const payloadFile = process.env['ISSUE_PAYLOAD_FILE'];
    if (!payloadFile) {
        throw new Error('ISSUE_PAYLOAD_FILE is not set.');
    }

    const payload = JSON.parse(readFileSync(payloadFile, 'utf8')) as { issues: IssueContent[] };
    const { owner, repo } = context.repo;
    const projects = process.env['STS_TOKEN'] ? getOctokit(process.env['STS_TOKEN']) : null;

    const setIntakeStatus = async (item: ProjectItem, issueNumber: number): Promise<void> => {
        const { node } = await projects.graphql(
            `query($id: ID!) {
                node(id: $id) { ... on ProjectV2 { field(name: "Status") { ... on ProjectV2SingleSelectField { id options { id name } } } } }
            }`,
            { id: item.project.id },
        );
        const option = pickIntakeOption(node?.field?.options ?? []);
        if (!option) {
            core.info(`Project "${item.project.title}" has no status options; issue #${issueNumber} left as is`);
            return;
        }

        await projects.graphql(
            `mutation($project: ID!, $item: ID!, $field: ID!, $option: String!) {
                updateProjectV2ItemFieldValue(input: {projectId: $project, itemId: $item, fieldId: $field, value: {singleSelectOptionId: $option}}) { projectV2Item { id } }
            }`,
            { project: item.project.id, item: item.id, field: node.field.id, option: option.id },
        );
        core.info(`Set "${option.name}" on project "${item.project.title}" for issue #${issueNumber}`);
    };

    // An item without a status does not show on the domain boards
    const ensureTriageStatus = async (issue: TrackedIssue): Promise<void> => {
        if (!projects) {
            core.warning(`No project token available: triage status not set for issue #${issue.number}`);
            return;
        }

        // The auto-add bot attaches the project items a moment after the issue is created
        for (let attempt = 0; attempt < PROJECT_ITEM_ATTEMPTS; attempt++) {
            const { node } = await projects.graphql(
                `query($id: ID!) {
                    node(id: $id) {
                        ... on Issue {
                            projectItems(first: 10) {
                                nodes {
                                    id
                                    project { id title }
                                    fieldValueByName(name: "Status") { ... on ProjectV2ItemFieldSingleSelectValue { name } }
                                }
                            }
                        }
                    }
                }`,
                { id: issue.node_id },
            );
            const items: ProjectItem[] = node?.projectItems?.nodes ?? [];
            if (items.length > 0) {
                for (const item of items.filter((candidate) => !candidate.fieldValueByName)) {
                    await setIntakeStatus(item, issue.number);
                }
                return;
            }

            await new Promise((resolve) => setTimeout(resolve, PROJECT_ITEM_DELAY_MS));
        }

        core.warning(`No project items appeared for issue #${issue.number}; triage status not set`);
    };

    const openIssues: TrackedIssue[] = await github.paginate(github.rest.issues.listForRepo, {
        owner,
        repo,
        state: 'open',
        per_page: 100,
    });

    const upsert = async (content: IssueContent): Promise<TrackedIssue> => {
        const existing = findTrackedIssue(openIssues, content);
        if (existing) {
            await github.rest.issues.createComment({
                owner,
                repo,
                issue_number: existing.number,
                body: content.commentBody,
            });
            core.info(`Added comment to issue #${existing.number}`);

            return existing;
        }

        const created = await github.rest.issues.create({
            owner,
            repo,
            title: content.issueTitle,
            body: content.issueBody,
            labels: content.label ? [content.label] : [],
            type: 'Bug',
        });
        core.info(`Created issue #${created.data.number}`);
        if (!created.data.type) {
            core.warning(`Issue #${created.data.number} was created without an issue type`);
        }

        return created.data;
    };

    for (const content of payload.issues) {
        const issue = await upsert(content);
        try {
            // Also sets the status of a commented issue that still has none
            await ensureTriageStatus(issue);
        } catch (error) {
            const message = error instanceof Error ? error.message : String(error);
            core.warning(`Could not set the triage status for issue #${issue.number}: ${message}`);
        }
    }
}
