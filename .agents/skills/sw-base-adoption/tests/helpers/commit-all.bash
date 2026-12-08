# shellcheck shell=bash
# Runs inside the throwaway repository that setup() in scripts/run.sh creates and teardown() deletes.

# Commits every change of the work tree with the message $1.
commit_all() {
    git add -A
    git commit -q -m "$1"
}
