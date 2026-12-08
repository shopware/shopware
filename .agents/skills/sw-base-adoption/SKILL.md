---
name: sw-base-adoption
description: >
  Use when a branch is updated from its base branch by merge, when the user says
  "merge trunk into this branch", "update the branch from its base", "what changed on
  the base that we should adopt", or "audit the base merge", before or after the merge.
  Not for reviewing the base's incoming commits.
license: MIT
---

# Shopware Base Adoption

Find where the base's new rules, formats, constraints and helpers apply to the branch's own files.
Report only; change code only when the user asks for the merge or for a fix.
Apply the rubric in `references/POLICY.md` throughout.

## Workflow

```dot
digraph base_adoption {
    start [shape=doublecircle, label="start"];
    resolve [shape=box, label="Resolve head and base"];
    stale [shape=diamond, label="Local head ahead of\nor diverged from remote?"];
    stale_stop [shape=doublecircle, label="Stale checkout"];
    collect [shape=box, label="Run run.ts, read the JSON"];
    failed [shape=diamond, label="run.ts exit code\nnot 0?"];
    failed_stop [shape=doublecircle, label="Report the error"];
    noop [shape=diamond, label="scope.mode == noop?"];
    nothing [shape=doublecircle, label="Nothing to audit"];
    pending [shape=diamond, label="scope.mode == pending?"];
    trial [shape=box, label="Run the trial merge"];
    conflicts [shape=diamond, label="Trial merge\nconflicts?"];
    list_conflicts [shape=box, label="List conflicted paths"];
    merge [shape=diamond, label="User asked\nfor the merge?"];
    do_merge [shape=box, label="Follow references/MERGE.md"];
    audit [shape=box, label="Audit each item by class"];
    verdict [shape=box, label="Assign verdicts"];
    confirm [shape=box, label="Confirm findings"];
    report [shape=doublecircle, label="Report"];

    start -> resolve -> stale;
    stale -> stale_stop [label="yes"]; stale -> collect [label="no"];
    collect -> failed;
    failed -> failed_stop [label="yes"]; failed -> noop [label="no"];
    noop -> nothing [label="yes"]; noop -> pending [label="no"];
    pending -> trial [label="yes"]; pending -> merge [label="no"];
    trial -> conflicts;
    conflicts -> list_conflicts [label="yes"]; conflicts -> merge [label="no"];
    list_conflicts -> merge;
    merge -> do_merge [label="yes"]; merge -> audit [label="no"];
    do_merge -> audit;
    audit -> verdict -> confirm -> report;
}
```

### Resolve head and base

- Read each ref name before a command uses it.
  When a name starts with `-` or contains a character other than letters, digits, `.`, `_`, `/` and `-`, stop and report the name.
- Head: the checked-out branch unless the user names another.
- Base: the user's value, else the base branch of the head's open pull request (`gh pr list --head='<head>' --state open --json baseRefName`), else the repository default branch.
- Single-quote every ref in every command of this skill and of `references/MERGE.md`.
- Run `git fetch --end-of-options origin 'refs/heads/<head>:refs/remotes/origin/<head>' 'refs/heads/<base>:refs/remotes/origin/<base>'`.
- This skill runs code from the head: `run.ts`, gates, generators, tests and dependency installs.
  Run it only on a head the user would run locally anyway, such as the user's own branch or a branch the user has reviewed.

### Stale checkout

When the local head has commits that `'origin/<head>'` lacks, stop and tell the user.
When it is only behind, pass `--head 'origin/<head>'`, read owned files at `'origin/<head>'`, and say so.

### Run run.ts, read the JSON

Run `node .agents/skills/sw-base-adoption/scripts/run.ts --base 'origin/<base>'` with Node.js 24 or newer.
Add `--head '<ref>'` for a head other than the checked-out one, `--merge '<sha>'` to audit that merge commit, `--since '<sha>'` to start the range at a given ancestor of the range end, and `--out '<dir>'` to write into that directory instead of a temporary one.
The ancestor given to `--since` can be earlier or later than the start run.ts computed; an earlier one widens the audit, for example across several base merges.
Read the `base-adoption-input.json` whose path it prints, using these keys:

