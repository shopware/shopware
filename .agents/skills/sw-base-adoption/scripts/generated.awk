# Matches the generated artifacts against the range changes and the owned files. An artifact is an item when
# the range changed a matching output and the branch owns at least one.
# Needs commits.awk.
# Input files: generated-artifacts.tsv, the owned files (one path per line), then the range changes (commit path)
# newest first.
# Output files, named with -v, rows tab separated:
#   items_out    id class commit path detail rank commits
#                id being generated-artifact:<newest commit, 12 characters>:<artifact id>, path the artifact id,
#                detail the generator command and rank the number of owned outputs
#   outputs_out  id path   one row per owned output of an item
function emit_artifact(i,   id, k, count) {
    id = "generated-artifact:" substr(newest_commit[i], 1, 12) ":" a_id[i]
    count = 0
    for (k = 1; k <= no; k++) {
        if (owned[k] !~ a_re[i]) continue
        count++
        print id "\t" owned[k] > outputs_out
    }
    if (count > 0) print id "\tgenerated-artifact\t" newest_commit[i] "\t" a_id[i] "\t" a_cmd[i] "\t" count "\t" all_commits[i] > items_out
}
BEGIN {
    FS = "\t"
    printf "" > items_out
    printf "" > outputs_out
}
FILENAME == artifacts_file { if (FNR > 1) { na++; a_id[na] = $1; a_re[na] = $2; a_cmd[na] = $3 } next }
FILENAME == owned_file { owned[++no] = $0; next }
{
    for (i = 1; i <= na; i++) if ($2 ~ a_re[i]) note_commit(i, $1)
}
END {
    for (i = 1; i <= na; i++) if (i in newest_commit) emit_artifact(i)
}
