# Merging the Base

This procedure applies only to a long-lived shared feature branch that several pull requests target.
On a regular pull request branch, do not follow it: merge the base directly on that branch, without a merge branch, a CI-only pull request or a fast-forward push.

Follow these steps in order.
Pushing, opening or closing a pull request and deleting a remote branch each need the user's request.

## Merge

1. Pick a merge branch name and check with `git ls-remote --heads origin '<name>'` that it is unused.
2. Create the merge branch at `'<scope.head>'`, never merge directly on the shared branch.
3. Run `git merge --no-ff '<scope.base>'` with the subject `Merge branch '<base>' into <head>` and no body.
4. In a conflicted hunk, keep the branch's side where the base's change reverses a decision documented on the branch, and list what was dropped.

## After the merge

- When a `dependency` item exists, update the local dependencies: `/composer.lock` is ignored by `.gitignore`, so the local install state goes stale.
- Run the gate of every `gate` item, the generator gates included.
- Run every owned test file, unit, integration, `*.spec.*` and `*.test.*`, in directory-scoped runs.
- A missing or failing tool is no reason to skip a run while its command can be run directly.
- In the report, list every gate and test run that did not complete.
- Then audit the merged tree.
- Fix the `required-for-green` findings and whatever else the merged tree needs to pass, and name the fixes in the report.
- Pipeline and Landing run after the report, when the user asks for them.

## Pipeline

1. Open a pull request from the merge branch against the shared branch, for the pipeline only.
   Its body states that it must not be merged with the merge button when the repository squashes, because a squash drops the base as a parent.
   It lists the adaptations that are not mechanical.
2. List every failing check of the pull request, then compare each with the base branch's own recent runs before treating it as caused by the merge.
3. Before reporting a failing check as caused by the base, fetch the base again and check whether a base commit after `'<scope.base>'` fixes it: a passing run of that check on the newer base tip, or a newer commit that touches the failing file.
   Report such a failure as fixed on the base at that commit, not as an open defect.

## Landing

1. Confirm the remote tip of the shared branch has not moved since the merge branch was created.
2. Push the merge commit to the shared branch as a fast-forward.
3. Close the pull request and delete the merge branch where they still exist.
