# shellcheck shell=bash
# Runs inside the throwaway repository that setup() in scripts/run.sh creates and teardown() deletes.

# Commits every change of the work tree with the message $1.
# Each commit gets the next fixed timestamp from COMMIT_TICK, set by new_repo, so commit ids are stable
# across runs and commits still sort in creation order.
commit_all() {
    COMMIT_TICK=$((COMMIT_TICK + 1))
    local date
    printf -v date '2000-01-01T00:%02d:%02d +0000' $((COMMIT_TICK / 60)) $((COMMIT_TICK % 60))
    git add -A
    GIT_AUTHOR_DATE=$date GIT_COMMITTER_DATE=$date git commit -q -m "$1"
}
