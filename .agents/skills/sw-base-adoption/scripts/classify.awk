# Classifies the name-status stream of the range commits with path-classes.tsv and gates.tsv.
# Needs commits.awk.
# Input files: path-classes.tsv, gates.tsv, then the stream ("\001commit <sha>" marker lines followed by name-status lines).
# The stream is newest first, so an aggregated row's commit is the newest commit and commits lists all, newest first.
# Output files, named with -v, rows tab separated:
#   changes_out    commit path                          every changed path, in stream order
#   items_out      id class commit path detail 0 commits
#                                                       one item per class and path for the classes that need no patch
#   targets_out    commit id path symbol                a reusable-surface target, ranked from the patch later
#   manifests_out  commit path commits                  a dependency manifest, compared between the range ends later
function symbol_of(path,   n, parts, base, sym) {
    n = split(path, parts, "/")
    base = parts[n]
    if ((base == "index.ts" || base == "index.js") && n > 1) return parts[n - 1]
    sym = base
    sub(/\.[^.]*$/, "", sym)
    return sym
}
# The class of the first path-classes.tsv row whose status filter admits letter and whose regex matches path, or "".
function class_of(letter, path,   i) {
    for (i = 1; i <= nc; i++) {
        if (c_status[i] != "*" && index(c_status[i], letter) == 0) continue
        if (path ~ c_re[i]) return c_class[i]
    }
    return ""
}
# The id of the first gates.tsv row whose regex matches path, or "unmapped".
function gate_of(path,   i) {
    for (i = 1; i <= ng; i++) if (path ~ g_re[i]) return g_id[i]
    return "unmapped"
}
# One migration tool is one item: its path is the tool's directory below codemods/.
function item_path(cls, path) {
    if (cls == "migration-tooling" && match(path, /(^|\/)codemods\/[^\/]+\//)) return substr(path, 1, RSTART + RLENGTH - 2)
    return path
}
# Records the change of path in the current commit for the item of class cls; the newest change sets the detail.
function add_item(cls, path, letter,   key) {
    key = cls SUBSEP path
    if (!note_commit(key, commit)) return
    item_row[key] = cls ":" path "\t" cls "\t" commit "\t" path "\t" (cls == "gate" ? gate_of(path) : letter) "\t0"
}
function classify_change(letter, path,   cls) {
    print commit "\t" path > changes_out
    cls = class_of(letter, path)
    if (cls == "" || cls == "none") return
    if (cls == "dependency") { note_commit(cls SUBSEP path, commit); manifest_path[cls SUBSEP path] = path; return }
    if (cls == "reusable-surface") { print commit "\t" cls ":" short ":" path "\t" path "\t" symbol_of(path) > targets_out; return }
    add_item(cls, item_path(cls, path), letter)
}
BEGIN {
    FS = "\t"
    printf "" > changes_out
    printf "" > items_out
    printf "" > targets_out
    printf "" > manifests_out
}
FILENAME == classes_file {
    if (FNR == 1) next
    if (NF != 4) { print "error: path-classes.tsv line " FNR " does not have 4 columns" > "/dev/stderr"; failed = 1; exit 1 }
    nc++; c_class[nc] = $1; c_status[nc] = $2; c_re[nc] = $3
    next
}
FILENAME == gates_file {
    if (FNR == 1) next
    if (NF != 4) { print "error: gates.tsv line " FNR " does not have 4 columns" > "/dev/stderr"; failed = 1; exit 1 }
    ng++; g_re[ng] = $1; g_id[ng] = $2
    next
}
substr($0, 1, 8) == "\001commit " { commit = substr($0, 9); short = substr(commit, 1, 12); next }
NF == 0 { next }
{
    letter = substr($1, 1, 1)
    classify_change(letter, (letter == "R" || letter == "C") ? $3 : $2)
}
END {
    if (failed) exit 1
    for (i = 1; i <= noted_count; i++) {
        key = noted_keys[i]
        if (key in manifest_path) print newest_commit[key] "\t" manifest_path[key] "\t" all_commits[key] > manifests_out
        else print item_row[key] "\t" all_commits[key] > items_out
    }
}
