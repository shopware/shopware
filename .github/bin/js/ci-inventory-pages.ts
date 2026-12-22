/**
 * Renders the pages of the CI pipeline inventory from the facts `ci-inventory.ts` collects
 * and the notes the `sw-ci-mapper` skill writes: purposes, required checks and the run history.
 *
 * Five pages per target: the overview, the audit results, and the workflows, jobs and actions inventories.
 *
 * @internal Tooling for the owners of the CI pipeline, not an API for extensions.
 */

import type { Inventory, JobEntry, PathFilter, WorkflowEntry } from './ci-inventory.ts';

export type RunHistory = {
    file: string;
    /** `active`, or the reason the workflow is disabled. */
    state: string;
    runs: number;
    /** The date of the last run as `YYYY-MM-DD`, null when the workflow never ran. */
    lastRun: string | null;
    event: string;
    conclusion: string;
};

/** One audit result: what was found, where, why it matters and what to do about it. */
export type Finding = { title: string; detail: string; where?: string[]; impact?: string; action?: string };

export type Notes = {
    /** The file name stem of the pages, such as `trunk`. */
    target: string;
    /** What the pages are about, such as `shopware/shopware, trunk`. */
    title: string;
    commit: string;
    /** The day the inventory was taken, as `YYYY-MM-DD`. */
    date: string;
    /** The major the branch is heading to, such as `6.8`, said at the top of the overview. */
    headingTo?: string;
    staleAfterDays: number;
    /** The order of the workflow groups on the overview. */
    groups: string[];
    workflows: Record<string, { group: string; purpose: string }>;
    /** One description per job, keyed `file#job id`. */
    jobs: Record<string, string>;
    /**
     * The decision a job takes, as the lines of a Mermaid flowchart, keyed `file#job id`.
     * Only for a job that decides something itself, such as which label to set, not for one that runs a tool and reports its result.
     */
    flows?: Record<string, string[]>;
    /**
     * What a workflow decides before its jobs run, as the lines of a Mermaid flowchart, keyed by workflow file.
     * Replaces the diagram of its jobs, for a workflow whose conditions say more than the order of its jobs.
     */
    workflowFlows?: Record<string, string[]>;
    /**
     * The jobs of another repository that start a workflow here, keyed by workflow file.
     * Each as `<owner>/<repository>: <file>#<job id>`, taken from the snapshot of that repository.
     */
    dispatchedBy?: Record<string, string[]>;
    /** The decision a composite action takes, as the lines of a Mermaid flowchart, keyed by the path of the action. */
    actionFlows?: Record<string, string[]>;
    /** What each action from outside does, keyed by the action without its version. */
    externalActions?: Record<string, string>;
    /** Descriptions for job ids that mean the same in every workflow, keyed by job id. */
    sharedJobs: Record<string, string>;
    /**
     * What a job output that lets other jobs skip stands for, keyed by the name of the output.
     * Completes "A pull request that ...", such as `only changes Markdown`.
     */
    shortcuts?: Record<string, string>;
    /** The required status check a workflow provides, keyed by workflow file. */
    requiredChecks: Record<string, string>;
    /** Workflows that only run when a pull request carries an opt-in label. */
    labelOptIn: string[];
    /** Every workflow registered in the repository, whether its file is in the checkout or not. */
    history: RunHistory[];
    /** What the mapping turned up that someone should act on, shown on the audit results page. */
    findings?: Finding[];
    /** Why the audit covers less than usual, such as a branch about to be retired, shown at the top of the audit results. */
    auditScope?: string;
};

export type NoteGaps = {
    undescribedWorkflows: string[];
    undescribedJobs: string[];
    undescribedActions: string[];
    unknownNotes: string[];
};

export type HistoryClasses = {
    disabled: RunHistory[];
    stalled: RunHistory[];
    leftovers: RunHistory[];
    elsewhere: RunHistory[];
};

const NOT_ESTABLISHED = 'Purpose not established.';
const UNGROUPED = 'Purpose not established';
const MILLISECONDS_PER_DAY = 86_400_000;

const code = (values: string[]): string => values.map((value) => `\`${value}\``).join(', ');

const stem = (file: string): string => file.replace(/\.ya?ml$/, '');

const nodeId = (text: string): string => text.replaceAll(/[^A-Za-z0-9]/g, '_');

/** Text for a Mermaid label: a line break, a quote, an angle bracket or a backtick read from a workflow file cannot end the label or add markup. */
const labelText = (text: string): string =>
    text
        .replace(/\s+/g, ' ')
        .replaceAll('"', '#quot;')
        .replaceAll('<', '#lt;')
        .replaceAll('>', '#gt;')
        .replaceAll('`', '#96;');

/** The workflows of the same repository a workflow calls. */
const callees = (workflow: WorkflowEntry | undefined): string[] => [
    ...new Set(
        (workflow?.jobs ?? [])
            .map((job) => job.calls ?? '')
            .filter((calls) => calls.startsWith('./.github/workflows/'))
            .map((calls) => calls.slice('./.github/workflows/'.length)),
    ),
];

const describeJob = (notes: Notes, workflow: WorkflowEntry, job: JobEntry): string =>
    notes.jobs[`${workflow.file}#${job.id}`] ?? notes.sharedJobs[job.id] ?? NOT_ESTABLISHED;

const CONDITION_LIMIT = 300;

/** A job condition on one line; one too long to read points at the workflow file instead. */
function describeCondition(condition: string): string {
    const oneLine = condition.replace(/\s+/g, ' ');

    if (oneLine.includes('`')) {
        // A backtick would end the code span early.
        return 'a condition with a backtick, see the workflow file';
    }

    return oneLine.length > CONDITION_LIMIT
        ? `a condition of ${oneLine.length} characters, see the workflow file`
        : `\`${oneLine}\``;
}

