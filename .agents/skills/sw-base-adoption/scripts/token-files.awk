# Counts, per token, the files whose git grep lines hold the token as a whole word.
# Needs words.awk.
# Input files: the token list (one token per line), then git grep lines as "<prefix><path>\t<text>",
# prefix being the "<tree-ish>:" that was searched.
# Output: token count, one row per listed token, a token in no file counting 0.
BEGIN { FS = "\t" }
FILENAME == tokens_file { want[$0] = 1; count[$0] = 0; next }
{
    path = substr($1, length(prefix) + 1)
    m = word_runs(substr($0, length($1) + 2), runs)
    for (j = 1; j <= m; j++) if ((runs[j] in want) && !((runs[j], path) in seen)) { seen[runs[j], path] = 1; count[runs[j]]++ }
}
END { for (t in count) print t "\t" count[t] }