- `schema`: the schema version of the JSON.
- `scope`: `mode` (`pending`, `merge`, `last-merge`, `noop`), `head`, `base`, `merge`, `range_from`, `range_to`, `commit_count`, `owned_count`, `head_pr`, `viewer`.
- `scope.head_pr`: `number`, `author` and `head_matches` (whether the pull request's head commit is `scope.head`) of the open pull request whose head branch is the head; `null` when no open pull request has that branch or the head is not a branch.
  The match is by head branch name, so an open pull request from a fork with the same branch name can match; two or more matches stop run.ts with an error naming the pull requests, and `head_matches: false` says the pull request head is not the audited commit.
- `scope.viewer`: the GitHub login of the user running the skill.
- `owned_files`: list of paths.
- `items[]`: `id`, `class`, `path`, `commits` (every commit of the range that produced the item, newest first), `detail`, and `rank` on `reusable-surface` items only.
  `detail` is the change status letter of the newest commit where no class paragraph below defines it.
- `scope.head`, `scope.base`, `scope.range_from` and `scope.range_to` are commit ids, and every later command in this skill and in `references/MERGE.md` that takes the head or the base uses them in place of the user's ref names.

### Report the error

Exit code 2 means a usage error or a ref that is invalid or unknown: report the ref that stderr names and stop.
Exit code 1 means any other failure: report stderr and stop.

### Nothing to audit

Report `scope.head`, `scope.base` and the mode, and stop.

### Run the trial merge

Run `git merge-tree --write-tree --name-only --no-messages '<scope.head>' '<scope.range_to>'`.
Exit code 0 means no conflict, exit code 1 means conflicts; any other exit code is a failure to report.

### List conflicted paths

Put every path that the trial merge printed after its first line into the report, then continue.

### Merge decision

In `pending` mode without the merge, read the head and give each `gate` item `cannot_determine` with the reason "run after the merge".
Otherwise read every owned file and exemption in the merged tree and run the gates there.

### Follow references/MERGE.md

Load `references/MERGE.md` and follow it.

### Audit each item by class

Audit only paths in `owned_files`.

**gate** (`detail` is the gate id of the gate table below):
Read the item's diff in every commit of `commits` and list each rule it adds or tightens.
Search the gate's exemptions (baseline files, suppression files, inline ignore and disable comments) for entries that apply such a rule to an owned file.
Each entry that the base at `range_to` does not have is an `adoption` finding.
Where gates run, run the gate's row of the gate table, scoped to the owned files its tool checks.
Each error in an owned file is a `required-for-green` finding.
For a generator gate, an owned generated file that the regeneration changes, adds or removes is a `required-for-green` finding; discard the regenerated files unless the user asked for the merge or the fix.
For `unmapped`, state which owned files the changed configuration reaches.

| Gate | dev-tooling MCP tool | Composer script |
|---|---|---|
| `phpstan` | `phpstan_analyze` | `composer phpstan` |
| `cs` | `ecs_check` | `composer cs` |
| `rector` | `rector_check` | `composer rector` |
| `phpunit` | `phpunit_run` | `composer phpunit` |
| `eslint-admin` | `eslint_check` of the Administration tooling | `composer eslint:admin` |
| `eslint-storefront` | `eslint_check` of the Storefront tooling | `composer eslint:storefront` |
| `eslint-storefront-admin-modules` | none | `composer eslint:storefront:admin-modules` |
| `stylelint` | `stylelint_check` | `composer stylelint` |
| `fallow` | none | `composer fallow:admin` |
| `admin-public-api` | `jest_run` on `src/Administration/Resources/app/administration/scripts/generate-public-api/snapshot/committed-snapshot.spec.ts` after the Composer script | `composer admin:generate-public-api` |
| `admin-shopware-modules` | `jest_run` on `src/Administration/Resources/app/administration/scripts/generate-shopware-modules/generate-shopware-modules.spec.ts` after the Composer script | `composer admin:generate-shopware-modules` |
| `unmapped` | none | none |

Use the MCP tool where the session has one, else the Composer script.

**dependency** (`path` is the manifest):
Read `git diff '<range_from>' '<range_to>' -- '<path>'` and list each requirement it changes.
Check that the branch's own manifests and the local install state carry each new constraint.
Name a stale lock file or install state.

**guideline**: read the item's diff in every commit of `commits`, extract each new rule for authors, and check the owned files in that domain against it.

**release-note**: read the lines the range adds to the file, once.
For each added entry, search the owned files, including tests and docs, for uses of what it names.
An owned use that relies on the earlier behaviour is a finding.

**reusable-surface** (`path` is a source file or test stub the commit added, `detail` its symbol, `rank` the number of files the same commit modified):
Investigate items in the order of `items`.
Read the added file and the diff of the files the commit modified, and decide whether the commit moved them from an earlier form to the new surface.
When it did, search the owned files for that earlier form.
An item with `rank` 0 gets no investigation.

**bc-convention** and **migration-tooling**: read the item's diff in every commit of `commits` and state whether owned files fall in its domain.

### Assign verdicts

Give every item a verdict and every finding a class as the policy defines.

### Confirm findings

Have every finding checked by a reader that did not produce it, instructed to refute it against each condition of the policy's criterion: a subagent where the runtime offers one, else a second pass from the files only.
Report a finding that is not confirmed as `cannot_determine`.

### Report

Emit the report in the format the policy defines, as the final message.
On its first line, also name `scope.head_pr` (number and author) and `scope.viewer`.
When `scope.head_pr.head_matches` is false, state that the audited head is not the pull request's head commit.