/** What the notes do not cover, and what they cover that the checkout no longer has. */
export function findNoteGaps(inventory: Inventory, notes: Notes): NoteGaps {
    const jobKeys = inventory.workflows.flatMap((workflow) => workflow.jobs.map((job) => `${workflow.file}#${job.id}`));
    const files = inventory.workflows.map((workflow) => workflow.file);

    const external = [...collectActionUses(inventory).keys()].filter((name) => !name.startsWith('./')).sort();
    const paths = inventory.actions.map((action) => action.path);

    return {
        undescribedWorkflows: files.filter((file) => !(file in notes.workflows)),
        undescribedActions: external.filter((name) => !(name in (notes.externalActions ?? {}))),
        undescribedJobs: jobKeys.filter((key) => !(key in notes.jobs) && !(key.split('#')[1] in notes.sharedJobs)),
        unknownNotes: [
            ...Object.keys(notes.workflows).filter((file) => !files.includes(file)),
            ...Object.keys(notes.jobs).filter((key) => !jobKeys.includes(key)),
            ...Object.keys(notes.flows ?? {}).filter((key) => !jobKeys.includes(key)),
            ...Object.keys(notes.workflowFlows ?? {}).filter((file) => !files.includes(file)),
            ...Object.keys(notes.dispatchedBy ?? {}).filter((file) => !files.includes(file)),
            ...Object.keys(notes.actionFlows ?? {}).filter((path) => !paths.includes(path)),
            ...Object.keys(notes.externalActions ?? {}).filter((name) => !external.includes(name)),
        ].sort(),
    };
}

const ageInDays = (notes: Notes, date: string): number =>
    Math.round((new Date(notes.date).getTime() - new Date(date).getTime()) / MILLISECONDS_PER_DAY);

/** Sorts the registered workflows into the cases that need a decision. */
export function classifyHistory(inventory: Inventory, notes: Notes): HistoryClasses {
    const inCheckout = new Set(inventory.workflows.map((workflow) => workflow.file));
    const called = new Set(inventory.workflows.flatMap((workflow) => callees(workflow)));
    const isStale = (entry: RunHistory): boolean =>
        entry.lastRun === null || ageInDays(notes, entry.lastRun) > notes.staleAfterDays;
    const present = notes.history.filter((entry) => inCheckout.has(entry.file));
    const absent = notes.history.filter((entry) => !inCheckout.has(entry.file));

    return {
        disabled: present.filter((entry) => entry.state !== 'active'),
        // A workflow another workflow calls has its runs counted under the caller.
        stalled: present.filter((entry) => entry.state === 'active' && !called.has(entry.file) && isStale(entry)),
        leftovers: absent.filter(isStale),
        elsewhere: absent.filter((entry) => !isStale(entry)),
    };
}

/** How the diagrams are drawn as images: right-angled arrows and small boxes. */
export const DIAGRAM_CONFIG = {
    theme: 'neutral',
    layout: 'elk',
    elk: { mergeEdges: true, nodePlacementStrategy: 'BRANDES_KOEPF' },
    flowchart: { padding: 10, wrappingWidth: 170, diagramPadding: 10 },
    themeVariables: { fontSize: '13px' },
};

const DECISION = /(\w+)\{("[^"]*"|[^{}"]+)\}/g;

/** The diagrams of a page, in the order they appear. */
export function extractDiagrams(page: string): string[] {
    return [...page.matchAll(/```mermaid\n([\s\S]*?)\n```/g)].map((match) => match[1]);
}

/** A diamond grows with its text in both directions, so a decision is drawn as a coloured hexagon instead. */
export function styleDiagram(diagram: string): string {
    const decisions = [...new Set([...diagram.matchAll(DECISION)].map((match) => match[1]))];
    if (decisions.length === 0) {
        return diagram;
    }

    return [
        diagram.replace(DECISION, '$1{{$2}}'),
        '    classDef decision fill:#fff7d6,stroke:#7f5f01',
        `    class ${decisions.join(',')} decision`,
    ].join('\n');
}

const fence = (lines: string[], direction: 'LR' | 'TD' = 'LR'): string[] => [
    '```mermaid',
    `flowchart ${direction}`,
    ...lines,
    '```',
    '',
];

/** One box per group of workflows that an event starts. */
function renderEvent(notes: Notes, title: string, event: string, workflows: WorkflowEntry[]): string[] {
    if (workflows.length === 0) {
        return [];
    }

    const prefix = nodeId(title);
    const groupOf = (workflow: WorkflowEntry): string => notes.workflows[workflow.file]?.group ?? UNGROUPED;
    const lines = [`    ${prefix}_event(["${labelText(event)}"])`];

    for (const group of [...notes.groups, UNGROUPED]) {
        const members = workflows.filter((workflow) => groupOf(workflow) === group);
        if (members.length === 0) {
            continue;
        }

        lines.push(`    subgraph ${prefix}_${nodeId(group)}["${labelText(group)}"]`, '        direction TB');
        for (const workflow of members) {
            const marks = [
                workflow.file in notes.requiredChecks ? `required: ${notes.requiredChecks[workflow.file]}` : '',
                notes.labelOptIn.includes(workflow.file) ? 'on label' : '',
                event.startsWith('Push') && workflow.pushBranches.length > 0 ? workflow.pushBranches.join(', ') : '',
            ].filter((mark) => mark !== '');

            lines.push(
                `        ${prefix}_${nodeId(workflow.file)}["${[stem(workflow.file), ...marks].map(labelText).join('<br>')}"]`,
            );
        }
        lines.push('    end', `    ${prefix}_event --> ${prefix}_${nodeId(group)}`);
    }

    return [`### ${title}`, '', ...fence(lines)];
}

/** The edges from a workflow to the workflows it calls, at every depth; a workflow already on the path is drawn but not followed again. */
function callEdges(byFile: Map<string, WorkflowEntry>, parentId: string, file: string, path: string[] = [file]): string[] {
    return callees(byFile.get(file))
        .sort()
        .flatMap((callee) => {
            const id = `${parentId}_${nodeId(callee)}`;
            const edge = `    ${parentId} --> ${id}["${labelText(stem(callee))}"]`;

            return path.includes(callee) ? [edge] : [edge, ...callEdges(byFile, id, callee, [...path, callee])];
        });
}

/** One tree per workflow that starts on its own and calls other workflows. */
function renderCallTrees(inventory: Inventory, title: string, intro: string, roots: WorkflowEntry[]): string[] {
    if (roots.length === 0) {
        return [];
    }

    const byFile = new Map(inventory.workflows.map((workflow) => [workflow.file, workflow]));
    const lines: string[] = [];

    for (const root of roots) {
        const rootId = `${nodeId(title)}_${nodeId(root.file)}`;
        const starts = root.triggers.filter((trigger) => trigger !== 'workflow_call').join(', ');

        lines.push(`    ${rootId}_event(["${labelText(starts)}"]) --> ${rootId}["${labelText(stem(root.file))}"]`);
        lines.push(...callEdges(byFile, rootId, root.file));
    }

    return [
        `### ${title}`,
        '',
        intro,
        '',
        ...fence(lines),
    ];
}

