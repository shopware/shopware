#!/usr/bin/env bash
# shellcheck shell=bats
# Collects the input of a base-adoption audit for the repository in the current directory:
# the intent items a base range introduced and the branch-owned lines that still show the earlier form.
# Prints the path of base-adoption-input.json. Exit codes: 0 success (noop included), 2 usage error, 1 failure.
# Its Bats tests follow the direct-execution guard at the end: bats scripts/run.sh

USAGE='run.sh --base <ref> [--head <ref>] [--merge <sha>] [--since <sha>] [--out <dir>]'

die() {
    printf 'error: %s\n' "$*" >&2
    exit 1
}

usage_die() {
    printf 'error: %s\nusage: %s\n' "$*" "$USAGE" >&2
    exit 2
}

g() {
    git -c core.quotePath=false "$@"
}

#######################################
# git grep with every config that shapes its output pinned, so the parsed format is fixed. The caller
# passes the gitattributes source as the first argument, separately from the tree the search reads.
# Arguments:
#   the tree-ish to read gitattributes from, then git grep arguments
# Returns:
#   git grep's exit code: 0 match, 1 no match, above 1 error.
#######################################
g_grep() {
    local attr_source=$1
    shift
    git -c core.quotePath=false -c grep.column=false -c grep.lineNumber=false -c grep.fullName=false \
        -c color.grep=never -c grep.fallbackToNoIndex=false --attr-source="$attr_source" grep "$@"
}

#######################################
# Loads the exclude pathspecs every search over a tree uses.
# Globals:
#   SEARCH_EXCLUDES (written): exclude pathspecs for files marked linguist-generated and for the
#   glob patterns of search-excludes.txt
#######################################
load_search_excludes() {
    local pattern
    SEARCH_EXCLUDES=(':(exclude,attr:linguist-generated=true)')
    while IFS= read -r pattern; do
        [[ -n $pattern && $pattern != \#* ]] || continue
        SEARCH_EXCLUDES+=(":(exclude,glob)$pattern")
    done <"$SCRIPT_DIR/search-excludes.txt"
}

#######################################
# Parses the command line into the ref and output globals.
# Globals:
#   HEAD_REF BASE_REF MERGE_REF SINCE_REF OUT_DIR (written)
# Arguments:
#   the command line
#######################################
parse_args() {
    HEAD_REF=""
    BASE_REF=""
    MERGE_REF=""
    SINCE_REF=""
    OUT_DIR=""
    while (($# > 0)); do
        case $1 in
            -h | --help)
                printf 'usage: %s\n' "$USAGE"
                exit 0
                ;;
            --head | --base | --merge | --since | --out) ;;
            *) usage_die "unknown argument $1" ;;
        esac
        (($# >= 2)) && [[ -n $2 ]] || usage_die "missing value for $1"
        case $1 in
            --head) HEAD_REF=$2 ;;
            --base) BASE_REF=$2 ;;
            --merge) MERGE_REF=$2 ;;
            --since) SINCE_REF=$2 ;;
            --out) OUT_DIR=$2 ;;
        esac
        shift 2
    done
    [[ -n $BASE_REF ]] || usage_die "missing required argument --base"
}

