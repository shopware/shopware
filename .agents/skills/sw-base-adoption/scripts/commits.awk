# note_commit: records commit for key once, for a stream that lists commits newest first.
# Returns 1 when key is new, else 0. Afterwards newest_commit[key] is the first commit recorded for key,
# all_commits[key] the comma-joined list of every commit recorded for it, and
# noted_keys[1..noted_count] the keys in the order they were first recorded.
function note_commit(key, commit) {
    if ((key, commit) in commit_noted) return 0
    commit_noted[key, commit] = 1
    if (key in newest_commit) {
        all_commits[key] = all_commits[key] "," commit
        return 0
    }
    newest_commit[key] = commit
    all_commits[key] = commit
    noted_keys[++noted_count] = key
    return 1
}