/** The workflows another repository starts here, with the workflows they call in turn. */
function renderDispatched(inventory: Inventory, notes: Notes): string[] {
    const byFile = new Map(inventory.workflows.map((workflow) => [workflow.file, workflow]));
    const lines: string[] = [];

    for (const [file, sources] of Object.entries(notes.dispatchedBy ?? {})) {
        const id = `Dispatched_${nodeId(file)}`;

        lines.push(`    ${id}["${labelText(stem(file))}"]`);
        for (const source of sources) {
            lines.push(`    Dispatched_from_${nodeId(source)}[["${labelText(source).replace(': ', '<br>')}"]] -.-> ${id}`);
        }
        lines.push(...callEdges(byFile, id, file));
    }

    return lines.length === 0
        ? []
        : [
              '### Started by another repository',
              '',
              'Another repository starts these workflows and waits for their result: a failure here fails the job there.',
              'A dotted arrow comes from the job that starts the workflow.',
              '',
              ...fence(lines),
          ];
}

/** Which workflow starts which workflow of another repository, and what in turn starts that workflow here. */
function renderDownstream(inventory: Inventory, notes: Notes): string[] {
    const lines: string[] = [];
    const callers = (file: string): string[] =>
        inventory.workflows.filter((workflow) => callees(workflow).includes(file)).map((workflow) => workflow.file);

    for (const workflow of inventory.workflows) {
        const dispatches = workflow.jobs.flatMap((job) => job.dispatches);
        if (dispatches.length === 0) {
            continue;
        }

        const id = `Downstream_${nodeId(workflow.file)}`;
        const starts = workflow.triggers.filter((trigger) => trigger !== 'workflow_call' && trigger !== 'workflow_dispatch');

        const check = notes.requiredChecks[workflow.file];

        lines.push(
            `    ${id}["${[stem(workflow.file), starts.join(', '), ...(check === undefined ? [] : [`required: ${check}`])].map(labelText).join('<br>')}"]`,
        );
        for (const caller of callers(workflow.file)) {
            lines.push(`    Downstream_caller_${nodeId(caller)}["${labelText(stem(caller))}"] --> ${id}`);
        }
        for (const { repository, workflow: target } of dispatches) {
            lines.push(
                `    ${id} -.-> Downstream_${nodeId(repository)}_${nodeId(target)}[["${labelText(repository)}<br>${labelText(target)}"]]`,
            );
        }
    }

    return lines.length === 0 ? [] : fence([...new Set(lines)]);
}

/** One diagram per moment, so that scheduled pipelines stay apart from what a pull request starts. */
export function renderMoments(inventory: Inventory, notes: Notes): string[] {
    const startedBy = (...triggers: string[]): WorkflowEntry[] =>
        inventory.workflows.filter((workflow) => triggers.some((trigger) => workflow.triggers.includes(trigger)));
    const pullRequest = startedBy('pull_request', 'pull_request_target');
    const scheduled = inventory.workflows.filter((workflow) => workflow.schedules.length > 0);
    const dispatched = Object.keys(notes.dispatchedBy ?? {});
    const calling = inventory.workflows.filter(
        (workflow) => callees(workflow).length > 0 && !dispatched.includes(workflow.file),
    );

    return [
        '## What runs when',
        '',
        'One diagram per moment.',
        'A pull request never starts a scheduled pipeline: those run on their own schedule and call the test workflows themselves.',
        `${hasRequiredChecks(notes) ? '"required" names the status check that must pass, "on label"' : '"on label"'} marks a workflow that only runs when the pull request carries the opt-in label.`,
        '',
        ...renderEvent(notes, 'On a pull request', 'Pull request opened or updated', pullRequest),
        ...renderEvent(notes, 'In the merge queue', 'Pull request enters the merge queue', startedBy('merge_group')),
        ...renderEvent(notes, 'On a push', 'Push to a branch', startedBy('push')),
        ...renderEvent(notes, 'On a release', 'Release published', startedBy('release')),
        ...renderEvent(notes, 'After another workflow', 'Another workflow finished', startedBy('workflow_run')),
        ...renderDispatched(inventory, notes),
        ...renderCallTrees(
            inventory,
            'Scheduled pipelines',
            'Scheduled, not tied to any pull request.',
            scheduled.filter((workflow) => calling.includes(workflow)),
        ),
        ...renderCallTrees(
            inventory,
            'Other pipelines',
            'Workflows that call other workflows and start neither on a schedule nor on a pull request.',
            calling.filter((workflow) => !scheduled.includes(workflow) && !pullRequest.includes(workflow)),
        ),
        ...renderEvent(
            notes,
            'Other scheduled work',
            'Schedule',
            scheduled.filter((workflow) => !calling.includes(workflow)),
        ),
        ...renderEvent(
            notes,
            'On issues, comments and reviews',
            'Issue, comment or review',
            startedBy('issues', 'issue_comment', 'pull_request_review', 'pull_request_review_comment').filter(
                (workflow) => !pullRequest.includes(workflow),
            ),
        ),
    ];
}

function renderHistory(inventory: Inventory, notes: Notes): string[] {
    const classes = classifyHistory(inventory, notes);
    const table = (entries: RunHistory[]): string[] =>
        entries.length === 0
            ? ['None.', '']
            : [
                  '| Workflow | Runs | Last run |',
                  '|---|---|---|',
                  ...entries.map((entry) =>
                      entry.lastRun === null
                          ? `| \`${entry.file}\` | 0 | never |`
                          : `| \`${entry.file}\` | ${entry.runs} | ${entry.lastRun}, ${ageInDays(notes, entry.lastRun)} days ago (${entry.event}, ${entry.conclusion}) |`,
                  ),
                  '',
              ];

    return [
        '## Abandoned or stalled workflows',
        '',
        `A workflow counts as stalled when it has not run for more than ${notes.staleAfterDays} days.`,
        'Each entry needs a decision: revive it, or remove it.',
        '',
        '### Disabled in the repository settings, file still present',
        '',
        ...table(classes.disabled),
        '### Present, not run recently',
        '',
        'Workflows that another workflow calls are left out: their runs are counted under the caller.',
        '',
        ...table(classes.stalled),
        '### Registered in the repository, file not present, not run recently',
        '',
        'Leftovers of deleted workflows and of probes pushed on other branches.',
        '',
        ...table(classes.leftovers),
        '### Registered in the repository, file not present, still running',
        '',
        'A workflow runs from the file on the branch of the event: a pull request into another branch runs the workflows of that branch.',
        'Listed to rule them out, not as stalled.',
        '',
        ...table(classes.elsewhere),
    ];
}

