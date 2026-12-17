# GitHub Agentic Workflows (`gh aw`)

This directory holds the **shared assets** for our [`gh aw`](https://github.com/githubnext/gh-aw)
workflows — policy fragments, the SHA-pinned actions lock, and the run-log archive. The
workflow **sources** live one level up at `.github/workflows/<name>.md` and are compiled
to `.lock.yml` siblings (committed, never hand-edited).

For the bigger picture (interactive Agent Skills, unattended twins, the dedup pattern,
the checklist for adding a new skill), see
[`coding-guidelines/core/agent-skills.md`](../../coding-guidelines/core/agent-skills.md).

## Layout

```
.github/
├── workflows/
│   ├── sw-bugfixer.md       # gh aw SOURCE (edit this)
│   ├── sw-bugfixer.lock.yml # compiled — `gh aw compile` regenerates it
│   ├── sw-triage.md         # gh aw SOURCE (edit this)
│   ├── sw-triage.lock.yml   # compiled — `gh aw compile` regenerates it
│   ├── sw-nightly.md        # gh aw SOURCE (edit this)
│   ├── sw-nightly.lock.yml  # compiled — `gh aw compile` regenerates it
│   ├── sw-review.md         # gh aw SOURCE (edit this)
│   ├── sw-review.lock.yml   # compiled — `gh aw compile` regenerates it
│   ├── sw-docs-impact.md    # gh aw SOURCE (edit this)
│   ├── sw-docs-impact.lock.yml # compiled — `gh aw compile` regenerates it
│   ├── sw-docs-impact-dispatch.yml # plain workflow: one sw-docs-impact run per merged PR of a trunk push
│   └── sw-command-dispatch.yml # plain workflow: starts the workflow of a `/sw-...` comment command
└── aw/
    ├── README.md            # this file
    ├── sw-bugfixer-policy.md   # gh-aw-mode policy, runtime-imported by the workflow
    ├── sw-triage-policy.md     # gh-aw-mode policy, runtime-imported by the workflow
    ├── sw-nightly-policy.md    # gh-aw-mode policy, runtime-imported by the workflow
    ├── sw-review-policy.md     # gh-aw-mode policy, runtime-imported by the workflow
    ├── sw-docs-impact-policy.md # gh-aw-mode policy, runtime-imported by the workflow
    ├── shared/
    │   ├── sw-bugfixer-policy.md # shared rubric, runtime-imported by the gh-aw fragment
    │   ├── sw-triage-policy.md   # AND referenced by the interactive skill (single source)
    │   ├── sw-nightly-policy.md  # shared nightly-triage rubric (both surfaces)
    │   └── sw-review-policy.md   # shared review rubric (both surfaces)
    ├── actions-lock.json    # SHA pins for every action gh aw injects
    └── logs/                # gh aw run snapshots (gitignored — personal scratch)
```

## Current workflows

| Workflow | Trigger | Engine | Output |
|---|---|---|---|
| `sw-bugfixer` | `qi/sw-bugfixer` issue label, `workflow_dispatch`, `/sw-bugfixer ...` in a PR comment or inline review comment (through `sw-command-dispatch.yml`) | `claude` / Opus tier | draft PR via `create-pull-request`, PR branch update via `push-to-pull-request-branch`, comment/no-op |
| `sw-triage` | `workflow_dispatch` (input: `issue_number`), `/sw-triage` issue comment (through `sw-command-dispatch.yml`), `qi/sw-triage` issue label | `claude` / Sonnet tier | `triage-output.json` via `upload-artifact` |
| `sw-nightly` | `workflow_dispatch` (input: `issue_number`), `/sw-nightly` issue comment (through `sw-command-dispatch.yml`), `qi/sw-nightly` issue label | `claude` / Sonnet tier | `nightly-triage-output.json` via `upload-artifact` |
| `sw-review` | `qi/sw-review` label on same-repository PRs, `/sw-review` conversation comment on any PR by an author with write access (through `sw-command-dispatch.yml`; the only trigger that works for fork PRs), `workflow_dispatch` (input: `pr_number`) | `claude` / Sonnet tier (security & architecture personas → Opus tier) | inline findings via `create-pull-request-review-comment` + summary via `submit-pull-request-review` |
| `sw-docs-impact` | `workflow_dispatch` (inputs: `pr_number`, `dry_run` — on by default, writes the comment to the run summary instead of posting it). On a push to `trunk`, the plain workflow `sw-docs-impact-dispatch.yml` starts one run per merged pull request in the push (paths-ignore skips test/tooling/config-only pushes; commits typed `test`, `ci`, `chore`, `docs` or `refactor` are skipped; at most 20 per push), with `dry_run` on until the repository variable `SW_DOCS_IMPACT_POST` is `true` | `claude` / Sonnet tier | one neutral "docs candidate" comment and a `docs-candidate/end-user` or `docs-candidate/developer` label per audience on the merged PR, without mentions, via the `docs-candidate` safe-output job (`.github/bin/js/docs-impact.ts`); the agent checks a `shopware/docs` checkout and, through an octo-sts read token, a `shopware/enduser-docs` checkout to decide add, adjust or remove |

The concrete model version for each workflow lives in its own `engine.model` frontmatter (`.github/workflows/<name>.md`) — the single source of truth. This table and the notes below intentionally name tiers, not versioned IDs, so they don't drift when a model is bumped.

The triage agent job is read-only — it cannot label, comment, or close. Command-trigger activation may add status/reaction feedback, and the validated artifact is consumed by the downstream processor that posts the triage result.

The `/sw-triage`, `/sw-nightly`, `/sw-review` and `/sw-bugfixer` comment commands are not gh aw `slash_command` triggers.
gh aw compiles a slash command to an `issue_comment` listener for created and edited comments in every workflow,
so each comment and each bot comment edit in the repository left one skipped run per workflow, plus one per result processor.
The plain workflow `sw-command-dispatch.yml` is the only listener instead.
It runs for new comments only, skips unless the comment starts with a command, checks that the author has write access (`.github/bin/js/sw-command-dispatch.ts`),
starts the workflow with the issue or pull request number and reacts to the comment with 👀.
The run is started with the Actions token, which is why these workflows list `github-actions[bot]` under `on.bots`; gh aw validates the actor of a dispatched run as well.
A command in an edited comment no longer starts a run, and the gh aw status comment is only posted for the label trigger.
`/sw-bugfixer` carries a request, the text after the command.
The dispatcher passes that text as `instruction`, after it has checked that the author has write access, so the agent does not have to find the request among the comments of the pull request.
It also passes the link of the comment as `comment_url`, which only tells the agent where the request was made, and `aw_context` with the pull request number, as for `/sw-review`.
A manual `improve-pr` dispatch needs the same `aw_context`, `{"item_type":"pull_request","item_number":<pr_number>}`, and fails before the agent starts without it.
The command is accepted in pull request comments and inline review comments, no longer in the pull request description, which would need a listener for every pull request edit.
An inline review comment on a fork pull request is skipped, because that event runs with a read-only token.

The Bugfixer agent also runs without direct write credentials. Branch creation, commits, pull request creation, pull request branch updates, and comments are mediated through gh aw safe outputs. Public comments and PR bodies intentionally omit token and cost analytics; use the Actions step summary, `gh aw audit`, or `gh aw logs` for usage data.

The Review agent is read-only and never approves. A workflow step first runs `.agents/skills/sw-review/scripts/classify.ts` on the diff, from a trusted commit rather than the PR head (deterministic: path classes, impact signals, and the topic guides under `.agents/skills/sw-review/guides/` that apply; never the PR text), then orchestrates one **inline sub-agent per persona** (`security`, `architecture`, `code-style`, `ux`, `maintainer`; the `## agent:` blocks in `sw-review.md`; `security` and `architecture` escalate to the Opus tier), hands each worker its slice and guides, merges the per-persona findings, and publishes `blocking`/`major` findings as inline PR review comments; `minor`/`nit` findings ride as a compact list in the single summary review (`COMMENT` or `REQUEST_CHANGES`), so the diff only carries the important ones. Findings that rest on a guide rule carry `<!-- sw-review:rule=ID -->` in the comment body. The rubric, personas and guides are shared with the interactive `sw-review` skill via `.github/aw/shared/sw-review-policy.md` and `.agents/skills/sw-review/{personas,guides,references}/`; the routing is covered by `tests/routing/routing.test.ts` and `scripts/classify.test.ts` (`node --test`), which the `Agentic Workflow Consistency` workflow runs on every change to the skill.

A `workflow_dispatch` run of `sw-review` with a `pr_number` reviews that pull request and publishes to it: both review outputs set `target` to the number, because a dispatched run has no triggering pull request. Such a run also needs `aw_context` set to `{"item_type":"pull_request","item_number":<pr_number>}`, which `sw-command-dispatch.yml` passes for a `/sw-review` comment: gh aw only replaces the agent config of the pull request head (`.claude`, `.agents`, `.github`, `AGENTS.md`, `CLAUDE.md`) with the one of the base branch when it knows the pull request, and the run fails before the agent starts without it. Without a `pr_number` the run stays on the dispatched branch and exercises the engine and the personas but ends with a failed `safe_outputs` job; use that to test the toolchain or a model bump, the `agent` job is the signal. Persona dispatch was verified end-to-end via the registration trick (see below): all five personas run as `Task` sub-agents, `security`/`architecture` on Opus, and workers cannot publish — their `tools:` frontmatter withholds the safe-output tools, so the orchestrator's single `submit-pull-request-review` is the only publish path.

**Reviewing a fork PR:** the `pull_request` event of a fork carries no repository secrets, so the `qi/sw-review` label is restricted to same-repository PRs (it is skipped on forks instead of failing on the missing API key). To review an external contribution, someone with write access comments `/sw-review` on the PR; `sw-command-dispatch.yml` checks the author and starts the review in the base repository, where the secrets are available.

gh aw generates an `agentics-maintenance.yml` workflow only when a workflow opts in (an `expires` on `create-issue`/`create-discussion`/`create-pull-request`, or an explicit `safe-outputs.noop`). None of ours do, so since the bump to v0.89.21 there is no such file; `gh aw compile` removes a stale one. Do not add it by hand.

## Editing a workflow

1. Edit the markdown source at `.github/workflows/<name>.md`.
2. If the policy changes, edit the corresponding fragment in `.github/aw/<name>-policy.md` or the shared rubric at `.github/aw/shared/<name>-policy.md`. The shared file is runtime-imported by both the interactive skill and the gh-aw fragment — single source of the rubric.
3. Compile:
   ```bash
   gh aw compile
   ```
   This regenerates the `.lock.yml`. It may also touch `.gitattributes` and `.github/dependabot.yml` (one-time reformat — re-runs are stable). Commit the compiled files together with the source. Two warnings are expected and harmless: "no concurrency.job-discriminator" (only matters for fan-out dispatches with different inputs) and "slash_command entries not using centralized routing" (we route per workflow on purpose).

## Pinning

- **`gh aw` itself** — install via `gh extension install github/gh-aw --pin v0.89.21`. gh aw ships frequent releases — verify against `gh release list --repo github/gh-aw` before bumping, and re-run `gh aw compile` to refresh the lock-file. The same version is pinned in `.github/workflows/agentic-workflow-consistency.yml` (the `setup-cli` action); bump both together, or the consistency check fails on every PR.
- **Engine model** — each workflow pins its model in its own `engine.model` frontmatter (the single source of truth; edit it there when bumping a model). `sw-triage` uses the repo-default Sonnet tier; `sw-bugfixer` escalates to the Opus tier because PR improvement runs need more capable code-fixing behavior. New workflows in this repo should use Sonnet unless there is a concrete reason to diverge.
- **Actions** — gh aw action references, container pins, and dependency ignore rules are managed by `gh aw compile` through the generated lock files, `actions-lock.json`, and `.github/dependabot.yml`. Do not hand-edit generated pins.

## Secrets

The repo's `ANTHROPIC_API_KEY` secret is empty. The real key lives in `QUALITY_INITIATIVE_ANTHROPIC_API_KEY`. The workflow remaps it via `engine.env`:

```yaml
engine:
  id: claude
  env:
    ANTHROPIC_API_KEY: ${{ secrets.QUALITY_INITIATIVE_ANTHROPIC_API_KEY }}
```

That keeps the engine code path unchanged while sourcing from the correct secret.

## Running and inspecting

```bash
# Dispatch a workflow (workflow must be registered — see below)
gh aw run sw-triage -f issue_number=17018
gh aw run sw-bugfixer -f mode=fix-bug -f issue_number=17018

# Audit a run (token usage + cost)
gh aw audit <run-id>

# Tail the most recent run
gh workflow view sw-triage --web
```

Runs are persisted under `.github/aw/logs/run-<id>/` after `gh aw audit` — useful for replay, regression diffing, and as snapshot evidence. The directory is gitignored; treat it as personal scratch, not shared state.

## Registration trick

GitHub Actions only exposes `workflow_dispatch` for workflows that have run at least once **or** exist on the default branch — a GitHub limitation, not a `gh aw` quirk. To register a workflow on a feature branch without merging it to trunk:

1. Add a temporary `push:` trigger scoped to the workflow files:
   ```yaml
   on:
     workflow_dispatch:
       inputs:
         issue_number: { description: ..., required: true, type: number }
     push:
       branches: [<feature-branch>]
       paths: [.github/workflows/<name>.md, .github/aw/<name>-policy.md]
   ```
2. Push once — GitHub registers the workflow.
3. Remove the `push:` trigger and recompile.

## Output processing

`gh aw` does **not** enforce user-defined output schemas — the `upload-artifact` safe-output just stores the file. We run our own post-processing:

- `.github/workflows/process-sw-triage-result.yml` triggers on every triage `workflow_run` completion, downloads the staging artifact, and runs `.github/bin/js/validate-sw-triage-output.ts` against the `triage-output.json` payload before applying deterministic issue updates.
- `.github/workflows/process-sw-nightly-result.yml` does the same for `sw-nightly`: it validates `nightly-triage-output.json` with `.github/bin/js/validate-sw-nightly-output.ts`, then posts the cluster analysis (with re-route suggestions for confirmed root causes whose owner differs from the issue's labels) as a comment on the nightly tracking issue. `sw-nightly` triages the auto-filed nightly PHPUnit tracking issues produced by `report-phpunit-failures.yml`; it is the unattended twin of the interactive `nightly-triage` skill.
- The validator enforces the field-level limits the agent had only as prompt hints (`reasoning` ≤ 2000 chars, `evidence_quotes[]` ≤ 500 chars × ≤ 5 entries) and scans for accidental or prompt-injection-induced secret leakage (GitHub PATs, Anthropic keys, long base64 blocks). It is TypeScript, run via Node's native type-stripping, no dependencies.
- The `TriageOutput` shape and field rules live in `.agents/skills/sw-triage/assets/examples.md`; the validator is the machine-readable enforcement of those rules.

A failed validation appears as a red `Triage Result Processor` run — visible to the maintainer who dispatched the triage. The staging artifact is not deleted on failure (would need `actions: write`); the visibility of the failed check is the gate.
