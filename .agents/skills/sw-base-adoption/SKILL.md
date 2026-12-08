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
Apply the rubric in `.github/aw/shared/sw-base-adoption-policy.md` throughout.

## Workflow

```dot
digraph base_adoption {
    start [shape=doublecircle, label="start"];
    resolve [shape=box, label="Resolve head and base"];
    stale [shape=diamond, label="Local head ahead of\nor diverged from remote?"];
    stale_stop [shape=doublecircle, label="Stale checkout"];
    collect [shape=box, label="Run run.sh, read the JSON"];
    noop [shape=diamond, label="scope.mode == noop?"];
    nothing [shape=doublecircle, label="Nothing to audit"];
    conflicts [shape=diamond, label="trial_merge == conflicts?"];
    list_conflicts [shape=box, label="List conflicted paths"];
    merge [shape=diamond, label="User asked\nfor the merge?"];
    do_merge [shape=box, label="Follow references/MERGE.md"];
    audit [shape=box, label="Audit each item by class"];
    verdict [shape=box, label="Assign verdicts"];
    confirm [shape=box, label="Confirm findings"];
    report [shape=doublecircle, label="Report"];

    start -> resolve -> stale;
    stale -> stale_stop [label="yes"]; stale -> collect [label="no"];
    collect -> noop;
    noop -> nothing [label="yes"]; noop -> conflicts [label="no"];
    conflicts -> list_conflicts [label="yes"]; conflicts -> merge [label="no"];
    list_conflicts -> merge;
    merge -> do_merge [label="yes"]; merge -> audit [label="no"];
    do_merge -> audit;
    audit -> verdict -> confirm -> report;
}
```

### Resolve head and base

- Head: the checked-out branch unless the user names another.
- Base: the user's value, else the base branch of the head's open pull request (`gh pr view '<head>' --json baseRefName`), else the repository default branch.
- Read each ref name before a command uses it.
  When a name starts with `-` or contains a character other than letters, digits, `.`, `_`, `/` and `-`, stop and report the name.
- Single-quote every ref in every command of this skill and of `references/MERGE.md`.
- Run `git fetch origin '<head>' '<base>'`.
- When the head is the branch of a pull request whose author (`gh pr view '<head>' --json author`) is not the user (`gh api user`), ask the user once whether you may run code from the head.
  Gates, generators, tests and dependency installs run code from the head.
  Without approval, run none of them, and give each **gate** and **generated-artifact** item the verdict `cannot_determine` with the reason "head code not approved to run".
  Without approval, also take `run.sh` from the base: extract `.agents/skills/sw-base-adoption/scripts` of `'origin/<base>'` with `git archive` into a temporary directory and run `run.sh` from there.
  When the base has no such directory, stop and tell the user.

### Stale checkout

When the local head has commits that `'origin/<head>'` lacks, stop and tell the user.
When it is only behind, pass `--head 'origin/<head>'`, read owned files at `'origin/<head>'`, and say so.

### Run run.sh, read the JSON

Run `.agents/skills/sw-base-adoption/scripts/run.sh --base 'origin/<base>'`.
Add `--head '<ref>'` for a head other than `HEAD`, `--merge '<sha>'` to audit that merge commit, `--since '<sha>'` to start the range at that ancestor of the range end, and `--out '<dir>'` to write into that directory instead of a temporary one.
Read the `base-adoption-input.json` whose path it prints, using these keys:

- `schema`: the schema version of the JSON.
- `scope`: `mode` (`pending`, `merge`, `last-merge`, `noop`), `head`, `base`, `merge`, `range_from`, `range_to`, `commit_count`, `owned_count`, `trial_merge`.
- `conflicts`: top-level list of paths.
- `owned_files`: top-level list of paths.
- `items[]`: `id`, `class`, `commit` (the newest commit of the range that changed the item's path; for a dependency item the newest commit that changed the manifest), `commits` (every commit of the range that produced it, newest first), `path`, `detail`, `rank`, `before_tokens`, `candidates`, `generated_owned`.
  `detail` is the change status letter where no class paragraph below defines it.
- `items[].before_tokens[]`: `token`, `sites`, `base_before_hits`, `base_after_hits`, `owned_hits`, `owned_symbol_hits`.
- `items[].candidates[]`: `token`, `path`, `line`, `text`.
- `gate_plan[]`: `gate_id`, `command`, `extensions`.

### Nothing to audit

Report `scope.head`, `scope.base` and the mode, and stop.

### List conflicted paths

Put every path of `conflicts` into the report, then continue.

### Merge decision

In `pending` mode without the merge, read the head and give each gate and generated-artifact item `cannot_determine` with the reason "run after the merge".
Otherwise read every owned file and exemption in the merged tree and run gates and generators there.

### Follow references/MERGE.md

Load `references/MERGE.md` and follow it.

### Audit each item by class

Audit only paths in `owned_files`.

**gate** (`detail` is the `gate_id`):
Read the item's diff in every commit of `commits` and list each rule it adds or tightens.
Search the gate's exemptions (baseline files, suppression files, inline ignore and disable comments) for entries that apply such a rule to an owned file.
Each entry that the base at `range_to` does not have is an `adoption` finding.
Where gates run, run the `command` of the matching `gate_plan` entry over the owned files with one of its `extensions`.
Each error in an owned file with one of its `extensions` is a `required-for-green` finding.
For `detail` `unmapped`, state which owned files the changed configuration reaches.

**generated-artifact** (`detail` is the generator command, `generated_owned` the owned outputs):
Where generators run, run the generator.
An owned output that changes, appears or disappears is a `required-for-green` finding.
Discard the regenerated files unless the user asked for the merge or the fix.

**dependency** (`path` is the manifest, `detail` reads `<package> <before> -> <after>`):
Check that the branch's own manifests and the local install state carry the new constraint.
Name a stale lock file or install state.

**guideline**: read the item's diff in every commit of `commits`, extract each new rule for authors, and check the owned files in that domain against it.

**release-note**: read the lines the range adds to the file, once.
For each added entry, search the owned files, including tests and docs, for uses of what it names.
An owned use that relies on the earlier behaviour is a finding.

**reusable-surface** (`detail` is the new symbol, `rank` the number of files the base migrated to it):
For each candidate, read the migrated call sites in `commit` and the candidate line, and decide whether the candidate still has the earlier form.
An item with `rank` 0 or no `candidates` gets no investigation.

**bc-convention** and **migration-tooling**: read the item's diff in every commit of `commits` and state whether owned files fall in its domain.

### Assign verdicts

Give every item a verdict and every finding a class as the policy defines.

### Confirm findings

Have every finding checked by a reader that did not produce it, instructed to refute it against each condition of the policy's criterion: a subagent where the runtime offers one, else a second pass from the files only.
Report a finding that is not confirmed as `cannot_determine`.

### Report

Emit the report in the format the policy defines, as the final message.