/** What the pipeline needs from other repositories to pass, stated before the required checks. */
function renderDownstreamDependency(inventory: Inventory, notes: Notes): string[] {
    const diagram = renderDownstream(inventory, notes);
    if (diagram.length === 0) {
        return [];
    }

    const repositories = [
        ...new Set(
            inventory.workflows.flatMap((workflow) =>
                workflow.jobs.flatMap((job) => job.dispatches.map((dispatch) => dispatch.repository)),
            ),
        ),
    ];

    return [
        '## Depends on downstream',
        '',
        `This pipeline does not stand alone: it starts workflows in ${code(repositories)} and waits for their result.`,
        'A dotted arrow starts a workflow in another repository, a failure there fails the job here.',
        ...(hasRequiredChecks(notes)
            ? ['"required" names the status check the workflow feeds: there a downstream failure blocks the merge.']
            : []),
        'Each downstream repository has an inventory of its own.',
        '',
        ...diagram,
    ];
}

/** Who starts the pipeline and what it reaches, without naming a workflow. */
export function renderActors(inventory: Inventory, notes: Notes): string[] {
    const actors: [string, (workflow: WorkflowEntry) => boolean][] = [
        ['Pull request', (workflow) => workflow.triggers.some((trigger) => trigger.startsWith('pull_request'))],
        ['Merge queue', (workflow) => workflow.triggers.includes('merge_group')],
        ['Push to a branch', (workflow) => workflow.triggers.includes('push')],
        ['Schedule', (workflow) => workflow.schedules.length > 0],
        ['Issue or comment', (workflow) => workflow.triggers.some((trigger) => trigger.startsWith('issue'))],
        ['Release published', (workflow) => workflow.triggers.includes('release')],
    ];
    const lines = actors.flatMap(([actor, starts]) => {
        const started = inventory.workflows.filter(starts).length;

        return started === 0
            ? []
            : [
                  `    Actors_${nodeId(actor)}(["${labelText(actor)}"]) -- "${started} ${started === 1 ? 'workflow' : 'workflows'}" --> Actors_pipeline`,
              ];
    });
    const sources = Object.values(notes.dispatchedBy ?? {}).map((jobs) => new Set(jobs.map((job) => job.split(':')[0])));
    for (const upstream of new Set(sources.flatMap((names) => [...names]))) {
        const started = sources.filter((names) => names.has(upstream)).length;

        lines.push(
            `    Actors_from_${nodeId(upstream)}[["${labelText(upstream)}"]] -. "starts ${started} ${started === 1 ? 'workflow' : 'workflows'}" .-> Actors_pipeline`,
        );
    }
    if (lines.length === 0) {
        return [];
    }

    const repositories = new Set(
        inventory.workflows.flatMap((workflow) =>
            workflow.jobs.flatMap((job) => job.dispatches.map((dispatch) => dispatch.repository)),
        ),
    );
    const checks = Object.keys(notes.requiredChecks).length;

    lines.push(`    Actors_pipeline["CI pipeline<br>${inventory.workflows.length} workflows"]`);
    if (checks > 0) {
        lines.push(`    Actors_pipeline --> Actors_checks["${checks} required checks<br>decide the merge"]`);
    }
    for (const repository of repositories) {
        lines.push(
            `    Actors_pipeline -. "starts and waits" .-> Actors_${nodeId(repository)}[["${labelText(repository)}"]]`,
        );
    }

    return [
        '## Who starts what',
        '',
        'What starts the pipeline and what it reaches.',
        'A workflow that several events start is counted under each of them.',
        'The diagrams under "What runs when" name the workflows.',
        '',
        ...fence(lines),
    ];
}

/** The changes that do not run everything: jobs skipped on the output of an earlier job, and triggers limited to paths. */
export function renderShortcuts(inventory: Inventory, notes: Notes): string[] {
    const workflows = inventory.workflows.filter((workflow) => !workflow.compiled);
    const skippedOn = (job: JobEntry): string[] =>
        [...(job.condition ?? '').matchAll(/needs\.[\w-]+\.outputs\.(\w+)\s*!=\s*'true'/g)].map((match) => match[1]);
    const outputs = [...new Set(workflows.flatMap((workflow) => workflow.jobs.flatMap(skippedOn)))].sort();
    const lines: string[] = [];
    const box = (id: string, start: string, title: string, members: string[]): void => {
        if (members.length === 0) {
            return;
        }

        lines.push(
            `    Shortcuts_${id}(["${labelText(start)}"])`,
            `    subgraph Shortcuts_${id}_box["${labelText(title)}"]`,
            '        direction TB',
        );
        members.forEach((member, index) => lines.push(`        Shortcuts_${id}_${index}["${member}"]`));
        lines.push('    end', `    Shortcuts_${id} --> Shortcuts_${id}_box`);
    };

    for (const output of outputs) {
        box(
            nodeId(output),
            `A pull request that ${notes.shortcuts?.[output] ?? `sets ${output}`}`,
            'Skips jobs',
            workflows
                .map((workflow) => ({ workflow, skipped: workflow.jobs.filter((job) => skippedOn(job).includes(output)) }))
                .filter(({ skipped }) => skipped.length > 0)
                .map(
                    ({ workflow, skipped }) =>
                        `${labelText(stem(workflow.file))}<br>${skipped.length} of ${workflow.jobs.length} jobs`,
                ),
        );
    }

    const filtered = (pick: (filter: PathFilter) => string[]): string[] =>
        workflows
            .map((workflow) => ({ workflow, events: workflow.pathFilters.filter((filter) => pick(filter).length > 0) }))
            .filter(({ events }) => events.length > 0)
            .map(
                ({ workflow, events }) =>
                    `${labelText(stem(workflow.file))}<br>${labelText(events.map((filter) => filter.event).join(', '))}`,
            );

    box(
        'paths',
        'A change outside the paths a workflow watches',
        'Does not start',
        filtered((filter) => filter.paths),
    );
    box(
        'ignored',
        'A change only in the paths a workflow ignores',
        'Does not start',
        filtered((filter) => filter.ignored),
    );

    return lines.length === 0
        ? []
        : [
              '## Shortcuts',
              '',
              'Not every change runs everything.',
              'A job is skipped when an earlier job of its workflow finds that the change cannot affect it, and some workflows only start for a change in the paths they watch.',
              'The workflows page lists the paths, the jobs page says what each deciding job checks.',
              '',
              ...fence(lines),
          ];
}

