# Writing the notes

The notes carry what the workflow files cannot tell, as JSON in the shape of the `Notes` type in `.github/bin/js/ci-inventory-pages.ts`.

## Workflows and jobs

Read the workflow file and the scripts it references, then write one or two sentences on what it is for.
Say what it gates when you can show it: a required check, the merge queue, the nightly, a release.
Every job gets its own description under `jobs`, keyed `file#job id`.
Use `sharedJobs` only for a job id that means the same in every workflow.
Give a job its own diagram under `flows` when it takes a decision itself: which label to set, which status to report, who to notify.
Write it from the decision function of its script, one node per condition and one per outcome, and leave the API calls out.
When the job only calls a function of an npm package, read the built package under `.github/bin/js/node_modules`: the decision is there, not in the workflow.
The snapshot lists the package in `packages` of the job.
A package update changes such a job without any workflow file changing, so re-read these jobs in every review.
Write the lines of a Mermaid flowchart, read top to bottom, with a decision as `id{"question"}` and a `yes` or `no` on each edge leaving it.
Add no colours, classes or layout hints: the script styles every diagram the same way.
Show a decision as a diagram only, not as a table of steps: a reader goes from the description of the job straight to the picture.
A job that runs a tool and fails on its findings gets none: PHPStan, a linter and a test run decide nothing, the tool does.
Leave an entry out when the files do not tell, the page then says "Purpose not established".
Do not guess from the name.
Put each workflow in one of the `groups`, they are the sections of the overview.

## What the files do not show

- `headingTo`: for trunk, the major it is heading to, see [BRANCHES.md](BRANCHES.md).
- `requiredChecks`: the required status checks, from the branch protection of the target branch.
- `labelOptIn`: the workflows that only run when a pull request carries an opt-in label.
- `history`: every workflow registered in the repository with its state, run count and last run, from `gh api repos/<owner>/<repo>/actions/workflows` and the latest run of each.
  Include the ones whose file is not in the checkout.
  A workflow file that exists is not a workflow that runs, and this is how missing automation on a mirror shows up.
- `dispatchedBy`: for a downstream target, the jobs of the other repository that start a workflow here, keyed by workflow file, each as `<owner>/<repository>: <file>#<job id>`.
  Take them from the snapshot of that repository: every job with `dispatches` names the repository and the workflow it starts, by file or by the `name` of the workflow.
  The overview then shows that repository as a starter of the pipeline and draws what it starts.
  Without it a downstream pipeline reads as if only its own pull requests started it.
- `externalActions`: what each action from outside does, in one sentence, keyed by the action without its version.
  Read the `description` of its `action.yml` instead of guessing from the name, and say what it is used for here when that is narrower.
  An action whose file cannot be found is a finding: the job that uses it fails.
- `workflowFlows`: a decision diagram for a workflow that decides itself which of its jobs run, keyed by workflow file, written like the `flows` of a job.
  The script already draws how the jobs of a workflow follow each other, with a dotted arrow to a job that only runs under a condition.
  Write a flow only when the conditions say more than that order: read the `if` of each job and say in plain words when it runs and when it is skipped.
- `actionFlows`: a decision diagram for a composite action of the repository that holds logic of its own, keyed by its path, written like the `flows` of a job.
  An action that only wraps a tool gets none.
- `shortcuts`: for each job output that lets a workflow skip jobs, the words that complete "A pull request that ...", keyed by the output name, such as `docs_only`.
  Without it the diagram reads "sets `<output>`": read the job that sets the output and say what kind of change it stands for.
- `staleAfterDays`: 90 unless the user names another threshold.
- `findings`: the audit results, what the mapping turned up that someone should act on.
  The purpose of the inventory is to dig out and highlight, not only to list: a job that only logs, a workflow nobody runs, an action used at several versions.
  They get a page of their own, so write each one out for a reader who has not seen the pipeline:
  - `title`: the result in one line, without a closing period, it becomes a heading.
  - `detail`: what you found, with the figures and names that prove it: the schedule, the hardcoded value, the run count, the date of the last run.
    A count needs its unit, and the largest case its numbers: "3 different pins: v7.1.0 in 24 places, v7.0.0 in 12 and v6.4.0 in 1", not "used at 3".
  - `where`: the workflow files, or `<file>#<job>` for jobs, the result is about.
    Leave it out when the detail already names them all.
  - `impact`: why it matters, as the consequence someone can observe today, not a general risk.
  - `action`: what to do about it.
    When it needs a decision first, name the decision and both outcomes.
  State only what you verified in the files or the run history.