#######################################
# Exits when bash or git is older than the script requires, or jq is missing.
#######################################
check_tools() {
    if ((BASH_VERSINFO[0] < 4 || (BASH_VERSINFO[0] == 4 && BASH_VERSINFO[1] < 4))); then
        die "bash 4.4 or newer required, found $BASH_VERSION"
    fi
    command -v jq >/dev/null || die "required command not found: jq"
    local version major minor
    version=$(git version)
    version=${version#git version }
    major=${version%%.*}
    minor=${version#*.}
    minor=${minor%%.*}
    [[ $major =~ ^[0-9]+$ && $minor =~ ^[0-9]+$ ]] || die "cannot parse git version $version"
    if ((major < 2 || (major == 2 && minor < 41))); then
        die "git 2.41 or newer required, found $version"
    fi
}

#######################################
# Resolves the ref $1 to a commit id and exits when it names no commit.
# Arguments:
#   a ref
# Outputs:
#   the commit id
#######################################
resolve_commit() {
    local sha
    [[ $1 != -* ]] || die "unknown ref $1"
    sha=$(g rev-parse --verify --quiet "$1^{commit}") || die "unknown ref $1"
    printf '%s\n' "$sha"
}

#######################################
# Runs a command whose exit code 1 is an answer, such as no match, rather than a failure.
# Arguments:
#   the command name and the context for the error message, then the command and its arguments
# Returns:
#   the command's exit code, 0 or 1; any other exit code exits with "<name> failed with exit <code> <context>".
#######################################
run_0_or_1() {
    local name=$1 context=$2 rc=0
    shift 2
    "$@" || rc=$?
    ((rc <= 1)) || die "$name failed with exit $rc $context"
    return "$rc"
}

#######################################
# Reports whether $1 is an ancestor of or equal to $2.
# Returns:
#   0 when $1 is an ancestor of or equal to $2, 1 when not; any other git failure exits.
#######################################
is_ancestor() {
    run_0_or_1 "git merge-base --is-ancestor" "for $1 $2" g merge-base --is-ancestor "$1" "$2"
}

#######################################
# Prints the merge base of $1 and $2 and exits when the two share none.
# Arguments:
#   two commits
# Outputs:
#   the merge base commit
#######################################
merge_base() {
    local rc=0
    run_0_or_1 "git merge-base" "for $1 $2" g merge-base "$1" "$2" || rc=$?
    ((rc == 0)) || die "no merge base between $1 and $2"
}

#######################################
# Finds the newest branch merge whose second parent the base already contains.
# Arguments:
#   head, base
# Outputs:
#   "<merge> <first parent> <second parent>" of the newest two-parent commit on the first-parent chain of head
#   whose second parent is an ancestor of base, or nothing when there is none
#######################################
find_last_merge() {
    local merges=$WORK/merges commit p1 p2 extra
    g rev-list --first-parent --min-parents=2 --parents "$1" >"$merges" || die "git rev-list failed for $1"
    while read -r commit p1 p2 extra; do
        [[ -z $extra ]] || continue
        if is_ancestor "$p2" "$2"; then
            printf '%s %s %s\n' "$commit" "$p1" "$p2"
            return 0
        fi
    done <"$merges"
}

#######################################
# Sets the range of a merge: from the merge base of its parents to its second parent, which is also the
# base the branch last merged.
# Globals:
#   RANGE_FROM RANGE_TO OWNED_BASE (written)
# Arguments:
#   the first and the second parent of the merge
#######################################
set_merge_range() {
    RANGE_FROM=$(merge_base "$1" "$2")
    RANGE_TO=$2
    OWNED_BASE=$2
}

#######################################
# Explicit merge mode: the range of the merge --merge names, checked against the base and the head.
# Globals:
#   MERGE_REF HEAD_REF BASE_REF BASE_SHA (read), MODE MERGE_SHA HEAD_SHA RANGE_FROM RANGE_TO OWNED_BASE (written)
#######################################
scope_merge() {
    local parents p1 p2 extra
    MODE=merge
    MERGE_SHA=$(resolve_commit "$MERGE_REF")
    HEAD_SHA=$MERGE_SHA
    [[ -z $HEAD_REF ]] || HEAD_SHA=$(resolve_commit "$HEAD_REF")
    parents=$(g rev-list --parents -n 1 "$MERGE_SHA") || die "git rev-list failed for $MERGE_SHA"
    read -r _ p1 p2 extra <<<"$parents"
    [[ -n ${p2:-} && -z ${extra:-} ]] || die "not a commit with exactly two parents: $MERGE_REF"
    is_ancestor "$p2" "$BASE_SHA" || die "the second parent of merge $MERGE_REF is not an ancestor of base $BASE_REF"
    set_merge_range "$p1" "$p2"
    is_ancestor "$MERGE_SHA" "$HEAD_SHA" || die "merge commit $MERGE_SHA is not an ancestor of the head $HEAD_SHA"
}

#######################################
# Pending mode: the head lacks base commits, and the range runs from their merge base to the base.
# Globals:
#   HEAD_SHA BASE_SHA (read), MODE RANGE_FROM RANGE_TO OWNED_BASE (written)
#######################################
scope_pending() {
    MODE=pending
    RANGE_FROM=$(merge_base "$HEAD_SHA" "$BASE_SHA")
    RANGE_TO=$BASE_SHA
    OWNED_BASE=$RANGE_FROM
}

#######################################
# Last-merge mode: the head holds every base commit, and the range is the one of the newest branch merge of
# the base; noop when the head has no such merge. find_last_merge returns only a commit with exactly two
# parents whose second parent is an ancestor of the base and that lies on the head's first-parent chain, so
# none of the explicit merge mode's checks of these three facts runs here.
# Globals:
#   HEAD_SHA BASE_SHA (read), MODE MERGE_SHA RANGE_FROM RANGE_TO OWNED_BASE (written)
#######################################
scope_last_merge() {
    local found p1 p2
    MODE=noop
    found=$(find_last_merge "$HEAD_SHA" "$BASE_SHA")
    [[ -n $found ]] || return 0
    MODE=last-merge
    read -r MERGE_SHA p1 p2 <<<"$found"
    set_merge_range "$p1" "$p2"
}

#######################################
# Resolves the mode and the range, and lists the range commits and the branch-owned files.
# Globals:
#   HEAD_REF BASE_REF MERGE_REF SINCE_REF (read),
#   MODE HEAD_SHA BASE_SHA MERGE_SHA RANGE_FROM RANGE_TO OWNED_BASE COMMIT_COUNT (written)
# Arguments:
#   the range commits file, the owned files file
# Outputs:
#   the range commits file (one commit per line, newest first), the owned files file (sorted paths);
#   both empty in noop mode
#######################################
resolve_scope() {
    local range_shas=$1 owned_files=$2 missing
    BASE_SHA=$(resolve_commit "$BASE_REF")
    MERGE_SHA=""
    RANGE_FROM=""
    RANGE_TO=""
    OWNED_BASE=""
    COMMIT_COUNT=0
    if [[ -n $MERGE_REF ]]; then
        scope_merge
    else
        HEAD_SHA=$(resolve_commit "${HEAD_REF:-HEAD}")
        missing=$(g rev-list --count "$HEAD_SHA..$BASE_SHA") || die "git rev-list failed for $HEAD_SHA..$BASE_SHA"
        if ((missing > 0)); then
            scope_pending
        else
            scope_last_merge
        fi
    fi

    if [[ -n $SINCE_REF ]]; then
        local since
        since=$(resolve_commit "$SINCE_REF")
        if [[ -n $RANGE_TO ]]; then
            is_ancestor "$since" "$RANGE_TO" || die "--since $SINCE_REF is not an ancestor of the range end $RANGE_TO"
            RANGE_FROM=$since
        fi
    fi

    : >"$range_shas"
    : >"$owned_files"
    [[ $MODE != noop ]] || return 0
    COMMIT_COUNT=$(g rev-list --count --no-merges "$RANGE_FROM..$RANGE_TO") || die "git rev-list failed for $RANGE_FROM..$RANGE_TO"
    if ((COMMIT_COUNT == 0)); then
        MODE=noop
        return 0
    fi
    g rev-list --no-merges "$RANGE_FROM..$RANGE_TO" >"$range_shas" || die "git rev-list failed for $RANGE_FROM..$RANGE_TO"

    # Owned: every file whose content at the head differs from the base the branch last merged, or that the base lacks.
    g diff --name-only --no-renames --diff-filter=AM "$OWNED_BASE" "$HEAD_SHA" -- \
        | sort -u >"$owned_files" || die "cannot list the files the branch owns at $HEAD_SHA"
}

#######################################
# Records whether merging the range end into the head conflicts, and the conflicting paths.
# Globals:
#   TRIAL_MERGE (written)
# Arguments:
#   the conflicts file
# Outputs:
#   the conflicts file (sorted paths), empty outside pending mode
#######################################
trial_merge() {
    local conflicts=$1 merge_tree=$WORK/merge-tree rc=0
    TRIAL_MERGE=skipped
    : >"$conflicts"
    [[ $MODE == pending ]] || return 0
    run_0_or_1 "git merge-tree" "for $HEAD_SHA $RANGE_TO" \
        g merge-tree --write-tree --name-only --no-messages "$HEAD_SHA" "$RANGE_TO" >"$merge_tree" || rc=$?
    TRIAL_MERGE=clean
    ((rc == 0)) || TRIAL_MERGE=conflicts
    tail -n +2 "$merge_tree" | awk 'NF > 0' | sort -u >"$conflicts"
}

#######################################
# Classifies every path the range commits changed with path-classes.tsv and gates.tsv.
# Arguments:
#   the range commits file, then the output files for changes, items, reusable-surface targets and manifests
# Outputs:
#   the four files classify.awk describes
#######################################
classify_paths() {
    local range_shas=$1 name_status=$WORK/name-status
    g log --no-walk=unsorted --stdin --name-status -M --no-color --format='%x01commit %H' <"$range_shas" >"$name_status" \
        || die "git log --name-status failed for $RANGE_FROM..$RANGE_TO"
    awk -v classes_file="$SCRIPT_DIR/path-classes.tsv" -v gates_file="$SCRIPT_DIR/gates.tsv" \
        -v changes_out="$2" -v items_out="$3" -v targets_out="$4" -v manifests_out="$5" \
        -f "$SCRIPT_DIR/commits.awk" -f "$SCRIPT_DIR/classify.awk" \
        "$SCRIPT_DIR/path-classes.tsv" "$SCRIPT_DIR/gates.tsv" "$name_status" \
        || die "cannot classify the paths changed in $RANGE_FROM..$RANGE_TO"
}

#######################################
# Ranks the reusable-surface targets by their call sites in the target commit and keeps, per item, the 10
# before tokens with the most sites, ties in byte order.
# Arguments:
#   the range commits file, the targets file, then the output files for items and tokens
# Outputs:
#   items (id class commit path detail rank commits), tokens (id token sites)
#######################################
reusable_surface_items() {
    local range_shas=$1 targets=$2 items=$3 tokens=$4 patch_shas=$WORK/patch-shas all_tokens=$WORK/patch-tokens
    : >"$items"
    : >"$tokens"
    [[ -s $targets ]] || return 0
    # The patch stream keeps range order so each commit is processed as one block.
    awk -F '\t' 'NR == FNR { want[$1] = 1; next } $0 in want' "$targets" "$range_shas" >"$patch_shas"
    g log --no-walk=unsorted --stdin -p -U0 -M --diff-algorithm=myers --no-ext-diff --no-textconv --no-color \
        --src-prefix=a/ --dst-prefix=b/ --submodule=short --format='%x01commit %H' <"$patch_shas" \
        | awk -v targets_file="$targets" -v stop_file="$SCRIPT_DIR/stop-tokens.txt" \
            -v items_out="$items" -v tokens_out="$all_tokens" \
            -f "$SCRIPT_DIR/words.awk" -f "$SCRIPT_DIR/patches.awk" "$targets" "$SCRIPT_DIR/stop-tokens.txt" - \
        || die "cannot read the patches of $RANGE_FROM..$RANGE_TO"
    sort -t $'\t' -k1,1 -k3,3nr -k2,2 "$all_tokens" \
        | awk -F '\t' '$1 != last { last = $1; n = 0 } ++n <= 10' >"$tokens"
}

# Prints the file $2 at commit $1, or nothing when the commit lacks it.
file_at() {
    local listed
    listed=$(g --literal-pathspecs ls-tree "$1" -- "$2") || die "git ls-tree failed for $1 $2"
    [[ -n $listed ]] || return 0
    g show "$1:$2" || die "git show failed for $1:$2"
}

#######################################
# One item per package whose constraint differs between RANGE_FROM and RANGE_TO in a manifest the
# range changed; only the requirement sections count, a missing side reads "(none)".
# Arguments:
#   the manifests file (commit path commits)
# Outputs:
#   item rows (id class commit path detail rank commits), commit being the newest commit that changed
#   the manifest and commits all of them, newest first
#######################################
dependency_items() {
    local old=$WORK/manifest-old new=$WORK/manifest-new commit path commits
    while IFS=$'\t' read -r commit path commits; do
        file_at "$RANGE_FROM" "$path" >"$old"
        file_at "$RANGE_TO" "$path" >"$new"
        jq -nr --rawfile old "$old" --rawfile new "$new" --arg commit "$commit" --arg path "$path" \
            --arg commits "$commits" -f "$SCRIPT_DIR/dependencies.jq" \
            || die "cannot compare the requirements of $path between $RANGE_FROM and $RANGE_TO"
    done <"$1"
}

#######################################
# One item per generated artifact whose outputs the range changed and the branch owns.
# Arguments:
#   the owned files file, the changes file (commit path), then the output files for items and owned outputs
# Outputs:
#   items (id class commit path detail rank commits), owned outputs (id path)
#######################################
generated_items() {
    awk -v artifacts_file="$SCRIPT_DIR/generated-artifacts.tsv" -v owned_file="$1" \
        -v items_out="$3" -v outputs_out="$4" \
        -f "$SCRIPT_DIR/commits.awk" -f "$SCRIPT_DIR/generated.awk" \
        "$SCRIPT_DIR/generated-artifacts.tsv" "$1" "$2" \
        || die "cannot match the generated artifacts of $RANGE_FROM..$RANGE_TO"
}

#######################################
# Collects the intent items of the range from every item source.
# Arguments:
#   the range commits file, the owned files file, then the output files for items, tokens, generated
#   outputs and commit files
# Outputs:
#   items (id class commit path detail rank commits), tokens (id token sites), generated outputs (id path),
#   commit files (commit path, sorted); all empty in noop mode
#######################################
harvest() {
    local range_shas=$1 owned_files=$2 items=$3 tokens=$4 generated=$5 commit_files=$6
    local changes=$WORK/changes targets=$WORK/targets manifests=$WORK/manifests
    local path_items=$WORK/path-items surface_items=$WORK/surface-items
    local manifest_items=$WORK/dependency-items generated_rows=$WORK/generated-items
    : >"$items"
    : >"$tokens"
    : >"$generated"
    : >"$commit_files"
    [[ $MODE != noop ]] || return 0

    classify_paths "$range_shas" "$changes" "$path_items" "$targets" "$manifests"
    sort -u "$changes" >"$commit_files"
    reusable_surface_items "$range_shas" "$targets" "$surface_items" "$tokens"
    dependency_items "$manifests" >"$manifest_items"
    generated_items "$owned_files" "$changes" "$generated_rows" "$generated"
    cat "$path_items" "$surface_items" "$manifest_items" "$generated_rows" >"$items"
}

#######################################
# Counts the files at a tree that contain each token as a whole word.
# Arguments:
#   tree, token list file, output file
# Outputs:
#   the output file: per token of the token list the number of files at tree that contain it as a whole word
#######################################
count_token_files() {
    local tree=$1 token_list=$2 tree_grep=$WORK/tree-grep
    # Both base counts read gitattributes from the range end, so a file the range marks generated is excluded from both.
    run_0_or_1 "git grep" "at $tree" \
        g_grep "$RANGE_TO" --null -I -w -F -f "$token_list" "$tree" -- "${SEARCH_EXCLUDES[@]}" >"$tree_grep" || :
    tr '\000' '\t' <"$tree_grep" \
        | awk -v tokens_file="$token_list" -v prefix="$tree:" -f "$SCRIPT_DIR/words.awk" -f "$SCRIPT_DIR/token-files.awk" \
            "$token_list" - >"$3" || die "cannot count the token files at $tree"
}

#######################################
# Reads rows "key count" into an associative array.
# Arguments:
#   the file, the name of the associative array
#######################################
read_counts() {
    local -n counts_of=$2
    local key count
    while IFS=$'\t' read -r key count; do
        # shellcheck disable=SC2034,SC2004 # counts_of names the caller's associative array
        counts_of[$key]=$count
    done <"$1"
}

#######################################
# Finds the lines of the owned files at the head that contain a pattern of an item as a whole word.
# Arguments:
#   the item patterns file (id pattern), the owned files file, the output file
# Outputs:
#   the output file: one row per matching line, "<head>:<path>\t<line>\t<text>"
#######################################
grep_owned() {
    local patterns=$1 owned_files=$2 item_ids=$WORK/pattern-items found=$WORK/owned-grep item id pattern
    local -a args
    cut -f1 "$patterns" | sort -u >"$item_ids"
    : >"$found"
    while IFS= read -r item; do
        args=()
        while IFS=$'\t' read -r id pattern; do
            if [[ $id == "$item" ]]; then args+=(-e "$pattern"); fi
        done <"$patterns"
        run_0_or_1 "git grep" "at $HEAD_SHA" \
            g_grep "$HEAD_SHA" --null -n -I -w -F "${args[@]}" "$HEAD_SHA" -- "${SEARCH_EXCLUDES[@]}" >>"$found" || :
    done <"$item_ids"
    # A line that matches the patterns of several items is listed once.
    tr '\000' '\t' <"$found" | sort -u \
        | awk -F '\t' -v prefix="$HEAD_SHA:" 'NR == FNR { owned[$0] = 1; next } substr($1, length(prefix) + 1) in owned' \
            "$owned_files" - >"$3" || die "cannot search the owned files at $HEAD_SHA"
}

#######################################
# Keeps the before tokens the base declined and finds their uses in the owned files.
# Arguments:
#   the tokens, items, commit files and owned files files, then the output files for the kept tokens,
#   candidates and controls
# Outputs:
#   kept tokens (id token sites), candidates (id token path line text),
#   controls (id token base_before_hits base_after_hits owned_hits owned_symbol_hits)
#######################################
candidates() {
    local tokens=$1 items=$2 commit_files=$3 owned_files=$4 kept=$5 candidates_out=$6 controls=$7
    local token_list=$WORK/token-list before_file=$WORK/before-hits after_file=$WORK/after-hits
    local patterns=$WORK/patterns owned_lines=$WORK/owned-lines symbol_hits_file=$WORK/symbol-hits
    local id token sites
    local -A before_hits=() after_hits=() owned_hits=() symbol_hits=()
    : >"$kept"
    : >"$candidates_out"
    : >"$controls"
    [[ -s $tokens ]] || return 0

    awk -F '\t' '{ print $2 }' "$tokens" | sort -u >"$token_list"
    count_token_files "$RANGE_FROM" "$token_list" "$before_file"
    count_token_files "$RANGE_TO" "$token_list" "$after_file"
    read_counts "$before_file" before_hits
    read_counts "$after_file" after_hits
    # A before token stays only when the base moved away from it: fewer base files hold it at the range end than at the start.
    while IFS=$'\t' read -r id token sites; do
        ((after_hits[$token] < before_hits[$token])) || continue
        printf '%s\t%s\t%s\n' "$id" "$token" "$sites"
    done <"$tokens" >"$kept"
    [[ -s $kept ]] || return 0

    # The patterns of an item are its kept tokens plus its symbol.
    {
        awk -F '\t' '{ print $1 "\t" $2 }' "$kept"
        awk -F '\t' 'NR == FNR { want[$1] = 1; next } ($1 in want) && $5 ~ /[^ \t]/ { print $1 "\t" $5 }' "$kept" "$items"
    } | sort -u >"$patterns"

    : >"$symbol_hits_file"
    if [[ -s $owned_files ]]; then
        grep_owned "$patterns" "$owned_files" "$owned_lines"
        awk -v prefix="$HEAD_SHA:" -v tokens_file="$kept" -v items_file="$items" -v commit_files_file="$commit_files" \
            -v candidates_out="$candidates_out" -v symbol_hits_out="$symbol_hits_file" \
            -f "$SCRIPT_DIR/words.awk" -f "$SCRIPT_DIR/owned-lines.awk" \
            "$kept" "$items" "$commit_files" "$owned_lines" \
            || die "cannot search the owned files at $HEAD_SHA"
    fi

    while IFS=$'\t' read -r id token _; do
        owned_hits[$id$'\t'$token]=$((${owned_hits[$id$'\t'$token]:-0} + 1))
    done <"$candidates_out"
    read_counts "$symbol_hits_file" symbol_hits
    while IFS=$'\t' read -r id token _; do
        printf '%s\t%s\t%s\t%s\t%s\t%s\n' "$id" "$token" "${before_hits[$token]}" "${after_hits[$token]}" \
            "${owned_hits[$id$'\t'$token]:-0}" "${symbol_hits[$id]:-0}"
    done <"$kept" >"$controls"
}

#######################################
# Writes base-adoption-input.json from the work files and the resolved scope.
# Globals:
#   MODE HEAD_SHA BASE_SHA MERGE_SHA RANGE_FROM RANGE_TO COMMIT_COUNT TRIAL_MERGE (read)
# Arguments:
#   the items, tokens, controls, candidates, generated outputs, conflicts and owned files files, then the
#   output file
# Outputs:
#   the output file
#######################################
assemble() {
    jq -n \
        --arg mode "$MODE" \
        --arg head "$HEAD_SHA" \
        --arg base "$BASE_SHA" \
        --arg merge "$MERGE_SHA" \
        --arg range_from "$RANGE_FROM" \
        --arg range_to "$RANGE_TO" \
        --arg commit_count "$COMMIT_COUNT" \
        --arg trial_merge "$TRIAL_MERGE" \
        --rawfile items "$1" \
        --rawfile tokens "$2" \
        --rawfile controls "$3" \
        --rawfile candidates "$4" \
        --rawfile generated "$5" \
        --rawfile conflicts "$6" \
        --rawfile owned "$7" \
        --rawfile gates "$SCRIPT_DIR/gates.tsv" \
        -f "$SCRIPT_DIR/assemble.jq" >"$8" \
        || die "cannot assemble $8"
}

#######################################
# Parses the arguments, resolves the scope and runs the audit stages in order.
# Arguments:
#   the command line
# Outputs:
#   the path of the written base-adoption-input.json
#######################################
main() {
    parse_args "$@"
    check_tools
    g rev-parse --is-inside-work-tree >/dev/null 2>&1 || die "not inside a git work tree: $PWD"
    WORK=$(mktemp -d)
    # shellcheck disable=SC2064 # WORK is fixed from here on, so expanding it now is intended
    trap "rm -rf '$WORK'" EXIT
    local range_shas=$WORK/range-shas owned_files=$WORK/owned-files conflicts=$WORK/conflicts
    local items=$WORK/items tokens=$WORK/tokens generated=$WORK/generated commit_files=$WORK/commit-files
    local kept_tokens=$WORK/kept-tokens candidate_lines=$WORK/candidates controls=$WORK/controls output

    resolve_scope "$range_shas" "$owned_files"

    # Created only after the refs resolved, so a failed run leaves no output directory behind.
    if [[ -z $OUT_DIR ]]; then OUT_DIR=$(mktemp -d); fi
    mkdir -p "$OUT_DIR"
    OUT_DIR=$(cd "$OUT_DIR" && pwd -P)
    output=$OUT_DIR/base-adoption-input.json
    cd "$(g rev-parse --show-toplevel)"
    load_search_excludes
    trial_merge "$conflicts"
    harvest "$range_shas" "$owned_files" "$items" "$tokens" "$generated" "$commit_files"
    candidates "$tokens" "$items" "$commit_files" "$owned_files" "$kept_tokens" "$candidate_lines" "$controls"
    assemble "$items" "$kept_tokens" "$controls" "$candidate_lines" "$generated" "$conflicts" "$owned_files" "$output"
    printf '%s\n' "$output"
}

# A direct run exits here, so bash never parses the Bats-only @test syntax below.
if [[ ${BASH_SOURCE[0]} == "$0" ]]; then
    set -euo pipefail
    export LC_ALL=C
    SCRIPT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)
    main "$@"
    exit
fi

# Bats sources a preprocessed copy from a temporary directory; the data files sit beside the test file.
SCRIPT_DIR=$BATS_TEST_DIRNAME

bats_require_minimum_version 1.5.0

# Creates a throwaway repository with the branch trunk and enters it; remove_repo deletes it.
# The fixed dates plus the isolated git configuration make every commit id reproducible; merges and
# direct commits use the base date, commit_all overrides it with the next COMMIT_TICK value.
new_repo() {
    # No global or system git configuration reaches the repository: it would change the commit ids
    # the saved outputs pin.
    export GIT_CONFIG_GLOBAL=/dev/null
    export GIT_CONFIG_NOSYSTEM=1
    REPO=$(mktemp -d)
    git -C "$REPO" init -q -b trunk
    git -C "$REPO" config user.name test
    git -C "$REPO" config user.email test@example.com
    git -C "$REPO" config commit.gpgsign false
    COMMIT_TICK=0
    export COMMIT_TICK
    export GIT_AUTHOR_DATE='2000-01-01T00:00:00 +0000'
    export GIT_COMMITTER_DATE='2000-01-01T00:00:00 +0000'
    cd "$REPO" || return 1
}

remove_repo() {
    rm -rf "$REPO"
}

setup() {
    load ../tests/helpers/put
    load ../tests/helpers/commit-all
    load ../tests/helpers/call-sites
    load ../tests/helpers/story
    load ../tests/helpers/run-json
    load ../tests/helpers/expected-output
    load ../tests/helpers/programs
    new_repo
}

teardown() {
    remove_repo
}

@test "pending, merge and last-merge modes give the same range for the same merge" {
    build_story
    local base_tip
    base_tip=$(git rev-parse trunk)

    run_json --base trunk --head feature
    [ "$(q .scope.mode)" = pending ]
    [ "$(q .scope.range_from)" = "$FORK_POINT" ]
    [ "$(q .scope.range_to)" = "$base_tip" ]
    [ "$(q .scope.commit_count)" = 7 ]

    git merge -q --no-edit trunk
    local merge
    merge=$(git rev-parse HEAD)

    run_json --base trunk --merge "$merge"
    [ "$(q .scope.mode)" = merge ]
    [ "$(q '[.scope.range_from, .scope.range_to, .scope.commit_count] | join(" ")')" = "$FORK_POINT $base_tip 7" ]

    run_json --base trunk
    [ "$(q .scope.mode)" = last-merge ]
    [ "$(q .scope.merge)" = "$merge" ]
    [ "$(q '[.scope.range_from, .scope.range_to, .scope.commit_count] | join(" ")')" = "$FORK_POINT $base_tip 7" ]
}

@test "noop when the base has nothing new and the branch never merged it" {
    put README.md 'readme'
    commit_all init
    git checkout -q -b feature
    put docs/notes.txt 'branch notes'
    commit_all 'branch: notes'

    run_json --base trunk
    [ "$(q .scope.mode)" = noop ]
    [ "$(q '[.items, .conflicts, .owned_files, .gate_plan] | map(length) | add')" = 0 ]
}

@test "owned files are the branch's own files, not files that arrived through an earlier base merge" {
    build_story

    run_json --base trunk --head feature
    [ "$(q '.owned_files | join(",")')" = "docs/notes.txt,src/Administration/Resources/app/administration/public-api/module/sw-branch/sw-b.api.md,src/Core/Bar/BranchUser.php,src/Core/Bar/Keeps.php,src/Core/Bar/Thingy.php,src/Core/Bar/deps.lock,src/Core/Foo/CallA.php" ]
}

@test "a file created inside a merge commit on the branch is owned" {
    build_story
    git merge -q --no-commit trunk
    put src/Core/Bar/MergeMade.php '<?php class MergeMade {}'
    git add -A
    git commit -q --no-edit

    run_json --base trunk
    [ "$(q '.owned_files | index(["src/Core/Bar/MergeMade.php"]) != null')" = true ]
}

@test "trial merge reports the path both sides changed" {
    build_story
    put phpstan.neon.dist 'parameters:
    level: 7'
    commit_all 'branch: lower phpstan level'

    run_json --base trunk --head feature
    [ "$(q .scope.trial_merge)" = conflicts ]
    [ "$(q '.conflicts | join(",")')" = phpstan.neon.dist ]
}

@test "trial merge is clean for a pending range and skipped outside pending" {
    build_story

    run_json --base trunk --head feature
    [ "$(q .scope.trial_merge)" = clean ]

    git merge -q --no-edit trunk
    local merge
    merge=$(git rev-parse HEAD)
    run_json --base trunk --merge "$merge"
    [ "$(q .scope.trial_merge)" = skipped ]
}

@test "harvest writes one item per class" {
    build_story

    run_json --base trunk --head feature
    [ "$(q '[.items[].class] | unique | join(",")')" = "bc-convention,dependency,gate,generated-artifact,guideline,migration-tooling,reusable-surface" ]
    [ "$(q '.items[] | select(.class == "gate") | .detail')" = phpstan ]
}

@test "a release note and an upgrade note are release-note items and a changelog is none" {
    put README.md 'readme'
    commit_all init
    git branch feature
    put RELEASE_INFO-6.7.md 'entry'
    put UPGRADE-6.7.md 'upgrade'
    put CHANGELOG.md 'changelog'
    commit_all 'base: release notes'
    git checkout -q feature
    put docs/notes.txt 'branch notes'
    commit_all 'branch: notes'

    run_json --base trunk --head feature
    [ "$(q '[.items[] | select(.class == "release-note") | .path] | join(",")')" = RELEASE_INFO-6.7.md,UPGRADE-6.7.md ]
    [ "$(q '[.items[] | select(.class == "release-note")] | length')" = 2 ]
    [ "$(q '[.items[] | select(.path == "CHANGELOG.md")] | length')" = 0 ]
}

@test "harvest writes no item for an unclassified path" {
    build_story

    run_json --base trunk --head feature
    [ "$(q '[.items[] | select(.path == "README.md")] | length')" = 0 ]
}

@test "the gate plan holds the command and extensions of the gate item's gate" {
    build_story

    run_json --base trunk --head feature
    [ "$(q '.gate_plan | length')" = 1 ]
    [ "$(q '.gate_plan[0].gate_id')" = phpstan ]
    [ "$(q '.gate_plan[0].command')" = "composer phpstan" ]
    [ "$(q '.gate_plan[0].extensions | join(",")')" = php ]
}

@test "a path two base commits changed yields one item listing both commits, newest first" {
    build_story
    local expected
    expected=$(git log --format=%H "$FORK_POINT..trunk" -- phpstan.neon.dist | paste -s -d , -)

    run_json --base trunk --head feature
    [ "$(q '[.items[] | select(.path == "phpstan.neon.dist")] | length')" = 1 ]
    [ "$(q '.items[] | select(.path == "phpstan.neon.dist") | .commits | join(",")')" = "$expected" ]
    [ "$(q '.items[] | select(.path == "phpstan.neon.dist") | .commit')" = "${expected%%,*}" ]
}

@test "a token the base still uses in as many files after the range is no before token and yields no candidate" {
    build_story

    run_json --base trunk --head feature
    [ "$(q '[.items[].before_tokens[] | select(.token == "StillUsed")] | length')" = 0 ]
    [ "$(q '[.items[].candidates[] | select(.path == "src/Core/Bar/Keeps.php")] | length')" = 0 ]
}

@test "a base file the range marks linguist-generated does not make its token look declined" {
    put src/Core/Foo/OldThing.php '<?php class OldThing {}'
    call_site CallA
    call_site CallB
    put lib/Extra1.php 'StillUsed::keep();'
    put lib/Extra2.php 'StillUsed::keep();'
    put lib/Extra3.php 'StillUsed::keep();'
    commit_all init
    git branch feature
    put src/Core/Foo/NewHelper.php '<?php class NewHelper {}'
    migrated_call_site CallA
    migrated_call_site CallB
    put lib/KeepA.php 'StillUsed::keep();'
    put lib/KeepB.php 'StillUsed::keep();'
    put .gitattributes 'lib/Extra*.php linguist-generated=true'
    commit_all 'base: add NewHelper, migrate call sites, mark Extra generated'
    git checkout -q feature
    put src/Core/Bar/Keeps.php 'StillUsed::keep();'
    commit_all 'branch: keeps'

    run_json --base trunk --head feature
    [ "$(q '[.items[].before_tokens[] | select(.token == "StillUsed")] | length')" = 0 ]
}

@test "a codemod directory is one migration-tooling item" {
    put README.md 'readme'
    commit_all init
    git branch feature
    local tool=src/Administration/Resources/app/administration/scripts/codemods/new-rule
    put "$tool/index.ts" 'export default 1;'
    put "$tool/lib/transform.ts" 'export const transform = 1;'
    put "$tool/__fixtures__/input.ts" 'export const input = 1;'
    put .agents/skills/some-skill/SKILL.md 'rule'
    put .agents/skills/some-skill/tests/case/AGENTS.md 'fixture'
    put .agents/skills/some-skill/scripts/run.sh 'true'
    commit_all 'base: codemod and skill'
    local base_commit
    base_commit=$(git rev-parse trunk)
    git checkout -q feature
    put docs/notes.txt 'branch notes'
    commit_all 'branch: notes'

    run_json --base trunk --head feature
    [ "$(q '[.items[] | select(.class == "migration-tooling") | .path] | join(",")')" = "$tool" ]
    [ "$(q '[.items[] | select(.class == "migration-tooling") | .commits | length] | join(",")')" = 1 ]
    [ "$(q '.items[] | select(.class == "migration-tooling") | .commit')" = "$base_commit" ]
}

@test "fixtures and skill tests yield no item" {
    put README.md 'readme'
    commit_all init
    git branch feature
    local tool=src/Administration/Resources/app/administration/scripts/codemods/new-rule
    put "$tool/index.ts" 'export default 1;'
    put "$tool/lib/transform.ts" 'export const transform = 1;'
    put "$tool/__fixtures__/input.ts" 'export const input = 1;'
    put .agents/skills/some-skill/SKILL.md 'rule'
    put .agents/skills/some-skill/tests/case/AGENTS.md 'fixture'
    put .agents/skills/some-skill/scripts/run.sh 'true'
    commit_all 'base: codemod and skill'
    git checkout -q feature
    put docs/notes.txt 'branch notes'
    commit_all 'branch: notes'

    run_json --base trunk --head feature
    [ "$(q '.items | length')" = 2 ]
    [ "$(q '[.items[] | select(.path | test("__fixtures__|some-skill/(tests|scripts)/"))] | length')" = 0 ]
    [ "$(q '[.items[] | select(.class == "guideline") | .path] | join(",")')" = ".agents/skills/some-skill/SKILL.md" ]
}

@test "a change under a fixtures or snapshots directory yields no item" {
    put README.md 'readme'
    commit_all init
    git branch feature
    put phpunit.xml.dist 'config'
    put tests/unit/x/_fixtures/phpunit.xml.dist 'config'
    put tests/unit/x/__snapshots__/tsconfig.json 'config'
    commit_all 'base: gate and fixture config'
    git checkout -q feature
    put docs/notes.txt 'branch notes'
    commit_all 'branch: notes'

    run_json --base trunk --head feature
    [ "$(q '.scope.commit_count > 0')" = true ]
    [ "$(q '[.items[] | select(.class == "gate" and .path == "phpunit.xml.dist")] | length')" = 1 ]
    [ "$(q '.items[] | select(.path == "phpunit.xml.dist") | .detail')" = phpunit ]
    [ "$(q '[.items[] | select(.path | test("_fixtures|__snapshots__"))] | length')" = 0 ]
    [ "$(q '[.items[] | select(.path == "tests/unit/x/_fixtures/phpunit.xml.dist")] | length')" = 0 ]
}

@test "a token whose base file count dropped over the range stays a before token" {
    build_story

    run_json --base trunk --head feature
    [ "$(q '.items[].before_tokens[] | select(.token == "OldThing") | "\(.base_before_hits) \(.base_after_hits)"')" = "3 1" ]
}

@test "candidates skip an owned lock file" {
    build_story

    run_json --base trunk --head feature
    [ "$(q '[.items[].candidates[] | select(.path | endswith(".lock"))] | length')" = 0 ]
}

@test "candidates skip an owned file marked linguist-generated" {
    build_story

    run_json --base trunk --head feature
    [ "$(q '[.items[].candidates[] | select(.path | endswith(".api.md"))] | length')" = 0 ]
}

@test "a new helper is ranked by its migrated call sites" {
    build_story

    run_json --base trunk --head feature
    local item='.items[] | select(.class == "reusable-surface" and .detail == "NewHelper")'
    [ "$(q "$item | .detail")" = NewHelper ]
    [ "$(q "$item | .rank")" = 2 ]
}

@test "before tokens keep only removed-only, non-stop tokens" {
    build_story

    run_json --base trunk --head feature
    local item='.items[] | select(.class == "reusable-surface" and .detail == "NewHelper")'
    [ "$(q "[$item | .before_tokens[].token] | index(\"OldThing\") != null")" = true ]
    [ "$(q "[$item | .before_tokens[].token] | index(\"public\") == null")" = true ]
    [ "$(q "[$item | .before_tokens[].token] | index(\"value\") == null")" = true ]
}

@test "harvest describes a dependency bump as name old -> new" {
    build_story

    run_json --base trunk --head feature
    [ "$(q '.items[] | select(.class == "dependency") | .detail')" = 'twig/twig ^3.29.0 -> ^3.31.1' ]
}

@test "a changed composer script produces no dependency item" {
    build_story

    run_json --base trunk --head feature
    [ "$(q '[.items[] | select(.class == "dependency" and (.detail | startswith("lint ")))] | length')" = 0 ]
}

@test "generated-artifact item lists the snapshot outputs the branch owns" {
    build_story

    run_json --base trunk --head feature
    [ "$(q '.items[] | select(.class == "generated-artifact") | .generated_owned | join(",")')" = src/Administration/Resources/app/administration/public-api/module/sw-branch/sw-b.api.md ]
}

@test "generated-artifact item is absent when the branch owns no matching output" {
    build_story without-snapshot

    run_json --base trunk --head feature
    [ "$(q '[.items[] | select(.class == "generated-artifact")] | length')" = 0 ]
}

@test "candidates hold the branch's whole-word use of a before token with path and line" {
    build_story

    run_json --base trunk --head feature
    [ "$(q '.items[].candidates[] | select(.token == "OldThing") | "\(.path):\(.line)"')" = src/Core/Bar/BranchUser.php:6 ]
}

@test "candidates skip a longer identifier" {
    build_story

    run_json --base trunk --head feature
    [ "$(q '[.items[].candidates[] | select(.path == "src/Core/Bar/Thingy.php")] | length')" = 0 ]
}

@test "candidates skip a file the base commit migrated itself" {
    build_story

    run_json --base trunk --head feature
    [ "$(q '[.items[].candidates[] | select(.path == "src/Core/Foo/CallA.php")] | length')" = 0 ]
    [ "$(q '.items[].before_tokens[] | select(.token == "OldThing") | .owned_hits')" = 1 ]
}

@test "two runs over the same refs give byte-identical JSON" {
    build_story

    run_json --base trunk --head feature
    local first=$JSON
    run_json --base trunk --head feature
    cmp "$first" "$JSON"
}

@test "pending mode output matches the saved JSON" {
    build_story

    run_json --base trunk --head feature
    compare_expected pending.json
}

@test "merge mode output matches the saved JSON" {
    build_story
    git merge -q --no-edit trunk
    local merge
    merge=$(git rev-parse HEAD)

    run_json --base trunk --merge "$merge"
    compare_expected merge.json
}

@test "last-merge mode output matches the saved JSON" {
    build_story
    git merge -q --no-edit trunk

    run_json --base trunk
    compare_expected last-merge.json
}

@test "output with a branch use of the new helper matches the saved JSON and counts the symbol hit" {
    build_story
    put src/Core/Bar/UsesHelper.php '<?php
class UsesHelper { public function go() { return NewHelper::create(1); } }'
    commit_all 'branch: use the new helper'

    run_json --base trunk --head feature
    [ "$(q '.items[] | select(.class == "reusable-surface" and .detail == "NewHelper") | .before_tokens[] | select(.token == "OldThing") | .owned_symbol_hits')" = 1 ]
    compare_expected symbol-hit.json
}

@test "output with a --since that narrows the range matches the saved JSON" {
    build_story
    local since
    since=$(git rev-parse trunk~4)

    run_json --base trunk --head feature --since "$since"
    [ "$(q .scope.range_from)" = "$since" ]
    compare_expected since.json
}

@test "an unknown ref exits non-zero and names the ref" {
    build_story

    run --separate-stderr "$RUN_SH" --base no-such-ref --out "$BATS_TEST_TMPDIR/out"
    [ "$status" -eq 1 ]
    [[ $stderr == *no-such-ref* ]]
}

@test "an unknown base ref leaves no output directory behind" {
    put README.md 'readme'
    commit_all init
    local out=$BATS_TEST_TMPDIR/fresh-out

    run --separate-stderr "$RUN_SH" --base no-such-ref --out "$out"
    [ "$status" -eq 1 ]
    [[ $stderr == *no-such-ref* ]]
    [ ! -e "$out" ]
}

@test "a noop run with an unknown --since ref fails" {
    put README.md 'readme'
    commit_all init
    git checkout -q -b feature
    put docs/notes.txt 'branch notes'
    commit_all 'branch: notes'

    run --separate-stderr "$RUN_SH" --base trunk --head feature --since no-such-ref --out "$BATS_TEST_TMPDIR/out"
    [ "$status" -eq 1 ]
    [[ $stderr == *no-such-ref* ]]
}

@test "merge mode refuses a merge whose second parent is not an ancestor of the base" {
    put README.md 'readme'
    commit_all init
    git checkout -q -b feature
    put docs/notes.txt 'branch notes'
    commit_all 'branch: notes'
    git checkout -q trunk
    put src/Core/Base.php '<?php class Base {}'
    commit_all 'base: forward'
    git merge -q --no-edit feature
    local merge
    merge=$(git rev-parse HEAD)

    run --separate-stderr "$RUN_SH" --base "${merge}^1" --merge "$merge" --out "$BATS_TEST_TMPDIR/out"
    [ "$status" -eq 1 ]
    [[ $stderr == *"$merge"* ]]
    [[ $stderr == *"not an ancestor of base"* ]]
}

@test "an item keeps at most ten before tokens" {
    local token content='' migrated=''
    for token in One Two Three Four Five Six Seven Eight Nine Ten Eleven Twelve; do
        content+="Legacy$token::run();"$'\n'
        migrated+="NewHelper::create();"$'\n'
    done
    put src/Core/Foo/LegacyUser.php "$content"
    commit_all init
    git branch feature
    put src/Core/Foo/NewHelper.php '<?php class NewHelper {}'
    put src/Core/Foo/LegacyUser.php "$migrated"
    commit_all 'base: add NewHelper and migrate the legacy calls'

    run_json --base trunk --head feature
    local item='.items[] | select(.class == "reusable-surface" and .detail == "NewHelper")'
    [ "$(q "$item | .before_tokens | length")" = 10 ]
}

@test "a GitHub action file and a .github/bin script are gate items" {
    put .github/actions/setup/action.yml 'name: setup'
    put .github/bin/generate.bash '#!/usr/bin/env bash'
    put .github/bin/js/package.json '{"dependencies": {"left-pad": "^1.0.0"}}'
    commit_all init
    git branch feature
    put .github/actions/setup/action.yml 'name: setup v2'
    put .github/bin/generate.bash '#!/usr/bin/env bash
echo generated'
    put .github/bin/js/package.json '{"dependencies": {"left-pad": "^2.0.0"}}'
    commit_all 'base: touch GitHub automation'
    git checkout -q feature

    run_json --base trunk --head feature
    [ "$(q '.items[] | select(.path == ".github/actions/setup/action.yml") | .class')" = gate ]
    [ "$(q '.items[] | select(.path == ".github/actions/setup/action.yml") | .detail')" = unmapped ]
    [ "$(q '.items[] | select(.path == ".github/bin/generate.bash") | .class')" = gate ]
    [ "$(q '.items[] | select(.path == ".github/bin/generate.bash") | .detail')" = unmapped ]
}

@test "a package.json under .github/bin stays a dependency item" {
    put .github/bin/js/package.json '{"dependencies": {"left-pad": "^1.0.0"}}'
    commit_all init
    git branch feature
    put .github/bin/js/package.json '{"dependencies": {"left-pad": "^2.0.0"}}'
    commit_all 'base: bump left-pad'
    git checkout -q feature

    run_json --base trunk --head feature
    [ "$(q '.items[] | select(.path == ".github/bin/js/package.json") | .class')" = dependency ]
    [ "$(q '.items[] | select(.path == ".github/bin/js/package.json") | .detail')" = 'left-pad ^1.0.0 -> ^2.0.0' ]
}

@test "--help exits successfully and prints the usage" {
    run "$RUN_SH" --help
    [ "$status" -eq 0 ]
    [[ $output == usage:* ]]
}

@test "an unknown option exits with a usage error" {
    run --separate-stderr "$RUN_SH" --bogus
    [ "$status" -eq 2 ]
    [[ $stderr == *"unknown argument --bogus"* ]]
}

@test "an option without a value exits with a usage error" {
    run --separate-stderr "$RUN_SH" --base
    [ "$status" -eq 2 ]
    [[ $stderr == *"missing value for --base"* ]]
}

@test "a missing --base exits with a usage error" {
    run --separate-stderr "$RUN_SH"
    [ "$status" -eq 2 ]
    [[ $stderr == *"missing required argument --base"* ]]
}

# The tests below run one program of scripts/ on the inputs under tests/fixtures. The fixture commits are
# C2 (newest) and C1.

@test "classify.awk aggregates one item per class and path, newest commit first, each commit once" {
    local c1=1111111111111111111111111111111111111111 c2=2222222222222222222222222222222222222222
    run_classify
    file_is "$BATS_TEST_TMPDIR/items" \
        "$(row gate:ci/lint.yml gate "$c2" ci/lint.yml lint 0 "$c2,$c1")" \
        "$(row migration-tooling:codemods/tool migration-tooling "$c2" codemods/tool M 0 "$c2")" \
        "$(row gate:ci/other.yml gate "$c1" ci/other.yml unmapped 0 "$c1")"
}

@test "classify.awk writes reusable-surface targets and dependency manifests to their own files" {
    local c1=1111111111111111111111111111111111111111 c2=2222222222222222222222222222222222222222
    run_classify
    file_is "$BATS_TEST_TMPDIR/targets" "$(row "$c2" reusable-surface:222222222222:src/Foo.php src/Foo.php Foo)"
    file_is "$BATS_TEST_TMPDIR/manifests" "$(row "$c2" composer.json "$c2,$c1")"
}

@test "classify.awk lists every changed path, the new path of a rename, in stream order" {
    local c1=1111111111111111111111111111111111111111 c2=2222222222222222222222222222222222222222
    run_classify
    file_is "$BATS_TEST_TMPDIR/changes" \
        "$(row "$c2" ci/lint.yml)" "$(row "$c2" composer.json)" "$(row "$c2" codemods/tool/a.ts)" \
        "$(row "$c2" codemods/tool/b.ts)" "$(row "$c2" src/Foo.php)" "$(row "$c1" ci/lint.yml)" \
        "$(row "$c1" ci/other.yml)" "$(row "$c1" composer.json)" "$(row "$c1" ignored/x.txt)" "$(row "$c1" README.md)"
}

@test "patches.awk ranks a target by the files using its symbol as a whole word and keeps tokens removed in two of them" {
    local c2=2222222222222222222222222222222222222222 id=reusable-surface:222222222222:src/NewHelper.php
    run_patches
    file_is "$BATS_TEST_TMPDIR/items" "$(row "$id" reusable-surface "$c2" src/NewHelper.php NewHelper 2 "$c2")"
    file_is "$BATS_TEST_TMPDIR/tokens" "$(row "$id" OldThing 2)"
}

@test "owned-lines.awk keeps whole-word uses outside the item's own commit and counts symbol hits" {
    run_owned_lines
    file_is "$BATS_TEST_TMPDIR/candidates" \
        "$(row item-new OldThing src/User.php 3 'return OldThing::make();')" \
        "$(row item-new OldThing src/Uses.php 2 'NewHelper::create(); OldThing::make();')"
    file_is "$BATS_TEST_TMPDIR/symbol-hits" "$(row item-new 1)"
}

@test "generated.awk writes an item only for an artifact with a range change and an owned output" {
    local c1=1111111111111111111111111111111111111111 c2=2222222222222222222222222222222222222222
    local id=generated-artifact:222222222222:api
    run_generated
    file_is "$BATS_TEST_TMPDIR/items" "$(row "$id" generated-artifact "$c2" api 'make api' 2 "$c2,$c1")"
    file_is "$BATS_TEST_TMPDIR/outputs" "$(row "$id" out/a.md)" "$(row "$id" out/b.md)"
}

@test "token-files.awk counts each file once per whole-word token and a token in no file as 0" {
    run run_token_files
    [ "$status" -eq 0 ]
    [ "$output" = "$(row Gone 0)"$'\n'"$(row OldThing 2)" ]
}

@test "assemble.jq builds the input JSON from the work files and the scope" {
    run_assemble
    [ "$(jq -n --slurpfile expected "$FIXTURES/assemble/expected.json" --slurpfile actual "$BATS_TEST_TMPDIR/assembled.json" \
        '$expected == $actual')" = true ]
}

@test "dependencies.jq reports a changed, an added and a removed requirement and skips an unchanged package" {
    local c2=2222222222222222222222222222222222222222

    run_dependencies composer-old.json composer-new.json "$c2" composer.json "$c2"
    file_is "$BATS_TEST_TMPDIR/dependencies" \
        "$(row "dependency:222222222222:composer.json:require:added/pkg" dependency "$c2" composer.json 'added/pkg (none) -> ^2.0' 0 "$c2")" \
        "$(row "dependency:222222222222:composer.json:require:removed/pkg" dependency "$c2" composer.json 'removed/pkg ^1.0 -> (none)' 0 "$c2")" \
        "$(row "dependency:222222222222:composer.json:require:twig/twig" dependency "$c2" composer.json 'twig/twig ^3.29.0 -> ^3.31.1' 0 "$c2")"

    run_dependencies package-old.json package-new.json "$c2" package.json "$c2"
    file_is "$BATS_TEST_TMPDIR/dependencies" \
        "$(row "dependency:222222222222:package.json:dependencies:left-pad" dependency "$c2" package.json 'left-pad ^1.0.0 -> ^2.0.0' 0 "$c2")" \
        "$(row "dependency:222222222222:package.json:devDependencies:jest" dependency "$c2" package.json 'jest ^29.0.0 -> ^30.0.0' 0 "$c2")"
}