/** A page of its own: the audit results are what a reader acts on, the rest is reference. */
export function renderAuditPage(notes: Notes): string {
    const findings = notes.findings ?? [];

    return [
        `# ${pageName(notes, 'Audit results')}`,
        '',
        `Generated by \`sw-ci-mapper\` from commit \`${notes.commit}\` on ${notes.date}.`,
        '',
        ...(notes.auditScope ? [notes.auditScope, ''] : []),
        ...(findings.length === 0
            ? ['The audit turned up nothing to act on.', '']
            : [
                  'What the audit of the pipeline turned up that someone should act on.',
                  'Each result says what was found, where, why it matters and what to do about it.',
                  '',
                  ...findings.flatMap(renderFinding),
              ]),
    ].join('\n');
}

function renderFinding({ title, detail, where, impact, action }: Finding): string[] {
    const facts = [
        where === undefined || where.length === 0 ? '' : `- Where: ${where.map((place) => `\`${place}\``).join(', ')}`,
        impact === undefined ? '' : `- Why it matters: ${impact}`,
        action === undefined ? '' : `- Suggested action: ${action}`,
    ].filter((line) => line !== '');

    return [
        `## ${title.replace(/\.$/, '')}`,
        '',
        detail,
        '',
        ...(facts.length === 0 ? [] : [...facts, '']),
    ];
}

function hasRequiredChecks(notes: Notes): boolean {
    return Object.keys(notes.requiredChecks).length > 0;
}

function renderRequiredChecks(notes: Notes): string[] {
    const checks = Object.entries(notes.requiredChecks);
    if (checks.length === 0) {
        return ['No status check is required on the branch: the checks run, none of them has to pass before a merge.'];
    }

    return ['| Check | Workflow |', '|---|---|', ...checks.map(([file, check]) => `| \`${check}\` | \`${file}\` |`)];
}

export function renderOverviewPage(inventory: Inventory, notes: Notes): string {
    const jobs = inventory.workflows.flatMap((workflow) => workflow.jobs);
    const scheduled = inventory.workflows.filter((workflow) => workflow.schedules.length > 0);
    const lines = [
        `# ${pageName(notes, 'Overview')}`,
        '',
        `Generated by \`sw-ci-mapper\` from commit \`${notes.commit}\` on ${notes.date}.`,
        '',
        ...(notes.headingTo === undefined ? [] : [`This branch is heading to the major ${notes.headingTo}.`, '']),
        '## At a glance',
        '',
        `- ${inventory.workflows.length} workflow files, ${jobs.length} jobs, ${inventory.actions.length} composite actions.`,
        `- ${jobs.filter((job) => job.calls !== null).length} jobs call a reusable workflow, ${jobs.filter((job) => job.scripts.length > 0).length} jobs run a repository script.`,
        `- ${inventory.workflows.filter((workflow) => workflow.compiled).length} workflows are compiled agentic workflows.`,
        `- ${inventory.workflows.filter((workflow) => workflow.schedules.length > 0).length} workflows run on a schedule.`,
        '',
        'Sub-pages:',
        '',
        '- Actions: every composite action of the repository with the jobs that use it, and every action from outside with its version and its users.',
        '- Jobs: every job with what it does, after an index of all jobs.',
        '- Workflows: every workflow by group, with its purpose, triggers, last run and jobs.',
        '',
        'What the audit turned up that someone should act on is on the audit results page of this target, under "CI pipeline audit".',
        '',
        ...renderActors(inventory, notes),
        ...renderDownstreamDependency(inventory, notes),
        '## Required checks',
        '',
        ...renderRequiredChecks(notes),
        '',
        ...renderMoments(inventory, notes),
        ...renderShortcuts(inventory, notes),
        '## Schedules',
        '',
        ...(scheduled.length === 0
            ? ['None: nothing in this repository runs on a schedule.']
            : [
                  '| Workflow | Cron (UTC) |',
                  '|---|---|',
                  ...scheduled.map((workflow) => `| \`${workflow.file}\` | ${code(workflow.schedules)} |`),
              ]),
        '',
    ];

    return [...lines, ...renderHistory(inventory, notes)].join('\n');
}

/** How the jobs of a workflow follow each other; a workflow with a single job has nothing to draw. */
export function renderJobGraph(workflow: WorkflowEntry): string[] {
    if (workflow.jobs.length < 2) {
        return [];
    }

    const prefix = nodeId(workflow.file);
    const node = (id: string): string => `${prefix}_${nodeId(id)}`;
    const ids = workflow.jobs.map((job) => job.id);
    const lines = [`    ${prefix}_event(["${labelText(workflow.triggers.join(', ') || 'no trigger')}"])`];

    for (const job of workflow.jobs) {
        const called = job.calls === null ? '' : `<br>calls ${labelText(job.calls.split('/').pop()?.split('@')[0] ?? '')}`;
        // A dotted arrow leads to a job that only runs under a condition.
        const arrow = job.condition === null ? '-->' : '-.->';
        const before = job.needs.filter((need) => ids.includes(need));

        lines.push(`    ${node(job.id)}["${labelText(job.id)}${called}"]`);
        lines.push(
            ...(before.length === 0 ? [`${prefix}_event`] : before.map(node)).map(
                (from) => `    ${from} ${arrow} ${node(job.id)}`,
            ),
        );
    }

    return fence(lines);
}

