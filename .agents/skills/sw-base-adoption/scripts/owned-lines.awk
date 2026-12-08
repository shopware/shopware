# Turns git grep lines of the owned files into candidates and symbol hits.
# Needs words.awk.
# Input files: tokens (id token sites), items (id class commit path detail rank), commit files (commit path),
# then git grep lines as "<prefix><path>\t<line>\t<text>", prefix being the "<tree-ish>:" that was searched.
# Output files, named with -v, rows tab separated:
#   candidates_out   id token path line text   a candidate line, text cut to 200 characters with tabs as spaces
#   symbol_hits_out  id symbol_hits
# Appends value to the list stored under key in map, its length kept in count[key].
function push(map, count, key, value,   n) {
    n = ++count[key]
    map[key, n] = value
}
# Whether the commit of item changed path itself; such a line is no use of the earlier form by the branch.
function changed_by_item_commit(item, path) {
    return (item_commit[item], path) in in_commit
}
BEGIN {
    FS = "\t"
    printf "" > candidates_out
    printf "" > symbol_hits_out
}
FILENAME == tokens_file {
    if (!(($1, $2) in pair)) { pair[$1, $2] = 1; push(tok_item, tok_n, $2, $1); has_tokens[$1] = 1 }
    next
}
FILENAME == items_file {
    item_commit[$1] = $3
    if (!($1 in has_tokens)) next
    # An identifier symbol is found through the word runs below; any other symbol needs has_word.
    if ($5 ~ /^[A-Za-z_][A-Za-z0-9_]*$/) { push(sym_item, sym_n, $5, $1); next }
    other_n++; other_sym[other_n] = $5; other_item[other_n] = $1
    next
}
FILENAME == commit_files_file { in_commit[$1, $2] = 1; next }
{
    path = substr($1, length(prefix) + 1)
    line = $2
    text = substr($0, length($1) + length($2) + 3)
    shown = text
    gsub(/\t/, " ", shown)
    shown = substr(shown, 1, 200)
    m = word_runs(text, runs)
    split("", done)
    for (j = 1; j <= m; j++) {
        r = runs[j]
        if (r == "" || (r in done)) continue
        done[r] = 1
        for (k = 1; k <= tok_n[r]; k++) {
            item = tok_item[r, k]
            if (!changed_by_item_commit(item, path)) print item "\t" r "\t" path "\t" line "\t" shown > candidates_out
        }
        for (k = 1; k <= sym_n[r]; k++) {
            item = sym_item[r, k]
            if (!changed_by_item_commit(item, path)) sym_hits[item]++
        }
    }
    for (k = 1; k <= other_n; k++) {
        item = other_item[k]
        if (!changed_by_item_commit(item, path) && has_word(text, other_sym[k])) sym_hits[item]++
    }
}
END { for (item in sym_hits) print item "\t" sym_hits[item] > symbol_hits_out }
