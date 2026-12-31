# Which branches are mapped

The inventory covers 3 majors at most: the major in flight and the 2 latest released ones.
Read them from the feature registry of trunk, `src/Core/Framework/Resources/config/packages/feature.yaml`:
a flag named `v6.<n>.0.0` with `default: false` is the major in flight, the ones with `default: true` are released.

- The major in flight is `trunk`.
- A released major in the window is its maintenance branch `6.<n>.x` when that branch exists.
  The latest released major has none while its minors are still released from trunk, it is then covered by `trunk`.
- A patch branch `6.<n>.<m>.x` is not mapped, whatever its major.
  It only carries the patch releases of one minor, and its workflow files are a copy from the time it was cut.
  The workflows that start on a push to it, such as the release gate, are mapped where they are maintained: on `trunk` or on the maintenance branch.
- A major outside the window is not mapped, even when its branch still exists.

Say which major trunk is heading to in `headingTo` of the notes of trunk, the overview states it at the top.

The oldest major of the window is the next to leave it: after the next major release it drops out of the nightlies and of the mapping.
Keep its audit short.
Report only what can still hurt before it is retired: a release or backport of that branch that can fail or ship unchecked, a secret or permission problem, a job that reports success without running.
Leave out cleanup: unused workflows, outdated action versions and stalled schedules of a branch about to be retired are not worth a decision.
Say at the top of its audit results page that the audit is reduced, and why: write it as `auditScope` in the notes.

In a review, derive the window again and compare it with the targets that have pages.
The window moves when a major is released: its flag turns to `default: true` and the flag of the next major appears.

- A branch that entered the window is a new target, map it from scratch.
  Just after it is cut it may still mirror trunk, see "A target that mirrors another" in [SKILL.md](../SKILL.md).
- A target that left the window is retired, in two reviews:
  1. Do a last review of it, and put a line at the top of each of its pages: retired, the date, and the last commit mapped.
     Close its audit results as moot, and move one that also holds on a mapped branch to the page of that branch.
     Tell the user which target was retired and why.
  2. In the next review, archive its pages after the user confirmed.
     The snapshot and the notes stay attached to the archived overview.

The mirror and the downstream repositories follow the branches of the window: map of each the branch that belongs to a mapped core branch, and retire it with that branch.