export function renderWorkflowsPage(inventory: Inventory, notes: Notes): string {
    const history = new Map(notes.history.map((entry) => [entry.file, entry]));
    const lastRun = (file: string): string => {
        const entry = history.get(file);
        if (entry === undefined) {
            return 'not registered';
        }
        if (entry.state !== 'active') {
            return 'disabled';
        }

        return entry.lastRun === null ? 'never run directly' : `${entry.lastRun} (${entry.event}, ${entry.conclusion})`;
    };
    const lines = [
        `# ${pageName(notes, 'Workflows')}`,
        '',
        `Generated by \`sw-ci-mapper\` from commit \`${notes.commit}\` on ${notes.date}.`,
        '',
        `${inventory.workflows.length} workflows, by group.`,
        '',
        'A workflow with several jobs has a diagram of how they follow each other.',
        'A dotted arrow leads to a job that only runs under a condition, which the jobs page states.',
        'A workflow that decides itself which of its jobs run has a diagram of that decision instead.',
        '',
    ];

    for (const group of [...notes.groups, UNGROUPED]) {
        const members = inventory.workflows.filter(
            (workflow) => (notes.workflows[workflow.file]?.group ?? UNGROUPED) === group,
        );
        if (members.length === 0) {
            continue;
        }

        lines.push(`## ${group}`, '');
        for (const workflow of members) {
            lines.push(`### ${workflow.name} (\`${workflow.file}\`)`, '');
            lines.push(notes.workflows[workflow.file]?.purpose ?? NOT_ESTABLISHED, '');
            lines.push(`- Triggers: ${workflow.triggers.join(', ') || 'none'}`);
            if (workflow.schedules.length > 0) {
                lines.push(`- Schedule: ${code(workflow.schedules)}`);
            }
            if (workflow.pushBranches.length > 0) {
                lines.push(`- Push branches: ${code(workflow.pushBranches)}`);
            }
            if (workflow.file in notes.requiredChecks) {
                lines.push(`- Required check: \`${notes.requiredChecks[workflow.file]}\``);
            }
            for (const filter of workflow.pathFilters) {
                if (filter.paths.length > 0) {
                    lines.push(`- On ${filter.event}, only for a change in: ${code(filter.paths)}`);
                }
                if (filter.ignored.length > 0) {
                    lines.push(`- On ${filter.event}, not for a change only in: ${code(filter.ignored)}`);
                }
            }
            lines.push(`- Last run: ${lastRun(workflow.file)}`);
            lines.push(`- Jobs: ${code(workflow.jobs.map((job) => job.id))}`, '');

            const flow = notes.workflowFlows?.[workflow.file];
            lines.push(...(flow === undefined ? renderJobGraph(workflow) : flowDiagram(flow)));
        }
    }

    return lines.join('\n');
}

export function renderJobsPage(inventory: Inventory, notes: Notes): string {
    const jobCount = inventory.workflows.reduce((count, workflow) => count + workflow.jobs.length, 0);
    const workflowsByJob = new Map<string, string[]>();
    for (const workflow of inventory.workflows) {
        for (const job of workflow.jobs) {
            workflowsByJob.set(job.id, [...(workflowsByJob.get(job.id) ?? []), workflow.file]);
        }
    }

    const lines = [
        `# ${pageName(notes, 'Jobs')}`,
        '',
        `Generated by \`sw-ci-mapper\` from commit \`${notes.commit}\` on ${notes.date}.`,
        '',
        `${jobCount} jobs in ${inventory.workflows.length} workflows.`,
        '',
        '## Index',
        '',
        'The descriptions are in the next section, under each workflow.',
        '',
        '| Job | Workflow |',
        '|---|---|',
        ...[...workflowsByJob.entries()]
            .sort(([left], [right]) => left.localeCompare(right))
            .map(([id, files]) => `| \`${id}\` | ${files.map((file) => `\`${file}\``).join('<br>')} |`),
        '',
    ];

    const withFlow = Object.keys(notes.flows ?? {}).sort();
    if (withFlow.length > 0) {
        lines.push(
            '## Jobs that take a decision',
            '',
            'These jobs decide something themselves, and their entry below carries a diagram of that decision.',
            'A job that runs a tool and fails on its findings has none.',
            '',
            ...withFlow.map((key) => `- \`${key.split('#')[1]}\` in \`${key.split('#')[0]}\``),
            '',
        );
    }
    lines.push('## Jobs by workflow', '');

    for (const workflow of inventory.workflows) {
        lines.push(`### ${workflow.name} (\`${workflow.file}\`)`, '');
        for (const job of workflow.jobs) {
            lines.push(`#### ${job.name === job.id ? job.id : `${job.name} (${job.id})`}`, '');
            lines.push(describeJob(notes, workflow, job), '');

            const facts = [
                job.runsOn === '' ? '' : `- Runs on: ${job.runsOn}`,
                job.needs.length === 0 ? '' : `- Needs: ${code(job.needs)}`,
                job.condition === null ? '' : `- Runs only if: ${describeCondition(job.condition)}`,
                job.calls === null ? '' : `- Calls: \`${job.calls}\``,
                job.dispatches.length === 0
                    ? ''
                    : `- Starts downstream: ${job.dispatches.map(({ repository, workflow }) => `\`${workflow}\` in \`${repository}\``).join(', ')}`,
                job.scripts.length === 0 ? '' : `- Scripts: ${code(job.scripts)}`,
                job.packages.length === 0 ? '' : `- Packages: ${code(job.packages)}`,
                job.actions.length === 0 ? '' : `- Actions: ${code(job.actions.map(nameOf))}`,
            ].filter((fact) => fact !== '');
            if (facts.length > 0) {
                lines.push(...facts, '');
            }

            const flow = notes.flows?.[`${workflow.file}#${job.id}`];
            if (flow !== undefined) {
                lines.push(...flowDiagram(flow), '');
            }
        }
    }

    return lines.join('\n');
}

type ActionUse = { ref: string; user: string };

/** Splits a reference into the action and its ref: `owner/action@ref`, or `docker://image:tag` for a container image. */
function splitReference(reference: string): [string, string] {
    const at = reference.indexOf('@');
    if (at !== -1) {
        return [reference.slice(0, at), reference.slice(at + 1)];
    }
    const tag = reference.lastIndexOf(':');
    if (!reference.startsWith('docker://')) {
        return [reference, ''];
    }

    // A colon before the last slash belongs to the scheme or to a registry port, an image without tag runs `latest`.
    return tag > reference.lastIndexOf('/') ? [reference.slice(0, tag), reference.slice(tag + 1)] : [reference, 'latest'];
}

const nameOf = (reference: string): string => splitReference(reference)[0];

/** Who uses which action, keyed by the action without its ref. */
function collectActionUses(inventory: Inventory): Map<string, ActionUse[]> {
    const uses = new Map<string, ActionUse[]>();
    const add = (reference: string, user: string): void => {
        const [name, ref] = splitReference(reference);

        uses.set(name, [...(uses.get(name) ?? []), { ref, user }]);
    };

    for (const workflow of inventory.workflows) {
        for (const job of workflow.jobs) {
            for (const action of job.actions) {
                add(action, `${workflow.file}#${job.id}`);
            }
            // A reusable workflow of another repository is code from outside as well.
            if (job.calls !== null && !job.calls.startsWith('./')) {
                add(job.calls, `${workflow.file}#${job.id}`);
            }
        }
    }
    for (const action of inventory.actions) {
        for (const nested of action.actions) {
            add(nested, action.path);
        }
    }

    return uses;
}

/** The organisation whose own actions are listed apart from those of third parties. */
const OWNER = 'shopware';

const count = (number: number, noun: string): string => `${number} ${noun}${number === 1 ? '' : 's'}`;

/** A comment that names a branch says nothing about the pinned commit, so only a version number counts. */
const versionLabel = (comment: string | undefined): string | undefined =>
    comment !== undefined && /^v?\d/.test(comment) ? comment : undefined;

const isCommitHash = (ref: string): boolean => /^[0-9a-f]{40}$/.test(ref);

/** The digest a container image is pinned to. */
const isDigest = (ref: string): boolean => /^sha256:[0-9a-f]{64}$/.test(ref);

const isPinned = (ref: string): boolean => isCommitHash(ref) || isDigest(ref);

const flowDiagram = (flow: string[]): string[] =>
    fence(
        flow.map((line) => `    ${line}`),
        'TD',
    );

export function renderActionsPage(inventory: Inventory, notes: Notes): string {
    const uses = collectActionUses(inventory);
    const external = [...uses.entries()]
        .filter(([name]) => !name.startsWith('./'))
        .sort(([left], [right]) => left.localeCompare(right));
    const refsOf = (entries: ActionUse[]): string[] => [...new Set(entries.map((entry) => entry.ref))].sort();
    const usersOf = (entries: ActionUse[]): string[] => [...new Set(entries.map((entry) => entry.user))].sort();
    // A job also uses an action of the repository from a checkout in a subdirectory, or by its outside address.
    const repository = notes.title.split(',')[0];
    const ownUses = (path: string): ActionUse[] =>
        [...uses.entries()]
            .filter(
                ([name]) => name === `${repository}/${path}` || (name.startsWith('./') && `/${name}`.endsWith(`/${path}`)),
            )
            .flatMap(([, entries]) => entries);
    const label = (name: string, ref: string): string =>
        isCommitHash(ref)
            ? (versionLabel(inventory.versions?.[`${name}@${ref}`]) ?? ref.slice(0, 7))
            : ref.slice(0, isDigest(ref) ? 'sha256:'.length + 7 : undefined);
    /** The versions of an action with the number of places each is used at, the most used first. */
    const versionsOf = (name: string, entries: ActionUse[]): { version: string; places: number; pinned: boolean }[] =>
        refsOf(entries)
            .map((ref) => ({
                version: label(name, ref),
                places: entries.filter((entry) => entry.ref === ref).length,
                pinned: isPinned(ref),
            }))
            .sort((left, right) => right.places - left.places || left.version.localeCompare(right.version));
    const describeUsers = (entries: ActionUse[]): string => {
        const users = usersOf(entries);
        const jobs = users.filter((user) => user.includes('#'));
        const workflows = new Set(jobs.map((job) => job.split('#')[0])).size;
        const actions = users.length - jobs.length;

        return users.length <= 3
            ? users.map((user) => `\`${user}\``).join('<br>')
            : [
                  jobs.length === 0 ? '' : `${count(jobs.length, 'job')} in ${count(workflows, 'workflow')}`,
                  actions === 0 ? '' : count(actions, 'composite action'),
              ]
                  .filter((part) => part !== '')
                  .join(', ');
    };
    const table = (rows: [string, ActionUse[]][]): string[] => [
        '| Action | What it does | Version | Used by |',
        '| --- | --- | --- | --- |',
        ...rows.map(([name, entries]) => {
            const versions = versionsOf(name, entries);
            const cell = versions
                .map(
                    ({ version, places, pinned }) =>
                        `\`${version}\`${pinned ? '' : ', not pinned'}${versions.length > 1 ? ` (${places})` : ''}`,
                )
                .join('<br>');

            return `| \`${name}\` | ${notes.externalActions?.[name] ?? NOT_ESTABLISHED} | ${cell} | ${describeUsers(entries)} |`;
        }),
        '',
    ];
    const own = external.filter(([name]) => name.startsWith(`${OWNER}/`));
    const foreign = external.filter(([name]) => !name.startsWith(`${OWNER}/`));
    const mutable = external.filter(([, entries]) => refsOf(entries).some((ref) => !isPinned(ref)));
    const split = external.filter(([, entries]) => refsOf(entries).length > 1);
    const lines = [
        `# ${pageName(notes, 'Actions')}`,
        '',
        `Generated by \`sw-ci-mapper\` from commit \`${notes.commit}\` on ${notes.date}.`,
        '',
        `${inventory.actions.length} composite actions in the repository, ${external.length} actions and reusable workflows from outside.`,
        '',
        '## Composite actions of the repository',
        '',
    ];

    for (const action of inventory.actions) {
        const users = usersOf(ownUses(action.path));
        const flow = notes.actionFlows?.[action.path];

        lines.push(`### ${action.name} (\`${action.path}\`)`, '');
        lines.push(action.description.replaceAll('\n', ' ') || NOT_ESTABLISHED, '');
        lines.push(`- Used by: ${users.length === 0 ? 'nothing in this checkout' : code(users)}`);
        if (action.actions.length > 0) {
            lines.push(`- Uses: ${code(action.actions.map(nameOf))}`);
        }
        if (action.scripts.length > 0) {
            lines.push(`- Scripts: ${code(action.scripts)}`);
        }
        if (action.packages.length > 0) {
            lines.push(`- Packages: ${code(action.packages)}`);
        }
        lines.push('');
        if (flow !== undefined) {
            lines.push(...flowDiagram(flow));
        }
    }

    lines.push(
        '## Actions from outside',
        '',
        'What each one does, the version it is used at and who uses it.',
        'A version in brackets counts the places it is used at.',
        '',
        `### From ${OWNER}`,
        '',
        ...(own.length === 0 ? ['None.', ''] : table(own)),
        '### From third parties',
        '',
        ...(foreign.length === 0 ? ['None.', ''] : table(foreign)),
        '### Not pinned to a commit',
        '',
        'A branch or tag can move, so the code that runs can change without any change in this repository.',
        '',
        ...(mutable.length === 0
            ? ['None.']
            : mutable.map(([name, entries]) => `- \`${name}\` at ${code(refsOf(entries).filter((ref) => !isPinned(ref)))}`)),
        '',
        '### Used at several versions',
        '',
        ...(split.length === 0
            ? ['None.']
            : split.map(
                  ([name, entries]) =>
                      `- \`${name}\`: ${versionsOf(name, entries)
                          .map(({ version, places }) => `\`${version}\` in ${count(places, 'place')}`)
                          .join(', ')}`,
              )),
        '',
    );

    return lines.join('\n');
}

export type ConfluenceImage = { id: string; width: number };

const CONTENT_WIDTH = 760;

/** Also escapes what a JSON string would have to: the body is sent inside one. */
const escapeHtml = (text: string): string =>
    text
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll('\\', '&#92;')
        .replaceAll('\n', '&#10;')
        .replaceAll('\r', '&#13;')
        .replaceAll('\t', '&#9;');

/** Inline Markdown of the pages: code spans, bold, and the line break a table cell uses. */
function inlineHtml(text: string): string {
    // Code spans are set aside first, bold text may contain one.
    const codes: string[] = [];
    const prose = text.replace(/`([^`]*)`/g, (_, span: string) => `\u0000${codes.push(span) - 1}\u0000`);

    return (
        escapeHtml(prose)
            .replaceAll('&lt;br&gt;', '<br>')
            .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
            // eslint-disable-next-line no-control-regex
            .replace(/\u0000(\d+)\u0000/g, (_, index: string) => `<code>${escapeHtml(codes[Number(index)])}</code>`)
    );
}

/** The cells of a table row, a pipe inside a code span does not end a cell. */
function tableCells(row: string): string[] {
    const cells: string[] = [];
    let cell = '';
    let inCode = false;

    for (const character of row.trim().replace(/^\|/, '').replace(/\|$/, '')) {
        if (character === '`') {
            inCode = !inCode;
        }
        if (character === '|' && !inCode) {
            cells.push(cell.trim());
            cell = '';
        } else {
            cell += character;
        }
    }

    return [...cells, cell.trim()];
}

const tableRow = (row: string, tag: string): string =>
    `<tr>${tableCells(row)
        .map((cell) => `<${tag}>${inlineHtml(cell)}</${tag}>`)
        .join('')}</tr>`;

function diagramHtml(source: string, image: ConfluenceImage, collection: string, number: number): string {
    const width = Math.min(image.width, CONTENT_WIDTH);

    return [
        `<figure data-type='media-single' data-layout='center' data-width='${width}' data-width-type='pixel'>`,
        `<div data-type='media' data-media-type='file' data-id='${image.id}' data-collection='${collection}' data-alt='Diagram ${number}'></div>`,
        '</figure>',
        `<details><summary>Diagram source (Mermaid)</summary><pre><code class='language-mermaid'>${escapeHtml(source)}</code></pre></details>`,
    ].join('');
}

/** Names a page of a target titled `<owner>/<repository>, <branch>`, such as `Jobs (shopware/trunk)`. */
function pageName(notes: Notes, kind: string): string {
    const [repository, branch = ''] = notes.title.split(',').map((part) => part.trim());
    const target = [repository.split('/').pop(), branch].filter(Boolean).join('/');

    return `${kind} (${target})`;
}

/** The title of a page, Confluence shows it itself, so the body leaves it out. */
export function pageTitle(page: string): string {
    return /^# (.+)$/m.exec(page)?.[1] ?? '';
}

/**
 * A rendered page in the HTML Confluence accepts, each diagram as its uploaded image with the source folded underneath.
 * Covers the Markdown the pages use and nothing more: headings, paragraphs, flat lists, tables and diagrams.
 * One block per line.
 */
export function renderConfluencePage(page: string, images: ConfluenceImage[], collection: string): string {
    const diagrams = extractDiagrams(page).length;
    if (images.length !== diagrams) {
        throw new Error(`The page has ${diagrams} diagrams, got ${images.length} images.`);
    }

    const lines = page.split('\n');
    const html: string[] = [];
    let diagram = 0;
    let index = 0;
    const take = (matches: (line: string) => boolean): string[] => {
        const start = index;
        while (index < lines.length && matches(lines[index])) {
            index++;
        }

        return lines.slice(start, index);
    };

    while (index < lines.length) {
        const line = lines[index];
        const heading = /^(#{1,6}) (.+)$/.exec(line);

        if (line.trim() === '' || line.startsWith('# ')) {
            index++;
        } else if (heading !== null) {
            html.push(`<h${heading[1].length - 1}>${inlineHtml(heading[2])}</h${heading[1].length - 1}>`);
            index++;
        } else if (line === '```mermaid') {
            index++;
            const source = take((candidate) => candidate !== '```').join('\n');
            index++;
            html.push(diagramHtml(source, images[diagram], collection, diagram + 1));
            diagram++;
        } else if (line.startsWith('|')) {
            const [head, , ...body] = take((candidate) => candidate.startsWith('|'));
            html.push(
                `<table><thead>${tableRow(head, 'th')}</thead><tbody>${body.map((row) => tableRow(row, 'td')).join('')}</tbody></table>`,
            );
        } else if (line.startsWith('- ')) {
            const items = take((candidate) => candidate.startsWith('- '));
            html.push(`<ul>${items.map((item) => `<li>${inlineHtml(item.slice(2))}</li>`).join('')}</ul>`);
        } else {
            html.push(`<p>${inlineHtml(line)}</p>`);
            index++;
        }
    }

    return html.join('\n');
}

export type ConfluencePart = { html: string; after: string | null };

/**
 * A page body in parts no longer than the limit where the blocks allow it, a large page does not fit one request.
 * The first part is the body to start with, each later one is inserted after the block its `after` names.
 */
export function splitConfluencePage(html: string, limit: number): ConfluencePart[] {
    const parts: string[][] = [[]];
    let size = 0;

    for (const block of html.split('\n')) {
        // A diagram is two blocks on one line, nothing can be inserted after it by one id.
        const anchorable = /^<(p|ul|h\d|table)>/.test(parts.at(-1)?.at(-1) ?? '');
        if (size + block.length > limit && anchorable) {
            parts.push([]);
            size = 0;
        }
        parts.at(-1)?.push(block);
        size += block.length;
    }

    const anchor = (index: number): string => `c1a0${String(index).padStart(8, '0')}`;

    return parts.map((blocks, index) => {
        const last = index < parts.length - 1 ? blocks.length - 1 : -1;

        return {
            html: blocks
                .map((block, position) =>
                    position === last ? block.replace(/^<(\w+)>/, `<$1 data-local-id='${anchor(index)}'>`) : block,
                )
                .join(''),
            after: index === 0 ? null : anchor(index - 1),
        };
    });
}
